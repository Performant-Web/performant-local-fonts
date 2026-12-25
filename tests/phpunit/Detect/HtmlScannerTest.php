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

	public function test_other_font_host_stylesheet_is_reported() {
		$finds = HtmlScanner::scan( '<link rel="stylesheet" href="https://use.typekit.net/abc1234.css">' );

		$this->assertSame( array( 'other-host' ), array_column( $finds, 'kind' ) );
	}

	public function test_page_with_no_font_host_gives_nothing() {
		$this->assertSame( array(), HtmlScanner::scan( '<html><head><link rel="stylesheet" href="/a.css"><style>a{color:red}</style></head></html>' ) );
	}
}
