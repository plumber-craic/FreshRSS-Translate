<?php
require_once(__DIR__ . '/lib/TranslateController.php');
require_once(__DIR__ . '/lib/TranslationService.php');

class TranslateExtension extends Minz_Extension {
    private const ApiUrl = 'http://localhost:1188/translate';
    /** Content longer than this (in characters) is left untranslated. */
    public const MAX_CONTENT_CHARS = 20000;

    public function init() {
        if (!extension_loaded('mbstring')) {
            error_log('xTranslate: requires the PHP mbstring extension');
        }
        
        if (php_sapi_name() == 'cli') {
            if (!FreshRSS_Context::$user_conf) {
                $username = 'default';
                FreshRSS_Context::$user_conf = new FreshRSS_UserConfiguration($username);
                FreshRSS_Context::$user_conf->load();
            }
        }
        
        $this->registerHook('feed_before_insert', array($this, 'addTranslationOption'));
        $this->registerHook('entry_before_insert', array($this, 'translateEntry'));
        // Fires once at the end of a user's refresh: in cron after each user, in the web UI in the final commit request
        $this->registerHook('feeds_after_actualize', array($this, 'logRunSummary'));

        if (is_null(FreshRSS_Context::$user_conf->TranslateService)) {
            FreshRSS_Context::$user_conf->TranslateService = 'google';
        }
        
        if (is_null(FreshRSS_Context::$user_conf->TargetLanguage)) {
            FreshRSS_Context::$user_conf->TargetLanguage = 'en';
        }

        if (is_null(FreshRSS_Context::$user_conf->DeeplxApiUrl)) {
            FreshRSS_Context::$user_conf->DeeplxApiUrl = self::ApiUrl;
        }

        if (is_null(FreshRSS_Context::$user_conf->LibreApiUrl)) {
            FreshRSS_Context::$user_conf->LibreApiUrl = 'http://localhost:5000';
        }

        if (is_null(FreshRSS_Context::$user_conf->LibreApiKey)) {
            FreshRSS_Context::$user_conf->LibreApiKey = '';
        }

        FreshRSS_Context::$user_conf->save();
    }

    public function handleConfigureAction() {
        if (Minz_Request::isPost()) {
            // Typed replacements for the deprecated Minz_Request::param(). Like param(), paramString()
            // and paramArray() HTML-escape by default; keep that, because stored values were always
            // escaped and configure.phtml prints them without escaping again.
            FreshRSS_Context::$user_conf->TranslateService = self::postedString('TranslateService', 'google');
            FreshRSS_Context::$user_conf->TargetLanguage = self::postedString('TargetLanguageCode', 'en');
            FreshRSS_Context::$user_conf->TranslateTitles = Minz_Request::paramArray('TranslateTitles');
            FreshRSS_Context::$user_conf->DeeplxApiUrl = self::postedString('DeeplxApiUrl', self::ApiUrl);
            FreshRSS_Context::$user_conf->LibreApiUrl = self::postedString('LibreApiUrl', 'http://localhost:5000');
            FreshRSS_Context::$user_conf->LibreApiKey = self::postedString('LibreApiKey', '');

            // Unchecked checkboxes are not posted, so store an explicit '0'.
            FreshRSS_Context::$user_conf->TranslateContent = Minz_Request::paramBoolean('TranslateContent') ? '1' : '0';
            FreshRSS_Context::$user_conf->DebugLogging = Minz_Request::paramBoolean('DebugLogging') ? '1' : '0';
            FreshRSS_Context::$user_conf->TranslationTimeBudget = TranslateExtensionService::normalizeTimeBudget(
                Minz_Request::paramInt('TranslationTimeBudget'));

            if (!FreshRSS_Context::$user_conf->save()) {
                TranslateExtensionService::log('failed to save configuration');
            }
        }
    }

    public function handleUninstallAction() {
        if (isset(FreshRSS_Context::$user_conf->TranslateService)) {
            unset(FreshRSS_Context::$user_conf->TranslateService);
        }
        if (isset(FreshRSS_Context::$user_conf->TargetLanguage)) {
            unset(FreshRSS_Context::$user_conf->TargetLanguage);
        }
        if (isset(FreshRSS_Context::$user_conf->TranslateTitles)) {
            unset(FreshRSS_Context::$user_conf->TranslateTitles);
        }
        if (isset(FreshRSS_Context::$user_conf->DeeplxApiUrl)) {
            unset(FreshRSS_Context::$user_conf->DeeplxApiUrl);
        }
        if (isset(FreshRSS_Context::$user_conf->LibreApiUrl)) {
            unset(FreshRSS_Context::$user_conf->LibreApiUrl);
        }
        if (isset(FreshRSS_Context::$user_conf->LibreApiKey)) {
            unset(FreshRSS_Context::$user_conf->LibreApiKey);
        }
        if (FreshRSS_Context::$user_conf->hasParam('TranslateContent')) {
            FreshRSS_Context::$user_conf->TranslateContent = null;
        }
        if (FreshRSS_Context::$user_conf->hasParam('DebugLogging')) {
            FreshRSS_Context::$user_conf->DebugLogging = null;
        }
        if (FreshRSS_Context::$user_conf->hasParam('TranslationTimeBudget')) {
            FreshRSS_Context::$user_conf->TranslationTimeBudget = null;
        }
        FreshRSS_Context::$user_conf->save();
    }

