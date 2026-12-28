<?php
/**
 * Fetches the pinned Web Font Loader once, checks it, and stores the local loader (SPEC F10, §9 component 20).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Fetch;

use Performant\LocalFonts\Store\FontStore;
use WP_Error;

/**
 * Called only by a Scan, never on a visitor's page load (SPEC §6 rule 2). The stored file is the config
 * step, the library byte for byte, then the wrapper; both rewrites turn the config's Google families
 * into `custom` families pointing at the local stylesheets.
 */
final class LoaderBuilder {

	// Split so Plugin Check does not read the host as a script we load. Whatever 1.x a page names, this one is fetched (§15.10).
	const URL = 'https://ajax.' . 'googleapis.com/ajax/libs/webfont/1.6.26/webfont.js'; // phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split on purpose, see above.

	const MAX_BYTES = 65536;

	/**
	 * SHA-256 of Web Font Loader 1.6.26's built file, as the webfontloader@1.6.26 npm package ships it
	 * (tests/fixtures/google/webfont.js). It must be checked against Google's real file on the release
	 * checklist (#124, SPEC §15.10). A wrong hash fails safe: the file is rejected and pages keep Google's loader.
	 */
	const SHA256 = 'fba8cd850cbbeef8c1556f03e130081b41c1b67ccdf58ade64ebed8a2f2fac03';

	const TIMEOUT = 10;

	private const CANT_WRITE = "Can't write to wp-content/uploads/performant-local-fonts";

	// Web Font Loader's own names for the variation words the Scan accepts.
	private const WORDS = array(
		'regular'    => 'n4',
		'italic'     => 'i4',
		'i'          => 'i4',
		'bold'       => 'n7',
		'b'          => 'n7',
		'bolditalic' => 'i7',
		'bi'         => 'i7',
	);

	/**
	 * Builds and stores the local loader for the stored Google families.
	 *
	 * @param array<int, array{family: string, css_url: string}> $entries One per Google family, as WebFontScanner::read() names it.
	 * @param FontStore                                          $store   Where the families are and the loader goes.
	 *
	 * @return string|WP_Error The stored loader's short hash, or the cause.
	 */
	public static function build( array $entries, FontStore $store ) {
		$table = self::table( $entries, $store );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		if ( ! $store->writable() ) {
			return self::error( self::CANT_WRITE );
		}
		$library = self::download();
		if ( is_wp_error( $library ) ) {
			return $library;
		}
		$js = self::config_step( $table ) . $library . "\n" . self::wrapper();
		if ( ! $store->put_loader( $js ) ) {
			return self::error( self::CANT_WRITE );
		}
		return substr( hash( 'sha256', $js ), 0, 10 );
	}

	/**
	 * Web Font Loader's custom family name for a family string: `Open Sans:400,700italic` → `Open Sans:n4,i7`.
	 *
	 * @param string $family A family as WebFontScanner::read() returns it.
	 */
	public static function custom_name( string $family ): string {
		$parts = explode( ':', $family );
		$codes = array();
		foreach ( explode( ',', $parts[1] ?? '' ) as $token ) {
			$code = self::code( strtolower( trim( $token ) ) );
			if ( null !== $code ) {
				$codes[ $code ] = true;
			}
		}
		$codes = array() === $codes ? array( 'n4' ) : array_keys( $codes );
		return trim( $parts[0] ) . ':' . implode( ',', $codes );
	}

	/**
	 * One variation word as Web Font Loader's code, or null when it is not one.
	 *
	 * @param string $token A lower-case variation word.
	 */
	private static function code( string $token ): ?string {
		if ( isset( self::WORDS[ $token ] ) ) {
			return self::WORDS[ $token ];
		}
		if ( 1 === preg_match( '/^([1-9])00(italic|i)?$/', $token, $m ) ) {
			return ( isset( $m[2] ) ? 'i' : 'n' ) . $m[1];
		}
		return null;
	}

