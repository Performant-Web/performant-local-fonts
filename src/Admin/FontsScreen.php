<?php
/**
 * Settings → Local Fonts: the plugin's one screen (SPEC F1, F3, F5, F6, F7, §9 Admin UI).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Admin;

use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;

/**
 * Renders the screen with WordPress admin classes; assets/fonts-screen.js does the Scan, progress, Re-fetch,
 * Remove all and preload save through FontsRest.
 */
final class FontsScreen {

	const SLUG = 'performant-local-fonts';

	/**
	 * The screen's hook suffix, once the menu is added.
	 *
	 * @var string|false
	 */
	private $hook = false;

	/**
	 * Hook the menu and the assets up.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Settings → Local Fonts, for administrators only.
	 */
	public function add_menu(): void {
		$this->hook = add_options_page(
			__( 'Local Fonts', 'performant-local-fonts' ),
			__( 'Local Fonts', 'performant-local-fonts' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Our script, on our screen only.
	 *
	 * @param string $hook_suffix The admin page being loaded.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( false === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}
		wp_enqueue_script( self::SLUG, plugins_url( 'assets/fonts-screen.js', PERFFONTS_FILE ), array(), PERFFONTS_VERSION, true );
		wp_add_inline_script(
			self::SLUG,
			'window.perffonts = ' . wp_json_encode(
				array(
					'root'    => esc_url_raw( rest_url( FontsRest::NAMESPACE ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'confirm' => __( 'Delete every font file the plugin stored? Your pages will load Google fonts from Google again until you Scan.', 'performant-local-fonts' ),
					'tooMany' => __( 'Choose up to two font files.', 'performant-local-fonts' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * The page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-local-fonts' ), '', array( 'response' => 403 ) );
		}
		$scan  = ( new ScanJob() )->status();
		$store = new FontStore();
		$log   = new HostLog();

		echo '<div class="wrap perffonts"><h1>' . esc_html__( 'Local Fonts', 'performant-local-fonts' ) . '</h1>';
		echo '<div id="perffonts-error" class="notice notice-error" role="alert" hidden><p></p></div>';
		if ( null === $scan ) {
			echo '<div id="perffonts-progress" hidden></div>';
			$this->empty_state();
		} else {
			$this->status_header( $scan, $log, $store );
			$this->progress( $scan );
			$this->scan_notes( $scan, $store );
			$this->families( $scan, $store );
			$this->preload( $store );
			$this->host_log( $log );
			$this->actions( $scan );
		}
		echo '</div>';
	}

	/**
	 * Before the first Scan.
	 */
	private function empty_state(): void {
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Not scanned yet', 'performant-local-fonts' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'A Scan loads up to 10 of your pages and downloads the Google Fonts they use from fonts.googleapis.com and fonts.gstatic.com to your own server.', 'performant-local-fonts' ) . '</p>';
		echo '<p><button type="button" class="button button-primary" data-perffonts="scan">' . esc_html__( 'Scan', 'performant-local-fonts' ) . '</button></p></div>';
	}

	/**
	 * The header: the first state that matches wins.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param HostLog             $log   The font host log.
	 * @param FontStore           $store The store.
	 */
	private function status_header( array $scan, HostLog $log, FontStore $store ): void {
		$failed   = $this->failed_families( $scan );
		$finished = (int) ( $scan['finished'] ?? 0 );
		if ( 'failed' === $scan['status'] || ( ! $store->writable() && array() !== $scan['finds'] ) ) {
			$cause = '' !== (string) $scan['message'] ? (string) $scan['message'] : ( $failed[0]['cause'] ?? __( 'The Scan did not finish.', 'performant-local-fonts' ) );
			$fix   = $store->writable() ? '' : ' ' . __( 'Make the folder writable by the web server, or ask your host.', 'performant-local-fonts' );
			$this->header( 'notice-error', __( 'Scan failed', 'performant-local-fonts' ), $cause . $fix );
		} elseif ( 'done' === $scan['status'] && $log->has_removed_since( (int) $scan['finished'] ) ) {
			$this->header( 'notice-warning', __( 'New Google font found: Scan again', 'performant-local-fonts' ), '' );
		} elseif ( array() !== $failed || array() !== $log->open_rows() ) {
			$this->header( 'notice-warning', __( 'Some fonts not replaced', 'performant-local-fonts' ), __( 'See the table below for each one and what to do.', 'performant-local-fonts' ) );
		} elseif ( 'done' === $scan['status'] ) {
			/* translators: %s: date and time of the last Scan, in the site's timezone. */
			$text = sprintf( __( 'Fonts served locally; no Google font host seen since %s', 'performant-local-fonts' ), (string) wp_date( 'j M Y, H:i', $finished ) );
			$this->header( 'notice-success', $text, '' );
		}
	}

	/**
	 * One status box.
	 *
	 * @param string $css     The notice class.
	 * @param string $title   The headline.
	 * @param string $details More words.
	 */
	private function header( string $css, string $title, string $details ): void {
		echo '<div class="notice ' . esc_attr( $css ) . ' inline perffonts-status"><p><strong>' . esc_html( $title ) . '</strong></p>';
		echo '' === $details ? '' : '<p>' . esc_html( $details ) . '</p>';
		echo '</div>';
	}

	/**
	 * The step of a running Scan; the script keeps it fresh.
	 *
	 * @param array<string,mixed> $scan The last Scan.
	 */
	private function progress( array $scan ): void {
		if ( 'running' !== $scan['status'] ) {
			echo '<div id="perffonts-progress" hidden></div>';
			return;
		}
		echo '<div id="perffonts-progress" class="notice notice-info inline" role="status"><p>' . esc_html( $this->progress_text( $scan ) ) . '</p></div>';
	}

	/**
	 * Pages and families done so far.
	 *
	 * @param array<string,mixed> $scan The last Scan.
	 */
	private function progress_text( array $scan ): string {
		return sprintf(
			/* translators: 1: pages loaded, 2: pages to load, 3: families done, 4: families found. */
			__( 'Scanning: pages %1$d of %2$d, families %3$d of %4$d', 'performant-local-fonts' ),
			min( (int) $scan['step'], count( $scan['pages'] ) ),
			count( $scan['pages'] ),
			count( $scan['results'] ),
			count( $scan['finds'] ) + count( $scan['files'] )
		);
	}

	/**
	 * Messages of the last Scan, and the page-cache and map-size lines.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param FontStore           $store The store.
	 */
	private function scan_notes( array $scan, FontStore $store ): void {
		if ( 'running' === $scan['status'] ) {
			return;
		}
		if ( '' !== (string) $scan['message'] && false === strpos( (string) $scan['message'], PageSampler::FAILURE_TEXT ) ) {
			echo '<p>' . esc_html( (string) $scan['message'] ) . '</p>';
		}
		foreach ( $scan['pages'] as $page ) {
			if ( 'failed' === $page['status'] && false !== strpos( (string) $scan['message'], PageSampler::FAILURE_TEXT ) ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html( PageSampler::FAILURE_TEXT ) . ': ' . esc_html( (string) $page['error'] ) . ' ';
				echo '<a href="' . esc_url( admin_url( 'site-health.php' ) ) . '">' . esc_html__( 'Check Site Health', 'performant-local-fonts' ) . '</a></p></div>';
				break;
			}
		}
		if ( $store->has_families() ) {
			echo '<p>' . esc_html__( 'If you use a page cache, clear it so visitors get the local fonts.', 'performant-local-fonts' ) . '</p>';
		}
		if ( $store->map_bytes() > 2048 ) {
			echo '<p>' . esc_html__( 'The list of stored fonts is over 2 KB, which slows every page a little. Remove fonts you no longer use.', 'performant-local-fonts' ) . '</p>';
		}
	}

	/**
	 * Failed results of the last Scan.
	 *
	 * @param array<string,mixed> $scan The last Scan.
	 * @return array<int,array<string,mixed>>
	 */
	private function failed_families( array $scan ): array {
		return array_values( array_filter( (array) $scan['results'], static fn( $r ): bool => 'failed' === ( $r['state'] ?? '' ) ) );
	}

	/**
	 * The families table.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param FontStore           $store The store.
	 */
	private function families( array $scan, FontStore $store ): void {
		$hashes = array_unique( array_merge( array_keys( $scan['finds'] ), array_keys( $scan['results'] ), array_keys( $store->all() ) ) );
		if ( array() === $hashes ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Families', 'performant-local-fonts' ) . '</h2><table class="widefat striped perffonts-families"><thead><tr>';
		foreach ( array( __( 'Family', 'performant-local-fonts' ), __( 'Found in', 'performant-local-fonts' ), __( 'State', 'performant-local-fonts' ), '' ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $hashes as $hash ) {
			$this->family_row( (string) $hash, $scan, $store );
		}
		echo '</tbody></table>';
	}

	/**
	 * One family row.
	 *
	 * @param string              $hash  The family id.
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param FontStore           $store The store.
	 */
	private function family_row( string $hash, array $scan, FontStore $store ): void {
		$entry  = $store->get( $hash );
		$result = $scan['results'][ $hash ] ?? null;
		$names  = (array) ( $entry['families'] ?? $result['families'] ?? $scan['finds'][ $hash ]['families'] ?? array() );
		$from   = array();
		foreach ( (array) ( $scan['finds'][ $hash ]['sources'] ?? array() ) as $source ) {
			$from[] = $source['type'] . ': ' . $source['where'];
		}
		$failed = null !== $result && 'failed' === $result['state'];
		echo '<tr' . ( $failed ? ' class="perffonts-failed"' : '' ) . '><td>' . esc_html( implode( ', ', $names ) ) . '</td><td>' . esc_html( implode( '; ', $from ) ) . '</td><td>';
		if ( $failed ) {
			echo '<span style="color:#b32d2e">' . esc_html__( 'Failed', 'performant-local-fonts' ) . ': ' . esc_html( (string) $result['cause'] ) . '</span>';
		} elseif ( null !== $entry ) {
			$dir   = trailingslashit( \Performant\LocalFonts\Lifecycle::folder() ) . $hash;
			$files = glob( $dir . '/*.woff2' );
			$files = is_array( $files ) ? $files : array();
			/* translators: 1: number of files, 2: size. */
			echo esc_html( sprintf( __( 'Stored: %1$d files, %2$s', 'performant-local-fonts' ), count( $files ), size_format( (int) array_sum( array_map( 'filesize', $files ) ) ) ) );
		} else {
			echo esc_html__( 'Not stored', 'performant-local-fonts' );
		}
		echo '</td><td>';
		if ( $failed || null !== $entry ) {
			echo '<button type="button" class="button" data-perffonts="refetch" data-id="' . esc_attr( $hash ) . '">' . esc_html__( 'Re-fetch', 'performant-local-fonts' ) . '</button>';
		}
		echo '</td></tr>';
	}

	/**
	 * The preload picker (F5).
	 *
	 * @param FontStore $store The store.
	 */
	private function preload( FontStore $store ): void {
		$options = ( new Preload( $store ) )->options();
		if ( array() === $options ) {
			return;
		}
		$settings = get_option( Preload::OPTION, array() );
		$chosen   = is_array( $settings ) ? (array) ( $settings['preload'] ?? array() ) : array();
		echo '<h2>' . esc_html__( 'Preload', 'performant-local-fonts' ) . '</h2><p>' . esc_html__( 'Choose up to two font files to load first.', 'performant-local-fonts' ) . '</p><form id="perffonts-preload">';
		foreach ( $options as $option ) {
			$label = trim( $option['family'] . ' ' . $option['weight'] . ' ' . $option['style'] . ' ' . (string) $option['subset'] );
			echo '<label style="display:block"><input type="checkbox" name="preload" value="' . esc_attr( $option['id'] ) . '"' . checked( in_array( $option['id'], $chosen, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save preload', 'performant-local-fonts' ) . '</button></p></form>';
	}

	/**
	 * The font host log (F6).
	 *
	 * @param HostLog $log The log.
	 */
	private function host_log( HostLog $log ): void {
		$rows = $log->rows();
		echo '<h2>' . esc_html__( 'Font hosts seen', 'performant-local-fonts' ) . '</h2>';
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No font host seen yet.', 'performant-local-fonts' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped perffonts-log"><thead><tr>';
		foreach ( array( 'Host', 'State', 'Source', 'Sample page', 'Count', 'Last seen', 'Fix' ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row['host'] ) . '</td><td>' . esc_html( $row['state'] ) . '</td><td>' . esc_html( $row['source'] ) . '</td><td>' . esc_html( $row['page'] ) . '</td><td>' . (int) $row['count'] . '</td><td>' . esc_html( (string) wp_date( 'j M Y, H:i', (int) $row['last_seen'] ) ) . '</td><td>' . esc_html( $log->fix( $row['state'] ) ) . ' <a href="' . esc_url( $log->learn_more( $row['state'] ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-local-fonts' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Scan again and Remove all.
	 *
	 * @param array<string,mixed> $scan The last Scan.
	 */
	private function actions( array $scan ): void {
		echo '<p><button type="button" class="button button-primary" data-perffonts="scan"' . ( 'running' === $scan['status'] ? ' disabled' : '' ) . '>' . esc_html__( 'Scan', 'performant-local-fonts' ) . '</button> ';
		echo '<button type="button" class="button" data-perffonts="remove">' . esc_html__( 'Remove all local fonts', 'performant-local-fonts' ) . '</button></p>';
	}
}
