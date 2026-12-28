<?php
/**
 * Covers Store\FontStore: all-or-nothing family folders and the font map.
 *
 * @package Performant\LocalFonts
 */

// PHPCompatibility reads families() as the removed "fam" extension.
// phpcs:disable PHPCompatibility.Extensions.RemovedExtensions.famRemoved

namespace Performant\LocalFonts\Tests\Store;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Lifecycle;
use Performant\LocalFonts\Store\FontStore;

/**
 * Uses the real uploads folder of the test site.
 */
class FontStoreTest extends \WP_UnitTestCase {

	private const URL = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

	/**
	 * The store under test.
	 *
	 * @var FontStore
	 */
	private $store;

	public function set_up() {
		parent::set_up();
		$this->store = new FontStore();
		$this->store->delete_all();
	}

	public function tear_down() {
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
	 * Entries in the font folder other than the root index.php.
	 */
	private function leftovers(): array {
		$list = scandir( Lifecycle::folder() );
		return array_values( array_diff( $list, array( '.', '..', 'index.php' ) ) );
	}

	public function test_put_family_stores_files_and_map_entry() {
		$hash = GoogleUrl::hash( self::URL );
		$this->assertTrue( $this->store->put_family( self::URL, 'css', array( 'abc.woff2' => 'font' ), array( 'Inter' ) ) );

		$dir = Lifecycle::folder() . '/' . $hash;
		foreach ( array( 'style.css', 'abc.woff2', 'index.php', 'source.txt' ) as $file ) {
			$this->assertFileExists( $dir . '/' . $file );
		}
		$this->assertFileExists( Lifecycle::folder() . '/index.php' );
		$this->assertStringContainsString( 'Inter ' . GoogleUrl::normalise( self::URL ), $this->read( $dir . '/source.txt' ) );
		$entry = $this->store->get( $hash );
		$this->assertSame( $hash . '/style.css', $entry['path'] );
		$this->assertSame( substr( md5( 'css' ), 0, 8 ), $entry['ver'] );
		$this->assertSame( array( 'Inter' ), $entry['families'] );
		$this->assertSame( GoogleUrl::normalise( self::URL ), $entry['url'] );
		$this->assertGreaterThan( 4 + 3, $this->store->total_bytes() );
	}

	public function test_failed_write_leaves_nothing() {
		$files = array(
			'a.woff2'       => 'x',
			'../evil.woff2' => 'y',
		);
		$ok    = $this->store->put_family( self::URL, 'css', $files, array( 'Inter' ) );

		$this->assertFalse( $ok );
		$this->assertSame( array(), $this->leftovers() );
		$this->assertSame( array(), $this->store->all() );
	}

	public function test_second_put_replaces_only_when_complete() {
		$hash = GoogleUrl::hash( self::URL );
		$this->store->put_family( self::URL, 'one', array( 'a.woff2' => 'x' ), array( 'Inter' ) );

		$bad = array(
			'b.woff2'  => 'x',
			'bad name' => 'y',
		);
		$this->assertFalse( $this->store->put_family( self::URL, 'two', $bad, array( 'Inter' ) ) );
		$this->assertSame( 'one', $this->read( Lifecycle::folder() . '/' . $hash . '/style.css' ) );
		$this->assertSame( array( $hash ), $this->leftovers() );

		$this->assertTrue( $this->store->put_family( self::URL, 'two', array( 'b.woff2' => 'x' ), array( 'Inter' ) ) );
		$this->assertSame( 'two', $this->read( Lifecycle::folder() . '/' . $hash . '/style.css' ) );
		$this->assertFileDoesNotExist( Lifecycle::folder() . '/' . $hash . '/a.woff2' );
		$this->assertSame( array( $hash ), $this->leftovers() );
	}

	public function test_delete_all_keeps_root_index() {
		$this->store->put_family( self::URL, 'css', array( 'a.woff2' => 'x' ), array( 'Inter' ) );
		$this->store->delete_all();

		$this->assertSame( array(), $this->leftovers() );
		$this->assertFileExists( Lifecycle::folder() . '/index.php' );
		$this->assertSame( array(), $this->store->all() );
	}

	public function test_stylesheet_url_follows_upload_dir_filter() {
		$hash = GoogleUrl::hash( self::URL );
		$this->store->put_family( self::URL, 'css', array( 'a.woff2' => 'x' ), array( 'Inter' ) );
		add_filter(
			'upload_dir',
			static function ( $dirs ) {
				$dirs['baseurl'] = 'https://cdn.example.test/uploads';
				return $dirs;
			}
		);

		$this->assertSame(
			'https://cdn.example.test/uploads/performant-local-fonts/' . $hash . '/style.css?ver=' . substr( md5( 'css' ), 0, 8 ),
			$this->store->stylesheet_url( $hash )
		);
	}

	public function test_writable_is_false_when_root_cannot_exist() {
		$blocker = wp_tempnam( 'perffonts' );
		add_filter(
			'upload_dir',
			static function ( $dirs ) use ( $blocker ) {
				$dirs['basedir'] = $blocker; // A file, so no folder can be made under it.
				return $dirs;
			}
		);

		$this->assertFalse( $this->store->writable() );
		$this->assertFalse( $this->store->put_family( self::URL, 'css', array(), array( 'Inter' ) ) );
		wp_delete_file( $blocker );
	}

	public function test_map_for_three_families_is_under_2kb() {
		$urls = array(
			'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap',
			'https://fonts.googleapis.com/css2?family=Lora:ital,wght@0,400;1,700&display=swap',
			'https://fonts.googleapis.com/css?family=Open+Sans:400,700&display=swap',
		);
		foreach ( $urls as $url ) {
			$this->store->put_family( $url, 'css' . $url, array( 'a.woff2' => 'x' ), GoogleUrl::families( $url ) );
		}

		$this->assertCount( 3, $this->store->all() );
		$this->assertLessThan( 2048, $this->store->map_bytes() );
	}

	private const LONE = 'https://fonts.gstatic.com/s/inter/v1/lone.woff2';

	public function test_put_file_writes_the_folder_and_the_map_entry(): void {
		$this->assertTrue( $this->store->put_file( self::LONE, 'wOF2abc', 'Inter' ) );

		$hash   = md5( self::LONE );
		$folder = Lifecycle::folder() . '/' . $hash;
		$this->assertSame( 'wOF2abc', $this->read( $folder . '/' . $hash . '.woff2' ) );
		$this->assertFileExists( $folder . '/index.php' );
		$this->assertFileExists( $folder . '/source.txt' );
		$this->assertFileDoesNotExist( $folder . '/style.css' );
		$entry = $this->store->get( $hash );
		$this->assertSame( 'file', $entry['kind'] );
		$this->assertSame( $hash . '/' . $hash . '.woff2', $entry['path'] );
		$this->assertSame( self::LONE, $entry['url'] );
	}

	public function test_put_file_refuses_a_non_google_url_and_writes_nothing(): void {
		$this->assertFalse( $this->store->put_file( 'https://example.com/a.woff2', 'wOF2', 'Inter' ) );
		$this->assertSame( array(), $this->store->all() );
	}

	public function test_local_url_for_css_file_and_unknown(): void {
		$this->store->put_family( self::URL, 'css', array(), array( 'Inter' ) );
		$this->store->put_file( self::LONE, 'wOF2abc', 'Inter' );
		$base = wp_upload_dir()['baseurl'] . '/' . Lifecycle::FOLDER_NAME . '/';

		$this->assertSame( $base . GoogleUrl::hash( self::URL ) . '/style.css?ver=' . substr( md5( 'css' ), 0, 8 ), $this->store->local_url( self::URL ) );
		$this->assertSame( $base . md5( self::LONE ) . '/' . md5( self::LONE ) . '.woff2', $this->store->local_url( '//fonts.gstatic.com/s/inter/v1/lone.woff2' ) );
		$this->assertNull( $this->store->local_url( 'https://fonts.gstatic.com/s/other.woff2' ) );
	}

	public function test_local_url_follows_the_upload_dir_filter(): void {
		$this->store->put_file( self::LONE, 'wOF2abc', 'Inter' );
		add_filter(
			'upload_dir',
			static function ( array $dirs ): array {
				$dirs['baseurl'] = 'https://cdn.example.com/up';
				return $dirs;
			}
		);
		$this->assertStringStartsWith( 'https://cdn.example.com/up/', (string) $this->store->local_url( self::LONE ) );
	}

	public function test_copies_are_ignored_by_all_and_has_families_and_removed_by_delete_all() {
		$this->assertTrue( $this->store->put_copy( 'themes/t/a.css', 'a{}', 3, 100, array( 'abc' ) ) );
		$this->assertSame( array(), $this->store->all() );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertFalse( $this->store->has_families() );
		$this->assertSame( 'a{}', $this->read( Lifecycle::folder() . '/' . $this->store->copies()['themes/t/a.css']['path'] ) );
		$this->assertStringContainsString( '/performant-local-fonts/files/', (string) $this->store->copy_url( 'themes/t/a.css' ) );

		$this->assertTrue( $this->store->put_family( self::URL, 'x', array(), array( 'Inter' ) ) );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertTrue( $this->store->has_families() );
		$this->assertCount( 1, $this->store->all() );

		$this->store->delete_all();
		$this->assertSame( array(), $this->store->copies() );
		$this->assertSame( array(), $this->leftovers() );
		$this->assertSame( array(), get_option( FontStore::OPTION ) );
	}

	public function test_put_copy_failing_leaves_no_folder_and_no_record() {
		$this->assertFalse( $this->store->put_copy( 'themes/t/odd.txt', 'a{}', 3, 100, array() ) );
		$this->assertSame( array(), $this->store->copies() );
		$this->assertSame( array(), (array) glob( Lifecycle::folder() . '/files/*' ) );
	}

	public function test_delete_copy_removes_folder_and_record() {
		$this->store->put_copy( 'themes/t/a.css', 'a{}', 3, 100, array() );
		$this->store->delete_copy( 'themes/t/a.css' );
		$this->assertSame( array(), $this->store->copies() );
		$this->assertNull( $this->store->copy_url( 'themes/t/a.css' ) );
		$this->assertSame( array( 'files' ), $this->leftovers() );
		$this->assertSame( array(), glob( Lifecycle::folder() . '/files/*/' ) );
	}

	public function test_loader_url_is_null_without_wfl_and_costs_no_query(): void {
		wp_load_alloptions();
		$queries = get_num_queries();

		$this->assertNull( $this->store->loader_url() );
		$this->assertSame( $queries, get_num_queries() );
	}

	public function test_put_loader_stores_the_file_and_sets_wfl(): void {
		$this->assertTrue( $this->store->put_loader( 'console.log(1);' ) );

		$ver = substr( hash( 'sha256', 'console.log(1);' ), 0, 10 );
		$this->assertSame( 'console.log(1);', $this->read( Lifecycle::folder() . '/webfont/webfont.js' ) );
		$this->assertFileExists( Lifecycle::folder() . '/webfont/index.php' );
		$this->assertSame( $ver, get_option( FontStore::OPTION )[ FontStore::LOADER ] );
		$this->assertSame( wp_upload_dir()['baseurl'] . '/performant-local-fonts/webfont/webfont.js?ver=' . $ver, $this->store->loader_url() );
		$this->assertSame( array( 'webfont' ), $this->leftovers() );
	}

	public function test_all_and_has_families_leave_out_wfl(): void {
		$this->store->put_loader( 'x' );

		$this->assertSame( array(), $this->store->all() );
		$this->assertFalse( $this->store->has_families() );
	}

	public function test_put_loader_failing_sets_nothing(): void {
		$blocker = wp_tempnam( 'perffonts' );
		$filter  = static function ( $dirs ) use ( $blocker ) {
			$dirs['basedir'] = $blocker; // A file, so no folder can be made under it.
			return $dirs;
		};
		add_filter( 'upload_dir', $filter );

		$this->assertFalse( $this->store->put_loader( 'x' ) );
		remove_filter( 'upload_dir', $filter );
		wp_delete_file( $blocker );
		$this->assertArrayNotHasKey( FontStore::LOADER, get_option( FontStore::OPTION, array() ) );
	}

	public function test_delete_loader_removes_the_file_and_the_key(): void {
		$this->store->put_family( self::URL, 'css', array(), array( 'Inter' ) );
		$this->store->put_loader( 'x' );

		$this->store->delete_loader();

		$this->assertDirectoryDoesNotExist( Lifecycle::folder() . '/webfont' );
		$this->assertArrayNotHasKey( FontStore::LOADER, get_option( FontStore::OPTION ) );
		$this->assertNull( $this->store->loader_url() );
		$this->assertCount( 1, $this->store->all() );
	}

	public function test_delete_all_leaves_no_webfont_folder(): void {
		$this->store->put_loader( 'x' );

		$this->store->delete_all();

		$this->assertSame( array(), $this->leftovers() );
		$this->assertNull( $this->store->loader_url() );
	}
}
