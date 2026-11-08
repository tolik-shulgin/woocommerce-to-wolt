<?php
/**
 * Database tables:
 *  - bmagniv_wolt_venues : one row per Wolt venue (token pair, encrypted)
 *  - bmagniv_wolt_inbox  : every webhook notification received (dedup on notification id)
 *  - bmagniv_wolt_log    : plugin log
 * Nothing is ever deleted by the plugin. Old venues are marked, not removed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Store {

	public static function venues_table() {
		global $wpdb;
		return $wpdb->prefix . 'bmagniv_wolt_venues';
	}

	public static function inbox_table() {
		global $wpdb;
		return $wpdb->prefix . 'bmagniv_wolt_inbox';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$wpdb->prefix}bmagniv_wolt_venues (
			wolt_venue_id varchar(64) NOT NULL,
			env varchar(16) NOT NULL,
			local_ref varchar(64) NOT NULL,
			status varchar(24) NOT NULL,
			access_token_enc text NULL,
			refresh_token_enc text NULL,
			access_expires_at datetime NULL,
			refreshed_at datetime NULL,
			connected_at datetime NULL,
			last_error text NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (wolt_venue_id),
			KEY status (status)
		) $c;" );

		dbDelta( "CREATE TABLE {$wpdb->prefix}bmagniv_wolt_inbox (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notification_id varchar(64) NULL,
			type varchar(64) NOT NULL,
			wolt_order_id varchar(64) NULL,
			wolt_venue_id varchar(64) NULL,
			order_status varchar(32) NULL,
			body longtext NOT NULL,
			received_at datetime NOT NULL,
			processed_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY notification_id (notification_id),
			KEY wolt_order_id (wolt_order_id),
			KEY processed_at (processed_at)
		) $c;" );

		dbDelta( "CREATE TABLE {$wpdb->prefix}bmagniv_wolt_log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			level varchar(10) NOT NULL,
			message varchar(500) NOT NULL,
			context text NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) $c;" );

		update_option( 'bmagniv_wolt_db_version', BMAGNIV_WOLT_DB_VERSION, false );

		// Auto-generate secrets if not set (out-of-the-box experience)
		self::maybe_generate_secrets();
	}

	/**
	 * Generate encryption key and webhook secret on first install.
	 * These are saved to database options so the plugin works immediately.
	 * Admin can override via wp-config.php constants if needed.
	 */
	public static function maybe_generate_secrets() {
		// Encryption key (64 hex chars = 32 bytes for libsodium)
		if ( '' === get_option( 'bmagniv_wolt_enc_key', '' ) ) {
			$enc_key = bin2hex( random_bytes( 32 ) );
			update_option( 'bmagniv_wolt_enc_key', $enc_key, false );
			BMagniv_Wolt_Log::info( 'נוצר מפתח הצפנה אוטומטית בהתקנה', array( 'key_prefix' => substr( $enc_key, 0, 8 ) . '...' ) );
		}

		// Webhook secret (32+ chars for HMAC)
		if ( '' === get_option( 'bmagniv_wolt_webhook_secret', '' ) ) {
			$webhook_secret = bin2hex( random_bytes( 32 ) );
			update_option( 'bmagniv_wolt_webhook_secret', $webhook_secret, false );
			BMagniv_Wolt_Log::info( 'נוצר סוד וובהוק אוטומטית בהתקנה', array( 'secret_prefix' => substr( $webhook_secret, 0, 8 ) . '...' ) );
		}
	}

	/** Generate a random secret (for CLI or manual use). */
	public static function generate_secret( $bytes = 32 ) {
		return bin2hex( random_bytes( $bytes ) );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'bmagniv_wolt_db_version' ) !== BMAGNIV_WOLT_DB_VERSION ) {
			self::install();
		}
	}

	/** Always reads straight from the DB (no object cache), important for token rotation. */
	public static function get_venue( $wolt_venue_id ) {
		global $wpdb;
		$t = self::venues_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE wolt_venue_id = %s", $wolt_venue_id ) );
	}

	public static function venues( $only_active = false ) {
		global $wpdb;
		$t = self::venues_table();
		if ( $only_active ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status <> %s ORDER BY connected_at DESC", 'replaced' ) );
		}
		return $wpdb->get_results( "SELECT * FROM {$t} ORDER BY connected_at DESC" );
	}

	/**
	 * Store a fresh token pair. Returns true only if the row was really written.
	 * Called BEFORE the new access token is used.
	 */
	public static function save_tokens( $wolt_venue_id, $local_ref, $tokens, $is_new_connection ) {
		global $wpdb;
		$now  = current_time( 'mysql', true );
		$data = array(
			'wolt_venue_id'     => $wolt_venue_id,
			'env'               => BMagniv_Wolt_Config::env(),
			'local_ref'         => $local_ref,
			'status'            => 'active',
			'access_token_enc'  => BMagniv_Wolt_Crypto::encrypt( $tokens['access_token'] ),
			'refresh_token_enc' => BMagniv_Wolt_Crypto::encrypt( $tokens['refresh_token'] ),
			'access_expires_at' => gmdate( 'Y-m-d H:i:s', time() + (int) $tokens['expires_in'] ),
			'refreshed_at'      => $now,
			'last_error'        => null,
			'updated_at'        => $now,
		);
		$existing = self::get_venue( $wolt_venue_id );
		if ( $existing ) {
			if ( $is_new_connection ) {
				$data['connected_at'] = $now;
			}
			unset( $data['wolt_venue_id'] );
			$ok = $wpdb->update( self::venues_table(), $data, array( 'wolt_venue_id' => $wolt_venue_id ) );
		} else {
			$data['connected_at'] = $now;
			$ok = $wpdb->insert( self::venues_table(), $data );
		}
		return false !== $ok && $ok > 0;
	}

	public static function set_status( $wolt_venue_id, $status, $error = null ) {
		global $wpdb;
		$wpdb->update(
			self::venues_table(),
			array(
				'status'     => $status,
				'last_error' => $error ? substr( $error, 0, 2000 ) : null,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'wolt_venue_id' => $wolt_venue_id )
		);
	}

	/** Insert notification. Returns 'new', 'duplicate' or 'error'. */
	public static function inbox_insert( $row ) {
		global $wpdb;
		$t = self::inbox_table();
		$row['received_at'] = current_time( 'mysql', true );

		// Venue-level events have no id: nothing to dedup on, plain insert (NULL stays NULL).
		if ( null === $row['notification_id'] ) {
			unset( $row['notification_id'] );
			return false === $wpdb->insert( $t, $row ) ? 'error' : 'new';
		}

		$r = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$t} (notification_id, type, wolt_order_id, wolt_venue_id, order_status, body, received_at)
				 VALUES (%s, %s, %s, %s, %s, %s, %s)",
				$row['notification_id'],
				$row['type'],
				(string) $row['wolt_order_id'],
				(string) $row['wolt_venue_id'],
				(string) $row['order_status'],
				$row['body'],
				$row['received_at']
			)
		);
		if ( false === $r ) {
			return 'error';
		}
		return 1 === (int) $r ? 'new' : 'duplicate';
	}

	public static function inbox_recent( $limit = 20 ) {
		global $wpdb;
		$t = self::inbox_table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT id, notification_id, type, wolt_order_id, order_status, received_at, processed_at FROM {$t} ORDER BY id DESC LIMIT %d", $limit ) );
	}
}
