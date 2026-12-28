<?php
/**
 * The lab itself: fixture theme and Google stub.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Lab;

use WP_Error;
use WP_UnitTestCase;

/**
 * Covers GoogleFontsStub and the perffonts-fixture theme.
 */
class GoogleFontsStubTest extends WP_UnitTestCase {

	private const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

	/**
	 * The installed stub.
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

	public function test_fixture_theme_prints_the_four_google_font_loads() {
		switch_theme( 'perffonts-fixture' );
		// The test process has already loaded the default theme's functions; load the fixture's by hand.
		// require, not require_once: the hook must be added in this test even if another test loaded the file first.
		require get_stylesheet_directory() . '/functions.php';
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		ob_start();
		wp_head();
		$head = (string) ob_get_clean();

		$this->assertStringContainsString( 'family=Inter:wght@400;700', $head );
		$this->assertStringContainsString( 'family=Lora:ital@0;1', $head );
		$this->assertStringContainsString( '@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono)', $head );
		$this->assertStringContainsString( 'rel="preconnect" href="https://fonts.gstatic.com"', $head );
	}

	public function test_inter_css_has_seven_unicode_range_blocks_for_weight_400() {
		$body = wp_remote_retrieve_body( wp_remote_get( self::INTER ) );
		preg_match_all( '/font-weight: 400;[^}]*unicode-range:/', $body, $m );
		$this->assertCount( 7, $m[0] );
	}

	public function test_loader_url_serves_the_fixture_and_is_counted() {
		$res = wp_remote_get( 'https://ajax.googleapis.com/ajax/libs/webfont/1.6/webfont.js' );

		$this->assertSame( 200, wp_remote_retrieve_response_code( $res ) );
		$this->assertStringStartsWith( '/* Web Font Loader v1.6.26', wp_remote_retrieve_body( $res ) );
		$this->assertSame( 1, $this->stub->loader_requests() );
	}

	public function test_gstatic_serves_a_woff2_stub() {
		$res = wp_remote_get( 'https://fonts.gstatic.com/s/inter/v18/inter-400-latin.woff2' );
		$this->assertSame( 'wOF2', substr( wp_remote_retrieve_body( $res ), 0, 4 ) );
	}

	public function test_override_returns_the_given_status() {
		$url = 'https://fonts.gstatic.com/s/inter/v18/missing.woff2';
		$this->stub->uninstall();
		$this->stub = GoogleFontsStub::install( array( $url => array( 'status' => 404 ) ) );
		$this->assertSame( 404, wp_remote_retrieve_response_code( wp_remote_get( $url ) ) );
	}

	public function test_other_hosts_are_blocked_and_requests_are_listed_in_order() {
		wp_remote_get( self::INTER );
		$other = wp_remote_get( 'https://example.com/x' );

		$this->assertInstanceOf( WP_Error::class, $other );
		$this->assertSame( 'perffonts_lab_blocked', $other->get_error_code() );
		$this->assertSame( array( self::INTER, 'https://example.com/x' ), $this->stub->requests() );
	}
}
