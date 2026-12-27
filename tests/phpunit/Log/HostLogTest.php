<?php
/**
 * Covers Log\HostLog: the deduped, capped font host log (SPEC F6, §9 component 14).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Log;

use Performant\LocalFonts\Log\HostLog;

/**
 * Runs against the real options table of the test site.
 */
class HostLogTest extends \WP_UnitTestCase {

	const OPTION = 'perffonts_host_log';

	/**
	 * The log under test.
	 *
	 * @var HostLog
	 */
	private $log;

	public function set_up() {
		parent::set_up();
		delete_option( self::OPTION );
		$this->log = new HostLog();
	}

	public function tear_down() {
		delete_option( self::OPTION );
		parent::tear_down();
	}

	/**
	 * Each of the five states is stored with its host, source and page path only.
	 */
	public function test_each_state_is_stored_with_host_source_and_path_only() {
		$states = array(
			HostLog::STATE_SERVED,
			HostLog::STATE_REMOVED,
			HostLog::STATE_STYLESHEET,
			HostLog::STATE_WEB_FONT_LOADER,
			HostLog::STATE_OTHER,
		);
		foreach ( $states as $state ) {
			$this->log->record( 'fonts.googleapis.com', $state, 'html', 'https://example.com/about/?email=visitor@example.com' );
		}

		$rows = $this->log->rows();
		$this->assertCount( 5, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( 'fonts.googleapis.com', $row['host'] );
			$this->assertSame( 'html', $row['source'] );
			$this->assertSame( '/about/', $row['page'] );
			$this->assertStringNotContainsString( '@', $row['page'] );
			$this->assertStringNotContainsString( '?', $row['page'] );
		}
	}

	/**
	 * A second record for the same host, state and source bumps the count, not the row count.
	 */
	public function test_record_twice_for_same_key_gives_one_row_with_count_two() {
		$this->log->record( 'fonts.gstatic.com', HostLog::STATE_OTHER, 'css', 'https://example.com/' );
		$this->set_last_seen( 'fonts.gstatic.com|' . HostLog::STATE_OTHER . '|css', 1000 );

		$this->log->record( 'fonts.gstatic.com', HostLog::STATE_OTHER, 'css', 'https://example.com/shop/' );

		$rows = $this->log->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 2, $rows[0]['count'] );
		$this->assertGreaterThan( 1000, $rows[0]['last_seen'] );
	}

	/**
	 * Calling add_if_new() on an existing key makes no option write and returns false.
	 */
	public function test_add_if_new_on_existing_key_makes_no_write() {
		$this->log->record( 'fonts.googleapis.com', HostLog::STATE_REMOVED, 'html', 'https://example.com/' );

		$writes       = 0;
		$count_writes = function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( 'pre_update_option_' . self::OPTION, $count_writes );

		$added = $this->log->add_if_new( 'fonts.googleapis.com', HostLog::STATE_REMOVED, 'html', 'https://example.com/' );

		remove_filter( 'pre_update_option_' . self::OPTION, $count_writes );
		$this->assertFalse( $added );
		$this->assertSame( 0, $writes );
	}

	/**
	 * Calling add_if_new() on a new key writes once and returns true.
	 */
	public function test_add_if_new_on_new_key_writes_and_returns_true() {
		$added = $this->log->add_if_new( 'fonts.googleapis.com', HostLog::STATE_STYLESHEET, 'css', 'https://example.com/' );

		$this->assertTrue( $added );
		$this->assertCount( 1, $this->log->rows() );
	}

	/**
	 * With 500 rows, one more drops the row with the smallest first_seen and leaves 500.
	 */
	public function test_cap_drops_oldest_first_seen_row() {
		$rows = array();
		for ( $i = 0; $i < 500; $i++ ) {
			$key          = 'host' . $i . '.example|' . HostLog::STATE_OTHER . '|css';
			$rows[ $key ] = array(
				'host'       => 'host' . $i . '.example',
				'state'      => HostLog::STATE_OTHER,
				'source'     => 'css',
				'page'       => '/',
				'count'      => 1,
				'first_seen' => 1000 + $i,
				'last_seen'  => 1000 + $i,
			);
		}
		update_option( self::OPTION, $rows, false );

		$this->log->record( 'new.example', HostLog::STATE_OTHER, 'css', 'https://example.com/' );

		$stored = get_option( self::OPTION );
		$this->assertCount( 500, $stored );
		$this->assertArrayNotHasKey( 'host0.example|' . HostLog::STATE_OTHER . '|css', $stored );
		$this->assertArrayHasKey( 'host1.example|' . HostLog::STATE_OTHER . '|css', $stored );
	}

	/**
	 * The option is stored with autoload off.
	 */
	public function test_option_is_stored_with_autoload_off() {
		global $wpdb;
		$this->log->record( 'fonts.googleapis.com', HostLog::STATE_REMOVED, 'html', 'https://example.com/' );

		// Reads the autoload column, which get_option() does not expose.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test-only read of the autoload flag.
		// WordPress 6.6 and later store autoload as 'off'; older versions as 'no'.
		$this->assertContains( $autoload, array( 'off', 'no' ) );
	}

	/**
	 * Every state has a fix and a learn-more link under the guides path.
	 */
	public function test_every_state_has_fix_and_guide_link() {
		foreach ( HostLog::states() as $state ) {
			$this->assertNotSame( '', $this->log->fix( $state ), $state );
			$this->assertStringStartsWith( 'https://performantweb.com/guides/', $this->log->learn_more( $state ), $state );
		}
	}

	/**
	 * The changed-since-the-Scan state is listed, open, and has its own fix and guide.
	 */
	public function test_changed_state_is_listed_open_and_explained() {
		$this->assertContains( HostLog::STATE_CHANGED, HostLog::states() );
		$this->assertSame( 'Changed since the Scan: Scan again', HostLog::STATE_CHANGED );
		$this->log->record( 'fonts.googleapis.com', HostLog::STATE_CHANGED, 'legacy.css', 'https://example.com/' );
		$this->assertCount( 1, $this->log->open_rows() );
		$this->assertStringStartsWith( 'The file changed after the last Scan', $this->log->fix( HostLog::STATE_CHANGED ) );
		$this->assertSame( HostLog::GUIDES_URL . sanitize_title( HostLog::STATE_CHANGED ), $this->log->learn_more( HostLog::STATE_CHANGED ) );
	}

	/**
	 * Sets last_seen on a stored row, for ordering tests.
	 *
	 * @param string $key       Row key.
	 * @param int    $last_seen Unix time.
	 */
	private function set_last_seen( string $key, int $last_seen ): void {
		$rows                      = get_option( self::OPTION, array() );
		$rows[ $key ]['last_seen'] = $last_seen;
		update_option( self::OPTION, $rows, false );
	}
}
