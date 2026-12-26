<?php
/**
 * The REST routes the Local Fonts screen calls (SPEC F1, F5, F7, §9, §13).
 *
 * @package Performant\LocalFonts
 */

namespace Performant\LocalFonts\Admin;

use Performant\LocalFonts\Fetch\Fetcher;
use Performant\LocalFonts\Scan\ScanJob;
use Performant\LocalFonts\Serve\Preload;
use Performant\LocalFonts\Store\FontStore;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Scan, progress, Re-fetch, Remove all and the preload setting. Every route needs manage_options; cookie
 * authentication checks the wp_rest nonce.
 */
final class FontsRest {

	const NAMESPACE = 'performant-local-fonts/v1';

	/**
	 * Hook the routes up.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public function routes(): void {
		$can = array( self::class, 'can_manage' );
		register_rest_route(
			self::NAMESPACE,
			'/scan',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start_scan' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'scan_status' ),
					'permission_callback' => $can,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/families/(?P<id>[0-9a-f]{32})/refetch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'refetch' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/families',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'remove_all' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_settings' ),
				'permission_callback' => $can,
				'args'                => array(
					'preload'   => array(
						'type'        => 'array',
						'maxItems'    => Preload::MAX,
						'uniqueItems' => true,
						'items'       => array( 'type' => 'string' ),
					),
					'keep_data' => array(
						'type'              => 'boolean',
						'validate_callback' => static fn( $value ): bool => is_bool( $value ),
					),
				),
			)
		);
	}

	/**
	 * The permission callback of every route.
	 */
	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * POST /scan.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_scan() {
		$job = new ScanJob();
		$id  = $job->start();
		if ( is_wp_error( $id ) ) {
			$data        = (array) $id->get_error_data();
			$data['job'] = $job->status();
			return new WP_Error( $id->get_error_code(), $id->get_error_message(), $data );
		}
		return new WP_REST_Response( $job->status(), 202 );
	}

	/**
	 * GET /scan.
	 */
	public function scan_status(): WP_REST_Response {
		return new WP_REST_Response( ( new ScanJob() )->status() ?? array( 'status' => 'none' ), 200 );
	}

	/**
	 * POST /families/<id>/refetch: all or nothing, the old files stay when it fails (F7).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function refetch( WP_REST_Request $request ) {
		$store = new FontStore();
		$entry = $store->get( (string) $request['id'] );
		if ( null === $entry || empty( $entry['url'] ) ) {
			return new WP_Error( 'perffonts_unknown_family', __( 'That family is not stored.', 'performant-local-fonts' ), array( 'status' => 404 ) );
		}
		$fetcher = new Fetcher( $store );
		$result  = 'file' === ( $entry['kind'] ?? '' )
			? $fetcher->fetch_file( (string) $entry['url'], (string) ( $entry['families'][0] ?? '' ), true )
			: $fetcher->fetch( (string) $entry['url'], true );
		if ( 'failed' === $result['state'] ) {
			return new WP_Error( 'perffonts_fetch_failed', (string) $result['cause'], array( 'status' => 502 ) );
		}
		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * DELETE /families: pages load as before the first Scan; the host log stays (F7).
	 */
	public function remove_all(): WP_REST_Response {
		return new WP_REST_Response( array( 'removed' => self::remove_all_families() ), 200 );
	}

	/**
	 * Remove every stored family, the Scan state and the preload choices; shared with WP-CLI's clear.
	 *
	 * @return int How many map entries were removed.
	 */
	public static function remove_all_families(): int {
		$store   = new FontStore();
		$removed = count( $store->all() );
		$store->delete_all();
		delete_option( ScanJob::OPTION );

		$settings = get_option( Preload::OPTION, array() );
		if ( is_array( $settings ) && isset( $settings['preload'] ) ) {
			unset( $settings['preload'] );
			update_option( Preload::OPTION, $settings, true );
		}
		return $removed;
	}

	/**
	 * POST /settings. Each key is optional, and saving one never resets the other (keep_data is read by Lifecycle).
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_settings( WP_REST_Request $request ) {
		if ( null !== $request->get_param( 'preload' ) ) {
			$saved = ( new Preload( new FontStore() ) )->save( (array) $request->get_param( 'preload' ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		if ( null !== $request->get_param( 'keep_data' ) ) {
			self::store_setting( 'keep_data', (bool) $request->get_param( 'keep_data' ) );
		}
		$settings = get_option( Preload::OPTION, array() );
		return new WP_REST_Response( is_array( $settings ) ? $settings : array(), 200 );
	}

	/**
	 * Sets one key of the perffonts_settings option and keeps the others.
	 *
	 * @param string $key   The key.
	 * @param mixed  $value The value.
	 */
	private static function store_setting( string $key, $value ): void {
		$settings         = get_option( Preload::OPTION, array() );
		$settings         = is_array( $settings ) ? $settings : array();
		$settings[ $key ] = $value;
		update_option( Preload::OPTION, $settings, true );
	}
}
