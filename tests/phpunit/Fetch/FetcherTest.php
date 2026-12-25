<?php
/**
 * Covers Fetch\Fetcher: one stylesheet and its files, checked, all or nothing.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Fetch;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\Fetcher;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;

/**
 * Uses the lab's Google stub; nothing leaves the test run.
 */
class FetcherTest extends \WP_UnitTestCase {

	private const URL = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

	/**
	 * Store.
	 *
	 * @var FontStore
	 */
	private $store;

	/**
	 * Stub, when installed.
	 *
	 * @var GoogleFontsStub|null
	 */
	private $stub;

	public function set_up() {
		parent::set_up();
		$this->store = new FontStore();
		$this->store->delete_all();
	}

	public function tear_down() {
		if ( $this->stub ) {
			$this->stub->uninstall();
		}
		$this->store->delete_all();
		if ( is_dir( Lifecycle::folder() ) ) {
			wp_delete_file( Lifecycle::folder() . '/index.php' );
			rmdir( Lifecycle::folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test cleanup.
		}
		parent::tear_down();
	}

	/**
	 * Installs the stub and returns a Fetcher.
	 *
	 * @param array $overrides Stub overrides.
	 */
	private function fetcher( array $overrides = array() ): Fetcher {
		$this->stub = GoogleFontsStub::install( $overrides );
		return new Fetcher( $this->store );
	}

	/**
	 * Reads a file.
	 *
	 * @param string $path Path.
	 */
	private function read( string $path ): string {
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
	}

	/**
	 * The first file URL Inter's stylesheet names.
	 */
	private function first_file(): string {
		$css = $this->read( dirname( __DIR__, 2 ) . '/fixtures/google/inter.css' );
		return \Performant\LocalFonts\Fetch\CssRewriter::file_urls( $css )[0];
	}

	/**
	 * Asserts nothing is stored for the URL.
	 *
	 * @param array $result A fetch result.
	 */
	private function assert_nothing_stored( array $result ): void {
		$this->assertSame( 'failed', $result['state'] );
		$this->assertNull( $this->store->get( GoogleUrl::hash( self::URL ) ) );
		$this->assertDirectoryDoesNotExist( Lifecycle::folder() . '/' . GoogleUrl::hash( self::URL ) );
	}

	public function test_stores_inter_whole(): void {
		$fetcher = $this->fetcher();
		$result  = $fetcher->fetch( self::URL );

		$this->assertSame( 'stored', $result['state'], (string) $result['cause'] );
		$this->assertSame( array( 'Inter' ), $result['families'] );
		$requests = $this->stub->requests();
		$this->assertSame( 1, count( array_keys( $requests, self::URL, true ) ) + count( array_keys( $requests, GoogleUrl::normalise( self::URL ), true ) ) );
		$source = $this->read( dirname( __DIR__, 2 ) . '/fixtures/google/inter.css' );
		$files  = \Performant\LocalFonts\Fetch\CssRewriter::file_urls( $source );
		$this->assertCount( count( $files ) + 1, $requests );

		$css = $this->read( Lifecycle::folder() . '/' . $result['hash'] . '/style.css' );
		$this->assertStringNotContainsString( 'fonts.gstatic.com', $css );
		$this->assertSame( substr_count( $source, 'unicode-range' ), substr_count( $css, 'unicode-range' ) );
		$this->assertSame( substr_count( $source, 'font-weight' ), substr_count( $css, 'font-weight' ) );
		$this->assertSame( substr_count( $source, 'font-style' ), substr_count( $css, 'font-style' ) );
		$this->assertFileExists( Lifecycle::folder() . '/' . $result['hash'] . '/' . md5( $files[0] ) . '.woff2' );
	}

	public function test_second_fetch_is_unchanged_and_force_downloads_again(): void {
		$fetcher = $this->fetcher();
		$fetcher->fetch( self::URL );
		$count = count( $this->stub->requests() );

		$again = $fetcher->fetch( self::URL );
		$this->assertSame( 'unchanged', $again['state'] );
		$this->assertCount( $count, $this->stub->requests() );

		$forced = $fetcher->fetch( self::URL, true );
		$this->assertSame( 'stored', $forced['state'] );
		$this->assertCount( $count * 2, $this->stub->requests() );
	}

	public function test_a_404_file_fails(): void {
		$result = $this->fetcher( array( $this->first_file() => array( 'status' => 404 ) ) )->fetch( self::URL );
		$this->assert_nothing_stored( $result );
		$this->assertStringContainsString( $this->first_file(), (string) $result['cause'] );
	}

	public function test_a_file_that_is_not_woff2_fails(): void {
		$result = $this->fetcher( array( $this->first_file() => array( 'body' => '<html>nope</html>' ) ) )->fetch( self::URL );
		$this->assert_nothing_stored( $result );
		$this->assertStringContainsString( 'woff2', (string) $result['cause'] );
	}

	public function test_a_file_over_2_mb_fails(): void {
		$body   = 'wOF2' . str_repeat( 'a', 2 * 1024 * 1024 );
		$result = $this->fetcher( array( $this->first_file() => array( 'body' => $body ) ) )->fetch( self::URL );
		$this->assert_nothing_stored( $result );
		$this->assertStringContainsString( $this->first_file(), (string) $result['cause'] );
	}

	public function test_a_css_over_256_kb_fails(): void {
		$url    = GoogleUrl::normalise( self::URL );
		$result = $this->fetcher( array( $url => array( 'body' => str_repeat( ' ', 262145 ) ) ) )->fetch( self::URL );
		$this->assert_nothing_stored( $result );
		$this->assertStringContainsString( $url, (string) $result['cause'] );
	}

	public function test_a_src_on_another_host_fails(): void {
		$css    = "@font-face { font-family: 'X'; src: url(https://evil.example/x.woff2) format('woff2'); }";
		$result = $this->fetcher( array( GoogleUrl::normalise( self::URL ) => array( 'body' => $css ) ) )->fetch( self::URL );
		$this->assert_nothing_stored( $result );
		$this->assertStringContainsString( 'evil.example', (string) $result['cause'] );
		$this->assertNotContains( 'https://evil.example/x.woff2', $this->stub->requests() );
	}

	public function test_a_failed_force_leaves_the_earlier_entry(): void {
		$fetcher = $this->fetcher();
		$first   = $fetcher->fetch( self::URL );
		$dir     = Lifecycle::folder() . '/' . $first['hash'];
		$before  = $this->read( $dir . '/style.css' );
		$entry   = $this->store->get( $first['hash'] );
		$names   = scandir( $dir );
		$this->stub->uninstall();

		$this->stub = GoogleFontsStub::install( array( $this->first_file() => array( 'status' => 500 ) ) );
		$result     = $fetcher->fetch( self::URL, true );

		$this->assertSame( 'failed', $result['state'] );
		$this->assertSame( $before, $this->read( $dir . '/style.css' ) );
		$this->assertSame( $entry, $this->store->get( $first['hash'] ) );
		$this->assertSame( $names, scandir( $dir ) );
	}

	public function test_a_not_writable_folder_fails(): void {
		$this->store->delete_all();
		if ( is_dir( Lifecycle::folder() ) ) {
			wp_delete_file( Lifecycle::folder() . '/index.php' );
			rmdir( Lifecycle::folder() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test setup.
		}
		file_put_contents( Lifecycle::folder(), 'a file, not a folder' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test setup.

		$result = $this->fetcher()->fetch( self::URL );
		wp_delete_file( Lifecycle::folder() );

		$this->assertSame( 'failed', $result['state'] );
		$this->assertSame( "Can't write to wp-content/uploads/performant-local-fonts", $result['cause'] );
	}

	public function test_display_follows_the_url(): void {
		$fetcher  = $this->fetcher();
		$optional = $fetcher->fetch( 'https://fonts.googleapis.com/css2?family=Inter:wght@400&display=optional' );
		$this->assertStringContainsString( 'font-display: optional', $this->read( Lifecycle::folder() . '/' . $optional['hash'] . '/style.css' ) );

		$plain = $fetcher->fetch( 'https://fonts.googleapis.com/css2?family=Inter:wght@400' );
		$this->assertStringContainsString( 'font-display: swap', $this->read( Lifecycle::folder() . '/' . $plain['hash'] . '/style.css' ) );
	}

	public function test_sends_the_fixed_user_agent(): void {
		$agents = array();
		add_filter(
			'http_request_args',
			static function ( $args ) use ( &$agents ) {
				$agents[] = $args['user-agent'];
				return $args;
			}
		);
		$this->fetcher()->fetch( self::URL );
		$this->assertSame( array( Fetcher::USER_AGENT ), array_unique( $agents ) );
	}

	private const LONE = 'https://fonts.gstatic.com/s/inter/v1/lone.woff2';

	public function test_fetch_file_stores_a_lone_file_with_kind_file(): void {
		$result = $this->fetcher()->fetch_file( self::LONE, 'Inter' );

		$this->assertSame( 'stored', $result['state'], (string) $result['cause'] );
		$entry = $this->store->get( md5( self::LONE ) );
		$this->assertSame( 'file', $entry['kind'] );
		$this->assertSame( array( 'Inter' ), $entry['families'] );
		$this->assertFileExists( Lifecycle::folder() . '/' . $entry['path'] );
	}

	public function test_fetch_file_requests_a_protocol_relative_url_over_https(): void {
		$fetcher = $this->fetcher();
		$fetcher->fetch_file( '//fonts.gstatic.com/s/inter/v1/lone.woff2', 'Inter' );

		$this->assertSame( array( self::LONE ), $this->stub->requests() );
		$this->assertNotNull( $this->store->get( md5( self::LONE ) ) );
	}

	public function test_fetch_file_stores_nothing_for_a_404_or_a_non_woff2_body(): void {
		$result = $this->fetcher( array( self::LONE => array( 'status' => 404 ) ) )->fetch_file( self::LONE, 'Inter' );
		$this->assertSame( 'failed', $result['state'] );
		$this->assertNull( $this->store->get( md5( self::LONE ) ) );
		$this->stub->uninstall();

		$result = $this->fetcher( array( self::LONE => array( 'body' => '<html>nope</html>' ) ) )->fetch_file( self::LONE, 'Inter' );
		$this->assertSame( 'failed', $result['state'] );
		$this->assertNull( $this->store->get( md5( self::LONE ) ) );
		$this->assertDirectoryDoesNotExist( Lifecycle::folder() . '/' . md5( self::LONE ) );
	}

	public function test_fetch_file_refuses_another_host_without_a_request(): void {
		$fetcher = $this->fetcher();
		$result  = $fetcher->fetch_file( 'https://example.com/a.woff2', 'Inter' );

		$this->assertSame( 'failed', $result['state'] );
		$this->assertSame( array(), $this->stub->requests() );
	}
}
