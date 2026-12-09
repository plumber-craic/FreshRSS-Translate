<?php
class TranslateExtensionService {
    private $serviceType;
    private $deeplxBaseUrl;
    private $googleBaseUrl;
    private $libreBaseUrl;
    private $libreApiKey;

    public function __construct($serviceType) {
        $this->serviceType = $serviceType;
        $this->deeplxBaseUrl = FreshRSS_Context::$user_conf->DeeplxApiUrl;
        $this->googleBaseUrl = 'https://translate.googleapis.com/translate_a/single';
        $this->libreBaseUrl = FreshRSS_Context::$user_conf->LibreApiUrl;
        $this->libreApiKey = FreshRSS_Context::$user_conf->LibreApiKey;
    }

    /**
     * @param bool $isHtml true for HTML content. Only LibreTranslate has a documented HTML mode
     *                     (format=html); Google (gtx) and DeepLX receive the text unchanged.
     */
    public function translate($text, $targetLang = 'zh', $isHtml = false) {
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

    private function translateWithLibre($text, $targetLang, $isHtml = false) {
        if (empty($text)) {
            return '';
        }

        $apiUrl = rtrim($this->libreBaseUrl, '/') . '/translate';
        
        $postData = array(
            'q' => $text,
            'source' => 'auto',
            'target' => $targetLang,
            'format' => $isHtml ? 'html' : 'text'
        );
        
        if (!empty($this->libreApiKey)) {
            $postData['api_key'] = $this->libreApiKey;
        }

        $jsonData = json_encode($postData);
        
        error_log("LibreTranslate Request URL: " . $apiUrl);
        error_log("LibreTranslate Request Data: " . $jsonData);

        try {
            $res = self::httpRequest('POST', $apiUrl, $jsonData, [
                'Content-Type: application/json',
                'Content-Length: ' . strlen($jsonData),
            ]);
            error_log("LibreTranslate Response Status: " . $res['status']);

            if ($res['error'] !== '') {
                error_log("LibreTranslate API request failed - cURL error: " . $res['error']);
                return $text;
            }
            $result = (string)$res['body'];
            error_log("LibreTranslate Raw Response: " . $result);

            $response = json_decode($result, true);
            if ($res['status'] < 200 || $res['status'] >= 300) {
                $msg = is_array($response) && isset($response['error']) ? (string)$response['error'] : '';
                error_log("LibreTranslate API request failed - HTTP " . $res['status'] . ($msg !== '' ? ": " . $msg : ''));
                return $text;
            }
            if (json_last_error() !== JSON_ERROR_NONE) {
                error_log("LibreTranslate JSON decode error: " . json_last_error_msg());
                return $text;
            }

            if (isset($response['translatedText'])) {
                return mb_convert_encoding($response['translatedText'], 'UTF-8', 'UTF-8');
            } else if (isset($response['error'])) {
                error_log("LibreTranslate API error: " . $response['error']);
                return $text;
            } else {
                error_log("LibreTranslate API unexpected response structure: " . print_r($response, true));
                return $text;
            }
        } catch (Exception $e) {
            error_log("LibreTranslate exception: " . $e->getMessage());
            return $text;
        }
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

        try {
            $res = self::httpRequest('GET', $url, null, [
                'Content-Type: application/x-www-form-urlencoded',
            ]);
            if ($res['error'] !== '') {
                throw new Exception("Google Translate request failed: cURL error: " . $res['error']);
            }
            if ($res['status'] < 200 || $res['status'] >= 300) {
                throw new Exception("Google Translate request failed: HTTP " . $res['status']);
            }

            $response = json_decode((string)$res['body'], true);
            // $response[0] is a list of segments (roughly one per sentence): [translated, original, ...].
            // Join all of them; taking only [0][0][0] truncated multi-sentence text to its first segment.
            if (is_array($response) && isset($response[0]) && is_array($response[0])) {
                foreach ($response[0] as $segment) {
                    if (is_array($segment) && isset($segment[0]) && is_string($segment[0])) {
                        $translatedText .= $segment[0];
                    }
                }
            }
            if ($translatedText === '') {
                throw new Exception("Google Translate API returned an empty translation.");
            }
        } catch (Exception $e) {
            error_log("Error in translation: " . $e->getMessage());
        }

        return $translatedText;
    }

    private function translateWithDeeplx($text, $targetLang) {
        $translatedText = '';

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

        $postData = json_encode([
            'text' => $text,
            'source_lang' => 'auto',
            'target_lang' => $deeplTargetLang
        ]);

        try {
            $res = self::httpRequest('POST', (string)$this->deeplxBaseUrl, $postData, [
                'Content-Type: application/json',
            ]);
            if ($res['error'] !== '') {
                throw new Exception("DeeplX request failed: cURL error: " . $res['error']);
            }
            if ($res['status'] < 200 || $res['status'] >= 300) {
                throw new Exception("DeeplX request failed: HTTP " . $res['status']);
            }

            $response = json_decode((string)$res['body'], true);
            if (isset($response['data']) && !empty($response['data'])) {
                $translatedText = $response['data'];
            } else {
                throw new Exception("DeeplX API returned an empty translation. Response code: " . ($response['code'] ?? 'n/a'));
            }
        } catch (Exception $e) {
            error_log("Error in DeeplX translation: " . $e->getMessage());
        }

        return $translatedText;
    }
}