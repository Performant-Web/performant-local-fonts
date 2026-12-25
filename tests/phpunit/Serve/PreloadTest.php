<?php
/**
 * Covers Serve\Preload: the owner's preload choices and their tags (SPEC F5, §9 component 13).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound, WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The HTML and fixtures under test.

namespace Performant\LocalFonts\Tests\Serve;

use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\HtmlSwap;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Stores Inter (two weights, latin and latin-ext) and Lora (no subset comments).
 */
class PreloadTest extends WP_UnitTestCase {

	private const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';
	private const LORA  = 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap';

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
		delete_option( Preload::OPTION );
		$this->store->put_family(
			self::INTER,
			$this->css( 'Inter', array( '400' => 'i4', '700' => 'i7' ), true ),
			array( 'i4l.woff2' => 'x', 'i4e.woff2' => 'x', 'i7l.woff2' => 'x', 'i7e.woff2' => 'x' ),
			array( 'Inter' )
		);
		$this->store->put_family(
			self::LORA,
			$this->css( 'Lora', array( '400' => 'l4', '500' => 'l5' ), false ),
			array( 'l4.woff2' => 'x', 'l5.woff2' => 'x' ),
			array( 'Lora' )
		);
	}

	public function tear_down() {
		$this->store->delete_all();
		delete_option( Preload::OPTION );
		wp_styles()->queue = array();
		remove_all_actions( 'wp_head' );
		parent::tear_down();
	}

	/**
	 * A stored style.css with local file URLs.
	 *
	 * @param string               $family  Family.
	 * @param array<string,string> $weights Weight => file prefix.
	 * @param bool                 $subsets Whether to print latin and latin-ext blocks.
	 */
	private function css( string $family, array $weights, bool $subsets ): string {
		$css = '';
		foreach ( $weights as $weight => $prefix ) {
			foreach ( $subsets ? array( 'latin-ext' => 'e', 'latin' => 'l' ) : array( '' => '' ) as $subset => $suffix ) {
				$css .= ( $subset ? "/* $subset */\n" : '' ) . "@font-face { font-family: '$family'; font-style: normal; font-weight: $weight; src: url(https://example.test/up/$prefix$suffix.woff2) format('woff2'); }\n";
			}
		}
		return $css;
	}

	/**
	 * The ids of the faces of one family.
	 *
	 * @param string $family Family.
	 * @return string[]
	 */
	private function ids( string $family ): array {
		$ids = array();
		foreach ( ( new Preload( $this->store ) )->options() as $option ) {
			if ( $family === $option['family'] ) {
				$ids[] = $option['id'];
			}
		}
		return $ids;
	}

	/**
	 * What wp_head prints from our callback with a style enqueued.
	 *
	 * @param string|null $src Enqueued Google URL, or null for none.
	 */
	private function head( ?string $src ): string {
		$preload = new Preload( $this->store );
		$preload->register();
		wp_styles()->registered = array();
		if ( $src ) {
			wp_enqueue_style( 'fonts', $src, array(), null );
		}
		ob_start();
		$preload->print_tags();
		return (string) ob_get_clean();
	}

	public function test_options_offer_latin_only_when_there_is_one() {
		$options = ( new Preload( $this->store ) )->options();
		$inter   = array_values( array_filter( $options, static fn( $o ) => 'Inter' === $o['family'] ) );
		$this->assertSame( array( '400', '700' ), wp_list_pluck( $inter, 'weight' ) );
		$this->assertSame( array( 'latin', 'latin' ), wp_list_pluck( $inter, 'subset' ) );
		$this->assertStringEndsWith( ':i4l.woff2', $inter[0]['id'] );
		$this->assertCount( 2, $this->ids( 'Lora' ) );
		$this->assertSame( 'Inter', $options[0]['family'] );
	}

	public function test_save_two_stores_three_is_refused() {
		$preload = new Preload( $this->store );
		$ids     = array_merge( $this->ids( 'Inter' ), $this->ids( 'Lora' ) );
		$this->assertTrue( $preload->save( array_slice( $ids, 0, 2 ) ) );
		$this->assertSame( array_slice( $ids, 0, 2 ), get_option( Preload::OPTION )['preload'] );

		$error = $preload->save( array_slice( $ids, 0, 3 ) );
		$this->assertSame( 'perffonts_preload_invalid', $error->get_error_code() );
		$this->assertSame( 400, $error->get_error_data()['status'] );
		$this->assertSame( array_slice( $ids, 0, 2 ), get_option( Preload::OPTION )['preload'] );

		$this->assertWPError( $preload->save( array( 'nope:x.woff2' ) ) );
	}

	public function test_page_that_enqueues_inter_prints_two_tags() {
		( new Preload( $this->store ) )->save( $this->ids( 'Inter' ) );
		$out = $this->head( self::INTER );
		$this->assertSame( 2, substr_count( $out, '<link rel="preload"' ) );
		$this->assertSame( 2, substr_count( $out, ' as="font" type="font/woff2" crossorigin>' ) );
		$this->assertStringContainsString( '/i4l.woff2', $out );
		$this->assertSame( '', $this->head( self::LORA ) );
		$this->assertSame( '', $this->head( null ) );
	}

	public function test_hard_coded_link_gets_preload_from_html_swap() {
		$ids     = $this->ids( 'Lora' );
		$preload = new Preload( $this->store );
		$preload->save( array( $ids[0] ) );
		$swap = new HtmlSwap( $this->store, new HostLog(), $preload );
		$html = $swap->swap( '<html><head><link rel="stylesheet" href="' . esc_attr( self::LORA ) . '"></head><body></body></html>' );
		$this->assertSame( 1, substr_count( $html, 'rel="preload"' ) );
		$this->assertLessThan( strpos( $html, '</head>' ), strpos( $html, 'rel="preload"' ) );

		$none = $swap->swap( '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nope"></head></html>' );
		$this->assertStringNotContainsString( 'rel="preload"', $none );
	}

	public function test_no_callback_without_a_choice() {
		$preload = new Preload( $this->store );
		$preload->register();
		$this->assertFalse( has_action( 'wp_head', array( $preload, 'print_tags' ) ) );
		$preload->save( array( $this->ids( 'Lora' )[0] ) );
		wp_cache_delete( 'alloptions', 'options' );
		$preload->register();
		$this->assertSame( 1, has_action( 'wp_head', array( $preload, 'print_tags' ) ) );
	}

	public function test_map_and_settings_stay_under_2_kb() {
		$this->store->put_family( 'https://fonts.googleapis.com/css2?family=Roboto+Mono', $this->css( 'Roboto Mono', array( '400' => 'r4' ), false ), array( 'r4.woff2' => 'x' ), array( 'Roboto Mono' ) );
		( new Preload( $this->store ) )->save( array_slice( $this->ids( 'Inter' ), 0, 2 ) );
		$bytes = strlen( (string) wp_json_encode( get_option( FontStore::OPTION ) ) ) + strlen( (string) wp_json_encode( get_option( Preload::OPTION ) ) );
		$this->assertLessThan( 2048, $bytes );
	}
}
