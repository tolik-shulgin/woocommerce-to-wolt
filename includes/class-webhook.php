<?php
/**
 * Webhook receiver. Contract with Wolt:
 *  - HMAC-SHA256 of the RAW body with OUR webhook secret, hex lowercase, in header WOLT-SIGNATURE.
 *  - Verify BEFORE parsing JSON. Constant time compare.
 *  - Store durably, answer exactly 200 fast (Wolt retries 3 times every 5 seconds, then the notification is lost forever).
 *  - Dedup on the top-level "id" (stable across retries).
 * Stage 1: only store. No order is created on the site yet.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Webhook {

	public static function verify_signature( $raw_body, $header_value, $secret ) {
		if ( ! $header_value || ! $secret ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $raw_body, $secret );
		return hash_equals( $expected, strtolower( trim( $header_value ) ) );
	}

	/** Returns HTTP status code to answer with. */
	public static function receive( $raw_body, $signature_header ) {
		try {
			$secret = BMagniv_Wolt_Config::webhook_secret();
			if ( '' === $secret ) {
				BMagniv_Wolt_Log::error( 'התקבלה התראה מוולט אבל סיסמת ה-webhook לא מוגדרת בשרת' );
				return 503;
			}
			if ( ! self::verify_signature( $raw_body, $signature_header, $secret ) ) {
				// Rate limit invalid signature logging: max 1 per 10 minutes
				$rate_key = 'bmagniv_wolt_invalid_sig_' . md5( $raw_body );
				if ( ! get_transient( $rate_key ) ) {
					set_transient( $rate_key, 1, 10 * MINUTE_IN_SECONDS );
					BMagniv_Wolt_Log::error( 'התראה עם חתימה לא תקינה נדחתה', array( 'len' => strlen( $raw_body ) ) );
				}
				return 401;
			}

			$j = json_decode( $raw_body, true );
			if ( ! is_array( $j ) ) {
				BMagniv_Wolt_Log::error( 'התראה עם JSON לא תקין' );
				return 400;
			}

			$status = isset( $j['order']['status'] ) ? strtolower( (string) $j['order']['status'] ) : null;
			$row    = array(
				'notification_id' => isset( $j['id'] ) && '' !== $j['id'] ? substr( (string) $j['id'], 0, 64 ) : null,
				'type'            => isset( $j['type'] ) ? substr( (string) $j['type'], 0, 64 ) : 'unknown',
				'wolt_order_id'   => isset( $j['order']['id'] ) ? substr( (string) $j['order']['id'], 0, 64 ) : null,
				'wolt_venue_id'   => isset( $j['order']['venue_id'] ) ? substr( (string) $j['order']['venue_id'], 0, 64 ) : null,
				'order_status'    => $status ? substr( $status, 0, 32 ) : null,
				'body'            => $raw_body,
			);

			$r = BMagniv_Wolt_Store::inbox_insert( $row );
			if ( 'error' === $r ) {
				BMagniv_Wolt_Log::error( 'שמירת התראה נכשלה' );
				return 500;
			}
			if ( 'new' === $r ) {
				do_action( 'bmagniv_wolt_notification_stored', $row );
			}
			return 200;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'webhook_receive' ) );
			return 500;
		}
	}
}
