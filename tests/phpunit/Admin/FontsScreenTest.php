<?php
/**
 * Covers Admin\FontsScreen: Settings → Local Fonts (SPEC F1, F3, F6, §9 Admin UI, §10).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Admin;

use Performant\LocalFonts\Admin\FontsScreen;
use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Renders the screen from prepared options.
 */
class FontsScreenTest extends WP_UnitTestCase {

	const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/**
	 * Outbound requests seen.
	 *
	 * @var int
	 */
	private int $http = 0;

	public function set_up() {
		parent::set_up();
		$GLOBALS['_wp_submenu_nopriv'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- A menu without the editor's refusals.
		$GLOBALS['submenu']            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );
		delete_option( HostLog::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'pre_http_request',
			function () {
				++$this->http;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
	}

	public function tear_down() {
		( new FontStore() )->delete_all();
		if ( file_exists( WP_CONTENT_DIR . '/' . self::COPY ) ) {
			unlink( WP_CONTENT_DIR . '/' . self::COPY ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
		}
		for ( $i = 0; $i < 3; $i++ ) {
			$budget = WP_CONTENT_DIR . '/' . self::BUDGET_COPY . $i . '.css';
			if ( file_exists( $budget ) ) {
				unlink( $budget ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test cleanup.
			}
		}
		parent::tear_down();
	}

	/**
	 * The screen's HTML.
	 */
	private function html(): string {
		ob_start();
		( new FontsScreen() )->render();
		return (string) ob_get_clean();
	}

	/**
	 * Save a Scan state.
	 *
	 * @param array<string,mixed> $over Fields to change.
	 */
	private function scan( array $over = array() ): void {
		update_option(
			ScanJob::OPTION,
			array_merge(
				array(
					'id'       => 'x',
					'status'   => 'done',
					'started'  => 1000,
					'finished' => 2000,
					'updated'  => 2000,
					'step'     => 5,
					'pages'    => array(),
					'finds'    => array(
						self::HASH => array(
							'url'      => 'https://fonts.googleapis.com/css2?family=Inter',
							'families' => array( 'Inter' ),
							'sources'  => array(
								array(
									'type'  => 'enqueue',
									'where' => 'my-handle',
								),
							),
						),
					),
					'files'    => array(),
					'results'  => array(
						self::HASH => array(
							'state'    => 'stored',
							'families' => array( 'Inter' ),
							'cause'    => '',
						),
					),
					'message'  => '',
				),
				$over
			),
			false
		);
	}

	public function test_fresh_install_shows_the_empty_state_and_asks_nobody(): void {
		$html = $this->html();
		$this->assertStringContainsString( 'Not scanned yet', $html );
		$this->assertSame( 1, substr_count( $html, 'data-perffonts="scan"' ) );
		$this->assertStringContainsString( 'fonts.googleapis.com and fonts.gstatic.com', $html );
		$this->assertSame( 0, $this->http );
	}

	/**
	 * The keep-data checkbox's opening tag.
	 *
	 * @param string $html The screen's HTML.
	 */
	private function keep_data_input( string $html ): string {
		preg_match( '/<input[^>]*name="keep_data"[^>]*>/', $html, $match );
		return $match[0] ?? '';
	}

	public function test_keep_data_checkbox_renders_unticked_on_a_fresh_install(): void {
		$input = $this->keep_data_input( $this->html() );
		$this->assertNotSame( '', $input );
		$this->assertStringNotContainsString( 'checked', $input );
	}

	public function test_keep_data_checkbox_renders_ticked_when_the_setting_is_true(): void {
		update_option( Preload::OPTION, array( 'keep_data' => true ), true );
		$this->scan();
		$this->assertStringContainsString( 'checked', $this->keep_data_input( $this->html() ) );
	}

	public function test_failed_scan_is_red(): void {
		$this->scan(
			array(
				'status'  => 'failed',
				'message' => 'Boom',
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'Scan failed', $html );
		$this->assertStringContainsString( 'Boom', $html );
	}

	public function test_new_font_found_is_amber(): void {
		$this->scan();
		( new HostLog() )->record( 'fonts.googleapis.com', HostLog::STATE_REMOVED, 'x', home_url( '/' ) );
		$this->assertStringContainsString( 'New Google font found: Scan again', $this->html() );
	}

	public function test_open_row_is_some_fonts_not_replaced(): void {
		$this->scan();
		( new HostLog() )->record( 'use.typekit.net', HostLog::STATE_OTHER, 'x', home_url( '/' ) );
		$html = $this->html();
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'Some fonts not replaced', $html );
		$this->assertStringContainsString( 'Learn more', $html );
	}

	public function test_clean_scan_is_green_with_the_time(): void {
		$this->scan();
		$html = $this->html();
		$this->assertStringContainsString( 'notice-success', $html );
		$this->assertStringContainsString( 'Fonts served locally; no Google font host seen since ' . wp_date( 'j M Y, H:i', 2000 ), $html );
	}

	public function test_failed_family_shows_cause_and_refetch(): void {
		$this->scan(
			array(
				'results' => array(
					self::HASH => array(
						'state'    => 'failed',
						'families' => array( 'Inter' ),
						'cause'    => 'Google answered 500',
					),
				),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Google answered 500', $html );
		$this->assertStringContainsString( 'data-perffonts="refetch"', $html );
		$this->assertStringContainsString( 'Some fonts not replaced', $html );
	}

	public function test_loopback_failure_links_to_site_health(): void {
		$this->scan(
			array(
				'pages'   => array(
					array(
						'url'    => home_url( '/' ),
						'status' => 'failed',
						'error'  => 'cURL error 7',
					),
				),
				'message' => PageSampler::FAILURE_TEXT . ': cURL error 7',
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( esc_html( "Couldn't load your pages to look for fonts in their HTML" ), $html );
		$this->assertStringContainsString( 'cURL error 7', $html );
		$this->assertStringContainsString( 'site-health.php', $html );
	}

	public function test_editor_has_no_menu_and_gets_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$screen = new FontsScreen();
		$screen->add_menu();
		global $submenu;
		$slugs = array_column( (array) ( $submenu['options-general.php'] ?? array() ), 2 );
		$this->assertNotContains( FontsScreen::SLUG, $slugs );
		$this->expectException( \WPDieException::class );
		$screen->render();
	}

	/**
	 * The large fixture: ten stored families, 500 host log rows and a Scan.
	 */
	private function large_fixture(): void {
		$map = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$map[ md5( (string) $i ) ] = array(
				'kind'     => 'css',
				'ver'      => 'abcdef12',
				'families' => array( 'Family ' . $i ),
				'url'      => 'https://fonts.googleapis.com/css2?family=F' . $i,
			);
		}
		update_option( FontStore::OPTION, $map, true );
		$rows = array();
		for ( $i = 0; $i < 500; $i++ ) {
			$rows[ 'k' . $i ] = array(
				'host'       => 'h' . $i . '.example',
				'state'      => HostLog::STATE_OTHER,
				'source'     => 's',
				'page'       => '/',
				'count'      => 1,
				'first_seen' => $i,
				'last_seen'  => $i,
			);
		}
		update_option( HostLog::OPTION, $rows, false );
		$this->scan();
		wp_load_alloptions();
	}

	/**
	 * Counts the queries of one render of the screen.
	 *
	 * @return array{0:int,1:string} The query count and the HTML.
	 */
	private function render_and_count_queries(): array {
		global $wpdb;
		$before = $wpdb->num_queries;
		$html   = $this->html();
		return array( $wpdb->num_queries - $before, $html );
	}

	public function test_renders_in_ten_queries_with_ten_families_and_500_log_rows(): void {
		$this->large_fixture();
		list( $queries, $html ) = $this->render_and_count_queries();
		$this->assertLessThanOrEqual( 10, $queries );
		$this->assertStringContainsString( 'h499.example', $html );
	}

	public function test_renders_in_ten_queries_with_three_stylesheet_copies(): void {
		$this->large_fixture();
		$this->three_stored_copies();
		$this->scan(
			array(
				'results' => array(
					self::HASH                 => array(
						'state'    => 'stored',
						'families' => array( 'Inter' ),
						'cause'    => '',
					),
					'file:themes/big/huge.css' => array(
						'state'    => 'skipped',
						'families' => array(),
						'cause'    => 'Larger than 1 MB: not copied',
					),
				),
			)
		);
		list( $queries, $html ) = $this->render_and_count_queries();
		$this->assertLessThanOrEqual( 10, $queries );
		// The section must really have rendered, or the count proves nothing about it.
		$this->assertStringContainsString( 'Stylesheet files', $html );
		$this->assertStringContainsString( self::BUDGET_COPY . '2.css', $html );
		$this->assertStringContainsString( 'Larger than 1 MB: not copied', $html );
	}

	/**
	 * Stores a one-family map padded until the autoloaded map and settings total exactly $target bytes.
	 *
	 * @param int $target The stored size to reach.
	 */
	private function autoload_bytes_of( int $target ): void {
		$pad = 0;
		for ( $i = 0; $i < 5; $i++ ) {
			update_option(
				FontStore::OPTION,
				array(
					self::HASH => array(
						'kind'     => 'css',
						'ver'      => 'abcdef12',
						'families' => array( 'Inter' ),
						'url'      => 'https://fonts.googleapis.com/css2?family=Inter' . str_repeat( 'x', $pad ),
					),
				),
				true
			);
			$diff = $target - ( new FontStore() )->autoload_bytes();
			if ( 0 === $diff ) {
				return;
			}
			$pad += $diff;
		}
		$this->fail( "Could not size the autoloaded bytes to $target." );
	}

	public function test_no_size_line_at_the_3_kb_budget(): void {
		$this->autoload_bytes_of( FontStore::AUTOLOAD_BUDGET );
		$this->scan();
		$this->assertStringNotContainsString( 'stored fonts is over', $this->html() );
	}

	public function test_size_line_over_the_3_kb_budget(): void {
		$this->autoload_bytes_of( FontStore::AUTOLOAD_BUDGET + 1 );
		$this->scan();
		$this->assertStringContainsString( 'The list of stored fonts is over 3 KB, which slows every page a little.', $this->html() );
	}

	public function test_script_only_on_our_screen(): void {
		$screen = new FontsScreen();
		$screen->add_menu();
		$screen->enqueue( 'index.php' );
		$screen->enqueue( 'edit.php' );
		$this->assertFalse( wp_script_is( FontsScreen::SLUG, 'enqueued' ) );
		$screen->enqueue( get_plugin_page_hookname( FontsScreen::SLUG, 'options-general.php' ) );
		$this->assertTrue( wp_script_is( FontsScreen::SLUG, 'enqueued' ) );
	}

	const COPY = 'perffonts-screen-legacy.css';

	const BUDGET_COPY = 'perffonts-screen-budget-';

	/**
	 * Three stored copies of local stylesheets; the last one's source is touched newer, so it is changed since the Scan.
	 */
	private function three_stored_copies(): void {
		$store = new FontStore();
		for ( $i = 0; $i < 3; $i++ ) {
			$relative = self::BUDGET_COPY . $i . '.css';
			$path     = WP_CONTENT_DIR . '/' . $relative;
			file_put_contents( $path, ".a$i { font-family: Inter, sans-serif; }" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
			touch( $path, time() - 100 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
			clearstatcache();
			$stat = stat( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
			$this->assertTrue( $store->put_copy( $relative, ".a$i{}", $stat['size'], $stat['mtime'], array() ) );
		}
		touch( WP_CONTENT_DIR . '/' . self::BUDGET_COPY . '2.css', time() + 50 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		clearstatcache();
	}

	/**
	 * A stored copy of a local stylesheet, as a Scan makes one.
	 */
	private function stored_copy(): void {
		$store = new FontStore();
		// The fixture imports Poppins; it must already be stored, or the copy would fetch it over HTTP.
		$store->put_family( 'https://fonts.googleapis.com/css2?family=Poppins:wght@400', '/* poppins */', array(), array( 'Poppins' ) );
		$path = WP_CONTENT_DIR . '/' . self::COPY;
		copy( dirname( __DIR__, 2 ) . '/fixtures/themes/perffonts-fixture/legacy.css', $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		touch( $path, time() - 100 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		clearstatcache();
		$this->assertTrue( FileCopier::copy( FileCopier::check( content_url( '/' . self::COPY ) ), $store ) );
	}

	public function test_a_current_copy_is_listed_as_served_and_the_header_is_not_amber(): void {
		$this->stored_copy();
		$this->scan();
		$html = $this->html();
		$this->assertStringContainsString( 'Stylesheet files', $html );
		$this->assertStringContainsString( self::COPY, $html );
		$this->assertStringContainsString( 'Served from a local copy', $html );
		$this->assertStringNotContainsString( HostLog::STATE_CHANGED, $html );
	}

	public function test_a_changed_source_turns_the_row_and_the_header_amber(): void {
		$this->stored_copy();
		$this->scan();
		touch( WP_CONTENT_DIR . '/' . self::COPY, time() + 50 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		clearstatcache();
		$html = $this->html();
		$this->assertStringContainsString( 'perffonts-status"><p><strong>' . HostLog::STATE_CHANGED, $html );
		$this->assertGreaterThanOrEqual( 2, substr_count( $html, HostLog::STATE_CHANGED ) );
		$this->assertStringContainsString( 'Learn more', $html );
	}

	public function test_a_file_the_scan_did_not_copy_shows_its_cause(): void {
		$this->scan(
			array(
				'results' => array(
					'file:themes/big/huge.css' => array(
						'state'    => 'skipped',
						'families' => array(),
						'cause'    => 'Larger than 1 MB: not copied',
					),
				),
			)
		);
		$html = $this->html();
		$this->assertStringContainsString( 'Stylesheet files', $html );
		$this->assertStringContainsString( 'themes/big/huge.css', $html );
		$this->assertStringContainsString( 'Larger than 1 MB: not copied', $html );
	}

	public function test_file_results_are_not_listed_as_families(): void {
		$this->scan(
			array(
				'results' => array(
					'file:themes/big/huge.css' => array(
						'state'    => 'skipped',
						'families' => array(),
						'cause'    => 'Larger than 1 MB: not copied',
					),
				),
			)
		);
		// The one family in the Scan is "Not stored"; a file result listed as a family would make a second row.
		$this->assertSame( 1, substr_count( $this->html(), 'Not stored' ) );
	}

	public function test_stored_line_counts_the_two_files_and_sums_their_bytes(): void {
		$dir = \Performant\LocalFonts\Lifecycle::folder() . '/' . self::HASH;
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/a.woff2', str_repeat( 'a', 1000 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		file_put_contents( $dir . '/b.woff2', str_repeat( 'b', 2500 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		update_option(
			FontStore::OPTION,
			array(
				self::HASH => array(
					'path'     => self::HASH . '/style.css',
					'ver'      => 'abcdef12',
					'families' => array( 'Inter' ),
					'url'      => 'https://fonts.googleapis.com/css2?family=Inter',
				),
			),
			true
		);
		$this->scan();

		$bytes = filesize( $dir . '/a.woff2' ) + filesize( $dir . '/b.woff2' );
		$this->assertStringContainsString( esc_html( 'Stored: 2 files, ' . size_format( $bytes ) ), $this->html() );
	}

	public function test_no_stylesheet_section_without_copies_or_file_results(): void {
		$this->scan();
		$this->assertStringNotContainsString( 'Stylesheet files', $this->html() );
	}

	/**
	 * A Scan that found Open Sans through a Web Font Loader, with the given loader result.
	 *
	 * @param string $state The loader's state.
	 * @param string $cause The loader's cause.
	 */
	private function loader_scan( string $state, string $cause = '' ): void {
		$this->scan(
			array(
				'finds'   => array(
					self::HASH => array(
						'url'      => 'https://fonts.googleapis.com/css2?family=Open+Sans',
						'families' => array( 'Open Sans' ),
						'sources'  => array(
							array(
								'type'  => 'webfont-loader',
								'where' => '/wfl-inline/',
							),
						),
					),
				),
				'results' => array(
					self::HASH => array(
						'state'    => 'stored',
						'families' => array( 'Open Sans' ),
						'cause'    => '',
					),
					'loader'   => array(
						'state' => $state,
						'cause' => $cause,
					),
				),
			)
		);
	}

	public function test_web_font_loader_source_is_named_and_its_line_says_served(): void {
		$this->loader_scan( 'stored' );
		( new FontStore() )->put_loader( 'window.WebFontConfig = {};' );
		$html = $this->html();
		$this->assertStringContainsString( 'Web Font Loader: /wfl-inline/', $html );
		$this->assertStringContainsString( 'Web Font Loader: served locally from your site.', $html );
		$this->assertStringNotContainsString( 'webfont-loader: /wfl-inline/', $html );
	}

	public function test_failed_web_font_loader_shows_its_cause_and_the_amber_header(): void {
		$cause = "Loader is not Google's file";
		$this->loader_scan( 'failed', $cause );
		$html = $this->html();
		$this->assertStringContainsString( 'Web Font Loader: not replaced.', $html );
		$this->assertStringContainsString( esc_html( $cause ), $html );
		$this->assertStringContainsString( 'Some fonts not replaced', $html );
		$this->assertStringNotContainsString( 'served locally from your site', $html );
	}

	public function test_skipped_web_font_loader_counts_toward_the_amber_header(): void {
		$this->loader_scan( 'skipped', 'Loader added by a script file' );
		$html = $this->html();
		$this->assertStringContainsString( 'Web Font Loader: not replaced.', $html );
		$this->assertStringContainsString( 'Some fonts not replaced', $html );
	}

	public function test_no_web_font_loader_line_without_a_loader_result(): void {
		$this->scan();
		$html = $this->html();
		$this->assertStringNotContainsString( 'Web Font Loader: served locally from your site', $html );
		$this->assertStringNotContainsString( 'Web Font Loader: not replaced.', $html );
	}
}
