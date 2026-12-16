<?php
/**
 * REST endpoint used by the bed board's auto-refresh. Logged-in staff only.
 *
 * @package HSC_Bed_Tracker
 */

defined( 'ABSPATH' ) || exit;

final class HSC_BT_Rest {

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		register_rest_route(
			'hsc/v1',
			'/board',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn() => current_user_can( 'hsc_view_board' ),
				'callback'            => array( __CLASS__, 'board' ),
			)
		);
	}

	public static function board( WP_REST_Request $request ): WP_REST_Response {
		// board_filters() reads $_GET, which carries the same query string.
		$response = new WP_REST_Response(
			array(
				'html'    => HSC_BT_Screens::board_results( HSC_BT_Screens::board_filters() ),
				'updated' => wp_date( get_option( 'time_format' ) ),
			)
		);
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
