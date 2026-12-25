<?php
/**
 * Covers Detect\ThemeJsonScanner: Google font faces in theme.json and user global styles.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\ThemeJsonScanner;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_Theme_JSON_Resolver;
use WP_UnitTestCase;

/**
 * Reads theme data only: no request is made.
 */
class ThemeJsonScannerTest extends WP_UnitTestCase {

	private const GOOGLE_CSS  = 'https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap';
	private const GOOGLE_FILE = 'https://fonts.gstatic.com/s/inter/v13/inter.woff2';

	/**
	 * The installed stub, to prove nothing is requested.
	 *
	 * @var GoogleFontsStub
	 */
	private $stub;

	public function set_up() {
		parent::set_up();
		$this->stub = GoogleFontsStub::install();
		WP_Theme_JSON_Resolver::clean_cached_data();
	}

	public function tear_down() {
		remove_all_filters( 'wp_theme_json_data_user' );
		WP_Theme_JSON_Resolver::clean_cached_data();
		$this->stub->uninstall();
		parent::tear_down();
	}

	/**
	 * Theme JSON with one font family holding the given faces.
	 *
	 * @param array<int, array<string, mixed>> $faces Face definitions.
	 */
	private function theme_with_faces( array $faces ): array {
		return array(
			'settings' => array(
				'typography' => array(
					'fontFamilies' => array(
						array(
							'fontFamily' => 'Inter, sans-serif',
							'name'       => 'Inter',
							'slug'       => 'inter',
							'fontFace'   => $faces,
						),
					),
				),
			),
		);
	}

	public function test_google_face_with_a_string_src_is_found() {
		$theme = $this->theme_with_faces( array( array( 'src' => self::GOOGLE_CSS ) ) );

		$this->assertSame(
			array(
				array(
					'family' => 'Inter, sans-serif',
					'slug'   => 'inter',
					'src'    => self::GOOGLE_CSS,
					'origin' => 'theme',
				),
			),
			ThemeJsonScanner::scan( $theme )
		);
	}

	public function test_array_src_with_a_local_url_first_finds_the_google_url_second() {
		$theme = $this->theme_with_faces(
			array( array( 'src' => array( 'file:./assets/fonts/x.woff2', self::GOOGLE_FILE ) ) )
		);

		$finds = ThemeJsonScanner::scan( $theme );

		$this->assertCount( 1, $finds );
		$this->assertSame( self::GOOGLE_FILE, $finds[0]['src'] );
	}

	public function test_local_file_src_is_not_found() {
		$theme = $this->theme_with_faces( array( array( 'src' => 'file:./assets/fonts/x.woff2' ) ) );

		$this->assertSame( array(), ThemeJsonScanner::scan( $theme ) );
	}

	public function test_origin_keyed_font_families_are_both_read() {
		$theme = array(
			'settings' => array(
				'typography' => array(
					'fontFamilies' => array(
						'theme'  => array(
							array(
								'fontFamily' => 'Inter',
								'slug'       => 'inter',
								'fontFace'   => array( array( 'src' => self::GOOGLE_CSS ) ),
							),
						),
						'custom' => array(
							array(
								'fontFamily' => 'Lora',
								'slug'       => 'lora',
								'fontFace'   => array( array( 'src' => self::GOOGLE_FILE ) ),
							),
						),
					),
				),
			),
		);

		$finds = ThemeJsonScanner::scan( $theme );

		$this->assertSame( array( 'inter', 'lora' ), array_column( $finds, 'slug' ) );
	}

	/**
	 * WordPress strips font families from saved user global styles, so the user data is supplied by the
	 * wp_theme_json_data_user filter, which runs before get_raw_data(). The test covers scan_site()'s wiring.
	 */
	public function test_scan_site_reads_user_global_styles_after_the_theme_with_origin_user() {
		$user_styles = array(
			'version'  => 3,
			'settings' => array(
				'typography' => array(
					'fontFamilies' => array(
						'custom' => array(
							array(
								'fontFamily' => 'Lora',
								'slug'       => 'lora',
								'fontFace'   => array( array( 'src' => self::GOOGLE_FILE ) ),
							),
						),
					),
				),
			),
		);
		add_filter(
			'wp_theme_json_data_user',
			static fn( $data ) => $data->update_with( $user_styles )
		);
		WP_Theme_JSON_Resolver::clean_cached_data();

		$finds = ThemeJsonScanner::scan_site();

		$user_rows = array_values( array_filter( $finds, static fn( array $row ): bool => 'user' === $row['origin'] ) );
		$this->assertSame(
			array(
				array(
					'family' => 'Lora',
					'slug'   => 'lora',
					'src'    => self::GOOGLE_FILE,
					'origin' => 'user',
				),
			),
			$user_rows
		);
		// The theme's rows come first; the user's are last.
		$this->assertSame( 'user', end( $finds )['origin'] );
		$this->assertSame( array(), $this->stub->requests() );
	}
}
