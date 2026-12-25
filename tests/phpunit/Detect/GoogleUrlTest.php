<?php
/**
 * Covers Detect\GoogleUrl: recognising, normalising and reading Google font URLs.
 *
 * @package Performant\LocalFonts
 */

// PHPCompatibility reads the method name families() as the removed "fam" extension. It is the API the issue names.
// phpcs:disable PHPCompatibility.Extensions.RemovedExtensions.famRemoved

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\GoogleUrl;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic: no WordPress state and no request.
 */
class GoogleUrlTest extends TestCase {

	public function test_css2_url_lists_its_family_and_display() {
		$url = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';

		$this->assertTrue( GoogleUrl::is_css( $url ) );
		$this->assertFalse( GoogleUrl::is_file( $url ) );
		$this->assertSame( array( 'Inter' ), GoogleUrl::families( $url ) );
		$this->assertSame( 'swap', GoogleUrl::display( $url ) );
	}

	public function test_css_url_splits_families_on_pipe_and_normalises_protocol_relative() {
		$url = '//fonts.googleapis.com/css?family=Open+Sans:400,700|Lora:400italic';

		$this->assertTrue( GoogleUrl::is_css( $url ) );
		$this->assertSame( array( 'Open Sans', 'Lora' ), GoogleUrl::families( $url ) );
		$this->assertSame(
			'https://fonts.googleapis.com/css?family=Open+Sans:400,700|Lora:400italic',
			GoogleUrl::normalise( $url )
		);
	}

	public function test_ampersand_entities_normalise_to_the_same_url_and_hash() {
		$plain   = 'https://fonts.googleapis.com/css2?family=Inter&display=swap';
		$amp     = 'https://fonts.googleapis.com/css2?family=Inter&amp;display=swap';
		$numeric = 'https://fonts.googleapis.com/css2?family=Inter&#038;display=swap';

		$this->assertSame( GoogleUrl::normalise( $plain ), GoogleUrl::normalise( $amp ) );
		$this->assertSame( GoogleUrl::normalise( $plain ), GoogleUrl::normalise( $numeric ) );
		$this->assertSame( GoogleUrl::hash( $plain ), GoogleUrl::hash( $amp ) );
		$this->assertSame( GoogleUrl::hash( $plain ), GoogleUrl::hash( $numeric ) );
	}

	public function test_query_parameters_sort_by_name_but_families_keep_their_order() {
		$url = 'https://fonts.googleapis.com/css2?display=swap&family=Lora&family=Inter';

		$this->assertSame(
			'https://fonts.googleapis.com/css2?display=swap&family=Lora&family=Inter',
			GoogleUrl::normalise( 'https://fonts.googleapis.com/css2?family=Lora&family=Inter&display=swap' )
		);
		$this->assertSame( array( 'Lora', 'Inter' ), GoogleUrl::families( $url ) );
	}

	public function test_http_upgrades_to_https_and_the_host_is_lowercased() {
		$this->assertSame(
			'https://fonts.googleapis.com/css2?family=Inter',
			GoogleUrl::normalise( 'HTTP://Fonts.GoogleApis.com/css2?family=Inter' )
		);
	}

	public function test_a_url_with_twenty_families_returns_them_in_order() {
		$names = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$names[] = "Family {$i}";
		}
		$url = 'https://fonts.googleapis.com/css?family=' . implode( '|', array_map( 'rawurlencode', $names ) );
		$url = str_replace( '%20', '+', $url );

		$this->assertSame( $names, GoogleUrl::families( $url ) );
	}

	public function test_a_font_file_url_is_a_file_not_css() {
		$url = 'https://fonts.gstatic.com/s/inter/v13/x.woff2';

		$this->assertTrue( GoogleUrl::is_file( $url ) );
		$this->assertFalse( GoogleUrl::is_css( $url ) );
		$this->assertNull( GoogleUrl::normalise( $url ) );
		$this->assertSame( array(), GoogleUrl::families( $url ) );
	}

	public function test_the_ajax_library_is_neither_css_nor_a_file() {
		$url = 'https://ajax.googleapis.com/ajax/libs/webfont/1/webfont.js';

		$this->assertFalse( GoogleUrl::is_css( $url ) );
		$this->assertFalse( GoogleUrl::is_file( $url ) );
		$this->assertNull( GoogleUrl::normalise( $url ) );
	}

	public function test_a_lookalike_host_is_not_google() {
		$url = 'https://fonts.googleapis.com.evil.test/css2?family=X';

		$this->assertFalse( GoogleUrl::is_css( $url ) );
		$this->assertNull( GoogleUrl::normalise( $url ) );
		$this->assertSame( array(), GoogleUrl::families( $url ) );
	}

	/**
	 * Hosts and whether each is a Google font host.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function font_host_provider() {
		return array(
			'css host'            => array( 'fonts.googleapis.com', true ),
			'file host'           => array( 'fonts.gstatic.com', true ),
			'upper-case css host' => array( 'FONTS.GOOGLEAPIS.COM', true ),
			'ajax host'           => array( 'ajax.googleapis.com', false ),
			'subdomain'           => array( 'x.fonts.gstatic.com', false ),
		);
	}

	/**
	 * Font host matching.
	 *
	 * @dataProvider font_host_provider
	 *
	 * @param string $host     Host name.
	 * @param bool   $expected Whether it is a font host.
	 */
	public function test_font_host_matches_exactly( $host, $expected ) {
		$this->assertSame( $expected, GoogleUrl::is_font_host( $host ) );
	}

	/**
	 * URLs and the display value each should give.
	 *
	 * @return array<string, array{string, ?string}>
	 */
	public function display_provider() {
		return array(
			'swap'     => array( 'https://fonts.googleapis.com/css2?family=A&display=swap', 'swap' ),
			'optional' => array( 'https://fonts.googleapis.com/css2?family=A&display=optional', 'optional' ),
			'unknown'  => array( 'https://fonts.googleapis.com/css2?family=A&display=bogus', null ),
			'absent'   => array( 'https://fonts.googleapis.com/css2?family=A', null ),
		);
	}

	/**
	 * Display parameter handling.
	 *
	 * @dataProvider display_provider
	 *
	 * @param string  $url      URL to read.
	 * @param ?string $expected Expected display value.
	 */
	public function test_display_is_only_a_known_value( $url, $expected ) {
		$this->assertSame( $expected, GoogleUrl::display( $url ) );
	}
}
// phpcs:enable PHPCompatibility.Extensions.RemovedExtensions.famRemoved
