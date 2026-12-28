<?php
/**
 * The Scan as a batched, resumable WP-Cron job: detect, log, then fetch one stylesheet or lone file per batch (SPEC F1-F3, §9 component 7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Scan;

use Performant\LocalFonts\Detect\HtmlScanner;
use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Fetch\Fetcher;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Store\FontStore;
use WP_Error;

/**
 * Step 0 reads the static sources, the next steps load one page each, the last steps fetch one stylesheet each.
 * The state is saved after every batch, so a lost batch is simply run again (SPEC §10, §12).
 *
 * A batch is exactly one unit: step 0, one page, or one family's stylesheet or lone file. There is no cut-off
 * inside a family's fetch, because SPEC §6 rule 3 (never half a family) outranks the 20-second batch budget of
 * SPEC §10. Each request has a 10-second timeout (Fetcher::TIMEOUT), so a fetch is bounded by its request count.
 */
final class ScanJob {

	const OPTION = 'perffonts_scan';
	const HOOK   = 'perffonts_scan_batch';

	const NO_FONTS = 'No Google fonts found';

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
	 * Reads a script file for Web Font Loader configs; null reads the file.
	 *
	 * @var callable|null
	 */
	private $file_reader;

	/**
	 * Constructor.
	 *
	 * @param FontStore|null $store       The font store.
	 * @param HostLog|null   $log         The font log.
	 * @param callable|null  $file_reader A test double for reading a script file.
	 */
	public function __construct( ?FontStore $store = null, ?HostLog $log = null, ?callable $file_reader = null ) {
		$this->store       = $store ?? new FontStore();
		$this->log         = $log ?? new HostLog();
		$this->file_reader = $file_reader;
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
	 * @return array<string, mixed>|WP_Error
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
	 * A fresh saved state, unless a live job holds the lock.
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
				'copies'   => array(),
				'results'  => array(),
				'wfl'      => WebFontSources::empty_state(),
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
		$lone   = $pages + count( $hashes ) + count( $state['files'] );

		if ( 0 === $step ) {
			$state = ( new StaticSources( $this->log ) )->read( $state );
		} elseif ( $step <= $pages ) {
			$state = $this->page( $state, $step - 1 );
		} elseif ( $step - $pages - 1 < count( $hashes ) ) {
			$hash  = (string) $hashes[ $step - $pages - 1 ];
			$state = $this->record( $state, $hash, ( new Fetcher( $this->store ) )->fetch( (string) $state['finds'][ $hash ]['url'] ) );
		} elseif ( $step - $pages - count( $hashes ) - 1 < count( $state['files'] ) ) {
			$state = $this->fetch_file( $state, $step - $pages - count( $hashes ) - 1 );
		} elseif ( $step - $lone - 1 < count( (array) ( $state['copies'] ?? array() ) ) ) {
			$state = $this->copy_file( $state, $step - $lone - 1 );
			if ( 'running' !== $state['status'] ) {
				return $state;
			}
		} elseif ( $step - $lone - count( (array) ( $state['copies'] ?? array() ) ) - 1 < 1 ) {
			$state = ( new WebFontSources( $this->log, $this->file_reader ) )->build_loader( $state, $this->store );
			if ( ! $this->store->writable() && ( $state['results']['loader']['state'] ?? '' ) === 'failed' ) {
				$state['message'] = "Can't write to wp-content/uploads/performant-local-fonts";
				return $this->finish( $state, true );
			}
		} else {
			return $this->finish( $state );
		}
		++$state['step'];
		return $state;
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

		$where = '' === $where ? '/' : $where;
		$finds = HtmlScanner::scan( (string) $result['html'] );
		foreach ( $finds as $find ) {
			$state = $this->page_find( $state, $find, $url, $where );
		}
		return ( new WebFontSources( $this->log, $this->file_reader ) )->read_page( $state, (string) $result['html'], $finds, $where, $url );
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
				return StaticSources::add_find( $state, $find['url'], $find['kind'], $where );
			case 'font-face':
				return StaticSources::add_file( $state, $find['url'], (string) ( $find['families'][0] ?? '' ) );
			case 'webfont-loader': // Read, and logged, by WebFontSources::read_page().
				return $state;
			case 'other-host':
				$this->log->record( $host, HostLog::STATE_OTHER, 'html', $url );
				return $state;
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
		return $this->record( $state, (string) $result['hash'], $result );
	}

