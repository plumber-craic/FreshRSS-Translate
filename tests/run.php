<?php
/**
 * CLI test for the HTTP helper, circuit breaker and per-user time budget. Not loaded by the extension.
 * Usage: php tests/run.php   (starts its own `php -S` mock server; takes ~50 s because of the timeout tests)
 */
declare(strict_types=1);

// ---- Minimal FreshRSS stubs (mirror Minz_Configuration: __get/__set/hasParam, no __isset) ----
class StubUserConf {
    private array $data;
    public function __construct(array $data) { $this->data = $data; }
    public function hasParam(string $key): bool { return isset($this->data[$key]); }
    public function __get(string $key): mixed { return $this->data[$key] ?? null; }
    public function __set(string $key, mixed $value): void {
        if ($value === null) { unset($this->data[$key]); } else { $this->data[$key] = $value; }
    }
    public function save(): bool { return true; }
}
class FreshRSS_Context { public static ?StubUserConf $user_conf = null; }
/** Like Minz_User: the cron script calls Minz_User::change() (via FreshRSS_Context::initUser()) per user. */
class Minz_User {
    public static ?string $current = 'alice';
    public static function name(): ?string { return self::$current; }
}
abstract class Minz_Extension {
    protected function registerHook(string $name, $fn): void {}
}
class StubFeed { public function __construct(private int $id) {} public function id(): int { return $this->id; } }
class StubEntry {
    public function __construct(private int $feedId, public string $t, public string $c) {}
    public function feed(): StubFeed { return new StubFeed($this->feedId); }
    public function title(): string { return $this->t; }
    public function content(): string { return $this->c; }
    public function _title(string $t): void { $this->t = $t; }
    public function _content(string $c): void { $this->c = $c; }
}
class ThrowingEntry extends StubEntry {
    public function feed(): StubFeed { throw new RuntimeException('feed lookup failed'); }
}

require __DIR__ . '/../xTranslate/lib/TranslationService.php';
require __DIR__ . '/../xTranslate/lib/TranslateController.php';
require __DIR__ . '/../xTranslate/extension.php';

// ---- Logging: capture error_log() lines in a temp file ----
$logFile = tempnam(sys_get_temp_dir(), 'xtr-log-');
$hitsFile = tempnam(sys_get_temp_dir(), 'xtr-hits-');
ini_set('log_errors', '1');
ini_set('error_log', $logFile);

function freePort(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
}

// ---- Start mock server ----
$port = freePort();
$refusedPort = freePort();   // nothing listens here
// Several workers: the /slow handler keeps sleeping after the client gave up, and must not block later tests.
$cmd = sprintf('PHP_CLI_SERVER_WORKERS=8 MOCK_HITS_FILE=%s exec %s -S 127.0.0.1:%d %s',
    escapeshellarg($hitsFile), escapeshellarg(PHP_BINARY), $port, escapeshellarg(__DIR__ . '/mock_server.php'));
$server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($server, $logFile, $hitsFile) {
    proc_terminate($server);
    @unlink($logFile);
    @unlink($hitsFile);
});
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) { usleep(100000); }
$base = "http://127.0.0.1:$port";

// ---- Helpers ----
$failed = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $failed;
    if (!$ok) { $failed++; }
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  ($detail)" : '');
}
function hits(): int { global $hitsFile; clearstatcache(); return count(array_filter(explode("\n", (string)file_get_contents($hitsFile)))); }
function resetHits(): void { global $hitsFile; file_put_contents($hitsFile, ''); }
function logLines(): array { global $logFile; clearstatcache(); return array_values(array_filter(array_map(
    fn($l) => preg_replace('/^\[[^\]]*\] /', '', $l), explode("\n", (string)file_get_contents($logFile)))));
}
function resetLog(): void { global $logFile; file_put_contents($logFile, ''); }
function countLog(string $needle): int { return count(array_filter(logLines(), fn($l) => str_contains($l, $needle))); }
function useLibre(string $url, array $extra = []): void {
    FreshRSS_Context::$user_conf = new StubUserConf(array_merge([
        'TranslateService' => 'libre', 'LibreApiUrl' => $url, 'LibreApiKey' => '',
        'DeeplxApiUrl' => '', 'TargetLanguage' => 'nl', 'TranslateTitles' => [20 => '1'],
    ], $extra));
}
function fresh(): void { TranslateExtensionService::resetState(); resetHits(); resetLog(); }

// =====================================================================
echo "PHP " . PHP_VERSION . ", mock server on port $port, refused port $refusedPort\n\n";

