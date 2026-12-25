<?php
/**
 * Render-time swaps of stored Google fonts, through WordPress's own filters (SPEC F4, §9 component 11).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Serve;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Store\FontStore;
use WP_Theme_JSON_Data;

/**
 * Front end only, and only once a Scan has stored a family (SPEC §6.3). Adds no query: the map is autoloaded.
 */
final class StyleSwap {

	/**
	 * The font map.
	 *
	 * @var FontStore
	 */
	private FontStore $store;

	/**
	 * Takes the font map.
	 *
	 * @param FontStore $store The font map.
	 */
	public function __construct( FontStore $store ) {
		$this->store = $store;
	}

	/**
	 * Adds the filters, unless no family is stored yet.
	 */
	public function register(): void {
		// From the autoloaded options, not get_option(): a site that never ran a Scan has no row, and that read is a query.
		$autoloaded = wp_load_alloptions();
		if ( empty( $autoloaded[ FontStore::OPTION ] ) || ! maybe_unserialize( $autoloaded[ FontStore::OPTION ] ) ) {
			return;
		}
		add_filter( 'style_loader_src', array( $this, 'swap_style' ) );
		add_filter( 'wp_resource_hints', array( $this, 'filter_hints' ), 10, 2 );
		add_filter( 'wp_theme_json_data_theme', array( $this, 'swap_theme_json' ) );
		add_filter( 'wp_theme_json_data_user', array( $this, 'swap_theme_json' ) );
	}

	/**
	 * Whether this request must be left as it is: admin, Ajax, REST, feeds and the Scan's own page loads.
	 */
	private function skip(): bool {
		return is_admin()
			|| wp_doing_ajax()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ! empty( $GLOBALS['wp']->query_vars['rest_route'] )
			|| is_feed()
			|| PageSampler::is_scan_request();
	}

	/**
	 * A stored Google style gets the local URL; one that is not stored is removed (SPEC §6.1).
	 *
	 * @param mixed $src The style URL.
	 * @return mixed
	 */
	public function swap_style( $src ) {
		if ( ! is_string( $src ) || ! GoogleUrl::is_css( $src ) || $this->skip() ) {
			return $src;
		}
		// WordPress adds ver to the URL; the map is keyed without it. Not remove_query_arg(): it re-encodes the rest.
		$local = $this->store->local_url( (string) preg_replace( '/([?&])ver=[^&]*(&|$)/', '$1', $src ) );
		return $local ?? false;
	}

	/**
	 * Drops preconnect and dns-prefetch hints for the Google font hosts.
	 *
	 * @param mixed  $urls          The hint URLs.
	 * @param string $relation_type The hint type.
	 * @return mixed
	 */
	public function filter_hints( $urls, $relation_type ) {
		if ( ! is_array( $urls ) || ! in_array( $relation_type, array( 'preconnect', 'dns-prefetch' ), true ) || $this->skip() ) {
			return $urls;
		}
		return array_values(
			array_filter(
				$urls,
				static function ( $url ): bool {
					$href = is_array( $url ) ? ( $url['href'] ?? '' ) : $url;
					if ( ! is_string( $href ) ) {
						return true;
					}
					$host = wp_parse_url( str_starts_with( $href, '//' ) ? 'https:' . $href : $href, PHP_URL_HOST );
					return ! is_string( $host ) || ! GoogleUrl::is_font_host( $host );
				}
			)
		);
	}

	/**
	 * Swaps Google font file URLs in theme.json faces, and removes the ones not stored.
	 *
	 * @param mixed $data A WP_Theme_JSON_Data.
	 * @return mixed
	 */
	public function swap_theme_json( $data ) {
		if ( ! $data instanceof WP_Theme_JSON_Data || $this->skip() ) {
			return $data;
		}
		$raw   = $data->get_data();
		$lists = $raw['settings']['typography']['fontFamilies'] ?? null;
		if ( ! is_array( $lists ) ) {
			return $data;
		}
		$keyed = array_key_exists( 'theme', $lists ) || array_key_exists( 'custom', $lists );
		if ( $keyed ) {
			foreach ( $lists as $origin => $list ) {
				$lists[ $origin ] = is_array( $list ) ? $this->swap_families( $list ) : $list;
			}
		} else {
			$lists = $this->swap_families( $lists );
		}
		$raw['settings']['typography']['fontFamilies'] = $lists;
		return $data->update_with( $raw );
	}

	/**
	 * Swaps the faces of each family in one list.
	 *
	 * @param array<mixed> $families Font families.
	 * @return array<mixed>
	 */
	private function swap_families( array $families ): array {
		foreach ( $families as $i => $family ) {
			if ( ! is_array( $family ) || ! is_array( $family['fontFace'] ?? null ) ) {
				continue;
			}
			$faces = array();
			foreach ( $family['fontFace'] as $face ) {
				$face = $this->swap_face( $face );
				if ( null !== $face ) {
					$faces[] = $face;
				}
			}
			$families[ $i ]['fontFace'] = $faces;
		}
		return $families;
	}

	/**
	 * One face with its Google sources swapped or removed; null when none is left.
	 *
	 * @param mixed $face A fontFace.
	 * @return mixed
	 */
	private function swap_face( $face ) {
		if ( ! is_array( $face ) || ! isset( $face['src'] ) ) {
			return $face;
		}
		$sources = array();
		foreach ( (array) $face['src'] as $url ) {
			if ( ! is_string( $url ) || ! ( GoogleUrl::is_file( $url ) || GoogleUrl::is_css( $url ) ) ) {
				$sources[] = $url;
				continue;
			}
			$local = GoogleUrl::is_file( $url ) ? $this->store->local_url( $url ) : null;
			if ( null !== $local ) {
				$sources[] = $local;
			}
		}
		if ( ! $sources ) {
			return null;
		}
		$face['src'] = is_array( $face['src'] ) ? $sources : $sources[0];
		return $face;
	}
}
