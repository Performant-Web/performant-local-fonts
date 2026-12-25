<?php
/**
 * The front end makes no request of its own (SPEC §6.2).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The HTML under test.

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\HtmlSwap;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_UnitTestCase;

/**
 * Renders the fixture theme's head through the swap with the stub recording.
 */
class FrontEndOutboundTest extends WP_UnitTestCase {

	private const HEAD = '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&amp;display=swap">
<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style>';

	public function test_rendering_with_and_without_families_makes_no_request() {
		$stub  = GoogleFontsStub::install();
		$store = new FontStore();
		$store->delete_all();
		$swap = new HtmlSwap( $store, new HostLog() );

		$swap->swap( self::HEAD );
		$store->put_family( 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap', 'css', array( 'a.woff2' => 'f' ), array( 'Lora' ) );
		$swap->register();
		$swap->swap( self::HEAD );
		$this->go_to( home_url( '/' ) );
		ob_start();
		do_action( 'wp_head' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		ob_end_clean();

		$this->assertSame( array(), $stub->requests() );
		$stub->uninstall();
		Lifecycle::uninstall_current_site();
	}
}
