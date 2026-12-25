<?php
/**
 * Activation, deactivation and uninstall (SPEC §14, issue #6).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle and uninstall.php.
 */
class LifecycleTest extends WP_UnitTestCase {

	public function tearDown(): void {
		delete_option( 'perffonts_settings' );
		Lifecycle::uninstall_current_site();
		parent::tearDown();
	}

	public function test_activation_creates_no_option_and_no_folder() {
		Lifecycle::activate();

		foreach ( Lifecycle::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option, false ), $option );
		}
		$this->assertDirectoryDoesNotExist( Lifecycle::folder() );
	}

	public function test_deactivation_keeps_options_and_files() {
		$this->store_data();

		Lifecycle::deactivate();

		foreach ( Lifecycle::OPTIONS as $option ) {
			$this->assertNotFalse( get_option( $option, false ), $option );
		}
		$this->assertFileExists( Lifecycle::folder() . '/font.woff2' );
	}

	public function test_uninstall_removes_the_options_and_the_folder() {
		$this->store_data();

		Lifecycle::uninstall_current_site();

		foreach ( Lifecycle::OPTIONS as $option ) {
			$this->assertFalse( get_option( $option, false ), $option );
		}
		$this->assertDirectoryDoesNotExist( Lifecycle::folder() );
	}

	public function test_keep_data_leaves_options_and_folder_in_place() {
		$this->store_data();
		update_option( 'perffonts_settings', array( 'keep_data' => true ) );

		Lifecycle::uninstall_current_site();

		$this->assertNotFalse( get_option( 'perffonts_map', false ) );
		$this->assertFileExists( Lifecycle::folder() . '/font.woff2' );
	}

	public function test_uninstall_does_not_follow_a_symlink_out_of_the_folder() {
		$target = sys_get_temp_dir() . '/perffonts-link-target-' . uniqid();
		mkdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- A temporary folder in a test.
		file_put_contents( $target . '/keep.txt', 'outside' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file in a test.
		wp_mkdir_p( Lifecycle::folder() );
		symlink( $target, Lifecycle::folder() . '/link' );

		Lifecycle::uninstall_current_site();

		$this->assertFileExists( $target . '/keep.txt' );
		unlink( $target . '/keep.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleaning up our temporary file.
		rmdir( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleaning up our temporary folder.
	}

	public function test_uninstall_file_cleans_this_site() {
		$this->store_data();

		$this->run_uninstall_file();

		$this->assertFalse( get_option( 'perffonts_map', false ) );
		$this->assertDirectoryDoesNotExist( Lifecycle::folder() );
	}

	public function test_multisite_uninstall_cleans_each_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a multisite run (bin/check --full runs one).' );
		}
		$second = self::factory()->blog->create();
		$this->store_data();
		switch_to_blog( $second );
		$this->store_data();
		restore_current_blog();

		$this->run_uninstall_file();

		foreach ( array( get_current_blog_id(), $second ) as $blog_id ) {
			switch_to_blog( $blog_id );
			$this->assertFalse( get_option( 'perffonts_map', false ), "blog {$blog_id}" );
			$this->assertDirectoryDoesNotExist( Lifecycle::folder(), "blog {$blog_id}" );
			restore_current_blog();
		}
	}

	/**
	 * Runs uninstall.php the way WordPress does: WP_UNINSTALL_PLUGIN set, the file included.
	 */
	private function run_uninstall_file() {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'performant-local-fonts/performant-local-fonts.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant, read by uninstall.php.
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	/**
	 * Stores one option per registry entry and one file in the folder, as a Scan would.
	 */
	private function store_data() {
		foreach ( Lifecycle::OPTIONS as $option ) {
			update_option( $option, array( 'stored' => true ) );
		}
		wp_mkdir_p( Lifecycle::folder() );
		file_put_contents( Lifecycle::folder() . '/font.woff2', 'font' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A test fixture.
	}
}
