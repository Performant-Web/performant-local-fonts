<?php
/**
 * A full fixture Scan writes files only under uploads/performant-local-fonts/ (SPEC §6 rule 4, §12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests;

use FilesystemIterator;
use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\FileSwap;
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
		update_option( 'perffonts_fixture_legacy', 1 );
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );
		$GLOBALS['wp_styles'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
		switch_theme( 'perffonts-fixture' );
		require get_stylesheet_directory() . '/functions.php';
		$stub = GoogleFontsStub::install();
		// Core's wp_upload_dir() may create the year/month folder; let it do so before the snapshot.
		wp_upload_dir();

		$legacy = get_stylesheet_directory() . '/legacy.css';
		$bytes  = file_get_contents( $legacy ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Fixture file.
		$mtime  = filemtime( $legacy );
		$before = $this->snapshot();
		$state  = ( new ScanJob() )->run_all();
		$after  = $this->snapshot();
		$stub->uninstall();
		clearstatcache();

		$this->assertNotEmpty( ( new FontStore() )->copies(), 'The Scan copied legacy.css.' );
		$this->assertSame( $bytes, file_get_contents( $legacy ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Fixture file.
		$this->assertSame( $mtime, filemtime( $legacy ) );

		$this->assertSame( 'done', $state['status'] );
		$this->assertNotEmpty( ( new FontStore() )->all(), 'The Scan stored families, so it did write.' );
		$this->assertSame( $before, $after );
	}

	public function test_copying_and_serving_a_stylesheet_file_leaves_the_original_alone() {
		$store   = new FontStore();
		$poppins = 'https://fonts.googleapis.com/css2?family=Poppins:wght@400';
		$store->delete_all();
		$store->put_family( $poppins, '/* poppins */', array(), array( 'Poppins' ) );
		$name = 'perffonts-test-legacy.css';
		$path = WP_CONTENT_DIR . '/' . $name;
		file_put_contents( $path, file_get_contents( dirname( __DIR__ ) . '/fixtures/themes/perffonts-fixture/legacy.css' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		wp_upload_dir();
		$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		clearstatcache();
		$mtime  = filemtime( $path );
		$before = $this->snapshot();

		$checked = FileCopier::check( content_url( '/' . $name ) );
		$this->assertTrue( FileCopier::copy( $checked, $store ) );
		$swap = new FileSwap( $store, new HostLog() );
		$this->assertSame( $store->copy_url( $name ), $swap->swap( content_url( '/' . $name ) . '?ver=1' ) );

		$after = $this->snapshot();
		clearstatcache();
		$same = file_get_contents( $path ) === $bytes && filemtime( $path ) === $mtime; // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Test file.
		$this->assertTrue( $same );
		unset( $before[ wp_normalize_path( $path ) ], $after[ wp_normalize_path( $path ) ] );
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
