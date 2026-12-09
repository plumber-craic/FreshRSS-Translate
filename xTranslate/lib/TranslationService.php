<?php
class TranslateExtensionService {
    /** After this many consecutive failures a service is suspended for the rest of the PHP process. */
    public const MAX_CONSECUTIVE_FAILURES = 3;
    /** Default translation time budget per user per refresh run, in seconds (user setting TranslationTimeBudget). */
    public const TIME_BUDGET_SECONDS = 60;
    /**
     * Article content is only translated while less than this share of the time budget is used,
     * so the rest stays reserved for titles (a body takes much longer than a title on a slow service).
     */
    public const CONTENT_BUDGET_RATIO = 0.5;
    /** Request timeout for titles (seconds). */
    public const TITLE_TIMEOUT_SECONDS = 10;
    /** Request timeout for article content (seconds); a body takes much longer than a title on a CPU-only service. */
    public const CONTENT_TIMEOUT_SECONDS = 30;
    /** Upper limit for the TranslationTimeBudget setting (seconds). */
    public const MAX_TIME_BUDGET_SECONDS = 900;

    // Process-level state. One cron run (app/actualize_script.php) refreshes all users in a
    // single PHP process; in the web UI this lives for one request.
    /** @var array<string,int> consecutive failures per breaker key */
    private static $failures = [];
    /** @var array<string,bool> breaker keys suspended for the rest of the process */
    private static $suspended = [];
    /** @var array<string,bool> breaker keys that have had their first request in this process */
    private static $requested = [];
    /** @var array{0:float,1:float}|null test-only [title, content] timeouts in seconds */
    private static $timeoutsOverride = null;

    // Per-user state: reset when the active FreshRSS user changes (see syncUser()).
    /** @var string|null user the budget below belongs to (null = none yet) */
    private static $budgetUser = null;
    /** @var float seconds spent in translation requests (incl. retries and backoff) for $budgetUser */
    private static $spent = 0.0;
    /** @var bool */
    private static $budgetLogged = false;
    /** @var bool */
    private static $contentBudgetLogged = false;
    /** @var array<string,int> per-user counters for the run summary, see count() */
    private static $stats = [];
    /** @var bool shutdown fallback for the summary registered */
    private static $shutdownRegistered = false;
    /** @var float|null test-only override of the user setting */
    private static $timeBudgetOverride = null;

    private $serviceType;
    private $deeplxBaseUrl;
    private $googleBaseUrl;
    private $libreBaseUrl;
    private $libreApiKey;

    /** @var string Short reason why the last translate() call failed ('' after a success). Never contains article text. */
    public $lastError = '';
    /** @var int HTTP status of the last request (0 = no HTTP response, e.g. connection refused or timeout). */
    public $lastStatus = 0;
    /** @var int cURL error number of the last request (0 = none) */
    public $lastCurlErrno = 0;
    /**
     * @var string|null source language the service detected in the last successful request
     * (LibreTranslate: detectedLanguage.language; Google: response[2]); null when not reported (DeepLX).
     */
    public $lastDetectedLanguage = null;
    /** @var float timeout for the request(s) of the current translate() call, in seconds */
    private $requestTimeout = self::TITLE_TIMEOUT_SECONDS;

    public function __construct($serviceType) {
        $this->serviceType = $serviceType;
        $this->deeplxBaseUrl = FreshRSS_Context::$user_conf->DeeplxApiUrl;
        $this->googleBaseUrl = 'https://translate.googleapis.com/translate_a/single';
        $this->libreBaseUrl = FreshRSS_Context::$user_conf->LibreApiUrl;
        $this->libreApiKey = FreshRSS_Context::$user_conf->LibreApiKey;
    }

    /** Always-on log line for failures. Callers must not pass article text, titles or request bodies. */
    public static function log(string $message): void {
        error_log('xTranslate: ' . $message);
    }

