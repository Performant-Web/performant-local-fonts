<?php
/**
 * WP-CLI: wp local-fonts scan, status, clear (SPEC F8, §9 component 16).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Cli;

use Performant\LocalFonts\Admin\FontsRest;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Store\FontStore;

/**
 * Developers run a Scan from a terminal to see whether a theme update brought a Google font back.
 * Output goes through four small methods so a test can stand in for WP_CLI.
 */
class Command {

	/**
	 * Run a Scan now and print each family's result. Exits 1 when any family failed.
	 */
	public function scan(): void {
		$state = ( new ScanJob() )->run_all();
		if ( is_wp_error( $state ) ) {
			$this->fail( $state->get_error_message() );
			return;
		}
		$failed = false;
		foreach ( $this->result_lines( $state ) as $line ) {
			$failed = $failed || str_contains( $line, 'failed:' );
			$this->line( $line );
		}
		if ( '' !== $state['message'] ) {
			$this->line( $state['message'] );
		}
		if ( $failed ) {
			$this->halt( 1 );
		}
	}

	/**
	 * Show the stored families, the copied stylesheet files, the total size, the last Scan and the font host log's open rows.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv. Default table.
	 *
	 * @param array<int,string>    $args  Unused.
	 * @param array<string,string> $assoc Flags.
	 */
	public function status( $args = array(), $assoc = array() ): void {
		unset( $args );
		$format = (string) ( $assoc['format'] ?? 'table' );
		$store  = new FontStore();
		$scan   = ( new ScanJob() )->status();

		$rows = array();
		foreach ( $store->all() as $entry ) {
			$rows[] = array(
				'families' => implode( ', ', (array) $entry['families'] ),
				'files'    => $this->file_count( $entry ),
				'size'     => size_format( $this->entry_bytes( $entry ) ),
			);
		}
		if ( array() === $rows && null === $scan ) {
			$this->line( 'Not scanned yet' );
		} else {
			$this->table( $rows, array( 'families', 'files', 'size' ), $format );
			$this->line( 'Total size: ' . size_format( $store->total_bytes() ) );
			$this->line( 'Last Scan: ' . ( null !== $scan && $scan['finished'] ? gmdate( 'Y-m-d H:i:s', (int) $scan['finished'] ) . ' UTC' : 'not finished' ) );
		}
		$loader = $store->loader_url();
		if ( null !== $loader ) {
			$file = Lifecycle::folder() . '/webfont/webfont.js';
			$this->line( 'Web Font Loader: served locally (webfont/webfont.js, ' . size_format( is_file( $file ) ? (int) filesize( $file ) : 0 ) . ')' );
		}
		$copies = $this->copy_rows();
		if ( array() !== $copies ) {
			$this->table( $copies, array( 'file', 'size', 'state' ), $format );
		}
		$open = array_map(
			static fn( array $row ): array => array(
				'host'   => $row['host'],
				'state'  => $row['state'],
				'source' => $row['source'],
				'page'   => $row['page'],
			),
			( new HostLog() )->open_rows()
		);
		if ( array() !== $open ) {
			$this->table( $open, array( 'host', 'state', 'source', 'page' ), $format );
		}
	}

	/**
	 * Remove every stored family, as the Local Fonts screen's Remove all does. The host log stays.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Don't ask to confirm.
	 *
	 * @param array<int,string>    $args  Unused.
	 * @param array<string,string> $assoc Flags.
	 */
	public function clear( $args = array(), $assoc = array() ): void {
		unset( $args );
		if ( empty( $assoc['yes'] ) ) {
			$this->confirm( 'Remove every stored font family?' );
		}
		$this->line( sprintf( 'Removed %d entries.', FontsRest::remove_all_families() ) );
	}

