<?php
/**
 * Plugin Name: BMAGNIV Wolt Integration
 * Description: חיבור בין האתר לחנות בי מגניב בוולט. שלב 1: חיבור (SSIO), טוקנים וקבלת התראות. לא נוגע במוצרים, הזמנות או מלאי.
 * Version: 0.6.7
 * Author: BMAGNIV
 * Requires PHP: 7.4
 * Text Domain: bmagniv-wolt
 *
 * Not related to inc/wolt-shipping.php in the theme (that is a shipping method).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BMAGNIV_WOLT_VERSION', '0.6.7' );
define( 'BMAGNIV_WOLT_DB_VERSION', '1' );
define( 'BMAGNIV_WOLT_FILE', __FILE__ );
define( 'BMAGNIV_WOLT_DIR', plugin_dir_path( __FILE__ ) );

require_once BMAGNIV_WOLT_DIR . 'includes/class-config.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-crypto.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-log.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-store.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-oauth.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-webhook.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-rest.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-admin.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-cron.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-helpers.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-menu.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-orders.php';
require_once BMAGNIV_WOLT_DIR . 'includes/class-export.php';

register_activation_hook( __FILE__, array( 'BMagniv_Wolt_Store', 'install' ) );
register_activation_hook( __FILE__, array( 'BMagniv_Wolt_Cron', 'schedule' ) );
register_deactivation_hook( __FILE__, array( 'BMagniv_Wolt_Cron', 'unschedule' ) );

add_action( 'plugins_loaded', function () {
	BMagniv_Wolt_Store::maybe_upgrade();
	BMagniv_Wolt_Rest::init();
	BMagniv_Wolt_Cron::init();
	BMagniv_Wolt_Menu::init();
	BMagniv_Wolt_Orders::init();
	if ( is_admin() ) {
		BMagniv_Wolt_Admin::init();
	}
} );

// Never cache our endpoints in WP Rocket.
add_filter( 'rocket_cache_reject_uri', function ( $uris ) {
	$uris[] = '/wp-json/bmagniv-wolt/(.*)';
	return $uris;
} );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once BMAGNIV_WOLT_DIR . 'includes/class-cli.php';
	WP_CLI::add_command( 'bmagniv-wolt', 'BMagniv_Wolt_CLI' );
}
