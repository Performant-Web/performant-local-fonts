<?php
/**
 * The test lab's stand-in for Google: serves recorded CSS and stub font files, and records every request.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Lab;

use WP_Error;

/**
 * Answers outbound HTTP through `pre_http_request`; nothing leaves the test run.
 */
class GoogleFontsStub {

	/**
	 * Every URL asked for, in call order.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	/**
	 * URL => array( 'response' => array( 'code' => int ), 'headers' => array, 'body' => string ).
	 *
	 * @var array<string, array>
	 */
	private array $overrides;

	/**
	 * Use install().
	 *
	 * @param array $overrides URL => response (status, headers, body).
	 */
	private function __construct( array $overrides ) {
		$this->overrides = $overrides;
	}

	/**
	 * Start answering requests.
	 *
	 * @param array $overrides URL => array( 'status' => int, 'headers' => array, 'body' => string ).
	 */
	public static function install( array $overrides = array() ): self {
		$stub = new self( $overrides );
		add_filter( 'pre_http_request', array( $stub, 'handle' ), 10, 3 );
		return $stub;
	}

	/**
	 * Stop answering requests.
	 */
	public function uninstall(): void {
		remove_filter( 'pre_http_request', array( $this, 'handle' ), 10 );
	}

	/**
	 * Every URL asked for, in call order.
	 *
	 * @return string[]
	 */
	public function requests(): array {
		return $this->requests;
	}

	/**
	 * How many requests asked for a Web Font Loader file, so a test can assert "once".
	 */
	public function loader_requests(): int {
		return count( array_filter( $this->requests, array( self::class, 'is_loader' ) ) );
	}

	/**
	 * Whether a URL is a Web Font Loader file on Google's script host.
	 *
	 * @param string $url The request URL.
	 */
	private static function is_loader( string $url ): bool {
		return 'ajax.googleapis.com' === wp_parse_url( $url, PHP_URL_HOST )
			&& 0 === strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), '/ajax/libs/webfont/' );
	}

	/**
	 * The `pre_http_request` callback.
	 *
	 * @param false|array|WP_Error $preempt Unused.
	 * @param array                $args    Unused.
	 * @param string               $url     The request URL.
	 * @return array|WP_Error
	 */
	public function handle( $preempt, $args, $url ) {
		unset( $preempt, $args );
		$this->requests[] = $url;

		if ( isset( $this->overrides[ $url ] ) ) {
			$o = $this->overrides[ $url ];
			return $this->response( $o['status'] ?? 200, $o['body'] ?? '', $o['headers'] ?? array() );
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( 'fonts.googleapis.com' === $host && 0 === strpos( $path, '/css' ) ) {
			return $this->css( (string) wp_parse_url( $url, PHP_URL_QUERY ) );
		}
		if ( self::is_loader( $url ) ) {
			// Web Font Loader 1.6.26's built file, whatever version the path names.
			$body = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/google/webfont.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local fixture.
			return $this->response( 200, (string) $body, array( 'content-type' => 'text/javascript' ) );
		}
		if ( 'fonts.gstatic.com' === $host ) {
			// "wOF2" is what the plugin's type check looks for (SPEC F3), padded to look like a file.
			return $this->response( 200, 'wOF2' . str_repeat( "\0", 60 ), array( 'content-type' => 'font/woff2' ) );
		}
		return new WP_Error( 'perffonts_lab_blocked', 'The lab blocks this request: ' . $url );
	}

	/**
	 * The recorded CSS for the family parameter, or a 400 like Google's.
	 *
	 * @param string $query The URL's query string.
	 */
	private function css( string $query ) {
		$families = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( 0 === strpos( $pair, 'family=' ) ) {
				$name       = urldecode( substr( $pair, 7 ) );
				$families[] = strtolower( str_replace( ' ', '-', strtok( $name, ':' ) ) );
			}
		}
		$body = '';
		foreach ( $families as $slug ) {
			$file = dirname( __DIR__, 2 ) . '/fixtures/google/' . $slug . '.css';
			if ( ! is_readable( $file ) ) {
				return $this->response( 400, 'Unknown family', array() );
			}
			$body .= file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local fixture.
		}
		if ( '' === $body ) {
			return $this->response( 400, 'No family', array() );
		}
		return $this->response( 200, $body, array( 'content-type' => 'text/css; charset=utf-8' ) );
	}

	/**
	 * A response in the shape wp_remote_get() returns.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $body    Body.
	 * @param array  $headers Headers.
	 */
	private function response( int $status, string $body, array $headers ): array {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
