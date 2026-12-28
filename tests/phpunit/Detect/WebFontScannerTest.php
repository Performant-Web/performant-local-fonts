<?php
/**
 * Covers Detect\WebFontScanner: reading Web Font Loader configs from script text.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\WebFontScanner;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic: no WordPress state and no request.
 */
class WebFontScannerTest extends TestCase {

	public function test_inline_config_with_custom_module() {
		$js    = "WebFontConfig = { google: { families: ['Open Sans:400,700italic:latin'] }, custom: { families: ['X'], urls: ['/x.css'] } };";
		$found = WebFontScanner::read( 'var a=1; window.' . $js );

		$this->assertCount( 1, $found );
		$this->assertSame( 'config', $found[0]['form'] );
		$this->assertSame( array( 'Open Sans:400,700italic' ), $found[0]['families'] );
		$this->assertSame( array( 'latin' ), $found[0]['subsets'] );
		$this->assertSame( 'https://fonts.googleapis.com/css?family=Open+Sans:400,700italic&subset=latin', $found[0]['css_url'] );
		$this->assertNull( $found[0]['cause'] );
	}

	public function test_load_call_ignores_typekit() {
		$found = WebFontScanner::read( "WebFont.load({ google: { families: ['Merriweather:400'] }, typekit: { id: 'abc1234' } });" );

		$this->assertSame( 'load', $found[0]['form'] );
		$this->assertSame( array( 'Merriweather:400' ), $found[0]['families'] );
	}

	public function test_double_quotes_trailing_comma_two_families_and_merge() {
		$found = WebFontScanner::read( 'WebFont.load({google:{families:["Lato:400","Roboto","Lato:700",]}})' );

		$this->assertSame( array( 'Lato:400,700', 'Roboto' ), $found[0]['families'] );
		$this->assertSame( 'https://fonts.googleapis.com/css?family=Lato:400,700|Roboto', $found[0]['css_url'] );
	}

	/**
	 * Each unreadable form gives its exact cause and no families.
	 *
	 * @dataProvider cant_read
	 *
	 * @param string $js    Script text.
	 * @param string $cause Expected cause.
	 */
	public function test_unreadable_forms_give_their_cause( string $js, string $cause ) {
		$found = WebFontScanner::read( $js );

		$this->assertCount( 1, $found );
		$this->assertSame( $cause, $found[0]['cause'] );
		$this->assertSame( array(), $found[0]['families'] );
		$this->assertNull( $found[0]['css_url'] );
	}

	public function cant_read(): array {
		return array(
			'variable'    => array( 'WebFont.load({google:{families:fams}})', 'Families are a variable' ),
			'member'      => array( 'WebFont.load({google:{families:cfg.families}})', 'Families are a variable' ),
			'call'        => array( 'WebFont.load({google:{families:getFamilies()}})', 'Families are a function call' ),
			'concat'      => array( 'WebFont.load({google:{families:[].concat(a,b)}})', 'Families are a function call' ),
			'plus'        => array( "WebFont.load({google:{families:['A'+'B']}})", 'Families are a joined string' ),
			'template'    => array( 'WebFont.load({google:{families:[`A`]}})', 'Families are a joined string' ),
			'join'        => array( "WebFont.load({google:{families:['A','B'].join('|')}})", 'Families are a joined string' ),
			'text option' => array( "WebFont.load({google:{families:['A'],text:'abc'}})", 'Uses the text or api option' ),
			'api option'  => array( "WebFont.load({google:{families:['A'],api:'/x'}})", 'Uses the text or api option' ),
			'unknown'     => array( "WebFont.load({google:{families:['A:400,wide']}})", 'Unknown font variation "wide"' ),
			'unbalanced'  => array( "WebFont.load({google:{families:['A']}", "Couldn't parse the config" ),
			'no object'   => array( 'WebFont.load(config)', "Couldn't parse the config" ),
		);
	}

	public function test_only_custom_families_gives_no_entry() {
		$this->assertSame( array(), WebFontScanner::read( "WebFont.load({ custom: { families: ['My Font'], urls: ['/f.css'] } });" ) );
	}

	public function test_two_configs_come_back_in_order() {
		$js    = "WebFontConfig = {google:{families:['A']}}; WebFont.load({google:{families:['B']}});";
		$found = WebFontScanner::read( $js );

		$this->assertSame( array( 'config', 'load' ), array_column( $found, 'form' ) );
		$this->assertSame( array( array( 'A' ), array( 'B' ) ), array_column( $found, 'families' ) );
	}

	public function test_loader_version() {
		$base = '//ajax.' . 'googleapis.com/ajax/libs/webfont/';//  phpcs:ignore Generic.Strings.UnnecessaryStringConcat.Found -- Split on purpose.

		$this->assertSame( '1', WebFontScanner::loader_version( 'https:' . $base . '1/webfont.js' ) );
		$this->assertSame( '1.6', WebFontScanner::loader_version( $base . '1.6/webfont.js' ) );
		$this->assertSame( '1.6.26', WebFontScanner::loader_version( 'http:' . $base . '1.6.26/webfont.js' ) );
		$this->assertNull( WebFontScanner::loader_version( 'https://example.com/ajax/libs/webfont/1/webfont.js' ) );
		$this->assertNull( WebFontScanner::loader_version( 'https:' . $base . '1/other.js' ) );
	}
}
