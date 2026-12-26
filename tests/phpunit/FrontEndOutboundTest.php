<?php
/**
 * The front end makes no request of its own (SPEC §6.2).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The HTML under test.

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\HtmlSwap;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_UnitTestCase;

/**
 * Renders the fixture theme's head through the real buffer with the stub recording.
 */
class FrontEndOutboundTest extends WP_UnitTestCase {

	private const FAMILIES = array(
		'Inter'       => 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap',
		'Lora'        => 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap',
		'Roboto Mono' => 'https://fonts.googleapis.com/css2?family=Roboto+Mono',
	);

	public function tear_down() {
		Lifecycle::uninstall_current_site();
		delete_option( HostLog::OPTION );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the style queue.
		parent::tear_down();
	}

	/**
	 * Prints the fixture home page's head through the real buffer.
	 *
	 * @param FontStore $store The store.
	 */
	private function render( FontStore $store ): string {
		switch_theme( 'perffonts-fixture' );
		require __DIR__ . '/../fixtures/themes/perffonts-fixture/functions.php'; // Hooks the theme adds on load.
		$this->go_to( home_url( '/' ) );
		$swap = new HtmlSwap( $store, new HostLog() );
		$swap->register();
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Print the enqueued styles again.
		$base                 = ob_get_level();
		ob_start();
		if ( has_action( 'template_redirect', array( $swap, 'start' ) ) ) {
			$swap->start();
		}
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		while ( ob_get_level() > $base + 1 ) {
			ob_end_flush();
		}
		return (string) ob_get_clean();
	}

	public function test_empty_map_makes_no_request() {
		$stub  = GoogleFontsStub::install();
		$store = new FontStore();
		$store->delete_all();
		$this->render( $store );
		$this->assertSame( array(), $stub->requests() );
		$stub->uninstall();
	}

	public function test_stored_families_are_swapped_through_the_buffer_with_no_request() {
		$stub  = GoogleFontsStub::install();
		$store = new FontStore();
		$store->delete_all();
		foreach ( self::FAMILIES as $name => $url ) {
			$store->put_family( $url, 'css', array( 'a.woff2' => 'f' ), array( $name ) );
		}
		$out = $this->render( $store );

		$this->assertSame( array(), $stub->requests() );
		$this->assertStringNotContainsString( 'fonts.googleapis.com', $out );
		$this->assertStringNotContainsString( 'fonts.gstatic.com', $out );
		foreach ( self::FAMILIES as $url ) {
			$this->assertStringContainsString( $store->stylesheet_url( GoogleUrl::hash( (string) GoogleUrl::normalise( $url ) ) ), $out );
		}
		$stub->uninstall();
	}
}
