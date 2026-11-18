<?php
/**
 * Keeps the refresh-token chain alive. Runs daily, force-refreshes any venue whose
 * tokens were last refreshed more than 6 days ago (chain dies after 30 days without refresh).
 * Recommended: DISABLE_WP_CRON + a real server cron, or call: wp bmagniv-wolt refresh
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Cron {

	const HOOK                = 'bmagniv_wolt_daily';
	const BATCH_HOOK          = 'bmagniv_wolt_batch_sync';
	const BATCH_SCHEDULE      = 'bmagniv_wolt_10min';
	const INBOX_HOOK          = 'bmagniv_wolt_process_inbox_cron';
	const INBOX_SCHEDULE      = 'bmagniv_wolt_1min';
	const ORDER_RECONCILE_HOOK     = 'bmagniv_wolt_order_reconcile';
	const ORDER_RECONCILE_SCHEDULE = 'bmagniv_wolt_15min';

	public static function init() {
		add_action( self::HOOK,                array( __CLASS__, 'run' ) );
		add_action( self::BATCH_HOOK,          array( __CLASS__, 'run_batch' ) );
		add_action( self::INBOX_HOOK,          array( __CLASS__, 'run_inbox' ) );
		add_action( self::ORDER_RECONCILE_HOOK, array( __CLASS__, 'run_order_reconcile' ) );
		// Ensure cron events are scheduled on every plugin load (not just activation),
		// so updating the plugin while it's already active still registers new schedules.
		self::schedule();
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, 'daily', self::HOOK );
		}
		if ( ! wp_next_scheduled( self::BATCH_HOOK ) ) {
			wp_schedule_event( time() + 60, self::BATCH_SCHEDULE, self::BATCH_HOOK );
		}
		if ( ! wp_next_scheduled( self::INBOX_HOOK ) ) {
			wp_schedule_event( time() + 30, self::INBOX_SCHEDULE, self::INBOX_HOOK );
		}
		if ( ! wp_next_scheduled( self::ORDER_RECONCILE_HOOK ) ) {
			wp_schedule_event( time() + 60, self::ORDER_RECONCILE_SCHEDULE, self::ORDER_RECONCILE_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		wp_clear_scheduled_hook( self::INBOX_HOOK );
		wp_clear_scheduled_hook( self::ORDER_RECONCILE_HOOK );
	}

	// Track last run start time per hook to prevent duplicate execution
	// when wp-cron.php is hit multiple times (server cron + page loads).
	private static $last_run_start = array();

	private static function should_run( $hook_name, $start ) {
		$key = $hook_name . ':' . gmdate( 'Y-m-d H:i:s', $start );
		if ( isset( self::$last_run_start[ $key ] ) ) {
			return false;
		}
		self::$last_run_start[ $key ] = true;
		// Keep the array small
		if ( count( self::$last_run_start ) > 50 ) {
			self::$last_run_start = array_slice( self::$last_run_start, -25, null, true );
		}
		return true;
	}

	/** Returns array venue_id => result. */
	public static function run( $force_all = false ) {
		$start = microtime( true );
		if ( ! self::should_run( self::HOOK, $start ) ) {
			return array();
		}
		BMagniv_Wolt_Log::info( 'Cron התחיל: dayily_token_refresh', array( 'started_at' => gmdate( 'Y-m-d H:i:s', $start ) ) );

		$out = array();
		foreach ( BMagniv_Wolt_Store::venues( true ) as $v ) {
			$last = $v->refreshed_at ? strtotime( $v->refreshed_at . ' UTC' ) : 0;
			$age  = time() - $last;

			if ( $age > 20 * DAY_IN_SECONDS && in_array( $v->status, array( 'active', 'refresh_failed' ), true ) ) {
				BMagniv_Wolt_Log::alert( 'stale-' . $v->wolt_venue_id, 'טוקן וולט לא חודש מעל 20 יום', 'החיבור לוולט ייפול אחרי 30 יום בלי חידוש. לבדוק את ה-cron בשרת.' );
			}
			if ( $force_all || $age > 6 * DAY_IN_SECONDS || 'refresh_failed' === $v->status ) {
				$out[ $v->wolt_venue_id ] = BMagniv_Wolt_OAuth::refresh_venue( $v->wolt_venue_id, true );
			} else {
				$out[ $v->wolt_venue_id ] = 'skipped';
			}
		}
		update_option( 'bmagniv_wolt_last_cron', time(), false );

		$end   = microtime( true );
		$dur   = round( ( $end - $start ) * 1000 );
		BMagniv_Wolt_Log::info( 'Cron הסתיים: dayily_token_refresh', array( 'ended_at' => gmdate( 'Y-m-d H:i:s', $end ), 'duration_ms' => $dur ) );
		return $out;
	}

	public static function run_batch() {
		$start = microtime( true );
		if ( ! self::should_run( self::BATCH_HOOK, $start ) ) {
			return;
		}
		BMagniv_Wolt_Log::info( 'Cron התחיל: batch_sync_products', array( 'started_at' => gmdate( 'Y-m-d H:i:s', $start ) ) );

		do_action( 'bmagniv_wolt_batch_sync' );

		$end   = microtime( true );
		$dur   = round( ( $end - $start ) * 1000 );
		BMagniv_Wolt_Log::info( 'Cron הסתיים: batch_sync_products', array( 'ended_at' => gmdate( 'Y-m-d H:i:s', $end ), 'duration_ms' => $dur ) );
	}

	public static function run_inbox() {
		$start = microtime( true );
		if ( ! self::should_run( self::INBOX_HOOK, $start ) ) {
			return;
		}
		BMagniv_Wolt_Log::info( 'Cron התחיל: process_inbox', array( 'started_at' => gmdate( 'Y-m-d H:i:s', $start ) ) );

		do_action( 'bmagniv_wolt_process_inbox' );

		$end   = microtime( true );
		$dur   = round( ( $end - $start ) * 1000 );
		BMagniv_Wolt_Log::info( 'Cron הסתיים: process_inbox', array( 'ended_at' => gmdate( 'Y-m-d H:i:s', $end ), 'duration_ms' => $dur ) );
	}

	public static function run_order_reconcile() {
		$start = microtime( true );
		if ( ! self::should_run( self::ORDER_RECONCILE_HOOK, $start ) ) {
			return;
		}
		BMagniv_Wolt_Log::info( 'Cron התחיל: reconcile_wolt_orders', array( 'started_at' => gmdate( 'Y-m-d H:i:s', $start ) ) );

		$result = BMagniv_Wolt_Orders::reconcile_orders();

		$end   = microtime( true );
		$dur   = round( ( $end - $start ) * 1000 );
		BMagniv_Wolt_Log::info( 'Cron הסתיים: reconcile_wolt_orders', array(
			'ended_at'    => gmdate( 'Y-m-d H:i:s', $end ),
			'duration_ms' => $dur,
			'result'      => $result,
		) );
	}
}

// Register custom schedules
add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['bmagniv_wolt_10min'] = array(
		'interval' => 10 * MINUTE_IN_SECONDS,
		'display'  => 'כל 10 דקות',
	);
	$schedules['bmagniv_wolt_1min'] = array(
		'interval' => 1 * MINUTE_IN_SECONDS,
		'display'  => 'כל דקה',
	);
	$schedules['bmagniv_wolt_15min'] = array(
		'interval' => 15 * MINUTE_IN_SECONDS,
		'display'  => 'כל 15 דקות',
	);
	return $schedules;
} );
