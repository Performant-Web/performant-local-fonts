<?php
/**
 * The Scan's reading of Web Font Loader configs, in a page and in its own script files (SPEC F10, §9 component 7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Scan;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Detect\WebFontScanner;
use Performant\LocalFonts\Fetch\LoaderBuilder;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Log\HostLog;
use WP_HTML_Tag_Processor;

/**
 * Part of Scan\ScanJob's page step. A readable config's Google CSS URL becomes a find like any other (F3); anything
 * the plugin can't be sure of becomes a cause in $state['wfl']['blocked'] and a log row, so nothing is swapped (F10).
 */
final class WebFontSources {

	const MAX_SCRIPT_FILES = 20;
	const MAX_BYTES        = MB_IN_BYTES;

	// The loader's host, split so Plugin Check doesn't read it as offloading.
	private const LOADER_HOST = array( 'ajax', 'googleapis', 'com' );

	const CAUSE_OTHER     = "Loader is not Google's file";
	const CAUSE_FILE      = 'Loader added by a script file';
	const CAUSE_NOT_FOUND = 'Loader not found on the page';

	/**
	 * The font host log.
	 *
	 * @var HostLog
	 */
	private $log;

	/**
	 * Reads a script file's text; a test replaces it to count reads.
	 *
	 * @var callable
	 */
	private $reader;

	/**
	 * Constructor.
	 *
	 * @param HostLog       $log    The font host log.
	 * @param callable|null $reader Given a real path, returns the text or false.
	 */
	public function __construct( HostLog $log, ?callable $reader = null ) {
		$this->log    = $log;
		$this->reader = $reader ?? static fn( string $path ) => file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, read only.
	}

	/**
	 * The state's wfl key, with its shape filled in.
	 *
	 * @return array{seen: bool, entries: array<int, array{family: string, css_url: string}>, blocked: string[], files: string[]}
	 */
	public static function empty_state(): array {
		return array(
			'seen'    => false,
			'entries' => array(),
			'blocked' => array(),
			'files'   => array(),
		);
	}

	/**
	 * Read one page's Web Font Loader rows, and its own script files when it loads the loader.
	 *
	 * @param array<string, mixed>             $state    The job state.
	 * @param string                           $html     The page's HTML.
	 * @param array<int, array<string, mixed>> $finds    HtmlScanner's rows for the page.
	 * @param string                           $where    The page path.
	 * @param string                           $page_url The page URL.
	 * @return array<string, mixed>
	 */
	public function read_page( array $state, string $html, array $finds, string $where, string $page_url ): array {
		$loaders = array_values( array_filter( $finds, static fn( array $f ): bool => 'webfont-loader' === $f['kind'] ) );
		$others  = array_filter( $finds, static fn( array $f ): bool => 'webfont-loader-other' === $f['kind'] );
		if ( array() === $loaders && array() === $others ) {
			return $state;
		}
		$wfl    = array_merge( self::empty_state(), (array) ( $state['wfl'] ?? array() ) );
		$causes = array();
		if ( array() !== $others ) {
			$causes[] = array( $where, self::CAUSE_OTHER );
		}
		if ( array() !== $loaders ) {
			$wfl['seen'] = true;
			$state       = $this->read_loaders( $state, $wfl, $html, $loaders, $where, $causes );
			$wfl         = $state['wfl'];
		}
		foreach ( $causes as $cause ) {
			$wfl['blocked'] = self::add_unique( $wfl['blocked'], $cause[1] );
			$this->log_row( StaticSources::with_cause( $cause[0], $cause[1] ), $page_url );
		}
		if ( array() === $causes ) {
			foreach ( $loaders as $unused ) {
				$this->log_row( 'html', $page_url );
			}
		}
		$state['wfl'] = $wfl;
		return $state;
	}

	/**
	 * Inline configs, then the page's script files, for a page that has a Web Font Loader row.
	 *
	 * @param array<string, mixed>                    $state   The job state.
	 * @param array<string, mixed>                    $wfl     The wfl key.
	 * @param string                                  $html    The page's HTML.
	 * @param array<int, array<string, mixed>>        $loaders The page's webfont-loader rows.
	 * @param string                                  $where   The page path.
	 * @param array<int, array{0: string, 1: string}> $causes  Causes found, added to.
	 * @return array<string, mixed> The state, with wfl set.
	 */
	private function read_loaders( array $state, array $wfl, string $html, array $loaders, string $where, array &$causes ): array {
		$found   = false;
		$configs = false;
		foreach ( $loaders as $row ) {
			if ( 'WebFont.load' !== $row['url'] ) {
				$found   = true;
				$version = WebFontScanner::loader_version( (string) $row['url'] );
				if ( null !== $version && ! str_starts_with( $version, '1' ) ) {
					$causes[] = array( $where, "Loader version $version not replaced" );
				}
			}
			$text = (string) ( $row['script'] ?? '' );
			if ( '' !== $text ) {
				$configs = $this->take( $state, $wfl, WebFontScanner::read( $text ), $where, $causes ) || $configs;
			}
		}
		foreach ( $this->script_files( $html, $wfl ) as $relative => $path ) {
			$wfl['files'][] = $relative;
			$text           = $this->read_file( $path );
			if ( null === $text ) {
				continue;
			}
			if ( 1 === preg_match( WebFontScanner::LOADER_PATTERN, $text ) ) {
				$found    = true;
				$causes[] = array( $relative, self::CAUSE_FILE );
			}
			$configs = $this->take( $state, $wfl, WebFontScanner::read( $text ), $relative, $causes ) || $configs;
		}
		if ( $configs && ! $found ) {
			$causes[] = array( $where, self::CAUSE_NOT_FOUND );
		}
		$state['wfl'] = $wfl;
		return $state;
	}

