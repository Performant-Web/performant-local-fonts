<?php
/**
 * Covers Fetch\FileCopier: the rewritten copy of a local stylesheet file (SPEC F9, §9 component 17).
 *
 * @package Performant\LocalFonts
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Test files in a temp folder.

namespace Performant\LocalFonts\Tests\Fetch;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Store\FontStore;

/**
 * Real files under wp-content/ and the real uploads folder of the test site.
 */
class FileCopierTest extends \WP_UnitTestCase {

	private const POPPINS = 'https://fonts.googleapis.com/css2?family=Poppins:wght@400';

	/**
	 * The store.
	 *
	 * @var FontStore
	 */
	private $store;

	/**
	 * Files made by a test.
	 *
	 * @var string[]
	 */
	private $made = array();

	public function set_up() {
		parent::set_up();
		$this->store = new FontStore();
		$this->store->delete_all();
	}

	public function tear_down() {
		foreach ( $this->made as $file ) {
			if ( is_link( $file ) ) {
				unlink( $file );
			} elseif ( file_exists( $file ) ) {
				chmod( $file, 0644 );
				unlink( $file );
			}
		}
		$this->store->delete_all();
		parent::tear_down();
	}

	/**
	 * Writes a CSS file under wp-content and returns its URL.
	 *
	 * @param string $name Name under wp-content.
	 * @param string $css  Text.
	 */
	private function make( string $name, string $css ): string {
		file_put_contents( WP_CONTENT_DIR . '/' . $name, $css );
		$this->made[] = WP_CONTENT_DIR . '/' . $name;
		return content_url( '/' . $name );
	}

	/**
	 * Stores the Poppins family.
	 */
	private function store_poppins(): void {
		$this->assertTrue( $this->store->put_family( self::POPPINS, '/* poppins */', array(), array( 'Poppins' ) ) );
	}

	/**
	 * The legacy fixture's text.
	 */
	private function legacy(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/themes/perffonts-fixture/legacy.css' );
	}

	public function test_copy_rewrites_the_import_and_makes_relative_urls_absolute() {
		$this->store_poppins();
		$src     = $this->make( 'perffonts-test-legacy.css', $this->legacy() );
		$checked = FileCopier::check( $src );
		$this->assertIsArray( $checked );
		$this->assertSame( array( self::POPPINS ), $checked['imports'] );

		$this->assertTrue( FileCopier::copy( $checked, $this->store ) );
		$hash = GoogleUrl::hash( self::POPPINS );
		$ver  = $this->store->get( $hash )['ver'];
		$url  = $this->store->copy_url( 'perffonts-test-legacy.css' );
		$this->assertNotNull( $url );
		$copy = (string) file_get_contents( \Performant\LocalFonts\Lifecycle::folder() . '/' . $this->store->copies()['perffonts-test-legacy.css']['path'] );

		$base = content_url( '/' );
		$this->assertStringContainsString( '@import url("../../' . $hash . '/style.css?ver=' . $ver . '");', $copy );
		$this->assertStringContainsString( 'url(' . $base . 'img/bg.png)', $copy );
		$this->assertStringContainsString( '@import "' . $base . 'more.css";', $copy );
		$this->assertStringContainsString( '/* A comment naming https://fonts.googleapis.com/css2?family=Lobster stays as it is. */', $copy );
		$this->assertStringContainsString( "font-family: 'Poppins', sans-serif;", $copy );
	}

	public function test_missing_family_gives_an_error_and_deletes_an_earlier_copy() {
		$this->store_poppins();
		$src     = $this->make( 'perffonts-test-a.css', '@import url("' . self::POPPINS . '");' );
		$checked = FileCopier::check( $src );
		$this->assertTrue( FileCopier::copy( $checked, $this->store ) );
		$this->store->delete_family( GoogleUrl::hash( self::POPPINS ) );

		$result = FileCopier::copy( $checked, $this->store );
		$this->assertWPError( $result );
		$this->assertSame( 'perffonts_copy_family_failed', $result->get_error_code() );
		$this->assertSame( 'A font in this file could not be fetched: not copied', $result->get_error_message() );
		$this->assertSame( array(), $this->store->copies() );
	}

	public function test_too_large_file() {
		$src    = $this->make( 'perffonts-test-big.css', str_repeat( 'a', 1048577 ) );
		$result = FileCopier::check( $src );
		$this->assertWPError( $result );
		$this->assertSame( 'perffonts_copy_too_large', $result->get_error_code() );
		$this->assertSame( 'Larger than 1 MB: not copied', $result->get_error_message() );
		$this->make( 'perffonts-test-edge.css', str_repeat( 'a', 1048576 ) );
		$this->assertIsArray( FileCopier::check( content_url( '/perffonts-test-edge.css' ) ) );
	}

