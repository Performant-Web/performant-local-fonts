<?php
/**
 * The front-end budget for a page with a Google font (SPEC §10): +0 queries, no script, at most one option write.
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The HTML under test.

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\HtmlSwap;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Serve\StyleSwap;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Renders the fixture theme's page the way a front-end request does, with and without the plugin's hooks.
 */
class FrontEndBudgetTest extends WP_UnitTestCase {

	private const INTER    = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';
	private const LORA     = 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap';
	private const MONO     = 'https://fonts.googleapis.com/css2?family=Roboto+Mono';
	private const PLAYFAIR = 'https://fonts.googleapis.com/css2?family=Playfair+Display&display=swap';

	/**
	 * The store.
	 *
	 * @var FontStore
	 */
	private $store;

	/**
	 * The plugin's hooked components.
	 *
	 * @var StyleSwap
	 */
	private $styles;

	/**
	 * The owner's preloads.
	 *
	 * @var Preload
	 */
	private $preload;

	/**
	 * The output buffer under test.
	 *
	 * @var HtmlSwap
	 */
	private $swap;

	/**
	 * Option names written during the current render.
	 *
	 * @var string[]
	 */
	private $writes = array();

	public function set_up() {
		parent::set_up();
		switch_theme( 'perffonts-fixture' );
		$this->store = new FontStore();
		$this->store->delete_all();
		delete_option( HostLog::OPTION );
		delete_option( Preload::OPTION );

		$this->store->put_family( self::INTER, $this->css( 'Inter', 'i' ), $this->files( 'i' ), array( 'Inter' ) );
		$this->store->put_family( self::LORA, $this->css( 'Lora', 'l' ), $this->files( 'l' ), array( 'Lora' ) );
		$this->store->put_family( self::MONO, $this->css( 'Roboto Mono', 'm' ), $this->files( 'm' ), array( 'Roboto Mono' ) );

		$this->styles  = new StyleSwap( $this->store );
		$this->preload = new Preload( $this->store );
		$this->swap    = new HtmlSwap( $this->store, new HostLog(), $this->preload );
		$this->preload->save( array_slice( array_column( $this->preload->options(), 'id' ), 0, 2 ) );

		add_action( 'added_option', array( $this, 'record_write' ) );
		add_action( 'updated_option', array( $this, 'record_write' ) );
	}

	public function tear_down() {
		$this->store->delete_all();
		delete_option( HostLog::OPTION );
		delete_option( Preload::OPTION );
		parent::tear_down();
	}

	/**
	 * Counts an option write.
	 *
	 * @param string $option The option name.
	 */
	public function record_write( string $option ): void {
		$this->writes[] = $option;
	}

	/**
	 * The two font files a family's style.css points at.
	 *
	 * @param string $prefix File name prefix.
	 * @return array<string,string>
	 */
	private function files( string $prefix ): array {
		return array(
			"{$prefix}4.woff2" => 'x',
			"{$prefix}7.woff2" => 'x',
		);
	}

	/**
	 * A stored style.css with a @font-face per weight.
	 *
	 * @param string $family Family name.
	 * @param string $prefix File name prefix.
	 */
	private function css( string $family, string $prefix ): string {
		return "@font-face { font-family: '$family'; font-style: normal; font-weight: 400; src: url(https://example.test/up/{$prefix}4.woff2) format('woff2'); }\n"
			. "@font-face { font-family: '$family'; font-style: normal; font-weight: 700; src: url(https://example.test/up/{$prefix}7.woff2) format('woff2'); }\n";
	}

	/**
	 * Registers the plugin's hooks, as Plugin::boot() does on a site with a stored family.
	 */
	private function enable(): void {
		$this->styles->register();
		$this->preload->register();
	}

	/**
	 * Adds a Google stylesheet link the store has never seen, after the theme's own head output.
	 */
	private function add_unstored_link(): void {
		add_action(
			'wp_head',
			static function () {
				echo '<link rel="stylesheet" href="' . esc_url( self::PLAYFAIR ) . '">' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
			},
			20
		);
	}

	/**
	 * The page's HTML as a front-end request prints it. With the plugin, the buffer HtmlSwap starts wraps wp_head.
	 *
	 * @param bool $plugin Whether HtmlSwap's buffer runs.
	 */
	private function page( bool $plugin ): string {
		// A fresh style queue per request, so each render prints the enqueued styles again.
		$styles        = wp_styles();
		$styles->queue = array();
		$styles->to_do = array();
		$styles->done  = array();
		ob_start();
		if ( $plugin ) {
			$this->swap->start();
		}
		// Core's hook, fired so the fixture theme enqueues its Google stylesheet.
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_head();
		if ( $plugin ) {
			ob_end_flush();
		}
		return (string) ob_get_clean();
	}

	/**
	 * Renders once to warm the caches, then measures the second render.
	 *
	 * @param bool $plugin Whether the plugin's hooks run.
	 * @return array{queries: int, html: string, writes: string[]}
	 */
	private function measure( bool $plugin ): array {
		$this->page( $plugin );
		$this->writes = array();
		$before       = get_num_queries();
		$html         = $this->page( $plugin );
		return array(
			'queries' => get_num_queries() - $before,
			'html'    => $html,
			'writes'  => $this->writes,
		);
	}

	public function test_a_page_with_stored_fonts_adds_no_queries_and_no_script() {
		$without = $this->measure( false );

		$this->enable();
		$with = $this->measure( true );

		$this->assertSame( $without['queries'], $with['queries'], 'The plugin adds queries to a page with a stored Google font.' );
		$this->assertSame( substr_count( $without['html'], '<script' ), substr_count( $with['html'], '<script' ), 'The plugin adds a script.' );
		$this->assertStringNotContainsString( 'fonts.googleapis.com', $with['html'] );
		$this->assertSame( array(), $with['writes'], 'A page with only stored fonts writes an option.' );
	}

	public function test_a_host_already_in_the_log_costs_no_option_write() {
		$this->enable();
		$this->add_unstored_link();

		// The first render logs the new host; the second finds every host in the log already.
		$this->page( true );
		$this->writes = array();
		$this->page( true );

		$this->assertSame( array(), $this->writes );
	}

	public function test_one_new_unstored_google_link_costs_exactly_one_write_to_the_host_log() {
		$this->enable();
		$this->add_unstored_link();

		// Theme mods are written on a page's first render, whichever the plugin does; warm them up first.
		$this->page( false );
		$this->writes = array();
		$html         = $this->page( true );

		$this->assertSame( array( HostLog::OPTION ), $this->writes );
		$this->assertStringNotContainsString( 'playfair', strtolower( $html ) );
	}
}
