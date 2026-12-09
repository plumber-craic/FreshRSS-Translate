<?php
class TranslateExtensionService {
    private $serviceType;
    private $deeplxBaseUrl;
    private $googleBaseUrl;
    private $libreBaseUrl;
    private $libreApiKey;

    /** @var string Short reason why the last translate() call failed ('' after a success). Never contains article text. */
    public $lastError = '';
    /** @var int HTTP status of the last request (0 = no HTTP response, e.g. connection refused or timeout). */
    public $lastStatus = 0;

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
     * @return array{status:int, body:?string, error:string} status 0 + non-empty error on transport failure
     */
    public static function httpRequest(string $method, string $url, ?string $body = null, array $headers = []): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => null, 'error' => 'curl_init failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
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
        // No curl_close(): a no-op since PHP 8.0 and deprecated in 8.5; the handle is freed when $ch goes out of scope.
        return [
            'status' => $status,
            'body' => is_string($result) ? $result : null,
            'error' => $error,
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

        $res = self::httpRequest($method, $url, $body, $headers);
        $this->lastStatus = $res['status'];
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
        }

        return $translatedText;
    }

    private function translateWithDeeplx($text, $targetLang) {
        sleep(rand(1, 3));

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