echo "1. HTTP helper (TranslateExtensionService::httpRequest)\n";
$body = json_encode(['q' => 'Hello', 'source' => 'auto', 'target' => 'nl', 'format' => 'text']);
$h = ['Content-Type: application/json'];

$r = TranslateExtensionService::httpRequest('POST', "$base/ok/translate", $body, $h);
check('200 + JSON', $r['status'] === 200 && $r['error'] === '' && (json_decode((string)$r['body'], true)['translatedText'] ?? '') === 'NL[text]: Hello',
    "status {$r['status']}, body {$r['body']}");

$r = TranslateExtensionService::httpRequest('POST', "$base/err500/translate", $body, $h);
check('HTTP 500', $r['status'] === 500 && $r['error'] === '', "status {$r['status']}");

$r = TranslateExtensionService::httpRequest('POST', "$base/err429/translate", $body, $h);
check('HTTP 429', $r['status'] === 429 && $r['error'] === '', "status {$r['status']}");

$r = TranslateExtensionService::httpRequest('POST', "http://127.0.0.1:$refusedPort/translate", $body, $h);
check('connection refused', $r['status'] === 0 && $r['errno'] === CURLE_COULDNT_CONNECT && $r['error'] !== '',
    "errno {$r['errno']}, error \"{$r['error']}\"");

$r = TranslateExtensionService::httpRequest('GET', "$base/redirect", null, []);
check('redirect followed', $r['status'] === 200 && str_contains((string)$r['body'], 'translatedText'), "status {$r['status']}");

$t0 = microtime(true);
$r = TranslateExtensionService::httpRequest('POST', "$base/slow/translate", $body, $h);
$dt = microtime(true) - $t0;
check('slow endpoint times out after ~10 s', $r['status'] === 0 && $r['errno'] === CURLE_OPERATION_TIMEDOUT && $dt >= 9.5 && $dt < 11.5,
    sprintf('errno %d, %.1f s, error "%s"', $r['errno'], $dt, $r['error']));

// =====================================================================
echo "\n2. Translation via controller (LibreTranslate)\n";
fresh();
useLibre("$base/ok");
$c = new TranslateExtensionController();
check('title sent as format=text', $c->translate('Hello', 'nl', false, 20) === 'NL[text]: Hello');
check('content sent as format=html', $c->translate('<p>Hello</p>', 'nl', true, 20) === 'NL[html]: <p>Hello</p>');
check('no log lines on success (DebugLogging off)', logLines() === [], json_encode(logLines()));

fresh();
useLibre("$base/ok", ['DebugLogging' => '1', 'LibreApiKey' => 'SECRET-KEY']);
$c->translate(str_repeat('word ', 200), 'nl', false, 20);
$lines = logLines();
$maxLen = max(array_map('mb_strlen', $lines));
check('DebugLogging on: request/response logged', countLog('[debug] libre request POST') === 1 && countLog('[debug] libre response HTTP 200') === 1);
check('debug snippets truncated (≤200 chars + prefix)', $maxLen < 260, "longest line $maxLen chars");
resetLog();
$c->translate('Hi', 'nl', false, 20);
check('API key masked in debug log', countLog('SECRET-KEY') === 0 && countLog('"api_key":"***"') === 1);

// =====================================================================
echo "\n3. Circuit breaker\n";
fresh();
useLibre("$base/err500");
$results = [];
for ($i = 1; $i <= 5; $i++) { $results[] = $c->translate("Title $i", 'nl', false, 20); }
check('HTTP 500: original text returned every time', $results === ['Title 1', 'Title 2', 'Title 3', 'Title 4', 'Title 5']);
check('HTTP 500: 3 calls x (1 + 1 retry) = 6 requests, then none', hits() === 6, 'requests: ' . hits());
check('HTTP 500: "suspended" logged exactly once', countLog('suspended for the rest of this run after 3 consecutive failures') === 1);
check('HTTP 500: failure lines are short and text-free', countLog('xTranslate: libre HTTP 500 (feed 20)') === 6 && countLog('Title') === 0);
echo "     log:\n"; foreach (logLines() as $l) { echo "       $l\n"; }

fresh();
useLibre("$base/ok");
check('other Libre URL in same process is not suspended', $c->translate('Hello', 'nl', false, 20) === 'NL[text]: Hello');

fresh();
useLibre("$base/err429");
$c->translate('A', 'nl', false, 20);
$c->translate('B', 'nl', false, 20);
check('HTTP 429: no retry, suspended after first call', hits() === 1 && countLog('suspended for the rest of this run after HTTP 429') === 1, 'requests: ' . hits());

