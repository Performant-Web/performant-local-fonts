<?php
/**
 * The pages a Scan loads, fetched as a logged-out visitor by loopback (SPEC F1, F2, §9 component 6).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Scan;

/**
 * Chooses the pages and fetches their HTML. Reading the HTML for fonts is HtmlScanner's job.
 */
final class PageSampler {

	/**
	 * The words the Scan screen and the CLI show when a page could not be loaded (SPEC F1).
	 */
	public const FAILURE_TEXT = "Couldn't load your pages to look for fonts in their HTML";

	// SPEC §10: at most 10 pages, each request with a 10-second timeout.
	private const LIMIT     = 10;
	private const TIMEOUT   = 10;
	private const REDIRECTS = 3;
	private const MAX_BYTES = 5 * MB_IN_BYTES;

	/**
	 * Query argument that tells HtmlSwap and StyleSwap to leave a Scan's request alone.
	 */
	public const MARKER = 'perffonts_scan';

	/**
	 * The pages to sample, in order: home, the newest post, the newest page, then the developer filter.
	 *
	 * @return string[] Same-host URLs, without duplicates, at most 10.
	 */
	public static function urls(): array {
		$urls = array( home_url( '/' ), self::newest( 'post' ), self::newest( 'page' ) );

		$filtered = apply_filters( 'perffonts_scan_urls', $urls );

		return self::clean( is_array( $filtered ) ? $filtered : array() );
	}

	/**
	 * Request one page as a logged-out visitor, with the Scan marker added to its URL.
	 *
	 * @param string $url A page URL from urls().
	 * @return array{url: string, status: int, html: ?string, error: ?string}
	 */
	public static function fetch( string $url ): array {
		$marked   = add_query_arg( self::MARKER, self::token( time() ), $url );
		$response = wp_remote_get( $marked, self::request_args( $url ) );

		if ( is_wp_error( $response ) ) {
			return self::result( $url, 0, null, $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return self::result( $url, $status, null, 'HTTP ' . $status );
		}

		return self::result( $url, $status, (string) wp_remote_retrieve_body( $response ), null );
	}

	/**
	 * Whether this request carries a Scan marker from this hour or the last, so the swaps leave it untouched.
	 *
	 * The marker is a hash of the site's salts, so a visitor cannot make one up. The previous hour is also
	 * accepted so a Scan that starts just before the hour changes still counts.
	 */
	public static function is_scan_request(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A hashed marker, not a form.
		if ( ! isset( $_GET[ self::MARKER ] ) || ! is_string( $_GET[ self::MARKER ] ) ) {
			return false;
		}
		$given = sanitize_text_field( wp_unslash( $_GET[ self::MARKER ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As above.
		$now   = time();

		return hash_equals( self::token( $now ), $given )
			|| hash_equals( self::token( $now - HOUR_IN_SECONDS ), $given );
	}

	/**
	 * The newest published post or page URL, or null when there is none.
	 *
	 * @param string $post_type 'post' or 'page'.
	 */
	private static function newest( string $post_type ): ?string {
		$ids = get_posts(
			array(
				'post_type'     => $post_type,
				'post_status'   => 'publish',
				'numberposts'   => 1,
				'orderby'       => 'post_date',
				'order'         => 'DESC',
				'fields'        => 'ids',
				'no_found_rows' => true,
			)
		);

		$link = $ids ? get_permalink( $ids[0] ) : false;

		return is_string( $link ) ? $link : null;
	}

	/**
	 * Keep only strings on the home URL's host, drop duplicates, and cap the list.
	 *
	 * @param array<mixed> $urls Candidate URLs, possibly containing nulls or other junk from filters.
	 * @return string[]
	 */
	private static function clean( array $urls ): array {
		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );

		$same_host = array_filter(
			$urls,
			static fn( $url ): bool => is_string( $url )
				&& strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $home_host
		);

		return array_slice( array_values( array_unique( $same_host ) ), 0, self::LIMIT );
	}

	/**
	 * Arguments for the loopback request: no cookies, so the page is what a logged-out visitor sees.
	 *
	 * @param string $url The page URL, passed to the sslverify filter.
	 * @return array<string, mixed>
	 */
	private static function request_args( string $url ): array {
		return array(
			'cookies'             => array(),
			'timeout'             => self::TIMEOUT,
			'redirection'         => self::REDIRECTS,
			'limit_response_size' => self::MAX_BYTES,
			// Core's own filter, as Site Health's loopback test uses it. Verifying is the default; a self-signed local certificate can turn it off.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, not ours.
			'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', true, $url ),
		);
	}

	/**
	 * The marker value for the hour of a timestamp. Stateless, so nothing is stored (SPEC §9 Data).
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function token( int $timestamp ): string {
		return wp_hash( self::MARKER . '|' . gmdate( 'YmdH', $timestamp ) );
	}

	/**
	 * One fetch result in the shape the Scan reads.
	 *
	 * @param string  $url    The page URL asked for.
	 * @param int     $status HTTP status, 0 when there was no response.
	 * @param ?string $html   The page HTML, or null on failure.
	 * @param ?string $error  The failure reason, or null on success.
	 * @return array{url: string, status: int, html: ?string, error: ?string}
	 */
	private static function result( string $url, int $status, ?string $html, ?string $error ): array {
		return array(
			'url'    => $url,
			'status' => $status,
			'html'   => $html,
			'error'  => $error,
		);
	}
}
