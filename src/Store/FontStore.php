<?php
/**
 * The downloaded font files under uploads/ and the font map (SPEC §9 component 10).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Store;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Serve\Preload;
use WP_Filesystem_Direct;

/**
 * One folder per Google CSS URL, written whole or not at all, so a visitor never gets half a family (SPEC §6.3).
 * Nothing is written outside Lifecycle::folder() (SPEC §6.4).
 */
final class FontStore {

	const OPTION = 'perffonts_map';

	/**
	 * The map key and folder name for rewritten stylesheet copies (v0.2, SPEC F9).
	 */
	const FILES = 'files';

	/**
	 * The map key for the stored Web Font Loader's version hash, and its folder (v0.3, SPEC F10).
	 */
	const LOADER = 'wfl';

	private const LOADER_DIR = 'webfont';

	/**
	 * The most the autoloaded map and settings may take, in bytes (SPEC §10), with 10 families stored.
	 */
	const AUTOLOAD_BUDGET = 3072;

	private const SILENCE = "<?php\n// Silence is golden.\n";

	/**
	 * The direct filesystem, loaded on first use.
	 *
	 * @var WP_Filesystem_Direct|null
	 */
	private $fs = null;

	/**
	 * Creates the root folder if missing and says whether it can be written to (SPEC F3).
	 */
	public function writable(): bool {
		$root = Lifecycle::folder();
		if ( ! wp_mkdir_p( $root ) || ! is_dir( $root ) || ! wp_is_writable( $root ) ) {
			return false;
		}
		$index = $root . '/index.php';
		return file_exists( $index ) || $this->filesystem()->put_contents( $index, self::SILENCE );
	}

	/**
	 * Stores one family folder, all or nothing, then adds its map entry.
	 *
	 * @param string               $google_url The Google CSS URL the family came from.
	 * @param string               $css        The rewritten style.css.
	 * @param array<string,string> $files      Local file name => bytes.
	 * @param string[]             $families   Family names in the CSS.
	 */
	public function put_family( string $google_url, string $css, array $files, array $families ): bool {
		$normalised = GoogleUrl::normalise( $google_url );
		if ( null === $normalised || ! $this->writable() ) {
			return false;
		}
		$hash = GoogleUrl::hash( $normalised );
		$root = Lifecycle::folder();
		$tmp  = $root . '/' . $hash . '.tmp-' . wp_generate_password( 8, false );

		$source = '';
		foreach ( $families as $family ) {
			$source .= $family . ' ' . $normalised . "\n";
		}
		$written = wp_mkdir_p( $tmp ) && $this->write_all( $tmp, $css, $files, $source );
		if ( ! $written || ! $this->swap( $tmp, $root . '/' . $hash ) ) {
			$this->filesystem()->delete( $tmp, true );
			return false;
		}

		$map          = $this->map();
		$map[ $hash ] = array(
			'path'     => $hash . '/style.css',
			'ver'      => substr( md5( $css ), 0, 8 ),
			'families' => array_values( $families ),
			'url'      => $normalised,
		);
		update_option( self::OPTION, $map, true );
		return true;
	}

	/**
	 * Stores one lone font file (not from a Google stylesheet) in its own folder, all or nothing.
	 *
	 * @param string $file_url The https Google file URL.
	 * @param string $bytes    The woff2 bytes.
	 * @param string $family   The family it belongs to.
	 */
	public function put_file( string $file_url, string $bytes, string $family ): bool {
		$file_url = self::https( $file_url );
		if ( ! GoogleUrl::is_file( $file_url ) || ! $this->writable() ) {
			return false;
		}
		$hash = md5( $file_url );
		$root = Lifecycle::folder();
		$tmp  = $root . '/' . $hash . '.tmp-' . wp_generate_password( 8, false );
		$fs   = $this->filesystem();

		$written = wp_mkdir_p( $tmp )
			&& $fs->put_contents( $tmp . '/' . $hash . '.woff2', $bytes )
			&& $fs->put_contents( $tmp . '/index.php', self::SILENCE )
			&& $fs->put_contents( $tmp . '/source.txt', $family . ' ' . $file_url . "\n" );
		if ( ! $written || ! $this->swap( $tmp, $root . '/' . $hash ) ) {
			$fs->delete( $tmp, true );
			return false;
		}

		$map          = $this->map();
		$map[ $hash ] = array(
			'kind'     => 'file',
			'path'     => $hash . '/' . $hash . '.woff2',
			'ver'      => substr( md5( $bytes ), 0, 8 ),
			'families' => array( $family ),
			'url'      => $file_url,
		);
		update_option( self::OPTION, $map, true );
		return true;
	}

