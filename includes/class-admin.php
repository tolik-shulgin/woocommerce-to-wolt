<?php
/**
 * Admin page: WooCommerce > חיבור וולט
 * Shows status (never secret values), connect / reconnect, refresh now, connection test, recent notifications, log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Admin {

	const CAP = 'manage_options';

	const MESSAGES = array(
		'connected'         => array( 'success', 'החנות חוברה לוולט בהצלחה.' ),
		'reconnected_same'  => array( 'success', 'חיבור מחדש הצליח. זו אותה חנות בוולט, והמפתחות חודשו.' ),
		'connected_changed' => array( 'warning', 'חיבור מחדש הצליח, אבל נבחרה חנות אחרת בוולט. החנות הקודמת סומנה כמוחלפת (לא נמחקה).' ),
		'bad_state'         => array( 'error', 'החיבור נכשל: הקישור פג תוקף או כבר נוצל. לחץ שוב על "חבר לוולט".' ),
		'no_code'           => array( 'error', 'החיבור בוטל או לא הושלם בוולט.' ),
		'exchange_failed'   => array( 'error', 'וולט לא אישרו את החיבור. בדוק את היומן למטה. אם זה חוזר, צריך לבקש מוולט לאפס את החיבור.' ),
		'no_venue_in_token' => array( 'error', 'וולט לא החזירו מזהה חנות. צריך לפנות לוולט.' ),
		'save_failed'       => array( 'error', 'החיבור הצליח אבל השמירה נכשלה. נסה "חבר מחדש".' ),
		'refreshed'         => array( 'success', 'המפתחות חודשו.' ),
		'refresh_other'     => array( 'warning', 'החידוש לא הושלם. בדוק את היומן למטה.' ),
		'missing_config'    => array( 'error', 'חסרות הגדרות בשרת. אי אפשר להתחבר.' ),
		'settings_saved'    => array( 'success', 'ההגדרות נשמרו בהצלחה.' ),
		'test_ok'           => array( 'success', 'הבדיקה עברה בהצלחה.' ),
		'test_failed'       => array( 'error', 'הבדיקה נכשלה. בדוק את היומן.' ),
		'menu_sync_ok'      => array( 'success', 'סנכרון התפריט הושלם בהצלחה.' ),
		'menu_sync_failed'  => array( 'error', 'סנכרון התפריט נכשל. בדוק את היומן.' ),
		'export_created'    => array( 'success', 'קובץ הייצוא נוצר בהצלחה.' ),
		'export_failed'     => array( 'error', 'יצירת קובץ הייצוא נכשלה. בדוק את היומן.' ),
		'log_cleared'       => array( 'success', 'היומן נוקה בהצלחה. אפשר להתחיל בדיקה נקייה.' ),
	);

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 99 );
		add_action( 'admin_post_bmagniv_wolt_connect', array( __CLASS__, 'action_connect' ) );
		add_action( 'admin_post_bmagniv_wolt_refresh', array( __CLASS__, 'action_refresh' ) );
		add_action( 'admin_post_bmagniv_wolt_test', array( __CLASS__, 'action_test' ) );
		add_action( 'admin_post_bmagniv_wolt_save_settings', array( __CLASS__, 'action_save_settings' ) );
		add_action( 'admin_post_bmagniv_wolt_run_test', array( __CLASS__, 'action_run_test' ) );
		add_action( 'admin_post_bmagniv_wolt_create_export', array( __CLASS__, 'action_create_export' ) );
		add_action( 'admin_post_bmagniv_wolt_download_export', array( __CLASS__, 'action_download_export' ) );
		add_action( 'admin_post_bmagniv_wolt_clear_log', array( __CLASS__, 'action_clear_log' ) );

		// Wolt order badge (Super-Pharm style, based on _wolt_order_id meta)
		add_action( 'admin_head', array( __CLASS__, 'bm_wolt_badge_css' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'bm_wolt_order_column' ), 20, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'bm_wolt_order_column_hpos' ), 20, 2 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'bm_wolt_order_details_badge' ) );
		add_filter( 'views_edit-shop_order', array( __CLASS__, 'bm_wolt_order_views' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'bm_wolt_order_pre_get_posts' ) );
	}

	/**
	 * Output CSS for the Wolt order badge (light blue #54bce1).
	 */
	public static function bm_wolt_badge_css() {
		echo '<style>
.bm-wolt-badge{display:inline-flex;align-items:center;gap:5px;background:#54bce1;color:#000;font-size:11px;font-weight:700;line-height:1;padding:3px 9px 3px 4px;border-radius:999px;margin:0 6px;vertical-align:middle;white-space:nowrap}
.bm-wolt-badge.done{background:#fff;color:#54bce1;box-shadow:inset 0 0 0 1.5px #54bce1}
.bm-wolt-badge.off{background:#f3f4f6;color:#9ca3af;box-shadow:inset 0 0 0 1.5px #d1d5db}
.bm-wolt-ic{display:inline-flex;align-items:center;justify-content:center;width:15px;height:15px;border-radius:50%;font-style:normal;font-size:10px;font-weight:900}
.bm-wolt-ic.ok{background:#54bce1;color:#000}
.bm-wolt-ic.x{background:#9ca3af;color:#fff}
.bm-wolt-ic.wait{background:#fff;color:#54bce1;font-size:16px}
.bm-wolt-warn{display:inline-block;background:#fee2e2;color:#b91c1c;font-size:11px;font-weight:700;padding:3px 8px;border-radius:999px;margin:0 2px;vertical-align:middle;white-space:nowrap}
</style>';
	}

	public static function menu() {
		$parent = class_exists( 'WooCommerce' ) ? 'woocommerce' : 'tools.php';
		add_submenu_page( $parent, 'חיבור וולט', 'חיבור וולט', self::CAP, 'bmagniv-wolt', array( __CLASS__, 'render' ) );
	}

	private static function back( $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => 'bmagniv-wolt' ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function action_connect() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_connect' );
		if ( BMagniv_Wolt_Config::missing() ) {
			self::back( array( 'wolt_msg' => 'missing_config' ) );
		}
		// Wolt domain is external: use wp_redirect, not wp_safe_redirect.
		wp_redirect( BMagniv_Wolt_OAuth::build_activation_link() );
		exit;
	}

	public static function action_refresh() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_refresh' );
		$venue = isset( $_POST['venue'] ) ? sanitize_text_field( wp_unslash( $_POST['venue'] ) ) : '';
		$r     = BMagniv_Wolt_OAuth::refresh_venue( $venue, true );
		self::back( array( 'wolt_msg' => 'refreshed' === $r ? 'refreshed' : 'refresh_other' ) );
	}

	public static function action_test() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_test' );
		$venue = isset( $_POST['venue'] ) ? sanitize_text_field( wp_unslash( $_POST['venue'] ) ) : '';
		$r     = BMagniv_Wolt_OAuth::api_get( $venue, '/venues/' . rawurlencode( $venue ) . '/status' );
		set_transient( 'bmagniv_wolt_test_' . get_current_user_id(), $r, 300 );
		BMagniv_Wolt_Log::info( 'בדיקת חיבור', array( 'venue' => $venue, 'http' => $r['http'] ) );
		self::back( array( 'wolt_test' => 1 ) );
	}

	private static function status_label( $s ) {
		$map = array(
			'active'          => 'פעיל',
			'refresh_failed'  => 'חידוש נכשל (ינסה שוב)',
			'needs_reconnect' => 'צריך לחבר מחדש',
			'replaced'        => 'הוחלף',
		);
		return isset( $map[ $s ] ) ? $map[ $s ] : $s;
	}

	private static function local_time( $utc ) {
		return $utc ? get_date_from_gmt( $utc, 'd/m/Y H:i' ) : '-';
	}

	public static function action_save_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_save_settings' );

		$log_to_file = isset( $_POST['bmagniv_wolt_log_to_file'] ) ? 1 : 0;
		update_option( 'bmagniv_wolt_log_to_file', $log_to_file );

		$debug_logging = isset( $_POST['bmagniv_wolt_debug'] ) ? 1 : 0;
		update_option( 'bmagniv_wolt_debug', $debug_logging );

		$markup = isset( $_POST['bmagniv_wolt_price_markup'] ) ? max( 0, (int) $_POST['bmagniv_wolt_price_markup'] ) : 30;
		update_option( 'bmagniv_wolt_price_markup', $markup );

		$orders_production = isset( $_POST['bmagniv_wolt_production_mode_orders'] ) ? 1 : 0;
		update_option( 'bmagniv_wolt_production_mode_orders', $orders_production );

		$sync_production = isset( $_POST['bmagniv_wolt_production_mode_sync'] ) ? 1 : 0;
		update_option( 'bmagniv_wolt_production_mode_sync', $sync_production );

		$test_product_ids = isset( $_POST['bmagniv_wolt_test_product_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['bmagniv_wolt_test_product_ids'] ) ) : '';
		update_option( 'bmagniv_wolt_test_product_ids', $test_product_ids );

		// Secrets (shop_id, client_id, client_secret, enc_key, webhook_secret) are ONLY from wp-config.php constants.
		// Do NOT save from POST - they are read-only in admin UI.
		// This prevents accidental overwrite and ensures production uses only constants.

		BMagniv_Wolt_Log::info( 'הגדרות נשמרו', array( 
			'log_to_file' => $log_to_file, 
			'debug_logging' => $debug_logging, 
			'price_markup' => $markup, 
			'orders_production' => $orders_production, 
			'sync_production' => $sync_production, 
			'test_product_ids' => $test_product_ids 
		) );
		self::back( array( 'wolt_msg' => 'settings_saved' ) );
	}

	/**
	 * Admin action: clear the log table + delete the log file (fresh test start).
	 */
	public static function action_clear_log() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_clear_log' );

		try {
			global $wpdb;
			$table = $wpdb->prefix . 'bmagniv_wolt_log';
			$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB

			$log_file = BMagniv_Wolt_Config::log_file_path();
			if ( file_exists( $log_file ) ) {
				@unlink( $log_file );
			}

			// Make sure the (re)created file is protected.
			BMagniv_Wolt_Config::protect_log_file();

			BMagniv_Wolt_Log::info( 'היומן נוקה על ידי מנהל - התחלה נקייה' );

			self::back( array( 'wolt_msg' => 'log_cleared' ) );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'action_clear_log' ) );
			self::back( array( 'wolt_msg' => 'test_failed' ) );
		}
		exit;
	}

	public static function action_run_test() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_run_test' );

		$test_type = isset( $_POST['test_type'] ) ? sanitize_text_field( wp_unslash( $_POST['test_type'] ) ) : '';
		$venue_id  = isset( $_POST['venue'] ) ? sanitize_text_field( wp_unslash( $_POST['venue'] ) ) : '';

		try {
			$result = self::run_test( $test_type, $venue_id );
			if ( $result['ok'] ) {
				BMagniv_Wolt_Log::info( 'בדיקה ידנית עברה', array( 'test' => $test_type, 'venue' => $venue_id ) );
				self::back( array( 'wolt_msg' => 'test_ok', 'test_result' => $result['message'] ) );
			} else {
				BMagniv_Wolt_Log::error( 'בדיקה ידנית נכשלה', array( 'test' => $test_type, 'venue' => $venue_id, 'error' => $result['message'] ) );
				self::back( array( 'wolt_msg' => 'test_failed', 'test_result' => $result['message'] ) );
			}
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'test' => $test_type, 'venue' => $venue_id ) );
			self::back( array( 'wolt_msg' => 'test_failed', 'test_result' => $e->getMessage() ) );
		}
	}

	private static function run_test( $type, $venue_id ) {
		switch ( $type ) {
			case 'connection':
				if ( ! $venue_id ) {
					return array( 'ok' => false, 'message' => 'יש לבחור חנות' );
				}
				$r = BMagniv_Wolt_OAuth::api_get( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/status' );
				return array( 'ok' => $r['ok'], 'message' => $r['ok'] ? 'חיבור תקין (HTTP ' . $r['http'] . ')' : 'חיבור נכשל: ' . $r['body'] );

			case 'menu_fetch':
				if ( ! $venue_id ) {
					return array( 'ok' => false, 'message' => 'יש לבחור חנות' );
				}
				$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
				if ( ! $token ) {
					return array( 'ok' => false, 'message' => 'אין טוקן פעיל' );
				}
				$r = wp_remote_get(
					BMagniv_Wolt_Config::host( 'api' ) . '/v2/venues/' . rawurlencode( $venue_id ) . '/menu',
					array( 'timeout' => 30, 'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ) )
				);
				if ( is_wp_error( $r ) ) {
					return array( 'ok' => false, 'message' => $r->get_error_message() );
				}
				$code = (int) wp_remote_retrieve_response_code( $r );
				return array( 'ok' => $code >= 200 && $code < 300, 'message' => 'HTTP ' . $code );

			case 'check_item_price':
				if ( ! $venue_id ) {
					return array( 'ok' => false, 'message' => 'יש לבחור חנות' );
				}
				$external_id = isset( $_POST['item_external_id'] ) ? sanitize_text_field( wp_unslash( $_POST['item_external_id'] ) ) : '';
				if ( ! $external_id ) {
					return array( 'ok' => false, 'message' => 'יש להזין מזהה מוצר (external_id / SKU)' );
				}
				return BMagniv_Wolt_Menu::fetch_venue_item( $venue_id, $external_id );

			case 'price_calc':
				$wc_price = 100; // test price
				$wolt_price = BMagniv_Wolt_Helpers::calculate_wolt_price( $wc_price );
				// With 30% markup: 100 * 1.3 = 130, rounded up to .90 = 130.90
				$expected = 130.90;
				$ok = abs( $wolt_price - $expected ) < 0.01;
				return array( 'ok' => $ok, 'message' => "מחיר ווקומרס: {$wc_price}, מחיר וולט מחושב: {$wolt_price}, צפוי (עם עיגול ל-.90): {$expected}" );

			case 'test_credentials':
				$client_id = BMagniv_Wolt_Config::client_id();
				$client_secret = BMagniv_Wolt_Config::client_secret();
				$shop_id = BMagniv_Wolt_Config::shop_id();
				$env = BMagniv_Wolt_Config::env();

				if ( ! $client_id || ! $client_secret ) {
					return array( 'ok' => false, 'message' => 'חסרים Client ID או Client Secret בהגדרות' );
				}

				// For SSIO flow, we can't test credentials directly with client_credentials grant.
				// Instead, build the activation link that the user must click to authorize.
				$activation_link = BMagniv_Wolt_OAuth::build_activation_link();
				$token_url = BMagniv_Wolt_Config::host( 'token' );
				$redirect_url = BMagniv_Wolt_Config::redirect_url();

				$details = array(
					'env'              => $env,
					'shop_id'          => $shop_id ?: 'NOT SET (using local_venue_ref: ' . BMagniv_Wolt_Config::local_venue_ref() . ')',
					'client_id'        => $client_id ? substr( $client_id, 0, 8 ) . '...' : 'MISSING',
					'has_client_secret'=> $client_secret ? 'YES' : 'NO',
					'token_endpoint'   => $token_url,
					'redirect_url'     => $redirect_url,
					'integrate_url'    => BMagniv_Wolt_Config::host( 'integrate' ),
					'activation_link'  => $activation_link,
					'expected_flow'    => '1) Click activation link → 2) Log in to Wolt → 3) Select venue → 4) Wolt redirects to callback with code → 5) POST to token endpoint with grant_type=authorization_code + code + redirect_uri → 6) Receive access_token + refresh_token',
					'token_request_example' => array(
						'url'    => $token_url,
						'method' => 'POST',
						'headers' => array(
							'Authorization' => 'Basic base64(client_id:client_secret)',
							'Content-Type'  => 'application/x-www-form-urlencoded',
						),
						'body' => array(
							'grant_type'    => 'authorization_code',
							'code'          => '(received from callback)',
							'redirect_uri'  => $redirect_url,
						),
					),
				);

				BMagniv_Wolt_Log::info( 'בדיקת אישורים - פרטים מלאים', $details );

				return array(
					'ok'      => true,
					'message' => 'אישורים מוגדרים. ראה יומן לפרטים מלאים (כולל endpoint, בקשה לדוגמה, וקישור הפעלה).' . "\n\n" .
					             'קישור הפעלה: ' . $activation_link . "\n\n" .
					             'Endpoint טוקן: ' . $token_url . "\n\n" .
					             'התהליך (SSIO): 1) לחץ על הקישור → 2) התחבר לוולט ובחר את החנות → 3) תקבל קוד אישור → 4) המערכת תמיר אותו לטוקנים אוטומטית.'
				);

			case 'log_file':
				$enabled = BMagniv_Wolt_Config::log_to_file_enabled();
				$path = BMagniv_Wolt_Config::log_file_path();
				BMagniv_Wolt_Log::info( 'בדיקת כתיבה לקובץ לוג', array( 'test' => true ) );
				$exists = file_exists( $path );
				return array( 'ok' => $enabled, 'message' => "כתיבה לקובץ: " . ( $enabled ? 'מופעל' : 'כבוי' ) . ", קובץ קיים: " . ( $exists ? 'כן' : 'לא' ) . ", נתיב: {$path}" );

			case 'export_file':
				$product_ids = BMagniv_Wolt_Config::test_product_ids();
				if ( empty( $product_ids ) ) {
					return array( 'ok' => false, 'message' => 'אין מזהי מוצרים לבדיקה מוגדרים בהגדרות' );
				}
				$template_path = BMagniv_Wolt_Config::import_template_path();
				if ( ! file_exists( $template_path ) ) {
					return array( 'ok' => false, 'message' => 'תבנית ייבוא לא נמצאה: ' . $template_path );
				}
				// Use new export method with XLSX/CSV fallback
				$export_file = BMagniv_Wolt_Export::create_export_file( 'xlsx' );
				if ( $export_file && file_exists( $export_file ) ) {
					$filename = basename( $export_file );
					// Clean up test file
					@unlink( $export_file );
					return array( 'ok' => true, 'message' => "קובץ ייצוא נוצר בהצלחה: {$filename} (נמחק לאחר הבדיקה). מוצרים: " . count( $product_ids ) );
				}
				return array( 'ok' => false, 'message' => 'יצירת קובץ ייצוא נכשלה. בדוק את היומן.' );

			default:
				return array( 'ok' => false, 'message' => 'סוג בדיקה לא ידוע' );
		}
	}

	public static function action_sync_menu() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_sync_menu' );

		$venue_id = isset( $_POST['venue'] ) ? sanitize_text_field( wp_unslash( $_POST['venue'] ) ) : '';
		$type     = isset( $_POST['sync_type'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_type'] ) ) : 'full';

		try {
			$ok = false;
			if ( 'full' === $type && $venue_id ) {
				$ok = BMagniv_Wolt_Menu::push_full_menu( $venue_id );
			} elseif ( 'batch' === $type && $venue_id ) {
				$queue = get_option( 'bmagniv_wolt_sync_queue', array() );
				BMagniv_Wolt_Menu::sync_products_to_venue( $venue_id, $queue );
				$ok = true;
			}

			$msg = $ok ? 'menu_sync_ok' : 'menu_sync_failed';
			self::back( array( 'wolt_msg' => $msg ) );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'action_sync_menu' ) );
			self::back( array( 'wolt_msg' => 'menu_sync_failed' ) );
		}
	}

	public static function action_create_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_create_export' );

		$format = isset( $_POST['export_format'] ) ? sanitize_text_field( wp_unslash( $_POST['export_format'] ) ) : 'xlsx';
		$format = in_array( $format, array( 'xlsx', 'csv' ) ) ? $format : 'xlsx';

		try {
			$export_file = BMagniv_Wolt_Export::create_export_file( $format );
			if ( $export_file && file_exists( $export_file ) ) {
				$filename = basename( $export_file );
				BMagniv_Wolt_Log::info( 'קובץ ייצוא נוצר', array( 'file' => $filename, 'format' => $format ) );
				self::back( array( 'wolt_msg' => 'export_created', 'export_file' => $filename ) );
			} else {
				BMagniv_Wolt_Log::error( 'יצירת קובץ ייצוא נכשלה - קובץ לא נוצר', array( 'format' => $format ) );
				self::back( array( 'wolt_msg' => 'export_failed' ) );
			}
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'action_create_export', 'format' => $format ) );
			self::back( array( 'wolt_msg' => 'export_failed' ) );
		}
	}

	public static function action_download_export() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_download_export' );

		$filename = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( $_GET['file'] ) ) : '';
		if ( empty( $filename ) ) {
			wp_die( 'קובץ לא נמצא' );
		}

		// Security: prevent path traversal
		$filename = basename( $filename );
		// Validate filename pattern: bmagniv-wolt-export-YYYYMMDD-HHMMSS.csv|xlsx
		if ( ! preg_match( '/^bmagniv-wolt-export-\d{8}-\d{6}\.(csv|xlsx)$/', $filename ) ) {
			wp_die( 'שם קובץ לא תקין' );
		}

		$filepath = WP_CONTENT_DIR . '/' . $filename;
		if ( ! file_exists( $filepath ) ) {
			wp_die( 'קובץ לא נמצא' );
		}

		// Send file for download
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $filepath ) );
		readfile( $filepath );

		// Delete file after download
		@unlink( $filepath );
		BMagniv_Wolt_Log::info( 'קובץ ייצוא הורד ונמחק', array( 'file' => $filename ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$missing = BMagniv_Wolt_Config::missing();
		$venues  = BMagniv_Wolt_Store::venues();
		$env     = BMagniv_Wolt_Config::env();
		echo '<div class="wrap" dir="rtl"><h1>חיבור וולט</h1>';

		if ( isset( $_GET['wolt_msg'] ) ) {
			$k = sanitize_key( wp_unslash( $_GET['wolt_msg'] ) );
			if ( isset( self::MESSAGES[ $k ] ) ) {
				printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( self::MESSAGES[ $k ][0] ), esc_html( self::MESSAGES[ $k ][1] ) );
			}
		}
		if ( isset( $_GET['wolt_test'] ) ) {
			$t = get_transient( 'bmagniv_wolt_test_' . get_current_user_id() );
			if ( $t ) {
				printf(
					'<div class="notice notice-%s"><p><strong>בדיקת חיבור: %s</strong> (HTTP %d)</p><pre style="white-space:pre-wrap;direction:ltr;text-align:left">%s</pre></div>',
					$t['ok'] ? 'success' : 'error',
					$t['ok'] ? 'עובד' : 'נכשל',
					(int) $t['http'],
					esc_html( $t['body'] )
				);
			}
		}

		echo '<h2>הגדרות</h2><table class="widefat striped" style="max-width:900px"><tbody>';
		printf( '<tr><td>סביבה</td><td><strong>%s</strong></td></tr>', 'production' === $env ? 'אמיתית (production)' : 'פיתוח (development)' );
		printf( '<tr><td>הגדרות בשרת</td><td>%s</td></tr>', $missing ? '<span style="color:#b32d2e">חסר: ' . esc_html( implode( ', ', $missing ) ) . '</span>' : '<span style="color:#008a20">הכל מוגדר</span>' );
		printf( '<tr><td>כתובת חזרה</td><td dir="ltr" style="text-align:left"><code>%s</code></td></tr>', esc_html( BMagniv_Wolt_Config::redirect_url() ) );
		printf( '<tr><td>כתובת התראות</td><td dir="ltr" style="text-align:left"><code>%s</code></td></tr>', esc_html( BMagniv_Wolt_Config::webhook_url() ) );
		$lc = get_option( 'bmagniv_wolt_last_cron' );
		printf( '<tr><td>בדיקה אוטומטית אחרונה</td><td>%s</td></tr>', $lc ? esc_html( wp_date( 'd/m/Y H:i', $lc ) ) : 'עוד לא רצה' );
		echo '</tbody></table>';

		// Settings form
		echo '<h2>הגדרות מתקדמות</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bmagniv_wolt_save_settings' );
		echo '<input type="hidden" name="action" value="bmagniv_wolt_save_settings">';
		echo '<table class="form-table" style="max-width:900px"><tbody>';
		$log_enabled = get_option( 'bmagniv_wolt_log_to_file', false );
		printf(
			'<tr><th scope="row">כתיבה לקובץ לוג</th><td><label><input type="checkbox" name="bmagniv_wolt_log_to_file" value="1" %s> הפעל כתיבה לקובץ (%s)</label><p class="description">כאשר מופעל, כל לוג ייכתב גם לקובץ %s</p></td></tr>',
			checked( $log_enabled, true, false ),
			esc_html( BMagniv_Wolt_Config::log_file_path() ),
			esc_html( BMagniv_Wolt_Config::log_file_path() )
		);
		$debug_enabled = BMagniv_Wolt_Config::debug_enabled();
		printf(
			'<tr><th scope="row">לוג דיבוג - סנכרון מוצרים</th><td><label><input type="checkbox" name="bmagniv_wolt_debug" value="1" %s> הפעל לוג דיבוג</label><p class="description">מופעל כברירת מחדל. רושם בלוג כל עדכון מחיר/כמות של מוצר, אם הוא נכנס לתור הסנכרון לוולט ולמה (כולל מוצרים שדולגים כי לא מפורסמים)</p></td></tr>',
			checked( $debug_enabled, true, false )
		);
		$markup = get_option( 'bmagniv_wolt_price_markup', 30 );
		printf(
			'<tr><th scope="row">תוספת מחיר לוולט (%%%%)</th><td><input type="number" name="bmagniv_wolt_price_markup" value="%d" min="0" max="200" step="1" style="width:80px"> אחוז תוספת על מחיר ווקומרס (ברירת מחדל: 30%%)</td></tr>',
			esc_attr( $markup )
		);
		$orders_production = get_option( 'bmagniv_wolt_production_mode_orders', false );
		$sync_production = get_option( 'bmagniv_wolt_production_mode_sync', false );
		printf(
			'<tr><th scope="row">מצב ייצור - הזמנות</th><td><label><input type="checkbox" name="bmagniv_wolt_production_mode_orders" value="1" %s> הפעל מצב ייצור להזמנות (קבל הזמנות מוולט)</label><p class="description">כאשר כבוי: רק רושם התראות. <strong>הפעל רק כשמוכן לקבל הזמנות אמיתיות.</strong></p></td></tr>',
			checked( $orders_production, true, false )
		);
		printf(
			'<tr><th scope="row">מצב ייצור - סנכרון מוצרים</th><td><label><input type="checkbox" name="bmagniv_wolt_production_mode_sync" value="1" %s> הפעל מצב ייצור לסנכרון (שלח מחיר/מלאי לוולט)</label><p class="description">כאשר כבוי: רק רושם מה היה נשלח. <strong>הפעל רק כשמוכן לסנכרן מוצרים אמיתיים.</strong></p></td></tr>',
			checked( $sync_production, true, false )
		);

		// Wolt API Credentials - show status instead of values
		$shop_id_configured = BMagniv_Wolt_Config::is_shop_id_configured();
		$shop_id_display = $shop_id_configured ? 'מוגדר' : 'חסר';
		printf(
			'<tr><th scope="row">Shop ID</th><td><strong>%s</strong>%s<p class="description">מזהה החנות בוולט. %s</p></td></tr>',
			esc_html( $shop_id_display ),
			$shop_id_configured ? '' : ' <span style="color:#d63638">(לא מוגדר)</span>',
			$shop_id_configured ? 'מוגדר ב-wp-config או בהגדרות' : 'נדרש הגדרה ב-wp-config (BMAGNIV_WOLT_SHOP_ID) או במסד הנתונים'
		);

		$client_id_configured = BMagniv_Wolt_Config::is_client_id_configured();
		$client_id_display = $client_id_configured ? 'מוגדר' : 'חסר';
		printf(
			'<tr><th scope="row">Client ID</th><td><strong>%s</strong>%s<p class="description">מזהה לקוח של וולט. %s</p></td></tr>',
			esc_html( $client_id_display ),
			$client_id_configured ? '' : ' <span style="color:#d63638">(לא מוגדר)</span>',
			$client_id_configured ? 'מוגדר ב-wp-config (BMAGNIV_WOLT_CLIENT_ID) או בהגדרות' : 'נדרש הגדרה'
		);

		$client_secret_configured = BMagniv_Wolt_Config::is_client_secret_configured();
		$client_secret_display = $client_secret_configured ? 'מוגדר' : 'חסר';
		printf(
			'<tr><th scope="row">Client Secret</th><td><strong>%s</strong>%s<p class="description">סוד לקוח של וולט. %s</p></td></tr>',
			esc_html( $client_secret_display ),
			$client_secret_configured ? '' : ' <span style="color:#d63638">(לא מוגדר)</span>',
			$client_secret_configured ? 'מוגדר' : 'נדרש הגדרה'
		);

		$enc_key_configured = BMagniv_Wolt_Config::is_enc_key_configured();
		$enc_key_display = $enc_key_configured ? 'מוגדר' : 'חסר';
		printf(
			'<tr><th scope="row">Encryption Key</th><td><strong>%s</strong>%s<p class="description">מפתח הצפנה לטוקנים. %s</p></td></tr>',
			esc_html( $enc_key_display ),
			$enc_key_configured ? '' : ' <span style="color:#d63638">(לא מוגדר)</span>',
			$enc_key_configured ? 'מוגדר' : 'נדרש הגדרה'
		);

		$webhook_secret_configured = BMagniv_Wolt_Config::is_webhook_secret_configured();
		$webhook_secret_display = $webhook_secret_configured ? 'מוגדר' : 'חסר';
		printf(
			'<tr><th scope="row">Webhook Secret</th><td><strong>%s</strong>%s<p class="description">סוד וובהוק. %s</p></td></tr>',
			esc_html( $webhook_secret_display ),
			$webhook_secret_configured ? '' : ' <span style="color:#d63638">(לא מוגדר)</span>',
			$webhook_secret_configured ? 'מוגדר' : 'נדרש הגדרה'
		);

		$test_product_ids = get_option( 'bmagniv_wolt_test_product_ids', '' );
		printf(
			'<tr><th scope="row">מזהי מוצרים לבדיקה</th><td><textarea name="bmagniv_wolt_test_product_ids" rows="3" style="width:400px" placeholder="123, 456, 789">%s</textarea><p class="description">מזהי מוצרים של ווקומרס מופרדים בפסיקים. ישמשו לבדיקות API ויצירת קובץ ייצוא.</p></td></tr>',
			esc_textarea( $test_product_ids )
		);
		echo '</tbody></table>';
		echo '<p><button class="button button-primary" type="submit">שמור הגדרות</button></p>';
		echo '</form>';

		// Export section
		echo '<h2>יצוא קובץ אקסל/CSV לוולט</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:16px">';
		wp_nonce_field( 'bmagniv_wolt_create_export' );
		echo '<input type="hidden" name="action" value="bmagniv_wolt_create_export">';
		echo '<table class="form-table" style="max-width:900px"><tbody>';
		$has_phpspreadsheet = class_exists( 'PhpOffice\PhpSpreadsheet\IOFactory' );
		if ( $has_phpspreadsheet ) {
			echo '<tr><th scope="row">פורמט ייצוא</th><td><select name="export_format" style="width:300px">';
			echo '<option value="xlsx">XLSX (דורש PhpSpreadsheet - מותקן)</option>';
			echo '<option value="csv">CSV (עובד תמיד, נפתח באקסל)</option>';
			echo '</select><p class="description">XLSX שומר עיצוב תבנית. CSV עובד ללא תלויות ונפתח באקסל.</p></td></tr>';
		} else {
			echo '<input type="hidden" name="export_format" value="csv">';
			echo '<tr><th scope="row">פורמט ייצוא</th><td><strong>CSV בלבד</strong><p class="description">PhpSpreadsheet לא מותקן. ייווצר קובץ CSV (נפתח באקסל, ניתן לשמור כ-XLSX). להתקנה: <code>composer require phpoffice/phpspreadsheet</code></p></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">יוצר קובץ לייבוא מוצרים לוולט על בסיס התבנית ומזהי המוצרים לבדיקה שהוגדרו לעיל.</p>';
		echo '<p><button class="button button-secondary" type="submit">צור קובץ ייבוא</button></p>';
		echo '</form>';

		if ( isset( $_GET['export_file'] ) ) {
			$export_file = sanitize_text_field( wp_unslash( $_GET['export_file'] ) );
			$download_url = wp_nonce_url( add_query_arg( array( 'action' => 'bmagniv_wolt_download_export', 'file' => $export_file ), admin_url( 'admin-post.php' ) ), 'bmagniv_wolt_download_export' );
			$ext = pathinfo( $export_file, PATHINFO_EXTENSION );
			echo '<div class="notice notice-success"><p><strong>קובץ הייצוא מוכן:</strong> <a href="' . esc_url( $download_url ) . '" class="button button-primary">הורד קובץ ' . strtoupper( $ext ) . '</a> (הקובץ יימחק לאחר ההורדה)</p></div>';
		}

		echo '<h2>בדיקות</h2>';

		// Show current test product IDs
		$test_product_ids = BMagniv_Wolt_Config::test_product_ids();
		if ( $test_product_ids ) {
			echo '<p class="description"><strong>מזהי מוצרים לבדיקה מוגדרים:</strong> ' . esc_html( implode( ', ', $test_product_ids ) ) . '</p>';
		} else {
			echo '<p class="description" style="color:#b32d2e"><strong>אזהרה:</strong> אין מזהי מוצרים לבדיקה מוגדרים. הגדיר אותם ב"הגדרות מתקדמות" למעלה.</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:16px">';
		wp_nonce_field( 'bmagniv_wolt_run_test' );
		echo '<input type="hidden" name="action" value="bmagniv_wolt_run_test">';
		echo '<table class="form-table" style="max-width:900px"><tbody>';
		echo '<tr><th scope="row">סוג בדיקה</th><td><select name="test_type" style="width:300px">';
		echo '<option value="connection">בדיקת חיבור לוולט</option>';
		echo '<option value="menu_fetch">קריאת תפריט מוולט</option>';
		echo '<option value="check_item_price">בדיקת מחיר מוצר בוולט (לפי SKU/מזהה)</option>';
		echo '<option value="price_calc">בדיקת חישוב מחיר (+30%%)</option>';
		echo '<option value="log_file">בדיקת כתיבה לקובץ לוג</option>';
		echo '<option value="export_file">בדיקת יצירת קובץ ייצוא XLSX</option>';
		echo '<option value="test_credentials">בדיקת אישורים (Client ID/Secret)</option>';
		echo '</select></td></tr>';
		echo '<tr><th scope="row">חנות (לבדיקות שדורשות)</th><td><select name="venue" style="width:300px">';
		echo '<option value="">-- בחר חנות --</option>';
		foreach ( $venues as $v ) {
			if ( 'replaced' !== $v->status ) {
				printf( '<option value="%s">%s (%s)</option>', esc_attr( $v->wolt_venue_id ), esc_html( $v->wolt_venue_id ), esc_html( $v->env ) );
			}
		}
		echo '</select><p class="description">נדרש עבור: בדיקת חיבור, קריאת תפריט, בדיקת מחיר מוצר. <strong>לא נדרש עבור: בדיקת אישורים.</strong></p></td></tr>';
		echo '<tr><th scope="row">מזהה מוצר (external_id / SKU)</th><td><input type="text" name="item_external_id" dir="ltr" style="width:300px" placeholder="לדוגמה: 1228322863052"><p class="description">נדרש עבור: בדיקת מחיר מוצר בוולט. מזהה זהה ל-external_id שנשלח ב-PATCH (בדרך כלל ה-SKU של המוצר).</p></td></tr>';
		echo '</tbody></table>';
		echo '<p><button class="button button-secondary" type="submit">הרץ בדיקה</button></p>';
		echo '</form>';

		if ( isset( $_GET['test_result'] ) ) {
			$result = sanitize_textarea_field( wp_unslash( $_GET['test_result'] ) );
			echo '<div class="notice notice-info"><p><strong>תוצאת בדיקה:</strong></p><pre style="white-space:pre-wrap;direction:ltr;text-align:left">' . esc_html( $result ) . '</pre></div>';
		}

		echo '<h2>חנויות מחוברות</h2>';
		if ( ! $venues ) {
			echo '<p>עדיין אין חנות מחוברת.</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>מזהה בוולט</th><th>סביבה</th><th>מצב</th><th>חובר</th><th>חודש לאחרונה</th><th>שגיאה אחרונה</th><th></th></tr></thead><tbody>';
			foreach ( $venues as $v ) {
				echo '<tr>';
				printf( '<td dir="ltr"><code>%s</code></td>', esc_html( $v->wolt_venue_id ) );
				printf( '<td>%s</td>', esc_html( $v->env ) );
				printf( '<td>%s</td>', esc_html( self::status_label( $v->status ) ) );
				printf( '<td>%s</td>', esc_html( self::local_time( $v->connected_at ) ) );
				printf( '<td>%s</td>', esc_html( self::local_time( $v->refreshed_at ) ) );
				printf( '<td>%s</td>', esc_html( (string) $v->last_error ) );
				echo '<td>';
				if ( 'replaced' !== $v->status ) {
					self::button( 'bmagniv_wolt_test', 'בדוק חיבור', $v->wolt_venue_id );
					self::button( 'bmagniv_wolt_refresh', 'חדש מפתחות עכשיו', $v->wolt_venue_id );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<p style="margin-top:16px">';
		$label = $venues ? 'חבר מחדש לוולט' : 'חבר לוולט';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		wp_nonce_field( 'bmagniv_wolt_connect' );
		echo '<input type="hidden" name="action" value="bmagniv_wolt_connect">';
		printf( '<button class="button button-primary" %s>%s</button>', $missing ? 'disabled' : '', esc_html( $label ) );
		echo '</form>';
		echo ' <span class="description">תועבר לוולט, תבחר את החנות "בי מגניב" ותאשר. בסוף תחזור לדף הזה.</span></p>';

		// Menu sync section
		if ( $venues ) {
			echo '<h2>סנכרון תפריט</h2>';
			echo '<p class="description">וולט מקימים את הפריטים בממשק שלהם. התוסף רק מעדכן מחיר, זמינות ומלאי דרך PATCH (אין דחיפת תפריט מלא).</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:16px">';
			wp_nonce_field( 'bmagniv_wolt_sync_menu' );
			echo '<input type="hidden" name="action" value="bmagniv_wolt_sync_menu">';
			echo '<input type="hidden" name="sync_type" value="batch">';
			echo '<table class="form-table" style="max-width:900px"><tbody>';
			echo '<tr><th scope="row">חנות</th><td><select name="venue" style="width:300px">';
			foreach ( $venues as $v ) {
				if ( 'replaced' !== $v->status ) {
					printf( '<option value="%s">%s (%s)</option>', esc_attr( $v->wolt_venue_id ), esc_html( $v->wolt_venue_id ), esc_html( $v->env ) );
				}
			}
			echo '</select><p class="description">בחר את החנות לסנכרון</p></td></tr>';
			echo '</tbody></table>';
			echo '<p><button class="button button-secondary" type="submit">סנכרן עכשיו (PATCH מחיר/מלאי)</button></p>';
			echo '</form>';

			// Queue status
			$queue = get_option( 'bmagniv_wolt_sync_queue', array() );
			if ( $queue ) {
				echo '<p><strong>מוצרים בתור לעדכון:</strong> ' . count( $queue ) . ' (יעובדו אוטומטית כל 10 דקות)</p>';
			}
		}

		echo '<h2>התראות אחרונות מוולט</h2>';
		$inbox = BMagniv_Wolt_Store::inbox_recent( 20 );
		if ( ! $inbox ) {
			echo '<p>עדיין לא התקבלו התראות.</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>התקבל</th><th>סוג</th><th>סטטוס</th><th>מזהה הזמנה</th><th>טופל</th></tr></thead><tbody>';
			foreach ( $inbox as $n ) {
				printf(
					'<tr><td>%s</td><td dir="ltr">%s</td><td>%s</td><td dir="ltr"><code>%s</code></td><td>%s</td></tr>',
					esc_html( self::local_time( $n->received_at ) ),
					esc_html( $n->type ),
					esc_html( (string) $n->order_status ),
					esc_html( (string) $n->wolt_order_id ),
					$n->processed_at ? 'כן' : 'עדיין לא (שלב 2)'
				);
			}
			echo '</tbody></table>';
		}

		echo '<h2>יומן</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:8px">';
		wp_nonce_field( 'bmagniv_wolt_clear_log' );
		echo '<input type="hidden" name="action" value="bmagniv_wolt_clear_log">';
		echo '<button class="button button-secondary" type="submit" onclick="return confirm(\'לנקות את היומן? כל הרשומות וקובץ הלוג יימחקו.\')">נקה יומן</button>';
		echo '<span class="description" style="margin-inline-start:8px">קובץ לוג: <code dir="ltr">' . esc_html( BMagniv_Wolt_Config::log_file_path() ) . '</code>' . ( strpos( BMagniv_Wolt_Config::log_file_path(), WP_CONTENT_DIR ) === 0 ? ' (מוגן מגישה מהאתר ע"י .htaccess)' : ' (מחוץ לתיקיית האתר - לא נגיש מהאינטרנט)' ) . '</span>';
		echo '</form>';
		$log = BMagniv_Wolt_Log::recent( 50 );
		if ( ! $log ) {
			echo '<p>ריק.</p>';
		} else {
			// Scroll wrapper + fixed layout so long JSON contexts never push the
			// table under the fixed admin sidebar.
			// Long contexts are TRUNCATED in the display - the full data is always
			// in the log table/file itself.
			echo '<div style="max-width:100%;overflow-x:auto">';
			echo '<table class="widefat striped" style="width:100%;max-width:1200px;table-layout:fixed"><tbody>';
			foreach ( $log as $l ) {
				$level_label = 'error' === $l->level
					? '<span style="color:#b32d2e">שגיאה</span>'
					: ( 'warning' === $l->level
						? '<span style="color:#996800">אזהרה</span>'
						: ( 'debug' === $l->level ? '<span style="color:#2271b1">דיבוג</span>' : 'מידע' ) );

				$context = (string) $l->context;
				if ( strlen( $context ) > 300 ) {
					$context = substr( $context, 0, 300 ) . ' … (הנתונים המלאים בקובץ הלוג)';
				}

				printf(
					'<tr><td style="white-space:nowrap;width:130px">%s</td><td style="width:70px">%s</td><td style="word-break:break-word">%s</td><td dir="ltr" style="text-align:left;font-size:11px;word-break:break-all;white-space:normal;width:50%%">%s</td></tr>',
					esc_html( self::local_time( $l->created_at ) ),
					$level_label,
					esc_html( $l->message ),
					esc_html( $context )
				);
			}
			echo '</tbody></table>';
			echo '</div>';
		}
		echo '</div>';
	}

	private static function button( $action, $label, $venue ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;margin-left:4px">';
		wp_nonce_field( $action );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="venue" value="%s">', esc_attr( $action ), esc_attr( $venue ) );
		printf( '<button class="button button-small">%s</button></form>', esc_html( $label ) );
	}

	// ------------------------------------------------------------------
	// Wolt order badge (Super-Pharm style, based on _wolt_order_id meta)
	// ------------------------------------------------------------------

	/**
	 * Check if an order is a Wolt order (has _wolt_order_id meta).
	 */
	public static function bm_wolt_is( $order ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}
		return $order && $order->get_meta( '_wolt_order_id', true ) !== '';
	}

	/**
	 * Generate the Wolt badge HTML for an order.
	 */
	public static function bm_wolt_badge( $order = null ) {
		$st    = $order ? $order->get_status() : '';
		$ic    = '';
		$cls   = '';

		if ( $st === 'completed' ) {
			$ic = '<i class="bm-wolt-ic ok" title="הושלם">✓</i>';
			$cls = ' done';
		} elseif ( in_array( $st, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$ic = '<i class="bm-wolt-ic x" title="בוטל">✕</i>';
			$cls = ' off';
		} elseif ( $order ) {
			$ic = '<i class="bm-wolt-ic wait" title="פתוחה">•</i>';
		}

		$warn = '';
		if ( $order && (float) $order->get_total() == 0.0 && count( $order->get_items() ) > 0 ) {
			$warn = '<span class="bm-wolt-warn" title="סכום ההזמנה 0, אבל יש בה מוצרים">⚠️ סכום 0</span>';
		}

		return '<span class="bm-wolt-badge' . $cls . '">' . $ic . 'וולט</span>' . $warn;
	}

	/**
	 * Orders list column (legacy WP list table).
	 */
	public static function bm_wolt_order_column( $col, $id ) {
		if ( $col !== 'order_number' ) {
			return;
		}
		$order = is_object( $id ) ? $id : wc_get_order( $id );
		if ( self::bm_wolt_is( $order ) ) {
			echo self::bm_wolt_badge( $order );
		}
	}

	/**
	 * Orders list column (HPOS).
	 */
	public static function bm_wolt_order_column_hpos( $col, $order ) {
		if ( $col !== 'order_number' ) {
			return;
		}
		if ( self::bm_wolt_is( $order ) ) {
			echo self::bm_wolt_badge( $order );
		}
	}

	/**
	 * Order edit page heading.
	 */
	public static function bm_wolt_order_details_badge( $order ) {
		if ( ! self::bm_wolt_is( $order ) ) {
			return;
		}
		echo '<p style="margin-top:12px">' . self::bm_wolt_badge( $order ) . ' מספר הזמנה בוולט: <b>' . esc_html( $order->get_meta( '_wolt_order_id', true ) ) . '</b></p>';
	}

	/**
	 * Quick filter link: all Wolt orders, any status.
	 */
	public static function bm_wolt_order_views( $views ) {
		$url = add_query_arg( array( 'post_type' => 'shop_order', 'bm_wolt' => 1 ), admin_url( 'edit.php' ) );
		$views['bm_wolt'] = '<a href="' . esc_url( $url ) . '"' . ( ! empty( $_GET['bm_wolt'] ) ? ' class="current"' : '' ) . '>🧡 כל הזמנות וולט</a>';
		return $views;
	}

	/**
	 * pre_get_posts filter for the Wolt quick filter.
	 */
	public static function bm_wolt_order_pre_get_posts( $q ) {
		if ( ! is_admin() || ! $q->is_main_query() || empty( $_GET['bm_wolt'] ) ) {
			return;
		}
		if ( $q->get( 'post_type' ) !== 'shop_order' ) {
			return;
		}
		$q->set( 'post_status', 'any' );
		$mq = (array) $q->get( 'meta_query' );
		$mq[] = array( 'key' => '_wolt_order_id', 'compare' => 'EXISTS' );
		$q->set( 'meta_query', $mq );
	}
}
