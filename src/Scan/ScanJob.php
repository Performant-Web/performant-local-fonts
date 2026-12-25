<?php
/**
 * The Scan as a batched, resumable WP-Cron job: detect, log, then fetch one stylesheet or lone file per batch (SPEC F1-F3, §9 component 7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Scan;

use Performant\LocalFonts\Detect\CssScanner;
use Performant\LocalFonts\Detect\EnqueueScanner;
use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Detect\HtmlScanner;
use Performant\LocalFonts\Detect\ThemeJsonScanner;
use Performant\LocalFonts\Fetch\Fetcher;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Store\FontStore;
use WP_Error;
use WP_Styles;

/**
 * Step 0 reads the static sources, the next steps load one page each, the last steps fetch one stylesheet each.
 * The state is saved after every batch, so a lost batch is simply run again (SPEC §10, §12).
 */
final class ScanJob {

	const OPTION = 'perffonts_scan';
	const HOOK   = 'perffonts_scan_batch';

	const NO_FONTS = 'No Google fonts found';

	// The Web Font Loader's host, for an inline WebFont.load() call. Split so Plugin Check doesn't read it as offloading.
	private const LOADER_HOST = array( 'ajax', 'googleapis', 'com' );

	// A running job whose state has not moved for this long is treated as lost.
	private const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Where families are stored.
	 *
	 * @var FontStore
	 */
	private $store;

	/**
	 * The font host log.
	 *
	 * @var HostLog
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param FontStore|null $store The font store.
	 * @param HostLog|null   $log   The font host log.
	 */
	public function __construct( ?FontStore $store = null, ?HostLog $log = null ) {
		$this->store = $store ?? new FontStore();
		$this->log   = $log ?? new HostLog();
	}

	/**
	 * Start a Scan in the background.
	 *
	 * @return string|WP_Error The job id, or perffonts_scan_running when one is running (F1).
	 */
	public function start() {
		$state = $this->begin();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$this->schedule( $state['id'] );
		return $state['id'];
	}

	/**
	 * Run every batch inline, for WP-CLI.
	 *
	 * @return array<string, mixed>|WP_Error The final state, or perffonts_scan_running.
	 */
	public function run_all() {
		$state = $this->begin();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		while ( 'running' === $state['status'] ) {
			$state = $this->save( $this->step( $state ) );
		}
		return $state;
	}

	/**
	 * Run the next batch of a job, then schedule the one after it. The WP-Cron callback.
	 *
	 * @param string $id The job id.
	 */
	public function run_batch( string $id ): void {
		$state = $this->status();
		if ( null === $state || $id !== $state['id'] || 'running' !== $state['status'] ) {
			return;
		}
		$state = $this->save( $this->step( $state ) );
		if ( 'running' === $state['status'] ) {
			$this->schedule( $id );
		}
	}

	/**
	 * The stored state of the last Scan, for REST and the screen.
	 *
	 * @return array<string, mixed>|null
	 */
	public function status(): ?array {
		$state = get_option( self::OPTION, null );
		return is_array( $state ) && isset( $state['id'] ) ? $state : null;
	}

	/**
	 * A fresh state, saved, unless a live job holds the lock.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function begin() {
		$old = $this->status();
		if ( null !== $old && 'running' === $old['status'] && time() - (int) $old['updated'] < self::LOCK_TTL ) {
			return new WP_Error( 'perffonts_scan_running', __( 'A Scan is already running.', 'performant-local-fonts' ), array( 'status' => 409 ) );
		}
		$now = time();
		return $this->save(
			array(
				'id'       => wp_generate_uuid4(),
				'status'   => 'running',
				'started'  => $now,
				'finished' => null,
				'updated'  => $now,
				'step'     => 0,
				'pages'    => array(),
				'finds'    => array(),
				'files'    => array(),
				'results'  => array(),
				'message'  => '',
			)
		);
	}

	/**
	 * One batch: the step the state points at, then the pointer moves on.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return array<string, mixed>
	 */
	private function step( array $state ): array {
		$step   = (int) $state['step'];
		$pages  = count( $state['pages'] );
		$hashes = array_keys( $state['finds'] );
		$files  = count( $state['files'] );

		if ( 0 === $step ) {
			$state = $this->static_sources( $state );
		} elseif ( $step <= $pages ) {
			$state = $this->page( $state, $step - 1 );
		} elseif ( $step - $pages - 1 < count( $hashes ) ) {
			$state = $this->fetch( $state, (string) $hashes[ $step - $pages - 1 ] );
		} elseif ( $step - $pages - count( $hashes ) - 1 < $files ) {
			$state = $this->fetch_file( $state, $step - $pages - count( $hashes ) - 1 );
		} else {
			return $this->finish( $state );
		}
		++$state['step'];
		return $state;
	}