	/**
	 * Whether any family is stored. Reads the autoloaded options, not get_option(): a site that never ran a
	 * Scan has no row, and that read would be a query.
	 */
	public function has_families(): bool {
		$map = $this->autoloaded_map();
		unset( $map[ self::FILES ], $map[ self::LOADER ] );
		return array() !== $map;
	}

	/**
	 * Whether any stylesheet copy is stored. Reads the autoloaded options, as has_families() does.
	 */
	public function has_copies(): bool {
		return array() !== ( $this->autoloaded_map()[ self::FILES ] ?? array() );
	}

	/**
	 * The map from the autoloaded options: no query on a site that never ran a Scan.
	 *
	 * @return array<mixed>
	 */
	private function autoloaded_map(): array {
		$autoloaded = wp_load_alloptions();
		$map        = ! empty( $autoloaded[ self::OPTION ] ) ? maybe_unserialize( $autoloaded[ self::OPTION ] ) : array();
		return is_array( $map ) ? $map : array();
	}

	/**
	 * The local URL for a stored Google stylesheet URL (with ?ver=) or file URL, else null.
	 *
	 * @param string $google_url A Google CSS or font file URL.
	 */
	public function local_url( string $google_url ): ?string {
		$css   = GoogleUrl::normalise( $google_url );
		$hash  = null !== $css ? GoogleUrl::hash( $css ) : md5( self::https( $google_url ) );
		$entry = $this->get( $hash );
		if ( null === $entry ) {
			return null;
		}
		if ( 'file' !== ( $entry['kind'] ?? '' ) ) {
			return null !== $css ? $this->stylesheet_url( $hash ) : null;
		}
		$uploads = wp_upload_dir();
		return $uploads['baseurl'] . '/' . Lifecycle::FOLDER_NAME . '/' . $entry['path'];
	}

	/**
	 * A protocol-relative or http URL made https, the form a file entry is keyed on.
	 *
	 * @param string $url Any URL.
	 */
	public static function https( string $url ): string {
		$url = trim( $url );
		return str_starts_with( $url, '//' ) ? 'https:' . $url : (string) preg_replace( '#^http://#i', 'https://', $url );
	}

	/**
	 * One map entry, or null.
	 *
	 * @param string $hash GoogleUrl::hash().
	 * @return array<string,mixed>|null
	 */
	public function get( string $hash ): ?array {
		$map = $this->map();
		return $map[ $hash ] ?? null;
	}

	/**
	 * Every family and lone file entry, ordered by hash. Stylesheet copies are not included (see copies()).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function all(): array {
		$map = $this->map();
		unset( $map[ self::FILES ], $map[ self::LOADER ] );
		ksort( $map );
		return $map;
	}

	/**
	 * Stores a rewritten copy of a local stylesheet file, all or nothing (SPEC F9).
	 *
	 * @param string   $relative      Path of the original from wp-content.
	 * @param string   $css           The rewritten text.
	 * @param int      $size          Bytes of the original, read before its content.
	 * @param int      $mtime         Modified time of the original, read before its content.
	 * @param string[] $import_hashes GoogleUrl::hash() of every Google @import it replaced.
	 */
	public function put_copy( string $relative, string $css, int $size, int $mtime, array $import_hashes ): bool {
		$name = sanitize_file_name( basename( $relative ) );
		if ( ! str_ends_with( $name, '.css' ) || ! $this->writable() ) {
			return false;
		}
		$dir  = Lifecycle::folder() . '/' . self::FILES;
		$hash = md5( $relative );
		$tmp  = $dir . '/' . $hash . '.tmp-' . wp_generate_password( 8, false );
		$fs   = $this->filesystem();

		$written = wp_mkdir_p( $tmp )
			&& ( file_exists( $dir . '/index.php' ) || $fs->put_contents( $dir . '/index.php', self::SILENCE ) )
			&& $fs->put_contents( $tmp . '/' . $name, $css )
			&& $fs->put_contents( $tmp . '/index.php', self::SILENCE );
		if ( ! $written || ! $this->swap( $tmp, $dir . '/' . $hash ) ) {
			$fs->delete( $tmp, true );
			if ( ! $this->copies() ) {
				$fs->delete( $dir, true );
			}
			return false;
		}

		$map                             = $this->map();
		$map[ self::FILES ][ $relative ] = array(
			'path'    => self::FILES . '/' . $hash . '/' . $name,
			'ver'     => substr( md5( $css ), 0, 8 ),
			'size'    => $size,
			'mtime'   => $mtime,
			'imports' => array_values( $import_hashes ),
		);
		update_option( self::OPTION, $map, true );
		return true;
	}

