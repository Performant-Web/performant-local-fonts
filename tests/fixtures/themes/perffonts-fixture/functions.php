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
