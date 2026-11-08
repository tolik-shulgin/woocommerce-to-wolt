<?php
/**
 * REST routes:
 *   GET  /wp-json/bmagniv-wolt/v1/callback  (browser redirect back from Wolt after SSIO)
 *   POST /wp-json/bmagniv-wolt/v1/webhook   (Wolt notifications)
 * Both are public by design: callback is protected by single-use state, webhook by HMAC.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Rest {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			BMagniv_Wolt_Config::REST_NS,
			'/callback',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'callback' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			BMagniv_Wolt_Config::REST_NS,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function callback( WP_REST_Request $request ) {
		try {
			$result = BMagniv_Wolt_OAuth::handle_callback(
				sanitize_text_field( (string) $request->get_param( 'code' ) ),
				sanitize_text_field( (string) $request->get_param( 'state' ) )
			);
			$url = add_query_arg( array( 'page' => 'bmagniv-wolt', 'wolt_msg' => $result['code'] ), admin_url( 'admin.php' ) );
			nocache_headers();
			wp_safe_redirect( $url );
			exit;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'rest_callback' ) );
			$url = add_query_arg( array( 'page' => 'bmagniv-wolt', 'wolt_msg' => 'exchange_failed' ), admin_url( 'admin.php' ) );
			nocache_headers();
			wp_safe_redirect( $url );
			exit;
		}
	}

	public static function webhook( WP_REST_Request $request ) {
		try {
			$raw = $request->get_body(); // raw bytes, before any JSON parsing
			$sig = $request->get_header( 'wolt_signature' ); // WP normalises WOLT-SIGNATURE -> wolt_signature
			$code = BMagniv_Wolt_Webhook::receive( $raw, $sig );
			$res  = new WP_REST_Response( null, $code );
			$res->header( 'Cache-Control', 'no-store' );
			return $res;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'rest_webhook' ) );
			return new WP_REST_Response( null, 500 );
		}
	}
}