fresh();
useLibre("http://127.0.0.1:$refusedPort");
for ($i = 1; $i <= 4; $i++) { $c->translate("T$i", 'nl', false, 20); }
check('connection refused: 1 retry each, trips after 3 calls', hits() === 0 && countLog('cURL error') === 6 && countLog('suspended') === 1,
    countLog('cURL error') . ' failure lines');
echo "     first log line: " . (logLines()[0] ?? '') . "\n";

fresh();
useLibre("$base/slow");
$t0 = microtime(true);
$out = $c->translate('Slow title', 'nl', false, 20);
$dt = microtime(true) - $t0;
check('first-request timeout: retried once (cold start), original text', $out === 'Slow title' && hits() === 2 && $dt >= 19.5 && $dt < 22,
    sprintf('%d requests, %.1f s', hits(), $dt));
check('first-request timeout: retry logged', countLog('first request of this run timed out, retrying once') === 1);
resetHits();
$t0 = microtime(true);
$out = $c->translate('Slow title 2', 'nl', false, 20);
$dt = microtime(true) - $t0;
check('later timeout: not retried (1 request, ~10 s)', $out === 'Slow title 2' && hits() === 1 && $dt < 11.5, sprintf('%.1f s', $dt));

// =====================================================================
echo "\n3b. Timeouts per type, cold start (test timeouts: title 1 s, content 2 s)\n";
check('defaults: title 10 s, content 30 s', TranslateExtensionService::TITLE_TIMEOUT_SECONDS === 10
    && TranslateExtensionService::CONTENT_TIMEOUT_SECONDS === 30);

fresh();
TranslateExtensionService::setTimeoutsForTesting(1.0, 2.0);
useLibre("$base/delay15");
$content = $c->translate('<p>Body</p>', 'nl', true, 20);
$title = $c->translate('Title', 'nl', false, 20);
check('1.5 s response: content (2 s timeout) OK, title (1 s timeout) times out', $content === 'NL[html]: <p>Body</p>' && $title === 'Title'
    && hits() === 2 && countLog('Operation timed out') === 1, 'requests: ' . hits());

fresh();
TranslateExtensionService::setTimeoutsForTesting(1.0, 2.0);
useLibre("$base/coldstart");
$t0 = microtime(true);
$out = $c->translate('Title', 'nl', false, 20);
$dt = microtime(true) - $t0;
check('cold start: first request times out, retry succeeds', $out === 'NL[text]: Title' && hits() === 2, sprintf('%d requests, %.1f s', hits(), $dt));
check('cold start: logged as timeout + retry, not suspended', countLog('Operation timed out') === 1
    && countLog('retrying once') === 1 && countLog('suspended') === 0, json_encode(logLines()));
check('cold start: retry time counts towards the budget', TranslateExtensionService::spent() >= 1.4, sprintf('spent %.2f s', TranslateExtensionService::spent()));

fresh();
TranslateExtensionService::setTimeoutsForTesting(1.0, 2.0);
useLibre("$base/slow3");
for ($i = 1; $i <= 4; $i++) { $c->translate("T$i", 'nl', false, 20); }
check('always slow: first call 2 requests, then 1 each, suspended after 3 calls', hits() === 4 && countLog('suspended') === 1
    && countLog('retrying once') === 1, 'requests: ' . hits());

// =====================================================================
echo "\n4. Time budget\n";
fresh();
useLibre("$base/delay");
TranslateExtensionService::setTimeBudgetForTesting(1.0);
$out = [];
for ($i = 1; $i <= 5; $i++) { $out[] = $c->translate("T$i", 'nl', false, 20); }
check('translations stop once 1 s budget is used up', $out === ['NL: T1', 'NL: T2', 'T3', 'T4', 'T5'], json_encode($out));
check('no requests after budget exceeded', hits() === 2, 'requests: ' . hits());
check('budget used up logged once, with user name', countLog('time budget of 1 s used up for alice') === 1, logLines()[0] ?? '');
check('TIME_BUDGET_SECONDS default is 60', TranslateExtensionService::TIME_BUDGET_SECONDS === 60);

// The cron script refreshes all users in one process: a new user gets a fresh budget.
resetHits();
Minz_User::$current = 'bob';
$out = [];
for ($i = 1; $i <= 3; $i++) { $out[] = $c->translate("T$i", 'nl', false, 20); }
check('user switch: next user gets a fresh budget', $out === ['NL: T1', 'NL: T2', 'T3'] && hits() === 2, json_encode($out));
check('user switch: budget logged again for the new user', countLog('time budget of 1 s used up for bob') === 1);
Minz_User::$current = 'alice';

