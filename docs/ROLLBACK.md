# Rollback

How to go back from Performant Local Fonts, what the plugin leaves in the database and on disk, and what deactivating it stops. Each claim names the code that proves it.

## Going back to an earlier zip

Version 0.1.0 is the first release, so there is no earlier zip to go back to. To undo 0.1.0:

1. Press **Remove all local fonts** on Settings → Local Fonts. The font files, the font map, the last Scan's state and the preload choices are deleted, and pages load their fonts as before the first Scan (`src/Admin/FontsRest.php`, `remove_all_families()`). The host log is kept.
2. Deactivate the plugin, then delete it. Deleting removes the plugin's options and folder unless **Keep fonts and settings when the plugin is deleted** is ticked (`uninstall.php`, `src/Lifecycle.php`).

Once a later release exists, to go back to an earlier zip: deactivate the plugin, upload the older zip under Plugins → Add New → Upload, then activate it. Read that release's changelog in `readme.txt` for any data note before you do.

## What deactivating stops

Deactivation keeps every option and file (`src/Lifecycle.php`, `deactivate()`, which does nothing). With the plugin off:

- No page is changed. Each page loads its Google fonts again, as it did before the plugin was active. A page cached by a page-cache plugin keeps its local URLs until the cache is cleared.
- Nothing is fetched and no font is served from the plugin's folder.
- A Scan that was running stops at its next batch, and its state stays "running" until its lock expires after 10 minutes (`src/Scan/ScanJob.php`, `LOCK_TTL`). Until then, a Scan pressed after reactivation reports "A Scan is already running" (`begin()`).

Activation changes nothing either (`src/Lifecycle.php`, `activate()`).

## What the plugin stores

| What | Where | Removed by "Remove all local fonts" | Removed on uninstall |
| --- | --- | --- | --- |
| Font map: each Google URL, its local stylesheet and files, and any copied stylesheet files | option `perffonts_map` (autoloaded) | yes (the map is emptied) | yes |
| Preload choices (up to 2 files) and the "Keep" tick | option `perffonts_settings` (autoloaded) | the preload choices are removed; the tick stays | yes |
| Last Scan's state and results | option `perffonts_scan` | yes | yes |
| Font host log, up to 500 rows | option `perffonts_host_log` | no (the log is kept) | yes |
| Font files, rewritten CSS, copies of stylesheet files | folder `wp-content/uploads/performant-local-fonts/`, per site on multisite | yes (contents deleted; the `index.php` guard stays) | yes, unless "Keep" is ticked |
| A pending Scan batch | WP-Cron event `perffonts_scan_batch`, only while a Scan runs (`src/Scan/ScanJob.php`, `schedule()`) | not applicable | **no** |

Sources: the option list is `Lifecycle::OPTIONS` in `src/Lifecycle.php`, which the uninstall code uses. The folder is `Lifecycle::folder()`. The plugin creates no custom database tables and no transients (`grep` of `src/` finds none).

### Known leftover

Uninstall does not clear the `perffonts_scan_batch` cron event, and neither does deactivation. If a Scan was running when the plugin was deleted, WP-Cron runs that event once with no callback attached and nothing happens. To list and remove it by hand:

```sh
wp cron event list                              # look for perffonts_scan_batch
wp cron event delete perffonts_scan_batch
```

## Keeping data

Ticking **Keep fonts and settings when the plugin is deleted** on Settings → Local Fonts makes uninstall return early for that site. The options and the folder stay in place for a later reinstall (`src/Lifecycle.php`, `uninstall_current_site()`). On multisite, each site has its own tick and is handled on its own.

## Checking a rollback

```sh
wp option get perffonts_map --format=json     # empty or missing after Remove all or uninstall
wp local-fonts status                          # "Not scanned yet" when no font is stored
```
