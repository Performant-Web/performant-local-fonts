<?php
/**
 * Covers Detect\HtmlScanner: font-host links, styles, hints and loaders in a page's HTML.
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources, WordPress.NamingConventions.PrefixAllGlobals -- Test HTML is the input, not output the plugin prints.

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\HtmlScanner;
use WP_UnitTestCase;

/**
 * Pure string work on HTML; the fixture theme's wp_head is rendered, never requested.
 */
class HtmlScannerTest extends WP_UnitTestCase {

	public function tear_down() {
		// Printed styles are remembered in a global; other tests must see a fresh queue.
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	public function test_fixture_theme_head_gives_links_import_and_hint_in_order() {
		switch_theme( 'perffonts-fixture' );
		// The same load the stub test does: require, not require_once, so the hooks exist in this test.
		require get_stylesheet_directory() . '/functions.php';
		do_action( 'wp_enqueue_scripts' );
		ob_start();
		wp_head();
		$head = (string) ob_get_clean();

		$finds = HtmlScanner::scan( $head );
		$kinds = array_column( $finds, 'kind' );

		$this->assertSame( array( 'hint', 'link', 'hint', 'link', 'import' ), $kinds );
		$this->assertSame( array( 'Inter' ), $finds[1]['families'] );
		$this->assertSame( array( 'Lora' ), $finds[3]['families'] );
		$this->assertStringContainsString( 'Roboto', $finds[ count( $finds ) - 1 ]['url'] );
	}

	public function test_enqueued_inter_link_comes_before_the_lora_link() {
		wp_enqueue_style( 'perffonts-t', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		ob_start();
		wp_print_styles( 'perffonts-t' );
		$html = (string) ob_get_clean() . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap">';

		$finds = HtmlScanner::scan( $html );

		$this->assertSame( array( 'Inter' ), $finds[0]['families'] );
		$this->assertSame( array( 'Lora' ), $finds[1]['families'] );
	}

	public function test_import_in_style_is_found_with_roboto_mono() {
		$finds = HtmlScanner::scan( '<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>' );

		$this->assertSame( 'import', $finds[0]['kind'] );
		$this->assertStringContainsString( 'Roboto', $finds[0]['url'] );
	}

	public function test_protocol_relative_escaped_link_gives_two_families() {
		$finds = HtmlScanner::scan( '<link rel="stylesheet" href="//fonts.googleapis.com/css?family=A|B&amp;display=swap">' );

		$this->assertCount( 1, $finds );
		$this->assertSame( 'link', $finds[0]['kind'] );
		$this->assertSame( array( 'A', 'B' ), $finds[0]['families'] );
	}

	public function test_hints_on_google_hosts_are_found() {
		$html  = '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
		$html .= '<link rel="dns-prefetch" href="//fonts.googleapis.com">';
		$html .= '<link rel="preconnect" href="https://example.com">';

		$this->assertSame( array( 'hint', 'hint' ), array_column( HtmlScanner::scan( $html ), 'kind' ) );
	}

	public function test_comments_and_script_strings_are_left_alone() {
		$this->assertSame( array(), HtmlScanner::scan( '<!-- <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=X"> -->' ) );
		$this->assertSame( array(), HtmlScanner::scan( '<script>var u="https://fonts.googleapis.com/css2?family=X"</script>' ) );
	}

	public function test_web_font_loader_script_and_inline_call_are_found() {
		$html  = '<script src="https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js"></script>';
		$html .= '<script>WebFont.load({google:{families:["Inter"]}});</script>';
		$html .= '<script src="https://ajax.googleapis.com/ajax/libs/jquery/3/jquery.js"></script>';

		$this->assertSame( array( 'webfont-loader', 'webfont-loader' ), array_column( HtmlScanner::scan( $html ), 'kind' ) );
	}

	public function test_async_snippet_gives_one_row_with_its_url_and_script_text() {
		$js    = "WebFontConfig = { google: { families: ['Open Sans:400'] } };(function(){var wf=document.createElement('script');wf.src='https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js';})();";
		$finds = HtmlScanner::scan( '<script>' . $js . '</script>' );

		$this->assertCount( 1, $finds );
		$this->assertSame( 'webfont-loader', $finds[0]['kind'] );
		$this->assertSame( 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js', $finds[0]['url'] );
		$this->assertSame( $js, $finds[0]['script'] );
	}

	public function test_loader_script_src_has_empty_script_text() {
		$finds = HtmlScanner::scan( '<script src="https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js"></script>' );

		$this->assertSame( '', $finds[0]['script'] );
	}

	public function test_webfont_js_on_another_host_is_webfont_loader_other() {
		$finds = HtmlScanner::scan( '<script src="/wp-content/themes/x/js/webfont.js"></script>' );

		$this->assertSame( array( 'webfont-loader-other' ), array_column( $finds, 'kind' ) );
		$this->assertSame( '/wp-content/themes/x/js/webfont.js', $finds[0]['url'] );
	}

	public function test_other_font_host_stylesheet_is_reported() {
		$finds = HtmlScanner::scan( '<link rel="stylesheet" href="https://use.typekit.net/abc1234.css">' );

		$this->assertSame( array( 'other-host' ), array_column( $finds, 'kind' ) );
	}

	public function test_page_with_no_font_host_gives_nothing() {
		$this->assertSame( array(), HtmlScanner::scan( '<html><head><link rel="stylesheet" href="/a.css"><style>a{color:red}</style></head></html>' ) );
	}

	public function test_a_page_over_4_mb_is_still_scanned() {
		$padding = str_repeat( '<p>padding text</p>', 300000 ); // Well over 4 MB.
		$html    = '<html><body>' . $padding . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter"></body></html>';

		$this->assertGreaterThan( 4194304, strlen( $html ) );
		$this->assertSame( array( 'link' ), array_column( HtmlScanner::scan( $html ), 'kind' ) );
	}

	public function test_preconnect_and_dns_prefetch_to_other_font_hosts_give_nothing() {
		$html  = '<link rel="preconnect" href="https://use.typekit.net">';
		$html .= '<link rel="dns-prefetch" href="//fonts.bunny.net">';

		$this->assertSame( array(), HtmlScanner::scan( $html ) );
	}

	public function test_preload_of_a_font_on_another_font_host_is_other_host() {
		$finds = HtmlScanner::scan( '<link rel="preload" as="font" href="https://fonts.bunny.net/x.woff2">' );

		$this->assertSame( array( 'other-host' ), array_column( $finds, 'kind' ) );
	}

	public function test_preload_of_a_font_on_google_file_host_is_hint() {
		$finds = HtmlScanner::scan( '<link rel="preload" as="font" href="https://fonts.gstatic.com/s/x.woff2">' );

		$this->assertSame( array( 'hint' ), array_column( $finds, 'kind' ) );
	}

	public function test_font_face_in_a_style_element_with_gstatic_source_is_found() {
		$css   = '@font-face{font-family:"Inter";src:url(https://fonts.gstatic.com/s/inter/v1/x.woff2) format("woff2");}';
		$finds = HtmlScanner::scan( '<style>' . $css . '</style>' );

		$this->assertSame( array( 'font-face' ), array_column( $finds, 'kind' ) );
	}
}
