# SPEC: Performant Local Fonts

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-local-fonts` (free on WordPress.org: yes, checked 2026-12-25 by the research; recheck before submission) |
| Status | approved 2026-12-25 |
| Category | site-health-performance |
| Last updated | 2026-12-28 (v0.3: Web Font Loader, #135) |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-local-fonts.md` (figures of 2026-12-25) |
| Prefix | `perffonts_` (options, hooks); namespace `Performant\LocalFonts`; REST `performant-local-fonts/v1`; CLI `wp local-fonts` |

## 1. One-liner

Hosts the Google Fonts your theme and plugins load on your own site. One scan, and no visitor's browser contacts Google for the fonts it finds.

(143 characters.)

## 2. The problem and who has it

A theme or plugin loads its fonts from Google. Every visitor's browser then connects to two more hosts (`fonts.googleapis.com` for the CSS, `fonts.gstatic.com` for the files) before the text looks right, and the site's owner has sent each visitor's IP address to Google without meaning to. The plugins that fix this either charge for the basic job or stop working after a theme or plugin update.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner | Stop the site's pages sending visitors to Google for fonts, without changing how the site looks | Browser tools show no request to a Google font host; the fonts look the same |
| Developer or agency | Do the same on client sites, from WP-CLI, and know when a theme update brings a Google font back | The log names every font host still seen and where it came from |

## 3. Evidence: the pains we fix

