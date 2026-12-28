<?php
/**
 * Copy diagnostics: the plain-text support block (CORE C8, SPEC §7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Admin;

use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;

/**
 * Builds the text for the screen and Site Health. Nothing personal: no email, no page paths, no option values
 * beyond the fields below. Nothing here is sent anywhere; the user pastes it.
 */
final class Diagnostics {

	const SECTION  = 'performant-local-fonts';
	const LOG_ROWS = 20;

	/**
	 * Add the Site Health → Info section.
	 */
	public function register(): void {
		add_filter( 'debug_information', array( $this, 'add_section' ) );
	}

	/**
	 * The same fields as label/value pairs.
	 *
	 * @param array<string,mixed> $info Site Health info.
	 * @return array<string,mixed>
	 */
	public function add_section( array $info ): array {
		$fields = array();
		foreach ( $this->fields() as $i => $pair ) {
			$fields[ 'perffonts_' . $i ] = array(
				'label'   => $pair[0],
				'value'   => $pair[1],
				'private' => false,
			);
		}
		$info[ self::SECTION ] = array(
			'label'  => __( 'Performant Local Fonts', 'performant-local-fonts' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * One `Label: value` per line.
	 */
	public function text(): string {
		$lines = array();
		foreach ( $this->fields() as $pair ) {
			$lines[] = $pair[0] . ': ' . $pair[1];
		}
		return implode( "\n", $lines );
	}

	/**
	 * The screen's header state: the first match wins, as on the screen.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param HostLog             $log   The font host log.
	 * @param FontStore           $store The store.
	 * @return array{0:string,1:string,2:string}|null Notice class, title, details; null when nothing is shown.
	 */
	public static function header_state( array $scan, HostLog $log, FontStore $store ): ?array {
		$failed   = array_values( array_filter( (array) $scan['results'], static fn( $r ): bool => 'failed' === ( $r['state'] ?? '' ) ) );
		$finished = (int) ( $scan['finished'] ?? 0 );
		if ( 'failed' === $scan['status'] || ( ! $store->writable() && array() !== $scan['finds'] ) ) {
			$cause = '' !== (string) $scan['message'] ? (string) $scan['message'] : ( $failed[0]['cause'] ?? __( 'The Scan did not finish.', 'performant-local-fonts' ) );
			$fix   = $store->writable() ? '' : ' ' . __( 'Make the folder writable by the web server, or ask your host.', 'performant-local-fonts' );
			return array( 'notice-error', __( 'Scan failed', 'performant-local-fonts' ), $cause . $fix );
		}
		if ( 'done' === $scan['status'] && $log->has_removed_since( (int) $scan['finished'] ) ) {
			return array( 'notice-warning', __( 'New Google font found: Scan again', 'performant-local-fonts' ), '' );
		}
		if ( 0 < $store->changed_copies() ) {
			return array( 'notice-warning', HostLog::STATE_CHANGED, __( 'A stylesheet file changed after the last Scan, so its original loads and may ask Google for fonts.', 'performant-local-fonts' ) );
		}

		$loader      = $scan['results']['loader'] ?? null;
		$loader_open = null !== $loader && 'stored' !== $loader['state'];
		if ( array() !== $failed || $loader_open || array() !== $log->open_rows() ) {
			return array( 'notice-warning', __( 'Some fonts not replaced', 'performant-local-fonts' ), __( 'See the table below for each one and what to do.', 'performant-local-fonts' ) );
		}
		if ( 'done' === $scan['status'] ) {
			/* translators: %s: date and time of the last Scan, in the site's timezone. */
			$text = sprintf( __( 'Fonts served locally; no Google font host seen since %s', 'performant-local-fonts' ), (string) wp_date( 'j M Y, H:i', $finished ) );
			return array( 'notice-success', $text, '' );
		}
		return null;
	}

	/**
	 * Every field, in order.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private function fields(): array {
		$scan  = ( new ScanJob() )->status();
		$store = new FontStore();
		$log   = new HostLog();
		return array_merge(
			$this->environment(),
			$this->settings(),
			$this->scan_fields( $scan, $store, $log ),
			$this->loader_fields( $scan, $store ),
			$this->stored_fields( $scan, $store ),
			$this->log_fields( $log )
		);
	}

	/**
	 * Versions, theme and plugins.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private function environment(): array {
		global $wpdb;
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		$parts  = wp_parse_url( home_url() );
		$site   = ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' );
		return array(
			array( 'WordPress', get_bloginfo( 'version' ) ),
			array( 'PHP', PHP_VERSION ),
			array( 'Database', $wpdb->db_server_info() ),
			array( 'Web server', $server ),
			array( 'Plugin', PERFFONTS_VERSION ),
			array( 'Multisite', is_multisite() ? 'yes' : 'no' ),
			array( 'Site', $site ),
			array( 'Theme', wp_get_theme()->get( 'Name' ) . ' ' . wp_get_theme()->get( 'Version' ) ),
			array( 'Active plugins', $this->plugins() ),
		);
	}

	/**
	 * Active plugins by name and version.
	 */
	private function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$out = array();
		foreach ( $active as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return implode( '; ', $out );
	}

	/**
	 * The plugin's own settings.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private function settings(): array {
		$settings = get_option( Preload::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		return array(
			array( 'Preloads chosen', (string) count( (array) ( $settings['preload'] ?? array() ) ) ),
			array( 'Keep data on uninstall', empty( $settings['keep_data'] ) ? 'no' : 'yes' ),
		);
	}

	/**
	 * The last Scan and the problem the header shows.
	 *
	 * @param array<string,mixed>|null $scan  The last Scan.
	 * @param FontStore                $store The store.
	 * @param HostLog                  $log   The log.
	 * @return array<int,array{0:string,1:string}>
	 */
	private function scan_fields( ?array $scan, FontStore $store, HostLog $log ): array {
		if ( null === $scan ) {
			return array( array( 'Last Scan', 'none' ), array( 'Problem', 'none' ) );
		}
		$out = array(
			array( 'Last Scan finished (UTC)', (int) $scan['finished'] > 0 ? gmdate( 'Y-m-d H:i:s', (int) $scan['finished'] ) : 'not finished' ),
			array( 'Last Scan status', (string) $scan['status'] ),
			array( 'Last Scan message', '' === (string) $scan['message'] ? 'none' : (string) $scan['message'] ),
		);
		foreach ( (array) $scan['results'] as $result ) {
			$line  = implode( ', ', (array) ( $result['families'] ?? array() ) ) . ': ' . (string) ( $result['state'] ?? '' );
			$line .= '' === (string) ( $result['cause'] ?? '' ) ? '' : ' (' . (string) $result['cause'] . ')';
			$out[] = array( 'Scan result', $line );
		}
		$state = self::header_state( $scan, $log, $store );
		$out[] = array( 'Problem', null === $state ? 'none' : $state[1] . ( '' === $state[2] ? '' : ' (' . $state[2] . ')' ) );
		return $out;
	}

	/**
	 * The Web Font Loader's state from the last Scan, with the stored loader's hash when it is served.
	 *
	 * @param array<string,mixed>|null $scan  The last Scan.
	 * @param FontStore                $store The store.
	 * @return array<int,array{0:string,1:string}>
	 */
	private function loader_fields( ?array $scan, FontStore $store ): array {
		$loader = null === $scan ? null : ( $scan['results']['loader'] ?? null );
		if ( null === $loader ) {
			return array( array( 'Web Font Loader', 'none found' ) );
		}
		if ( 'stored' !== $loader['state'] ) {
			return array( array( 'Web Font Loader', 'not replaced (' . (string) $loader['cause'] . ')' ) );
		}
		// The loader's URL carries its hash as ?ver=, the same one the map stores.
		$url = (string) $store->loader_url();
		return array( array( 'Web Font Loader', preg_match( '/[?&]ver=([0-9a-f]+)/', $url, $m ) ? 'served locally (wfl ' . $m[1] . ')' : 'served locally' ) );
	}

	/**
	 * What is stored, and WP-Cron.
	 *
	 * @param array<string,mixed>|null $scan  The last Scan.
	 * @param FontStore                $store The store.
	 * @return array<int,array{0:string,1:string}>
	 */
	private function stored_fields( ?array $scan, FontStore $store ): array {
		$next = null === $scan ? false : wp_next_scheduled( ScanJob::HOOK, array( (string) $scan['id'] ) );
		return array(
			array( 'Map entries', (string) count( $store->all() ) ),
			array( 'Map bytes', (string) $store->map_bytes() ),
			array( 'Copied stylesheet files', count( $store->copies() ) . ' (' . $store->changed_copies() . ' changed since the Scan)' ),
			array( 'Folder writable', $store->writable() ? 'yes' : 'no' ),
			array( 'WP-Cron next scan batch', false === $next ? 'none' : gmdate( 'Y-m-d H:i:s', (int) $next ) . ' UTC' ),
			array( 'DISABLE_WP_CRON', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'yes' : 'no' ),
		);
	}

	/**
	 * The latest rows of the host log, without sample pages.
	 *
	 * @param HostLog $log The log.
	 * @return array<int,array{0:string,1:string}>
	 */
	private function log_fields( HostLog $log ): array {
		$out = array();
		foreach ( array_slice( $log->rows(), 0, self::LOG_ROWS ) as $row ) {
			$out[] = array( 'Host log', $row['host'] . ', ' . $row['state'] . ', ' . $row['source'] . ', ' . (int) $row['count'] );
		}
		return array() === $out ? array( array( 'Host log', 'empty' ) ) : $out;
	}
}
