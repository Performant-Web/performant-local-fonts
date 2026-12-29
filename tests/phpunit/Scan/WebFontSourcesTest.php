<?php
/**
 * Covers the null guard in Scan\WebFontSources::take() (SPEC §12: a call with only non-Google families).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Scan;

use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\WebFontSources;
use WP_UnitTestCase;

/**
 * Unit tests for the loader step and the Web Font Loader reader's guards (SPEC F10).
 */
class WebFontSourcesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( HostLog::OPTION );
	}

	public function tear_down() {
		delete_option( HostLog::OPTION );
		parent::tear_down();
	}

	/**
	 * A config with neither a Google CSS URL nor a cause adds no find, no entry and no log row.
	 */
	public function test_a_config_with_no_css_url_and_no_cause_adds_nothing() {
		$sources = new WebFontSources( new HostLog() );
		$take    = new \ReflectionMethod( WebFontSources::class, 'take' );
		$take->setAccessible( true );

		$state      = array(
			'finds'   => array(),
			'results' => array(),
		);
		$wfl        = array_merge( WebFontSources::empty_state(), array( 'seen' => true ) );
		$wfl_before = $wfl;
		$causes     = array();
		$configs    = array(
			array(
				'form'     => 'config',
				'families' => array( 'Lora' ),
				'css_url'  => null,
				'cause'    => null,
			),
		);

		$found = $take->invokeArgs( $sources, array( &$state, &$wfl, $configs, '/a/', &$causes ) );

		$this->assertTrue( $found );
		$this->assertSame( array(), $state['finds'] );
		$this->assertSame( $wfl_before, $wfl );
		$this->assertSame( array(), $causes );
	}
}
