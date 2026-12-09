<?php
require_once(__DIR__ . '/TranslationService.php');
class TranslateExtensionController {
    /** At most this many retries per translation (so at most 2 requests per text per service). */
    public const MAX_RETRIES = 1;
    /** Backoff before the retry, in milliseconds. */
    public const RETRY_BACKOFF_MS = 500;
    /**
     * Google (gtx) takes the text in the GET query string; long content gives a URL Google rejects.
     * Content above this many characters is not sent to Google (also not as DeepLX fallback).
     */
    public const GOOGLE_MAX_CONTENT_CHARS = 5000;

    // Result of the last translate() call, for the per-user run summary
    public const OUTCOME_TRANSLATED = 'translated';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_BUDGET = 'budget';
    public const OUTCOME_SUSPENDED = 'suspended';
    public const OUTCOME_TOO_LONG = 'too_long';

    /** @var string one of the OUTCOME_* constants ('' when there was nothing to translate) */
    public $lastOutcome = '';

    /** @var string|null source language detected during the last successful translate() call, if the service reports it */
    public $lastDetectedLanguage = null;

    /**
     * Translate $text. Never throws: on any failure (service down, suspended, time budget used up,
     * unexpected error) the original $text is returned.
     *
     * @param bool $isHtml true when $text is HTML article content (lets services that support it preserve markup)
     * @param int|string|null $feedId only used in log lines
     */
    public function translate($text, $targetLang = 'zh', $isHtml = false, $feedId = null) {
        $this->lastOutcome = '';
        $this->lastDetectedLanguage = null;
        if (empty($text)) {
            return '';
        }
        $feedSuffix = $feedId !== null ? ' (feed ' . $feedId . ')' : '';
        try {
            $serviceType = FreshRSS_Context::$user_conf->TranslateService ?? 'google';
            TranslateExtensionService::debug($serviceType . ' translating ' . mb_strlen($text, 'UTF-8') . ' chars' . ($isHtml ? ' (html)' : '') . $feedSuffix);

            $translatedText = $this->translateWith($serviceType, $text, $targetLang, $isHtml, $feedSuffix, $serviceType);
            if ($translatedText === '' && $serviceType == 'deeplx') {
                TranslateExtensionService::debug('deeplx failed, falling back to google' . $feedSuffix);
                $translatedText = $this->translateWith('google', $text, $targetLang, $isHtml, $feedSuffix, 'google (deeplx fallback)');
            }
            if ($translatedText === '') {
                return $text;
            }
            TranslateExtensionService::debug($serviceType . ' translation OK: ' . TranslateExtensionService::snippet($translatedText));
            return $translatedText;
        } catch (\Throwable $e) {
            TranslateExtensionService::log('unexpected ' . get_class($e) . ' in translation' . $feedSuffix);
            $this->lastOutcome = self::OUTCOME_FAILED;
            return $text;
        }
    }

    /**
     * One service, at most MAX_RETRIES retries, guarded by the circuit breaker and the user's time budget.
     * @return string translation, or '' when the service failed or was skipped (reason in $lastOutcome)
     */
    private function translateWith(string $serviceType, string $text, string $targetLang, bool $isHtml, string $feedSuffix, string $label): string {
        $service = new TranslateExtensionService($serviceType);
        if ($service->isSuspended()) {
            $this->lastOutcome = self::OUTCOME_SUSPENDED;
            return '';
        }
        if ($serviceType !== 'deeplx' && $serviceType !== 'libre' && $isHtml
            && mb_strlen($text, 'UTF-8') > self::GOOGLE_MAX_CONTENT_CHARS) {
            TranslateExtensionService::debug('google: content too long (' . mb_strlen($text, 'UTF-8') . ' chars), keeping original' . $feedSuffix);
            $this->lastOutcome = self::OUTCOME_TOO_LONG;
            return '';
        }

        $firstRequest = false;
        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            // Content may only use the first part of the budget; titles may use all of it.
            if (TranslateExtensionService::budgetExceeded()
                || ($isHtml && TranslateExtensionService::contentBudgetExceeded())) {
                // On a retry the attempt before already failed: count it as a failure.
                $this->lastOutcome = $attempt === 0 ? self::OUTCOME_BUDGET : self::OUTCOME_FAILED;
                if ($attempt > 0) {
                    $service->recordFailure();
                }
                return '';
            }

            if ($attempt === 0) {
                $firstRequest = $service->claimFirstRequest();
            }

            $startedAt = microtime(true);
            try {
                $result = (string)$service->translate($text, $targetLang, $isHtml);
            } finally {
                TranslateExtensionService::addSpent(microtime(true) - $startedAt);
            }
            if ($result !== '') {
                $this->lastDetectedLanguage = $service->lastDetectedLanguage;
                $this->lastOutcome = self::OUTCOME_TRANSLATED;
                $service->recordSuccess();
                return $result;
            }

            TranslateExtensionService::log($label . ' ' . $service->lastError . $feedSuffix);
            // A timeout on the very first request may be a cold start (LibreTranslate loads models lazily): retry it once.
            $coldStart = $attempt === 0 && $firstRequest && $service->isTimeout();
            if ($attempt >= self::MAX_RETRIES || !($service->isRetryable() || $coldStart)) {
                break;
            }
            if ($coldStart) {
                TranslateExtensionService::log($label . ' first request of this run timed out, retrying once (service may still be starting up)' . $feedSuffix);
            }
            usleep(self::RETRY_BACKOFF_MS * 1000);
            TranslateExtensionService::addSpent(self::RETRY_BACKOFF_MS / 1000);
        }

        $service->recordFailure();
        $this->lastOutcome = self::OUTCOME_FAILED;
        return '';
    }
}