    /** DebugLogging user setting, default OFF (a missing value means OFF). */
    public static function isDebug(): bool {
        $conf = FreshRSS_Context::$user_conf;
        return $conf !== null && $conf->hasParam('DebugLogging') && (string)$conf->DebugLogging === '1';
    }

    /** Log only when DebugLogging is on. Use snippet() for any text you include. */
    public static function debug(string $message): void {
        if (self::isDebug()) {
            self::log('[debug] ' . $message);
        }
    }

    /**
     * Circuit-breaker key: the service plus its endpoint, so one user's broken LibreTranslate/DeepLX
     * URL does not suspend another user's working one in the same cron run.
     */
    public function breakerKey(): string {
        switch ($this->serviceType) {
            case 'deeplx':
                return 'deeplx|' . $this->deeplxBaseUrl;
            case 'libre':
                return 'libre|' . rtrim((string)$this->libreBaseUrl, '/');
            default:
                return 'google';
        }
    }

    /** Service name plus host, for log lines (never the full URL: it may contain a token). */
    private function breakerLabel(): string {
        if ($this->serviceType === 'deeplx' || $this->serviceType === 'libre') {
            $url = $this->serviceType === 'deeplx' ? $this->deeplxBaseUrl : $this->libreBaseUrl;
            $host = parse_url((string)$url, PHP_URL_HOST);
            return $this->serviceType . (is_string($host) && $host !== '' ? ' (' . $host . ')' : '');
        }
        return 'google';
    }

    public function isSuspended(): bool {
        return isset(self::$suspended[$this->breakerKey()]);
    }

    public function recordSuccess(): void {
        unset(self::$failures[$this->breakerKey()]);
    }

    /**
     * Count a failed translate() call (after retries). HTTP 429/403 suspend at once: they mean
     * "back off", and continuing makes a block worse. A 2xx response with an empty translation is
     * not a service failure and is not counted.
     */
    public function recordFailure(): void {
        if (!$this->isServiceFailure()) {
            return;
        }
        $key = $this->breakerKey();
        if (isset(self::$suspended[$key])) {
            return;
        }
        self::$failures[$key] = (self::$failures[$key] ?? 0) + 1;
        if ($this->lastStatus === 429 || $this->lastStatus === 403) {
            $reason = 'HTTP ' . $this->lastStatus;
        } elseif (self::$failures[$key] >= self::MAX_CONSECUTIVE_FAILURES) {
            $reason = self::$failures[$key] . ' consecutive failures';
        } else {
            return;
        }
        self::$suspended[$key] = true;
        self::log($this->breakerLabel() . ' translation suspended for the rest of this run after ' . $reason . '; keeping original text');
    }

    /** Failure caused by the service or the network (as opposed to a 2xx with an empty translation). */
    private function isServiceFailure(): bool {
        if ($this->lastError === '') {
            return false;
        }
        return $this->lastStatus < 200 || $this->lastStatus >= 300
            || $this->lastError === 'invalid JSON response'
            || $this->lastError === 'unexpected response structure';
    }

    /**
     * Worth one retry: connection errors other than timeouts, and HTTP 5xx.
     * Never 429/403 (back off) or other 4xx, and not timeouts (a retry would cost another full timeout);
     * the controller makes one exception for a timeout on the first request (see claimFirstRequest()).
     */
    public function isRetryable(): bool {
        if ($this->lastStatus === 0) {
            return $this->lastCurlErrno !== 0 && $this->lastCurlErrno !== CURLE_OPERATION_TIMEDOUT;
        }
        return $this->lastStatus >= 500;
    }

    /** The last request timed out (cURL error 28). */
    public function isTimeout(): bool {
        return $this->lastStatus === 0 && $this->lastCurlErrno === CURLE_OPERATION_TIMEDOUT;
    }

