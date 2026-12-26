<?php
/**
 * Covers Admin\FontsRest: the Scan, progress, Re-fetch, Remove all and settings routes (SPEC F1, F5, F7, §9, §13).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Admin;

use Performant\LocalFonts\Admin\FontsRest;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Calls the routes through rest_do_request(), with Google and the site's pages stubbed.
 */
class ScanRouteTest extends WP_UnitTestCase {

	// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Page HTML for the loopback stub.
	const PAGE = '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap">'
		. '<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style></head><body></body></html>';
	// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet

	/**
	 * The Google stand-in.
	 *
	 * @var GoogleFontsStub
	 */
	private $stub;

	public function set_up() {
		parent::set_up();
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );
		delete_option( HostLog::OPTION );
		delete_option( Preload::OPTION );
		_set_cron_array( array() );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh style registry per test.
		switch_theme( 'perffonts-fixture' );
		require get_stylesheet_directory() . '/functions.php';
		add_filter( 'pre_http_request', array( $this, 'answer_page' ), 20, 3 );
		$this->stub = GoogleFontsStub::install();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- A fresh server runs rest_api_init, where the plugin registers its routes.
		rest_get_server();
	}

	public function tear_down() {
		$this->stub->uninstall();
		( new FontStore() )->delete_all();
		if ( is_dir( Lifecycle::folder() ) ) {
			wp_delete_file( Lifecycle::folder() . '/index.php' );
			rmdir( Lifecycle::folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
		parent::tear_down();
	}

	/**
	 * The site's own pages.
	 *
	 * @param false|array|WP_Error $preempt Passed on for other hosts.
	 * @param array                $args    Unused.
	 * @param string               $url     The request URL.
	 * @return false|array|WP_Error
	 */
	public function answer_page( $preempt, $args, $url ) {
		unset( $args );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return $preempt;
		}
		return array(
			'headers'  => array(),
			'body'     => self::PAGE,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function call( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/' . FontsRest::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function scanned(): array {
		$this->as_role( 'administrator' );
		( new ScanJob() )->run_all();
		return array_keys( ( new FontStore() )->all() );
	}

	public function test_every_route_refuses_subscribers_and_editors_and_starts_nothing() {
		$some_id = str_repeat( 'a', 32 );
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->as_role( $role );
			$this->assertSame( 403, $this->call( 'POST', '/scan' )->get_status(), $role );
			$this->assertSame( 403, $this->call( 'GET', '/scan' )->get_status(), $role );
			$this->assertSame( 403, $this->call( 'POST', "/families/$some_id/refetch" )->get_status(), $role );
			$this->assertSame( 403, $this->call( 'DELETE', '/families' )->get_status(), $role );
			$this->assertSame( 403, $this->call( 'POST', '/settings', array( 'preload' => array() ) )->get_status(), $role );
		}
		$this->assertFalse( wp_next_scheduled( ScanJob::HOOK, array( 'x' ) ) );
		$this->assertSame( array(), _get_cron_array() );
		$this->assertNull( ( new ScanJob() )->status() );
	}

	public function test_a_logged_out_visitor_gets_401() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( 'POST', '/scan' )->get_status() );
	}

	public function test_a_second_scan_answers_409_with_the_first_job() {
		$this->as_role( 'administrator' );
		$first = $this->call( 'POST', '/scan' );
		$this->assertSame( 202, $first->get_status() );

		$second = $this->call( 'POST', '/scan' );

		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'perffonts_scan_running', $second->get_data()['code'] );
		$this->assertSame( $first->get_data()['id'], $second->get_data()['data']['job']['id'] );
	}

	public function test_get_scan_is_none_before_any_scan_and_lists_the_families_after() {
		$this->as_role( 'administrator' );
		$this->assertSame( array( 'status' => 'none' ), $this->call( 'GET', '/scan' )->get_data() );

		( new ScanJob() )->run_all();
		$data = $this->call( 'GET', '/scan' )->get_data();

		$this->assertSame( 'done', $data['status'] );
		$families = array();
		foreach ( array_merge( $data['finds'], $data['files'] ) as $find ) {
			$families = array_merge( $families, (array) ( $find['families'] ?? array() ) );
		}
		$this->assertEqualSets( array( 'Inter', 'Lora', 'Roboto Mono' ), array_unique( $families ) );
	}

	public function test_refetch_downloads_again_and_a_failure_keeps_the_old_files() {
		$ids    = $this->scanned();
		$id     = $ids[0];
		$before = $this->stub->requests();

		$ok = $this->call( 'POST', "/families/$id/refetch" );

		$this->assertSame( 200, $ok->get_status() );
		$this->assertGreaterThan( count( $before ), count( $this->stub->requests() ) );

		$store = new FontStore();
		$entry = $store->get( $id );
		$files = glob( Lifecycle::folder() . '/' . $id . '/*' );
		$this->stub->uninstall();
		$this->stub = GoogleFontsStub::install( $this->not_found_for_one_file( $entry ) );

		$failed = $this->call( 'POST', "/families/$id/refetch" );

		$this->assertSame( 502, $failed->get_status() );
		$this->assertSame( 'perffonts_fetch_failed', $failed->get_data()['code'] );
		$this->assertSame( $entry, ( new FontStore() )->get( $id ) );
		$this->assertSame( $files, glob( Lifecycle::folder() . '/' . $id . '/*' ) );
	}

	/**
	 * Overrides that answer 404 for the last Google file the entry's stylesheet names.
	 *
	 * @param array $entry The map entry.
	 */
	private function not_found_for_one_file( array $entry ): array {
		$stub = GoogleFontsStub::install();
		$css  = wp_remote_retrieve_body( wp_remote_get( $entry['url'] ) );
		$stub->uninstall();
		preg_match_all( '#https://fonts\.gstatic\.com/[^)\s\'"]+#', $css, $m );
		if ( 'file' === ( $entry['kind'] ?? '' ) ) {
			return array( $entry['url'] => array( 'status' => 404 ) );
		}
		return array( end( $m[0] ) => array( 'status' => 404 ) );
	}

	public function test_refetch_of_an_unknown_id_is_404() {
		$this->as_role( 'administrator' );
		$this->assertSame( 404, $this->call( 'POST', '/families/' . str_repeat( 'b', 32 ) . '/refetch' )->get_status() );
	}

	public function test_remove_all_empties_the_store_and_keeps_the_host_log() {
		$ids = $this->scanned();
		update_option( HostLog::OPTION, array( 'fonts.gstatic.com' => array( 'state' => 'seen' ) ) );
		update_option(
			Preload::OPTION,
			array(
				'preload' => array( 'x:y' ),
				'other'   => 1,
			)
		);

		$res = $this->call( 'DELETE', '/families' );

		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( count( $ids ), $res->get_data()['removed'] );
		$this->assertSame( array(), ( new FontStore() )->all() );
		$this->assertSame( array( 'index.php' ), array_values( array_diff( scandir( Lifecycle::folder() ), array( '.', '..' ) ) ) );
		$this->assertFalse( get_option( ScanJob::OPTION, false ) );
		$this->assertArrayNotHasKey( 'preload', get_option( Preload::OPTION ) );
		$this->assertNotEmpty( get_option( HostLog::OPTION ) );
	}

	public function test_settings_refuses_a_third_preload_and_changes_nothing() {
		$this->scanned();
		$options = ( new Preload( new FontStore() ) )->options();
		$this->assertGreaterThanOrEqual( 3, count( $options ) );
		$this->as_role( 'administrator' );
		$before = get_option( Preload::OPTION, false );

		$res = $this->call( 'POST', '/settings', array( 'preload' => array_slice( wp_list_pluck( $options, 'id' ), 0, 3 ) ) );

		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( $before, get_option( Preload::OPTION, false ) );
	}

	public function test_settings_stores_two_choices() {
		$this->scanned();
		$ids = array_slice( wp_list_pluck( ( new Preload( new FontStore() ) )->options(), 'id' ), 0, 2 );

		$res = $this->call( 'POST', '/settings', array( 'preload' => $ids ) );

		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( $ids, $res->get_data()['preload'] );
	}

	public function test_settings_keep_data_true_is_stored_and_keeps_the_two_preloads() {
		$this->scanned();
		$ids = array_slice( wp_list_pluck( ( new Preload( new FontStore() ) )->options(), 'id' ), 0, 2 );
		$this->call( 'POST', '/settings', array( 'preload' => $ids ) );

		$res = $this->call( 'POST', '/settings', array( 'keep_data' => true ) );

		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['keep_data'] );
		$this->assertSame( $ids, $res->get_data()['preload'] );
	}

	public function test_a_preload_only_save_keeps_keep_data() {
		$this->scanned();
		$ids = array_slice( wp_list_pluck( ( new Preload( new FontStore() ) )->options(), 'id' ), 0, 1 );
		$this->call( 'POST', '/settings', array( 'keep_data' => true ) );

		$res = $this->call( 'POST', '/settings', array( 'preload' => $ids ) );

		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['keep_data'] );
		$this->assertSame( $ids, $res->get_data()['preload'] );
	}

	public function test_remove_all_keeps_keep_data() {
		$this->scanned();
		$this->call( 'POST', '/settings', array( 'keep_data' => true ) );

		$this->call( 'DELETE', '/families' );

		$this->assertTrue( get_option( Preload::OPTION )['keep_data'] );
	}

	public function test_keep_data_must_be_a_boolean() {
		$this->scanned();
		$this->as_role( 'administrator' );
		$before = get_option( Preload::OPTION, false );

		$res = $this->call( 'POST', '/settings', array( 'keep_data' => 'yes' ) );

		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( $before, get_option( Preload::OPTION, false ) );
	}
}
