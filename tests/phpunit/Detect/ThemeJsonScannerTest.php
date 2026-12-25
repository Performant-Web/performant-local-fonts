<?php
/**
 * Covers Detect\ThemeJsonScanner: Google font faces in theme.json and user global styles.
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Tests\Detect;

use Performant\LocalFonts\Detect\ThemeJsonScanner;
use Performant\LocalFonts\Tests\Lab\GoogleFontsStub;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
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
		$GLOBALS['wp_rest_server'] = new WP_REST_Server(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's REST server global.
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	public function tear_down() {
		remove_all_filters( 'wp_theme_json_data_user' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's REST server global.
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
	 * Supplies user data through the wp_theme_json_data_user filter, so scan_site()'s wiring is tested without
	 * depending on what a REST save keeps. The REST route itself is covered by the tests below.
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

	/**
	 * Saves global styles through the Site Editor's route, as an administrator. On WordPress 7.2 the saved
	 * fontFamilies are kept, so the Google face is found with origin user.
	 */
	public function test_global_styles_saved_through_the_rest_route_keep_the_google_face_with_origin_user() {
		$this->act_as_admin();
		$post_id = WP_Theme_JSON_Resolver::get_user_global_styles_post_id();

		$response = $this->rest(
			'POST',
			'/wp/v2/global-styles/' . $post_id,
			array(
				'settings' => array(
					'typography' => array(
						'fontFamilies' => array(
							'custom' => array(
								array(
									'fontFamily' => 'Lora',
									'name'       => 'Lora',
									'slug'       => 'lora',
									'fontFace'   => array(
										array(
											'src'        => self::GOOGLE_FILE,
											'fontFamily' => 'Lora',
											'fontStyle'  => 'normal',
											'fontWeight' => '400',
										),
									),
								),
							),
						),
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );

		WP_Theme_JSON_Resolver::clean_cached_data();
		$user_rows = array_values(
			array_filter( ThemeJsonScanner::scan_site(), static fn( array $row ): bool => 'user' === $row['origin'] )
		);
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
		$this->assertSame( array(), $this->stub->requests() );
	}

	/**
	 * A Font Library install (wp_font_family and wp_font_face posts) with an uploads src is not a Google
	 * font, so scan_site() reports nothing for it.
	 */
	public function test_font_library_install_with_an_uploads_src_is_not_found() {
		$this->act_as_admin();

		$family = $this->rest(
			'POST',
			'/wp/v2/font-families',
			array(
				'font_family_settings' => wp_json_encode(
					array(
						'fontFamily' => 'Probe Sans',
						'name'       => 'Probe Sans',
						'slug'       => 'probe-sans',
					)
				),
			)
		);
		$this->assertSame( 201, $family->get_status() );

		$face = $this->rest(
			'POST',
			'/wp/v2/font-families/' . $family->get_data()['id'] . '/font-faces',
			array(
				'font_face_settings' => wp_json_encode(
					array(
						'fontFamily' => 'Probe Sans',
						'fontStyle'  => 'normal',
						'fontWeight' => '400',
						'src'        => 'http://example.org/wp-content/uploads/fonts/probe-sans.woff2',
					)
				),
			)
		);
		$this->assertSame( 201, $face->get_status() );

		WP_Theme_JSON_Resolver::clean_cached_data();
		$this->assertSame( array(), ThemeJsonScanner::scan_site() );
		$this->assertSame( array(), $this->stub->requests() );
	}

	private function act_as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Sends a REST request in-process.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route, such as /wp/v2/font-families.
	 * @param array<string, mixed> $params Request parameters.
	 */
	private function rest( string $method, string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}
		return rest_do_request( $request );
	}
}
