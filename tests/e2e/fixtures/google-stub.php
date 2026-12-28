<?php
/**
 * Test-only stand-in for Google and the fixture theme's fonts (SPEC §8, §12). tests/ never ships (.distignore).
 *
 * tests/e2e/scan.spec.ts copies this file into the tests site's wp-content/mu-plugins and removes it afterwards.
 * It answers fonts.googleapis.com and fonts.gstatic.com from tests/fixtures/google, and makes the home page load
 * Inter (enqueued), Lora (a link) and Roboto Mono (an inline @import), as the fixture theme does.
 * A stylesheet request with no recorded file gets CSS made from a template (perffonts_stub_css()), so the popular
 * themes of tests/e2e/themes.json can be scanned without the network. The option perffonts_stub_themes_only
 * (set by no-google-fonts.spec.ts) turns the three extra fonts off, so a theme's Scan finds only its own fonts.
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
		if ( 'ajax.googleapis.com' === $host && str_contains( (string) $url, '/ajax/libs/webfont/' ) ) {
			$file = WP_PLUGIN_DIR . '/performant-local-fonts/tests/fixtures/google/webfont.js';
			return is_readable( $file ) ? $ok( (string) file_get_contents( $file ), 'text/javascript' ) : $preempt; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		}
		if ( 'fonts.googleapis.com' === $host ) {
			$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
			$name  = 1 === preg_match( '/family=([^&:]+)/', $query, $m ) ? strtolower( str_replace( ' ', '-', urldecode( $m[1] ) ) ) : '';
			$file  = WP_PLUGIN_DIR . '/performant-local-fonts/tests/fixtures/google/' . $name . '.css';
			// Recorded responses keep priority.
			$css = is_readable( $file ) ? (string) file_get_contents( $file ) : perffonts_stub_css( $query ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
			return '' !== $css ? $ok( $css, 'text/css' ) : $preempt;
		}
		return $preempt;
	},
	5,
	3
);

/**
 * Google-like CSS for every family in a css or css2 query: one latin @font-face per requested weight and style,
 * each src a stub woff2 on fonts.gstatic.com (answered above).
 *
 * @param string $query The stylesheet URL's raw query.
 */
function perffonts_stub_css( string $query ): string {
	$css = '';
	preg_match_all( '/(?:^|&)family=([^&]+)/', $query, $matches );
	foreach ( $matches[1] as $value ) {
		foreach ( explode( '|', urldecode( $value ) ) as $family ) {
			$parts = explode( ':', $family, 2 );
			$name  = trim( $parts[0] );
			$slug  = strtolower( str_replace( ' ', '-', $name ) );
			foreach ( perffonts_stub_faces( $parts[1] ?? '' ) as $face ) {
				list( $style, $weight ) = $face;
				$css                   .= "/* latin */\n@font-face {\n  font-family: '{$name}';\n  font-style: {$style};\n  font-weight: {$weight};\n"
					. "  src: url(https://fonts.gstatic.com/s/{$slug}/stub/{$slug}-{$style}-{$weight}-latin.woff2) format('woff2');\n"
					. "  unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+2000-206F;\n}\n";
			}
		}
	}
	return $css;
}

/**
 * The [style, weight] pairs an axis spec asks for: css2 ("ital,wght@0,400;1,700", "wght@300..700") or css
 * ("400,400italic,700i"). None means regular 400.
 *
 * @param string $spec The part after the family name's colon.
 * @return array<int, array{0: string, 1: string}>
 */
function perffonts_stub_faces( string $spec ): array {
	$faces = array();
	if ( str_contains( $spec, '@' ) ) {
		list( $axes, $tuples ) = explode( '@', $spec, 2 );
		$axes                  = explode( ',', $axes );
		foreach ( explode( ';', $tuples ) as $tuple ) {
			$values  = array_combine( $axes, array_pad( explode( ',', $tuple ), count( $axes ), '' ) );
			$faces[] = array( '1' === ( $values['ital'] ?? '0' ) ? 'italic' : 'normal', $values['wght'] ?? '400' );
		}
	} elseif ( '' !== $spec ) {
		foreach ( explode( ',', $spec ) as $variant ) {
			$weight  = (string) (int) $variant;
			$faces[] = array( preg_match( '/i(talic)?$/', $variant ) ? 'italic' : 'normal', '0' === $weight ? '400' : $weight );
		}
	}
	return $faces ? $faces : array( array( 'normal', '400' ) );
}

