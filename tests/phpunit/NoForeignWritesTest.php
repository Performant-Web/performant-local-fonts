<?php
/**
 * A full fixture Scan writes files only under uploads/performant-local-fonts/ (SPEC §6 rule 4, §12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests;

use FilesystemIterator;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_UnitTestCase;

/**
 * Snapshots every file path and mtime in wp-content before and after a Scan.
 */
class NoForeignWritesTest extends WP_UnitTestCase {

	public function tear_down() {
		( new FontStore() )->delete_all();
		if ( is_dir( Lifecycle::folder() ) ) {
			wp_delete_file( Lifecycle::folder() . '/index.php' );
			rmdir( Lifecycle::folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh style registry.
		parent::tear_down();
	}

	public function test_a_fixture_scan_writes_only_under_our_uploads_folder() {
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
		switch_theme( 'perffonts-fixture' );
		require get_stylesheet_directory() . '/functions.php';
		$stub = GoogleFontsStub::install();
		// Core's wp_upload_dir() may create the year/month folder; let it do so before the snapshot.
		wp_upload_dir();

		$before = $this->snapshot();
		$state  = ( new ScanJob() )->run_all();
		$after  = $this->snapshot();
		$stub->uninstall();

		$this->assertSame( 'done', $state['status'] );
		$this->assertNotEmpty( ( new FontStore() )->all(), 'The Scan stored families, so it did write.' );
		$this->assertSame( $before, $after );
	}

	/**
	 * Path => mtime for every file in wp-content, less our folder and debug.log.
	 *
	 * @return array<string, int>
	 */
	private function snapshot(): array {
		clearstatcache();
		$ours  = wp_normalize_path( Lifecycle::folder() ) . '/';
		$files = array();
		$walk  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $walk as $file ) {
			$path = wp_normalize_path( $file->getPathname() );
			if ( str_starts_with( $path, $ours ) || 'debug.log' === $file->getFilename() ) {
				continue;
			}
			$files[ $path ] = (int) $file->getMTime();
		}
		ksort( $files );
		return $files;
	}
}
