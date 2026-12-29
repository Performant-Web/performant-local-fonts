<?php
/**
 * The autoload flags of the font map, settings, Scan and host log (SPEC §9 Data).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests;

use Performant\LocalFonts\Detect\GoogleUrl;
use Performant\LocalFonts\Fetch\FileCopier;
use Performant\LocalFonts\Log\HostLog;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;
use WP_UnitTestCase;

/**
 * Checks the autoload column of each option, with 10 families and the cap's copied files stored.
 */
class AutoloadFlagsTest extends WP_UnitTestCase {

	/**
	 * Ten realistic css2 URLs, each with its family name. The first three are the theme fixture's (SPEC §8).
	 */
	private const FAMILIES = array(
		array( 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap', 'Inter' ),
		array( 'https://fonts.googleapis.com/css2?family=Lora:ital@0;1&display=swap', 'Lora' ),
		array( 'https://fonts.googleapis.com/css2?family=Roboto+Mono', 'Roboto Mono' ),
		array( 'https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&display=swap', 'Open Sans' ),
		array( 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;700&display=swap', 'Roboto' ),
		array( 'https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700&display=swap', 'Montserrat' ),
		array( 'https://fonts.googleapis.com/css2?family=Poppins:wght@400;700&display=swap', 'Poppins' ),
		array( 'https://fonts.googleapis.com/css2?family=Lato:wght@400;700&display=swap', 'Lato' ),
		array( 'https://fonts.googleapis.com/css2?family=Raleway:wght@400;700&display=swap', 'Raleway' ),
		array( 'https://fonts.googleapis.com/css2?family=Nunito:wght@400;700&display=swap', 'Nunito' ),
	);

	/**
	 * The store.
	 *
	 * @var FontStore
	 */
	private $store;

	public function set_up() {
		parent::set_up();
		$this->store = new FontStore();
		$this->store->delete_all();
		delete_option( Preload::OPTION );
		delete_option( ScanJob::OPTION );
		delete_option( HostLog::OPTION );

		$slug = 0;
		foreach ( self::FAMILIES as list( $url, $family ) ) {
			++$slug;
			$prefix = 'f' . $slug;
			$css    = "@font-face { font-family: '$family'; font-style: normal; font-weight: 400; src: url(https://example.test/up/{$prefix}4.woff2) format('woff2'); }\n"
				. "@font-face { font-family: '$family'; font-style: normal; font-weight: 700; src: url(https://example.test/up/{$prefix}7.woff2) format('woff2'); }\n";
			$files  = array(
				"{$prefix}4.woff2" => 'x',
				"{$prefix}7.woff2" => 'x',
			);
			$this->store->put_family( $url, $css, $files, array( $family ) );
		}

		// The most copied stylesheet files the cap allows, each with one Google @import (SPEC F9, §10 v0.2): their records sit in the map.
		$copies = array(
			'themes/perffonts-fixture/assets/css/theme-typography.css' => self::FAMILIES[0][0],
			'themes/perffonts-fixture/assets/css/layout-header.css'    => self::FAMILIES[1][0],
			'plugins/page-builder/assets/css/frontend-styles.css'      => self::FAMILIES[2][0],
		);
		foreach ( array_slice( $copies, 0, FileCopier::MAX_COPIES, true ) as $relative => $import ) {
			$this->assertTrue( $this->store->put_copy( $relative, '/* copy */ .legacy { font-family: Inter, sans-serif; }', 12000, 1700000000, array( GoogleUrl::hash( $import ) ) ) );
		}

		// Two preloads, the most the owner can choose (SPEC F5).
		$preload = new Preload( $this->store );
		$preload->save( array_slice( array_column( $preload->options(), 'id' ), 0, 2 ) );
	}

	public function tear_down() {
		$this->store->delete_loader();
		$this->store->delete_all();
		delete_option( Preload::OPTION );
		delete_option( ScanJob::OPTION );
		delete_option( HostLog::OPTION );
		parent::tear_down();
	}

	public function test_only_the_map_and_settings_are_autoloaded() {
		// Written with autoload off, as the Scan and the host log write them.
		add_option( ScanJob::OPTION, array( 'time' => time() ), '', false );
		( new HostLog() )->record( 'fonts.googleapis.com', HostLog::STATE_SERVED, 'stylesheet', '/' );

		$this->assertContains( $this->autoload( FontStore::OPTION ), array( 'on', 'yes' ) );
		$this->assertContains( $this->autoload( Preload::OPTION ), array( 'on', 'yes' ) );
		$this->assertContains( $this->autoload( ScanJob::OPTION ), array( 'off', 'no' ) );
		$this->assertContains( $this->autoload( HostLog::OPTION ), array( 'off', 'no' ) );
	}

	/**
	 * The autoloaded map and settings fit the budget (SPEC §9, §10; the Lead's decision on #54).
	 *
	 * Measured as the stored option_value bytes, which is what loads on every request.
	 */
	public function test_map_and_settings_fit_the_autoload_budget() {
		$bytes = $this->store->autoload_bytes();

		$this->assertLessThanOrEqual( FontStore::AUTOLOAD_BUDGET, $bytes, "Autoloaded map and settings take $bytes bytes with 10 families and " . FileCopier::MAX_COPIES . ' copies; the budget is ' . FontStore::AUTOLOAD_BUDGET . '.' );
	}

	/**
	 * The autoloaded map with the Web Font Loader's wfl key still fits the budget (SPEC §10 v0.3, §15.11).
	 *
	 * The key is a 10-character hash; the loader file and its family table are not autoloaded.
	 */
	public function test_map_with_the_web_font_loader_key_fits_the_autoload_budget() {
		$this->assertTrue( $this->store->put_loader( 'window.WebFont = {};' ) );

		$bytes = $this->store->autoload_bytes();

		$this->assertLessThanOrEqual( FontStore::AUTOLOAD_BUDGET, $bytes, "Autoloaded map, settings and wfl key take $bytes bytes with 10 families and " . FileCopier::MAX_COPIES . ' copy; the budget is ' . FontStore::AUTOLOAD_BUDGET . '.' );
	}

	/**
	 * The autoload column for an option. get_option() does not expose it.
	 *
	 * @param string $name Option name.
	 */
	private function autoload( string $name ): ?string {
		global $wpdb;
		// WordPress 6.6 and later store autoload as 'on' or 'off'; older versions as 'yes' or 'no'.
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test-only read of the autoload flag.
	}
}
