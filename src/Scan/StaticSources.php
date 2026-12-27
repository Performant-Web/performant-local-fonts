<?php
/**
 * The Scan's first step: the enqueued styles, theme.json and local stylesheet files (SPEC F2, §9 component 7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Scan;

use Performant\LocalFonts\Detect\CssScanner;
use Performant\LocalFonts\Detect\EnqueueScanner;
use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Detect\ThemeJsonScanner;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Store\FontStore;
use WP_Styles;

/**
 * Reads what the site registers, with no page load. add_find() and add_file() are shared with ScanJob's page step.
 */
final class StaticSources {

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
	 * Enqueued styles, theme.json, and the local stylesheet files; then the list of pages to load.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return array<string, mixed>
	 */
	public function read( array $state ): array {
		$styles = wp_styles();
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, fired so themes register their styles.

		$skip = self::unused_core_handles( $styles );
		foreach ( EnqueueScanner::scan( $styles ) as $row ) {
			if ( ! in_array( $row['handle'], $skip, true ) ) {
				$state = self::add_find( $state, $row['url'], 'enqueue', $row['handle'] );
			}
		}
		foreach ( ThemeJsonScanner::scan_site() as $row ) {
			$where = 'theme' === $row['origin'] ? 'theme' : 'user';
			$state = GoogleUrl::is_css( $row['src'] )
				? self::add_find( $state, $row['src'], 'theme-json', $where )
				: self::add_file( $state, $row['src'], $row['family'] );
		}
		foreach ( $styles->registered as $style ) {
			$this->log_stylesheet_file( is_string( $style->src ) ? $style->src : '' );
		}

		$state['pages'] = array_map(
			static fn( string $url ): array => array(
				'url'    => $url,
				'status' => 'pending',
				'error'  => null,
			),
			PageSampler::urls()
		);
		return $state;
	}

	/**
	 * Core's own default handles (open-sans, wp-editor-font) that nothing enqueued depends on. Core registers them
	 * for wp-admin and the editor; a visitor's page loads one only when something enqueued needs it, which the
	 * dependency walk keeps. Skipping the rest follows SPEC §7 Not doing (fonts loaded only inside wp-admin).
	 *
	 * @param WP_Styles $styles The style registry, after wp_enqueue_scripts.
	 * @return string[]
	 */
	private static function unused_core_handles( WP_Styles $styles ): array {
		$used = array();
		$todo = $styles->queue;
		while ( array() !== $todo ) {
			$handle = (string) array_pop( $todo );
			if ( isset( $used[ $handle ] ) || ! isset( $styles->registered[ $handle ] ) ) {
				continue;
			}
			$used[ $handle ] = true;
			$todo            = array_merge( $todo, (array) $styles->registered[ $handle ]->deps );
		}
		$core = array_keys( ( new WP_Styles() )->registered );
		return array_values( array_diff( $core, array_keys( $used ) ) );
	}

	/**
	 * A registered style that is a file under wp-content: read it from disk and log its Google @imports (F2, F6).
	 *
	 * @param string $src The style's src.
	 */
	private function log_stylesheet_file( string $src ): void {
		$relative = self::content_css_path( $src );
		if ( null === $relative ) {
			return;
		}
		$file = WP_CONTENT_DIR . '/' . $relative;
		if ( str_contains( $relative, '..' ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			return;
		}
		$css = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file, read only.
		foreach ( CssScanner::scan( (string) $css ) as $find ) {
			if ( 'import' === $find['type'] ) {
				$this->log->record( 'fonts.googleapis.com', HostLog::STATE_STYLESHEET, $relative, '' );
			}
		}
	}

	/**
	 * The path from wp-content of a style src that is a .css file under content_url(), else null. Shared with
	 * Fetch\FileCopier, which checks the file itself.
	 *
	 * @param string $src A style's src.
	 */
	public static function content_css_path( string $src ): ?string {
		$base = content_url( '/' );
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		if ( ! str_starts_with( $src, $base ) || ! str_ends_with( $path, '.css' ) ) {
			return null;
		}
		return ltrim( substr( $path, strlen( (string) wp_parse_url( $base, PHP_URL_PATH ) ) ), '/' );
	}

	/**
	 * Merge a Google stylesheet find by its hash, so a batch run twice does no double work.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param string               $url   The Google CSS URL.
	 * @param string               $type  enqueue, link, import or theme-json.
	 * @param string               $where Handle, page path, or 'theme'/'user'.
	 * @return array<string, mixed>
	 */
	public static function add_find( array $state, string $url, string $type, string $where ): array {
		$url = GoogleUrl::normalise( $url );
		if ( null === $url ) {
			return $state;
		}
		$hash   = GoogleUrl::hash( $url );
		$find   = $state['finds'][ $hash ] ?? array(
			'url'      => $url,
			// phpcs:ignore PHPCompatibility.Extensions.RemovedExtensions.famRemoved -- GoogleUrl::families() is our method.
			'families' => GoogleUrl::families( $url ),
			'sources'  => array(),
		);
		$source = array(
			'type'  => $type,
			'where' => $where,
		);
		if ( ! in_array( $source, $find['sources'], true ) ) {
			$find['sources'][] = $source;
		}
		$state['finds'][ $hash ] = $find;
		return $state;
	}

	/**
	 * Keep a lone Google file URL and its family; it is fetched after the stylesheets.
	 *
	 * @param array<string, mixed> $state  The job state.
	 * @param string               $url    The file URL.
	 * @param string               $family The family it belongs to.
	 * @return array<string, mixed>
	 */
	public static function add_file( array $state, string $url, string $family ): array {
		$url = FontStore::https( $url );
		if ( ! GoogleUrl::is_file( $url ) || in_array( $url, array_column( $state['files'], 'url' ), true ) ) {
			return $state;
		}
		$state['files'][] = array(
			'url'    => $url,
			'family' => trim( $family, " \t\n\r\0\x0B\"'" ),
		);
		return $state;
	}
}
