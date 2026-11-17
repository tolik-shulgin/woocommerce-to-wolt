<?php
/**
 * Configuration. All secrets come ONLY from wp-config.php constants (or env vars).
 * Nothing secret is stored in the database in plain text, in code or in git.
 *
 * Required in wp-config.php:
 *   define( 'BMAGNIV_WOLT_ENV', 'development' );          // or 'production'
 *   define( 'BMAGNIV_WOLT_CLIENT_ID', '...' );             // from Wolt
 *   define( 'BMAGNIV_WOLT_CLIENT_SECRET', '...' );         // from Wolt
 *   define( 'BMAGNIV_WOLT_WEBHOOK_SECRET', '...' );        // WE generate: wp bmagniv-wolt generate-secret
 *   define( 'BMAGNIV_WOLT_ENC_KEY', '...' );               // WE generate: wp bmagniv-wolt generate-secret
 * Optional:
 *   define( 'BMAGNIV_WOLT_ALERT_EMAIL', 'ybmagniv@...' );  // default: site admin email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Config {

	const REST_NS = 'bmagniv-wolt/v1';

	const HOSTS = array(
		'development' => array(
			'api'       => 'https://pos-integration-service.development.dev.woltapi.com',
			'token'     => 'https://integrations-authentication-service.development.dev.woltapi.com/oauth2/token',
			'integrate' => 'https://developer.development.dev.woltapi.com/integrate',
		),
		'production'  => array(
			'api'       => 'https://pos-integration-service.wolt.com',
			'token'     => 'https://integrations-authentication-service.wolt.com/oauth2/token',
			'integrate' => 'https://developer.wolt.com/integrate',
		),
	);

	private static function get( $name ) {
		if ( defined( $name ) ) {
			return (string) constant( $name );
		}
		$env = getenv( $name );
		return false === $env ? '' : (string) $env;
	}

	public static function env() {
		$env = self::get( 'BMAGNIV_WOLT_ENV' );
		return 'production' === $env ? 'production' : 'development';
	}

	public static function host( $key ) {
		return self::HOSTS[ self::env() ][ $key ];
	}

	public static function shop_id() {
		$val = self::get( 'BMAGNIV_WOLT_SHOP_ID' );
		if ( $val ) {
			return $val;
		}
		// In production, shop_id must come from constant only
		if ( 'production' === self::env() ) {
			return '';
		}
		return get_option( 'bmagniv_wolt_shop_id', '' );
	}

	public static function client_id() {
		$val = self::get( 'BMAGNIV_WOLT_CLIENT_ID' );
		if ( $val ) {
			return $val;
		}
		// In production, client_id must come from constant only
		if ( 'production' === self::env() ) {
			return '';
		}
		return get_option( 'bmagniv_wolt_client_id', '' );
	}

	public static function client_secret() {
		$val = self::get( 'BMAGNIV_WOLT_CLIENT_SECRET' );
		if ( $val ) {
			return $val;
		}
		// In production, client_secret must come from constant only
		if ( 'production' === self::env() ) {
			return '';
		}
		return get_option( 'bmagniv_wolt_client_secret', '' );
	}

	public static function alert_email() {
		$e = self::get( 'BMAGNIV_WOLT_ALERT_EMAIL' );
		return $e ? $e : get_option( 'admin_email' );
	}

	/** Exact redirect URL registered with Wolt. Must match byte for byte.
	 * Dynamically uses the current request's host so dev/production work correctly.
	 */
	public static function redirect_url() {
		$home_url = home_url( '/' );
		// Ensure HTTPS for production-like environments
		$home_url = str_replace( 'http://', 'https://', $home_url );
		return rtrim( $home_url, '/' ) . '/wp-json/' . self::REST_NS . '/callback';
	}

	public static function webhook_url() {
		$home_url = home_url( '/' );
		$home_url = str_replace( 'http://', 'https://', $home_url );
		return rtrim( $home_url, '/' ) . '/wp-json/' . self::REST_NS . '/webhook';
	}

	/** Our own reference for the store that sells on Wolt (Ramat Gan warehouse 7965). */
	public static function local_venue_ref() {
		return 'ramat-gan-7965';
	}

	/** Check if a setting exists (constant/env OR database option). */
	private static function has_setting( $constant_name, $option_name = '' ) {
		if ( '' !== self::get( $constant_name ) ) {
			return true;
		}
		if ( $option_name && '' !== get_option( $option_name, '' ) ) {
			return true;
		}
		return false;
	}

	/** List of missing settings (names only, never values). Checks constants AND database options. */
	public static function missing() {
		$missing = array();

		// Required: client_id, client_secret, webhook_secret, enc_key
		if ( ! self::has_setting( 'BMAGNIV_WOLT_CLIENT_ID', 'bmagniv_wolt_client_id' ) ) {
			$missing[] = 'Client ID (הגדר ב-wp-config או בהגדרות)';
		}
		if ( ! self::has_setting( 'BMAGNIV_WOLT_CLIENT_SECRET', 'bmagniv_wolt_client_secret' ) ) {
			$missing[] = 'Client Secret (הגדר ב-wp-config או בהגדרות)';
		}
		if ( ! self::has_setting( 'BMAGNIV_WOLT_WEBHOOK_SECRET', 'bmagniv_wolt_webhook_secret' ) ) {
			$missing[] = 'Webhook Secret (הגדר ב-wp-config)';
		}
		if ( ! self::has_setting( 'BMAGNIV_WOLT_ENC_KEY', 'bmagniv_wolt_enc_key' ) ) {
			$missing[] = 'Encryption Key (הגדר ב-wp-config או בהגדרות)';
		}

		// Validate webhook secret length
		$ws = self::webhook_secret();
		if ( $ws && strlen( $ws ) < 32 ) {
			$missing[] = 'Webhook Secret (קצר מדי, לפחות 32 תווים)';
		}

		return $missing;
	}

	/** Get webhook secret from constant only in production, or option in development. */
	public static function webhook_secret() {
		$val = self::get( 'BMAGNIV_WOLT_WEBHOOK_SECRET' );
		if ( $val ) {
			return $val;
		}
		// In production, webhook_secret must come from constant only
		if ( 'production' === self::env() ) {
			return '';
		}
		return get_option( 'bmagniv_wolt_webhook_secret', '' );
	}

	/** Get encryption key from constant only in production, or option in development. */
	public static function enc_key() {
		$val = self::get( 'BMAGNIV_WOLT_ENC_KEY' );
		if ( $val ) {
			return $val;
		}
		// In production, enc_key must come from constant only
		if ( 'production' === self::env() ) {
			return '';
		}
		return get_option( 'bmagniv_wolt_enc_key', '' );
	}

	public static function log_to_file_enabled() {
		return (bool) get_option( 'bmagniv_wolt_log_to_file', false );
	}

	/** Verbose debug logging for the product price/qty sync pipeline. Default ON. */
	public static function debug_enabled() {
		$val = get_option( 'bmagniv_wolt_debug', null );
		if ( null === $val || '' === $val ) {
			return true;
		}
		return (bool) $val;
	}

	/**
	 * Get log file path - uses a protected directory outside web root when possible.
	 * Falls back to wp-content with .htaccess protection.
	 */
	public static function log_file_path() {
		// Try to use a directory outside web root
		$base_dir = dirname( WP_CONTENT_DIR );
		$protected_dir = $base_dir . '/bmagniv-wolt-logs';
		
		if ( is_writable( $base_dir ) || is_dir( $protected_dir ) ) {
			if ( ! is_dir( $protected_dir ) ) {
				@mkdir( $protected_dir, 0750, true );
			}
			return $protected_dir . '/bmagniv-wolt-debug.log';
		}
		
		// Fallback to wp-content with note about .htaccess
		return WP_CONTENT_DIR . '/bmagniv-wolt-debug.log';
	}

	/**
	 * Ensure log files are protected from web access.
	 * - Preferred: log directory is OUTSIDE the web root (no protection needed).
	 * - Fallback: inside wp-content -> .htaccess denies the whole directory
	 *   (Apache 2.4 + 2.2 syntax) + index.php guard.
	 */
	public static function protect_log_file() {
		$log_path = self::log_file_path();
		$log_dir = dirname( $log_path );

		// If the log is inside the web root, hard-deny the whole directory.
		if ( strpos( $log_path, WP_CONTENT_DIR ) === 0 ) {
			$htaccess_path = $log_dir . '/.htaccess';
			$htaccess_content = "# Protect BMagniv Wolt logs - deny ALL web access to this directory\n"
				. "<IfModule mod_authz_core.c>\n"
				. "    Require all denied\n"
				. "</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n"
				. "    Order Allow,Deny\n"
				. "    Deny from all\n"
				. "</IfModule>\n";

			if ( ! file_exists( $htaccess_path ) || strpos( file_get_contents( $htaccess_path ), 'Require all denied' ) === false ) {
				@file_put_contents( $htaccess_path, $htaccess_content, LOCK_EX );
			}

			// Extra guard: no PHP execution / directory listing.
			$index_path = $log_dir . '/index.php';
			if ( ! file_exists( $index_path ) ) {
				@file_put_contents( $index_path, "<?php\nhttp_response_code( 403 );\nexit;\n" );
			}
		}
	}

	public static function price_markup_percent() {
		return (int) get_option( 'bmagniv_wolt_price_markup', 30 );
	}

	public static function is_production_mode() {
		return (bool) get_option( 'bmagniv_wolt_production_mode_orders', false );
	}

	public static function is_sync_production_mode() {
		return (bool) get_option( 'bmagniv_wolt_production_mode_sync', false );
	}

	/** Check if a secret is configured (constant or option) without exposing value. */
	public static function is_enc_key_configured() {
		return '' !== self::enc_key();
	}

	public static function is_webhook_secret_configured() {
		return '' !== self::webhook_secret();
	}

	public static function is_client_id_configured() {
		return '' !== self::client_id();
	}

	public static function is_client_secret_configured() {
		return '' !== self::client_secret();
	}

	public static function is_shop_id_configured() {
		return '' !== self::shop_id();
	}

	public static function test_product_ids() {
		$ids = get_option( 'bmagniv_wolt_test_product_ids', '' );
		if ( empty( $ids ) ) {
			return array();
		}
		return array_map( 'intval', array_filter( array_map( 'trim', explode( ',', $ids ) ) ) );
	}

	public static function import_template_path() {
		return BMAGNIV_WOLT_DIR . 'walt-upload-products-template.xlsx';
	}

	public static function export_file_path() {
		return WP_CONTENT_DIR . '/bmagniv-wolt-export-' . date( 'Ymd-His' ) . '.xlsx';
	}
}
