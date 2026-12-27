<?php
/**
 * Swaps an enqueued stylesheet file for its stored copy while the original is unchanged (SPEC F9, §9 component 18).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Serve;

use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\StaticSources;
use Performant\LocalFonts\Store\FontStore;

/**
 * Front end only. A copy is served only while its source has the size and mtime the Scan recorded (SPEC §7);
 * one stat of the source per swapped file, no query (SPEC §10).
 */
class FileSwap {

	/**
	 * The font map.
	 *
	 * @var FontStore
	 */
	private FontStore $store;

	/**
	 * The font host log.
	 *
	 * @var HostLog
	 */
	private HostLog $log;

	/**
	 * Takes the font map and the log.
	 *
	 * @param FontStore $store The font map.
	 * @param HostLog   $log   The log.
	 */
	public function __construct( FontStore $store, HostLog $log ) {
		$this->store = $store;
		$this->log   = $log;
	}

	/**
	 * Adds the filter, unless no copy is stored (the map is autoloaded, so this is no query).
	 */
	public function register(): void {
		if ( ! $this->store->has_copies() ) {
			return;
		}
		add_filter( 'style_loader_src', array( $this, 'swap' ) );
	}

	/**
	 * The copy's URL when the file is unchanged since the Scan; otherwise the original, and a log row.
	 *
	 * @param mixed $src The style URL.
	 * @return mixed
	 */
	public function swap( $src ) {
		if ( ! is_string( $src ) || StyleSwap::skip_request() ) {
			return $src;
		}
		// WordPress adds ver to the URL. Not remove_query_arg(): it re-encodes the rest.
		$bare     = (string) preg_replace( '/([?&])ver=[^&]*(&|$)/', '$1', $src );
		$relative = StaticSources::content_css_path( rtrim( $bare, '?&' ) );
		$record   = null === $relative ? null : ( $this->store->copies()[ $relative ] ?? null );
		if ( null === $relative || null === $record || str_contains( $relative, '..' ) ) {
			return $src;
		}
		$stat = $this->stat_source( WP_CONTENT_DIR . '/' . $relative );
		if ( is_array( $stat ) && $stat['size'] === (int) $record['size'] && $stat['mtime'] === (int) $record['mtime'] ) {
			return $this->store->copy_url( $relative ) ?? $src;
		}
		$page = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$this->log->add_if_new( 'fonts.googleapis.com', HostLog::STATE_CHANGED, $relative, $page );
		return $src;
	}

	/**
	 * One stat of the source. A missing file is null, which counts as changed. Protected so a test can count the calls.
	 *
	 * @param string $path Absolute path of the source.
	 * @return array<int|string,mixed>|null
	 */
	protected function stat_source( string $path ): ?array {
		$stat = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions -- One stat of the source; a missing file is "changed".
		return is_array( $stat ) ? $stat : null;
	}
}
