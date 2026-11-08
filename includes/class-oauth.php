<?php
/**
 * SSIO onboarding + OAuth token handling.
 *
 * Rules from Wolt docs:
 *  - Authorization code: single use, valid 1 hour -> exchange immediately.
 *  - Refresh token: single use, rotates on every exchange, valid 30 days from its own issue.
 *    Reusing a consumed refresh token REVOKES the new pair -> venue must be re-onboarded.
 *  - So: one refresh at a time per venue (DB lock), persist the new pair BEFORE using it,
 *    refresh on a schedule (cron) and not only on demand.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_OAuth {

	const STATE_PREFIX = 'bmagniv_wolt_state_';

	/* ---------- SSIO link ---------- */

	public static function build_activation_link() {
		$state = bin2hex( random_bytes( 16 ) ); // 32 chars, random, single use.
		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user'      => get_current_user_id(),
				'local_ref' => BMagniv_Wolt_Config::local_venue_ref(),
				'env'       => BMagniv_Wolt_Config::env(),
			),
			HOUR_IN_SECONDS
		);

		$client_id = BMagniv_Wolt_Config::client_id();
		$redirect_url = BMagniv_Wolt_Config::redirect_url();
		$integrate_host = BMagniv_Wolt_Config::host( 'integrate' );
		$token_host = BMagniv_Wolt_Config::host( 'token' );

		$query = http_build_query(
			array(
				'client_id'     => $client_id,
				'venue_name'    => 'בי מגניב',
				'redirect_url'  => $redirect_url,
				'state'         => $state,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);

		$activation_link = $integrate_host . '?' . $query;

		BMagniv_Wolt_Log::info( 'נוצר קישור חיבור לוולט (SSIO)', array(
			'env'              => BMagniv_Wolt_Config::env(),
			'integrate_host'   => $integrate_host,
			'token_host'       => $token_host,
			'client_id'        => $client_id ? substr( $client_id, 0, 8 ) . '...' : 'MISSING',
			'redirect_url'     => $redirect_url,
			'state'            => $state,
			'local_ref'        => BMagniv_Wolt_Config::local_venue_ref(),
			'activation_link'  => $activation_link,
		) );

		return $activation_link;
	}

	/* ---------- Callback ---------- */

	/**
	 * Handles the browser redirect back from Wolt.
	 * Returns array( 'ok' => bool, 'code' => message-code ).
	 */
	public static function handle_callback( $code, $state ) {
		try {
			if ( ! $state || ! preg_match( '/^[a-f0-9]{32}$/', $state ) ) {
				BMagniv_Wolt_Log::error( 'חזרה מוולט עם state לא תקין' );
				return array( 'ok' => false, 'code' => 'bad_state' );
			}
			$key  = self::STATE_PREFIX . $state;
			$data = get_transient( $key );
			// Consume the state: one use only.
			if ( ! $data || ! delete_transient( $key ) ) {
				BMagniv_Wolt_Log::error( 'חזרה מוולט עם state שלא קיים, פג או כבר נוצל' );
				return array( 'ok' => false, 'code' => 'bad_state' );
			}
			if ( ! $code ) {
				BMagniv_Wolt_Log::error( 'חזרה מוולט בלי קוד' );
				return array( 'ok' => false, 'code' => 'no_code' );
			}

			$res = self::token_request(
				array(
					'grant_type'   => 'authorization_code',
					'code'         => $code,
					'redirect_uri' => BMagniv_Wolt_Config::redirect_url(),
				)
			);
			if ( 'ok' !== $res['result'] ) {
				BMagniv_Wolt_Log::error( 'החלפת הקוד בטוקנים נכשלה', array( 'http' => $res['http'], 'body' => $res['body_excerpt'] ) );
				return array( 'ok' => false, 'code' => 'exchange_failed' );
			}

			$venue_id = self::venue_id_from_jwt( $res['tokens']['access_token'] );
			if ( ! $venue_id ) {
				BMagniv_Wolt_Log::error( 'בטוקן אין מזהה חנות (integration.venue_id). לפנות לוולט.' );
				return array( 'ok' => false, 'code' => 'no_venue_in_token' );
			}

			$previous = BMagniv_Wolt_Store::venues( true );
			$existed  = (bool) BMagniv_Wolt_Store::get_venue( $venue_id );

			if ( ! BMagniv_Wolt_Store::save_tokens( $venue_id, $data['local_ref'], $res['tokens'], true ) ) {
				BMagniv_Wolt_Log::error( 'שמירת הטוקנים נכשלה אחרי חיבור', array( 'venue' => $venue_id ) );
				BMagniv_Wolt_Log::alert( 'save-' . $venue_id, 'שמירת טוקנים נכשלה', 'החיבור לוולט הצליח אבל השמירה במסד הנתונים נכשלה. צריך לחבר מחדש.' );
				return array( 'ok' => false, 'code' => 'save_failed' );
			}

			// Different venue chosen than before: mark the old one(s) as replaced (never delete).
			$changed = false;
			foreach ( $previous as $v ) {
				if ( $v->wolt_venue_id !== $venue_id && $v->local_ref === $data['local_ref'] ) {
					BMagniv_Wolt_Store::set_status( $v->wolt_venue_id, 'replaced', 'הוחלף בחנות ' . $venue_id );
					$changed = true;
				}
			}

			if ( $changed ) {
				BMagniv_Wolt_Log::info( 'חיבור מחדש: נבחרה חנות אחרת בוולט, החנות הקודמת סומנה כמוחלפת', array( 'venue' => $venue_id ) );
				return array( 'ok' => true, 'code' => 'connected_changed' );
			}
			if ( $existed ) {
				BMagniv_Wolt_Log::info( 'חיבור מחדש לאותה חנות, הטוקנים חודשו', array( 'venue' => $venue_id ) );
				return array( 'ok' => true, 'code' => 'reconnected_same' );
			}
			BMagniv_Wolt_Log::info( 'החנות חוברה לוולט', array( 'venue' => $venue_id ) );
			return array( 'ok' => true, 'code' => 'connected' );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'oauth_handle_callback' ) );
			return array( 'ok' => false, 'code' => 'exchange_failed' );
		}
	}

	/* ---------- Refresh ---------- */

	/**
	 * Refresh one venue. Returns 'refreshed', 'skipped', 'locked', 'dead' or 'failed'.
	 * $force = true refreshes even if the access token is still valid (used by cron to keep the 30 day chain alive).
	 */
	public static function refresh_venue( $wolt_venue_id, $force = false ) {
		global $wpdb;
		$lock = 'bmagniv_wolt_rf_' . substr( md5( $wolt_venue_id ), 0, 16 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return 'locked';
		}
		try {
			$venue = BMagniv_Wolt_Store::get_venue( $wolt_venue_id ); // re-read inside the lock
			if ( ! $venue || 'active' !== $venue->status && 'refresh_failed' !== $venue->status ) {
				return 'skipped';
			}
			if ( ! $force && $venue->access_expires_at && strtotime( $venue->access_expires_at . ' UTC' ) > time() + 300 ) {
				return 'skipped';
			}
			$refresh = BMagniv_Wolt_Crypto::decrypt( $venue->refresh_token_enc );
			if ( ! $refresh ) {
				BMagniv_Wolt_Store::set_status( $wolt_venue_id, 'needs_reconnect', 'לא ניתן לפענח את הטוקן (מפתח ההצפנה השתנה?)' );
				BMagniv_Wolt_Log::alert( 'dead-' . $wolt_venue_id, 'צריך לחבר מחדש את וולט', 'לא ניתן לקרוא את הטוקן השמור. צריך ללחוץ "חבר מחדש" בדף חיבור וולט.' );
				return 'dead';
			}

			$res = self::token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh ) );

			// Ambiguous failure (timeout / 5xx / dropped): retry ONCE after a short delay, then stop.
			if ( 'ambiguous' === $res['result'] ) {
				sleep( 3 );
				$res = self::token_request( array( 'grant_type' => 'refresh_token', 'refresh_token' => $refresh ) );
			}

			if ( 'ok' === $res['result'] ) {
				// Persist FIRST. If this fails we have lost the chain.
				if ( ! BMagniv_Wolt_Store::save_tokens( $wolt_venue_id, $venue->local_ref, $res['tokens'], false ) ) {
					BMagniv_Wolt_Log::error( 'חידוש הצליח אבל השמירה נכשלה', array( 'venue' => $wolt_venue_id ) );
					BMagniv_Wolt_Log::alert( 'save-' . $wolt_venue_id, 'שמירת טוקן נכשלה', 'חידוש הטוקן מוולט הצליח אבל השמירה נכשלה. כנראה צריך לחבר מחדש.' );
					return 'failed';
				}
				$new_venue = self::venue_id_from_jwt( $res['tokens']['access_token'] );
				if ( $new_venue && $new_venue !== $wolt_venue_id ) {
					BMagniv_Wolt_Log::error( 'מזהה החנות בטוקן החדש שונה מהשמור', array( 'stored' => $wolt_venue_id, 'token' => $new_venue ) );
				}
				BMagniv_Wolt_Log::info( 'הטוקן חודש', array( 'venue' => $wolt_venue_id ) );
				return 'refreshed';
			}

			if ( 'rejected' === $res['result'] ) {
				BMagniv_Wolt_Store::set_status( $wolt_venue_id, 'needs_reconnect', 'וולט דחו את החידוש (HTTP ' . $res['http'] . ')' );
				BMagniv_Wolt_Log::error( 'וולט דחו את חידוש הטוקן', array( 'venue' => $wolt_venue_id, 'http' => $res['http'], 'body' => $res['body_excerpt'] ) );
				BMagniv_Wolt_Log::alert( 'dead-' . $wolt_venue_id, 'החיבור לוולט נפל', 'וולט דחו את חידוש הטוקן. צריך ללחוץ "חבר מחדש" בדף חיבור וולט. אם זה לא עובד, לפנות לוולט שיאפסו את החיבור.' );
				return 'dead';
			}

			BMagniv_Wolt_Store::set_status( $wolt_venue_id, 'refresh_failed', 'חידוש נכשל: ' . $res['result'] . ' ' . $res['http'] );
			BMagniv_Wolt_Log::error( 'חידוש טוקן נכשל', array( 'venue' => $wolt_venue_id, 'result' => $res['result'], 'http' => $res['http'], 'body' => $res['body_excerpt'] ) );
			BMagniv_Wolt_Log::alert( 'fail-' . $wolt_venue_id, 'חידוש טוקן וולט נכשל', 'חידוש הטוקן מוולט נכשל (' . $res['result'] . '). כדאי לבדוק את דף חיבור וולט.' );
			return 'failed';
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Valid access token for API calls (refreshes if close to expiry). Null if not available. */
	public static function access_token( $wolt_venue_id ) {
		$v = BMagniv_Wolt_Store::get_venue( $wolt_venue_id );
		if ( ! $v || 'active' !== $v->status ) {
			return null;
		}
		if ( ! $v->access_expires_at || strtotime( $v->access_expires_at . ' UTC' ) <= time() + 300 ) {
			$r = self::refresh_venue( $wolt_venue_id );
			if ( 'locked' === $r ) {
				sleep( 2 ); // another process is refreshing; read its result.
			}
			$v = BMagniv_Wolt_Store::get_venue( $wolt_venue_id );
			if ( ! $v || 'active' !== $v->status ) {
				return null;
			}
		}
		return BMagniv_Wolt_Crypto::decrypt( $v->access_token_enc );
	}

	/** Simple GET against the Wolt API, used for the connection test. */
	public static function api_get( $wolt_venue_id, $path ) {
		try {
			$token = self::access_token( $wolt_venue_id );
			if ( ! $token ) {
				return array( 'ok' => false, 'http' => 0, 'body' => 'אין טוקן פעיל' );
			}
			$r = wp_remote_get(
				BMagniv_Wolt_Config::host( 'api' ) . $path,
				array(
					'timeout' => 15,
					'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ),
				)
			);
			if ( is_wp_error( $r ) ) {
				return array( 'ok' => false, 'http' => 0, 'body' => $r->get_error_message() );
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			return array( 'ok' => $code >= 200 && $code < 300, 'http' => $code, 'body' => substr( wp_remote_retrieve_body( $r ), 0, 3000 ) );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'oauth_api_get', 'venue' => $wolt_venue_id, 'path' => $path ) );
			return array( 'ok' => false, 'http' => 0, 'body' => $e->getMessage() );
		}
	}

	/* ---------- Helpers ---------- */

	/**
	 * POST to the token endpoint.
	 * result: ok | rejected (4xx, token dead) | ambiguous (timeout/5xx/dropped) | config
	 */
	private static function token_request( $fields ) {
		$id     = BMagniv_Wolt_Config::client_id();
		$secret = BMagniv_Wolt_Config::client_secret();
		$grant_type = isset( $fields['grant_type'] ) ? $fields['grant_type'] : 'unknown';

		if ( ! $id || ! $secret ) {
			BMagniv_Wolt_Log::error( 'token_request: חסרים client_id או client_secret', array( 'grant_type' => $grant_type ) );
			return array( 'result' => 'config', 'http' => 0, 'body_excerpt' => 'client id/secret missing', 'tokens' => null );
		}

		// Log request details (with secrets redacted)
		$request_log = array(
			'url'         => BMagniv_Wolt_Config::host( 'token' ),
			'grant_type'  => $grant_type,
			'client_id'   => substr( $id, 0, 8 ) . '...', // Partial for debugging
			'has_secret'  => ! empty( $secret ),
			'fields_keys' => array_keys( $fields ),
		);
		BMagniv_Wolt_Log::info( 'token_request: שולח בקשה לטוקן', $request_log );

		$r = wp_remote_post(
			BMagniv_Wolt_Config::host( 'token' ),
			array(
				'timeout' => 20,
				'headers' => array(
					// No trailing newline (Wolt's doc example has one by mistake).
					'Authorization' => 'Basic ' . base64_encode( $id . ':' . $secret ),
					'Content-Type'  => 'application/x-www-form-urlencoded',
					'Accept'        => 'application/json',
				),
				'body'    => $fields,
			)
		);

		if ( is_wp_error( $r ) ) {
			$error_msg = $r->get_error_message();
			BMagniv_Wolt_Log::error( 'token_request: שגיאת WP_Error', array(
				'grant_type' => $grant_type,
				'error'      => $error_msg,
			) );
			return array( 'result' => 'ambiguous', 'http' => 0, 'body_excerpt' => $error_msg, 'tokens' => null );
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = wp_remote_retrieve_body( $r );
		$excerpt = self::redact( substr( $body, 0, 1000 ) );

		// Log response details
		$response_log = array(
			'grant_type'   => $grant_type,
			'http_code'    => $code,
			'body_excerpt' => $excerpt,
			'body_length'  => strlen( $body ),
		);
		BMagniv_Wolt_Log::info( 'token_request: התקבלה תשובה', $response_log );

		if ( 200 === $code ) {
			$j = json_decode( $body, true );
			if ( is_array( $j ) && ! empty( $j['access_token'] ) && ! empty( $j['refresh_token'] ) ) {
				$j['expires_in'] = isset( $j['expires_in'] ) ? (int) $j['expires_in'] : 3600;
				BMagniv_Wolt_Log::info( 'token_request: טוקנים התקבלו בהצלחה', array(
					'grant_type'    => $grant_type,
					'expires_in'    => $j['expires_in'],
					'token_type'    => isset( $j['token_type'] ) ? $j['token_type'] : 'unknown',
					'scope'         => isset( $j['scope'] ) ? $j['scope'] : 'unknown',
				) );
				return array( 'result' => 'ok', 'http' => 200, 'body_excerpt' => '', 'tokens' => $j );
			}
			BMagniv_Wolt_Log::error( 'token_request: תשובה 200 אבל בלי טוקנים', array(
				'grant_type' => $grant_type,
				'body'       => $excerpt,
			) );
			return array( 'result' => 'ambiguous', 'http' => 200, 'body_excerpt' => 'תשובה בלי טוקנים', 'tokens' => null );
		}

		if ( $code >= 400 && $code < 500 ) {
			BMagniv_Wolt_Log::error( 'token_request: שגיאת לקוח (4xx)', array(
				'grant_type' => $grant_type,
				'http_code'  => $code,
				'body'       => $excerpt,
			) );
			return array( 'result' => 'rejected', 'http' => $code, 'body_excerpt' => $excerpt, 'tokens' => null );
		}

		BMagniv_Wolt_Log::error( 'token_request: שגיאת שרת (5xx) או אחרת', array(
			'grant_type' => $grant_type,
			'http_code'  => $code,
			'body'       => $excerpt,
		) );
		return array( 'result' => 'ambiguous', 'http' => $code, 'body_excerpt' => $excerpt, 'tokens' => null );
	}

	/** Remove anything token-like from text before logging. */
	private static function redact( $text ) {
		return preg_replace( '/(ory_[a-z]{2}_[A-Za-z0-9_\-\.]+|eyJ[A-Za-z0-9_\-\.]+)/', '[REDACTED]', (string) $text );
	}

	/** Read integration.venue_id from the JWT payload (no signature check needed: it came to us over TLS from Wolt). */
	public static function venue_id_from_jwt( $jwt ) {
		$parts = explode( '.', (string) $jwt );
		if ( count( $parts ) < 2 ) {
			return null;
		}
		$b64  = strtr( $parts[1], '-_', '+/' );
		$b64 .= str_repeat( '=', ( 4 - strlen( $b64 ) % 4 ) % 4 );
		$json = json_decode( (string) base64_decode( $b64 ), true );
		if ( isset( $json['integration']['venue_id'] ) && is_string( $json['integration']['venue_id'] ) ) {
			return $json['integration']['venue_id'];
		}
		return null;
	}
}