Review titles read on 2026-12-25 from the 1–2★ review lists linked in §16.

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | Local hosting is paid: "pay for local fonts", "dont recommend it, need to pay", "Non-GDPR in the free version"; "No longer works unless paid :(", "Where are the functions gone?" | [Fonts Plugin reviews](https://wordpress.org/support/plugin/olympus-google-fonts/reviews/?filter=1), [OMGF reviews](https://wordpress.org/support/plugin/host-webfonts-local/reviews/?filter=1) | The whole job is free: scan, fetch, serve, preload, log (§7) |
| P2 | Stops working after an update: "Stopped Workin Day 4", "Plugin stopped working after latest update", "Last update not working", "Not working anymore" | [Custom Fonts reviews](https://wordpress.org/support/plugin/custom-fonts/reviews/?filter=1), [Local Google Fonts reviews](https://wordpress.org/support/plugin/local-google-fonts/reviews/?filter=1) | The no-Google-request test runs on a fixture of themes on every PR (§12); the log shows any Google font that comes back (F6) |
| P3 | Breaks the site's look: "Removes all fonts. Not good anymore.", "Italics mess up the entire font", "Completely wrecked my resources" | same lists | Every weight, style and subset Google serves is stored and served with its own `@font-face` (F3); a failed fetch leaves the page as it was (§6 rule 3) |
| P4 | Theme and builder conflicts: "Used with Thrive Themes – broke third time", "Works not with Theme News Hunt", "Works just on some websites", "No fonts captured" | same lists | Detection beyond the enqueue (F2); what is not caught is listed by name, never hidden (F6) |
| P5 | Slower, not faster: "Kills page performance" | same lists | Zero added queries and no added script; at most two preloads, chosen by the owner (§10) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [Custom Fonts](https://wordpress.org/plugins/custom-fonts/) | 400,000+ | 2026-12-09 | 4.3/5 (62) | Free; uploads and Google fonts | 15% of ratings are 1–2★; "Stopped Workin Day 4" |
| [OMGF](https://wordpress.org/plugins/host-webfonts-local/) | 300,000+ | 2026-12-08 | 4.7/5 (213) | Detects and hosts enqueued Google fonts | Its page lists inline `@font-face`/`@import`, `@import` in other stylesheets and Web Font Loader as paid |
| [Fonts Plugin](https://wordpress.org/plugins/olympus-google-fonts/) | 200,000+ | 2026-10-28 | 5.0/5 (1,223) | Font picker for the customizer | Its page lists local hosting and preloading as paid |
| [Local Google Fonts](https://wordpress.org/plugins/local-google-fonts/) | 100,000+ | 2026-10-21 | 4.6/5 (83) | Free local hosting | 10% of ratings are 1–2★; "Last update not working" |
| [Disable Google Fonts](https://wordpress.org/plugins/disable-google-fonts/) | 30,000+ | 2019-02-24 | 4.4/5 (42) | Removes Google fonts | Tested only up to WordPress 5.1; removes rather than hosts |

**Our angle in one sentence:** the whole job is free, and the promise is tested: a browser test records every request a page makes and fails on any to a Google font host, on a fixture of popular themes, on every change.

**Parity with the closest competitor's free version** (design-guidance 1 and 2). Closest: **OMGF**, the most-installed plugin whose only job is hosting Google fonts locally. Rows come from the research's reading of its wordpress.org page on 2026-12-25; the page was not re-read for this spec (§15.6).

| Their free version | Ours (v0.1 / later / not doing) | Where (§ or F-number) |
| --- | --- | --- |
| Finds Google fonts loaded through WordPress's enqueue and hosts them locally | v0.1 | F2, F3, F4 |
| Inline `<style>` blocks with `@font-face` or `@import` (paid there) | v0.1, free | F2, F4 |
| `@import` inside other stylesheets (paid there) | v0.1: found and logged by file; served locally only when the file is printed inline; a local stylesheet file is never edited | F2, F6, §6 rule 4 |
| Web Font Loader (paid there) | v0.1: found and logged; replaced later | F6, §7 Not doing |
| Preload of font files (paid in Fonts Plugin) | v0.1, free, up to two files | F5 |
| Remove Google fonts without hosting them (Disable Google Fonts' whole job) | v0.1, as the fallback for a font that could not be fetched | F4, §6 rule 1 |
| Google `@import` inside a local stylesheet file the theme or a plugin enqueues (paid there; the "later" of the v0.1 row above) | **v0.2**: a rewritten copy under our folder is served in place of the file; the file itself is never edited | F9, §6 rule 4 |
| Web Font Loader (paid there) | **v0.3, free**: its Google families are downloaded in the Scan and the page loads a local copy of the loader that asks for the local files; no request to Google. A call the Scan can't read stays found and logged (factory DECISIONS row 136; reverses the v0.2 "not replaced") | F10, §7 v0.3 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | local fonts |
| Tags (up to 5) | google fonts, local fonts, self-host fonts, performance, privacy |
| Other phrases for the readme | host Google Fonts locally, remove Google Fonts, Google Fonts without a request to Google |

How these were chosen: the research's seed searches (`host google fonts locally wordpress`, `google fonts gdpr wordpress`, `remove google fonts wordpress`). Volumes were not measured. "Google Fonts" is a trademark, so it stays out of the name (NAMING rule 4) and appears in the short description and tags.

## 6. Must never

1. **Let a visitor's browser request a Google font host** (`fonts.googleapis.com`, `fonts.gstatic.com`) on a page, once a Scan has stored at least one family, for anything §7 says is caught: no stylesheet, `@import`, `@font-face` source, preconnect or dns-prefetch. From v0.3, on a page whose Web Font Loader the plugin serves locally (F10), no request to `ajax.googleapis.com` for the loader either. A font the plugin has not stored is removed from the page and logged (F4), not loaded from Google. A Playwright test records every browser request on the fixture pages and fails on any to those hosts.
2. **Make a request to Google during a visitor's page load,** from the browser or the server. Fetching happens only in a Scan or a re-fetch the owner starts (F1, F7). A test counts outbound requests (`pre_http_request`) on front-end pages: zero.
3. **Change the front end before a Scan has stored at least one family, or serve half a family.** Activation alone changes no page. A family whose files did not all download keeps none of them: its Google URL is removed (rule 1), the text falls back to the theme's next font, and the screen shows the family in red with the cause and a Re-fetch button.
4. **Edit another plugin's or theme's files** (STANDARDS N9). Stylesheets are swapped at render time by URL; nothing on disk outside `uploads/performant-local-fonts/` is written.
5. **Change stored content.** Deactivate the plugin and every page loads its fonts exactly as before.
6. **Claim more than the test shows.** The readme, screens and FAQ say "no request to Google from visitors" for what §7 catches, and list what is not caught. They never say "GDPR compliant".
7. **Add work to a page with no Google font.** No script, no style, no query (§10).

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| **Scan** (owner-started): find Google font URLs in enqueued styles, `<link>` tags, inline `<style>` `@import` and `@font-face`, `theme.json` font faces, and the HTML of up to 10 of the site's own pages | yes (F1, F2) |
| **Fetch** each Google CSS once, `woff2` only, then every font file it names, into `uploads/performant-local-fonts/` | yes (F3) |
| **Serve**: replace each Google URL with the local stylesheet; `font-display: swap` unless the original URL asked for another value; remove preconnect and dns-prefetch hints to Google font hosts | yes (F4) |
| **Preload**: up to two font files the owner picks | yes (F5) |
| **Font host log**: every font host still seen on the site's pages, where it came from, and whether it is handled | yes (F6) |
| **Re-fetch and remove**: per family, and "Remove all local fonts" | yes (F7) |
| **WP-CLI**: `wp local-fonts scan`, `status`, `clear` | yes (F8) |
| **Copy diagnostics** (CORE C8) | yes |

**Not doing (v1), and why:**
- **Web Font Loader** (`webfont.js` with `WebFont.load`): the family list is in JavaScript, not a URL; found and logged in v0.1. Served locally from v0.3 (F10).
- **`@import` inside a local stylesheet file** and Google URLs inside a cache plugin's combined CSS file: the file is not ours to edit (§6 rule 4); found and logged by file name, with the fix "turn off CSS combining for this file, or ask the theme's author". Later: serve a rewritten copy.
- **Other font hosts** (Adobe Fonts, Bunny Fonts, Font Awesome's CDN): logged as hosts seen (F6), not fetched.
- **A font picker or uploads**: a different job, done by other plugins and WordPress's Font Library.
- **Fonts loaded only inside wp-admin or the editor:** the promise is about visitors.
- **Old-browser formats** (`woff`, `ttf`): fetching with one modern browser's user agent returns `woff2` only; older browsers fall back to the next font in the theme's stack. The readme says so.

### v0.2

Written from every line above that says *later*. Nothing in v0.1 above changes; v0.2 adds.

| Capability | In v0.2 |
| --- | --- |
| **Stylesheet-file copy**: when the Scan finds a Google `@import` inside a local CSS file that WordPress enqueues by handle (a theme's or plugin's own file under `wp-content`), store a rewritten copy under `uploads/performant-local-fonts/` and serve it in place of the file by swapping the URL at render time. The original file is read, never written (§6 rule 4). Up to 1 file, each ≤ 1 MB (§15.7) | **v0.2** (F9) |

**Still not done in v0.2:**
- **Web Font Loader** replacement, and CSS files that no handle enqueues (a cache plugin's combined file): both need a decision from the owner of the product (see the pull request's "Decisions for Mike"). They stay found and logged (F6). *Web Font Loader decided on 2026-12-28 (#135): v0.3 below.*
- A copy is served only while its source file is unchanged since the Scan. When the file changed, the original loads and the screen says "Changed since the Scan: Scan again". Until the next Scan, that file's Google `@import` is not replaced, so §6 rule 1's promise holds for stylesheet files only while the copy is current. The readme and screen say so (§6 rule 6).

### v0.3

Reverses v0.1's and v0.2's "Web Font Loader: not replaced" under factory DECISIONS row 136 (an outside request is fine when it is a core, disclosed part of the job and the owner starts it). Mike, 2026-12-28: "Yep this is exactly the type of thing we want to flag, let's make it right!" Nothing in v0.1 or v0.2 changes; v0.3 adds. v0.3 does not hold up the first release.

| Capability | In v0.3 |
| --- | --- |
| **Web Font Loader, served locally**: when the Scan finds Google's Web Font Loader (`ajax.googleapis.com/ajax/libs/webfont/<version>/webfont.js`) and the Google families its config asks for, it fetches those families like any other (F3), fetches the loader once, and stores a **local loader**: the library with a short wrapper that turns the config's `google` families into `custom` families pointing at the local stylesheet. Pages then load the local loader in place of Google's, by swapping its URL at render time. Where the page's `WebFont.load` call or `WebFontConfig` lives (inline in the page, or in a theme's or plugin's own enqueued script) doesn't matter: the call is untouched and the wrapper inside the loader does the change. No file outside our folder is written (§6 rule 4) | **v0.3** (F10) |

**How, and why this way.** The other option, rewriting each call's config, works only for a call printed inline in the page; a call inside an enqueued script file would need that file edited or copied. Swapping the loader's URL is one swap wherever the call is, and the loader's URL is either an enqueued script's `src` (`script_loader_src`) or a string in the page's HTML (`HtmlSwap`, which already buffers pages with a Google host). The local loader replaces a script the page already had, so a page gains no script (§10).

**Fallback, never half-changed:** a page whose loader or call the plugin can't handle (the list in F10) is left exactly as it is, and its log row stays "Web Font Loader: not replaced" with today's fix text and the cause. The loader is swapped only when every Web Font Loader call the Scan found was read and each of its Google families stored.

**Still not done in v0.3:** a Web Font Loader that is not Google's file on `ajax.googleapis.com` (a copy bundled in a theme, or another CDN); its Google families are not replaced, and the log says why. CSS files that no handle enqueues stay not doing (#92).

## 8. User flows and acceptance criteria

Fixture: the test theme `perffonts-fixture` enqueues `https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap`, prints a hard-coded `<link>` to `Lora:ital@0;1` in `wp_head`, an inline `<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>`, and a preconnect to `fonts.gstatic.com`. In PHPUnit, `pre_http_request` serves recorded Google CSS and stub `woff2` files; Playwright blocks third-party hosts and records every request.

1. **F1. Scan.** Settings → Local Fonts → **Scan**.
   - [ ] Given a fresh install, when the screen opens, then it shows "Not scanned yet", one **Scan** button and a line saying what a Scan downloads and from where; no outbound request has been made.
   - [ ] Given the fixture theme, when the owner presses Scan, then the job lists 3 families found (Inter, Lora, Roboto Mono), each with where it came from (enqueue handle, `<link>` in page HTML, inline `@import`).
   - [ ] Given a subscriber or an editor, when they call `POST /performant-local-fonts/v1/scan`, then the answer is 403 and no job starts.
   - [ ] Given the loopback request to the home page fails, then the Scan still completes from the enqueue and `theme.json`, and the screen says "Couldn't load your pages to look for fonts in their HTML" with the HTTP error and a link to Site Health's loopback test.
   - [ ] Given a Scan is already running, when Scan is pressed again, then no second job starts and the screen shows the running job's progress.
2. **F2. Detection.** Inside the Scan.
   - [ ] Given a style registered with a `fonts.googleapis.com/css` or `/css2` URL, then it is found by handle.
   - [ ] Given a page's HTML with `<link rel="stylesheet" href="//fonts.googleapis.com/css?family=…">` (protocol-relative, `&amp;`-encoded, or with `|`-separated families), then each family is found.
   - [ ] Given an inline `<style>` with `@import url("https://fonts.googleapis.com/…")` or an `@font-face` whose `src` is on `fonts.gstatic.com`, then it is found.
   - [ ] Given a `theme.json` (theme or user) font face whose `src` is on a Google font host, then it is found.
   - [ ] Given a local CSS file that `@import`s a Google URL, then it is listed in the log as "Found in a stylesheet file: not replaced" with the file path relative to `wp-content` (F6).
   - [ ] Given a page that loads `webfont.js` from `ajax.googleapis.com` or calls `WebFont.load`, then it is listed as "Web Font Loader: not replaced".
   - [ ] Given a page with no Google font at all, then the Scan ends with "No Google fonts found" and nothing is stored.
3. **F3. Fetch.** Inside the Scan, server side.
   - [ ] Given a found CSS URL, then the server requests it once with a fixed modern browser user agent, and stores the CSS with every `src` rewritten to local file URLs.
   - [ ] Given Google's CSS lists 7 `unicode-range` blocks for one weight, then 7 files are stored and each `@font-face` keeps its `unicode-range`, `font-weight` and `font-style`.
   - [ ] Given a font file response that is not `woff2` (by its first bytes, `wOF2`), larger than 2 MB, or not 200, then that family is marked failed with the cause, its files are deleted, and on pages its Google URL is removed, not swapped to a partial set (§6 rule 3).
   - [ ] Given a CSS response over 256 KB, or a `src` on any host other than `fonts.gstatic.com`, then it is rejected with the cause.
   - [ ] Given the same family and URL as the last Scan, then nothing is downloaded again.
   - [ ] Given the folder `uploads/performant-local-fonts/` is not writable, then nothing is swapped and the screen says "Can't write to wp-content/uploads/performant-local-fonts" with the fix.
4. **F4. Serve.** A visitor loads a page.
   - [ ] Given a Scan that stored all three families, when a visitor loads a fixture page, then the browser makes no request to `fonts.googleapis.com` or `fonts.gstatic.com`, and loads the three families from `/wp-content/uploads/performant-local-fonts/`.
   - [ ] Given the enqueued Inter style, then its `src` is the local stylesheet URL with a `ver` of the stored file's hash.
   - [ ] Given a Google URL with no `display` parameter, then the stored CSS has `font-display: swap`; given `display=optional`, then it has `optional`.
   - [ ] Given a preconnect or dns-prefetch to a Google font host (from `wp_resource_hints` or in the HTML), then it is removed.
   - [ ] Given a Google font URL on a page that the last Scan did not store (a theme update added it), then it is removed from the page, the font host log records it with the page URL, and the screen shows "New Google font found since the last Scan: Scan again".
   - [ ] Given a page with no Google font host in its HTML, then the output is byte-for-byte the same as with the plugin inactive.
   - [ ] Given a feed, a REST response or an admin screen, then nothing is changed.
5. **F5. Preload.** Settings → Preload.
   - [ ] Given stored families, then the setting offers each stored weight and style, for the `latin` subset where there is one.
   - [ ] Given the owner picks 2 files, then each page with that family has `<link rel="preload" as="font" type="font/woff2" crossorigin>` for each, in `<head>`; the setting refuses a third.
   - [ ] Given a page that does not use that family, then no preload is printed.
6. **F6. Font host log.** The same screen.
   - [ ] Given pages that load a file from `use.typekit.net`, `fonts.bunny.net` or a Google font host, then the log lists each host, a sample page, where it came from and its state: "Served locally", "Removed: Scan again", "Found in a stylesheet file: not replaced", "Web Font Loader: not replaced" or "Other font host: not handled". Every row has a fix and a "Learn more" link.
   - [ ] Given 500 entries, when a new one arrives, then the oldest is dropped.
   - [ ] Given a host seen again, then its row's count and last-seen time change and no row is added.
7. **F7. Re-fetch and remove.**
   - [ ] Given a stored family, when the owner presses **Re-fetch**, then its files are downloaded again (F3) and replace the old ones only when all succeed.
   - [ ] Given **Remove all local fonts** and confirm, then the folder's contents and the font map are deleted and pages load as before the first Scan.
8. **F8. WP-CLI.**
   - [ ] `wp local-fonts scan` runs F1 to F3 and prints each family and its result; exit code 1 if any family failed.
   - [ ] `wp local-fonts status` prints the families, files, total size and the log's open rows; `wp local-fonts clear` does F7's remove.
9. **F9. Stylesheet-file copy (v0.2).** Inside the Scan, and when a visitor loads a page. Fixture addition: the theme enqueues `perffonts-fixture/legacy.css` (handle `fixture-legacy`), which starts with `@import url("https://fonts.googleapis.com/css2?family=Poppins:wght@400");` and has `background: url(img/bg.png)` and `@import "more.css";`.
   - [ ] Given an enqueued local file with a Google `@import`, when a Scan runs, then the `@import` family is fetched like any other (F3) and a copy is stored whose Google `@import` is replaced by the local stylesheet, and whose relative `url()` and `@import` paths are made absolute against the original file's URL, so the copy looks the same from its new folder.
   - [ ] Given that Scan stored the copy, when a visitor loads a fixture page, then the `fixture-legacy` stylesheet's `href` is the copy's URL with a `ver` of its hash, the browser makes no request to a Google font host, and the original file is not requested.
   - [ ] Given the source file changed since the Scan (size or modified time differs), then the original is served unchanged, the font host log row says "Changed since the Scan: Scan again", and the screen shows the amber status. (Empty state: no file with a Google `@import` was found, so the section is not shown.)
   - [ ] Given a file larger than 1 MB, a second file, a file outside `wp-content`, a file that is not readable, or a stylesheet no handle enqueues (a combined cache file), then it is not copied, and the log row stays "Found in a stylesheet file: not replaced" with the cause.
   - [ ] Given the copy cannot be written, then nothing is swapped, the original loads, and the screen says "Can't write to wp-content/uploads/performant-local-fonts" with the fix (error state).
   - [ ] Given a family inside the file failed to fetch (F3), then no copy is swapped for that file, and its Google `@import` is not served as a half set (§6 rule 3).
   - [ ] Given a subscriber or an editor calls the Scan route, then 403 as in F1 (permission state); a visitor sees only the swapped URL.
   - [ ] Given **Remove all local fonts** (F7), then the copies are deleted with the rest and the original file loads.
   - [ ] Given a page that enqueues no stylesheet from the map, then its output is byte-for-byte the same as with the plugin inactive.
10. **F10. Web Font Loader, served locally (v0.3).** Inside the Scan, and when a visitor loads a page. Fixture addition, two pages of `perffonts-fixture`:
    - **inline** (`/wfl-inline/`): an inline `<script>` sets `WebFontConfig = { google: { families: ['Open Sans:400,700italic:latin'] }, custom: { families: ['Fixture Icons'], urls: ['<theme URL>/icons.css'] } }` and then adds the loader with `wf.src = 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js'` (Google's async snippet).
    - **enqueued** (`/wfl-enqueued/`): the theme enqueues the loader by URL (handle `fixture-webfont`) and its own `perffonts-fixture/wfl.js` (handle `fixture-wfl`, depends on `fixture-webfont`), which calls `WebFont.load({ google: { families: ['Merriweather:400'] }, typekit: { id: 'abc1234' } })`.
    - [ ] Given the fixture, when a Scan runs, then it lists Open Sans and Merriweather as found "in Web Font Loader" with the page or the script file they came from, builds the Google CSS URL the loader itself would ask for (`fonts.googleapis.com/css?family=…`, with the call's subsets), and fetches each like any other (F3).
    - [ ] Given those families stored, then the Scan fetches the loader once from `ajax.googleapis.com` (whatever 1.x version the page names, it fetches the one version the code pins, §15.10), checks it (200, ≤ 64 KB, the pinned SHA-256), and stores `uploads/performant-local-fonts/webfont/webfont.js`: the config step (it rewrites a `WebFontConfig` already set, which the library reads at its end), the library, then the wrapper with the table of stored families and their local stylesheet URLs.
    - [ ] Given the stored loader, when a visitor loads either fixture page, then the browser requests no `fonts.googleapis.com`, `fonts.gstatic.com` or `ajax.googleapis.com` URL, loads the local loader (with a `ver` of its hash) and the local stylesheet, and Web Font Loader reports the families active (`wf-active` on `<html>`).
    - [ ] Given a call's Google family stored with `400,700italic`, then the wrapper passes it as a `custom` family `Open Sans:n4,i7` (Web Font Loader's own variation names) with the local stylesheet in `urls`, so its active and inactive events still fire.
    - [ ] Given non-Google families in the same call (the `custom` and `typekit` modules in the fixture), then they are passed on exactly as written; `use.typekit.net` stays logged as "Other font host: not handled" (F6).
    - [ ] Given a call the Scan can't read (its families are a variable, a function call or a joined string, not a literal list of strings), or a loader URL found only inside an enqueued script file, or a loader that is not Google's file on `ajax.googleapis.com`, then nothing is swapped on any page, the log row stays "Web Font Loader: not replaced" with the cause and today's fix, and the page's output is byte-for-byte the same as without v0.3.
    - [ ] The CLI shows the loader's state: `wp local-fonts scan` prints `Web Font Loader: served locally` or `Web Font Loader: not replaced (<cause>)` when a loader was seen, and nothing when none was; `wp local-fonts status` prints `Web Font Loader: served locally (webfont/webfont.js, <size>)` while a loader is stored. Exit codes don't change (0 when the Scan ran).
    - [ ] Given a Google family in the call failed to fetch (F3), or the loader failed its checks, then no loader is swapped and the row stays "Web Font Loader: not replaced" with the cause (§6 rule 3: no half set). The other families on the site are served as before.
    - [ ] Given a visitor's page whose inline call now asks for a Google family the Scan did not store (a theme update), then the wrapper drops that family rather than ask Google (as F4 removes an unstored URL), and the log records "New Google font found since the last Scan: Scan again". A family added inside an enqueued script file is dropped the same way and found at the next Scan.
    - [ ] Given the loader cannot be written, then nothing is swapped and the screen says "Can't write to wp-content/uploads/performant-local-fonts" with the fix (error state). Empty state: no Web Font Loader found, so the families table shows no "Web Font Loader" source and nothing is fetched from `ajax.googleapis.com`.
    - [ ] Given a subscriber or an editor calls the Scan route, then 403 as in F1 (permission state).
    - [ ] Given **Remove all local fonts** (F7), then the local loader is deleted with the rest and pages load Google's loader as before.
    - [ ] Given a page with no Web Font Loader, then its output is the same as in v0.2; given a page with no Google font host at all, byte-for-byte the same as with the plugin inactive (§6 rule 7).

## 9. Design

**Components** (CORE C1 Bootstrap, C2 Settings, C3 Admin UI kit, C4 REST base, C5 Job runner, C6 Event log, C7 Safe HTTP, C8 Copy diagnostics, C12 Lifecycle are used, not listed again):

| # | Component | Responsibility | Depends on |
| --- | --- | --- | --- |
| 1 | `Detect\GoogleUrl` | Recognise and normalise a Google font CSS or file URL (`css`, `css2`, protocol-relative, encoded); the family list it asks for | none |
| 2 | `Detect\EnqueueScanner` | Registered styles with a Google URL | GoogleUrl |
| 3 | `Detect\HtmlScanner` | `<link>`, inline `<style>`, hints and Web Font Loader in a page's HTML (HTML tag processor) | GoogleUrl, CssScanner |
| 4 | `Detect\CssScanner` | `@import` and `@font-face src` in a CSS string | GoogleUrl |
| 5 | `Detect\ThemeJsonScanner` | Google font faces in theme and user `theme.json` data | GoogleUrl |
| 6 | `Scan\PageSampler` | The pages a Scan loads (home, newest post, newest page, up to 10), as a logged-out visitor, by loopback | C7 |
| 7 | `Scan\ScanJob` | The Scan as a C5 job: detect, then fetch each family; its first step (enqueue, `theme.json`, stylesheet files) in `Scan\StaticSources`; (**v0.3**) the Web Font Loader configs of a page and of up to 20 of its own script files (≤ 1 MB each, only on pages that load the loader) in `Scan\WebFontSources`; (**v0.3**) the loader step, once after every family is fetched, in `Scan\LoaderStep`. The `wfl` state has four keys: `seen` (a loader was found), `entries` (each family and its Google CSS URL), `blocked` (causes that stop the swap) and `files` (script files read so far, for the per-Scan cap of 20) | scanners, Fetcher |
| 8 | `Fetch\Fetcher` | Download a CSS and its files with the fixed user agent, size and type checks, all-or-nothing per family | C7, CssRewriter, Store |
| 9 | `Fetch\CssRewriter` | Rewrite `src` to local URLs, set `font-display` | none |
| 10 | `Store\FontStore` | Files under `uploads/performant-local-fonts/<hash>/`, the font map option, `index.php` guard | WordPress filesystem |
| 11 | `Serve\StyleSwap` | `style_loader_src`, `wp_resource_hints`, `wp_theme_json_data_*`: swap known URLs | FontStore |
| 12 | `Serve\HtmlSwap` | Output buffer on front-end HTML that contains a Google font host: swap or remove, record new hosts | HtmlScanner, FontStore, HostLog |
| 13 | `Serve\Preload` | Print the owner's chosen preloads on pages using that family | FontStore |
| 14 | `Log\HostLog` | The font host log (capped), written only when a row changes | WordPress options |
| 15 | `Admin\FontsScreen` | Settings → Local Fonts: status, Scan, families, preload, log; its REST routes in `Admin\FontsRest` | C3, C4 |
| 16 | `Cli\Command` | `wp local-fonts` | ScanJob, FontStore |
| 17 | `Fetch\FileCopier` (**v0.2**) | Read a local enqueued CSS file (never write it), replace its Google `@import`, make its relative paths absolute, store the copy with the source's size and modified time | CssScanner, CssRewriter, FontStore |
| 18 | `Serve\FileSwap` (**v0.2**) | `style_loader_src`: swap an enqueued file's URL for its copy when the source is unchanged; otherwise leave it and record "Changed since the Scan" | FontStore, HostLog |
| 19 | `Detect\WebFontScanner` (**v0.3**) | Read a Web Font Loader config (`WebFont.load({…})` or `WebFontConfig = {…}`) from script text: the `google` families and subsets when they are a literal list of strings, otherwise "can't read" with the cause; the Google CSS URL the loader would build | GoogleUrl |
| 20 | `Fetch\LoaderBuilder` (**v0.3**) | Fetch the pinned loader once, check size and SHA-256, and store the local loader: the library plus the wrapper and its family table (Google family → `custom` family and local stylesheet URL) | C7, FontStore |
| 21 | `Serve\LoaderSwap` (**v0.3**) | `script_loader_src` and, through `HtmlSwap`, the loader URL in a `<script src>` or an inline script's string: swap to the local loader when the map says it is complete; otherwise leave the page alone | FontStore, HostLog |

**Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Font map: Google URL hash → local stylesheet URL, file hash, families; the Google hosts it covers | option `perffonts_map`, autoload **yes**, under 3 KB (3,072 bytes) for 10 families | empty | yes |
| Settings: preload choices (0–2 file IDs) | option `perffonts_settings`, autoload yes | none | yes |
| Last Scan: time, result per family, errors | option `perffonts_scan`, autoload no | none | yes |
| Font host log: host, state, source, sample page path, count, first and last seen | option `perffonts_host_log`, autoload no, 500 rows | empty | yes |
| Font files, rewritten CSS, an `index.php` | `uploads/performant-local-fonts/` (per site on multisite) | none | yes, unless "Keep data" |
| (**v0.3**) The local loader's hash, present only when it may be swapped | a short `wfl` key in `perffonts_map` (no new option); the loader's path is fixed, and its family table is in the file, not the option (§15.11) | none | yes |
| (**v0.3**) The local loader | `uploads/performant-local-fonts/webfont/webfont.js` | none | yes, unless "Keep data" |

The map is autoloaded because the front end needs it on every page that has a Google font, and an autoloaded option costs no query. If it grows past 3 KB the screen says so, and the developer revisits this (§15.3).

- **Hooks:** `style_loader_src`, `script_loader_src`, `wp_resource_hints`, `wp_theme_json_data_theme`, `wp_theme_json_data_user`, `template_redirect` (starts the output buffer late, so a page-cache plugin's buffer is outside ours and caches the swapped page), `wp_head` (preloads). Filters for developers: `perffonts_scan_urls` (the pages a Scan loads), `perffonts_skip_html` (return true to leave one response alone).
- **REST:** `POST /performant-local-fonts/v1/scan`, `GET /scan` (progress), `POST /families/<id>/refetch`, `DELETE /families` (remove all), `POST /settings`; capability `manage_options`, nonce, schema-validated.
- **Admin UI:** one submenu, Settings → Local Fonts. Status header: green "Fonts served locally; no Google font host seen since <time>", amber "New Google font found: Scan again" or "Some fonts not replaced", red "Scan failed" with the cause. Native tables for families and the log; empty state "Not scanned yet"; progress while a Scan runs, which can be left and resumed.

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Detect/*` | F1, F2 | administrator |
| `src/Scan/PageSampler`, `ScanJob` | F1, F2, F8 | administrator, WP-CLI |
| `src/Fetch/*` | F3, F7 | administrator |
| `src/Store/FontStore` | F3, F4, F7 | administrator, visitor |
| `src/Serve/StyleSwap`, `HtmlSwap` | F4, F6 | visitor (logged out), logged-in subscriber |
| `src/Serve/Preload` | F5 | administrator, visitor |
| `src/Log/HostLog` | F4, F6 | administrator, visitor |
| `src/Admin/FontsScreen` | F1, F5, F6, F7 | administrator; editor (no access) |
| `src/Cli/Command` | F8 | WP-CLI |
| `src/Fetch/FileCopier` (**v0.2**) | F9 | administrator, WP-CLI |
| `src/Serve/FileSwap` (**v0.2**) | F9 | visitor (logged out), logged-in subscriber |
| `src/Detect/WebFontScanner`, `src/Fetch/LoaderBuilder` (**v0.3**) | F10 | administrator, WP-CLI |
| `src/Serve/LoaderSwap` (**v0.3**) | F10 | visitor (logged out), logged-in subscriber |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page without a Google font host (active vs inactive) | +0 queries, 0 bytes of our code; output unchanged (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| Front-end page with a Google font (the request where the product does its job) | +0 queries (autoloaded map), no script, no inline style beyond the preload tags; at most 1 option write, and only when the host log gains a row | a test counting queries on a fixture page |
| Admin screens other than ours | +0 queries, 0 bytes | QUALITY.md §5 |
| Our screen | ≤ 10 queries on the large fixture | query count test |
| Scan | 10 pages loaded at most; one family fetched per job batch, 20 seconds per batch; each request 10-second timeout; CSS ≤ 256 KB, each file ≤ 2 MB | PHPUnit with `pre_http_request` |
| Autoload | `perffonts_map` plus `perffonts_settings` under 3 KB (3,072 bytes) with 10 families | autoload size test |
| **v0.2** Front-end page that enqueues a copied file | +0 queries; one file stat per swapped file (to compare size and modified time), no script, no extra style tag | a test counting queries and `filemtime` calls on a fixture page |
| **v0.2** Autoload | the copies' records live in a `files` key of the existing `perffonts_map` (no new option); the 3 KB budget above holds with 10 families and 1 copied file (§15.7) | the autoload size test, extended |
| **v0.2** Scan | one copy per job batch; source file ≤ 1 MB | PHPUnit |
| **v0.3** Front-end page with Web Font Loader | +0 queries; no added script (the local loader replaces the page's own); the local loader is at most 4 KB larger than Google's file; no request to Google from the server or the browser | a test counting queries and outbound requests on the two fixture pages; the loader's size in `LoaderBuilderTest` |
| **v0.3** Scan | the loader fetched once per Scan, ≤ 64 KB; up to 20 of the page's own enqueued script files read for a config, each ≤ 1 MB, only on pages that load Web Font Loader | PHPUnit |
| **v0.3** Autoload | the 3 KB budget above holds with 10 families, 1 copied file and the `wfl` key (§15.11) | the autoload size test, extended |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix.
- Runs alongside the conflict set, plus: Elementor, LiteSpeed Cache and WP Super Cache (page cache and CSS combining), and a theme fixture of 6 to 8 popular themes that load Google fonts (the developer picks them from wordpress.org's popular themes and lists them in `tests/e2e/themes.json`, each with a pinned version; all classic, see §15.9).
- Multisite: supported. Each site scans and stores its own fonts in its own uploads folder; network activation works with no network screen.
- Block themes and classic themes; block and classic editors are unaffected (the front end only).
- Not a WooCommerce product.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| §6.1, F4, P2 | Playwright `tests/e2e/no-google-fonts.spec.ts`, on every fixture theme | after a Scan, no browser request to a Google font host on the home page, a post and a page |
| §6.2 | PHPUnit `FrontEndOutboundTest` | zero `pre_http_request` calls during a front-end render |
| §6.3, F3 | PHPUnit `FetcherTest`, `HtmlSwapTest` | before any family is stored, pages are unchanged; a failed file deletes the family's files and its Google URL is removed from pages |
| §6.4 | PHPUnit `NoForeignWritesTest` | a Scan writes only under `uploads/performant-local-fonts/` |
| §6.5, §6.7, F4 | Playwright `deactivate.spec.ts`; PHPUnit `HtmlSwapTest` | deactivated, pages request Google as before; a page without a Google host is byte-identical |
| F1 | PHPUnit `ScanRouteTest`; Playwright `scan.spec.ts` | the scan flow; 403 for editor and subscriber; loopback failure message |
| F2, P4 | PHPUnit `GoogleUrlTest`, `HtmlScannerTest`, `CssScannerTest`, `ThemeJsonScannerTest` | every URL shape and source in F2 |
| F3, P3 | PHPUnit `FetcherTest`, `CssRewriterTest` | subsets, weights and styles kept; caps and type checks |
| F4 | PHPUnit `StyleSwapTest`, `HtmlSwapTest` | swap, hint removal, new-font removal and log |
| F5 | PHPUnit `PreloadTest` | two preloads at most, only on pages using the family |
| F6 | PHPUnit `HostLogTest` | states, cap at 500, dedupe |
| F7, F8 | PHPUnit `CommandTest`, `FontStoreTest` | re-fetch all-or-nothing; remove all; CLI exit codes |
| P1 | the org pain suite, `no-outbound.spec` | default settings make no outbound request |
| P5 | the perf job (QUALITY.md §5) | §10 budgets hold |
| F9 (**v0.2**) | PHPUnit `FileCopierTest` | `@import` replaced; relative `url()` and `@import` made absolute; size, count and location caps; source never written |
| F9, §6.4 (**v0.2**) | PHPUnit `FileSwapTest`, `NoForeignWritesTest` | swap only when the source is unchanged; "Changed since the Scan" row; a source file's bytes and modified time are the same after a Scan |
| F9, §6.1 (**v0.2**) | Playwright `legacy-file.spec.ts` | after a Scan, no browser request to a Google font host and none for the original file on the fixture page |
| F10, F2 (**v0.3**) | PHPUnit `WebFontScannerTest` | inline `WebFont.load` and `WebFontConfig`; a call in an enqueued script file; Google families with weights, styles and subsets; `custom` and `typekit` families in the same call ignored; each unreadable form (variable, function call, joined string) reported as "can't read" with the cause; the Google CSS URL built as the loader would |
| F10, F3, §6.3 (**v0.3**) | PHPUnit `LoaderBuilderTest` | fetched once from `ajax.googleapis.com` at the pinned version; size and SHA-256 checks; a failed check or a failed family stores no loader and leaves the `wfl` key unset; the family table maps `400,700italic` to `n4,i7`; deleted by Remove all |
| F10, §6.1, §6.2, §6.7 (**v0.3**) | PHPUnit `LoaderSwapTest`, `FrontEndOutboundTest` | the enqueued loader's `src` and the inline string URL swapped when `wfl` is set; nothing swapped and the page byte-identical when it is not (the fallback); an unstored Google family in an inline call logged as new; zero outbound requests on both fixture pages |
| F10, §6.1 (**v0.3**) | Playwright `webfont-loader.spec.ts`, on the inline and the enqueued fixture page | after a Scan, no browser request to `fonts.googleapis.com`, `fonts.gstatic.com` or `ajax.googleapis.com`; `wf-active` on `<html>`; the `custom` family's file and the Typekit request still made; with an unreadable call, the page is unchanged and the log row says "Web Font Loader: not replaced" |

Edge cases to test: a page-cache plugin serving a page cached before the Scan (the screen tells the owner to clear the page cache after a Scan); a Google URL inside an HTML comment or a `<script>` string (left alone; from v0.3 the one exception is Web Font Loader's own URL in an inline script, which F10 swaps); (**v0.3**) a page with two Web Font Loader calls, one readable and one not (nothing swapped); `WebFontConfig` set after the loader has run (Web Font Loader ignores it; so does the wrapper); a loader URL with `1` or `1.6` as its version; a call with only non-Google families (nothing found, nothing fetched); a Google family named twice with different weights (one family, both weights); a URL with 20 families; a family with no `latin` subset; multisite with two sites using the same font; an uploads folder on another domain (a CDN rewrite of `uploads`); a Scan interrupted half way and resumed.

## 13. Privacy, security and outside connections

- **Outside connections:** Scan, Re-fetch and `wp local-fonts scan` make the server request Google's font CSS (`fonts.googleapis.com`) and font files (`fonts.gstatic.com`). Nothing else contacts Google; no visitor's browser does. The owner starts each one. Readme "External services": "When you press Scan or Re-fetch, your server downloads font stylesheets from fonts.googleapis.com and font files from fonts.gstatic.com (Google Fonts). Your server's IP address and a browser user agent are sent with each request; no visitor data is. Google's terms: https://developers.google.com/fonts/terms; privacy: https://policies.google.com/privacy." A Scan also loads the site's own pages by loopback.
- **(v0.3) Web Font Loader:** when a Scan finds Google's Web Font Loader, the server also downloads the loader once from `ajax.googleapis.com`, in the same owner-started Scan; nothing at a visitor's page load (§6 rule 2). The readme's "External services" entry adds: "If your pages use Google's Web Font Loader, a Scan also downloads that script (webfont.js) once from ajax.googleapis.com, so your pages can load it from your site." The stored file keeps its Apache 2.0 licence header; the readme credits it.
- **Personal data:** none stored. The host log keeps a page path, not a visitor's address or IP.
- **Security:** downloads only from the two Google hosts (three from v0.3: the loader is a script served from the site's own domain, so it is accepted only when its SHA-256 matches the one the code pins, §15.10), by `wp_safe_remote_get`; file type checked by its first bytes; size caps (§10); file names are hashes, never from the URL; the folder has an `index.php`. All routes need `manage_options` and a nonce.

## 14. Install, upgrade, deactivate, uninstall

- **Install and activate:** nothing changes on the front end until a Scan has stored at least one family (§6 rule 3). No notice outside our screen.
- **Upgrade:** migrations are versioned (CORE C12); a change to the map's format re-reads the stored CSS, never re-downloads.
- **Deactivate:** pages load fonts as before; stored files and options are kept. A Scan's pending WP-Cron batch event (`perffonts_scan_batch`) is kept too; with the plugin off it has no callback. A Scan stopped by deactivation keeps its "running" state until its lock expires (10 minutes), and the screen then says a Scan is already running until then. Docs: `docs/ROLLBACK.md`.
- **Uninstall:** removes the four options and the folder, unless "Keep data" is ticked; on multisite, for each site. The pending `perffonts_scan_batch` event is not removed (see `docs/ROLLBACK.md`).

## 15. Open questions

1. **WordPress's Font Library (6.5+):** answered on 2026-12-28 (#123) by `tests/e2e/font-library.spec.ts`. A font installed through the Library is stored in `uploads/fonts` and recorded in the user's global styles; a visitor's page prints its `@font-face` from the site, the browser asks no Google font host, and the Scan does not list it or store a copy (it lists Google fonts only, so there is no "Already local" row in v0.1). The test makes the font as the Library's routes store it (`tests/e2e/fixtures/font-library.php`); it does not drive the Site Editor's install screen.
2. **Licence files:** v0.1 does not fetch a licence: the code stores, beside each family, a text file naming the family and its source URL, and makes no second request to Google. What Google's CSS API returns for a licence needs Google, which the developer's sandbox can't reach, so a person checks it against the real API on the release checklist (#124). Anything more than the text file is not in v0.1.
3. **Autoload size:** measured on 2026-12-26 with 10 families (the three theme fixture families and seven more `css2` URLs, two weights each, two preloads chosen): `perffonts_map` 2,607 bytes plus `perffonts_settings` 134 bytes, 2,741 in total, under the 3,072-byte budget in §9 and §10 by 331 bytes. The Lead raised the budget from 2 KB to 3 KB on 2026-12-26 (#54) instead of shrinking the stored map, so no fields are dropped and nothing is migrated. *Measured by the PHPUnit run on this date; `AutoloadFlagsTest` asserts the budget.*
4. **The fixed user agent:** the code sends one fixed user agent string (see `Fetcher`), and the tests answer Google from recorded CSS (`tests/fixtures/google`). Which string returns `woff2` for every family today needs Google, so a person checks it against the real API on the release checklist (#124); no behaviour of Google's is assumed here.
5. **Cache plugins' combined CSS:** answered on 2026-12-27 (#58) by `tests/e2e/compat-cache.spec.ts`, with WP Super Cache 3.1.7, LiteSpeed Cache 7.9.5 and Elementor 4.4.4 (`tests/e2e/plugins.json`), on the fixture theme with the Google stand-in. **WP Super Cache** does not combine CSS; its page cache stores the page after our swap, so a page cached after the Scan loads its fonts from the site, and a page cached before the Scan does once the cache is cleared (§12). **LiteSpeed Cache** with CSS minify, combine and "combine inline CSS" on (no LiteSpeed server needed) rewrites the page before the Scan reads it: the enqueued Inter is swapped first and combined from our local copy; the Lora `<link>` and the inline `@import` of Roboto Mono are left out of the page and of the combined file, so the Scan does not find them and the browser asks no Google host. Not verified against the real Google, which the test site cannot reach. **Elementor**'s own Google stylesheet (`elementor-gf-*`, "load Google Fonts locally" off) is found and swapped like any enqueued one (`tests/e2e/compat-elementor.spec.ts`).
6. **Parity table:** built from the research's reading of OMGF's page on 2026-12-25. Re-reading it needs the web, so it is the lead's, on the release checklist (#124). No parity row is changed until then.
7. **(v0.2) Autoload with copies:** whether 3 copied files fit in `perffonts_map` under the 3 KB budget with 10 families. If not, the developer reports the measured size on the issue; the cap of 3 files is lowered, not the budget raised. *The developer, in the F9 issue.*
   **Answer, measured on 2026-12-27** by `AutoloadFlagsTest` (10 families, two preloads, copy records with 51 to 56 character paths and one import each), `autoload_bytes()`: 0 copies 2,741; 1 copy 3,040; 2 copies 3,315; 3 copies 3,590. Three do not fit, and two do not either, so the cap is lowered to **1** (`FileCopier::MAX_COPIES`). The budget stays 3,072, which one copy leaves 32 bytes of headroom under. A copy's record costs about 275 to 300 bytes, so the figure depends on path length; a longer path can take the one copy over the budget, and the test would then fail.
8. **(v0.2) Page cache:** a page cached before the Scan keeps the original file URL; the screen says to clear the page cache after a Scan (as in §12 edge cases). Whether a cache plugin's own minified copy of an enqueued file is still seen by `style_loader_src`: answered on 2026-12-28 (#123) by the "LiteSpeed Cache, CSS minify only" case in `tests/e2e/compat-cache.spec.ts` (LiteSpeed Cache 7.9.5, CSS minify on, combine off). It minifies the theme's own local CSS and leaves the Google stylesheet to us, so our swap still runs and the page asks for our local copy. A plugin that rewrote a Google stylesheet's URL before ours is not covered by the test.
9. **Popular block themes and Google fonts:** answered on 2026-12-27 (#57). None of the popular block themes checked loads a Google font on a default install; they ship their fonts with the theme or use system fonts. Checked on 2026-12-26 and 2026-12-27 by searching each theme's files for `fonts.googleapis.com` and `fonts.gstatic.com`: twentytwentytwo, extendable, yith-wonder, envo-blocks-store, ipsum, purple, elastra, raft, ollie, neve-fse, variations, bluehost-blueprint, envo-magazine-blocks and spectra-one (Google only in a font-install admin helper). Some popular classic themes do not either: a Scan on a default install found nothing for twentyfifteen 4.3, twentysixteen 3.9, twentyseventeen 4.2 (now bundled), sydney, popularfx, oceanwp, newsmatic, hybridmag, sinatra, vantage, inspiro, botiga, customify and zakra. The Lead dropped the two-block-theme minimum (#57): the fixture is 8 classic themes that do load Google fonts, in `tests/e2e/themes.json`.
10. **(v0.3) The pinned loader:** the code fetches one version of `webfont.js` (1.6.26, believed to be the newest Google hosts; not checked, as below) for any 1.x URL, and accepts it only with the SHA-256 the code pins. The real file needs `ajax.googleapis.com`, which the developer's sandbox can't reach, so the tests use a recorded copy (`tests/fixtures/google/webfont.js`) and a person checks the version and the hash against the real file on the release checklist (#124), as for §15.2 and §15.4. A page asking for a 0.x loader is the fallback (not replaced).
11. **(v0.3) Autoload with the loader:** one copy leaves 32 bytes under the 3 KB budget (§15.7), so the `wfl` key holds only a short hash and the family table lives in the loader file. If 10 families, 1 copy and the key still don't fit, the developer reports the measured size on the F10 issue; the Lead decides, and the budget is not raised in that PR. *The developer, in the F10 issue.* **Answer, measured on 2026-12-29** (#146) by `AutoloadFlagsTest::test_map_with_the_web_font_loader_key_fits_the_autoload_budget` (10 families, two preloads, one copy with the §15.7 path, the `wfl` key set), `autoload_bytes()`: **3,068 bytes**, 4 bytes under the 3,072 budget. It fits, so nothing is skipped and the budget is not raised. The same caveat as §15.7 applies: a longer copy path can take it over, and the test would then fail.

## 16. Sources

- Competitor installs, last updated, ratings: WordPress.org plugin API (`api.wordpress.org/plugins/info/1.2/`), 2026-12-25, as recorded in the research: [Custom Fonts](https://wordpress.org/plugins/custom-fonts/), [OMGF](https://wordpress.org/plugins/host-webfonts-local/), [Fonts Plugin](https://wordpress.org/plugins/olympus-google-fonts/), [Local Google Fonts](https://wordpress.org/plugins/local-google-fonts/), [Disable Google Fonts](https://wordpress.org/plugins/disable-google-fonts/).
- Review titles: each plugin's `wordpress.org/support/plugin/<slug>/reviews/?filter=1` and `?filter=2`, 2026-12-25.
- What competitors' free versions hold back: their wordpress.org pages, 2026-12-25, as recorded in the research.
- Slug: `performant-local-fonts` not found on the plugin API, 2026-12-25.
