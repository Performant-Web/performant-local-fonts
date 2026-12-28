<?php
/**
 * Fixture theme: loads Google Fonts four ways (SPEC §8).
 *
 * @package Performant\LocalFonts
 */

add_action(
	'wp_enqueue_scripts',
	static function () {
		wp_enqueue_style( 'perffonts-fixture-inter', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's URL carries no version.
	}
);

add_action(
	'wp_head',
	static function () {
		echo '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap">' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		echo '<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>' . "\n";
	}
);

// v0.2 (SPEC F9): a local stylesheet file with a Google @import, enqueued only when a test asks for it.
add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( get_option( 'perffonts_fixture_legacy' ) ) {
			wp_enqueue_style( 'fixture-legacy', get_stylesheet_directory_uri() . '/legacy.css', array(), '1.0.0' );
		}
	}
);

// v0.3 (SPEC F10): Web Font Loader on two pages, only when a test asks for it.
add_action(
	'wp_head',
	static function () {
		if ( ! get_option( 'perffonts_fixture_wfl' ) || ! is_page( 'wfl-inline' ) ) {
			return;
		}
		$icons = esc_url_raw( get_stylesheet_directory_uri() . '/icons.css' );
		echo "<script>\n"
			. "WebFontConfig = { google: { families: ['Open Sans:400,700italic:latin'] }, custom: { families: ['Fixture Icons'], urls: ['" . esc_js( $icons ) . "'] } };\n"
			. "(function(d) { var wf = d.createElement('script'), s = d.scripts[0];\n"
			. "wf.src = 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js';\n"
			. "wf.async = true; s.parentNode.insertBefore(wf, s); })(document);\n"
			. "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed text; the URL is escaped above.
	}
);

add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( get_option( 'perffonts_fixture_wfl' ) && is_page( 'wfl-enqueued' ) ) {
			wp_enqueue_script( 'fixture-webfont', 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js', array(), null, false ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's URL carries no version.
			wp_enqueue_script( 'fixture-wfl', get_stylesheet_directory_uri() . '/wfl.js', array( 'fixture-webfont' ), '1.0.0', false );
		}
	}
);
