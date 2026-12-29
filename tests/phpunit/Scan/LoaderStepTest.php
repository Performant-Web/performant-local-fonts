<?php
/**
 * Covers Scan\LoaderStep: the loader step's decisions on a Scan's results (SPEC F10, §9 component 7).
 *
 * The served and hash-check cases need the Google stub and a full Scan, so they stay in ScanJobTest.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Scan;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\LoaderStep;
use Performant\LocalFonts\Scan\WebFontSources;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Unit tests for the loader step and the Web Font Loader reader's guards (SPEC F10).
 */
class LoaderStepTest extends WP_UnitTestCase {

	const LORA_CSS = 'https://fonts.googleapis.com/css2?family=Lora:wght@400';

	public function set_up() {
		parent::set_up();
		( new FontStore() )->delete_all();
		delete_option( HostLog::OPTION );
	}

	public function tear_down() {
		( new FontStore() )->delete_all();
		delete_option( HostLog::OPTION );
		parent::tear_down();
	}

	private function lora_entries(): array {
		return array(
			array(
				'family'  => 'Lora',
				'css_url' => self::LORA_CSS,
			),
		);
	}

	/**
	 * A job state with the given wfl key and family results.
	 *
	 * @param array<string, mixed> $wfl     The wfl key.
	 * @param array<string, mixed> $results The results by hash.
	 * @return array<string, mixed>
	 */
	private function state( array $wfl, array $results = array() ): array {
		return array(
			'wfl'     => array_merge( WebFontSources::empty_state(), $wfl ),
			'results' => $results,
		);
	}

	public function test_no_web_font_loader_seen_deletes_an_old_loader_and_adds_no_result() {
		( new FontStore() )->put_loader( 'x' );

		$state = ( new LoaderStep( new HostLog() ) )->run( $this->state( array() ), new FontStore() );

		$this->assertNull( ( new FontStore() )->loader_url() );
		$this->assertArrayNotHasKey( 'loader', $state['results'] );
	}

	public function test_a_blocked_scan_is_skipped_logs_its_cause_and_deletes_the_loader() {
		( new FontStore() )->put_loader( 'x' );

		$state = ( new LoaderStep( new HostLog() ) )->run(
			$this->state(
				array(
					'seen'    => true,
					'blocked' => array( 'Families are a variable' ),
					'entries' => $this->lora_entries(),
				)
			),
			new FontStore()
		);

		$this->assertNull( ( new FontStore() )->loader_url() );
		$this->assertSame(
			array(
				'state' => 'skipped',
				'cause' => 'Families are a variable',
			),
			$state['results']['loader']
		);
		$rows = array_column( ( new HostLog() )->rows(), 'source' );
		$this->assertContains( 'Web Font Loader (Families are a variable)', $rows );
	}

	public function test_no_google_family_is_skipped_with_its_cause() {
		$state = ( new LoaderStep( new HostLog() ) )->run( $this->state( array( 'seen' => true ) ), new FontStore() );

		$this->assertSame( 'skipped', $state['results']['loader']['state'] );
		$this->assertSame( 'No Google family for the loader', $state['results']['loader']['cause'] );
	}

	public function test_a_family_with_no_stored_result_fails_and_names_the_family() {
		$state = ( new LoaderStep( new HostLog() ) )->run(
			$this->state(
				array(
					'seen'    => true,
					'entries' => $this->lora_entries(),
				)
			),
			new FontStore()
		);

		$this->assertSame( 'failed', $state['results']['loader']['state'] );
		$this->assertSame( 'Font not stored: Lora', $state['results']['loader']['cause'] );
		$this->assertNull( ( new FontStore() )->loader_url() );
	}

	public function test_a_family_result_that_is_not_stored_fails_the_loader() {
		$hash  = GoogleUrl::hash( self::LORA_CSS );
		$state = ( new LoaderStep( new HostLog() ) )->run(
			$this->state(
				array(
					'seen'    => true,
					'entries' => $this->lora_entries(),
				),
				array( $hash => array( 'state' => 'failed' ) )
			),
			new FontStore()
		);

		$this->assertSame( 'failed', $state['results']['loader']['state'] );
		$this->assertSame( 'Font not stored: Lora', $state['results']['loader']['cause'] );
	}
}
