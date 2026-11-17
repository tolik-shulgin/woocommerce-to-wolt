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

	/**
	 * List every item on Wolt's live menu (external_id, sku, price, name).
	 * Useful to see which identifiers exist in Wolt so PATCHes can match.
	 *
	 * ## OPTIONS
	 *
	 * [--venue=<venue_id>]
	 * : Specific venue. Defaults to the first connected venue.
	 */
	public function items( $args, $assoc ) {
		$venue_id = isset( $assoc['venue'] ) ? (string) $assoc['venue'] : '';
		if ( ! $venue_id ) {
			$venues = BMagniv_Wolt_Store::venues( true );
			if ( empty( $venues ) ) {
				WP_CLI::error( 'No connected venues.' );
			}
			$venue_id = $venues[0]->wolt_venue_id;
		}

		$snap = BMagniv_Wolt_Menu::get_menu_snapshot( $venue_id );
		if ( ! $snap['ok'] ) {
			WP_CLI::error( $snap['message'] );
		}

		WP_CLI::line( 'Items in menu for venue ' . $venue_id . ': ' . count( $snap['items'] ) );
		foreach ( $snap['items'] as $item ) {
			$external = isset( $item['product']['external_id'] ) ? (string) $item['product']['external_id'] : '';
			$sku      = isset( $item['product']['sku'] ) ? (string) $item['product']['sku'] : '';
			$name     = isset( $item['product']['name'][0]['value'] ) ? $item['product']['name'][0]['value'] : '';
			$price    = isset( $item['price'] ) ? (int) $item['price'] : 0;
			WP_CLI::line( sprintf( 'external_id=%s | sku=%s | price=%s (major: %s) | %s', $external, $sku, $price, round( $price / 100, 2 ), $name ) );
		}
	}
}