    /**
     * True only for the first request to this service/endpoint in this PHP process (and marks it as done).
     * LibreTranslate loads a language model on first use, which can take longer than the timeout, so
     * a timeout on the first request is retried once before it counts towards the circuit breaker.
     */
    public function claimFirstRequest(): bool {
        $key = $this->breakerKey();
        if (isset(self::$requested[$key])) {
            return false;
        }
        self::$requested[$key] = true;
        return true;
    }

    /** Timeout in seconds for a title ($isHtml false) or content ($isHtml true) request. */
    public static function timeoutFor(bool $isHtml): float {
        if (self::$timeoutsOverride !== null) {
            return self::$timeoutsOverride[$isHtml ? 1 : 0];
        }
        return (float)($isHtml ? self::CONTENT_TIMEOUT_SECONDS : self::TITLE_TIMEOUT_SECONDS);
    }

    /**
     * Name of the active FreshRSS user ('' when unknown). The cron script switches users with
     * FreshRSS_Context::initUser(), which calls Minz_User::change(); in the web UI it is the logged-in user.
     */
    public static function currentUser(): string {
        if (class_exists('Minz_User', false)) {
            return (string)(Minz_User::name() ?? '');
        }
        return '';
    }

    /**
     * Start a fresh budget when the active user changed since the last call. app/actualize_script.php
     * refreshes all users one after the other in one PHP process (static state survives the switch,
     * extensions are re-initialised per user), so without this the first user used up everyone's budget.
     */
    public static function syncUser(): void {
        $user = self::currentUser();
        if (self::$budgetUser === $user) {
            return;
        }
        // Fallback: the previous user's summary was not logged yet (no feeds_after_actualize hook)
        if (!empty(self::$stats)) {
            self::logSummary();
        }
        self::$budgetUser = $user;
        self::$spent = 0.0;
        self::$budgetLogged = false;
        self::$contentBudgetLogged = false;
    }

    /** The active user's time budget in seconds: setting TranslationTimeBudget, default TIME_BUDGET_SECONDS. */
    public static function timeBudget(): float {
        if (self::$timeBudgetOverride !== null) {
            return self::$timeBudgetOverride;
        }
        $conf = FreshRSS_Context::$user_conf;
        $value = ($conf !== null && $conf->hasParam('TranslationTimeBudget')) ? $conf->TranslationTimeBudget : null;
        return (float)self::normalizeTimeBudget($value);
    }

    /** Whole seconds between 1 and MAX_TIME_BUDGET_SECONDS; anything else (missing, 0, text) gives the default. */
    public static function normalizeTimeBudget($value): int {
        $seconds = is_numeric($value) ? (int)$value : 0;
        if ($seconds < 1) {
            return self::TIME_BUDGET_SECONDS;
        }
        return min($seconds, self::MAX_TIME_BUDGET_SECONDS);
    }

    /** Add time spent on translation (requests, retries, backoff) to the active user's budget. */
    public static function addSpent(float $seconds): void {
        self::syncUser();
        self::$spent += max(0.0, $seconds);
    }

    /** Seconds the active user has spent translating in this run. */
    public static function spent(): float {
        self::syncUser();
        return self::$spent;
    }

    /**
     * True once the active user has spent their time budget on translation requests in this run; logs once per user.
     * Only time inside translation requests counts, not the time FreshRSS spends fetching feeds.
     */
    public static function budgetExceeded(): bool {
        $budget = self::timeBudget();
        if (self::spent() < $budget) {
            return false;
        }
        if (!self::$budgetLogged) {
            self::$budgetLogged = true;
            $user = self::$budgetUser !== '' && self::$budgetUser !== null ? ' for ' . self::$budgetUser : '';
            self::log('translation time budget of ' . self::formatSeconds($budget) . ' s used up' . $user
                . '; skipping translations for the rest of this refresh');
        }
        return true;
    }

