<?php
/**
 * Swaps or removes Google font URLs left in the page's HTML after StyleSwap (SPEC F4, §9 component 12).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Serve;

use Performant\LocalFonts\Detect\CssScanner;
use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Detect\HtmlScanner;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\PageSampler;
use Performant\LocalFonts\Store\FontStore;
use WP_HTML_Tag_Processor;

/**
 * An output buffer, started late so a page cache's earlier buffer wraps ours and stores the swapped page.
 * A page with no Google font host comes back byte for byte (SPEC §6.7). Makes no request (SPEC §6.2).
 */
final class HtmlSwap {

	private const MARKER = 'data-perffonts-remove';
	// The URL is in group 1, 2 or 3 (url(...) forms) or 4, 5 (bare string forms); the rest of the rule runs to its semicolon.
	private const IMPORT    = '#\G@import\s+(?:url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)|"([^"]*)"|\'([^\']*)\')[^;{}]*;?#i';
	private const FONT_FACE = '#\G@font-face\s*\{[^{}]*\}#i';
	private const URL_IN    = '#url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']*))\s*\)#i';

	/**
	 * The font map.
	 *
	 * @var FontStore
	 */
	private FontStore $store;

	/**
	 * The host log.
	 *
	 * @var HostLog
	 */
	private HostLog $log;

	/**
	 * Preloads for stylesheets only found in the HTML.
	 *
	 * @var Preload|null
	 */
	private ?Preload $preload;

	/**
	 * Swaps Web Font Loader's URL in scripts.
	 *
	 * @var LoaderSwap
	 */
	private LoaderSwap $loader;

	/**
	 * Hashes of the stored stylesheets this page swapped.
	 *
	 * @var string[]
	 */
	private array $hashes = array();

	/**
	 * Log rows found in this page: array of host, state, source.
	 *
	 * @var array<int, array{0: string, 1: string, 2: string}>
	 */
	private array $rows = array();

	/**
	 * Takes the font map and the host log.
	 *
	 * @param FontStore       $store   The font map.
	 * @param HostLog         $log     The host log.
	 * @param Preload|null    $preload Adds the owner's preloads for families found only in the HTML.
	 * @param LoaderSwap|null $loader  Swaps the loader in scripts.
	 */
	public function __construct( FontStore $store, HostLog $log, ?Preload $preload = null, ?LoaderSwap $loader = null ) {
		$this->loader  = $loader ?? new LoaderSwap( $store );
		$this->store   = $store;
		$this->log     = $log;
		$this->preload = $preload;
	}

	/**
	 * Hooks the buffer, unless no family is stored yet (SPEC §6.3).
	 */
	public function register(): void {
		if ( ! $this->store->has_families() ) {
			return;
		}
		add_action( 'template_redirect', array( $this, 'start' ), 1000 );
	}

	/**
	 * Starts the buffer on a front-end HTML request.
	 */
	public function start(): void {
		if ( $this->skip() ) {
			return;
		}
		ob_start( array( $this, 'swap' ) );
	}

	/**
	 * The HTML with stored Google URLs swapped and the others removed.
	 *
	 * @param string $html The buffered page.
	 */
	public function swap( string $html ): string {
		if ( ! ( $this->has_google_host( $html ) || $this->loader->wants_page( $html ) ) || ! $this->is_html_response() ) {
			return $html;
		}
		$this->rows   = array();
		$this->hashes = array();
		$by_tag       = array();
		foreach ( HtmlScanner::scan( $html ) as $find ) {
			if ( in_array( $find['kind'], array( 'link', 'hint', 'import', 'font-face' ), true ) ) {
				$by_tag[ $find['tag_index'] ][] = $find;
			}
		}
		$out = $by_tag ? $this->edit( $html, $by_tag ) : $html;
		$out = $this->add_preloads( $this->loader->swap_html( $out, $this->rows ) );
		$this->write_log();
		return $out;
	}

	/**
	 * Puts the owner's preloads for the swapped stylesheets before </head>, unless WordPress already printed them.
	 *
	 * @param string $html The edited page.
	 */
	private function add_preloads( string $html ): string {
		$tags = null === $this->preload ? '' : $this->preload->tags_for( $this->hashes );
		$end  = '' === $tags ? false : stripos( $html, '</head>' );
		return false === $end ? $html : substr_replace( $html, $tags, $end, 0 );
	}

	/**
	 * Whether this request must be left as it is.
	 */
	private function skip(): bool {
		return is_admin()
			|| wp_doing_ajax()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| is_feed()
			|| is_robots()
			|| is_favicon()
			|| PageSampler::is_scan_request()
			|| (bool) apply_filters( 'perffonts_skip_html', false );
	}

	/**
	 * The cheap exit: one strpos per host.
	 *
	 * @param string $html The buffered page.
	 */
	private function has_google_host( string $html ): bool {
		return false !== strpos( $html, 'fonts.googleapis.com' ) || false !== strpos( $html, 'fonts.gstatic.com' );
	}

	/**
	 * Whether the response is HTML: no Content-Type header yet, or text/html.
	 */
	private function is_html_response(): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				return false !== stripos( $header, 'text/html' );
			}
		}
		return true;
	}

	/**
	 * Applies the edits for the tags that have finds.
	 *
	 * @param string                                       $html   The page.
	 * @param array<int, array<int, array<string, mixed>>> $by_tag Finds by tag index.
	 */
	private function edit( string $html, array $by_tag ): string {
		$processor = new WP_HTML_Tag_Processor( $html );
		$index     = -1;
		$removed   = false;
		while ( $processor->next_tag() ) {
			++$index;
			if ( ! isset( $by_tag[ $index ] ) ) {
				continue;
			}
			if ( 'STYLE' === $processor->get_tag() ) {
				$processor->set_modifiable_text( $this->swap_css( (string) $processor->get_modifiable_text() ) );
			} elseif ( $this->swap_link( $processor, $by_tag[ $index ][0] ) ) {
				$removed = true;
			}
		}
		$out = $processor->get_updated_html();
		return $removed ? $this->cut_marked( $out ) : $out;
	}

	/**
	 * Swaps a link's href, or marks it for removal. A hint is always removed and never logged: it loads no font (SPEC F4, F6; issue #49).
	 *
	 * @param WP_HTML_Tag_Processor $processor Positioned on a LINK tag.
	 * @param array<string, mixed>  $find      Its HtmlScanner find.
	 * @return bool Whether the tag was marked for removal.
	 */
	private function swap_link( WP_HTML_Tag_Processor $processor, array $find ): bool {
		$local = 'link' === $find['kind'] ? $this->store->local_url( $find['url'] ) : null;
		if ( null !== $local ) {
			$this->remember( $find['url'] );
			$processor->set_attribute( 'href', $local );
			$this->note( $find['url'], HostLog::STATE_SERVED, 'link' );
			return false;
		}
		if ( 'link' === $find['kind'] ) {
			$this->note( $find['url'], HostLog::STATE_REMOVED, 'link' );
		}
		$processor->set_attribute( self::MARKER, '1' );
		return true;
	}

	/**
	 * Removes every tag carrying the marker, reading quoted attribute values whole.
	 *
	 * @param string $html The page with markers.
	 */
	private function cut_marked( string $html ): string {
		$attr = '(?:"[^"]*"|\'[^\']*\'|[^>"\'])*?';
		return (string) preg_replace( '#<link' . $attr . '\s' . self::MARKER . '=(?:"1"|\'1\'|1)' . $attr . '>\s?#i', '', $html );
	}

	/**
	 * Swaps and removes Google rules in one style element's CSS.
	 *
	 * @param string $css The style text.
	 */
	private function swap_css( string $css ): string {
		foreach ( array_reverse( CssScanner::scan( $css ) ) as $find ) {
			if ( 'import' === $find['type'] ) {
				$css = $this->swap_import( $css, $find );
			} elseif ( 'font-face' === $find['type'] ) {
				$css = $this->swap_font_face( $css, $find );
			}
		}
		return $css;
	}

	/**
	 * One @import: the URL swapped, or the rule removed.
	 *
	 * @param string               $css  The style text.
	 * @param array<string, mixed> $find The CssScanner find.
	 */
	private function swap_import( string $css, array $find ): string {
		if ( 1 !== preg_match( self::IMPORT, $css, $m, PREG_OFFSET_CAPTURE, $find['offset'] ) ) {
			return $css;
		}
		$local = $this->store->local_url( $find['url'] );
		$this->note( $find['url'], null === $local ? HostLog::STATE_REMOVED : HostLog::STATE_SERVED, 'import' );
		if ( null !== $local ) {
			$this->remember( $find['url'] );
		}
		if ( null === $local ) {
			return substr_replace( $css, '', $find['offset'], strlen( $m[0][0] ) );
		}
		for ( $g = 1; $g <= 5; $g++ ) {
			if ( isset( $m[ $g ] ) && $m[ $g ][1] >= 0 && '' !== $m[ $g ][0] ) {
				return substr_replace( $css, $local, $m[ $g ][1], strlen( $m[ $g ][0] ) );
			}
		}
		return $css;
	}

	/**
	 * One @font-face: each Google file swapped, or the block removed when any is not stored (no half a face).
	 *
	 * @param string               $css  The style text.
	 * @param array<string, mixed> $find The CssScanner find.
	 */
	private function swap_font_face( string $css, array $find ): string {
		if ( 1 !== preg_match( self::FONT_FACE, $css, $m, 0, $find['offset'] ) ) {
			return $css;
		}
		$missing = false;
		$block   = (string) preg_replace_callback(
			self::URL_IN,
			function ( array $url ) use ( &$missing ): string {
				$file = trim( $url[1] . ( $url[2] ?? '' ) . ( $url[3] ?? '' ) );
				if ( ! GoogleUrl::is_file( $file ) ) {
					return $url[0];
				}
				$local   = $this->store->local_url( $file );
				$missing = $missing || null === $local;
				return null === $local ? $url[0] : 'url("' . $local . '")';
			},
			$m[0]
		);
		$this->note( $find['url'], $missing ? HostLog::STATE_REMOVED : HostLog::STATE_SERVED, 'font-face' );
		return substr_replace( $css, $missing ? '' : $block, $find['offset'], strlen( $m[0] ) );
	}

	/**
	 * Remembers a swapped stylesheet's hash.
	 *
	 * @param string $url The Google CSS URL.
	 */
	private function remember( string $url ): void {
		$css = GoogleUrl::normalise( $url );
		if ( null !== $css ) {
			$this->hashes[] = GoogleUrl::hash( $css );
		}
	}

	/**
	 * Remembers a log row for this page.
	 *
	 * @param string $url    The Google URL.
	 * @param string $state  A HostLog state.
	 * @param string $source Where it was found.
	 */
	private function note( string $url, string $state, string $source ): void {
		$host = wp_parse_url( FontStore::https( $url ), PHP_URL_HOST );
		if ( is_string( $host ) ) {
			$this->rows[] = array( strtolower( $host ), $state, $source );
		}
	}

	/**
	 * Writes the new rows in one option write.
	 */
	private function write_log(): void {
		if ( ! $this->rows ) {
			return;
		}
		$path = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
		$this->log->add_all_if_new( $this->rows, $path );
	}
}
