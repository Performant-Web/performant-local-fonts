<?php
/**
 * Finds theme.json font faces whose src is a Google font URL (SPEC F2, §9 component 5).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Detect;

use WP_Theme_JSON_Resolver;

/**
 * Reads theme data only: no request and no page load. Runs inside a Scan.
 *
 * WordPress's Font Library installs point at files under uploads, not at Google, so they are not found here.
 * Seen on WordPress 7.2: a Font Library install is stored as wp_font_family and wp_font_face posts,
 * and get_user_data() does not return it.
 */
final class ThemeJsonScanner {

	/** The origin keys of theme.json v2 font families. */
	private const ORIGIN_KEYS = array( 'theme', 'custom' );

	/**
	 * Every Google font face in the given theme.json data, in document order.
	 *
	 * @param array<string, mixed> $theme_json Raw theme.json data: settings.typography.fontFamilies, flat or keyed by origin.
	 * @param string               $origin     Where the data came from: 'theme' or 'user'.
	 *
	 * @return array<int, array{family: string, slug: string, src: string, origin: string}>
	 */
	public static function scan( array $theme_json, string $origin = 'theme' ): array {
		$font_families = $theme_json['settings']['typography']['fontFamilies'] ?? array();
		if ( ! is_array( $font_families ) ) {
			return array();
		}

		$rows = array();
		foreach ( self::origin_lists( $font_families ) as $list ) {
			foreach ( $list as $family ) {
				if ( is_array( $family ) ) {
					array_push( $rows, ...self::face_rows( $family, $origin ) );
				}
			}
		}
		return $rows;
	}

	/**
	 * Google font faces in the theme's data, then in the user's global styles. Each row is tagged with its origin.
	 *
	 * @return array<int, array{family: string, slug: string, src: string, origin: string}>
	 */
	public static function scan_site(): array {
		$theme = WP_Theme_JSON_Resolver::get_theme_data()->get_raw_data();
		$user  = WP_Theme_JSON_Resolver::get_user_data()->get_raw_data();

		return array_merge( self::scan( $theme, 'theme' ), self::scan( $user, 'user' ) );
	}

	/**
	 * The lists of font families to read: one per origin key when keyed, otherwise the flat list itself.
	 *
	 * @param array<mixed> $font_families The fontFamilies value.
	 *
	 * @return array<int, array<mixed>>
	 */
	private static function origin_lists( array $font_families ): array {
		if ( ! array_key_exists( 'theme', $font_families ) && ! array_key_exists( 'custom', $font_families ) ) {
			return array( $font_families );
		}
		$lists = array();
		foreach ( self::ORIGIN_KEYS as $key ) {
			if ( is_array( $font_families[ $key ] ?? null ) ) {
				$lists[] = $font_families[ $key ];
			}
		}
		return $lists;
	}

	/**
	 * The Google font faces of one font family entry, one row per face.
	 *
	 * @param array<string, mixed> $family A font family entry, with fontFamily, slug and fontFace.
	 * @param string               $origin 'theme' or 'user'.
	 *
	 * @return array<int, array{family: string, slug: string, src: string, origin: string}>
	 */
	private static function face_rows( array $family, string $origin ): array {
		$rows = array();
		foreach ( (array) ( $family['fontFace'] ?? array() ) as $face ) {
			$src = is_array( $face ) ? self::google_src( $face['src'] ?? '' ) : null;
			if ( null === $src ) {
				continue;
			}
			$rows[] = array(
				'family' => (string) ( $family['fontFamily'] ?? '' ),
				'slug'   => (string) ( $family['slug'] ?? '' ),
				'src'    => $src,
				'origin' => $origin,
			);
		}
		return $rows;
	}

	/**
	 * The first URL in a face's src (a string or a list of strings) that is a Google font file or stylesheet.
	 *
	 * @param mixed $src The src value of a fontFace.
	 */
	private static function google_src( $src ): ?string {
		foreach ( (array) $src as $url ) {
			if ( is_string( $url ) && ( GoogleUrl::is_file( $url ) || GoogleUrl::is_css( $url ) ) ) {
				return trim( $url );
			}
		}
		return null;
	}
}
