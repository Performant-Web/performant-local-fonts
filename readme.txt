=== Performant Local Fonts ===
Tags: google fonts, local fonts, self-host fonts, performance, privacy
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Hosts the Google Fonts your theme and plugins load on your own site. One scan, and no visitor's browser contacts Google for fonts.

== Description ==

Performant Local Fonts is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* The Scan runs as a resumable background job: it reads enqueued styles, theme.json, local stylesheet files and up to 10 of your pages, logs what it cannot replace, then downloads one Google stylesheet per step.
* Settings → Local Fonts: status header, Scan with progress you can leave and resume, the families table with Re-fetch, the preload picker, the font host log and Remove all local fonts.
* Copy diagnostics: a plain-text support block on the screen and in Site Health → Info. Nothing is sent anywhere.
* "Keep fonts and settings when the plugin is deleted" on Settings → Local Fonts. Unticked by default; deleting the plugin removes its fonts and settings unless it is ticked.