	/**
	 * Stores the local Web Font Loader, all or nothing, then sets its version in the map (SPEC F10).
	 *
	 * @param string $js The config step, the library and the wrapper.
	 */
	public function put_loader( string $js ): bool {
		if ( ! $this->writable() ) {
			return false;
		}
		$root = Lifecycle::folder();
		$tmp  = $root . '/' . self::LOADER_DIR . '.tmp-' . wp_generate_password( 8, false );
		$fs   = $this->filesystem();

		$written = wp_mkdir_p( $tmp )
			&& $fs->put_contents( $tmp . '/webfont.js', $js )
			&& $fs->put_contents( $tmp . '/index.php', self::SILENCE );
		if ( ! $written || ! $this->swap( $tmp, $root . '/' . self::LOADER_DIR ) ) {
			$fs->delete( $tmp, true );
			return false;
		}

		$map                 = $this->map();
		$map[ self::LOADER ] = substr( hash( 'sha256', $js ), 0, 10 );
		update_option( self::OPTION, $map, true );
		return true;
	}

	/**
	 * The local loader's URL with ?ver=, else null. Reads only the autoloaded map, as a visitor's page may ask.
	 */
	public function loader_url(): ?string {
		$ver = $this->autoloaded_map()[ self::LOADER ] ?? null;
		if ( ! is_string( $ver ) || '' === $ver ) {
			return null;
		}
		$uploads = wp_upload_dir();
		return $uploads['baseurl'] . '/' . Lifecycle::FOLDER_NAME . '/' . self::LOADER_DIR . '/webfont.js?ver=' . $ver;
	}

	/**
	 * Removes the local loader and its map key.
	 */
	public function delete_loader(): void {
		$this->filesystem()->delete( Lifecycle::folder() . '/' . self::LOADER_DIR, true );
		$map = $this->map();
		unset( $map[ self::LOADER ] );
		update_option( self::OPTION, $map, true );
	}

	/**
	 * The stored stylesheet copies, keyed by the original's path from wp-content.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function copies(): array {
		return $this->map()[ self::FILES ] ?? array();
	}

	/**
	 * The local URL of a stylesheet copy (with ?ver=), built from the current uploads URL, else null.
	 *
	 * @param string $relative Path of the original from wp-content.
	 */
	public function copy_url( string $relative ): ?string {
		$entry = $this->copies()[ $relative ] ?? null;
		if ( null === $entry ) {
			return null;
		}
		$uploads = wp_upload_dir();
		return $uploads['baseurl'] . '/' . Lifecycle::FOLDER_NAME . '/' . $entry['path'] . '?ver=' . $entry['ver'];
	}