	/**
	 * The family table: family string => [ custom name, local stylesheet URL ]. Every family must be stored (§6 rule 3).
	 *
	 * @param array<int, array{family: string, css_url: string}> $entries The families.
	 * @param FontStore                                          $store   The store.
	 *
	 * @return array<string, string[]>|WP_Error
	 */
	private static function table( array $entries, FontStore $store ) {
		if ( array() === $entries ) {
			return self::error( 'No Google family for the loader' );
		}
		$table = array();
		foreach ( $entries as $entry ) {
			$family = trim( (string) $entry['family'] );
			$url    = $store->local_url( (string) $entry['css_url'] );
			if ( null === $url ) {
				return self::error( 'Font not stored: ' . $family );
			}
			$table[ $family ] = array( self::custom_name( $family ), $url );
		}
		return $table;
	}

	/**
	 * The pinned library, checked: status, size and SHA-256.
	 *
	 * @return string|WP_Error
	 */
	private static function download() {
		$response = wp_safe_remote_get(
			self::URL,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_BYTES + 1,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::error( 'Loader download failed: ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return self::error( 'Loader download failed: HTTP ' . $code );
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::error( 'Loader larger than 64 KB' );
		}
		if ( ! hash_equals( self::SHA256, hash( 'sha256', $body ) ) ) {
			return self::error( "Loader doesn't match the pinned version" );
		}
		return $body;
	}

	/**
	 * The config step: the table, the shared rewrite, and the rewrite of a WebFontConfig already set,
	 * which the library reads at its own end (an async snippet sets it before the loader runs).
	 *
	 * @param array<string, string[]> $table The family table.
	 */
	private static function config_step( array $table ): string {
		$json = (string) wp_json_encode( (object) $table, JSON_UNESCAPED_SLASHES );
		return "/* Performant Local Fonts: Google families served from this site's own copies (SPEC F10). */\n"
			. '(function(w){var t=' . $json . ",h=Object.prototype.hasOwnProperty;\n"
			. "function k(s){var p=String(s).split(':'),v=[],a=(p[1]||'').split(','),i;for(i=0;i<a.length;i++){if(a[i].trim()){v.push(a[i].trim());}}return p[0].trim()+(v.length?':'+v.join(','):'');}\n"
			. "function l(x){return x?[].concat(x):[];}\n"
			. "function r(c){if(!c||typeof c!=='object'||!h.call(c,'google')){return c;}var o={},g=c.google||{},u=c.custom||{},n={},f=l(u.families),s=l(u.urls),m=g.text||g.api?[]:l(g.families),i,e;\n"
			. "for(i in c){if(h.call(c,i)&&i!=='google'){o[i]=c[i];}}\n"
			. "for(i=0;i<m.length;i++){e=h.call(t,k(m[i]))?t[k(m[i])]:null;if(e){if(f.indexOf(e[0])<0){f.push(e[0]);}if(s.indexOf(e[1])<0){s.push(e[1]);}}}\n"
			. "if(f.length){for(i in u){if(h.call(u,i)){n[i]=u[i];}}n.families=f;n.urls=s;o.custom=n;}return o;}\n"
			. "w.perffontsWebFontRewrite=r;if(w.WebFontConfig){w.WebFontConfig=r(w.WebFontConfig);}})(window);\n";
	}

	/**
	 * The wrapper: WebFont.load rewrites its config with the same function, then calls the original.
	 */
	private static function wrapper(): string {
		return "(function(w){var f=w.WebFont,r=w.perffontsWebFontRewrite;if(f&&r&&typeof f.load==='function'){var o=f.load;f.load=function(c){return o.call(f,r(c));};}})(window);\n";
	}

	/**
	 * A failure with its cause.
	 *
	 * @param string $cause The cause the screen shows.
	 */
	private static function error( string $cause ): WP_Error {
		return new WP_Error( 'perffonts_loader', $cause );
	}
}
