<?php
/**
 * Covers Cli\Command: wp local-fonts scan, status, clear (SPEC F8, §12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Cli;

require_once __DIR__ . '/CommandDouble.php';

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_UnitTestCase;

/**
 * Covers Cli\Command.
 */
class CommandTest extends WP_UnitTestCase {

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

	/**
	 * The HTML every page answers with.
	 *
	 * @var string
	 */
	private $page = self::PAGE;

	public function set_up() {
		parent::set_up();
		$this->page = self::PAGE;
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );
		delete_option( HostLog::OPTION );
		_set_cron_array( array() );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh style registry per test.
		add_filter( 'pre_http_request', array( $this, 'answer_page' ), 20, 3 );
		switch_theme( 'perffonts-fixture' );
		require get_stylesheet_directory() . '/functions.php';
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

		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
		parent::tear_down();
	}

	/**
	 * The site's own pages.
	 *
	 * @param mixed  $preempt Passed on for other hosts.
	 * @param array  $args    Unused.
	 * @param string $url     The request URL.
	 * @return mixed
	 */
	public function answer_page( $preempt, $args, $url ) {
		unset( $args );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return $preempt;
		}
		return array(
			'headers'  => array(),
			'body'     => $this->page,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function scan( array $overrides = array() ): CommandDouble {
		$this->stub = GoogleFontsStub::install( $overrides );
		$command    = new CommandDouble();
		$command->scan();
		return $command;
	}

	public function test_scan_prints_each_family_stored_and_exits_clean() {
		$command = $this->scan();

		$this->assertNull( $command->halted );
		$out = implode( "\n", $command->lines );
		foreach ( array( 'Inter', 'Lora', 'Roboto Mono' ) as $family ) {
			$this->assertMatchesRegularExpression( '/^' . $family . ' \[.*\] stored$/m', $out );
		}
	}

	public function test_scan_with_a_404_prints_failed_with_the_cause_and_exits_1() {
		$lora    = GoogleUrl::normalise( 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap' );
		$command = $this->scan( array( $lora => array( 'status' => 404 ) ) );

		$this->assertSame( 1, $command->halted );
		$this->assertMatchesRegularExpression( '/^Lora \[.*\] failed: \S.*$/m', implode( "\n", $command->lines ) );
	}

	public function test_status_lists_entries_files_size_and_open_log_rows() {
		$this->scan();
		( new HostLog() )->record( 'fonts.googleapis.com', HostLog::STATE_REMOVED, 'html', 'https://example.org/a' );

		$status = new CommandDouble();
		$status->status();

		$this->assertCount( 3 + 1, $status->rows );
		$this->assertGreaterThan( 0, $status->rows[0]['files'] );
		$this->assertContains( HostLog::STATE_REMOVED, array_column( $status->rows, 'state' ) );
		$this->assertMatchesRegularExpression( '/^Total size: /m', implode( "\n", $status->lines ) );
	}

	public function test_status_before_any_scan() {
		$this->stub = GoogleFontsStub::install();
		$status     = new CommandDouble();
		$status->status();

		$this->assertSame( array( 'Not scanned yet' ), $status->lines );
	}

	public function test_clear_yes_empties_map_and_folder_and_keeps_the_host_log() {
		$this->scan();
		( new HostLog() )->record( 'fonts.googleapis.com', HostLog::STATE_REMOVED, 'html', 'https://example.org/a' );

		$clear = new CommandDouble();
		$clear->clear( array(), array( 'yes' => true ) );

		$this->assertSame( array( 'Removed 3 entries.' ), $clear->lines );
		$this->assertSame( array(), ( new FontStore() )->all() );
		$this->assertSame( array( 'index.php' ), array_values( array_diff( scandir( Lifecycle::folder() ), array( '.', '..' ) ) ) );
		$this->assertCount( 1, ( new HostLog() )->rows() );
		$this->assertNull( get_option( ScanJob::OPTION, null ) );
	}

	public function test_scan_prints_the_copied_line_and_a_skipped_file_does_not_change_the_exit_code() {
		update_option( 'perffonts_fixture_legacy', 1 );
		$names = array();
		foreach ( array( 'Lora', 'Roboto+Mono', 'Inter:wght@400' ) as $key => $family ) {
			$names[] = $this->css_file( 'perffonts-cli-' . $key . '.css', $family );
		}

		$command = $this->scan();
		$this->remove_css_files();

		$out = implode( "\n", $command->lines );
		$this->assertNull( $command->halted );
		$this->assertMatchesRegularExpression( '/^\S+: copied$/m', $out );
		$this->assertMatchesRegularExpression( '/^\S+: not copied \(Only 1 stylesheet file is copied: not copied\)$/m', $out );
	}

	private const LOADER_URL = 'https://ajax.googleapis.com/ajax/libs/webfont/1.6.26/webfont.js';

	private function use_loader_page(): void {
		$this->page = '<html><head><script>WebFontConfig = { google: { families: ["Open Sans:400"] } }; wf.src = "' . self::LOADER_URL . '";</script></head></html>';
	}

	public function test_scan_prints_the_loader_served_and_status_prints_its_line() {
		$this->use_loader_page();
		$command = $this->scan();

		$this->assertNull( $command->halted );
		$this->assertContains( 'Web Font Loader: served locally', $command->lines );
		$status = new CommandDouble();
		$status->status();
		$this->assertMatchesRegularExpression( '/^Web Font Loader: served locally \(webfont\/webfont\.js, \S+ \S+\)$/m', implode( "\n", $status->lines ) );
	}

	public function test_a_loader_not_built_prints_not_replaced_and_still_exits_0() {
		$this->use_loader_page();
		$command = $this->scan( array( self::LOADER_URL => array( 'body' => 'alert(1)' ) ) );

		$this->assertNull( $command->halted );
		$this->assertContains( "Web Font Loader: not replaced (Loader doesn't match the pinned version)", $command->lines );
	}

	public function test_a_scan_with_no_loader_prints_no_loader_line() {
		$command = $this->scan();

		$this->assertSame( array(), preg_grep( '/^Web Font Loader/', $command->lines ) );
	}

	public function test_clear_leaves_no_loader_file_and_no_wfl_key() {
		$this->use_loader_page();
		$this->scan();
		$this->assertNotNull( ( new FontStore() )->loader_url() );

		( new CommandDouble() )->clear( array(), array( 'yes' => true ) );

		$this->assertFileDoesNotExist( Lifecycle::folder() . '/webfont/webfont.js' );
		$this->assertArrayNotHasKey( 'wfl', (array) get_option( FontStore::OPTION, array() ) );
	}

	public function test_status_shows_current_then_changed_since_the_scan() {
		update_option( 'perffonts_fixture_legacy', 1 );
		$this->scan();
		$legacy = array_key_first( ( new FontStore() )->copies() );
		$path   = WP_CONTENT_DIR . '/' . $legacy;

		$status = new CommandDouble();
		$status->status();
		$states = array_column( array_filter( $status->rows, static fn( array $r ): bool => isset( $r['file'] ) ), 'state', 'file' );
		$this->assertSame( 'Current', $states[ $legacy ] );

		$mtime = filemtime( $path );
		touch( $path, $mtime + 100 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		clearstatcache();
		$status = new CommandDouble();
		$status->status();
		$states = array_column( array_filter( $status->rows, static fn( array $r ): bool => isset( $r['file'] ) ), 'state', 'file' );
		touch( $path, $mtime ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		$this->assertSame( 'Changed since the Scan', $states[ $legacy ] );
	}

	/**
	 * Files to remove after the test.
	 *
	 * @var string[]
	 */
	private $files = array();

	/**
	 * A stylesheet file in wp-content that @imports one Google family, registered and enqueued.
	 *
	 * @param string $name   File name.
	 * @param string $family Google family query value.
	 */
	private function css_file( string $name, string $family ): string {
		$path = WP_CONTENT_DIR . '/' . $name;
		file_put_contents( $path, '@import url("https://fonts.googleapis.com/css2?family=' . $family . '");' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		$this->files[]   = $path;
		$this->handles[] = $name;
		wp_register_style( $name, content_url( '/' . $name ), array(), '1' );
		wp_enqueue_style( $name );
		return $name;
	}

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
}