    /**
     * True once the active user has used CONTENT_BUDGET_RATIO of their budget: from then on only titles
     * are translated, until the full budget is used.
     */
    public static function contentBudgetExceeded(): bool {
        $limit = self::timeBudget() * self::CONTENT_BUDGET_RATIO;
        if (self::spent() < $limit) {
            return false;
        }
        if (!self::$contentBudgetLogged) {
            self::$contentBudgetLogged = true;
            self::debug('content share of the time budget (' . self::formatSeconds($limit) . ' s) used up; translating titles only');
        }
        return true;
    }

    private static function formatSeconds(float $seconds): string {
        return rtrim(rtrim(number_format($seconds, 1, '.', ''), '0'), '.');
    }

    /**
     * Count one result for the active user's run summary. Keys: title_translated, body_translated,
     * body_same_language, budget, suspended, too_long, failed.
     */
    public static function count(string $key): void {
        self::syncUser();
        self::$stats[$key] = (self::$stats[$key] ?? 0) + 1;
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            // Fallback for refreshes that do not end with feeds_after_actualize (e.g. the web UI's
            // per-feed requests, which commit later in a separate request).
            register_shutdown_function(static function (): void {
                try {
                    self::flushSummary(false);
                } catch (\Throwable $e) {
                    // never let logging break shutdown
                }
            });
        }
    }

    /**
     * Log the active user's summary line and reset the counters. With $evenIfEmpty false, nothing is
     * logged when nothing was counted (used in the web UI and by the shutdown fallback).
     */
    public static function flushSummary(bool $evenIfEmpty): void {
        self::syncUser();
        if (empty(self::$stats) && !$evenIfEmpty) {
            return;
        }
        self::logSummary();
    }

    /** @return string e.g. "41 titles and 12 bodies translated, 4 bodies skipped (same language), 0 skipped (budget), 1 failed" */
    public static function summaryText(): string {
        $n = static function (string $key): int {
            return self::$stats[$key] ?? 0;
        };
        $text = $n('title_translated') . ' titles and ' . $n('body_translated') . ' bodies translated, '
            . $n('body_same_language') . ' bodies skipped (same language), '
            . $n('budget') . ' skipped (budget), ' . $n('failed') . ' failed';
        // Rare cases only when they happened, to keep the line short
        if ($n('suspended') > 0) {
            $text .= ', ' . $n('suspended') . ' skipped (service suspended)';
        }
        if ($n('too_long') > 0) {
            $text .= ', ' . $n('too_long') . ' bodies skipped (too long)';
        }
        return $text;
    }

    private static function logSummary(): void {
        $user = self::$budgetUser !== null && self::$budgetUser !== '' ? self::$budgetUser : 'unknown user';
        self::log($user . ': ' . self::summaryText());
        self::$stats = [];
    }

    /** Test-only: reset breaker and budget state. */
    public static function resetState(): void {
        self::$failures = [];
        self::$suspended = [];
        self::$requested = [];
        self::$timeoutsOverride = null;
        self::$budgetUser = null;
        self::$spent = 0.0;
        self::$budgetLogged = false;
        self::$contentBudgetLogged = false;
        self::$timeBudgetOverride = null;
        self::$stats = [];
    }

    /** Test-only: use this budget instead of the user setting (null = use the setting again). */
    public static function setTimeBudgetForTesting(?float $seconds): void {
        self::$timeBudgetOverride = $seconds;
    }

    /**
     * True when $detected (as reported by a service) is the same language as $target, comparing the
     * primary language subtag only: "en" = "en-US", "zh" = "zh-Hans", "pt" = "pt-BR".
     */
    public static function isSameLanguage(?string $detected, ?string $target): bool {
        $primary = static function (?string $code): string {
            return strtolower((string)preg_replace('/[-_].*$/', '', trim((string)$code)));
        };
        $d = $primary($detected);
        return $d !== '' && $d !== 'auto' && $d === $primary($target);
    }

    /** Test-only: shorter [title, content] timeouts in seconds (null = use the class constants). */
    public static function setTimeoutsForTesting(?float $title, ?float $content = null): void {
        self::$timeoutsOverride = $title === null ? null : [$title, $content ?? $title];
    }

    /** One-line, at most $max characters (plus an ellipsis) version of $text for debug logs. */
    public static function snippet(?string $text, int $max = 200): string {
        $text = preg_replace('/\s+/u', ' ', (string)$text) ?? (string)$text;
        if (mb_strlen($text, 'UTF-8') > $max) {
            return mb_substr($text, 0, $max, 'UTF-8') . '…';
        }
        return $text;
    }

    /**
     * @param bool $isHtml true for HTML content. Only LibreTranslate has a documented HTML mode
     *                     (format=html); Google (gtx) and DeepLX receive the text unchanged.
     * @return string translated text, or '' on failure (reason in $lastError / $lastStatus)
     */
    public function translate($text, $targetLang = 'zh', $isHtml = false) {
        $this->lastError = '';
        $this->lastStatus = 0;
        $this->lastCurlErrno = 0;
        $this->lastDetectedLanguage = null;
        $this->requestTimeout = self::timeoutFor((bool)$isHtml);
        switch ($this->serviceType) {
            case 'deeplx':
                return $this->translateWithDeeplx($text, $targetLang);
            case 'libre':
                return $this->translateWithLibre($text, $targetLang, $isHtml);
            default:
                return $this->translateWithGoogle($text, $targetLang);
        }
    }

    /**
     * Shared HTTP helper for all services (cURL; file_get_contents' http:// wrapper is not
     * reliably available in every FreshRSS/PHP-FPM context).
     *
     * @param string $method 'GET' or 'POST'
     * @param string[] $headers raw header lines, e.g. 'Content-Type: application/json'
     * @param float $timeout total timeout in seconds (the connect timeout stays 3 s)
     * @return array{status:int, body:?string, error:string, errno:int} status 0 + non-empty error on transport failure
     */
    public static function httpRequest(string $method, string $url, ?string $body = null, array $headers = [],
                                       float $timeout = self::TITLE_TIMEOUT_SECONDS): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => null, 'error' => 'curl_init failed', 'errno' => 0];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT_MS => (int)round($timeout * 1000),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if (strtoupper($method) === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? '');
        }
        $result = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $result === false ? curl_error($ch) : '';
        $errno = $result === false ? curl_errno($ch) : 0;
        // No curl_close(): a no-op since PHP 8.0 and deprecated in 8.5; the handle is freed when $ch goes out of scope.
        return [
            'status' => $status,
            'body' => is_string($result) ? $result : null,
            'error' => $error,
            'errno' => $errno,
        ];
    }

    /**
     * Send a request through httpRequest() and decode the JSON response.
     * On failure returns null and sets $lastError to a short, text-free reason.
     *
     * @param string|null $debugBody request body as it may appear in debug logs (secrets removed)
     */
    private function requestJson(string $method, string $url, ?string $body, array $headers, ?string $debugBody = null): ?array {
        $service = (string)$this->serviceType;
        self::debug($service . ' request ' . $method . ' ' . self::snippet($url));
        if ($body !== null) {
            self::debug($service . ' request body: ' . self::snippet($debugBody ?? $body));
        }

        $res = self::httpRequest($method, $url, $body, $headers, $this->requestTimeout);
        $this->lastStatus = $res['status'];
        $this->lastCurlErrno = $res['errno'];
        self::debug($service . ' response HTTP ' . $res['status'] . ': ' . self::snippet($res['body']));

        if ($res['error'] !== '') {
            $this->lastError = 'cURL error: ' . $res['error'];
            return null;
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            $this->lastError = 'HTTP ' . $res['status'];
            return null;
        }
        $data = json_decode((string)$res['body'], true);
        if (!is_array($data)) {
            $this->lastError = 'invalid JSON response';
            return null;
        }
        return $data;
    }

    private function translateWithLibre($text, $targetLang, $isHtml = false) {
        if (empty($text)) {
            return '';
        }

        $apiUrl = rtrim((string)$this->libreBaseUrl, '/') . '/translate';

        $postData = array(
            'q' => $text,
            'source' => 'auto',
            'target' => $targetLang,
            'format' => $isHtml ? 'html' : 'text'
        );

        if (!empty($this->libreApiKey)) {
            $postData['api_key'] = $this->libreApiKey;
        }

        $jsonData = (string)json_encode($postData);
        $debugData = isset($postData['api_key'])
            ? (string)json_encode(array_merge($postData, ['api_key' => '***']))
            : $jsonData;

        $response = $this->requestJson('POST', $apiUrl, $jsonData, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($jsonData),
        ], $debugData);
        if ($response === null) {
            return '';
        }

        if (isset($response['translatedText']) && is_string($response['translatedText']) && $response['translatedText'] !== '') {
            // With source=auto, LibreTranslate reports {"detectedLanguage": {"confidence": 90, "language": "fa"}}
            if (isset($response['detectedLanguage']['language']) && is_string($response['detectedLanguage']['language'])) {
                $this->lastDetectedLanguage = $response['detectedLanguage']['language'];
            }
            return mb_convert_encoding($response['translatedText'], 'UTF-8', 'UTF-8');
        }
        $this->lastError = isset($response['error']) ? 'API error' : 'unexpected response structure';
        return '';
    }

    private function translateWithGoogle($text, $targetLang) {
        $translatedText = '';

        $queryParams = http_build_query([
            'client' => 'gtx',
            'sl' => 'auto',
            'tl' => $targetLang,
            'dt' => 't',
            'q' => $text,
        ]);

        $url = $this->googleBaseUrl . '?' . $queryParams;

        $response = $this->requestJson('GET', $url, null, [
            'Content-Type: application/x-www-form-urlencoded',
        ]);
        if ($response === null) {
            return '';
        }

        // $response[0] is a list of segments (roughly one per sentence): [translated, original, ...].
        // Join all of them; taking only [0][0][0] truncated multi-sentence text to its first segment.
        if (isset($response[0]) && is_array($response[0])) {
            foreach ($response[0] as $segment) {
                if (is_array($segment) && isset($segment[0]) && is_string($segment[0])) {
                    $translatedText .= $segment[0];
                }
            }
        }
        if ($translatedText === '') {
            $this->lastError = 'empty translation';
        } elseif (isset($response[2]) && is_string($response[2]) && $response[2] !== '') {
            // With sl=auto, gtx puts the detected source language in $response[2], e.g. "fa"
            $this->lastDetectedLanguage = $response[2];
        }

        return $translatedText;
    }

    private function translateWithDeeplx($text, $targetLang) {
        // Convert language codes to DeepL format
        $deeplTargetLang = strtoupper($targetLang);
        // Special cases for DeepL language codes
        $langMap = [
            'pt' => 'PT-BR',  // Portuguese (Brazil)
            'en' => 'EN-US',  // English (US)
            'zh' => 'ZH'      // Chinese
        ];
        if (isset($langMap[strtolower($targetLang)])) {
            $deeplTargetLang = $langMap[strtolower($targetLang)];
        }

        $postData = (string)json_encode([
            'text' => $text,
            'source_lang' => 'auto',
            'target_lang' => $deeplTargetLang
        ]);

        $response = $this->requestJson('POST', (string)$this->deeplxBaseUrl, $postData, [
            'Content-Type: application/json',
        ]);
        if ($response === null) {
            return '';
        }

        if (isset($response['data']) && is_string($response['data']) && $response['data'] !== '') {
            return $response['data'];
        }
        $this->lastError = 'empty translation (code ' . (isset($response['code']) ? (string)$response['code'] : 'n/a') . ')';
        return '';
    }
}
