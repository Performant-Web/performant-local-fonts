<?php
/**
 * Test-only stand-in for Google and the fixture theme's fonts (SPEC §8, §12). tests/ never ships (.distignore).
 *
 * tests/e2e/scan.spec.ts copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * It answers fonts.googleapis.com and fonts.gstatic.com from tests/fixtures/google, and makes the home page load
 * Inter (enqueued), Lora (a link) and Roboto Mono (an inline @import), as the fixture theme does.
 *
 * @package Performant\LocalFonts
 */

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		unset( $args );
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$ok   = static fn( string $body, string $type ): array => array(
			'headers'  => array( 'content-type' => $type ),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
		if ( 'fonts.gstatic.com' === $host ) {
			return $ok( 'wOF2' . str_repeat( "\0", 60 ), 'font/woff2' );
		}
		if ( 'fonts.googleapis.com' === $host ) {
			$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
			$name  = 1 === preg_match( '/family=([^&:]+)/', $query, $m ) ? strtolower( str_replace( ' ', '-', urldecode( $m[1] ) ) ) : '';
			$file  = WP_PLUGIN_DIR . '/performant-local-fonts/tests/fixtures/google/' . $name . '.css';
			return is_readable( $file ) ? $ok( (string) file_get_contents( $file ), 'text/css' ) : $preempt; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		}
		return $preempt;
	},
	5,
	3
);

// On the fixture theme the theme supplies these tags itself. Printing them here too would leave two Lora and two
// Roboto Mono tags on the page, so a spec could not tell which one the swap changed.
add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( 'perffonts-fixture' === get_stylesheet() ) {
			return;
		}
		wp_enqueue_style( 'perffonts-fixture-inter', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's URL carries no version.
	}
);

add_action(
	'wp_head',
	static function () {
		if ( 'perffonts-fixture' === get_stylesheet() ) {
			return;
		}
		echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap">' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		echo '<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>' . "\n";
	}
);
