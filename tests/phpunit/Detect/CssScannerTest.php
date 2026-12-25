<?php
/**
 * Covers Detect\CssScanner: finding Google @import and @font-face sources in a CSS string.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\CssScanner;
use Performant\LocalFonts\Detect\GoogleUrl;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic: no WordPress state and no request.
 */
class CssScannerTest extends TestCase {

	private const CSS2 = 'https://fonts.googleapis.com/css2?family=Inter&display=swap';

	public function test_each_import_form_with_a_google_url_is_found() {
		$forms = array(
			'@import url("' . self::CSS2 . '");',
			"@import url('" . self::CSS2 . "');",
			'@import url(' . self::CSS2 . ');',
			'@import "' . self::CSS2 . '";',
		);

		foreach ( $forms as $css ) {
			$finds = CssScanner::scan( $css );

			$this->assertCount( 1, $finds, $css );
			$this->assertSame( 'import', $finds[0]['type'], $css );
			$this->assertSame( GoogleUrl::normalise( self::CSS2 ), $finds[0]['url'], $css );
		}
	}

	public function test_import_of_a_non_google_url_is_not_found() {
		$css = '@import url("https://example.com/fonts/site.css");';

		$this->assertSame( array(), CssScanner::scan( $css ) );
	}

	public function test_font_face_with_a_gstatic_source_is_found_with_its_family() {
		$file = 'https://fonts.gstatic.com/s/lora/v1/a.woff2';
		$css  = "@font-face { font-family: 'Lora'; src: url({$file}) format('woff2'); }";

		$finds = CssScanner::scan( $css );

		$this->assertCount( 1, $finds );
		$this->assertSame( 'font-face', $finds[0]['type'] );
		$this->assertSame( 'Lora', $finds[0]['family'] );
		$this->assertSame( $file, $finds[0]['url'] );
	}

	public function test_font_face_family_is_null_when_the_block_names_none() {
		$css = '@font-face { src: url(https://fonts.gstatic.com/s/lora/v1/a.woff2) format("woff2"); }';

		$finds = CssScanner::scan( $css );

		$this->assertCount( 1, $finds );
		$this->assertNull( $finds[0]['family'] );
	}

	public function test_google_urls_inside_comments_are_not_found() {
		$css = '/* @import url("' . self::CSS2 . '"); */'
			. ' /* @font-face { font-family: X; src: url(https://fonts.gstatic.com/s/x.woff2); } */';

		$this->assertSame( array(), CssScanner::scan( $css ) );
	}

	public function test_finds_come_back_in_source_order_with_their_offsets() {
		$import = '@import url("' . self::CSS2 . '");';
		$face   = '@font-face { font-family: "Open Sans"; src: url(https://fonts.gstatic.com/s/opensans.woff2); }';
		$css    = "body { color: red; }\n" . $import . "\n" . $face;

		$finds = CssScanner::scan( $css );

		$this->assertCount( 2, $finds );
		$this->assertSame( 'import', $finds[0]['type'] );
		$this->assertSame( 'font-face', $finds[1]['type'] );
		$this->assertSame( strpos( $css, '@import' ), $finds[0]['offset'] );
		$this->assertSame( strpos( $css, '@font-face' ), $finds[1]['offset'] );
		$this->assertSame( 'Open Sans', $finds[1]['family'] );
	}

	public function test_input_over_256_kb_returns_nothing() {
		$css = '@import url("' . self::CSS2 . '");' . str_repeat( ' ', 300 * 1024 );

		$this->assertSame( array(), CssScanner::scan( $css ) );
	}

	public function test_unclosed_font_face_is_skipped_without_a_warning() {
		$css = '@font-face { font-family: Lora; src: url(https://fonts.gstatic.com/s/lora/v1/a.woff2);';

		$this->assertSame( array(), CssScanner::scan( $css ) );
	}
}