// On the fixture theme the theme supplies these tags itself. Printing them here too would leave two Lora and two
// Roboto Mono tags on the page, so a spec could not tell which one the swap changed.
add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( 'perffonts-fixture' === get_stylesheet() || get_option( 'perffonts_stub_themes_only' ) ) {
			return;
		}
		wp_enqueue_style( 'perffonts-fixture-inter', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's URL carries no version.
	}
);

// SPEC F9: a local stylesheet file with a Google @import, enqueued only while a spec sets perffonts_fixture_legacy,
// whatever the theme. It is the plugin's own fixture, so the file sits under wp-content and the Scan may copy it.
add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( get_option( 'perffonts_fixture_legacy' ) ) {
			wp_enqueue_style( 'fixture-legacy', plugins_url( 'tests/fixtures/themes/perffonts-fixture/legacy.css', WP_PLUGIN_DIR . '/performant-local-fonts/performant-local-fonts.php' ), array(), '1.0.0' );
		}
	}
);

add_action(
	'wp_head',
	static function () {
		if ( 'perffonts-fixture' === get_stylesheet() || get_option( 'perffonts_stub_themes_only' ) ) {
			return;
		}
		echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap">' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
		echo '<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>' . "\n";
	}
);

// SPEC F10: Web Font Loader on two pages, printed only while a spec sets perffonts_fixture_wfl, whatever the theme
// (the fixture theme prints the same markup itself, so it is skipped here). With perffonts_fixture_wfl_unreadable the
// inline page's families are a variable, which the Scan can't read.
add_action(
	'wp_head',
	static function () {
		if ( ! get_option( 'perffonts_fixture_wfl' ) || 'perffonts-fixture' === get_stylesheet() || ! is_page( 'wfl-inline' ) ) {
			return;
		}
		$icons    = plugins_url( 'tests/fixtures/themes/perffonts-fixture/icons.css', WP_PLUGIN_DIR . '/performant-local-fonts/performant-local-fonts.php' );
		$families = get_option( 'perffonts_fixture_wfl_unreadable' ) ? "var f = ['Open Sans:400,700italic:latin'];\n" : '';
		$list     = $families ? 'f' : "['Open Sans:400,700italic:latin']";
		echo "<script>\n" . $families // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed text.
			. "WebFontConfig = { google: { families: " . $list . " }, custom: { families: ['Fixture Icons'], urls: ['" . esc_js( $icons ) . "'] } };\n" // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			. "(function(d) { var wf = d.createElement('script'), s = d.scripts[0];\n"
			. "wf.src = 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js';\n"
			. "wf.async = true; s.parentNode.insertBefore(wf, s); })(document);\n"
			. "</script>\n";
	}
);

add_action(
	'wp_enqueue_scripts',
	static function () {
		if ( get_option( 'perffonts_fixture_wfl' ) && 'perffonts-fixture' !== get_stylesheet() && is_page( 'wfl-enqueued' ) ) {
			$base = WP_PLUGIN_DIR . '/performant-local-fonts/performant-local-fonts.php';
			wp_enqueue_script( 'fixture-webfont', 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js', array(), null, false ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's URL carries no version.
			wp_enqueue_script( 'fixture-wfl', plugins_url( 'tests/fixtures/themes/perffonts-fixture/wfl.js', $base ), array( 'fixture-webfont' ), '1.0.0', false );
		}
	}
);

add_filter(
	'perffonts_scan_urls',
	static function ( $urls ) {
		if ( get_option( 'perffonts_fixture_wfl' ) ) {
			$urls   = (array) $urls;
			$urls[] = home_url( '/wfl-inline/' );
			$urls[] = home_url( '/wfl-enqueued/' );
		}
		return $urls;
	}
);
