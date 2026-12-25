<?php
/**
 * Downloads one Google stylesheet and its woff2 files, checked, all or nothing (SPEC F3, §9 component 8).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Fetch;

use InvalidArgumentException;
use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Store\FontStore;

/**
 * Called only by a Scan, a Re-fetch or WP-CLI, never on a visitor's page load (SPEC §6 rule 2).
 */
final class Fetcher {

	// One fixed modern desktop Chrome, so Google answers with woff2 for every family (SPEC §15.4).
	const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

	const TIMEOUT  = 10;
	const MAX_CSS  = 262144;
	const MAX_FILE = 2097152;

	/**
	 * Where the families are stored.
	 *
	 * @var FontStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param FontStore $store The font store.
	 */
	public function __construct( FontStore $store ) {
		$this->store = $store;
	}

	/**
	 * Fetches one Google CSS URL and every file it names, then stores them whole or not at all.
	 *
	 * @param string $google_url A Google Fonts stylesheet URL.
	 * @param bool   $force      Download again even when it is already stored (Re-fetch).
	 *
	 * @return array{hash: string, state: string, families: string[], cause: ?string}
	 */
	public function fetch( string $google_url, bool $force = false ): array {
		$url = GoogleUrl::normalise( $google_url );
		if ( null === $url ) {
			return $this->result( GoogleUrl::hash( $google_url ), 'failed', array(), 'Not a Google Fonts stylesheet URL: ' . $google_url );
		}
		$hash  = GoogleUrl::hash( $url );
		$entry = $this->store->get( $hash );
		if ( ! $force && null !== $entry ) {
			return $this->result( $hash, 'unchanged', (array) ( $entry['families'] ?? array() ), null );
		}
		if ( ! $this->store->writable() ) {
			return $this->result( $hash, 'failed', array(), "Can't write to wp-content/uploads/performant-local-fonts" );
		}

		$css = $this->get( $url, self::MAX_CSS, 'stylesheet' );
		if ( ! is_array( $css ) ) {
			return $this->result( $hash, 'failed', array(), $css );
		}
		$google_files = CssRewriter::file_urls( $css['body'] );
		if ( array() === $google_files ) {
			return $this->result( $hash, 'failed', array(), 'The stylesheet names no font file: ' . $url );
		}

		$files = array();
		$local = array();
		foreach ( $google_files as $file_url ) {
			$file = $this->download_file( $file_url );
			if ( is_string( $file ) ) {
				return $this->result( $hash, 'failed', array(), $file );
			}
			$name               = md5( $file_url ) . '.woff2';
			$files[ $name ]     = $file['body'];
			$local[ $file_url ] = './' . $name;
		}

		try {
			$rewritten = CssRewriter::rewrite( $css['body'], $local, GoogleUrl::display( $url ) );
		} catch ( InvalidArgumentException $e ) {
			return $this->result( $hash, 'failed', array(), $e->getMessage() . ' ' . $url );
		}
		$families = array();
		foreach ( CssRewriter::faces( $css['body'] ) as $face ) {
			$families[ $face['family'] ] = true;
		}
		$families = array_map( 'strval', array_keys( $families ) );
		if ( ! $this->store->put_family( $url, $rewritten, $files, $families ) ) {
			return $this->result( $hash, 'failed', array(), "Can't write to wp-content/uploads/performant-local-fonts" );
		}
		return $this->result( $hash, 'stored', $families, null );
	}

	/**
	 * Fetches one lone Google font file (inline @font-face, theme.json) and stores it as its own map entry.
	 *
	 * @param string $file_url A fonts.gstatic.com file URL.
	 * @param string $family   The family it belongs to.
	 * @param bool   $force    Download again even when already stored.
	 *
	 * @return array{hash: string, state: string, families: string[], cause: ?string}
	 */
	public function fetch_file( string $file_url, string $family, bool $force = false ): array {
		$url  = FontStore::https( $file_url );
		$hash = md5( $url );
		if ( ! GoogleUrl::is_file( $url ) ) {
			return $this->result( $hash, 'failed', array(), 'Not a Google font file URL: ' . $file_url );
		}
		$entry = $this->store->get( $hash );
		if ( ! $force && null !== $entry ) {
			return $this->result( $hash, 'unchanged', (array) ( $entry['families'] ?? array() ), null );
		}
		if ( ! $this->store->writable() ) {
			return $this->result( $hash, 'failed', array(), "Can't write to wp-content/uploads/performant-local-fonts" );
		}
		$file = $this->download_file( $url );
		if ( is_string( $file ) ) {
			return $this->result( $hash, 'failed', array(), $file );
		}
		if ( ! $this->store->put_file( $url, $file['body'], $family ) ) {
			return $this->result( $hash, 'failed', array(), "Can't write to wp-content/uploads/performant-local-fonts" );
		}
		return $this->result( $hash, 'stored', array( $family ), null );
	}

	/**
	 * One font file, checked: Google file host, status, size and the woff2 signature.
	 *
	 * @param string $file_url The file URL named in the CSS.
	 *
	 * @return array{body: string}|string The file, or the cause of failure.
	 */
	private function download_file( string $file_url ) {
		$host = strtolower( (string) wp_parse_url( $file_url, PHP_URL_HOST ) );
		if ( 'https' !== wp_parse_url( $file_url, PHP_URL_SCHEME ) || 'fonts.gstatic.com' !== $host ) {
			return 'A font file is on a host other than fonts.gstatic.com: ' . $file_url;
		}
		$file = $this->get( $file_url, self::MAX_FILE, 'font file' );
		if ( is_array( $file ) && 'wOF2' !== substr( $file['body'], 0, 4 ) ) {
			return 'Not a woff2 file: ' . $file_url;
		}
		return $file;
	}

	/**
	 * One request with the fixed user agent and the size cap.
	 *
	 * @param string $url   URL.
	 * @param int    $max   Largest body in bytes.
	 * @param string $label What it is, for the cause.
	 *
	 * @return array{body: string}|string The body, or the cause of failure.
	 */
	private function get( string $url, int $max, string $label ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => $max + 1,
				'user-agent'          => self::USER_AGENT,
			)
		);
		if ( is_wp_error( $response ) ) {
			return "Couldn't download the {$label} {$url}: " . $response->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return "The {$label} {$url} answered HTTP {$code}.";
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > $max ) {
			return "The {$label} {$url} is over " . size_format( $max ) . '.';
		}
		return array( 'body' => $body );
	}

	/**
	 * The result array.
	 *
	 * @param string      $hash     GoogleUrl::hash().
	 * @param string      $state    stored, unchanged or failed.
	 * @param string[]    $families Family names.
	 * @param string|null $cause    Why it failed.
	 *
	 * @return array{hash: string, state: string, families: string[], cause: ?string}
	 */
	private function result( string $hash, string $state, array $families, ?string $cause ): array {
		return array(
			'hash'     => $hash,
			'state'    => $state,
			'families' => $families,
			'cause'    => $cause,
		);
	}
}
