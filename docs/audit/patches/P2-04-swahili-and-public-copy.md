# P2-04: Swahili by default, and public wording

Proposed in R0, not applied.

**Finding.** `APP_LOCALE` defaults to `en` and nothing sets the language per request, so API messages reach farmers in English unless the server overrides it. Many older messages are English text inside controllers. `technology.blade.php` and `partners.blade.php` name AI products, and the landing text mentions AI. Three messages say "bidhaa feki" where the agreed wording is "inashukiwa kuwa bandia".

**Change**

1. Default `APP_LOCALE` to `sw`, with `en` as the fallback.
2. Add `SetLocale` middleware: the user's `preferred_language`, then `Accept-Language`, then `sw`. Accept only `sw` and `en`.
3. Move controller strings into lang files, one controller at a time, and add a test that both languages have the same keys.
4. Rewrite the two pages without vendor names. This needs the owner's approval of the text.

**Test.** The same request gives Swahili with no header and English with `Accept-Language: en`. A test searches `resources/views` for a list of vendor names.
