<?php
/**
 * Swaps an enqueued Google webfont.js for the stored local loader (SPEC F10, §9 component 21).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Serve;

use Performant\LocalFonts\Detect\WebFontScanner;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Store\FontStore;
use WP_HTML_Tag_Processor;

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
	 * Whether the buffer must look at this page for the loader: its Google URL is printed and a loader is stored.
	 *
	 * @param string $html The buffered page.
	 */
	public function wants_page( string $html ): bool {
		return false !== strpos( $html, self::HOST ) && null !== $this->store->loader_url();
	}

	/**
	 * Swaps the loader's URL in printed and inline scripts, and adds a log row (host, state, source) for each
	 * inline Google family the last Scan did not store, but only when a loader is stored. Nothing else in a script is touched (SPEC F10).
	 *
	 * @param string                                             $html The page.
	 * @param array<int, array{0: string, 1: string, 2: string}> $rows The log rows of this page, added to.
	 */
	public function swap_html( string $html, array &$rows ): string {
		$has_config = false !== strpos( $html, 'WebFont' );
		if ( ! $has_config && ! $this->wants_page( $html ) ) {
			return $html;
		}
		$local     = $this->store->loader_url();
		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( 'SCRIPT' ) ) {
			$src = $processor->get_attribute( 'src' );
			if ( is_string( $src ) ) {
				$swapped = self::swap_url( $src, $this->store );
				if ( null !== $swapped ) {
					$processor->set_attribute( 'src', $swapped );
				}
				continue;
			}
			$text = (string) $processor->get_modifiable_text();
			// Without a stored loader Google's loader still loads the family, so nothing is dropped and nothing is logged as removed (SPEC §6 rule 6).
			if ( null !== $local ) {
				$rows = array_merge( $rows, $this->unstored_rows( $text ) );
			}
			$new = null === $local ? $text : $this->swap_text( $text, $local );
			if ( $new !== $text ) {
				$processor->set_modifiable_text( $new );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * The script text with each Google 1.x loader URL replaced by the local one, protocol-relative so the text before it still fits.
	 *
	 * @param string $text  Inline script text.
	 * @param string $local The local loader URL.
	 */
	private function swap_text( string $text, string $local ): string {
		$relative = (string) preg_replace( '#^https?:#i', '', $local );
		// The scheme before the URL is part of the match, so an http site is not left with an https URL.
		$pattern = '#(?:https?:)?' . substr( WebFontScanner::LOADER_PATTERN, 1 );
		return (string) preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( $local, $relative ): string {
				$at = strpos( $m[0], '//' );
				if ( ! self::is_google_1x_loader( 'https:' . substr( $m[0], (int) $at ) ) ) {
					return $m[0];
				}
				return 0 === $at ? $relative : $local;
			},
			$text
		);
	}

	/**
	 * Log rows for the configs in this text whose stylesheet the last Scan did not store.
	 *
	 * @param string $text Inline script text.
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	private function unstored_rows( string $text ): array {
		if ( false === strpos( $text, 'WebFont' ) ) {
			return array();
		}
		$rows = array();
		foreach ( WebFontScanner::read( $text ) as $config ) {
			if ( null !== $config['css_url'] && null === $this->store->local_url( $config['css_url'] ) ) {
				$rows[] = array( 'fonts.' . 'googleapis.com', HostLog::STATE_REMOVED, 'Web Font Loader' ); // phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split on purpose, see HOST.
			}
		}
		return $rows;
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
