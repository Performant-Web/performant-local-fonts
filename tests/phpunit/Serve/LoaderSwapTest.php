<?php
/**
 * Covers Serve\LoaderSwap: the enqueued Google webfont.js swapped for the local loader (SPEC F10, §9 component 21).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Serve;

use Performant\LocalFonts\Serve\LoaderSwap;
use Performant\LocalFonts\Store\FontStore;
use WP_Scripts;
use WP_UnitTestCase;

/**
 * Uses the real uploads folder of the test site.
 */
class LoaderSwapTest extends WP_UnitTestCase {

	private const GOOGLE = 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js';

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
	}

	public function tear_down() {
		$this->store->delete_all();
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Stores a family and the loader, and registers the filter.
	 */
	private function stored_with_loader(): void {
		$this->store->put_family( 'https://fonts.googleapis.com/css2?family=Inter', 'css', array(), array( 'Inter' ) );
		$this->store->put_loader( 'window.WebFont={};' );
		( new LoaderSwap( $this->store ) )->register();
	}

	/**
	 * What wp_print_scripts() prints for one enqueued script.
	 *
	 * @param string $src The script URL.
	 */
	private function printed( string $src ): string {
		$scripts = new WP_Scripts();
		$scripts->add( 'fixture-webfont', $src, array(), null );
		ob_start();
		$scripts->do_items( array( 'fixture-webfont' ) );
		return (string) ob_get_clean();
	}

	public function test_loader_is_swapped_for_every_1_x_url_with_the_map_ver() {
		$this->stored_with_loader();
		$ver = $this->store->loader_url();
		$this->assertNotNull( $ver );

		$this->assertStringContainsString( $ver, $this->printed( self::GOOGLE ) );
		$this->assertStringContainsString( $ver, $this->printed( 'https://ajax.googleapis.com/ajax/libs/webfont/1/webfont.js' ) );
		$this->assertStringContainsString( $ver, $this->printed( 'https://ajax.googleapis.com/ajax/libs/webfont/1.6/webfont.js' ) );
		$this->assertStringNotContainsString( 'googleapis', $this->printed( self::GOOGLE ) );
	}

	public function test_without_a_loader_the_output_is_byte_identical() {
		$this->store->put_family( 'https://fonts.googleapis.com/css2?family=Inter', 'css', array(), array( 'Inter' ) );
		$before = $this->printed( self::GOOGLE );

		( new LoaderSwap( $this->store ) )->register();

		$this->assertSame( $before, $this->printed( self::GOOGLE ) );
		$this->assertStringContainsString( 'ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js', $before );
	}

	public function test_other_versions_and_hosts_are_not_swapped() {
		$this->stored_with_loader();

		$this->assertStringContainsString( 'webfont/0.5/webfont.js', $this->printed( 'https://ajax.googleapis.com/ajax/libs/webfont/0.5/webfont.js' ) );
		$this->assertStringContainsString( 'webfont/10.0/webfont.js', $this->printed( 'https://ajax.googleapis.com/ajax/libs/webfont/10.0/webfont.js' ) );
		$this->assertStringContainsString( 'https://example.com/webfont.js', $this->printed( 'https://example.com/webfont.js' ) );
		$this->assertStringContainsString(
			'https://example.com/?x=//ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js',
			$this->printed( 'https://example.com/?x=//ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js' )
		);
	}

	public function test_nothing_is_swapped_in_admin_rest_or_feed() {
		$this->stored_with_loader();
		$ver = $this->store->loader_url();

		set_current_screen( 'dashboard' );
		$this->assertStringNotContainsString( (string) $ver, $this->printed( self::GOOGLE ) );
		set_current_screen( 'front' );

		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/posts';
		$this->assertStringNotContainsString( (string) $ver, $this->printed( self::GOOGLE ) );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );

		$this->go_to( home_url( '/?feed=rss2' ) );
		$this->assertStringNotContainsString( (string) $ver, $this->printed( self::GOOGLE ) );
	}

	public function test_swap_makes_no_http_requests() {
		$this->stored_with_loader();
		$calls = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$calls ) {
				++$calls;
				return $pre;
			}
		);

		$this->printed( self::GOOGLE );

		$this->assertSame( 0, $calls );
	}
}
