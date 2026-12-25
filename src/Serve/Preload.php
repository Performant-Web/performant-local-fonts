<?php
/**
 * The owner's preloaded font files, printed only on pages that use the family (SPEC F5, §9 component 13).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Serve;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\CssRewriter;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Store\FontStore;
use WP_Error;

/**
 * At most two choices, in the autoloaded perffonts_settings option, so a page costs no query (SPEC §10).
 */
final class Preload {

	const OPTION = 'perffonts_settings';
	const MAX    = 2;

	/**
	 * The font map.
	 *
	 * @var FontStore
	 */
	private FontStore $store;

	/**
	 * Ids already printed on this request.
	 *
	 * @var string[]
	 */
	private array $printed = array();

	/**
	 * Takes the font map.
	 *
	 * @param FontStore $store The font map.
	 */
	public function __construct( FontStore $store ) {
		$this->store = $store;
	}

	/**
	 * Hooks wp_head, only when a choice is saved.
	 */
	public function register(): void {
		$autoloaded = wp_load_alloptions();
		$settings   = maybe_unserialize( $autoloaded[ self::OPTION ] ?? '' );
		if ( is_array( $settings ) && ! empty( $settings['preload'] ) ) {
			add_action( 'wp_head', array( $this, 'print_tags' ), 1 );
		}
	}

	/**
	 * Every face the owner can choose, ordered by family, weight, style.
	 *
	 * @return array<int, array{id: string, family: string, weight: string, style: string, subset: ?string}>
	 */
	public function options(): array {
		$options = array();
		foreach ( $this->store->all() as $hash => $entry ) {
			$css = 'file' === ( $entry['kind'] ?? '' ) ? null : $this->store->css( (string) $hash );
			foreach ( null === $css ? array() : $this->preferred( CssRewriter::faces( $css ) ) as $face ) {
				$file      = basename( (string) wp_parse_url( $face['url'], PHP_URL_PATH ) );
				$options[] = array(
					'id'     => $hash . ':' . $file,
					'family' => $face['family'],
					'weight' => $face['weight'],
					'style'  => $face['style'],
					'subset' => $face['subset'],
				);
			}
		}
		usort(
			$options,
			static fn( array $a, array $b ): int => array( strtolower( $a['family'] ), (float) $a['weight'], $a['style'] )
				<=> array( strtolower( $b['family'] ), (float) $b['weight'], $b['style'] )
		);
		return $options;
	}

	/**
	 * Stores up to two choices from options().
	 *
	 * @param array<int, mixed> $ids Option ids.
	 * @return true|WP_Error
	 */
	public function save( array $ids ) {
		$ids = array_values( array_unique( array_map( 'strval', $ids ) ) );
		if ( count( $ids ) > self::MAX || array_diff( $ids, wp_list_pluck( $this->options(), 'id' ) ) ) {
			return new WP_Error( 'perffonts_preload_invalid', __( 'Choose up to two font files from the list.', 'performant-local-fonts' ), array( 'status' => 400 ) );
		}
		$settings            = get_option( self::OPTION, array() );
		$settings            = is_array( $settings ) ? $settings : array();
		$settings['preload'] = $ids;
		update_option( self::OPTION, $settings, true );
		return true;
	}

	/**
	 * Prints the tags for the families WordPress enqueued on this page.
	 */
	public function print_tags(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() || PageSampler::is_scan_request() ) {
			return;
		}
		echo $this->tags_for( $this->enqueued_hashes() ); // phpcs:ignore WordPress.Security.EscapeOutput -- Built from esc_url() below.
	}

	/**
	 * The preload tags for the saved choices whose family is in $hashes, skipping any already printed.
	 *
	 * @param string[] $hashes Stylesheet hashes used by the page.
	 */
	public function tags_for( array $hashes ): string {
		$settings = get_option( self::OPTION, array() );
		$ids      = is_array( $settings ) && is_array( $settings['preload'] ?? null ) ? $settings['preload'] : array();
		$base     = wp_upload_dir()['baseurl'] . '/' . Lifecycle::FOLDER_NAME . '/';
		$out      = '';
		foreach ( $ids as $id ) {
			list( $hash, $file ) = array_pad( explode( ':', (string) $id, 2 ), 2, '' );
			if ( ! in_array( $hash, $hashes, true ) || in_array( $id, $this->printed, true ) || ! $this->exists( $hash, $file ) ) {
				continue;
			}
			$this->printed[] = $id;
			$out            .= '<link rel="preload" href="' . esc_url( $base . $hash . '/' . $file ) . '" as="font" type="font/woff2" crossorigin>' . "\n";
		}
		return $out;
	}

	/**
	 * Hashes of the Google stylesheets WordPress enqueued for this request.
	 *
	 * @return string[]
	 */
	private function enqueued_hashes(): array {
		$styles = wp_styles();
		$hashes = array();
		foreach ( $styles->queue as $handle ) {
			$src = $styles->registered[ $handle ]->src ?? '';
			$css = is_string( $src ) && GoogleUrl::is_css( $src ) ? GoogleUrl::normalise( $src ) : null;
			if ( null !== $css ) {
				$hashes[] = GoogleUrl::hash( $css );
			}
		}
		return $hashes;
	}

	/**
	 * Whether a stored family still has this file.
	 *
	 * @param string $hash The family folder.
	 * @param string $file The local file name.
	 */
	private function exists( string $hash, string $file ): bool {
		return null !== $this->store->get( $hash )
			&& 1 === preg_match( '/^[A-Za-z0-9_-]+\.woff2$/', $file )
			&& is_file( Lifecycle::folder() . '/' . $hash . '/' . $file );
	}

	/**
	 * The faces to offer: the latin face of a family when it has one, else all of its faces.
	 *
	 * @param array<int, array<string, mixed>> $faces CssRewriter::faces().
	 * @return array<int, array<string, mixed>>
	 */
	private function preferred( array $faces ): array {
		$latin = array();
		foreach ( $faces as $face ) {
			if ( 'latin' === $face['subset'] ) {
				$latin[ $face['family'] ] = true;
			}
		}
		return array_values(
			array_filter(
				$faces,
				static fn( array $face ): bool => ! isset( $latin[ $face['family'] ] ) || 'latin' === $face['subset']
			)
		);
	}
}
