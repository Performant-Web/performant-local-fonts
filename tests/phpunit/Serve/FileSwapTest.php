<?php
/**
 * Covers Serve\FileSwap: the stored copy of a stylesheet file, served while its source is unchanged (SPEC F9).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files in wp-content.

namespace Performant\LocalFonts\Tests\Serve;

use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\FileSwap;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Real files under wp-content/ and the real uploads folder of the test site.
 */
class FileSwapTest extends WP_UnitTestCase {

	private const POPPINS = 'https://fonts.googleapis.com/css2?family=Poppins:wght@400';
	private const NAME    = 'perffonts-test-legacy.css';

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
		$this->store->put_family( self::POPPINS, '/* poppins */', array(), array( 'Poppins' ) );
		copy( dirname( __DIR__, 2 ) . '/fixtures/themes/perffonts-fixture/legacy.css', $this->path() );
		touch( $this->path(), time() - 100 );
		clearstatcache();
		$this->assertTrue( FileCopier::copy( FileCopier::check( $this->src() ), $this->store ) );
	}

	public function tear_down() {
		if ( file_exists( $this->path() ) ) {
			unlink( $this->path() );
		}
		$this->store->delete_all();
		delete_option( HostLog::OPTION );
		remove_all_filters( 'style_loader_src' );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		parent::tear_down();
	}

	private function path(): string {
		return WP_CONTENT_DIR . '/' . self::NAME;
	}

	private function src(): string {
		return content_url( '/' . self::NAME );
	}

	/**
	 * What wp_print_styles() prints for the file, through a fresh WP_Styles.
	 */
	private function printed(): string {
		remove_all_filters( 'style_loader_src' );
		( new FileSwap( new FontStore(), new HostLog() ) )->register();
		$styles = new \WP_Styles();
		$styles->add( 'legacy', $this->src(), array(), '6.9' );
		ob_start();
		$styles->do_items( 'legacy' );
		return (string) ob_get_clean();
	}

	public function test_unchanged_source_prints_the_copy_url() {
		$out = $this->printed();
		$this->assertStringContainsString( $this->store->copy_url( self::NAME ), $out );
		$this->assertStringNotContainsString( self::NAME . '?', str_replace( $this->store->copy_url( self::NAME ), '', $out ) );
		$this->assertSame( array(), ( new HostLog() )->rows() );
	}

	public function test_changed_source_prints_the_original_and_logs_once_without_a_second_write() {
		touch( $this->path(), time() - 5 );
		clearstatcache();
		$out = $this->printed();
		$this->assertStringContainsString( $this->src(), $out );
		$this->assertStringNotContainsString( 'performant-local-fonts', $out );
		$rows = ( new HostLog() )->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( HostLog::STATE_CHANGED, $rows[0]['state'] );
		$this->assertSame( self::NAME, $rows[0]['source'] );

		$writes = 0;
		$count  = static function () use ( &$writes ) {
			++$writes;
		};
		add_action( 'update_option_' . HostLog::OPTION, $count );
		add_action( 'added_option', $count );
		$this->printed();
		$this->assertSame( 0, $writes );
		$this->assertCount( 1, ( new HostLog() )->rows() );
	}

	public function test_appended_byte_counts_as_changed() {
		file_put_contents( $this->path(), 'x', FILE_APPEND );
		touch( $this->path(), time() - 100 );
		clearstatcache();
		$this->assertStringContainsString( $this->src(), $this->printed() );
		$this->assertCount( 1, ( new HostLog() )->rows() );
	}

	public function test_other_styles_are_left_alone() {
		$swap = new FileSwap( $this->store, new HostLog() );
		$url  = content_url( '/other.css' ) . '?ver=1';
		$this->assertSame( $url, $swap->swap( $url ) );
		$this->assertSame( 'https://example.com/a.css', $swap->swap( 'https://example.com/a.css' ) );
		$this->assertSame( array(), ( new HostLog() )->rows() );
	}

	public function test_no_copies_registers_nothing() {
		$this->store->delete_all();
		remove_all_filters( 'style_loader_src' );
		( new FileSwap( new FontStore(), new HostLog() ) )->register();
		$this->assertFalse( has_filter( 'style_loader_src' ) );
	}

	public function test_admin_rest_and_feed_requests_are_not_swapped() {
		$swap = new FileSwap( $this->store, new HostLog() );
		$src  = $this->src() . '?ver=1';

		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/posts';
		$this->assertSame( $src, $swap->swap( $src ) );
		unset( $GLOBALS['wp']->query_vars['rest_route'] );

		$this->go_to( get_feed_link() );
		$this->assertSame( $src, $swap->swap( $src ) );

		set_current_screen( 'dashboard' );
		$this->assertSame( $src, $swap->swap( $src ) );
		set_current_screen( 'front' );
	}
}
