<?php
/**
 * Test-only: seven more enqueued Google families on top of the fixture theme's three, for the 10-family case of
 * SPEC §15.3 (tests/e2e/large-fixture.spec.ts copies this into mu-plugins and removes it afterwards).
 * The Google stand-in (google-stub.php) answers them. Each is its own stylesheet, as a theme or plugin would enqueue it.
 *
 * @package Performant\LocalFonts
 */

add_action(
	'wp_enqueue_scripts',
	static function () {
		foreach ( array( 'Open+Sans', 'Roboto', 'Montserrat', 'Work+Sans', 'Lato', 'Raleway', 'Nunito' ) as $family ) {
			wp_enqueue_style( 'perffonts-large-' . strtolower( $family ), 'https://fonts.googleapis.com/css2?family=' . $family . ':wght@400;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's URL carries no version.
		}
	}
);