fresh();
useLibre("$base/err500");
for ($i = 1; $i <= 3; $i++) { $c->translate("T$i", 'nl', false, 20); }
Minz_User::$current = 'bob';
resetHits();
$c->translate('T4', 'nl', false, 20);
check('user switch: circuit breaker stays per process', hits() === 0 && countLog('suspended') === 1, 'requests: ' . hits());
Minz_User::$current = 'alice';

fresh();
useLibre("$base/delay", ['TranslationTimeBudget' => '1']);
$out = [];
for ($i = 1; $i <= 4; $i++) { $out[] = $c->translate("T$i", 'nl', false, 20); }
check('setting TranslationTimeBudget=1 is used', $out === ['NL: T1', 'NL: T2', 'T3', 'T4'], json_encode($out));
check('TranslationTimeBudget: missing/0/text -> 60, capped at 900',
    TranslateExtensionService::normalizeTimeBudget(null) === 60 && TranslateExtensionService::normalizeTimeBudget(0) === 60
    && TranslateExtensionService::normalizeTimeBudget('abc') === 60 && TranslateExtensionService::normalizeTimeBudget('120') === 120
    && TranslateExtensionService::normalizeTimeBudget(5000) === 900);

fresh();
useLibre("$base/slowcontent");
TranslateExtensionService::setTimeBudgetForTesting(2.0);
$ext = (new ReflectionClass('TranslateExtension'))->newInstanceWithoutConstructor();
$titles = 0; $bodies = 0;
for ($i = 1; $i <= 10; $i++) {
    $e = $ext->translateEntry(new StubEntry(20, "Title $i", "<p>Body $i</p>"));
    $titles += (int)str_starts_with($e->t, 'NL[text]');
    $bodies += (int)str_starts_with($e->c, 'NL[html]');
}
check('slow content, 2 s budget: bodies stop at the 50% reserve, all 10 titles still translated',
    $titles === 10 && $bodies === 2 && hits() === 12, "titles $titles, bodies $bodies, requests " . hits()
    . sprintf(', spent %.2f s', TranslateExtensionService::spent()));
check('CONTENT_BUDGET_RATIO is 0.5', TranslateExtensionService::CONTENT_BUDGET_RATIO === 0.5);

// =====================================================================
echo "\n5. Entry hook never throws, content setting\n";
fresh();
useLibre("$base/ok");
$ext = (new ReflectionClass('TranslateExtension'))->newInstanceWithoutConstructor();
$e = $ext->translateEntry(new StubEntry(20, 'Hello', '<p>Body</p>'));
check('title + content translated (TranslateContent missing = ON)', $e->t === 'NL[text]: Hello' && $e->c === 'NL[html]: <p>Body</p>');

fresh();
useLibre("$base/ok", ['TranslateContent' => '0']);
$e = $ext->translateEntry(new StubEntry(20, 'Hello', '<p>Body</p>'));
check('TranslateContent=0: content untouched', $e->t === 'NL[text]: Hello' && $e->c === '<p>Body</p>');

fresh();
useLibre("$base/ok");
$big = '<p>' . str_repeat('x', TranslateExtension::MAX_CONTENT_CHARS) . '</p>';
$e = $ext->translateEntry(new StubEntry(20, 'Hello', $big));
check('content over 20,000 chars untouched, no request for it', $e->c === $big && hits() === 1, 'requests: ' . hits());

fresh();
useLibre("$base/ok");
$entry = new ThrowingEntry(20, 'Hello', 'Body');
$e = $ext->translateEntry($entry);
check('exception inside hook: entry returned unchanged', $e === $entry && $e->t === 'Hello' && countLog('unexpected RuntimeException in entry hook') === 1,
    logLines()[0] ?? '');

fresh();
useLibre("$base/ok", ['TargetLanguage' => ['not', 'a', 'string']]);
$e = $ext->translateEntry(new StubEntry(20, 'Hello', 'Body'));
check('TypeError inside translation: original text kept', $e->t === 'Hello' && countLog('unexpected TypeError in translation') >= 1,
    logLines()[0] ?? '');

fresh();
useLibre("$base/samelang");
$e = $ext->translateEntry(new StubEntry(20, 'Nederlandse titel', '<p>Nederlandse tekst</p>'));
check('detectedLanguage = target: content not requested (1 request), no failure logged',
    $e->c === '<p>Nederlandse tekst</p>' && hits() === 1 && logLines() === [], 'requests: ' . hits() . ' ' . json_encode(logLines()));
