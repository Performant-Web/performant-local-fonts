<?php
/**
 * Covers Serve\HtmlSwap: the output buffer that swaps or removes Google font URLs (SPEC F4, §9 component 12).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The HTML under test.

namespace Performant\LocalFonts\Tests\Serve;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\HtmlSwap;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Calls the buffer callback on the fixture theme's head and on crafted HTML.
 */
class HtmlSwapTest extends WP_UnitTestCase {

	private const LORA  = 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap';
	private const MONO  = 'https://fonts.googleapis.com/css2?family=Roboto+Mono';
	private const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';
	private const FILE  = 'https://fonts.gstatic.com/s/inter/v1/a.woff2';

	/**
	 * What the fixture theme's wp_head prints (SPEC §8).
	 */
	private const HEAD = '<head><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&amp;display=swap">
<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>
</head>';

	/**
	 * The store.
	 *
	 * @var FontStore
	 */
	private $store;

	public function set_up() {
		parent::set_up();
		$this->store = new FontStore();
		$this->store->delete_all();
		delete_option( HostLog::OPTION );
	}

	public function tear_down() {
		$this->store->delete_all();
		delete_option( HostLog::OPTION );
		remove_all_filters( 'perffonts_skip_html' );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the style queue.
		parent::tear_down();
	}

	/**
	 * Stores a family under its Google URL.
	 *
	 * @param string $url  Google CSS URL.
	 * @param string $name Family name.
	 */
	private function store( string $url, string $name ): void {
		$this->store->put_family( $url, 'css', array( 'a.woff2' => 'font' ), array( $name ) );
	}

	/**
	 * A fresh HtmlSwap.
	 */
	private function swapper(): HtmlSwap {
		return new HtmlSwap( $this->store, new HostLog() );
	}

	public function test_buffer_is_registered_only_when_a_family_is_stored() {
		$swap = $this->swapper();
		$swap->register();
		$this->assertFalse( has_action( 'template_redirect', array( $swap, 'start' ) ) );

		$this->store( self::LORA, 'Lora' );
		$swap->register();
		$this->assertSame( 1000, has_action( 'template_redirect', array( $swap, 'start' ) ) );
	}

	public function test_stored_families_are_swapped_and_hints_removed() {
		$this->store( self::LORA, 'Lora' );
		$this->store( self::MONO, 'Roboto Mono' );
		$out = $this->swapper()->swap( self::HEAD );

		$this->assertStringContainsString( 'href="' . $this->store->stylesheet_url( GoogleUrl::hash( (string) GoogleUrl::normalise( self::LORA ) ) ), $out );
		$this->assertStringContainsString( '@import url(' . $this->store->stylesheet_url( GoogleUrl::hash( (string) GoogleUrl::normalise( self::MONO ) ) ) . ');', $out );
		$this->assertStringNotContainsString( 'fonts.googleapis.com', $out );
		$this->assertStringNotContainsString( 'fonts.gstatic.com', $out );
		$this->assertStringNotContainsString( 'preconnect', $out );
	}

	public function test_a_link_with_no_map_entry_is_removed_and_logged_once() {
		$this->store( self::MONO, 'Roboto Mono' );
		$html = '<head><link rel="stylesheet" href="' . self::LORA . '"><title>x</title></head>';
		$out  = $this->swapper()->swap( $html );

		$this->assertSame( '<head><title>x</title></head>', $out );
		$rows = ( new HostLog() )->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( HostLog::STATE_REMOVED, $rows[0]['state'] );
		$this->assertSame( 'link', $rows[0]['source'] );

		$writes = 0;
		add_filter(
			'pre_update_option_' . HostLog::OPTION,
			static function ( $value ) use ( &$writes ) {
				++$writes;
				return $value;
			}
		);
		$this->swapper()->swap( $html );
		$this->assertSame( 0, $writes );
	}

	public function test_unstored_import_is_removed_from_the_style() {
		$this->store( self::LORA, 'Lora' );
		$out = $this->swapper()->swap( '<style>@import url(' . self::MONO . ');body{color:red}</style>' );
		$this->assertSame( '<style>body{color:red}</style>', $out );
	}

	public function test_urls_in_comments_and_scripts_are_left_alone() {
		$this->store( self::LORA, 'Lora' );
		$html = '<!-- <link rel="stylesheet" href="' . self::MONO . '"> --><script>var u = "' . self::MONO . '";</script>';
		$this->assertSame( $html, $this->swapper()->swap( $html ) );
	}

