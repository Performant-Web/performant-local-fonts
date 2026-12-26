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

	public function set_up() {
		parent::set_up();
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
			'body'     => self::PAGE,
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
}
