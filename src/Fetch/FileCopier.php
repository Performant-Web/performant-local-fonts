<?php
/**
 * A rewritten copy of a local stylesheet file that @imports a Google font (SPEC F9, §9 component 17).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Fetch;

use Performant\LocalFonts\Detect\CssScanner;
use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Scan\StaticSources;
use Performant\LocalFonts\Store\FontStore;
use WP_Error;

/**
 * Reads the original file and never writes to it (SPEC §6 rule 4). The copy points at the stored families.
 */
class FileCopier {

	const MAX_BYTES  = 1048576;
	const MAX_COPIES = 1;

	/**
	 * Checks a style's file: under wp-content, readable, small enough. Lists its Google @imports.
	 *
	 * @param string $src The style's src.
	 * @return array{relative: string, path: string, size: int, mtime: int, imports: string[]}|WP_Error
	 */
	public static function check( string $src ) {
		return ( new self() )->inspect( $src );
	}

	/**
	 * The instance form of check(), so a test can replace how the file is read. Callers use check().
	 *
	 * @param string $src The style's src.
	 * @return array{relative: string, path: string, size: int, mtime: int, imports: string[]}|WP_Error
	 */
	public function inspect( string $src ) {
		$relative = StaticSources::content_css_path( $src );
		$file     = null === $relative ? false : realpath( WP_CONTENT_DIR . '/' . $relative );
		$content  = realpath( WP_CONTENT_DIR );
		if ( null === $relative || false === $content ) {
			return new WP_Error( 'perffonts_copy_outside', 'Outside wp-content: not copied' );
		}
		if ( false === $file ) {
			return str_contains( $relative, '..' )
				? new WP_Error( 'perffonts_copy_outside', 'Outside wp-content: not copied' )
				: new WP_Error( 'perffonts_copy_unreadable', "Can't read the file: not copied" );
		}
		if ( ! str_starts_with( $file, $content . DIRECTORY_SEPARATOR ) ) {
			return new WP_Error( 'perffonts_copy_outside', 'Outside wp-content: not copied' );
		}
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return new WP_Error( 'perffonts_copy_unreadable', "Can't read the file: not copied" );
		}
		$size  = (int) filesize( $file );
		$mtime = (int) filemtime( $file );
		if ( $size > self::MAX_BYTES ) {
			return new WP_Error( 'perffonts_copy_too_large', 'Larger than 1 MB: not copied' );
		}
		$css = $this->read_source( $file );
		if ( false === $css ) {
			return new WP_Error( 'perffonts_copy_unreadable', "Can't read the file: not copied" );
		}
		$imports = array();
		foreach ( CssScanner::scan( $css ) as $find ) {
			if ( 'import' === $find['type'] ) {
				$imports[] = $find['url'];
			}
		}
		return array(
			'relative' => $relative,
			'path'     => $file,
			'size'     => $size,
			'mtime'    => $mtime,
			'imports'  => array_values( array_unique( $imports ) ),
		);
	}

	/**
	 * Reads the original file's text. Separate so a test can make a file unreadable without chmod (root reads anything).
	 *
	 * @param string $path The file's real path.
	 * @return string|false
	 */
	protected function read_source( string $path ) {
		return file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, read only.
	}

	/**
	 * Stores the rewritten copy once every Google family it imports is stored.
	 *
	 * @param array<string,mixed> $checked What check() returned.
	 * @param FontStore           $store   The font store.
	 * @return true|WP_Error
	 */
	public static function copy( array $checked, FontStore $store ) {
		$relative = (string) $checked['relative'];
		$local    = array();
		foreach ( (array) $checked['imports'] as $url ) {
			$entry = $store->get( GoogleUrl::hash( (string) $url ) );
			if ( null === $entry || 'file' === ( $entry['kind'] ?? '' ) ) {
				$store->delete_copy( $relative );
				return new WP_Error( 'perffonts_copy_family_failed', 'A font in this file could not be fetched: not copied' );
			}
			$local[ GoogleUrl::hash( (string) $url ) ] = (string) $entry['ver'];
		}
		if ( ! isset( $store->copies()[ $relative ] ) && count( $store->copies() ) >= self::MAX_COPIES ) {
			return new WP_Error( 'perffonts_copy_limit', 'Only 1 stylesheet file is copied: not copied' );
		}

		$path  = (string) $checked['path'];
		$size  = (int) filesize( $path );
		$mtime = (int) filemtime( $path );
		$css   = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, read only.
		if ( false === $css ) {
			return new WP_Error( 'perffonts_copy_unreadable', "Can't read the file: not copied" );
		}
		$rewritten = self::rewrite( $css, content_url( '/' . $relative ), $local );
		if ( ! $store->put_copy( $relative, $rewritten, $size, $mtime, array_keys( $local ) ) ) {
			return new WP_Error( 'perffonts_copy_unwritable', "Can't write the copy: not copied" );
		}
		return true;
	}

	/**
	 * Points Google @imports at the stored families and makes other relative URLs absolute. Comments are kept.
	 *
	 * @param string               $css        The original text.
	 * @param string               $source_url The original file's URL.
	 * @param array<string,string> $local      GoogleUrl::hash() => ?ver= of each stored family.
	 */
	public static function rewrite( string $css, string $source_url, array $local ): string {
		$parts = preg_split( '#(/\*.*?\*/)#s', $css, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts = false === $parts ? array( $css ) : $parts;
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i % 2 ) { // Odd parts are the comments.
				$parts[ $i ] = (string) preg_replace_callback(
					'#@import\s+(?:url\([^)]*\)|"[^"]*"|\'[^\']*\')|url\([^)]*\)#i',
					static fn( array $m ): string => self::token( $m[0], $source_url, $local ),
					$part
				);
			}
		}
		return implode( '', $parts );
	}

	/**
	 * One @import or url() token, rewritten or as it was.
	 *
	 * @param string               $token      The matched text.
	 * @param string               $source_url The original file's URL.
	 * @param array<string,string> $local      Stored families.
	 */
	private static function token( string $token, string $source_url, array $local ): string {
		$is_import = 0 === stripos( $token, '@import' );
		$inner     = $is_import ? (string) preg_replace( '#^@import\s+#i', '', $token ) : $token;
		$url       = trim( (string) preg_replace( '#^url\(\s*|\s*\)$#i', '', $inner ), '"\' ' );
		$normal    = $is_import ? GoogleUrl::normalise( $url ) : null;
		if ( null !== $normal ) {
			$hash = GoogleUrl::hash( $normal );
			return isset( $local[ $hash ] ) ? '@import url("../../' . $hash . '/style.css?ver=' . $local[ $hash ] . '")' : $token;
		}
		if ( '' === $url || 1 === preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//|/|\#)#i', $url ) ) {
			return $token;
		}
		$at = (int) strpos( $token, $url );
		return substr_replace( $token, self::absolute( $url, $source_url ), $at, strlen( $url ) );
	}

	/**
	 * A relative URL resolved against the original file's directory, `..` segments folded.
	 *
	 * @param string $url        The relative URL, maybe with a query or fragment.
	 * @param string $source_url The original file's URL.
	 */
	private static function absolute( string $url, string $source_url ): string {
		$base   = (array) wp_parse_url( $source_url );
		$suffix = '';
		if ( 1 === preg_match( '#^([^?\#]*)([?\#].*)$#s', $url, $m ) ) {
			list( , $url, $suffix ) = $m;
		}
		$dirs = explode( '/', trim( dirname( (string) ( $base['path'] ?? '/' ) ), '/' ) );
		foreach ( explode( '/', $url ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $dirs );
			} elseif ( '.' !== $segment ) {
				$dirs[] = $segment;
			}
		}
		$origin = ( $base['scheme'] ?? 'https' ) . '://' . ( $base['host'] ?? '' ) . ( isset( $base['port'] ) ? ':' . $base['port'] : '' );
		return $origin . '/' . ltrim( implode( '/', $dirs ), '/' ) . $suffix;
	}
}
