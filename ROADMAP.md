# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**Then: v0.2** (SPEC §7 "v0.2" and the **v0.2** parity rows). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25), but each builds on the v0.1 component it extends.

**v0.2 build order:** (1) `Fetch\FileCopier` with `FileCopierTest` and the fixture's `legacy.css` (SPEC §9 component 17, F9); needs `Detect\CssScanner`, `Fetch\CssRewriter` and `Store\FontStore` from v0.1. (2) `Serve\FileSwap` with `FileSwapTest` and the "Changed since the Scan" log state (component 18), and the `NoForeignWritesTest` addition. (3) The Scan job and `wp local-fonts scan` call the copier; the screen shows the copied files and the amber status. (4) `legacy-file.spec.ts`, the §10 budget tests and the readme wording last.

**Then: v0.3** (SPEC §7 "v0.3", F10: Web Font Loader served locally; factory DECISIONS row 136, #135). v0.3 does not hold up the first release; its issues are filed once the SPEC change merges.

**v0.3 build order:** (1) `Detect\WebFontScanner` with `WebFontScannerTest` (component 19); `HtmlScanner` hands it the script text it already finds. (2) The Scan job reads up to 20 of a page's own enqueued script files for a config and fetches the families it finds (F3). (3) `Fetch\LoaderBuilder` with `LoaderBuilderTest` and the recorded `webfont.js` fixture (component 20, §15.10). (4) `Serve\LoaderSwap` with `LoaderSwapTest`, the `FrontEndOutboundTest` addition and the autoload measurement (component 21, §15.11). (5) The two fixture pages, `webfont-loader.spec.ts`, the screen's "Web Font Loader" source, the §10 budget tests and the readme's External services and wording last.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
