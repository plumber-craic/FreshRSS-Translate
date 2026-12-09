<?php
require_once(__DIR__ . '/TranslationService.php');
class TranslateExtensionController {
    /**
     * @param bool $isHtml true when $text is HTML article content (lets services that support it preserve markup)
     * @param int|string|null $feedId only used in log lines
     */
    public function translate($text, $targetLang = 'zh', $isHtml = false, $feedId = null) {
        if (empty($text)) {
            return '';
        }
        $feedSuffix = $feedId !== null ? ' (feed ' . $feedId . ')' : '';
        $serviceType = FreshRSS_Context::$user_conf->TranslateService ?? 'google';
        $translationService = new TranslateExtensionService($serviceType);
        $translatedText = '';
        $attempts = 0;
        $sleepTime = 1;
        TranslateExtensionService::debug($serviceType . ' translating ' . mb_strlen($text, 'UTF-8') . ' chars' . ($isHtml ? ' (html)' : '') . $feedSuffix);
        while ($attempts < 2) {
            try {
                $translatedText = $translationService->translate($text, $targetLang, $isHtml);
                if (!empty($translatedText)) {
                    TranslateExtensionService::debug($serviceType . ' translation OK: ' . TranslateExtensionService::snippet($translatedText));
                    break;
                }
                TranslateExtensionService::log($serviceType . ' ' . $translationService->lastError . $feedSuffix);
            } catch (Exception $e) {
                TranslateExtensionService::log($serviceType . ' exception: ' . get_class($e) . $feedSuffix);
                $attempts++;
                sleep($sleepTime);
                $sleepTime *= 2;
            }
        }
        if (empty($translatedText) && $serviceType == 'deeplx') {
            TranslateExtensionService::debug('deeplx failed, falling back to google' . $feedSuffix);
            $translationService = new TranslateExtensionService('google');
            try {
                $translatedText = $translationService->translate($text, $targetLang, $isHtml);
                if (empty($translatedText)) {
                    TranslateExtensionService::log('google (deeplx fallback) ' . $translationService->lastError . $feedSuffix);
                }
            } catch (Exception $e) {
                TranslateExtensionService::log('google (deeplx fallback) exception: ' . get_class($e) . $feedSuffix);
            }
        }
        if (empty($translatedText)) {
            return $text;
        }
        return $translatedText;
    }
}