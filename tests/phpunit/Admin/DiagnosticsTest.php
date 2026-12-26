<?php
/**
 * Covers Admin\Diagnostics: the Copy diagnostics text (CORE C8, SPEC §7).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Admin;

use Performant\LocalFonts\Admin\Diagnostics;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Builds the text from prepared options.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * Outbound requests seen.
	 *
	 * @var int
	 */
	private int $http = 0;

	public function set_up() {
		parent::set_up();
		( new FontStore() )->delete_all();
		delete_option( HostLog::OPTION );
		add_filter(
			'pre_http_request',
			function () {
				++$this->http;
				return new \WP_Error( 'blocked', 'blocked' );
			}
		);
	}

	public function tear_down() {
		( new FontStore() )->delete_all();
		delete_option( ScanJob::OPTION );
		parent::tear_down();
	}

	/**
	 * A finished Scan of three stored families.
	 */
	private function scanned(): void {
		$results = array();
		$finds   = array();
		foreach ( array( 'Inter', 'Lora', 'Roboto Mono' ) as $i => $name ) {
			$hash             = str_repeat( (string) ( $i + 1 ), 32 );
			$finds[ $hash ]   = array(
				'url'      => 'https://fonts.googleapis.com/css2?family=' . rawurlencode( $name ),
				'families' => array( $name ),
				'sources'  => array(),
			);
			$results[ $hash ] = array(
				'state'    => 'stored',
				'families' => array( $name ),
				'cause'    => '',
			);
			( new FontStore() )->put_family( $finds[ $hash ]['url'], 'css', array( 'a.woff2' => 'x' ), array( $name ) );
		}
		update_option(
			ScanJob::OPTION,
			array(
				'id'       => 'x',
				'status'   => 'done',
				'started'  => 1000,
				'finished' => 2000,
				'updated'  => 2000,
				'step'     => 5,
				'pages'    => array(),
				'finds'    => $finds,
				'files'    => array(),
				'results'  => $results,
				'message'  => '',
			),
			false
		);
	}

	public function test_text_has_versions_and_stored_families(): void {
		$this->scanned();
		$text = ( new Diagnostics() )->text();
		$this->assertStringContainsString( 'WordPress: ' . get_bloginfo( 'version' ), $text );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION, $text );
		$this->assertStringContainsString( 'Plugin: ' . PERFFONTS_VERSION, $text );
		foreach ( array( 'Inter', 'Lora', 'Roboto Mono' ) as $name ) {
			$this->assertMatchesRegularExpression( '/' . preg_quote( $name, '/' ) . '.*stored/', $text );
		}
		$this->assertStringContainsString( 'Map entries: 3', $text );
		$this->assertStringContainsString( 'Folder writable: yes', $text );
		$this->assertStringContainsString( 'WP-Cron next scan batch: none', $text );
	}

	public function test_host_log_shows_the_latest_twenty_newest_first(): void {
		$rows = array();
		for ( $i = 1; $i <= 25; $i++ ) {
			$rows[ 'k' . $i ] = array(
				'host'       => 'host' . $i . '.example',
				'state'      => HostLog::STATE_OTHER,
				'source'     => 'html',
				'page'       => '/secret-page-' . $i,
				'count'      => $i,
				'first_seen' => 1000 + $i,
				'last_seen'  => 1000 + $i,
			);
		}
		update_option( HostLog::OPTION, $rows, false );
		$text = ( new Diagnostics() )->text();
		for ( $i = 6; $i <= 25; $i++ ) {
			$this->assertStringContainsString( 'host' . $i . '.example', $text );
		}
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertStringNotContainsString( 'host' . $i . '.example,', $text );
			$this->assertStringNotContainsString( 'host' . $i . '.example ', $text );
		}
		$this->assertLessThan( strpos( $text, 'host24.example' ), strpos( $text, 'host25.example' ) );
		$this->assertStringNotContainsString( '/secret-page-', $text );
	}

	public function test_no_admin_email_and_no_http(): void {
		$this->scanned();
		$text = ( new Diagnostics() )->text();
		$this->assertStringNotContainsString( get_option( 'admin_email' ), $text );
		$this->assertStringNotContainsString( home_url( '/' ) . 'x', $text );
		$this->assertSame( 0, $this->http );
	}

	public function test_site_health_section(): void {
		$info = apply_filters( 'debug_information', array() );  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$this->assertArrayHasKey( 'performant-local-fonts', $info );
		$this->assertArrayHasKey( 'fields', $info['performant-local-fonts'] );
		$this->assertSame( 0, $this->http );
	}
}