    public function translateEntry($entry) {
        // A translation problem must never break feed refresh: always hand the entry back.
        try {
            return $this->doTranslateEntry($entry);
        } catch (\Throwable $e) {
            TranslateExtensionService::log('unexpected ' . get_class($e) . ' in entry hook at ' . basename($e->getFile()) . ':' . $e->getLine() . '; entry left untranslated');
            return $entry;
        }
    }

    private function doTranslateEntry($entry) {
        if (php_sapi_name() == 'cli') {
            if (!FreshRSS_Context::$user_conf) {
                $usernames = $this->listUsers();
                foreach ($usernames as $username) {
                    FreshRSS_Context::$user_conf = new FreshRSS_UserConfiguration($username);
                    FreshRSS_Context::$user_conf->load();
                    break;
                }
            }
        }
        
        $feedId = $entry->feed()->id();
        $targetLang = FreshRSS_Context::$user_conf->TargetLanguage ?? 'en';

        if (!isset(FreshRSS_Context::$user_conf->TranslateTitles[$feedId]) ||
            FreshRSS_Context::$user_conf->TranslateTitles[$feedId] != '1') {
            return $entry;
        }

        $translateController = new TranslateExtensionController();
        $translatedTitle = $translateController->translate($entry->title(), $targetLang, false, $feedId);
        self::countOutcome($translateController->lastOutcome, 'title');
        if (!empty($translatedTitle)) {
            $entry->_title($translatedTitle);
        }
        // Language the service detected in the title (LibreTranslate, Google), used to skip the body below
        $titleLanguage = $translateController->lastDetectedLanguage;

        // Also translate content for enabled feeds, unless the user turned content translation off
        if (!self::isContentTranslationEnabled()) {
            return $entry;
        }
        $content = $entry->content();
        if (trim($content) === '') {
            // Nothing to translate
        } elseif (TranslateExtensionService::isSameLanguage($titleLanguage, $targetLang)) {
            TranslateExtensionService::count('body_same_language');
            TranslateExtensionService::debug('title detected as ' . $titleLanguage . ' (= target), not translating content (feed ' . $feedId . ')');
        } elseif (mb_strlen($content, 'UTF-8') > self::MAX_CONTENT_CHARS) {
            TranslateExtensionService::count('too_long');
            TranslateExtensionService::debug('content too long (' . mb_strlen($content, 'UTF-8') . ' chars), keeping original (feed ' . $feedId . ')');
        } else {
            $translatedContent = $translateController->translate($content, $targetLang, true, $feedId);
            self::countOutcome($translateController->lastOutcome, 'body');
            if (!empty($translatedContent)) {
                $entry->_content($translatedContent);
            }
        }

        return $entry;
    }

    /** Add a controller outcome to the run summary. $what is 'title' or 'body'. */
    private static function countOutcome(string $outcome, string $what): void {
        switch ($outcome) {
            case TranslateExtensionController::OUTCOME_TRANSLATED:
                TranslateExtensionService::count($what . '_translated');
                break;
            case TranslateExtensionController::OUTCOME_BUDGET:
            case TranslateExtensionController::OUTCOME_SUSPENDED:
            case TranslateExtensionController::OUTCOME_TOO_LONG:
            case TranslateExtensionController::OUTCOME_FAILED:
                TranslateExtensionService::count($outcome);
                break;
        }
    }

    /**
     * feeds_after_actualize hook: one summary line per user per refresh, always logged.
     * In CLI (cron, cli/actualize-user.php) it is logged even when nothing was translated; in the web UI only
     * when something was counted, because the web UI's final commit request translates nothing itself.
     */
    public function logRunSummary($feeds = [], $nbNewArticles = 0): void {
        try {
            TranslateExtensionService::flushSummary(php_sapi_name() === 'cli');
        } catch (\Throwable $e) {
            TranslateExtensionService::log('unexpected ' . get_class($e) . ' while logging the run summary');
        }
    }

    /** Posted string (HTML-escaped, trimmed), or $default when the field was not posted at all (as param() did). */
    private static function postedString(string $key, string $default): string {
        return Minz_Request::hasParam($key) ? Minz_Request::paramString($key) : $default;
    }

    /** Content translation is ON unless the user explicitly saved it as off (missing value = ON). */
    public static function isContentTranslationEnabled(): bool {
        $conf = FreshRSS_Context::$user_conf;
        if ($conf === null || !$conf->hasParam('TranslateContent')) {
            return true;
        }
        return (string)$conf->TranslateContent !== '0';
    }

    private function listUsers() {
        $path = DATA_PATH . '/users';
        $users = array();
        if ($handle = opendir($path)) {
            while (false !== ($entry = readdir($handle))) {
                if ($entry != "." && $entry != ".." && is_dir($path . '/' . $entry)) {
                    $users[] = $entry;
                }
            }
            closedir($handle);
        }
        return $users;
    }

    public function addTranslationOption($feed) {
        $feed->TranslateTitles = '0';
        return $feed;
    }
}