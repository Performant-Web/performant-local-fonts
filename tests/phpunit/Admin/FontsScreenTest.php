<?php
/**
 * Covers Admin\FontsScreen: Settings → Local Fonts (SPEC F1, F3, F6, §9 Admin UI, §10).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Admin;

use Performant\LocalFonts\Admin\FontsScreen;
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

	public function test_renders_in_ten_queries_with_ten_families_and_500_log_rows(): void {
		$store = new FontStore();
		$map   = array();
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

		global $wpdb;
		$before = $wpdb->num_queries;
		$html   = $this->html();
		$this->assertLessThanOrEqual( 10, $wpdb->num_queries - $before );
		$this->assertStringContainsString( 'h499.example', $html );
		$this->assertNotNull( $store );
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
}