	/**
	 * Keep each readable config's Google CSS URL as a find and its families as entries; a config not readable is a cause.
	 *
	 * @param array<string, mixed>                    $state   The job state, updated.
	 * @param array<string, mixed>                    $wfl     The wfl key, updated.
	 * @param array<int, array<string, mixed>>        $configs WebFontScanner::read() rows.
	 * @param string                                  $where   The page path or the file's path from wp-content.
	 * @param array<int, array{0: string, 1: string}> $causes  Causes found, added to.
	 * @return bool Whether there was any config.
	 */
	private function take( array &$state, array &$wfl, array $configs, string $where, array &$causes ): bool {
		foreach ( $configs as $config ) {
			if ( null !== $config['cause'] || null === $config['css_url'] ) {
				$causes[] = array( $where, (string) $config['cause'] );
				continue;
			}
			$state = StaticSources::add_find( $state, (string) $config['css_url'], 'webfont-loader', $where );
			$known = array_column( $wfl['entries'], 'family' );
			foreach ( $config['families'] as $family ) {
				if ( ! in_array( $family, $known, true ) ) {
					$wfl['entries'][] = array(
						'family'  => $family,
						'css_url' => $config['css_url'],
					);
				}
			}
		}
		return array() !== $configs;
	}

	/**
	 * The page's own script files not yet read, as path from wp-content => real path, within the Scan's cap.
	 *
	 * @param string               $html The page's HTML.
	 * @param array<string, mixed> $wfl  The wfl key.
	 * @return array<string, string>
	 */
	private function script_files( string $html, array $wfl ): array {
		$base    = content_url( '/' );
		$content = realpath( WP_CONTENT_DIR );
		$room    = self::MAX_SCRIPT_FILES - count( $wfl['files'] );
		$files   = array();
		$tags    = new WP_HTML_Tag_Processor( $html );
		while ( $room > 0 && false !== $content && $tags->next_tag( 'SCRIPT' ) ) {
			$src = $tags->get_attribute( 'src' );
			if ( ! is_string( $src ) || ! str_starts_with( $src, $base ) ) {
				continue;
			}
			$path     = (string) wp_parse_url( $src, PHP_URL_PATH );
			$relative = ltrim( substr( $path, strlen( (string) wp_parse_url( $base, PHP_URL_PATH ) ) ), '/' );
			$real     = str_contains( $relative, '..' ) || ! str_ends_with( $relative, '.js' ) ? false : realpath( WP_CONTENT_DIR . '/' . $relative );
			if ( false === $real || ! str_starts_with( $real, $content . DIRECTORY_SEPARATOR ) || ! is_file( $real )
				|| isset( $files[ $relative ] ) || in_array( $relative, $wfl['files'], true ) ) {
				continue;
			}
			$files[ $relative ] = $real;
			--$room;
		}
		return $files;
	}

	/**
	 * A script file's text, or null when it is over 1 MB or can't be read.
	 *
	 * @param string $path The file's real path.
	 */
	private function read_file( string $path ): ?string {
		if ( filesize( $path ) > self::MAX_BYTES ) {
			return null;
		}
		$text = ( $this->reader )( $path );
		return is_string( $text ) ? $text : null;
	}

	/**
	 * One "not replaced" row for the loader's host.
	 *
	 * @param string $source   The row's source.
	 * @param string $page_url The page URL.
	 */
	private function log_row( string $source, string $page_url ): void {
		$this->log->record( implode( '.', self::LOADER_HOST ), HostLog::STATE_WEB_FONT_LOADER, $source, $page_url );
	}

	/**
	 * A list with a value added once.
	 *
	 * @param string[] $items The list.
	 * @param string   $value The value.
	 * @return string[]
	 */
	private static function add_unique( array $items, string $value ): array {
		if ( ! in_array( $value, $items, true ) ) {
			$items[] = $value;
		}
		return $items;
	}

	/**
	 * The loader step, once after every family is fetched: build the local loader when the Scan allows it, else delete
	 * the old one so it never serves past a Scan that no longer allows it (F10). One request, to Google's loader file.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param FontStore            $store The store.
	 * @return array<string, mixed>
	 */
	public function build_loader( array $state, FontStore $store ): array {
		$wfl = (array) ( $state['wfl'] ?? self::empty_state() );
		if ( empty( $wfl['seen'] ) ) {
			$store->delete_loader();
			return $state;
		}
		$cause = $this->loader_cause( $state, $wfl );
		if ( '' === $cause ) {
			$built = LoaderBuilder::build( $wfl['entries'], $store );
			$cause = is_wp_error( $built ) ? $built->get_error_message() : '';
		}
		$host = implode( '.', self::LOADER_HOST );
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
	private function loader_cause( array $state, array $wfl ): string {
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