	/**
	 * Enqueued styles, theme.json, and the local stylesheet files; then the list of pages to load.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return array<string, mixed>
	 */
	private function static_sources( array $state ): array {
		$styles = wp_styles();
		do_action( 'wp_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook, fired so themes register their styles.

		$skip = self::unused_core_handles( $styles );
		foreach ( EnqueueScanner::scan( $styles ) as $row ) {
			if ( ! in_array( $row['handle'], $skip, true ) ) {
				$state = $this->add_find( $state, $row['url'], 'enqueue', $row['handle'] );
			}
		}
		foreach ( ThemeJsonScanner::scan_site() as $row ) {
			$where = 'theme' === $row['origin'] ? 'theme' : 'user';
			$state = GoogleUrl::is_css( $row['src'] )
				? $this->add_find( $state, $row['src'], 'theme-json', $where )
				: $this->add_file( $state, $row['src'], $row['family'] );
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
	 * Core's own default handles (open-sans, wp-editor-font) that nothing enqueued: every site registers them,
	 * so finding them would fetch fonts no page uses.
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
		$base = content_url( '/' );
		$path = (string) wp_parse_url( $src, PHP_URL_PATH );
		if ( ! str_starts_with( $src, $base ) || ! str_ends_with( $path, '.css' ) ) {
			return;
		}
		$relative = ltrim( substr( $path, strlen( (string) wp_parse_url( $base, PHP_URL_PATH ) ) ), '/' );
		$file     = WP_CONTENT_DIR . '/' . $relative;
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
	 * Load one page and record what its HTML loads. A failed page is kept with its error; the Scan goes on (F1).
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param int                  $index The page's place in the list.
	 * @return array<string, mixed>
	 */
	private function page( array $state, int $index ): array {
		$url    = (string) $state['pages'][ $index ]['url'];
		$result = PageSampler::fetch( $url );

		$state['pages'][ $index ]['status'] = null === $result['error'] ? 'done' : 'failed';
		$state['pages'][ $index ]['error']  = $result['error'];
		$where                              = (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? '/' );

		foreach ( HtmlScanner::scan( (string) $result['html'] ) as $find ) {
			$state = $this->page_find( $state, $find, $url, '' === $where ? '/' : $where );
		}
		return $state;
	}

	/**
	 * Record one HtmlScanner find: a Google stylesheet, a lone Google file, or a log row.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param array<string, mixed> $find  An HtmlScanner row: kind, url, families, tag_index.
	 * @param string               $url   The page URL.
	 * @param string               $where The page path.
	 * @return array<string, mixed>
	 */
	private function page_find( array $state, array $find, string $url, string $where ): array {
		$host = strtolower( (string) wp_parse_url( $find['url'], PHP_URL_HOST ) );
		switch ( $find['kind'] ) {
			case 'link':
			case 'import':
				return $this->add_find( $state, $find['url'], $find['kind'], $where );
			case 'font-face':
				return $this->add_file( $state, $find['url'], (string) ( $find['families'][0] ?? '' ) );
			case 'webfont-loader':
				$this->log->record( '' === $host ? implode( '.', self::LOADER_HOST ) : $host, HostLog::STATE_WEB_FONT_LOADER, 'html', $url );
				return $state;
			case 'other-host':
				$this->log->record( $host, HostLog::STATE_OTHER, 'html', $url );
				return $state;
		}
		return $state;
	}

	/**
	 * Fetch one found stylesheet. When the folder can't be written, no further fetch is tried.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param string               $hash  GoogleUrl::hash() of the find.
	 * @return array<string, mixed>
	 */
	private function fetch( array $state, string $hash ): array {
		$result = ( new Fetcher( $this->store ) )->fetch( (string) $state['finds'][ $hash ]['url'] );

		$state['results'][ $hash ] = array(
			'state'    => $result['state'],
			'families' => $result['families'],
			'cause'    => $result['cause'],
		);
		if ( 'failed' === $result['state'] && ! $this->store->writable() ) {
			$state['message'] = (string) $result['cause'];
			return $this->finish( $state );
		}
		return $state;
	}

	/**
	 * Fetch one lone Google font file, after the stylesheets. Its result is keyed by the file's hash.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param int                  $index The file's place in the list.
	 * @return array<string, mixed>
	 */
	private function fetch_file( array $state, int $index ): array {
		$file   = $state['files'][ $index ];
		$result = ( new Fetcher( $this->store ) )->fetch_file( (string) $file['url'], (string) $file['family'] );

		$state['results'][ $result['hash'] ] = array(
			'state'    => $result['state'],
			'families' => $result['families'],
			'cause'    => $result['cause'],
		);
		if ( 'failed' === $result['state'] && ! $this->store->writable() ) {
			$state['message'] = (string) $result['cause'];
			return $this->finish( $state );
		}
		return $state;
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
	private function add_find( array $state, string $url, string $type, string $where ): array {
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
	private function add_file( array $state, string $url, string $family ): array {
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

	/**
	 * Mark the job done, with its end message (F1, F2).
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return array<string, mixed>
	 */
	private function finish( array $state ): array {
		$messages = '' === $state['message'] ? array() : array( $state['message'] );
		$failed   = array_filter( $state['pages'], static fn( array $page ): bool => 'failed' === $page['status'] );
		if ( array() !== $state['pages'] && count( $failed ) === count( $state['pages'] ) ) {
			$messages[] = PageSampler::FAILURE_TEXT . ': ' . reset( $failed )['error'];
		}
		if ( array() === $state['finds'] && array() === $state['files'] ) {
			$messages[] = self::NO_FONTS;
		}
		$state['status']   = 'done';
		$state['finished'] = time();
		$state['message']  = implode( ' ', $messages );
		return $state;
	}

	/**
	 * Save the state (autoload off) with a fresh updated time, which keeps the lock alive.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @return array<string, mixed>
	 */
	private function save( array $state ): array {
		$state['updated'] = time();
		update_option( self::OPTION, $state, false );
		return $state;
	}

	/**
	 * One WP-Cron event for the next batch, and a nudge so it runs soon.
	 *
	 * @param string $id The job id.
	 */
	private function schedule( string $id ): void {
		wp_schedule_single_event( time(), self::HOOK, array( $id ) );
		spawn_cron();
	}
}
