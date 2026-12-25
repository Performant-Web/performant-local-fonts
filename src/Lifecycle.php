<?php
/**
 * Activation, deactivation and uninstall, and the registry of what the plugin stores (SPEC §14, CORE C12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts;

/**
 * Activation and deactivation change nothing a visitor sees: pages keep their fonts until a Scan stores a family
 * (SPEC §6.3, §6.5). Uninstall removes the plugin's data unless the site chose to keep it.
 */
final class Lifecycle {

	/**
	 * Every option the plugin creates. A component that stores a new option adds it here (SPEC §9 Data).
	 *
	 * @var string[]
	 */
	const OPTIONS = array( 'perffonts_map', 'perffonts_settings', 'perffonts_scan', 'perffonts_host_log' );

	/**
	 * The folder under uploads/ that holds the downloaded font files.
	 */
	const FOLDER_NAME = 'performant-local-fonts';

	/**
	 * Activation writes nothing: no option, no folder, no notice (SPEC §14).
	 *
	 * @return void
	 */
	public static function activate(): void {
	}

	/**
	 * Deactivation keeps every option and file (SPEC §14). Components that schedule events clear them here.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
	}

	/**
	 * This site's font folder, whether or not it exists yet.
	 *
	 * @return string
	 */
	public static function folder(): string {
		$uploads = wp_upload_dir();
		return $uploads['basedir'] . '/' . self::FOLDER_NAME;
	}

	/**
	 * Removes this site's options and font folder, unless "Keep data" is ticked (SPEC §14).
	 *
	 * @return void
	 */
	public static function uninstall_current_site(): void {
		$settings = get_option( 'perffonts_settings', array() );
		if ( is_array( $settings ) && ! empty( $settings['keep_data'] ) ) {
			return;
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		self::delete_folder();
	}

	/**
	 * Deletes the font folder. Only this site's folder is ever removed, and a symlink is unlinked, never followed,
	 * so nothing outside the folder is touched.
	 *
	 * @return void
	 */
	private static function delete_folder(): void {
		$folder = self::folder();
		if ( is_link( $folder ) || ! is_dir( $folder ) ) {
			return;
		}
		self::delete_tree( $folder );
		rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing our own folder; WP_Filesystem may need credentials on some hosts.
	}

	/**
	 * Deletes everything inside a directory, depth first.
	 *
	 * @param string $dir A directory inside the font folder.
	 * @return void
	 */
	private static function delete_tree( string $dir ): void {
		$entries = scandir( $dir );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::delete_tree( $path );
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Our own folder, see delete_folder().
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Our own files, see delete_folder().
			}
		}
	}
}