	/**
	 * How many stored stylesheet copies no longer match their source (one stat each; the screen and diagnostics show it).
	 */
	public function changed_copies(): int {
		$changed = 0;
		foreach ( $this->copies() as $relative => $record ) {
			if ( ! $this->matches_source( (string) $relative, $record ) ) {
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * Whether a stored copy's source still has the size and mtime the Scan recorded (SPEC §7, F9).
	 *
	 * @param string              $relative Path of the original from wp-content.
	 * @param array<string,mixed> $record   The stored record.
	 */
	public function matches_source( string $relative, array $record ): bool {
		clearstatcache( true, WP_CONTENT_DIR . '/' . $relative );
		$stat = @stat( WP_CONTENT_DIR . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions -- One stat; a missing file is "changed".
		return is_array( $stat ) && $stat['size'] === (int) $record['size'] && $stat['mtime'] === (int) $record['mtime'];
	}

	/**
	 * Removes one stylesheet copy and its record.
	 *
	 * @param string $relative Path of the original from wp-content.
	 */
	public function delete_copy( string $relative ): void {
		$this->filesystem()->delete( Lifecycle::folder() . '/' . self::FILES . '/' . md5( $relative ), true );
		$map = $this->map();
		unset( $map[ self::FILES ][ $relative ] );
		if ( array() === ( $map[ self::FILES ] ?? null ) ) {
			unset( $map[ self::FILES ] );
		}
		update_option( self::OPTION, $map, true );
	}

	/**
	 * Removes one family folder and its map entry.
	 *
	 * @param string $hash GoogleUrl::hash().
	 */
	public function delete_family( string $hash ): void {
		if ( 1 === preg_match( '/^[0-9a-f]{32}$/', $hash ) ) {
			$this->filesystem()->delete( Lifecycle::folder() . '/' . $hash, true );
		}
		$map = $this->map();
		unset( $map[ $hash ] );
		update_option( self::OPTION, $map, true );
	}

	/**
	 * Empties the font folder, keeping the root index.php, and the map (SPEC F7).
	 */
	public function delete_all(): void {
		$root = Lifecycle::folder();
		$list = is_dir( $root ) ? scandir( $root ) : false;
		foreach ( false === $list ? array() : $list as $entry ) {
			if ( in_array( $entry, array( '.', '..', 'index.php' ), true ) ) {
				continue;
			}
			$this->filesystem()->delete( $root . '/' . $entry, true );
		}
		update_option( self::OPTION, array(), true );
	}

	/**
	 * Bytes of every stored file.
	 */
	public function total_bytes(): int {
		$root = Lifecycle::folder();
		if ( ! is_dir( $root ) ) {
			return 0;
		}
		$total = 0;
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			$total += $item->getSize();
		}
		return $total;
	}

	/**
	 * A stored family's style.css text, or null.
	 *
	 * @param string $hash GoogleUrl::hash().
	 */
	public function css( string $hash ): ?string {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $hash ) ) {
			return null;
		}
		$file = Lifecycle::folder() . '/' . $hash . '/style.css';
		$text = is_file( $file ) ? $this->filesystem()->get_contents( $file ) : false;
		return is_string( $text ) ? $text : null;
	}

	/**
	 * Size of the autoloaded map as JSON.
	 */
	public function map_bytes(): int {
		return strlen( (string) wp_json_encode( $this->map() ) );
	}

	/**
	 * Bytes the map and the settings take as stored, which load on every request.
	 *
	 * SPEC §10 keeps this within AUTOLOAD_BUDGET with 10 families stored.
	 */
	public function autoload_bytes(): int {
		return $this->stored_size( self::OPTION ) + $this->stored_size( Preload::OPTION );
	}

	/**
	 * An option's stored size, as update_option() writes it. Zero when the option is absent.
	 *
	 * @param string $name Option name.
	 */
	private function stored_size( string $name ): int {
		$value = get_option( $name, null );
		return null === $value ? 0 : strlen( maybe_serialize( $value ) );
	}

	/**
	 * The URL of a family's stylesheet, built from the current uploads URL so a CDN rewrite is followed (SPEC §12).
	 *
	 * @param string $hash GoogleUrl::hash().
	 */
	public function stylesheet_url( string $hash ): string {
		$uploads = wp_upload_dir();
		$url     = $uploads['baseurl'] . '/' . Lifecycle::FOLDER_NAME . '/' . $hash . '/style.css';
		$entry   = $this->get( $hash );
		return $entry ? $url . '?ver=' . $entry['ver'] : $url;
	}

	/**
	 * Writes every file of a family into a fresh folder.
	 *
	 * @param string               $dir    The temp folder.
	 * @param string               $css    style.css.
	 * @param array<string,string> $files  Local file name => bytes.
	 * @param string               $source source.txt.
	 */
	private function write_all( string $dir, string $css, array $files, string $source ): bool {
		$fs  = $this->filesystem();
		$all = array(
			'style.css'  => $css,
			'index.php'  => self::SILENCE,
			'source.txt' => $source,
		);
		foreach ( $files as $name => $bytes ) {
			// Plain file names only, so nothing lands outside the folder.
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]+\.woff2$/', (string) $name ) ) {
				return false;
			}
			$all[ $name ] = $bytes;
		}
		foreach ( $all as $name => $bytes ) {
			if ( ! $fs->put_contents( $dir . '/' . $name, (string) $bytes ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Moves the finished folder into place, keeping the old one until the move succeeds.
	 *
	 * @param string $tmp  Finished temp folder.
	 * @param string $dest The family folder.
	 */
	private function swap( string $tmp, string $dest ): bool {
		if ( ! is_dir( $dest ) ) {
			return rename( $tmp, $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic, inside our own folder.
		}
		$old = $dest . '.old-' . wp_generate_password( 8, false );
		if ( ! rename( $dest, $old ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- As above.
			return false;
		}
		if ( ! rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- As above.
			rename( $old, $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Put the old family back.
			return false;
		}
		$this->filesystem()->delete( $old, true );
		return true;
	}

	/**
	 * The stored map, always an array.
	 *
	 * Its LOADER key holds a string, read only through autoloaded_map().
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function map(): array {
		$map = get_option( self::OPTION, array() );
		return is_array( $map ) ? $map : array();
	}

	/**
	 * WP_Filesystem_Direct, which needs no credentials.
	 */
	private function filesystem(): WP_Filesystem_Direct {
		if ( null === $this->fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			// Core defines these in WP_Filesystem(), which we don't call.
			if ( ! defined( 'FS_CHMOD_FILE' ) ) {
				define( 'FS_CHMOD_FILE', 0644 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's own constant.
			}
			if ( ! defined( 'FS_CHMOD_DIR' ) ) {
				define( 'FS_CHMOD_DIR', 0755 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's own constant.
			}
			$this->fs = new WP_Filesystem_Direct( null );
		}
		return $this->fs;
	}
}
