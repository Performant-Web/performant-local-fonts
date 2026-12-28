<?php
/**
 * Covers Fetch\LoaderBuilder: the pinned loader, checked, stored with its config step, wrapper and table (SPEC F10).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Fetch;

use Performant\LocalFonts\Fetch\LoaderBuilder;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Store\FontStore;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_Error;

/**
 * Uses the lab's Google stub; nothing leaves the test run.
 */
class LoaderBuilderTest extends \WP_UnitTestCase {

	private const OPEN_SANS    = 'https://fonts.googleapis.com/css?family=Open+Sans:400,700italic&subset=latin';
	private const MERRIWEATHER = 'https://fonts.googleapis.com/css?family=Merriweather:400';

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
	 * Reads a file.
	 *
	 * @param string $path Path.
	 */
	private function read( string $path ): string {
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test file.
	}

	/**
	 * The recorded Web Font Loader 1.6.26.
	 */
	private function fixture(): string {
		return $this->read( dirname( __DIR__, 2 ) . '/fixtures/google/webfont.js' );
	}

	/**
	 * Where the loader is stored.
	 */
	private function loader_file(): string {
		return Lifecycle::folder() . '/webfont/webfont.js';
	}

	/**
	 * Stores a family under a Google CSS URL, as the Fetcher would.
	 *
	 * @param string $url  Google CSS URL.
	 * @param string $name Family name.
	 */
	private function store_family( string $url, string $name ): void {
		$this->assertTrue( $this->store->put_family( $url, "@font-face{font-family:'{$name}'}", array(), array( $name ) ) );
	}

	/**
	 * Open Sans and Merriweather stored, and their entries.
	 *
	 * @return array<int, array{family: string, css_url: string}>
	 */
	private function two_families(): array {
		$this->store_family( self::OPEN_SANS, 'Open Sans' );
		$this->store_family( self::MERRIWEATHER, 'Merriweather' );
		return array(
			array(
				'family'  => 'Open Sans:400,700italic',
				'css_url' => self::OPEN_SANS,
			),
			array(
				'family'  => 'Merriweather:400',
				'css_url' => self::MERRIWEATHER,
			),
		);
	}

	/**
	 * The family table written into the stored file.
	 *
	 * @param string $js The stored loader.
	 */
	private function table( string $js ): array {
		$this->assertSame( 1, preg_match( '/var t=(\{.*?\}),h=/', $js, $m ) );
		return json_decode( $m[1], true );
	}