	/**
	 * The stored stylesheet copies, as the "Copied stylesheet files" table: Current while the source is unchanged.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function copy_rows(): array {
		$rows = array();
		foreach ( ( new FontStore() )->copies() as $relative => $record ) {
			clearstatcache( true, WP_CONTENT_DIR . '/' . $relative );
			$stat   = @stat( WP_CONTENT_DIR . '/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions -- One stat; a missing file is "changed".
			$same   = is_array( $stat ) && $stat['size'] === (int) $record['size'] && $stat['mtime'] === (int) $record['mtime'];
			$rows[] = array(
				'file'  => (string) $relative,
				'size'  => size_format( (int) $record['size'] ),
				'state' => $same ? 'Current' : 'Changed since the Scan',
			);
		}
		return $rows;
	}

	/**
	 * One line per Google stylesheet and lone file.
	 *
	 * @param array<string,mixed> $state The finished Scan state.
	 * @return string[]
	 */
	private function result_lines( array $state ): array {
		$lines = array();
		foreach ( $state['finds'] as $hash => $find ) {
			$sources = array_map( static fn( array $s ): string => $s['type'] . ':' . $s['where'], $find['sources'] );
			$lines[] = $this->line_for( (array) $find['families'], $sources, $state['results'][ $hash ] ?? null );
		}
		foreach ( $state['files'] as $file ) {
			$result  = $state['results'][ md5( $file['url'] ) ] ?? null;
			$lines[] = $this->line_for( array( $file['family'] ), array( 'font-face' ), $result );
		}
		foreach ( (array) ( $state['copies'] ?? array() ) as $copy ) {
			$result  = $state['results'][ 'file:' . $copy['relative'] ] ?? null;
			$lines[] = null !== $result && 'stored' === $result['state']
				? $copy['relative'] . ': copied'
				: sprintf( '%s: not copied (%s)', $copy['relative'], $result['cause'] ?? 'not run' );
		}
		$loader = $state['results']['loader'] ?? null;
		if ( null !== $loader ) {
			$lines[] = 'stored' === $loader['state'] ? 'Web Font Loader: served locally' : 'Web Font Loader: not replaced (' . $loader['cause'] . ')';
		}
		return $lines;
	}

	/**
	 * Format one result line.
	 *
	 * @param string[]                 $families Family names.
	 * @param string[]                 $sources  Where each was found.
	 * @param array<string,mixed>|null $result   The fetch result.
	 */
	private function line_for( array $families, array $sources, ?array $result ): string {
		$outcome = null === $result ? 'not fetched' : $result['state'];
		if ( 'failed' === $outcome ) {
			$outcome .= ': ' . $result['cause'];
		}
		return sprintf( '%s [%s] %s', implode( ', ', array_filter( $families ) ), implode( '; ', $sources ), $outcome );
	}

	/**
	 * Files in an entry's folder.
	 *
	 * @param array<string,mixed> $entry A map entry.
	 */
	private function file_count( array $entry ): int {
		return count( $this->entry_files( $entry ) );
	}

	/**
	 * Bytes of an entry's font files.
	 *
	 * @param array<string,mixed> $entry A map entry.
	 */
	private function entry_bytes( array $entry ): int {
		return (int) array_sum( array_map( 'filesize', $this->entry_files( $entry ) ) );
	}

	/**
	 * The font files in an entry's folder.
	 *
	 * @param array<string,mixed> $entry A map entry.
	 * @return string[]
	 */
	private function entry_files( array $entry ): array {
		$dir   = dirname( Lifecycle::folder() . '/' . $entry['path'] );
		$files = glob( $dir . '/*.woff2' );
		return false === $files ? array() : $files;
	}

	/**
	 * Print a line.
	 *
	 * @param string $text The text.
	 */
	protected function line( string $text ): void {
		\WP_CLI::line( $text );
	}

	/**
	 * Stop with an error message (exit 1).
	 *
	 * @param string $text The message.
	 */
	protected function fail( string $text ): void {
		\WP_CLI::error( $text );
	}

	/**
	 * End with an exit code.
	 *
	 * @param int $code The code.
	 */
	protected function halt( int $code ): void {
		\WP_CLI::halt( $code );
	}

	/**
	 * Ask the user to confirm; WP-CLI stops when they decline.
	 *
	 * @param string $question The question.
	 */
	protected function confirm( string $question ): void {
		\WP_CLI::confirm( $question );
	}

	/**
	 * Print rows in a format.
	 *
	 * @param array<int,array<string,mixed>> $rows   The rows.
	 * @param string[]                       $fields Column names.
	 * @param string                         $format table, json or csv.
	 */
	protected function table( array $rows, array $fields, string $format ): void {
		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}
}
