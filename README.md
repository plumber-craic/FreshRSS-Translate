# Translate

`Translate` is a plugin for [FreshRSS](https://github.com/FreshRSS/FreshRSS) that translates feed titles and content to your chosen target language. Users can select from DeeplX, Google Translate, or LibreTranslate services.

This is a maintained fork of [plumber-craic/FreshRSS-Translate](https://github.com/plumber-craic/FreshRSS-Translate),
which is itself a fork of [jacob2826's TranslateTitlesCN](https://github.com/jacob2826/FreshRSS-TranslateTitlesCN), that translates to your language of choice.
- **Target language selection** - Translate to any language, not just Chinese
- **Content translation** - Translate article content in addition to titles

## Screenshots

<img src="img/2025-10-06_21-46.png" width="300px"/>
<img src="img/2025-10-06_21-43.png" width="300px"/>
<img src="img/2025-10-06_21-45.png" width="300px"/>

## Installation

1. Download the `Translate` plugin
2. Place the `xTranslate` folder in your FreshRSS instance's `./extensions` 
3. Log in to your FreshRSS instance
4. Navigate to the Extensions section in the admin panel
5. Find `Translate` in the plugin list and click "Enable"

## Usage

After installation and activation, go to the plugin's configuration page:

### Translation Service Selection

Choose from three translation providers:

- **DeeplX**: 
  - Deploy your own [DeeplX](https://github.com/OwO-Network/DeepLX/) instance
  - Default API address: `http://localhost:1188/translate`

- **Google Translate**: 
  - No additional configuration required
  - Uses Google's free translation API

- **LibreTranslate**: 
  - Deploy your own [LibreTranslate](https://github.com/LibreTranslate/LibreTranslate) instance for offline translation
  - Or use public instances (see [LibreTranslate Mirrors](https://github.com/LibreTranslate/LibreTranslate#mirrors))

### Configuration Options

- **Target Language**: Select your desired target language for translations
- **Per-Feed Translation**: Enable/disable translation for each feed individually
- **Translate article content**: When on (the default), the article body is translated too for the
  selected feeds, not only the title. Empty content and content longer than 20,000 characters is
  left untranslated. With LibreTranslate, content is sent as HTML (`format: html`) so markup is kept.
  Google Translate only gets content up to 5,000 characters (it takes the text in the URL);
  longer articles keep their original body, titles are still translated.
  If LibreTranslate or Google reports that the title is already in the target language, the body
  is not sent at all (DeepLX doesn't report the source language, so it always gets the body).
- **Time budget per refresh**: How long (in seconds, default 60, max. 900) the extension may spend
  waiting for the translation service during one feed refresh. Only time spent on translation
  requests counts, not the time FreshRSS needs to fetch feeds. The cron job refreshes all users in
  one run; each user gets their own budget. Article content is only translated during the first
  half of the budget; the second half is reserved for titles, which are much quicker. When the
  budget is used up, the remaining articles keep their original text (they are not translated later).
- **Debug logging**: Off by default. Failures are always logged as one short line starting with
  `xTranslate:`, and every refresh ends with one summary line per user, for example
  `xTranslate: luuk: 41 titles and 12 bodies translated, 4 bodies skipped (same language), 0 skipped (budget), 1 failed`. When on, request URLs, HTTP status and short (max. 200 characters)
  request/response snippets are logged too; these can contain article text.

## Notes

- When using DeeplX, ensure your instance is properly deployed and the API address is correct
- Use translation services responsibly to avoid rate limiting or IP bans
- All requests are made with PHP's cURL extension (always present, FreshRSS requires it) with a
  3 s connect timeout and a total timeout of 10 s for titles and 30 s for article content.
  If the very first request to a service in a refresh run times out, it is retried once, because
  LibreTranslate loads a language model on first use. Other timeouts are not retried.
- **TLS certificates are verified.** Older versions disabled certificate verification for
  LibreTranslate; this fork does not. If your LibreTranslate instance uses a self-signed
  certificate, either give it a certificate from a trusted CA (e.g. Let's Encrypt), add your
  CA to the system trust store used by PHP/cURL, or, when LibreTranslate runs on the same host,
  use plain `http://127.0.0.1:<port>`.

- If a translation service fails 3 times in a row (or answers HTTP 429/403), it is not called
  again for the rest of that feed refresh, and articles keep their original title and content.
  Translation time is also limited per user per refresh (see "Time budget per refresh"), so a
  slow or blocked service can no longer stop feeds from being refreshed. A request that has
  already started can run past the budget by at most its own timeout.

## Development

`php tests/run.php` runs a CLI test of the HTTP helper, timeouts, circuit breaker and time budget against
a local `php -S` mock server (takes about a minute). The tests are not loaded by the extension.

## Changelog

### 0.2.0 (fork)
- Time budget per user instead of per process (the cron job refreshes all users in one process),
  counting only time spent on translation requests. New setting "Time budget per refresh" (default 60 s).
- Article content only uses the first half of the budget; the rest is reserved for titles.
- Content is not translated when LibreTranslate or Google detects the title is already in the target language.
- Timeouts: 10 s for titles, 30 s for content. A timeout on the first request of a run is retried
  once (LibreTranslate loads models on first use).
- One summary line per user per refresh in the log.

### 0.1.0 (fork)
- Use cURL instead of `file_get_contents()` for all requests (the `http://` stream wrapper was
  not available in some PHP-FPM setups). TLS certificates are now verified for LibreTranslate too.
- New setting "Translate article content" (default on). LibreTranslate receives content as HTML.
  Empty or very long (>20,000 characters) content is skipped.
- Google Translate: content is no longer cut off after the first sentence. Content over 5,000
  characters is not sent to Google (too long for its URL-based API).
- Logging: failures only, one short line each; new "Debug logging" setting for details.
- Circuit breaker (3 consecutive failures, or HTTP 429/403) and a 60 s translation time budget per run.
  At most 1 retry, never on 429/403. Fixed an endless retry loop when a service kept failing.
- DeepLX: removed the random 1–3 s delay before every request.

## License

This project is licensed under the [GNU General Public License v3.0](https://www.gnu.org/licenses/gpl-3.0.en.html).

## Credits

- Original project: [jacob2826/FreshRSS-TranslateTitlesCN](https://github.com/jacob2826/FreshRSS-TranslateTitlesCN)
