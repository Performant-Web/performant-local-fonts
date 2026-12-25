<?php
/**
 * Covers Detect\EnqueueScanner: registered styles whose src is a Google font CSS URL.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\EnqueueScanner;
use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_Styles;
use WP_UnitTestCase;

/**
 * Reads WP_Styles only: no request is made.
 *
 * WordPress registers its own styles (open-sans, for one), so assertions look at the handles this test added.
 */
class EnqueueScannerTest extends WP_UnitTestCase {

	private const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

	/**
	 * The installed stub, to prove nothing is requested.
	 *
	 * @var GoogleFontsStub
	 */
	private $stub;

	public function set_up() {
		parent::set_up();
		$this->stub = GoogleFontsStub::install();
	}

	public function tear_down() {
		$this->stub->uninstall();
		parent::tear_down();
	}

	/**
	 * A registry holding only the styles a test adds.
	 *
	 * @param array<string, array{0: string|false, 1?: string[]}> $styles Handle => src and dependencies.
	 */
	private function registry( array $styles ): WP_Styles {
		$registry = new WP_Styles();
		foreach ( $styles as $handle => $style ) {
			$registry->add( $handle, $style[0], $style[1] ?? array(), null );
		}
		return $registry;
	}

	/**
	 * The scan rows whose handles are in the list, in the order the scan gave them.
	 *
	 * @param array    $rows    Rows from EnqueueScanner::scan().
	 * @param string[] $handles Handles to keep.
	 */
	private function rows_for( array $rows, array $handles ): array {
		return array_values( array_filter( $rows, static fn( array $row ): bool => in_array( $row['handle'], $handles, true ) ) );
	}

	public function test_fixture_theme_inter_handle_is_found_with_its_family() {
		switch_theme( 'perffonts-fixture' );
		// require, not require_once: WP_UnitTestCase rolls back the hooks after each test, but not the included-file list.
		require get_stylesheet_directory() . '/functions.php';
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$rows = $this->rows_for( EnqueueScanner::scan( wp_styles() ), array( 'perffonts-fixture-inter' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'Inter' ), $rows[0]['families'] );
		$this->assertSame( GoogleUrl::normalise( self::INTER ), $rows[0]['url'] );
	}

	public function test_registered_but_not_enqueued_google_style_is_found() {
		$registry = $this->registry(
			array( 'lora' => array( 'https://fonts.googleapis.com/css?family=Lora:400,700' ) )
		);

		$rows = $this->rows_for( EnqueueScanner::scan( $registry ), array( 'lora' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( 'lora', $rows[0]['handle'] );
		$this->assertSame( array( 'Lora' ), $rows[0]['families'] );
	}

	public function test_local_style_is_not_found_and_a_dependency_only_handle_is_skipped() {
		$registry = $this->registry(
			array(
				'local-site' => array( 'https://example.com/fonts/site.css' ),
				'deps-only'  => array( false, array( 'local-site' ) ),
			)
		);

		$rows = $this->rows_for( EnqueueScanner::scan( $registry ), array( 'local-site', 'deps-only' ) );

		$this->assertSame( array(), $rows );
	}

	public function test_rows_are_ordered_by_handle_ascending() {
		$registry = $this->registry(
			array(
				'zeta'  => array( 'https://fonts.googleapis.com/css2?family=Zeta' ),
				'alpha' => array( 'https://fonts.googleapis.com/css2?family=Alpha' ),
				'mid'   => array( 'https://fonts.googleapis.com/css2?family=Mid' ),
			)
		);

		$handles = array_column( EnqueueScanner::scan( $registry ), 'handle' );

		$expected = $handles;
		sort( $expected, SORT_STRING );
		$this->assertSame( $expected, $handles );
		$this->assertSame(
			array( 'alpha', 'mid', 'zeta' ),
			array_column( $this->rows_for( EnqueueScanner::scan( $registry ), array( 'alpha', 'mid', 'zeta' ) ), 'handle' )
		);
	}

	public function test_scanning_makes_no_outbound_request() {
		$registry = $this->registry(
			array( 'lora' => array( 'https://fonts.googleapis.com/css?family=Lora' ) )
		);

		EnqueueScanner::scan( $registry );

		$this->assertSame( array(), $this->stub->requests() );
	}
}
