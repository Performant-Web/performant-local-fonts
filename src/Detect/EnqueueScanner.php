<?php
/**
 * Finds registered styles whose src is a Google font CSS URL (SPEC F2, §9 component 2).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Detect;

use WP_Styles;

/**
 * Reads the style registry only: no request and no page load. Runs inside a Scan.
 */
final class EnqueueScanner {

	/**
	 * Every registered style with a Google font CSS src, ordered by handle.
	 *
	 * Registered, not only enqueued: a theme may enqueue on a template the Scan's pages do not cover.
	 *
	 * @param WP_Styles $styles The style registry, after wp_enqueue_scripts has fired.
	 *
	 * @return array<int, array{handle: string, url: string, families: string[]}>
	 */
	public static function scan( WP_Styles $styles ): array {
		$rows = array();
		foreach ( $styles->registered as $handle => $style ) {
			// A dependency-only handle has src false; it names no font.
			$src = is_string( $style->src ) ? $style->src : '';
			$url = GoogleUrl::normalise( $src );
			if ( null === $url ) {
				continue;
			}
			$rows[] = array(
				'handle'   => (string) $handle,
				'url'      => $url,
				// phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- GoogleUrl::families() is our method, not the removed PHP "fam" extension.
				'families' => GoogleUrl::families( $src ),
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => strcmp( $a['handle'], $b['handle'] ) );

		return $rows;
	}
}
