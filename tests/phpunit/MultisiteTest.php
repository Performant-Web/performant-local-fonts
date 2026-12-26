<?php
/**
 * Multisite: each site scans, stores, serves and removes its own fonts (SPEC §11, §9 component 10, §12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\Fetcher;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_UnitTestCase;

/**
 * Runs in the multisite pass of bin/check (WP_MULTISITE=1); on single site every case is skipped.
 */
class MultisiteTest extends WP_UnitTestCase {

	const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

	// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Page HTML for the loopback stub.
	const FIXTURE_HTML = '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap"></head><body></body></html>';
	// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet

	/**
	 * The second site, created in set_up() on a multisite run.
	 *
	 * @var int|null
	 */
	private $second = null;

	/**
	 * The Google stand-in.
	 *
	 * @var GoogleFontsStub|null
	 */
	private $stub = null;

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			return;
		}
		$this->second = self::factory()->blog->create();
		$this->stub   = GoogleFontsStub::install();
		add_filter( 'pre_http_request', array( $this, 'answer_page' ), 20, 3 );
	}

	public function tear_down() {
		if ( is_multisite() ) {
			remove_filter( 'pre_http_request', array( $this, 'answer_page' ), 20 );
			$this->stub->uninstall();
			foreach ( $this->blog_ids() as $blog_id ) {
				$this->on_site( $blog_id, static fn() => Lifecycle::uninstall_current_site() );
			}
		}
		parent::tear_down();
	}

	/**
	 * The site's own pages, answered after the Google stub, which blocks every other host.
	 *
	 * @param false|array|\WP_Error $preempt Passed on for other hosts.
	 * @param array                 $args    Unused.
	 * @param string                $url     The request URL.
	 * @return false|array|\WP_Error
	 */
	public function answer_page( $preempt, $args, $url ) {
		unset( $args );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return $preempt;
		}
		return array(
			'headers'  => array(),
			'body'     => self::FIXTURE_HTML,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	public function test_each_site_stores_inter_in_its_own_folder() {
		$this->require_multisite();
		$hash = GoogleUrl::hash( self::INTER );

		foreach ( $this->blog_ids() as $blog_id ) {
			$this->on_site( $blog_id, fn() => ( new Fetcher( new FontStore() ) )->fetch( self::INTER ) );
		}

		foreach ( $this->blog_ids() as $blog_id ) {
			$this->on_site(
				$blog_id,
				function () use ( $blog_id, $hash ) {
					$this->assertNotNull( ( new FontStore() )->get( $hash ), "blog {$blog_id} map" );
					$this->assertDirectoryExists( Lifecycle::folder() . '/' . $hash, "blog {$blog_id} folder" );
					$this->assertFileExists( Lifecycle::folder() . '/' . $hash . '/style.css', "blog {$blog_id} css" );
				}
			);
		}
		$this->assertStringContainsString( '/sites/' . $this->second . '/' . Lifecycle::FOLDER_NAME, $this->folder_on( $this->second ) );
		$this->assertStringNotContainsString( '/sites/', $this->folder_on( get_current_blog_id() ) );
	}

	public function test_site_two_serves_its_own_uploads_url() {
		$this->require_multisite();
		$hash = GoogleUrl::hash( self::INTER );
		$this->on_site( $this->second, fn() => ( new Fetcher( new FontStore() ) )->fetch( self::INTER ) );

		$url = $this->on_site( $this->second, fn() => ( new FontStore() )->local_url( self::INTER ) );

		$this->assertStringContainsString( '/sites/' . $this->second . '/' . Lifecycle::FOLDER_NAME . '/' . $hash . '/style.css', (string) $url );
	}

	public function test_emptying_site_two_leaves_site_one_intact() {
		$this->require_multisite();
		$hash = GoogleUrl::hash( self::INTER );
		foreach ( $this->blog_ids() as $blog_id ) {
			$this->on_site( $blog_id, fn() => ( new Fetcher( new FontStore() ) )->fetch( self::INTER ) );
		}

		$this->on_site( $this->second, fn() => ( new FontStore() )->delete_all() );

		$this->on_site(
			get_current_blog_id(),
			function () use ( $hash ) {
				$this->assertNotNull( ( new FontStore() )->get( $hash ), 'site 1 map' );
				$this->assertFileExists( Lifecycle::folder() . '/' . $hash . '/style.css', 'site 1 files' );
			}
		);
		$this->on_site(
			$this->second,
			fn() => $this->assertNull( ( new FontStore() )->get( $hash ), 'site 2 map after delete_all' )
		);
	}

	public function test_a_scan_on_site_two_writes_nothing_under_site_one() {
		$this->require_multisite();
		$before = $this->on_site( get_current_blog_id(), fn() => array( $this->listing(), get_option( FontStore::OPTION ) ) );

		$state = $this->on_site( $this->second, fn() => $this->fixture_scan() );

		$this->assertSame( 'done', $state['status'] );
		$after = $this->on_site( get_current_blog_id(), fn() => array( $this->listing(), get_option( FontStore::OPTION ) ) );
		$this->assertSame( $before, $after, 'Site 1 changed during a Scan of site 2.' );
		$this->on_site(
			$this->second,
			fn() => $this->assertNotEmpty( ( new FontStore() )->all(), 'site 2 stored its fixture families' )
		);
	}

	public function test_network_activation_adds_no_network_admin_screen() {
		$this->require_multisite();
		update_site_option( 'active_sitewide_plugins', array( 'performant-local-fonts/performant-local-fonts.php' => time() ) );

		// Network activation is simulated by its option only: the bootstrap already loaded the plugin file, and
		// activate_plugin() would include it a second time.
		$this->assertSame( array(), $this->our_network_admin_menu_owners(), 'Our code hooks a network admin menu.' );
		$this->on_site(
			$this->second,
			fn() => $this->assertFalse( ( new FontStore() )->has_families(), 'No front-end change until this site stores a family.' )
		);
	}

	/**
	 * The owner of each network_admin_menu callback that is ours: a class in our namespace, or a closure defined under src/.
	 *
	 * @return string[]
	 */
	private function our_network_admin_menu_owners(): array {
		$owners = array();
		foreach ( $GLOBALS['wp_filter']['network_admin_menu']->callbacks ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$owner = $this->owner_of( $callback['function'] );
				if ( null !== $owner ) {
					$owners[] = $owner;
				}
			}
		}
		return $owners;
	}

	/**
	 * Names the class or closure location that makes a callback ours, or null when it is not ours.
	 *
	 * @param callable $callback_fn A callback as WordPress stores it.
	 * @return string|null
	 */
	private function owner_of( $callback_fn ): ?string {
		$src = realpath( dirname( __DIR__, 2 ) . '/src' );
		$this->assertNotFalse( $src, 'The plugin src/ folder must exist for the owner check.' );
		$prefix = 'Performant\\LocalFonts\\';

		if ( $callback_fn instanceof \Closure ) {
			$reflection = new \ReflectionFunction( $callback_fn );
			$scope      = $reflection->getClosureScopeClass();
			if ( null !== $scope && str_starts_with( $scope->getName(), $prefix ) ) {
				return $scope->getName();
			}
			$file = wp_normalize_path( (string) $reflection->getFileName() );
			return str_starts_with( $file, wp_normalize_path( $src ) . '/' ) ? 'closure in ' . $file : null;
		}

		if ( is_array( $callback_fn ) && isset( $callback_fn[0] ) ) {
			$class = is_object( $callback_fn[0] ) ? get_class( $callback_fn[0] ) : (string) $callback_fn[0];
		} elseif ( is_string( $callback_fn ) && str_contains( $callback_fn, '::' ) ) {
			$class = strstr( $callback_fn, '::', true );
		} else {
			return null;
		}

		$class = ltrim( (string) $class, '\\' );
		return str_starts_with( $class, $prefix ) ? $class : null;
	}

	/**
	 * Runs $work with $blog_id as the current site, then switches back.
	 *
	 * @param int      $blog_id The site.
	 * @param callable $work  The work.
	 * @return mixed
	 */
	private function on_site( int $blog_id, callable $work ) {
		switch_to_blog( $blog_id );
		try {
			return $work();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The font folder of a site, as a path.
	 *
	 * @param int $blog_id The site.
	 */
	private function folder_on( int $blog_id ): string {
		return $this->on_site( $blog_id, static fn() => Lifecycle::folder() );
	}

	/**
	 * Every file path under the current site's font folder, sorted.
	 *
	 * @return string[]
	 */
	private function listing(): array {
		$root = Lifecycle::folder();
		if ( ! is_dir( $root ) ) {
			return array();
		}
		$files = array();
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			$files[] = substr( $item->getPathname(), strlen( $root ) );
		}
		sort( $files );
		return $files;
	}

	/**
	 * Runs a whole Scan on the current site: the fixture theme's pages and its enqueued Inter.
	 *
	 * @return array<string,mixed>
	 */
	private function fixture_scan(): array {
		switch_theme( 'perffonts-fixture' );
		// require, not require_once: the hooks are rolled back after each test, the included-file list is not.
		require get_stylesheet_directory() . '/functions.php';
		return ( new ScanJob() )->run_all();
	}

	/**
	 * Every site this test uses.
	 *
	 * @return int[]
	 */
	private function blog_ids(): array {
		return array( get_current_blog_id(), $this->second );
	}

	/**
	 * Skips the case on a single-site run, with the reason LifecycleTest gives.
	 */
	private function require_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a multisite run (bin/check --full runs one).' );
		}
	}
}
