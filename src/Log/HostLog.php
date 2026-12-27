<?php
/**
 * The font host log: which Google font hosts were seen, in what state, and where (SPEC F6, §9 component 14).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Log;

/**
 * One row per host, state and source, capped at MAX_ROWS. Stored with autoload off, so it costs nothing on a
 * page that has no Google font (SPEC §10).
 */
final class HostLog {

	const OPTION = 'perffonts_host_log';

	const MAX_ROWS = 500;

	const STATE_SERVED          = 'Served locally';
	const STATE_REMOVED         = 'Removed: Scan again';
	const STATE_STYLESHEET      = 'Found in a stylesheet file: not replaced';
	const STATE_WEB_FONT_LOADER = 'Web Font Loader: not replaced';
	const STATE_OTHER           = 'Other font host: not handled';
	const STATE_CHANGED         = 'Changed since the Scan: Scan again';

	const GUIDES_URL = 'https://performantweb.com/guides/local-fonts-';

	/**
	 * Every state, in the order the screen shows them.
	 *
	 * @return string[]
	 */
	public static function states(): array {
		return array(
			self::STATE_SERVED,
			self::STATE_REMOVED,
			self::STATE_STYLESHEET,
			self::STATE_WEB_FONT_LOADER,
			self::STATE_OTHER,
			self::STATE_CHANGED,
		);
	}

	/**
	 * Adds a row, or bumps the count and last seen of an existing one. Used by the Scan.
	 *
	 * @param string $host     The font host, e.g. fonts.googleapis.com.
	 * @param string $state    One of the STATE_ constants.
	 * @param string $source   Where it was found, e.g. html or css.
	 * @param string $page_url The page it was seen on; only its path is kept.
	 */
	public function record( string $host, string $state, string $source, string $page_url ): void {
		$rows = $this->stored();
		$key  = self::key( $host, $state, $source );
		if ( isset( $rows[ $key ] ) ) {
			++$rows[ $key ]['count'];
			$rows[ $key ]['last_seen'] = time();
		} else {
			$rows[ $key ] = $this->new_row( $host, $state, $source, $page_url );
		}
		$this->save( $rows );
	}

	/**
	 * Adds a row only when its key is not there yet. Used on the front end, so a page makes at most one write (SPEC §10).
	 *
	 * @param string $host     The font host.
	 * @param string $state    One of the STATE_ constants.
	 * @param string $source   Where it was found.
	 * @param string $page_url The page it was seen on.
	 * @return bool Whether a row was added.
	 */
	public function add_if_new( string $host, string $state, string $source, string $page_url ): bool {
		$rows = $this->stored();
		$key  = self::key( $host, $state, $source );
		if ( isset( $rows[ $key ] ) ) {
			return false;
		}
		$rows[ $key ] = $this->new_row( $host, $state, $source, $page_url );
		$this->save( $rows );
		return true;
	}

	/**
	 * Adds every row whose key is not there yet, in one write (none when nothing is new).
	 *
	 * @param array<int, array{0: string, 1: string, 2: string}> $entries  Host, state and source of each.
	 * @param string                                             $page_url The page they were seen on.
	 * @return int How many rows were added.
	 */
	public function add_all_if_new( array $entries, string $page_url ): int {
		$rows  = $this->stored();
		$added = 0;
		foreach ( $entries as list( $host, $state, $source ) ) {
			$key = self::key( $host, $state, $source );
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = $this->new_row( $host, $state, $source, $page_url );
				++$added;
			}
		}
		if ( $added ) {
			$this->save( $rows );
		}
		return $added;
	}

	/**
	 * Every row, most recently seen first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function rows(): array {
		$rows = array_values( $this->stored() );
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return $b['last_seen'] <=> $a['last_seen'];
			}
		);
		return $rows;
	}

	/**
	 * Every row that is not Served locally, for the status and the screen.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function open_rows(): array {
		return array_values(
			array_filter(
				$this->rows(),
				static function ( array $row ): bool {
					return self::STATE_SERVED !== $row['state'];
				}
			)
		);
	}

	/**
	 * Whether a host was found removed at or after a time (for the amber "New Google font found" header).
	 *
	 * @param int $time Unix seconds.
	 */
	public function has_removed_since( int $time ): bool {
		foreach ( $this->stored() as $row ) {
			if ( self::STATE_REMOVED === $row['state'] && $row['last_seen'] >= $time ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The plain-words fix for a state.
	 *
	 * @param string $state One of the STATE_ constants.
	 */
	public function fix( string $state ): string {
		$fixes = array(
			self::STATE_SERVED          => 'Nothing to do.',
			self::STATE_REMOVED         => 'Scan again to confirm the font is served locally.',
			self::STATE_STYLESHEET      => "Turn off CSS combining for this file, or ask the theme's author.",
			self::STATE_WEB_FONT_LOADER => 'Ask the theme or plugin author to load the font from a local file.',
			self::STATE_OTHER           => 'Ask the theme or plugin author to load this font from a local file.',
			self::STATE_CHANGED         => 'The file changed after the last Scan (often a theme or plugin update), so the original loads. Scan again to copy it.',
		);
		return $fixes[ $state ] ?? '';
	}

	/**
	 * The guide for a state.
	 *
	 * @param string $state One of the STATE_ constants.
	 */
	public function learn_more( string $state ): string {
		return self::GUIDES_URL . sanitize_title( $state );
	}

	/**
	 * The row key: host, state and source.
	 *
	 * @param string $host   The font host.
	 * @param string $state  The state.
	 * @param string $source The source.
	 */
	private static function key( string $host, string $state, string $source ): string {
		return $host . '|' . $state . '|' . $source;
	}

	/**
	 * A row for the first time it is seen.
	 *
	 * @param string $host     The font host.
	 * @param string $state    The state.
	 * @param string $source   The source.
	 * @param string $page_url The page; only its path is kept, so no query or visitor detail.
	 * @return array<string,mixed>
	 */
	private function new_row( string $host, string $state, string $source, string $page_url ): array {
		$path = wp_parse_url( $page_url, PHP_URL_PATH );
		$now  = time();
		return array(
			'host'       => $host,
			'state'      => $state,
			'source'     => $source,
			'page'       => is_string( $path ) && '' !== $path ? $path : '/',
			'count'      => 1,
			'first_seen' => $now,
			'last_seen'  => $now,
		);
	}

	/**
	 * Writes the rows, dropping the oldest first while over the cap. A corrupted option is written over.
	 *
	 * @param array<string,array<string,mixed>> $rows Rows keyed by key.
	 */
	private function save( array $rows ): void {
		$excess = count( $rows ) - self::MAX_ROWS;
		for ( $i = 0; $i < $excess; $i++ ) {
			unset( $rows[ $this->oldest_key( $rows ) ] );
		}
		// update_option() creates a missing option with autoload on, so a new one is added explicitly with it off.
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, $rows, '', false );
			return;
		}
		update_option( self::OPTION, $rows, false );
	}

	/**
	 * The key of the row with the smallest first_seen; ties go to the smallest key.
	 *
	 * @param array<string,array<string,mixed>> $rows Rows keyed by key.
	 */
	private function oldest_key( array $rows ): string {
		$oldest = null;
		foreach ( $rows as $key => $row ) {
			if ( null === $oldest || array( $row['first_seen'], $key ) < array( $rows[ $oldest ]['first_seen'], $oldest ) ) {
				$oldest = (string) $key;
			}
		}
		return (string) $oldest;
	}

	/**
	 * The stored rows keyed by key, always an array.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function stored(): array {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}
}
