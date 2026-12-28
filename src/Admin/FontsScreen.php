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
					'copied'  => __( 'Copied', 'performant-local-fonts' ),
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
			$this->settings( $store );
		} else {
			$this->status_header( $scan, $log, $store );
			$this->progress( $scan );
			$this->scan_notes( $scan, $store );
			$this->families( $scan, $store );
			$this->loader_line( $scan, $log );
			$this->stylesheet_files( $scan, $store, $log );
			$this->settings( $store );
			$this->host_log( $log );
			$this->actions( $scan );
		}
		$this->diagnostics();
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
		$state = Diagnostics::header_state( $scan, $log, $store );
		if ( null !== $state ) {
			$this->header( $state[0], $state[1], $state[2] );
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
		if ( $store->autoload_bytes() > FontStore::AUTOLOAD_BUDGET ) {
			echo '<p>' . esc_html__( 'The list of stored fonts is over 3 KB, which slows every page a little. Remove fonts you no longer use.', 'performant-local-fonts' ) . '</p>';
		}
	}

	/**
	 * The families table.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param FontStore           $store The store.
	 */
	private function families( array $scan, FontStore $store ): void {
		// Stylesheet files share the results list under "file:" keys, and the loader under "loader"; neither is a family.
		$results = array_filter( array_keys( $scan['results'] ), static fn( $key ): bool => 0 !== strpos( (string) $key, 'file:' ) && 'loader' !== $key );
		$hashes  = array_unique( array_merge( array_keys( $scan['finds'] ), $results, array_keys( $store->all() ) ) );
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
	 * The Web Font Loader line (F10): nothing when the last Scan found no loader.
	 *
	 * @param array<string,mixed> $scan The last Scan.
	 * @param HostLog             $log  The font host log.
	 */
	private function loader_line( array $scan, HostLog $log ): void {
		$loader = $scan['results']['loader'] ?? null;
		if ( null === $loader ) {
			return;
		}
		if ( 'stored' === $loader['state'] ) {
			echo '<p>' . esc_html__( 'Web Font Loader: served locally from your site.', 'performant-local-fonts' ) . '</p>';
			return;
		}
		/* translators: %s: why the Web Font Loader could not be replaced. */
		$text = sprintf( __( 'Web Font Loader: not replaced. %s', 'performant-local-fonts' ), (string) $loader['cause'] );
		echo '<p>' . esc_html( $text ) . ' ' . esc_html( $log->fix( HostLog::STATE_WEB_FONT_LOADER ) );
		echo ' <a href="' . esc_url( $log->learn_more( HostLog::STATE_WEB_FONT_LOADER ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-local-fonts' ) . '</a></p>';
	}

	/**
	 * The Stylesheet files table (SPEC F9): each stored copy with its state, then each file the Scan did not copy.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param FontStore           $store The store.
	 * @param HostLog             $log   The font host log.
	 */
	private function stylesheet_files( array $scan, FontStore $store, HostLog $log ): void {
		$rows = $this->stylesheet_rows( $scan, $store, $log );
		if ( array() === $rows ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Stylesheet files', 'performant-local-fonts' ) . '</h2><table class="widefat striped perffonts-files"><thead><tr>';
		foreach ( array( __( 'File', 'performant-local-fonts' ), __( 'Size', 'performant-local-fonts' ), __( 'State', 'performant-local-fonts' ), __( 'Fix', 'performant-local-fonts' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row['file'] ) . '</td><td>' . esc_html( $row['size'] ) . '</td><td>' . esc_html( $row['state'] ) . '</td><td>' . esc_html( $row['fix'] );
			if ( '' !== $row['learn'] ) {
				echo ' <a href="' . esc_url( $row['learn'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn more', 'performant-local-fonts' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The rows of the Stylesheet files table, by path. Nothing when there is no copy and no file the Scan found.
	 *
	 * @param array<string,mixed> $scan  The last Scan.
	 * @param FontStore           $store The store.
	 * @param HostLog             $log   The font host log.
	 * @return array<int,array{file:string,size:string,state:string,fix:string,learn:string}>
	 */
	private function stylesheet_rows( array $scan, FontStore $store, HostLog $log ): array {
		$rows = array();
		foreach ( $store->copies() as $relative => $record ) {
			$current = $store->matches_source( (string) $relative, $record );
			$rows[]  = array(
				'file'  => (string) $relative,
				'size'  => (string) size_format( (int) $record['size'] ),
				'state' => $current ? __( 'Served from a local copy', 'performant-local-fonts' ) : HostLog::STATE_CHANGED,
				'fix'   => $log->fix( $current ? HostLog::STATE_SERVED : HostLog::STATE_CHANGED ),
				'learn' => $current ? '' : $log->learn_more( HostLog::STATE_CHANGED ),
			);
		}
		$copied = array_column( $rows, 'file' );
		foreach ( (array) $scan['results'] as $key => $result ) {
			$relative = substr( (string) $key, 5 );
			if ( 0 !== strpos( (string) $key, 'file:' ) || 'stored' === ( $result['state'] ?? '' ) || in_array( $relative, $copied, true ) ) {
				continue;
			}
			$rows[] = array(
				'file'  => $relative,
				'size'  => '-',
				'state' => (string) ( $result['cause'] ?? '' ),
				'fix'   => $log->fix( HostLog::STATE_STYLESHEET ),
				'learn' => '',
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => strcmp( $a['file'], $b['file'] ) );
		return $rows;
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
			$label  = 'webfont-loader' === $source['type'] ? __( 'Web Font Loader', 'performant-local-fonts' ) : $source['type'];
			$from[] = $label . ': ' . $source['where'];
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
	 * The settings form: the preload picker (F5) and Keep data on uninstall (SPEC §14). One Save button saves both.
	 *
	 * @param FontStore $store The store.
	 */
	private function settings( FontStore $store ): void {
		$options  = ( new Preload( $store ) )->options();
		$settings = get_option( Preload::OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$chosen   = (array) ( $settings['preload'] ?? array() );
		echo '<form id="perffonts-preload">';
		if ( array() !== $options ) {
			echo '<h2>' . esc_html__( 'Preload', 'performant-local-fonts' ) . '</h2><p>' . esc_html__( 'Choose up to two font files to load first.', 'performant-local-fonts' ) . '</p>';
			foreach ( $options as $option ) {
				$label = trim( $option['family'] . ' ' . $option['weight'] . ' ' . $option['style'] . ' ' . (string) $option['subset'] );
				echo '<label style="display:block"><input type="checkbox" name="preload" value="' . esc_attr( $option['id'] ) . '"' . checked( in_array( $option['id'], $chosen, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
			}
		}
		echo '<p><label><input type="checkbox" name="keep_data"' . checked( ! empty( $settings['keep_data'] ), true, false ) . '> ' . esc_html__( 'Keep fonts and settings when the plugin is deleted', 'performant-local-fonts' ) . '</label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save settings', 'performant-local-fonts' ) . '</button></p></form>';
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

	/**
	 * Copy diagnostics (CORE C8): readable without JavaScript; the button only copies.
	 */
	private function diagnostics(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-local-fonts' ) . '</h2>';
		echo '<p>' . esc_html__( 'Paste this when you ask for help. Nothing is sent anywhere by this plugin.', 'performant-local-fonts' ) . '</p>';
		echo '<textarea id="perffonts-diagnostics" class="large-text code" rows="12" readonly>' . esc_textarea( ( new Diagnostics() )->text() ) . '</textarea>';
		echo '<p><button type="button" class="button" data-perffonts="copy">' . esc_html__( 'Copy', 'performant-local-fonts' ) . '</button> ';
		echo '<span id="perffonts-copied" aria-live="polite"></span></p>';
	}
}
