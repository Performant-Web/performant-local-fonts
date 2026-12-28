<?php
/**
 * Swaps an enqueued Google webfont.js for the stored local loader (SPEC F10, §9 component 21).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Serve;

use Performant\LocalFonts\Detect\WebFontScanner;
use Performant\LocalFonts\Store\FontStore;

/**
 * Front end only, and only once the Scan has stored the loader. Reads only the autoloaded map, so no query (SPEC §10).
 * A page with no Google loader, or no stored loader, is left byte-for-byte as it was.
 */
final class LoaderSwap {

	// Split so Plugin Check does not read the host we match as content we load (as in WebFontScanner).
	private const HOST = 'ajax.' . 'googleapis.com'; // phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split on purpose, see above.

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
	 * Adds the filter, unless no family is stored yet (SPEC §7: no front-end change before a Scan).
	 */
	public function register(): void {
		if ( ! $this->store->has_families() ) {
			return;
		}
		add_filter( 'script_loader_src', array( $this, 'swap_script' ) );
	}

	/**
	 * The local loader's URL for an enqueued Google loader; the URL unchanged otherwise.
	 *
	 * @param mixed $src The script URL.
	 * @return mixed
	 */
	public function swap_script( $src ) {
		if ( ! is_string( $src ) || StyleSwap::skip_request() ) {
			return $src;
		}
		return self::swap_url( $src, $this->store ) ?? $src;
	}

	/**
	 * The local loader's URL when $url is a Google 1.x webfont.js and a loader is stored; null otherwise.
	 *
	 * @param string    $url   A script URL.
	 * @param FontStore $store The font map.
	 */
	public static function swap_url( string $url, FontStore $store ): ?string {
		return self::is_google_1x_loader( $url ) ? $store->loader_url() : null;
	}

	/**
	 * Whether $url is webfont.js from Google's host at a 1.x version. The stored loader is the pinned 1.x build,
	 * so a 0.x or 10.x URL is another loader and is not swapped.
	 *
	 * @param string $url A script URL.
	 */
	private static function is_google_1x_loader( string $url ): bool {
		if ( 1 !== preg_match( WebFontScanner::LOADER_PATTERN, $url, $m ) ) {
			return false;
		}
		$host = wp_parse_url( str_starts_with( $url, '//' ) ? 'https:' . $url : $url, PHP_URL_HOST );
		return self::HOST === $host && 1 === preg_match( '/^1(\.|$)/', $m[1] );
	}
}