fresh();
useLibre("$base/ok");
$e = $ext->translateEntry(new StubEntry(20, 'English title', '<p>Body</p>'));
check('detectedLanguage != target: content translated', $e->c === 'NL[html]: <p>Body</p>' && hits() === 2);
check('language match uses the primary subtag', TranslateExtensionService::isSameLanguage('en', 'en-US')
    && TranslateExtensionService::isSameLanguage('zh-Hans', 'zh') && TranslateExtensionService::isSameLanguage('NL', 'nl')
    && !TranslateExtensionService::isSameLanguage('auto', 'auto') && !TranslateExtensionService::isSameLanguage(null, 'nl')
    && !TranslateExtensionService::isSameLanguage('fa', 'nl'));

fresh();
FreshRSS_Context::$user_conf = new StubUserConf(['TranslateService' => 'google', 'TargetLanguage' => 'nl',
    'TranslateTitles' => [20 => '1'], 'DebugLogging' => '1']);
$long = '<p>' . str_repeat('x', TranslateExtensionController::GOOGLE_MAX_CONTENT_CHARS) . '</p>';
$t0 = microtime(true);
$out = $c->translate($long, 'nl', true, 20);
check('google: content over 5,000 chars not sent, original kept', $out === $long
    && countLog('google: content too long') === 1 && countLog('google request') === 0 && microtime(true) - $t0 < 1);

// =====================================================================
echo "\n6. Run summary (one line per user)\n";
fresh();
Minz_User::$current = 'luuk';
useLibre("$base/ok");
TranslateExtensionService::setTimeBudgetForTesting(1.5);
$ext->translateEntry(new StubEntry(20, 'One', '<p>A</p>'));        // title + body
$ext->translateEntry(new StubEntry(20, 'Two', '<p>B</p>'));        // title + body
$ext->translateEntry(new StubEntry(20, 'Three', ''));              // title only, empty body not counted
$ext->translateEntry(new StubEntry(20, 'Four', '<p>' . str_repeat('x', TranslateExtension::MAX_CONTENT_CHARS) . '</p>'));  // body too long
FreshRSS_Context::$user_conf->LibreApiUrl = "$base/samelang";
$ext->translateEntry(new StubEntry(20, 'Vijf', '<p>Tekst</p>'));   // body skipped: same language
FreshRSS_Context::$user_conf->LibreApiUrl = "$base/delay";       // 0.6 s each: 1.2 s > 0.75 s content reserve
$ext->translateEntry(new StubEntry(20, 'Six', '<p>C</p>'));        // title + body (spent 1.2 s)
$ext->translateEntry(new StubEntry(20, 'Seven', '<p>D</p>'));      // title (spent 1.8 s), body: budget
$ext->translateEntry(new StubEntry(20, 'Eight', '<p>E</p>'));      // title: budget, body: budget
FreshRSS_Context::$user_conf->LibreApiUrl = "$base/err429";
TranslateExtensionService::setTimeBudgetForTesting(60.0);
$ext->translateEntry(new StubEntry(20, 'Nine', '<p>F</p>'));       // title failed (429, suspends), body: suspended
resetLog();
$ext->logRunSummary([], 0);
$expected = 'xTranslate: luuk: 7 titles and 3 bodies translated, 1 bodies skipped (same language), 3 skipped (budget), 1 failed'
    . ', 1 skipped (service suspended), 1 bodies skipped (too long)';
check('summary line counts every outcome', logLines() === [$expected], logLines()[0] ?? '(none)');
echo "     " . (logLines()[0] ?? '') . "\n";
resetLog();
$ext->logRunSummary([], 0);
check('CLI: summary logged even when nothing was translated', logLines() === ['xTranslate: luuk: 0 titles and 0 bodies translated, 0 bodies skipped (same language), 0 skipped (budget), 0 failed'],
    logLines()[0] ?? '(none)');

// Cron: user switch without the hook in between flushes the previous user's summary first
fresh();
useLibre("$base/ok");
Minz_User::$current = 'luuk';
$ext->translateEntry(new StubEntry(20, 'One', ''));
Minz_User::$current = 'pbooknotes';
$ext->translateEntry(new StubEntry(20, 'Two', ''));
$ext->translateEntry(new StubEntry(20, 'Three', ''));
$ext->logRunSummary([], 0);
check('user switch: each user gets their own line', logLines() === [
    'xTranslate: luuk: 1 titles and 0 bodies translated, 0 bodies skipped (same language), 0 skipped (budget), 0 failed',
    'xTranslate: pbooknotes: 2 titles and 0 bodies translated, 0 bodies skipped (same language), 0 skipped (budget), 0 failed',
], json_encode(logLines()));
Minz_User::$current = 'alice';

echo "\n" . ($failed === 0 ? "ALL TESTS PASSED" : "$failed TEST(S) FAILED") . "\n";
exit($failed === 0 ? 0 : 1);
