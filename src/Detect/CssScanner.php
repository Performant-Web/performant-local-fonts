<?php
/**
 * Finds Google font @import and @font-face sources in a CSS string (SPEC F2, §9 component 4).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Detect;

/**
 * Pure string work: no request and no file read. Callers pass the CSS; GoogleUrl says what counts.
 */
final class CssScanner {

	// SPEC §10: CSS over 256 KB is not scanned, so a hostile or huge stylesheet cannot cost a request.
	private const MAX_BYTES = 262144;

	// Groups 1-3 are url(...) in double quotes, single quotes or bare; 4-5 are the bare string form.
	private const IMPORT      = '#@import\s+(?:url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)|"([^"]*)"|\'([^\']*)\')#i';
	private const FONT_FACE   = '#@font-face\s*\{([^{}]*)\}#i';
	private const URL_IN_BODY = '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)#i';
	private const FAMILY      = '#font-family\s*:\s*["\']?([^"\';}]+)#i';

	/**
	 * Every Google font @import and @font-face source, in source order.
	 *
	 * @param string $css A stylesheet's text, from inline CSS or a file the caller read.
	 *
	 * @return array<int, array{type: string, url: string, family: ?string, offset: int}>
	 */
	public static function scan( string $css ): array {
		if ( strlen( $css ) > self::MAX_BYTES ) {
			return array();
		}
		$css   = self::blank_comments( $css );
		$finds = array_merge( self::imports( $css ), self::font_faces( $css ) );
		usort( $finds, static fn( array $a, array $b ): int => $a['offset'] <=> $b['offset'] );

		return $finds;
	}

	/**
	 * Replaces each comment with spaces of the same length, so offsets still point into the original text.
	 *
	 * @param string $css Stylesheet text.
	 */
	private static function blank_comments( string $css ): string {
		return (string) preg_replace_callback(
			'#/\*.*?\*/#s',
			static fn( array $comment ): string => str_repeat( ' ', strlen( $comment[0] ) ),
			$css
		);
	}

	/**
	 * Google CSS @import rules. The URL is stored normalised, so the font map keys on one form.
	 *
	 * @param string $css Comment-free stylesheet text.
	 *
	 * @return array<int, array{type: string, url: string, family: ?string, offset: int}>
	 */
	private static function imports( string $css ): array {
		$finds = array();
		preg_match_all( self::IMPORT, $css, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			$normalised = GoogleUrl::normalise( self::first_group( array_slice( $match, 1 ) ) ?? '' );
			if ( null !== $normalised ) {
				$finds[] = array(
					'type'   => 'import',
					'url'    => $normalised,
					'family' => null,
					'offset' => $match[0][1],
				);
			}
		}
		return $finds;
	}

	/**
	 * Google @font-face blocks. A block with no font-family still counts, with family null.
	 *
	 * @param string $css Comment-free stylesheet text.
	 *
	 * @return array<int, array{type: string, url: string, family: ?string, offset: int}>
	 */
	private static function font_faces( string $css ): array {
		$finds = array();
		preg_match_all( self::FONT_FACE, $css, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $matches as $match ) {
			$body = $match[1][0];
			$file = self::google_file( $body );
			if ( null !== $file ) {
				$finds[] = array(
					'type'   => 'font-face',
					'url'    => $file,
					'family' => self::font_family( $body ),
					'offset' => $match[0][1],
				);
			}
		}
		return $finds;
	}

	/**
	 * The first url(...) in a @font-face body that points at a Google font file, or null.
	 *
	 * @param string $body Text between the braces of one @font-face block.
	 */
	private static function google_file( string $body ): ?string {
		preg_match_all( self::URL_IN_BODY, $body, $sources, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $sources as $source ) {
			$url = self::first_group( array_slice( $source, 1 ) );
			if ( null !== $url && GoogleUrl::is_file( $url ) ) {
				return $url;
			}
		}
		return null;
	}

	/**
	 * The font-family of a @font-face body, without quotes, or null when there is none.
	 *
	 * @param string $body Text between the braces of one @font-face block.
	 */
	private static function font_family( string $body ): ?string {
		if ( 1 !== preg_match( self::FAMILY, $body, $match ) ) {
			return null;
		}
		$name = trim( $match[1] );
		return '' === $name ? null : $name;
	}

	/**
	 * The text of the first capture group that matched, trimmed, or null when none did.
	 *
	 * @param array<int, array{0: string, 1: int}> $groups Groups from preg_match_all with PREG_OFFSET_CAPTURE.
	 */
	private static function first_group( array $groups ): ?string {
		foreach ( $groups as $group ) {
			$text = trim( $group[0] );
			if ( '' !== $text ) {
				return $text;
			}
		}
		return null;
	}
}