	public function test_page_without_google_host_is_unchanged() {
		$this->store( self::LORA, 'Lora' );
		$html = "<html><head><style>a{b:c}</style></head><body>x</body></html>\n";
		$this->assertSame( $html, $this->swapper()->swap( $html ) );
	}

	public function test_skip_filter_stops_the_buffer() {
		$this->store( self::LORA, 'Lora' );
		add_filter( 'perffonts_skip_html', '__return_true' );
		$level = ob_get_level();
		$this->swapper()->start();
		$this->assertSame( $level, ob_get_level() );
	}

	public function test_skipped_google_page_passes_through_byte_for_byte() {
		$this->store( self::INTER, 'Inter' );
		add_filter( 'perffonts_skip_html', '__return_true' );
		$swap = $this->swapper();
		$base = ob_get_level();
		ob_start();
		$swap->start();
		echo self::HEAD; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test HTML.
		while ( ob_get_level() > $base + 1 ) {
			ob_end_flush();
		}
		$this->assertSame( self::HEAD, ob_get_clean() );
	}

	public function test_empty_map_leaves_the_fixture_head_as_without_the_plugin() {
		switch_theme( 'perffonts-fixture' );
		remove_all_actions( 'wp_head' ); // Core's one-time output would differ between two renders; keep the theme's own.
		require __DIR__ . '/../../fixtures/themes/perffonts-fixture/functions.php'; // Hooks the theme adds on load.
		$this->go_to( home_url( '/' ) );
		$plain = $this->render_head( null );
		$swap  = $this->swapper();
		$this->assertSame( $plain, $this->render_head( $swap ) );
		$this->assertStringContainsString( 'fonts.googleapis.com', $plain );
	}

	public function test_hints_are_removed_and_not_logged() {
		$this->store( self::LORA, 'Lora' );
		$this->store( self::MONO, 'Roboto Mono' );
		$this->swapper()->swap( self::HEAD );
		foreach ( ( new HostLog() )->rows() as $row ) {
			$this->assertNotSame( 'hint', $row['source'] );
		}
	}

	public function test_a_removed_link_with_a_gt_in_an_attribute_leaves_the_rest_intact() {
		$this->store( self::MONO, 'Roboto Mono' );
		$html = '<head><link title="a>b" rel="stylesheet" href="' . self::LORA . '"><title>x</title></head>';
		$this->assertSame( '<head><title>x</title></head>', $this->swapper()->swap( $html ) );
	}

	/**
	 * The fixture theme's head as the buffer leaves it; null means the plugin's hooks are absent.
	 *
	 * @param HtmlSwap|null $swap The swap to register, or null.
	 */
	private function render_head( ?HtmlSwap $swap ): string {
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Print the enqueued styles again.
		$base                 = ob_get_level();
		ob_start();
		if ( $swap ) {
			$swap->register();
			if ( has_action( 'template_redirect', array( $swap, 'start' ) ) ) {
				$swap->start();
			}
		}
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		while ( ob_get_level() > $base + 1 ) {
			ob_end_flush();
		}
		return (string) ob_get_clean();
	}

	public function test_font_face_with_stored_file_points_local() {
		$this->store->put_file( self::FILE, 'bytes', 'Inter' );
		$local = $this->store->local_url( self::FILE );
		$out   = $this->swapper()->swap( '<style>@font-face{font-family:Inter;src:url(' . self::FILE . ') format("woff2")}</style>' );
		$this->assertStringContainsString( 'url("' . $local . '") format("woff2")', $out );
		$this->assertStringNotContainsString( 'gstatic', $out );
	}

	public function test_font_face_with_unstored_file_is_removed() {
		$this->store( self::INTER, 'Inter' );
		$out = $this->swapper()->swap( '<style>@font-face{font-family:X;src:url(' . self::FILE . ')}p{b:c}</style>' );
		$this->assertSame( '<style>p{b:c}</style>', $out );
	}

	public function test_a_google_url_in_a_non_loader_script_string_is_left_alone() {
		$store = new FontStore();
		$store->put_family( self::INTER, 'css', array(), array( 'Inter' ) );
		$store->put_loader( 'window.WebFont={};' );
		$page = "<html><script>var u = 'https://fonts.googleapis.com/css2?family=Zed';</script></html>";

		$this->assertSame( $page, ( new HtmlSwap( $store, new HostLog() ) )->swap( $page ) );
		$store->delete_all();
	}
}
