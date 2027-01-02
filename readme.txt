=== Performant Local Fonts ===
Contributors: performantweb
Tags: google fonts, local fonts, self-host fonts, performance, privacy
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Hosts the Google Fonts your theme and plugins load on your own site. One scan, and no visitor's browser contacts Google for the fonts it finds.

== Description ==

Performant Local Fonts hosts Google Fonts on your own site, so your visitors' browsers do not contact Google for the fonts it finds. Press Scan once. The plugin finds the Google fonts your site loads, downloads them to your server and serves them from your site instead.

**What a Scan does**

* Looks for Google font URLs in the styles WordPress enqueues, in `theme.json`, in inline `<style>` blocks and in the HTML of up to 10 of your pages.
* Downloads each Google font stylesheet once, then every font file it names. Only `woff2` files are stored.
* Stylesheet files your theme or a plugin loads that have a Google `@import` are handled by serving a copy the plugin makes from its own folder; the original file is never edited.
* Logs anything it cannot replace, with the file or page it came from.

**What it catches**

* Scan: finds the Google fonts on your site.
* Fetch: downloads the stylesheets and font files to `uploads/performant-local-fonts/`.
* Serve: replaces each Google stylesheet link with the local one, removes preconnect and dns-prefetch hints to Google font hosts, and sets `font-display: swap` unless the original URL asked for another value.
* Web Font Loader: pages that load Google's Web Font Loader from ajax.googleapis.com are served locally after a Scan. The page loads a local copy of the loader, which asks for the local font files.
* Preload: up to two font files you pick, to load earlier.
* Font host log: every font host still seen on your pages, where it came from, and whether it is handled.
* Re-fetch and remove: download one family again, or remove all local fonts.
* WP-CLI commands for the same jobs.
* Copy diagnostics: a plain-text support block you can paste into a support request.

The whole job is free.

Use the plugin to host Google Fonts locally, and remove the requests your visitors' browsers would otherwise make to Google for the fonts it finds.

**What it does not catch**

Some fonts are not replaced. See the Frequently Asked Questions for the list and what to do about each one.

**Nothing changes until the first Scan stores a font.** Activating the plugin changes no page. Deactivating it restores your original fonts.

**Credits**

Web Font Loader (webfont.js) © Google and Typekit, Apache License 2.0; a copy is stored on your site when a Scan finds it, with its licence header kept.

== External services ==

When you press Scan or Re-fetch, your server downloads font stylesheets from fonts.googleapis.com and font files from fonts.gstatic.com (Google Fonts). Your server's IP address and a browser user agent are sent with each request; no visitor data is. Google's terms: https://developers.google.com/fonts/terms; privacy: https://policies.google.com/privacy.

If your pages use Google's Web Font Loader, a Scan also downloads that script once from ajax.googleapis.com, so your pages can load it from your site.

== Frequently Asked Questions ==

= Does this make my site comply with GDPR? =

The plugin stops the requests to Google that it catches. For those fonts, a visitor's browser makes no request to fonts.googleapis.com or fonts.gstatic.com. Whether your site complies with GDPR or any other law is up to you and your advisers. This plugin does not decide it.

= Which fonts are not replaced? =

