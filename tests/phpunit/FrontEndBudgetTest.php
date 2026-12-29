<?php
/**
 * The front-end budget for a page with a Google font (SPEC §10): +0 queries, no script, at most one option write.
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- The HTML under test.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files in wp-content.

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Serve\FileSwap;
use Performant\LocalFonts\Serve\HtmlSwap;
use Performant\LocalFonts\Serve\LoaderSwap;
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
	private const POPPINS  = 'https://fonts.googleapis.com/css2?family=Poppins:wght@400';
	private const LEGACY   = 'perffonts-budget-legacy.css';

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
	 * The copied-file swap, counting its stats of the source (SPEC F9, §10).
	 *
	 * @var FileSwap
	 */
	private $file_swap;

	/**
	 * Whether the page enqueues the legacy stylesheet file.
	 *
	 * @var bool
	 */
	private $enqueue_legacy = false;

	/**
	 * Option names written during the current render.
	 *
	 * @var string[]
	 */
	private $writes = array();

	/**
	 * The Web Font Loader swap, shared by the plugin's HTML buffer and its script_loader_src hook (SPEC F10).
	 *
	 * @var LoaderSwap
	 */
	private $loader;

	/**
	 * Outbound HTTP requests the page tried to make, counted before they are refused.
	 *
	 * @var int
	 */
	private $http_calls = 0;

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

		$this->styles         = new StyleSwap( $this->store );
		$this->preload        = new Preload( $this->store );
		$this->loader         = new LoaderSwap( $this->store );
		$this->swap           = new HtmlSwap( $this->store, new HostLog(), $this->preload, $this->loader );
		$this->file_swap      = $this->counting_swap();
		$this->enqueue_legacy = false;
		$this->preload->save( array_slice( array_column( $this->preload->options(), 'id' ), 0, 2 ) );

		add_action( 'added_option', array( $this, 'record_write' ) );
		add_action( 'updated_option', array( $this, 'record_write' ) );
	}

	public function tear_down() {
		remove_all_filters( 'style_loader_src' );
		remove_all_filters( 'pre_http_request' );
		delete_option( 'perffonts_fixture_wfl' );
		$this->store->delete_loader();
		$path = WP_CONTENT_DIR . '/' . self::LEGACY;
		if ( file_exists( $path ) ) {
			unlink( $path );
		}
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
		$this->file_swap->register();
		$this->loader->register();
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
		$styles         = wp_styles();
		$styles->queue  = array();
		$styles->to_do  = array();
		$styles->done   = array();
		$scripts        = wp_scripts();
		$scripts->queue = array();
		$scripts->to_do = array();
		$scripts->done  = array();
		ob_start();
		if ( $plugin ) {
			$this->swap->start();
		}
		// Core's hook, fired so the fixture theme enqueues its Google stylesheet.
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( $this->enqueue_legacy ) {
			wp_enqueue_style( 'fixture-legacy', content_url( '/' . self::LEGACY ), array(), '1.0.0' );
		}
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

	/**
	 * Stores the local loader and makes one of the fixture's Web Font Loader pages the queried page (SPEC F10).
	 *
	 * @param string $slug The fixture page's slug: wfl-inline or wfl-enqueued.
	 */
	private function use_wfl_page( string $slug ): void {
		// The fixture's callbacks are removed after each test, so this test adds them back (SPEC F10).
		require dirname( __DIR__ ) . '/fixtures/themes/perffonts-fixture/functions.php'; // phpcs:ignore WordPress.WP.AlternativeFunctions -- The fixture theme's own file.
		$id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => $slug,
			)
		);
		$this->go_to( get_permalink( $id ) );
		update_option( 'perffonts_fixture_wfl', 1 );
		$this->assertTrue( $this->store->put_loader( 'window.WebFont = {};' ) );
	}

	/**
	 * Refuses every outbound request and counts it, so a test sees one without reaching the network.
	 */
	private function count_outbound_requests(): void {
		add_filter(
			'pre_http_request',
			function () {
				++$this->http_calls;
				return new \WP_Error( 'perffonts_test', 'No outbound request in this test.' );
			}
		);
	}

	/**
	 * With the loader set, the page has the same queries and scripts as without the plugin, and no request leaves it.
	 */
	private function assert_wfl_page_costs_nothing(): void {
		$without = $this->measure( false );

		$this->enable();
		$this->count_outbound_requests();
		$with = $this->measure( true );

		$this->assertSame( $without['queries'], $with['queries'], 'The Web Font Loader page adds queries.' );
		$this->assertSame( substr_count( $without['html'], '<script' ), substr_count( $with['html'], '<script' ), 'The Web Font Loader page adds a script.' );
		$this->assertSame( 0, $this->http_calls, 'The Web Font Loader page makes an outbound request.' );
		$this->assertStringContainsString( 'webfont/webfont.js', $with['html'], 'The page does not load the local loader.' );
		// WordPress prints a dns-prefetch hint for an enqueued script's host; a hint is not a request, so only the loader's path is checked.
		$this->assertStringNotContainsString( 'ajax.googleapis.com/ajax/libs/webfont', $with['html'], 'The page still prints Google\'s loader.' );
	}

	public function test_an_inline_web_font_loader_page_adds_no_queries_no_script_and_no_request() {
		$this->use_wfl_page( 'wfl-inline' );
		$this->assert_wfl_page_costs_nothing();
	}

	public function test_an_enqueued_web_font_loader_page_adds_no_queries_no_script_and_no_request() {
		$this->use_wfl_page( 'wfl-enqueued' );
		$this->assert_wfl_page_costs_nothing();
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

	/**
	 * A swap that counts its stats of the source. An anonymous subclass, so the test file holds one class.
	 */
	private function counting_swap(): FileSwap {
		return new class( $this->store, new HostLog() ) extends FileSwap {
			/**
			 * Stats of the source so far.
			 *
			 * @var int
			 */
			public $stats = 0;

			protected function stat_source( string $path ): ?array {
				++$this->stats;
				return parent::stat_source( $path );
			}
		};
	}

	/**
	 * Stores the fixture's legacy.css under wp-content and its Poppins family, so the page's file has a copy.
	 */
	private function store_legacy_copy(): void {
		$path = WP_CONTENT_DIR . '/' . self::LEGACY;
		copy( dirname( __DIR__ ) . '/fixtures/themes/perffonts-fixture/legacy.css', $path );
		touch( $path, time() - 100 );
		clearstatcache();
		$this->store->put_family( self::POPPINS, '/* poppins */', array(), array( 'Poppins' ) );
		$this->assertTrue( FileCopier::copy( FileCopier::check( content_url( '/' . self::LEGACY ) ), $this->store ) );
		$this->enqueue_legacy = true;
	}

	public function test_a_page_with_one_copied_file_adds_no_queries_and_one_stat() {
		$this->store_legacy_copy();
		$without = $this->measure( false );

		$this->enable();
		$this->file_swap->stats = 0;
		$with                   = $this->measure( true );

		$this->assertSame( $without['queries'], $with['queries'], 'The copied file adds queries to a page.' );
		$this->assertSame( 2, $this->file_swap->stats, 'Two renders of one copied file should stat its source once each.' );
		$this->assertStringContainsString( $this->store->copy_url( self::LEGACY ), $with['html'], 'The page does not print the copy.' );
		$this->assertStringNotContainsString( self::LEGACY . '?', str_replace( (string) $this->store->copy_url( self::LEGACY ), '', $with['html'] ) );
	}

	public function test_a_page_without_a_copied_file_stats_nothing() {
		$this->store_legacy_copy();
		$this->enqueue_legacy = false;
		$this->enable();
		$this->file_swap->stats = 0;
		$this->page( true );

		$this->assertSame( 0, $this->file_swap->stats, 'A page that enqueues no copied file stats a source.' );
	}
}
