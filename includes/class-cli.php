<?php
/**
 * WP-CLI commands:
 *   wp bmagniv-wolt generate-secret   Print a random 64-char hex secret (for wp-config). Run ON THE SERVER only.
 *   wp bmagniv-wolt status            Show config + connected venues (no secrets).
 *   wp bmagniv-wolt refresh [--force] Run the token keep-alive now (use from real server cron).
 *   wp bmagniv-wolt test              GET /venues/{id}/status for each connected venue.
 *   wp bmagniv-wolt item <sku>        Show the item's current price in Wolt's live menu (verifies sync).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_CLI {

	/** @subcommand generate-secret */
	public function generate_secret() {
		WP_CLI::line( bin2hex( random_bytes( 32 ) ) );
		WP_CLI::line( '' );
		WP_CLI::line( 'Put it in wp-config.php. Do not paste it in chat, email, git or logs.' );
	}

	public function status() {
		WP_CLI::line( 'Env: ' . BMagniv_Wolt_Config::env() );
		$m = BMagniv_Wolt_Config::missing();
		WP_CLI::line( 'Missing config: ' . ( $m ? implode( ', ', $m ) : 'none' ) );
		WP_CLI::line( 'Redirect URL: ' . BMagniv_Wolt_Config::redirect_url() );
		WP_CLI::line( 'Webhook URL:  ' . BMagniv_Wolt_Config::webhook_url() );
		foreach ( BMagniv_Wolt_Store::venues() as $v ) {
			WP_CLI::line( sprintf( '%s | %s | %s | access until %s UTC | refreshed %s UTC', $v->wolt_venue_id, $v->env, $v->status, $v->access_expires_at, $v->refreshed_at ) );
		}
	}

	/**
	 * [--force]
	 * : Refresh all venues now, even if refreshed recently.
	 */
	public function refresh( $args, $assoc ) {
		$r = BMagniv_Wolt_Cron::run( ! empty( $assoc['force'] ) );
		foreach ( $r as $venue => $result ) {
			WP_CLI::line( $venue . ': ' . $result );
		}
		if ( ! $r ) {
			WP_CLI::line( 'No connected venues.' );
		}
	}

	public function test() {
		foreach ( BMagniv_Wolt_Store::venues( true ) as $v ) {
			$r = BMagniv_Wolt_OAuth::api_get( $v->wolt_venue_id, '/venues/' . rawurlencode( $v->wolt_venue_id ) . '/status' );
			WP_CLI::line( $v->wolt_venue_id . ': HTTP ' . $r['http'] );
			WP_CLI::line( $r['body'] );
		}
	}

	/**
	 * <sku>
	 * : Show an item's current price in Wolt's live menu, per connected venue.
	 *
	 * ## OPTIONS
	 *
	 * <sku>
	 * : The item external_id / SKU to look up.
	 *
	 * ## EXAMPLES
	 *
	 *     wp bmagniv-wolt item 1228322863052
	 */
	public function item( $args ) {
		if ( empty( $args[0] ) ) {
			WP_CLI::error( 'Usage: wp bmagniv-wolt item <sku-or-external-id>' );
		}

		$sku = (string) $args[0];

		foreach ( BMagniv_Wolt_Store::venues( true ) as $v ) {
			$r = BMagniv_Wolt_Menu::fetch_venue_item( $v->wolt_venue_id, $sku );
			WP_CLI::line( $v->wolt_venue_id . ': ' . ( $r['ok'] ? 'OK' : 'FAIL' ) . ' - ' . $r['message'] );
		}
	}
}