* Web Font Loader (`webfont.js` with `WebFont.load`): pages that load Google's Web Font Loader from ajax.googleapis.com are served locally after a Scan. These are not caught; the page is left as it is and the font log says "Web Font Loader: not replaced" with the cause: a Web Font Loader bundled in a theme or loaded from another CDN; a call whose families the Scan can't read (a variable, a function call, a joined string, or the `text` or `api` option); a loader added by a script file; and CSS files no handle enqueues (see below).
* `@import` in a stylesheet file your theme or a plugin loads: the plugin serves a rewritten copy from its own folder, for up to 1 file of up to 1 MB (the Scan's copy limit). The original file is never edited. If the file changes after the Scan (often after an update), the original loads until you Scan again.
* Google URLs inside a cache plugin's combined CSS file, or a file that no theme or plugin loads by name. The plugin does not edit files that are not its own. Fix: turn off CSS combining for that file, or ask the theme's author. On our test site (LiteSpeed Cache 7.9.5, CSS combine with "combine inline CSS" on), a font loaded by a Google `<link>` or an inline `@import` was left out of the combined page, so the Scan did not see it and that font was not loaded. No Google request was made either way.
* Adobe Fonts, Bunny Fonts and Font Awesome's CDN. The plugin logs these hosts and does not fetch them.
* Fonts loaded only in wp-admin or the block editor. The plugin is about what visitors see.

= Why does an old browser show a different font? =

The plugin stores only `woff2` files. Older browsers that do not support `woff2` fall back to the next font in your theme's font stack.

= Changed since the Scan: Scan again =

The file with the Google `@import` changed after the Scan, often after an update, so the plugin does not serve its copy and the original file loads. Fix: press Scan again, then clear the page cache.

= Not copied: what the message means =

The plugin did not make a copy of a stylesheet file. The font log shows one of these messages, with its fix:

* "Larger than 1 MB: not copied". Fix: the file is too large to copy; ask the theme's author or plugin's author for a smaller file.
* "Only 1 stylesheet file is copied: not copied". Fix: only one stylesheet file is copied; the others keep their original Google `@import`.
* "Outside wp-content: not copied". Fix: the plugin copies only files inside `wp-content`.
* "Can't read the file: not copied". Fix: give the web server read access to the file, then press Scan again.
* "Can't write the copy: not copied". Fix: give the web server write access to `wp-content/uploads/performant-local-fonts`, then press Scan again.
* "A font in this file could not be fetched: not copied". Fix: press Scan again; if it repeats, check the font host log for the font's host.

= I use a page cache. =

Clear the page cache after each Scan. A cached page can still ask for Google's URLs until it is rebuilt.

= Couldn't load your pages to look for fonts in their HTML =

The Scan asks your own server for your pages, and they did not answer. Cause: the site cannot make requests to itself (a loopback request). Fix: open Tools → Site Health and check the loopback test. If it fails, ask your host to allow the site to call itself, then press Scan again.

= Can't write to wp-content/uploads/performant-local-fonts =

The plugin cannot create or write its folder. Cause: the web server does not have write permission for `wp-content/uploads`. Fix: give the web server write access to that folder, or ask your host, then press Scan again.

= New Google font found: Scan again =

The site now loads a Google font that the last Scan did not find. Fix: press Scan again.

= No Google fonts found =

The Scan did not find any Google font URLs in your styles, `theme.json` or pages. If your site uses no Google Fonts, there is nothing to do. If you expected one, check the font host log on the Local Fonts screen to see which hosts were seen.

= A Scan is already running. =

Another Scan is still running, from the screen or from WP-CLI. Fix: wait for it to finish, then press Scan again. Its progress is shown on the Local Fonts screen.

= How do I get help? =

Go to Settings → Local Fonts, press Copy diagnostics, and paste the block into your support request. Copy diagnostics only copies text to your clipboard; nothing is sent from your site.

== WP-CLI ==

* `wp local-fonts scan`: runs a Scan and prints each family and its result. The command exits with code 1 if any family failed.
* `wp local-fonts status`: prints the families, their files, the total size, and the open rows in the font host log.
* `wp local-fonts clear`: removes all local fonts, as "Remove all local fonts" does on the screen.

== Changelog ==

= Unreleased =
* Pages that load Google's Web Font Loader are served locally after a Scan.

= 0.1.0 =
* The Scan runs as a resumable background job: it reads enqueued styles, theme.json, local stylesheet files and up to 10 of your pages, logs what it cannot replace, then downloads one Google stylesheet per step.
* Settings → Local Fonts: status header, Scan with progress you can leave and resume, the families table with Re-fetch, the preload picker, the font host log and Remove all local fonts.
* Copy diagnostics: a plain-text support block on the screen and in Site Health → Info. Nothing is sent anywhere.
* "Keep fonts and settings when the plugin is deleted" on Settings → Local Fonts. Unticked by default; deleting the plugin removes its fonts and settings unless it is ticked.
* Stylesheet files a theme or plugin loads that contain a Google `@import`: a rewritten copy is served from the plugin's folder, for one file of up to 1 MB. The original file is never edited, and the copy is served only while that file is unchanged since the Scan.
* Readme: what the plugin does, what it does not catch, and the external service it uses.
* Tested with WP Super Cache 3.1.7, LiteSpeed Cache 7.9.5 (CSS combine and minify) and Elementor 4.4.4 on the test site: in our browser tests, no request to a Google font host was made on the tested pages. The test site used a stand-in for Google, so this is not a test against Google itself.
* Once a Scan has stored a font, enqueued Google font stylesheets, preconnect hints and theme.json font faces are swapped for the local copies at render time.
