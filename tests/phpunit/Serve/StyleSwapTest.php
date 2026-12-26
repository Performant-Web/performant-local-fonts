<?php
/**
 * Covers Serve\StyleSwap: the render-time swaps for stored Google fonts (SPEC F4, §9 component 11).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Serve;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Serve\StyleSwap;
use Performant\LocalFonts\Store\FontStore;
use WP_Theme_JSON_Data;
use WP_UnitTestCase;

/**
 * Uses the real uploads folder of the test site.
 */
class StyleSwapTest extends WP_UnitTestCase {

	private const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';
	private const FILE  = 'https://fonts.gstatic.com/s/inter/v1/a.woff2';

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
		$_GET = array();
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		parent::tear_down();
	}

	/**
	 * Stores Inter and registers the filters.
	 */
	private function stored(): void {
		$this->store->put_family( self::INTER, 'css', array( 'a.woff2' => 'font' ), array( 'Inter' ) );
		$this->store->put_file( self::FILE, 'bytes', 'Inter' );
		( new StyleSwap( $this->store ) )->register();
	}

	/**
	 * What wp_print_styles() prints for one enqueued style.
	 *
	 * @param string $src The style URL.
	 */
	private function printed( string $src ): string {
		return $this->printed_ver( $src, null );
	}

	/**
	 * Prints one style through a fresh WP_Styles, so core's own styles are not in the output.
	 *
	 * @param string      $src The style URL.
	 * @param string|null $ver The version WordPress appends.
	 */
	private function printed_ver( string $src, ?string $ver ): string {
		$styles = new \WP_Styles();
		$styles->add( 'fonts', $src, array(), $ver );
		ob_start();
		$styles->do_items( 'fonts' );
		return (string) ob_get_clean();
	}

	public function test_stored_style_prints_local_url_with_map_ver() {
		$this->stored();
		$out = $this->printed( self::INTER );
		$this->assertStringContainsString( $this->store->stylesheet_url( GoogleUrl::hash( self::INTER ) ), $out );
		$this->assertStringContainsString( 'ver=' . $this->store->get( GoogleUrl::hash( self::INTER ) )['ver'], $out );
		$this->assertStringNotContainsString( 'fonts.googleapis.com', $out );
	}

	public function test_style_with_wordpress_ver_still_matches() {
		$this->stored();
		$out = $this->printed_ver( self::INTER, '6.0' );
		$this->assertStringContainsString( '<link', $out );
		$this->assertStringContainsString( $this->store->stylesheet_url( GoogleUrl::hash( self::INTER ) ), $out );
		$this->assertStringNotContainsString( 'fonts.googleapis.com', $out );
	}

	public function test_empty_map_registers_nothing_and_output_is_unchanged() {
		$before = $this->printed( self::INTER );
		$swap   = new StyleSwap( $this->store );
		$swap->register();
		$this->assertFalse( has_filter( 'style_loader_src', array( $swap, 'swap_style' ) ) );
		$this->assertFalse( has_filter( 'wp_resource_hints', array( $swap, 'filter_hints' ) ) );
		$this->assertSame( $before, $this->printed( self::INTER ) );
	}

	public function test_unknown_google_style_prints_no_link() {
		$this->stored();
		$out = $this->printed( 'https://fonts.googleapis.com/css2?family=Lato&display=swap' );
		$this->assertStringNotContainsString( '<link', $out );
	}

	public function test_hints_for_google_hosts_are_removed_others_kept() {
		$swap = new StyleSwap( $this->store );
		$pre  = $swap->filter_hints(
			array(
				'https://fonts.gstatic.com',
				array(
					'href'        => 'https://fonts.gstatic.com',
					'crossorigin' => '',
				),
				'https://example.org',
			),
			'preconnect'
		);
		$this->assertSame( array( 'https://example.org' ), $pre );
		$dns = $swap->filter_hints( array( '//fonts.googleapis.com', '//example.org' ), 'dns-prefetch' );
		$this->assertSame( array( '//example.org' ), $dns );
	}

	public function test_theme_json_faces_are_swapped_or_dropped() {
		$this->stored();
		$data = new WP_Theme_JSON_Data(
			array(
				'version'  => 2,
				'settings' => array(
					'typography' => array(
						'fontFamilies' => array(
							array(
								'slug'       => 'inter',
								'name'       => 'Inter',
								'fontFamily' => 'Inter',
								'fontFace'   => array(
									array(
										'fontFamily' => 'Inter',
										'fontWeight' => '400',
										'src'        => array( self::FILE ),
									),
									array(
										'fontFamily' => 'Inter',
										'fontWeight' => '700',
										'src'        => 'https://fonts.gstatic.com/s/inter/v1/missing.woff2',
									),
								),
							),
						),
					),
				),
			),
			'theme'
		);
		$out  = ( new StyleSwap( $this->store ) )->swap_theme_json( $data )->get_data();
		$list = $out['settings']['typography']['fontFamilies'];
		// WordPress keys the families by origin once it has sanitised the data.
		$faces = ( $list['theme'] ?? $list )[0]['fontFace'];
		$this->assertCount( 1, $faces );
		$this->assertSame( $this->store->local_url( self::FILE ), $faces[0]['src'][0] );
	}

	public function test_nothing_is_swapped_in_admin_rest_feed_or_scan() {
		$this->stored();

		set_current_screen( 'dashboard' );
		$this->assertStringContainsString( 'fonts.googleapis.com', $this->printed( self::INTER ) );
		set_current_screen( 'front' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertStringContainsString( 'fonts.googleapis.com', $this->printed( self::INTER ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->go_to( home_url( '/?feed=rss2' ) );
		$this->assertStringContainsString( 'fonts.googleapis.com', $this->printed( self::INTER ) );

		$this->go_to( home_url( '/' ) );
		$_GET[ PageSampler::MARKER ] = wp_hash( PageSampler::MARKER . '|' . gmdate( 'YmdH', time() ) );
		$this->assertStringContainsString( 'fonts.googleapis.com', $this->printed( self::INTER ) );
	}

	public function test_nothing_is_swapped_in_rest() {
		$this->stored();
		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/posts';
		$this->assertStringContainsString( 'fonts.googleapis.com', $this->printed( self::INTER ) );
	}

	public function test_swap_adds_no_queries() {
		$this->stored();
		$this->printed( self::INTER ); // Warm caches.
		$before = get_num_queries();
		$this->printed( self::INTER );
		$this->assertSame( 0, get_num_queries() - $before );
	}
}
