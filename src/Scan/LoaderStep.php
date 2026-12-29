<?php
/**
 * The Scan's loader step: builds the local Web Font Loader once every family is fetched (SPEC F10, §9 component 7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Scan;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\LoaderBuilder;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Store\FontStore;

/**
 * Part of Scan\ScanJob. Runs after WebFontSources has read the pages, so it only sees the wfl key and the family results.
 * It is its own class because it writes the loader file and logs, where WebFontSources only reads.
 */
final class LoaderStep {

	/**
	 * The font host log.
	 *
	 * @var HostLog
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param HostLog $log The font host log.
	 */
	public function __construct( HostLog $log ) {
		$this->log = $log;
	}

	/**
	 * Build the local loader when the Scan allows it, else delete the old one so it never serves past a Scan that no
	 * longer allows it (F10). One request, to Google's loader file.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param FontStore            $store The store.
	 * @return array<string, mixed>
	 */
	public function run( array $state, FontStore $store ): array {
		$wfl = (array) ( $state['wfl'] ?? WebFontSources::empty_state() );
		if ( empty( $wfl['seen'] ) ) {
			$store->delete_loader();
			return $state;
		}
		$cause = self::loader_cause( $state, $wfl );
		if ( '' === $cause ) {
			$built = LoaderBuilder::build( $wfl['entries'], $store );
			$cause = is_wp_error( $built ) ? $built->get_error_message() : '';
		}
		$host = implode( '.', WebFontSources::LOADER_HOST );
		if ( '' === $cause ) {
			$this->log->record( $host, HostLog::STATE_SERVED, 'Web Font Loader', '' );
			$state['results']['loader'] = array(
				'state' => 'stored',
				'cause' => '',
			);
			return $state;
		}
		$store->delete_loader();
		$this->log->record( $host, HostLog::STATE_WEB_FONT_LOADER, 'Web Font Loader (' . $cause . ')', '' );
		$blocked                    = array() !== $wfl['blocked'] || array() === $wfl['entries'];
		$state['results']['loader'] = array(
			'state' => $blocked ? 'skipped' : 'failed',
			'cause' => $cause,
		);
		return $state;
	}

	/**
	 * Why the loader can't be built from this Scan's results, or '' when it can.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param array<string, mixed> $wfl   The wfl key.
	 */
	private static function loader_cause( array $state, array $wfl ): string {
		if ( array() !== $wfl['blocked'] ) {
			return implode( '; ', $wfl['blocked'] );
		}
		if ( array() === $wfl['entries'] ) {
			return 'No Google family for the loader';
		}
		foreach ( $wfl['entries'] as $entry ) {
			$result = $state['results'][ GoogleUrl::hash( (string) $entry['css_url'] ) ] ?? null;
			if ( null === $result || 'stored' !== $result['state'] ) {
				return 'Font not stored: ' . $entry['family'];
			}
		}
		return '';
	}
}
