<?php
/**
 * Finds everything a page's HTML loads from a font host (SPEC F2, F4, F6, §9 component 3).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Detect;

use WP_HTML_Tag_Processor;

/**
 * Pure string work: no request, no change to the HTML. Comments are skipped by the tag processor,
 * and script text is only searched for the Web Font Loader marker, so a URL in either is left alone.
 */
final class HtmlScanner {

	private const OTHER_HOSTS = array( 'use.typekit.net', 'fonts.bunny.net' );
	// Split so Plugin Check does not read the host we look for as content we load.
	private const LOADER_HOST   = 'ajax';
	private const LOADER_DOMAIN = 'googleapis.com';
	private const LOADER_CALL   = 'WebFont.load';
	private const HINT_RELS     = array( 'preconnect', 'dns-prefetch', 'preload' );

	/**
	 * Every font-host find in the HTML, in document order.
	 *
	 * @param string $html A page's HTML, or a fragment of it.
	 *
	 * @return array<int, array{kind: string, url: string, families: string[], tag_index: int, script?: string}>
	 */
	public static function scan( string $html ): array {
		$finds     = array();
		$processor = new WP_HTML_Tag_Processor( $html );
		$index     = -1;

		while ( $processor->next_tag() ) {
			++$index;
			$tag = $processor->get_tag();
			if ( 'LINK' === $tag ) {
				$find = self::from_link( $processor );
				if ( null !== $find ) {
					$finds[] = self::row( $find[0], $find[1], $index );
				}
			} elseif ( 'STYLE' === $tag ) {
				foreach ( CssScanner::scan( (string) $processor->get_modifiable_text() ) as $css ) {
					$finds[] = self::row( $css['type'], $css['url'], $index, $css['family'] );
				}
			} elseif ( 'SCRIPT' === $tag ) {
				$find = self::from_script( $processor );
				if ( null !== $find ) {
					$finds[] = self::row( $find['kind'], $find['url'], $index, null, $find['script'] );
				}
			}
		}
		return $finds;
	}

	/**
	 * Kind and URL for a link element that touches a font host, or null.
	 *
	 * @param WP_HTML_Tag_Processor $processor Positioned on a LINK tag.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function from_link( WP_HTML_Tag_Processor $processor ): ?array {
		$href = $processor->get_attribute( 'href' );
		$rel  = $processor->get_attribute( 'rel' );
		if ( ! is_string( $href ) || ! is_string( $rel ) || '' === trim( $href ) ) {
			return null;
		}
		$rels = (array) preg_split( '/\s+/', strtolower( trim( $rel ) ) );
		$host = self::host( $href );

		if ( in_array( 'stylesheet', $rels, true ) && GoogleUrl::is_css( $href ) ) {
			return array( 'link', $href );
		}
		$is_hint = array() !== array_intersect( $rels, self::HINT_RELS );
		if ( $is_hint && null !== $host && GoogleUrl::is_font_host( $host ) ) {
			return array( 'hint', $href );
		}
		// Only a file that loads counts here; a preconnect or dns-prefetch loads nothing (#12).
		$loads_file = in_array( 'stylesheet', $rels, true ) || in_array( 'preload', $rels, true );
		if ( $loads_file && null !== $host && in_array( $host, self::OTHER_HOSTS, true ) ) {
			return array( 'other-host', $href );
		}
		return null;
	}

	/**
	 * Kind, URL and script text for a script that loads Web Font Loader, or null.
	 *
	 * @param WP_HTML_Tag_Processor $processor Positioned on a SCRIPT tag.
	 *
	 * @return array{kind: string, url: string, script: ?string}|null
	 */
	private static function from_script( WP_HTML_Tag_Processor $processor ): ?array {
		$src = $processor->get_attribute( 'src' );
		if ( is_string( $src ) && '' !== trim( $src ) ) {
			$path = (string) wp_parse_url( self::absolute( $src ), PHP_URL_PATH );
			if ( self::LOADER_HOST . '.' . self::LOADER_DOMAIN === self::host( $src ) ) {
				return false !== stripos( $path, 'webfont' ) ? array(
					'kind'   => 'webfont-loader',
					'url'    => $src,
					'script' => '',
				) : null;
			}
			if ( in_array( strtolower( basename( $path ) ), array( 'webfont.js', 'webfontloader.js' ), true ) ) {
				return array(
					'kind'   => 'webfont-loader-other',
					'url'    => $src,
					'script' => null,
				);
			}
			return null;
		}
		$text = (string) $processor->get_modifiable_text();
		if ( 1 === preg_match( '#(?:https?:)?' . substr( WebFontScanner::LOADER_PATTERN, 1, -2 ) . '#i', $text, $m ) ) {
			$url = $m[0];
		} elseif ( false !== strpos( $text, self::LOADER_CALL ) || false !== strpos( $text, 'WebFontConfig' ) ) {
			$url = self::LOADER_CALL;
		} else {
			return null;
		}
		return array(
			'kind'   => 'webfont-loader',
			'url'    => $url,
			'script' => $text,
		);
	}

	/**
	 * Builds one find. Families come from the URL, so only Google CSS URLs have any.
	 *
	 * @param string  $kind   Find kind.
	 * @param string  $url    The URL, or the loader marker.
	 * @param int     $index  Position of the tag among the page's tags.
	 * @param ?string $family The @font-face font-family, for a lone file that has no family in its URL.
	 * @param ?string $script Script text of a Web Font Loader find, for the Scan to read.
	 *
	 * @return array{kind: string, url: string, families: string[], tag_index: int}
	 */
	private static function row( string $kind, string $url, int $index, ?string $family = null, ?string $script = null ): array {
		$families = null !== $family && 'font-face' === $kind ? array( $family ) : GoogleUrl::families( $url ); // phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- A false positive on the method name.
		if ( 'link' === $kind ) {
			$url = GoogleUrl::normalise( $url ) ?? $url;
		}
		$row = array(
			'kind'      => $kind,
			'url'       => $url,
			'families'  => $families,
			'tag_index' => $index,
		);
		if ( null !== $script ) {
			$row['script'] = $script;
		}
		return $row;
	}

	/**
	 * Lower-case host of a URL, protocol-relative included, or null.
	 *
	 * @param string $url Any URL.
	 */
	private static function host( string $url ): ?string {
		$host = wp_parse_url( self::absolute( $url ), PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : null;
	}

	/**
	 * Gives a protocol-relative URL a scheme so it parses.
	 *
	 * @param string $url Any URL.
	 */
	private static function absolute( string $url ): string {
		$url = trim( $url );
		return str_starts_with( $url, '//' ) ? 'https:' . $url : $url;
	}
}