	/**
	 * Copy one enqueued stylesheet file, after every family is fetched (F9). A file not copied gets a log row with the
	 * cause; only an unwritable folder ends the Scan.
	 *
	 * @param array<string, mixed> $state The job state.
	 * @param int                  $index The file's place in the list.
	 * @return array<string, mixed>
	 */
	private function copy_file( array $state, int $index ): array {
		$this->prune_copies( $state );
		$item     = $state['copies'][ $index ];
		$relative = (string) $item['relative'];
		$checked  = FileCopier::check( (string) $item['src'] );
		$done     = is_wp_error( $checked ) ? $checked : FileCopier::copy( $checked, $this->store );
		$result   = array(
			'state' => 'stored',
			'cause' => '',
		);
		if ( is_wp_error( $done ) ) {
			$result = array(
				'state' => 'perffonts_copy_limit' === $done->get_error_code() ? 'skipped' : 'failed',
				'cause' => $done->get_error_message(),
			);
			( new StaticSources( $this->log ) )->log_stylesheet_file( $relative, $result['cause'] );
		}
		$state['results'][ 'file:' . $relative ] = $result;
		if ( is_wp_error( $done ) && 'perffonts_copy_unwritable' === $done->get_error_code() && ! $this->store->writable() ) {
			$state['message'] = "Can't write to wp-content/uploads/performant-local-fonts";
			return $this->finish( $state, true );
		}
		return $state;
	}

	/**
	 * Delete the copy of every file this Scan did not find, so a stale copy never serves (SPEC §7).
	 *
	 * @param array<string, mixed> $state The job state.
	 */
	private function prune_copies( array $state ): void {
		$kept = array_column( (array) ( $state['copies'] ?? array() ), 'relative' );
		foreach ( array_keys( $this->store->copies() ) as $relative ) {
			if ( ! in_array( $relative, $kept, true ) ) {
				$this->store->delete_copy( (string) $relative );
			}
		}
	}

	/**
	 * Keep a fetch result. A failure with the folder not writable ends the Scan as failed (SPEC §9 Admin UI, F3).
	 *
	 * @param array<string, mixed> $state  The job state.
	 * @param string               $key    The result's key.
	 * @param array<string, mixed> $result A Fetcher result.
	 * @return array<string, mixed>
	 */
	private function record( array $state, string $key, array $result ): array {
		$state['results'][ $key ] = array_intersect_key( $result, array_flip( array( 'state', 'families', 'cause' ) ) );
		if ( 'failed' === $result['state'] && ! $this->store->writable() ) {
			$state['message'] = (string) $result['cause'];
			return $this->finish( $state, true );
		}
		return $state;
	}

	/**
	 * Mark the job done, with its end message (F1, F2); failed when the uploads folder can't be written.
	 *
	 * @param array<string, mixed> $state      The job state.
	 * @param bool                 $unwritable Whether the Scan ended because the folder is not writable.
	 * @return array<string, mixed>
	 */
	private function finish( array $state, bool $unwritable = false ): array {
		$this->prune_copies( $state );
		$messages = '' === $state['message'] ? array() : array( $state['message'] );
		$failed   = array_filter( $state['pages'], static fn( array $page ): bool => 'failed' === $page['status'] );
		if ( array() !== $failed && count( $failed ) === count( $state['pages'] ) ) {
			$messages[] = PageSampler::FAILURE_TEXT . ': ' . reset( $failed )['error'];
		}
		if ( array() === $state['finds'] && array() === $state['files'] ) {
			$messages[] = self::NO_FONTS;
		}
		$state['status']   = $unwritable ? 'failed' : 'done';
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