	/**
	 * Asserts a failure with its cause, no stored loader and no `wfl`.
	 *
	 * @param mixed  $result What build() returned.
	 * @param string $cause  The expected cause.
	 */
	private function assert_failed( $result, string $cause ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $cause, $result->get_error_message() );
		$this->assertFileDoesNotExist( $this->loader_file() );
		$this->assertNull( $this->store->loader_url() );
		$this->assertArrayNotHasKey( FontStore::LOADER, get_option( FontStore::OPTION, array() ) );
	}

	public function test_build_fetches_once_and_stores_config_step_library_and_wrapper(): void {
		$entries    = $this->two_families();
		$this->stub = GoogleFontsStub::install();

		$hash = LoaderBuilder::build( $entries, $this->store );

		$this->assertIsString( $hash );
		$this->assertSame( 1, $this->stub->loader_requests() );
		$this->assertSame( array( LoaderBuilder::URL ), $this->stub->requests() );
		$js = $this->read( $this->loader_file() );
		$this->assertStringStartsWith( '/* Performant Local Fonts:', $js );
		$library_at = strpos( $js, $this->fixture() );
		$this->assertNotFalse( $library_at, 'The library is stored byte for byte.' );
		$this->assertLessThan( $library_at, strpos( $js, 'w.WebFontConfig=r(w.WebFontConfig)' ), 'The config step comes before the library.' );
		$this->assertGreaterThan( $library_at, strpos( $js, 'f.load=function(c)' ), 'The wrapper comes after the library.' );
		$this->assertSame( substr( hash( 'sha256', $js ), 0, 10 ), $hash );
		$this->assertSame( $hash, get_option( FontStore::OPTION )[ FontStore::LOADER ] );
		$this->assertStringEndsWith( '/performant-local-fonts/webfont/webfont.js?ver=' . $hash, (string) $this->store->loader_url() );
		$this->assertFileExists( Lifecycle::folder() . '/webfont/index.php' );
	}

	public function test_the_library_reads_webfontconfig_at_its_end_so_the_config_step_is_needed(): void {
		$this->assertStringEndsWith( 'window.WebFontConfig&&Y.load(window.WebFontConfig));}());', trim( $this->fixture() ) );
	}

	public function test_the_fixture_matches_the_pinned_hash(): void {
		$this->assertSame( LoaderBuilder::SHA256, hash( 'sha256', $this->fixture() ) );
	}

	public function test_table_maps_family_strings_to_custom_names_and_local_urls(): void {
		$entries    = $this->two_families();
		$this->stub = GoogleFontsStub::install();
		LoaderBuilder::build( $entries, $this->store );

		$table = $this->table( $this->read( $this->loader_file() ) );

		$this->assertSame( array( 'Open Sans:n4,i7', $this->store->local_url( self::OPEN_SANS ) ), $table['Open Sans:400,700italic'] );
		$this->assertSame( array( 'Merriweather:n4', $this->store->local_url( self::MERRIWEATHER ) ), $table['Merriweather:400'] );
		$this->assertStringContainsString( '?ver=', $table['Merriweather:400'][1] );
	}

	/**
	 * Each variation word the Scan accepts, as Web Font Loader names it.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function variations(): array {
		return array(
			'none'       => array( 'Lora', 'Lora:n4' ),
			'regular'    => array( 'Lora:regular', 'Lora:n4' ),
			'italic'     => array( 'Lora:italic', 'Lora:i4' ),
			'bold'       => array( 'Lora:bold', 'Lora:n7' ),
			'bolditalic' => array( 'Lora:bolditalic', 'Lora:i7' ),
			'b'          => array( 'Lora:b', 'Lora:n7' ),
			'i'          => array( 'Lora:i', 'Lora:i4' ),
			'bi'         => array( 'Lora:bi', 'Lora:i7' ),
			'weight'     => array( 'Lora:300', 'Lora:n3' ),
			'<w>italic'  => array( 'Lora:300italic', 'Lora:i3' ),
			'<w>i'       => array( 'Lora:900i', 'Lora:i9' ),
			'several'    => array( 'Lora:400,700italic,bold', 'Lora:n4,i7,n7' ),
			'repeated'   => array( 'Lora:regular,400', 'Lora:n4' ),
		);
	}

	/**
	 * Variation words become Web Font Loader's own codes.
	 *
	 * @dataProvider variations
	 *
	 * @param string $family   As WebFontScanner returns it.
	 * @param string $expected The custom family name.
	 */
	public function test_custom_name_for_each_variation_word( string $family, string $expected ): void {
		$this->assertSame( $expected, LoaderBuilder::custom_name( $family ) );
	}

	/**
	 * Bodies that fail a check, and their causes.
	 *
	 * @return array<string, array{array, string}>
	 */
	public function bad_downloads(): array {
		return array(
			'404'          => array( array( 'status' => 404 ), 'Loader download failed: HTTP 404' ),
			'65,537 bytes' => array( array( 'body' => str_repeat( 'a', 65537 ) ), 'Loader larger than 64 KB' ),
			'one byte off' => array( array( 'body' => 'changed' ), "Loader doesn't match the pinned version" ),
		);
	}

	/**
	 * A download that fails a check stores nothing.
	 *
	 * @dataProvider bad_downloads
	 *
	 * @param array  $override The stub's answer.
	 * @param string $cause    The expected cause.
	 */
	public function test_a_bad_download_stores_nothing( array $override, string $cause ): void {
		if ( 'changed' === ( $override['body'] ?? '' ) ) {
			$body             = $this->fixture();
			$body[100]        = 'x' === $body[100] ? 'y' : 'x';
			$override['body'] = $body;
		}
		$entries    = $this->two_families();
		$this->stub = GoogleFontsStub::install( array( LoaderBuilder::URL => $override ) );

		$this->assert_failed( LoaderBuilder::build( $entries, $this->store ), $cause );
	}

	public function test_a_request_error_gives_its_message(): void {
		$entries = $this->two_families();
		$fail    = static fn() => new WP_Error( 'http_request_failed', 'Timed out' );
		add_filter( 'pre_http_request', $fail );

		$result = LoaderBuilder::build( $entries, $this->store );
		remove_filter( 'pre_http_request', $fail );

		$this->assert_failed( $result, 'Loader download failed: Timed out' );
	}

	public function test_a_family_not_stored_builds_nothing_and_asks_nothing(): void {
		$entries    = $this->two_families();
		$entries[]  = array(
			'family'  => 'Lora:400',
			'css_url' => 'https://fonts.googleapis.com/css?family=Lora:400',
		);
		$this->stub = GoogleFontsStub::install();

		$this->assert_failed( LoaderBuilder::build( $entries, $this->store ), 'Font not stored: Lora:400' );
		$this->assertSame( array(), $this->stub->requests() );
	}

	public function test_an_unwritable_folder_gives_the_existing_message(): void {
		$entries = $this->two_families();
		$blocker = wp_tempnam( 'perffonts' );
		$filter  = static function ( $dirs ) use ( $blocker ) {
			$dirs['basedir'] = $blocker; // A file, so no folder can be made under it.
			return $dirs;
		};
		add_filter( 'upload_dir', $filter );
		$this->stub = GoogleFontsStub::install();

		$result = LoaderBuilder::build( $entries, $this->store );
		remove_filter( 'upload_dir', $filter );
		wp_delete_file( $blocker );

		$this->assert_failed( $result, "Can't write to wp-content/uploads/performant-local-fonts" );
	}

	public function test_ten_families_add_at_most_4kb_to_the_library(): void {
		$entries = array();
		foreach ( array( 'Open Sans', 'Merriweather', 'Lora', 'Roboto Slab', 'Playfair Display', 'Source Sans Pro', 'Noto Serif', 'Libre Baskerville', 'Crimson Text', 'Josefin Sans' ) as $name ) {
			$url = 'https://fonts.googleapis.com/css?family=' . str_replace( ' ', '+', $name ) . ':400,400italic,700,700italic&subset=latin,latin-ext';
			$this->store_family( $url, $name );
			$entries[] = array(
				'family'  => $name . ':400,400italic,700,700italic',
				'css_url' => $url,
			);
		}
		$this->stub = GoogleFontsStub::install();

		$this->assertIsString( LoaderBuilder::build( $entries, $this->store ) );
		$this->assertLessThanOrEqual( strlen( $this->fixture() ) + 4096, filesize( $this->loader_file() ) );
	}

	public function test_delete_all_removes_the_loader_and_its_key(): void {
		$entries    = $this->two_families();
		$this->stub = GoogleFontsStub::install();
		LoaderBuilder::build( $entries, $this->store );

		$this->store->delete_all();

		$this->assertDirectoryDoesNotExist( Lifecycle::folder() . '/webfont' );
		$this->assertNull( $this->store->loader_url() );
		$this->assertArrayNotHasKey( FontStore::LOADER, get_option( FontStore::OPTION, array() ) );
	}
}
