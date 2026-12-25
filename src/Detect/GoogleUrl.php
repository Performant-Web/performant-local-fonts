<?php
/**
 * Recognises and normalises Google font CSS and file URLs (SPEC F2).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Detect;

/**
 * Pure URL handling: no WordPress state and no request. Scanners find the URLs; this class reads them.
 */
final class GoogleUrl {

	private const CSS_HOST  = 'fonts.googleapis.com';
	private const FILE_HOST = 'fonts.gstatic.com';
	private const CSS_PATHS = array( '/css', '/css2' );
	private const DISPLAYS  = array( 'auto', 'block', 'swap', 'fallback', 'optional' );

	/**
	 * Whether the URL is a Google Fonts stylesheet request (css or css2 on the CSS host).
	 *
	 * @param string $url Any URL, possibly protocol-relative or HTML-escaped.
	 */
	public static function is_css( string $url ): bool {
		return null !== self::css_parts( $url );
	}

	/**
	 * Whether the URL points at a font file on the file host.
	 *
	 * @param string $url Any URL.
	 */
	public static function is_file( string $url ): bool {
		$parts = self::parts( $url );
		return null !== $parts && self::FILE_HOST === $parts['host'];
	}

	/**
	 * Whether a host is one of the two Google font hosts. Matching is exact, so subdomains do not count.
	 *
	 * @param string $host Host name, any case.
	 */
	public static function is_font_host( string $host ): bool {
		$host = strtolower( $host );
		return self::CSS_HOST === $host || self::FILE_HOST === $host;
	}

	/**
	 * The canonical form of a Google CSS URL, or null for anything else. The font map keys on its hash.
	 *
	 * @param string $url Any URL.
	 */
	public static function normalise( string $url ): ?string {
		$parts = self::css_parts( $url );
		if ( null === $parts ) {
			return null;
		}
		$segments = self::segments( $parts['query'] );
		// Stable sort: parameters order by name, while repeated family= keep the order they came in.
		usort( $segments, static fn( string $a, string $b ): int => strcmp( self::name( $a ), self::name( $b ) ) );

		$query = $segments ? '?' . implode( '&', $segments ) : '';
		return 'https://' . $parts['host'] . $parts['path'] . $query;
	}

	/**
	 * The md5 of the normalised URL, used as the key in the font map.
	 *
	 * @param string $url Any URL.
	 */
	public static function hash( string $url ): string {
		return md5( self::normalise( $url ) ?? $url );
	}

	/**
	 * Family names in the order the URL asks for them. The axis suffix (":wght@400") is dropped.
	 *
	 * @param string $url Any URL.
	 * @return string[]
	 */
	public static function families( string $url ): array {
		$names = array();
		foreach ( self::values( $url, 'family' ) as $value ) {
			// Decoded before splitting: the separator may arrive as %7C.
			foreach ( explode( '|', $value ) as $family ) {
				$name = trim( explode( ':', $family, 2 )[0] );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
		}
		return $names;
	}

	/**
	 * The display parameter when it is a value Google accepts, else null.
	 *
	 * @param string $url Any URL.
	 */
	public static function display( string $url ): ?string {
		$value = self::values( $url, 'display' )[0] ?? null;
		return in_array( $value, self::DISPLAYS, true ) ? $value : null;
	}

	/**
	 * The parts of a Google CSS URL, or null when it is not one.
	 *
	 * @param string $url Any URL.
	 *
	 * @return array{host: string, path: string, query: string}|null
	 */
	private static function css_parts( string $url ): ?array {
		$parts = self::parts( $url );
		if ( null === $parts || self::CSS_HOST !== $parts['host'] || ! in_array( $parts['path'], self::CSS_PATHS, true ) ) {
			return null;
		}
		return $parts;
	}

	/**
	 * Splits a URL into host, path and raw query, after undoing HTML escaping and adding a scheme.
	 *
	 * @param string $url Any URL.
	 *
	 * @return array{host: string, path: string, query: string}|null
	 */
	private static function parts( string $url ): ?array {
		$url = str_replace( array( '&amp;', '&#038;' ), '&', trim( $url ) );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$url   = (string) preg_replace( '#^http://#i', 'https://', $url );
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure URL parsing, no request.

		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return null;
		}
		return array(
			'host'  => strtolower( $parts['host'] ),
			'path'  => $parts['path'] ?? '',
			'query' => $parts['query'] ?? '',
		);
	}

	/**
	 * Raw "name=value" pairs of a query string, without empty ones.
	 *
	 * @param string $query Raw query string, without the leading "?".
	 *
	 * @return string[]
	 */
	private static function segments( string $query ): array {
		return array_values( array_filter( explode( '&', $query ), static fn( string $segment ): bool => '' !== $segment ) );
	}

	/**
	 * The parameter name of a raw "name=value" pair.
	 *
	 * @param string $segment Raw "name=value" pair.
	 */
	private static function name( string $segment ): string {
		return explode( '=', $segment, 2 )[0];
	}

	/**
	 * Decoded values of every occurrence of a parameter, in URL order.
	 *
	 * @param string $url Any URL.
	 * @param string $key Parameter name.
	 *
	 * @return string[]
	 */
	private static function values( string $url, string $key ): array {
		$parts = self::css_parts( $url );
		if ( null === $parts ) {
			return array();
		}
		$values = array();
		foreach ( self::segments( $parts['query'] ) as $segment ) {
			$pair = explode( '=', $segment, 2 );
			if ( urldecode( $pair[0] ) === $key ) {
				$values[] = urldecode( $pair[1] ?? '' );
			}
		}
		return $values;
	}
}
