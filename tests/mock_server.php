<?php
/**
 * Router for `php -S 127.0.0.1:<port> tests/mock_server.php`. Test-only, not part of the extension.
 * The first path segment picks the behaviour, so a LibreTranslate base URL of
 * http://127.0.0.1:<port>/ok makes the service POST to /ok/translate.
 * Every request is appended to the file in $MOCK_HITS_FILE as "<path>\n".
 */
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$hits = getenv('MOCK_HITS_FILE');
if (is_string($hits) && $hits !== '') {
    file_put_contents($hits, $path . "\n", FILE_APPEND | LOCK_EX);
}
$segment = explode('/', trim($path, '/'))[0];
$req = json_decode((string)file_get_contents('php://input'), true);

function json_out(int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
}

switch ($segment) {
    case 'ok':      // LibreTranslate-style success; echoes the requested format so tests can check it
        json_out(200, ['translatedText' => 'NL[' . ($req['format'] ?? '?') . ']: ' . ($req['q'] ?? ''),
            'detectedLanguage' => ['confidence' => 90, 'language' => 'en']]);
        break;
    case 'samelang': // source already in the target language (tests use target "nl")
        json_out(200, ['translatedText' => (string)($req['q'] ?? ''), 'detectedLanguage' => ['confidence' => 95, 'language' => 'nl']]);
        break;
    case 'delay':   // success after 0.6 s, for the time-budget test
        usleep(600000);
        json_out(200, ['translatedText' => 'NL: ' . ($req['q'] ?? '')]);
        break;
    case 'slowcontent': // titles answer at once, content (format=html) after 0.6 s
        if (($req['format'] ?? '') === 'html') {
            usleep(600000);
        }
        json_out(200, ['translatedText' => 'NL[' . ($req['format'] ?? '?') . ']: ' . ($req['q'] ?? '')]);
        break;
    case 'err500':
        json_out(500, ['error' => 'internal error']);
        break;
    case 'err429':
        json_out(429, ['error' => 'Too many requests']);
        break;
    case 'slow':    // longer than the default title timeout (10 s)
        sleep(12);
        json_out(200, ['translatedText' => 'too late']);
        break;
    case 'slow3':   // always 3 s (tests use 1 s title / 2 s content timeouts)
        sleep(3);
        json_out(200, ['translatedText' => 'too late']);
        break;
    case 'delay15': // success after 1.5 s: longer than the test title timeout, shorter than the test content timeout
        usleep(1500000);
        json_out(200, ['translatedText' => 'NL[' . ($req['format'] ?? '?') . ']: ' . ($req['q'] ?? '')]);
        break;
    case 'coldstart': // first request takes 3 s (model loading), later ones answer at once
        $n = is_string($hits) && $hits !== '' ? substr_count((string)file_get_contents($hits), "/coldstart/") : 0;
        if ($n <= 1) {
            sleep(3);
        }
        json_out(200, ['translatedText' => 'NL[' . ($req['format'] ?? '?') . ']: ' . ($req['q'] ?? '')]);
        break;
    case 'redirect':
        http_response_code(302);
        header('Location: /ok/translate');
        break;
    default:
        json_out(404, ['error' => 'not found']);
}
