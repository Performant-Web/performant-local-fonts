<?php
/**
 * Covers Scan\ScanJob: the batched, resumable Scan (SPEC F1, F2, F3, §9 component 7, §10, §12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Scan;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_Error;
use WP_UnitTestCase;

/**
 * The fixture theme is active; GoogleFontsStub answers Google, and a filter here answers the site's own pages.
 */
class ScanJobTest extends WP_UnitTestCase {

	const INTER = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

	// What the fixture theme's wp_head prints, less the enqueued Inter link (SPEC §8).
	// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Page HTML for the loopback stub.
	const FIXTURE_HTML = '<html><head><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
		. '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap">'
		. '<style>@import url(https://fonts.googleapis.com/css2?family=Roboto+Mono);</style></head><body></body></html>';
	// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet

	/**
	 * The HTML every page answers with, or a WP_Error.
	 *
	 * @var string|WP_Error
	 */
	private $page = self::FIXTURE_HTML;

	/**
	 * Page HTML by path, over $page.
	 *
	 * @var array<string, string>
	 */
	private $pages = array();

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
		_set_cron_array( array() );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh style registry per test.
		add_filter( 'pre_http_request', array( $this, 'answer_page' ), 20, 3 );
		$this->stub = GoogleFontsStub::install();
	}

	public function tear_down() {
		$this->stub->uninstall();
		( new FontStore() )->delete_all();
		if ( is_dir( Lifecycle::folder() ) ) {
			wp_delete_file( Lifecycle::folder() . '/index.php' );
			rmdir( Lifecycle::folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
		foreach ( $this->handles as $handle ) {
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
		}
		$this->handles = array();
		$this->remove_css_files(); // Script files from wfl_scan() tests, on pass or fail.

		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
		parent::tear_down();
	}

	/**
	 * The site's own pages, answered after the Google stub (which blocks every other host).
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
		if ( is_wp_error( $this->page ) ) {
			return $this->page;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$body = $this->pages[ $path ] ?? $this->page;
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function fixture_theme(): void {
		switch_theme( 'perffonts-fixture' );
		// require, not require_once: the hooks are rolled back after each test, the included-file list is not.
		require get_stylesheet_directory() . '/functions.php';
	}

	private function stored_families(): array {
		$families = array();
		foreach ( ( new FontStore() )->all() as $entry ) {
			$families = array_merge( $families, (array) $entry['families'] );
		}
		sort( $families );
		return $families;
	}

	private function rows_with_state( string $state ): array {
		return array_values( array_filter( ( new HostLog() )->rows(), static fn( array $row ): bool => $state === $row['state'] ) );
	}

	private function run_batches_until_done( string $id ): array {
		$job = new ScanJob();
		for ( $i = 0; $i < 50; $i++ ) {
			if ( 'running' !== $job->status()['status'] ) {
				break;
			}
			$job->run_batch( $id );
		}
		return $job->status();
	}

	public function test_run_all_finds_and_stores_the_three_fixture_families() {
		$this->fixture_theme();

		$state = ( new ScanJob() )->run_all();

		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( array( 'Inter', 'Lora', 'Roboto Mono' ), $this->stored_families() );
		$this->assertContains(
			array(
				'type'  => 'enqueue',
				'where' => 'perffonts-fixture-inter',
			),
			$state['finds'][ GoogleUrl::hash( self::INTER ) ]['sources']
		);
		$by_type = array();
		foreach ( $state['finds'] as $find ) {
			foreach ( $find['sources'] as $source ) {
				$by_type[ $source['type'] ] = $find['families'];
			}
		}
		$this->assertSame( array( 'Lora' ), $by_type['link'] );
		$this->assertSame( array( 'Roboto Mono' ), $by_type['import'] );
		$this->assertSame( '', $state['message'] );
		$this->assertFalse( wp_load_alloptions()[ ScanJob::OPTION ] ?? false, 'The Scan state is not autoloaded.' );
	}

	public function test_start_while_a_job_runs_returns_an_error_and_schedules_nothing_more() {
		$job = new ScanJob();
		$id  = $job->start();
		$this->assertIsString( $id );
		$this->assertSame( 1, $this->count_events() );

		$second = $job->start();

		$this->assertWPError( $second );
		$this->assertSame( 'perffonts_scan_running', $second->get_error_code() );
		$this->assertSame( 1, $this->count_events() );
		$this->assertSame( $id, $job->status()['id'] );
	}

	public function test_a_lost_job_older_than_ten_minutes_can_be_replaced() {
		$job   = new ScanJob();
		$first = $job->start();
		$state = $job->status();

		$state['updated'] = time() - 11 * MINUTE_IN_SECONDS;
		update_option( ScanJob::OPTION, $state, false );

		$this->assertNotSame( $first, $job->start() );
	}

	public function test_failed_loopback_still_completes_from_the_static_sources() {
		$this->fixture_theme();
		$this->page = new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );

		$state = ( new ScanJob() )->run_all();

		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( array( 'Inter' ), $this->stored_families() );
		$this->assertStringContainsString( PageSampler::FAILURE_TEXT, $state['message'] );
		$this->assertStringContainsString( 'cURL error 7: Failed to connect', $state['message'] );
		$this->assertSame( 'failed', $state['pages'][0]['status'] );
	}

	public function test_no_google_font_ends_with_no_google_fonts_found_and_stores_nothing() {
		$this->page = '<html><head><title>Plain</title></head><body></body></html>';

		$state = ( new ScanJob() )->run_all();

		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( ScanJob::NO_FONTS, $state['message'], wp_json_encode( array( $state['finds'], $state['files'] ) ) );
		$this->assertSame( array(), get_option( FontStore::OPTION, array() ) );
	}

	public function test_core_open_sans_counts_only_when_something_enqueues_it() {
		$this->page = '<html></html>';
		// wp_enqueue_style() with no src would not register the handle, so register it first.
		$this->handles[] = 'perffonts-test-uses-open-sans';
		wp_register_style( 'perffonts-test-uses-open-sans', false, array( 'open-sans' ), '1' );
		wp_enqueue_style( 'perffonts-test-uses-open-sans' );

		$state = ( new ScanJob() )->run_all();

		$wheres = array();
		foreach ( $state['finds'] as $find ) {
			$wheres[] = $find['sources'][0]['where'];
		}
		$this->assertSame( array( 'open-sans' ), $wheres );
	}

	public function test_local_stylesheet_file_with_a_google_import_is_logged_by_its_path() {
		$src = plugins_url( 'tests/fixtures/css/imports-google.css', PERFFONTS_FILE );

		$this->handles[] = 'perffonts-test-import';
		wp_register_style( 'perffonts-test-import', $src, array(), '1' );
		$this->page = '<html></html>';

		( new ScanJob() )->run_all();

		$rows = $this->rows_with_state( HostLog::STATE_STYLESHEET );
		$this->assertCount( 1, $rows );
		$this->assertSame( substr( (string) wp_parse_url( $src, PHP_URL_PATH ), strlen( (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ) ) ), $rows[0]['source'] );
		$this->assertStringEndsWith( '/tests/fixtures/css/imports-google.css', $rows[0]['source'] );
	}

	public function test_a_scan_interrupted_after_the_second_batch_resumes_to_the_same_result() {
		$this->fixture_theme();
		$whole = ( new ScanJob() )->run_all();
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );

		$job = new ScanJob();
		$id  = $job->start();
		$job->run_batch( $id );
		$job->run_batch( $id );
		$after_second = $job->status();
		$job->run_batch( $id );
		// The third batch's save is lost: the next run starts from the state after the second batch.
		update_option( ScanJob::OPTION, $after_second, false );
		$resumed = $this->run_batches_until_done( $id );

		$this->assertSame( 'done', $resumed['status'] );
		$this->assertSame( $whole['finds'], $resumed['finds'] );
		$this->assertSame( $whole['message'], $resumed['message'] );
		$this->assertSame( array_keys( $whole['results'] ), array_keys( $resumed['results'] ) );
		$this->assertSame( array( 'Inter', 'Lora', 'Roboto Mono' ), $this->stored_families() );
	}

	public function test_web_font_loader_and_typekit_give_their_log_rows() {
		// phpcs:disable WordPress.WP.EnqueuedResources -- Page HTML for the loopback stub.
		$this->page = '<html><head><script src="https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js"></script>'
			. '<link rel="stylesheet" href="https://use.typekit.net/abc1234.css"></head></html>';
		// phpcs:enable WordPress.WP.EnqueuedResources

		( new ScanJob() )->run_all();

		$loader = $this->rows_with_state( HostLog::STATE_WEB_FONT_LOADER );
		$other  = $this->rows_with_state( HostLog::STATE_OTHER );
		$this->assertCount( 2, $loader ); // The page's row, and the loader step's own.
		$this->assertSame( 'ajax.googleapis.com', $loader[0]['host'] );
		$this->assertCount( 1, $other );
		$this->assertSame( 'use.typekit.net', $other[0]['host'] );
	}

	private function count_events(): int {
		$count = 0;
		foreach ( (array) _get_cron_array() as $hooks ) {
			$count += count( $hooks[ ScanJob::HOOK ] ?? array() );
		}
		return $count;
	}

	public function test_an_inline_font_face_on_gstatic_ends_with_the_file_stored() {
		$file       = 'https://fonts.gstatic.com/s/inter/v1/inline.woff2';
		$this->page = '<html><head><style>@font-face{font-family:"Inter";src:url(' . $file . ') format("woff2");}</style></head></html>';
		$job        = new ScanJob();
		$id         = $job->start();
		$state      = $this->run_batches_until_done( $id );

		$this->assertSame( 'done', $state['status'], wp_json_encode( $state ) );
		$entry = ( new FontStore() )->get( md5( $file ) );
		$this->assertSame( 'file', $entry['kind'] );
		$this->assertSame( array( 'Inter' ), $entry['families'] );
		$this->assertSame( 'stored', $state['results'][ md5( $file ) ]['state'] );
	}

	public function test_a_site_style_depending_on_wp_editor_font_keeps_its_google_url() {
		$this->page = '<html></html>';

		$this->handles[] = 'perffonts-test-uses-editor-font';
		wp_register_style( 'perffonts-test-uses-editor-font', false, array( 'wp-editor-font' ), '1' );
		wp_enqueue_style( 'perffonts-test-uses-editor-font' );

		$state = ( new ScanJob() )->run_all();

		$wheres = array();
		foreach ( $state['finds'] as $find ) {
			$wheres[] = $find['sources'][0]['where'];
		}
		$this->assertSame( array( 'wp-editor-font' ), $wheres );
	}

	public function test_wp_editor_font_is_not_found_when_nothing_depends_on_it() {
		$this->page = '<html></html>';

		$state = ( new ScanJob() )->run_all();

		$this->assertSame( array(), $state['finds'] );
	}

	public function test_one_batch_runs_exactly_one_unit() {
		$this->page = '<html></html>';
		$job        = new ScanJob();
		$id         = $job->start();

		$job->run_batch( $id );

		$this->assertSame( 1, $job->status()['step'] );
	}

	public function test_a_folder_that_cannot_be_written_ends_the_scan_failed() {
		$this->page = self::FIXTURE_HTML;
		( new FontStore() )->delete_all();
		if ( is_dir( Lifecycle::folder() ) ) {
			wp_delete_file( Lifecycle::folder() . '/index.php' );
			rmdir( Lifecycle::folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test setup.
		}
		file_put_contents( Lifecycle::folder(), 'a file, not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test setup.

		$state = ( new ScanJob() )->run_all();
		wp_delete_file( Lifecycle::folder() );

		$this->assertSame( 'failed', $state['status'] );
		$this->assertStringContainsString( "Can't write to wp-content/uploads/performant-local-fonts", $state['message'] );
	}

	public function test_a_normal_scan_ends_done() {
		$this->page = self::FIXTURE_HTML;

		$this->assertSame( 'done', ( new ScanJob() )->run_all()['status'] );
	}

	/**
	 * A stylesheet file in wp-content that @imports one Google family, registered and optionally enqueued.
	 *
	 * @param string $name    File name.
	 * @param string $family  Google family query value.
	 * @param bool   $enqueue Whether to enqueue it.
	 */
	private function css_file( string $name, string $family, bool $enqueue = true ): string {
		$path = WP_CONTENT_DIR . '/' . $name;
		file_put_contents( $path, '@import url("https://fonts.googleapis.com/css2?family=' . $family . '");' . "\n" . '.a{color:red}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		$this->files[]   = $path;
		$this->handles[] = $name;
		wp_register_style( $name, content_url( '/' . $name ), array(), '1' );
		if ( $enqueue ) {
			wp_enqueue_style( $name );
		}
		return $name;
	}

	/**
	 * Files to remove after the test.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * Style handles this test registered, deregistered in tear_down().
	 *
	 * @var string[]
	 */
	private $handles = array();

	private function remove_css_files(): void {
		foreach ( $this->files as $path ) {
			wp_delete_file( $path );
		}
		$this->files = array();
	}

	public function test_the_copy_is_a_step_of_its_own_after_the_four_families() {
		update_option( 'perffonts_fixture_legacy', 1 );
		$this->fixture_theme();
		$job   = new ScanJob();
		$state = $job->run_all();

		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( array( 'Inter', 'Lora', 'Poppins', 'Roboto Mono' ), $this->stored_families() );
		$this->assertSame( 'file-import', $state['finds'][ GoogleUrl::hash( 'https://fonts.googleapis.com/css2?family=Poppins:wght@400' ) ]['sources'][0]['type'] );
		$this->assertCount( 1, $state['copies'] );
		$this->assertSame( 'stored', $state['results'][ 'file:' . $state['copies'][0]['relative'] ]['state'] );
		$this->assertCount( 1, ( new FontStore() )->copies() );
	}

	public function test_copy_runs_in_its_own_batch_after_the_last_family() {
		update_option( 'perffonts_fixture_legacy', 1 );
		$this->fixture_theme();
		$job      = new ScanJob();
		$families = array();
		$id       = $job->start();
		$this->assertIsString( $id );
		$copied_at = null;
		for ( $i = 0; $i < 30; $i++ ) {
			if ( 'running' !== $job->status()['status'] ) {
				break;
			}
			$job->run_batch( $id );
			if ( null === $copied_at && array() !== ( new FontStore() )->copies() ) {
				$copied_at = $job->status()['step'];
				$families  = $this->stored_families();
			}
		}
		$this->assertCount( 4, $families );
		$this->assertSame( $copied_at + 1, $job->status()['step'] ); // Only the loader step follows.
		$this->assertSame( 'done', $job->status()['status'] );
	}

	public function test_a_failed_family_means_no_copy_and_the_scan_still_ends_done() {
		update_option( 'perffonts_fixture_legacy', 1 );
		$this->fixture_theme();
		$this->stub->uninstall();
		$poppins    = GoogleUrl::normalise( 'https://fonts.googleapis.com/css2?family=Poppins:wght@400' );
		$this->stub = GoogleFontsStub::install( array( $poppins => array( 'status' => 404 ) ) );

		$state = ( new ScanJob() )->run_all();

		$this->assertSame( 'done', $state['status'] );
		$this->assertSame( array(), ( new FontStore() )->copies() );
		$this->assertSame( 'failed', $state['results'][ GoogleUrl::hash( $poppins ) ]['state'] );
		$this->assertSame( 'failed', $state['results'][ 'file:' . $state['copies'][0]['relative'] ]['state'] );
	}

	public function test_the_file_past_the_cap_is_not_copied_and_its_row_says_why() {
		$this->page = '<html></html>';
		$names      = array(
			$this->css_file( 'perffonts-t1.css', 'Lora' ),
			$this->css_file( 'perffonts-t2.css', 'Poppins:wght@400' ),
		);

		$state = ( new ScanJob() )->run_all();
		// The cause the Scan logged for the second file must be the copy cap's own error code, not any other failure.
		$capped = FileCopier::copy( FileCopier::check( content_url( '/' . $names[1] ) ), new FontStore() );
		$this->remove_css_files();

		$this->assertSame( 'done', $state['status'] );
		$this->assertCount( 1, ( new FontStore() )->copies() );
		$this->assertInstanceOf( WP_Error::class, $capped );
		$this->assertSame( 'perffonts_copy_limit', $capped->get_error_code() );
		$this->assertSame( 'skipped', $state['results'][ 'file:' . $names[1] ]['state'] );
		$rows = $this->rows_with_state( HostLog::STATE_STYLESHEET );
		$this->assertCount( 1, $rows );
		$this->assertStringEndsWith( '(Only 1 stylesheet file is copied: not copied)', $rows[0]['source'] );
	}

	public function test_a_registered_style_nothing_enqueues_is_logged_not_copied() {
		$this->page = '<html></html>';
		$name       = $this->css_file( 'perffonts-t5.css', 'Lora', false );

		$state = ( new ScanJob() )->run_all();
		$this->remove_css_files();

		$this->assertSame( array(), $state['copies'] );
		$this->assertSame( array(), ( new FontStore() )->copies() );
		$rows = $this->rows_with_state( HostLog::STATE_STYLESHEET );
		$this->assertCount( 1, $rows );
		$this->assertSame( $name, $rows[0]['source'] );
	}

	public function test_a_second_scan_deletes_the_copy_of_a_file_no_longer_enqueued() {
		$this->page = '<html></html>';
		$name       = $this->css_file( 'perffonts-t6.css', 'Lora' );
		( new ScanJob() )->run_all();
		$store = new FontStore();
		$this->assertArrayHasKey( $name, $store->copies() );
		$folder = dirname( Lifecycle::folder() . '/' . $store->copies()[ $name ]['path'] );

		wp_dequeue_style( $name );
		( new ScanJob() )->run_all();
		$this->remove_css_files();

		$this->assertSame( array(), ( new FontStore() )->copies() );
		$this->assertDirectoryDoesNotExist( $folder );
	}

	public function test_without_the_fixture_option_nothing_is_copied() {
		$this->fixture_theme();

		$state = ( new ScanJob() )->run_all();

		$this->assertSame( array(), $state['copies'] );
		$this->assertSame( array(), ( new FontStore() )->copies() );
		$this->assertSame( array( 'Inter', 'Lora', 'Roboto Mono' ), $this->stored_families() );
	}

	// phpcs:disable WordPress.WP.EnqueuedResources -- Page HTML for the loopback stub.

	const LOADER_URL = 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js';

	private function wfl_scan( array $pages, ?callable $reader = null ): array {
		$this->pages = $pages;
		add_filter(
			'perffonts_scan_urls',
			static fn() => array_map( 'home_url', array_keys( $pages ) )
		);
		return ( new ScanJob( null, null, $reader ) )->run_all();
	}

	private function inline_page( string $call, string $loader = self::LOADER_URL ): string {
		return '<html><head><script>' . $call . " wf.src = '" . $loader . "';</script></head></html>";
	}

	private function script_file( string $name, string $text ): string {
		$path = WP_CONTENT_DIR . '/' . $name;
		file_put_contents( $path, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		$this->files[] = $path;
		return content_url( '/' . $name );
	}

	private function blocked_rows(): array {
		// The loader step's own row (source "Web Font Loader (cause)") is asserted apart.
		return array_values( array_filter( array_column( $this->rows_with_state( HostLog::STATE_WEB_FONT_LOADER ), 'source' ), static fn( string $s ): bool => ! str_starts_with( $s, 'Web Font Loader (' ) ) );
	}

	public function test_the_two_f10_pages_find_and_store_open_sans_and_merriweather() {
		$call  = "WebFontConfig = { google: { families: ['Open Sans:400,700italic:latin'] }, custom: { families: ['Fixture Icons'], urls: ['/icons.css'] } };";
		$src   = $this->script_file( 'perffonts-wfl-test.js', "WebFont.load({ google: { families: ['Merriweather:400'] }, typekit: { id: 'abc1234' } });" );
		$state = $this->wfl_scan(
			array(
				'/wfl-inline/'   => $this->inline_page( $call ),
				'/wfl-enqueued/' => '<html><head><script src="' . self::LOADER_URL . '"></script><script src="' . $src . '"></script></head></html>',
			)
		);
		$this->remove_css_files();

		$this->assertSame( array( 'Merriweather', 'Open Sans' ), $this->stored_families() );
		$where = array();
		foreach ( $state['finds'] as $find ) {
			foreach ( $find['sources'] as $source ) {
				$where[ $find['families'][0] ] = $source;
			}
		}
		$this->assertSame(
			array(
				'type'  => 'webfont-loader',
				'where' => '/wfl-inline/',
			),
			$where['Open Sans']
		);
		$this->assertSame( 'webfont-loader', $where['Merriweather']['type'] );
		$this->assertSame( 'perffonts-wfl-test.js', $where['Merriweather']['where'] );
		$this->assertCount( 2, $state['wfl']['entries'] );
		$this->assertSame( array(), $state['wfl']['blocked'] );
		$this->assertTrue( $state['wfl']['seen'] );
	}

	public function test_a_variable_gives_its_cause_and_a_log_row_with_the_page() {
		$state = $this->wfl_scan( array( '/wfl-inline/' => $this->inline_page( 'var f = ["Open Sans"]; WebFont.load({ google: { families: f } });' ) ) );

		$this->assertSame( array( 'Families are a variable' ), $state['wfl']['blocked'] );
		$this->assertSame( array( '/wfl-inline/ (Families are a variable)' ), $this->blocked_rows() );
	}

	public function test_a_loader_that_is_not_googles_is_blocked() {
		$this->wfl_scan( array( '/a/' => '<html><head><script src="' . content_url( '/themes/x/webfont.js' ) . '"></script></head></html>' ) );

		$this->assertSame( array( "/a/ (Loader is not Google's file)" ), $this->blocked_rows() );
	}

	public function test_a_script_file_that_adds_the_loader_is_blocked() {
		$src   = $this->script_file( 'perffonts-wfl-loads.js', "wf.src = '" . self::LOADER_URL . "';" );
		$state = $this->wfl_scan( array( '/a/' => '<html><head><script src="' . self::LOADER_URL . '"></script><script src="' . $src . '"></script></head></html>' ) );
		$this->remove_css_files();

		$this->assertSame( array( 'Loader added by a script file' ), $state['wfl']['blocked'] );
		$this->assertSame( array( 'perffonts-wfl-loads.js (Loader added by a script file)' ), $this->blocked_rows() );
	}

	public function test_an_old_loader_version_is_blocked() {
		$state = $this->wfl_scan( array( '/a/' => '<html><head><script src="https://ajax.googleapis.com/ajax/libs/webfont/0.5/webfont.js"></script></head></html>' ) );

		$this->assertSame( array( 'Loader version 0.5 not replaced' ), $state['wfl']['blocked'] );
	}

	public function test_a_config_with_no_loader_on_the_page_is_blocked() {
		$state = $this->wfl_scan( array( '/a/' => '<html><head><script>WebFontConfig = { google: { families: ["Lora"] } };</script></head></html>' ) );

		$this->assertSame( array( 'Loader not found on the page' ), $state['wfl']['blocked'] );
	}

	public function test_at_most_twenty_script_files_are_read_per_scan() {
		$tags = '<script src="' . self::LOADER_URL . '"></script>';
		for ( $i = 0; $i < 25; $i++ ) {
			$tags .= '<script src="' . $this->script_file( "perffonts-wfl-$i.js", '// none' ) . '"></script>';
		}
		$reads = 0;
		$this->wfl_scan(
			array( '/a/' => '<html><head>' . $tags . '</head></html>' ),
			static function ( string $path ) use ( &$reads ) {
				++$reads;
				return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test file.
			}
		);
		$this->remove_css_files();

		$this->assertSame( 20, $reads );
	}

	public function test_a_page_with_no_web_font_loader_reads_no_script_file() {
		$src   = $this->script_file( 'perffonts-wfl-plain.js', '// none' );
		$reads = 0;
		$state = $this->wfl_scan(
			array( '/a/' => '<html><head><script src="' . $src . '"></script></head></html>' ),
			static function () use ( &$reads ) {
				++$reads;
				return '';
			}
		);
		$this->remove_css_files();

		$this->assertSame( 0, $reads );
		$this->assertFalse( $state['wfl']['seen'] );
	}

	private const WFL_CALL = "WebFontConfig = { google: { families: ['Open Sans:400,700italic:latin'] } };";

	private function loader_rows( string $state ): array {
		return array_values( array_filter( array_column( $this->rows_with_state( $state ), 'source' ), static fn( string $s ): bool => str_starts_with( $s, 'Web Font Loader' ) ) );
	}

	public function test_the_scan_builds_the_local_loader_and_logs_it_served() {
		$state = $this->wfl_scan( array( '/a/' => $this->inline_page( self::WFL_CALL ) ) );

		$this->assertNotNull( ( new FontStore() )->loader_url() );
		$this->assertSame( 1, $this->stub->loader_requests() );
		$this->assertSame(
			array(
				'state' => 'stored',
				'cause' => '',
			),
			$state['results']['loader']
		);
		$this->assertSame( array( 'Web Font Loader' ), $this->loader_rows( HostLog::STATE_SERVED ) );
	}

	public function test_a_family_not_stored_means_no_loader_and_the_others_stay() {
		$this->stub->uninstall();
		$this->stub = GoogleFontsStub::install( array( (string) GoogleUrl::normalise( 'https://fonts.googleapis.com/css?family=Merriweather:400' ) => array( 'status' => 404 ) ) );
		$state      = $this->wfl_scan(
			array(
				'/a/' => $this->inline_page( self::WFL_CALL ),
				'/b/' => $this->inline_page( "WebFontConfig = { google: { families: ['Merriweather:400'] } };" ),
			)
		);

		$this->assertNull( ( new FontStore() )->loader_url() );
		$this->assertSame( 'failed', $state['results']['loader']['state'] );
		$this->assertSame( array( 'Web Font Loader (Font not stored: Merriweather:400)' ), $this->loader_rows( HostLog::STATE_WEB_FONT_LOADER ) );
		$this->assertContains( 'Open Sans', $this->stored_families() );
	}

	public function test_a_loader_failing_the_hash_check_is_not_stored_and_the_cause_is_logged() {
		$this->stub->uninstall();
		$this->stub = GoogleFontsStub::install( array( self::LOADER_URL => array( 'body' => 'alert(1)' ) ) );
		$state      = $this->wfl_scan( array( '/a/' => $this->inline_page( self::WFL_CALL ) ) );

		$this->assertNull( ( new FontStore() )->loader_url() );
		$this->assertSame( array( "Web Font Loader (Loader doesn't match the pinned version)" ), $this->loader_rows( HostLog::STATE_WEB_FONT_LOADER ) );
		$this->assertSame( 'failed', $state['results']['loader']['state'] );
	}

	public function test_a_blocked_scan_after_a_good_one_deletes_the_loader() {
		$this->wfl_scan( array( '/a/' => $this->inline_page( self::WFL_CALL ) ) );
		$this->assertNotNull( ( new FontStore() )->loader_url() );

		$state = $this->wfl_scan( array( '/a/' => $this->inline_page( 'var f = ["Open Sans"]; WebFont.load({ google: { families: f } });' ) ) );

		$this->assertNull( ( new FontStore() )->loader_url() );
		$this->assertSame( 'skipped', $state['results']['loader']['state'] );
	}

	public function test_a_scan_with_no_web_font_loader_makes_no_loader_request_and_clears_an_old_one() {
		( new FontStore() )->put_loader( 'x' );
		$state = $this->wfl_scan( array( '/a/' => '<html><head></head></html>' ) );

		$this->assertSame( 0, $this->stub->loader_requests() );
		$this->assertNull( ( new FontStore() )->loader_url() );
		$this->assertArrayNotHasKey( 'loader', $state['results'] );
	}

	public function test_the_loader_is_a_step_of_its_own_after_the_last_family() {
		$this->wfl_scan( array( '/a/' => $this->inline_page( self::WFL_CALL ) ) );
		$job   = new ScanJob();
		$state = $job->status();
		$this->assertSame( 'done', $state['status'] );
		// Step 0, one page, one stylesheet, the loader, then finish.
		$this->assertSame( 4, $state['step'] );
	}
}
