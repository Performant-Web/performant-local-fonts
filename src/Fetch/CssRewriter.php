<?php
/**
 * Reads Google's CSS into font faces and rewrites it to local file URLs (SPEC F3, F4, §9 component 9).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Fetch;

use InvalidArgumentException;

/**
 * Pure string work: no request and no file write. The Fetcher supplies the local URLs once the files are stored.
 */
final class CssRewriter {

	// Group 1 is the "/* latin */" comment Google prints before a block (the subset); group 2 is the body.
	private const FACE = '#(?:/\*\s*([^*]*?)\s*\*/\s*)?@font-face\s*\{([^{}]*)\}#i';

	// The same block split in three, so the body can be replaced and the rest kept as it was.
	private const FACE_PARTS = '#((?:/\*[^*]*?\*/\s*)?@font-face\s*\{)([^{}]*)(\})#i';

	private const DECLARATION  = '#([a-z-]+)\s*:\s*([^;]*)#i';
	private const SRC          = '#(\bsrc\s*:)([^;]*)#i';
	private const URL          = '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)#i';
	private const FONT_DISPLAY = '#\s*font-display\s*:[^;]*;?#i';
	private const DISPLAYS     = array( 'auto', 'block', 'swap', 'fallback', 'optional' );

	/**
	 * Every @font-face block that has a source file, in source order.
	 *
	 * @param string $css Google's stylesheet text.
	 *
	 * @return array<int, array{family: string, weight: string, style: string, unicode_range: ?string, subset: ?string, url: string}>
	 */
	public static function faces( string $css ): array {
		$faces = array();
		foreach ( self::blocks( $css ) as $block ) {
			$declarations = self::declarations( $block['body'] );
			$urls         = self::src_urls( $declarations['src'] ?? '' );
			if ( array() === $urls ) {
				continue;
			}
			$faces[] = array(
				'family'        => trim( $declarations['font-family'] ?? '', " '\"" ),
				'weight'        => $declarations['font-weight'] ?? '400',
				'style'         => $declarations['font-style'] ?? 'normal',
				'unicode_range' => $declarations['unicode-range'] ?? null,
				'subset'        => $block['subset'],
				'url'           => $urls[0],
			);
		}
		return $faces;
	}

	/**
	 * Every distinct font file URL named in a src declaration, in source order.
	 *
	 * @param string $css Google's stylesheet text.
	 *
	 * @return string[]
	 */
	public static function file_urls( string $css ): array {
		$urls = array();
		foreach ( self::blocks( $css ) as $block ) {
			foreach ( self::src_urls( self::declarations( $block['body'] )['src'] ?? '' ) as $url ) {
				if ( ! in_array( $url, $urls, true ) ) {
					$urls[] = $url;
				}
			}
		}
		return $urls;
	}

	/**
	 * Points every src URL at its local copy and sets font-display on every block.
	 *
	 * @param string                $css        Google's stylesheet text.
	 * @param array<string, string> $local_urls Google file URL => local URL.
	 * @param string|null           $display    font-display value, or null for swap.
	 *
	 * @throws InvalidArgumentException When a src URL has no local copy, or the display value is not a CSS keyword.
	 */
	public static function rewrite( string $css, array $local_urls, ?string $display ): string {
		$display = $display ?? 'swap';
		if ( ! in_array( $display, self::DISPLAYS, true ) ) {
			throw new InvalidArgumentException( 'font-display is not a CSS keyword.' );
		}
		return (string) preg_replace_callback(
			self::FACE_PARTS,
			static fn( array $block ): string => $block[1] . self::rewrite_body( $block[2], $local_urls, $display ) . $block[3],
			$css
		);
	}

	/**
	 * Each @font-face block with its subset comment (or null) and body, in source order.
	 *
	 * @param string $css Stylesheet text.
	 *
	 * @return array<int, array{subset: ?string, body: string}>
	 */
	private static function blocks( string $css ): array {
		$blocks = array();
		preg_match_all( self::FACE, $css, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$subset   = $match[1];
			$blocks[] = array(
				'subset' => '' === $subset ? null : $subset,
				'body'   => $match[2],
			);
		}
		return $blocks;
	}

	/**
	 * Property => value for one block body. Keys are lower case; values are trimmed.
	 *
	 * @param string $body Text between the braces of one @font-face block.
	 *
	 * @return array<string, string>
	 */
	private static function declarations( string $body ): array {
		$declarations = array();
		preg_match_all( self::DECLARATION, $body, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$declarations[ strtolower( $match[1] ) ] = trim( $match[2] );
		}
		return $declarations;
	}

	/**
	 * The url(...) values in a src declaration, in order.
	 *
	 * @param string $src The value of a src declaration.
	 *
	 * @return string[]
	 */
	private static function src_urls( string $src ): array {
		$urls = array();
		preg_match_all( self::URL, $src, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$url = self::first_group( $match );
			if ( null !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Replaces each src URL with its local copy, then sets font-display.
	 *
	 * @param string                $body       Text between the braces of one @font-face block.
	 * @param array<string, string> $local_urls Google file URL => local URL.
	 * @param string                $display    A valid font-display keyword.
	 *
	 * @throws InvalidArgumentException When a src URL has no local copy.
	 */
	private static function rewrite_body( string $body, array $local_urls, string $display ): string {
		$body = (string) preg_replace_callback(
			self::SRC,
			static fn( array $src ): string => $src[1] . (string) preg_replace_callback(
				self::URL,
				static function ( array $url ) use ( $local_urls ): string {
					$google = self::first_group( $url ) ?? '';
					if ( ! isset( $local_urls[ $google ] ) ) {
						throw new InvalidArgumentException( 'A src URL has no local copy.' );
					}
					return 'url("' . $local_urls[ $google ] . '")';
				},
				$src[2]
			),
			$body
		);
		// One font-display per block: drop any existing ones, then add the chosen value at the end.
		$body = (string) preg_replace( self::FONT_DISPLAY, '', $body );
		return rtrim( $body, " \t\r\n;" ) . ";\n  font-display: {$display};\n";
	}

	/**
	 * The first capture group that matched in a url(...) match, or null when none did.
	 *
	 * @param array<int, string> $found One match from preg_match_all with PREG_SET_ORDER.
	 */
	private static function first_group( array $found ): ?string {
		foreach ( array_slice( $found, 1 ) as $group ) {
			if ( '' !== trim( $group ) ) {
				return trim( $group );
			}
		}
		return null;
	}
}