	public function test_outside_wp_content() {
		$outside = dirname( ABSPATH ) . '/perffonts-outside.css';
		file_put_contents( $outside, 'a{}' );
		$this->made[] = $outside;
		$link         = WP_CONTENT_DIR . '/perffonts-test-link.css';
		if ( is_link( $link ) ) {
			unlink( $link );
		}
		symlink( $outside, $link );
		$this->made[] = $link;

		foreach ( array( content_url( '/perffonts-test-link.css' ), content_url( '/../perffonts-outside.css' ) ) as $src ) {
			$result = FileCopier::check( $src );
			$this->assertWPError( $result, $src );
			$this->assertSame( 'perffonts_copy_outside', $result->get_error_code() );
			$this->assertSame( 'Outside wp-content: not copied', $result->get_error_message() );
		}
		$this->assertSame( 'perffonts_copy_outside', FileCopier::check( 'https://example.org/x.css' )->get_error_code() );
	}

	public function test_unreadable_file() {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Running as root: chmod 000 does not block reads.' );
		}
		$src = $this->make( 'perffonts-test-locked.css', 'a{}' );
		chmod( WP_CONTENT_DIR . '/perffonts-test-locked.css', 0000 );
		$result = FileCopier::check( $src );
		$this->assertWPError( $result );
		$this->assertSame( 'perffonts_copy_unreadable', $result->get_error_code() );
		$this->assertSame( "Can't read the file: not copied", $result->get_error_message() );
	}

	public function test_a_fourth_file_is_refused_but_a_stored_one_can_be_copied_again() {
		$this->store_poppins();
		foreach ( array( 'a', 'b', 'c', 'd' ) as $name ) {
			$checked[ $name ] = FileCopier::check( $this->make( "perffonts-test-$name.css", '@import url("' . self::POPPINS . '");' ) );
		}
		foreach ( array( 'a', 'b', 'c' ) as $name ) {
			$this->assertTrue( FileCopier::copy( $checked[ $name ], $this->store ) );
		}
		$result = FileCopier::copy( $checked['d'], $this->store );
		$this->assertWPError( $result );
		$this->assertSame( 'perffonts_copy_limit', $result->get_error_code() );
		$this->assertSame( 'Only 3 stylesheet files are copied: not copied', $result->get_error_message() );
		$this->assertTrue( FileCopier::copy( $checked['b'], $this->store ) );
		$this->assertCount( 3, $this->store->copies() );
	}

	public function test_the_source_file_is_not_changed() {
		$this->store_poppins();
		$src  = $this->make( 'perffonts-test-same.css', $this->legacy() );
		$path = WP_CONTENT_DIR . '/perffonts-test-same.css';
		touch( $path, 1700000000 );
		clearstatcache();
		$checked = FileCopier::check( $src );
		$this->assertTrue( FileCopier::copy( $checked, $this->store ) );
		clearstatcache();
		$this->assertSame( $this->legacy(), file_get_contents( $path ) );
		$this->assertSame( 1700000000, filemtime( $path ) );
		$this->assertSame( 1700000000, $this->store->copies()['perffonts-test-same.css']['mtime'] );
	}

	/**
	 * Drops the last rule, the one rewrite() is expected to change.
	 *
	 * @param string $css Text.
	 */
	private function without_f( string $css ): string {
		return substr( $css, 0, (int) strrpos( $css, 'f{' ) );
	}

	public function test_rewrite_leaves_absolute_and_special_urls_and_comments_alone() {
		$css = '@import url("' . self::POPPINS . '");' . "\n"
			. "a{background:url(data:image/png;base64,AAA)}\n"
			. "b{background:url(https://example.org/x.png)}\n"
			. "c{background:url(//cdn.example.org/x.png)}\n"
			. "d{background:url('/abs/x.png')}\n"
			. "e{background:url(#frag)}\n"
			. "/* @import url('" . self::POPPINS . "'); url(rel.png) */\n"
			. 'f{background:url(../up/x.png?v=1#a)}';
		$out = FileCopier::rewrite( $css, 'https://example.test/wp-content/themes/t/css/main.css', array() );
		$this->assertStringContainsString( 'f{background:url(https://example.test/wp-content/themes/t/up/x.png?v=1#a)}', $out );
		$this->assertStringContainsString( $this->without_f( $css ), $this->without_f( $out ) );

		$out = FileCopier::rewrite( $css, 'https://example.test/wp-content/themes/t/css/main.css', array( GoogleUrl::hash( self::POPPINS ) => 'abcd1234' ) );
		$this->assertStringStartsWith( '@import url("../../' . GoogleUrl::hash( self::POPPINS ) . '/style.css?ver=abcd1234");', $out );
		$this->assertStringContainsString( "/* @import url('" . self::POPPINS . "'); url(rel.png) */", $out );
	}
}
