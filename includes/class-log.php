<?php
/**
 * Small log table. NEVER pass tokens, secrets or Authorization headers in here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Log {

	public static function add( $level, $message, $context = array() ) {
		// Debug entries are only stored when debug logging is enabled (settings page).
		if ( 'debug' === $level && ! BMagniv_Wolt_Config::debug_enabled() ) {
			return;
		}

		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bmagniv_wolt_log',
			array(
				'created_at' => current_time( 'mysql', true ),
				'level'      => substr( (string) $level, 0, 10 ),
				'message'    => substr( (string) $message, 0, 500 ),
				'context'    => $context ? substr( wp_json_encode( $context, JSON_UNESCAPED_UNICODE ), 0, 4000 ) : null,
			)
		);

		if ( BMagniv_Wolt_Config::log_to_file_enabled() ) {
			self::write_to_file( $level, $message, $context );
		}
	}

	private static function write_to_file( $level, $message, $context ) {
		// Ensure log file protection on first write
		static $protected = false;
		if ( ! $protected ) {
			BMagniv_Wolt_Config::protect_log_file();
			$protected = true;
		}
		
		$file = BMagniv_Wolt_Config::log_file_path();
		$line = sprintf(
			'[%s] %s: %s %s' . PHP_EOL,
			date( 'Y-m-d H:i:s' ),
			strtoupper( $level ),
			$message,
			$context ? ' | ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE ) : ''
		);
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
	}

	public static function info( $m, $c = array() ) {
		self::add( 'info', $m, $c );
	}

	/** Verbose diagnostic entry - only written when debug logging is enabled in settings. */
	public static function debug( $m, $c = array() ) {
		self::add( 'debug', $m, $c );
	}

	public static function warning( $m, $c = array() ) {
		self::add( 'warning', $m, $c );
	}

	public static function error( $m, $c = array() ) {
		self::add( 'error', $m, $c );
	}

	/** Email alert, at most once per 6 hours per key. */
	public static function alert( $key, $subject, $body ) {
		$t = 'bmagniv_wolt_alert_' . md5( $key );
		if ( get_transient( $t ) ) {
			return;
		}
		set_transient( $t, 1, 6 * HOUR_IN_SECONDS );
		wp_mail( BMagniv_Wolt_Config::alert_email(), '[וולט] ' . $subject, $body );
	}

	public static function recent( $limit = 30 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'bmagniv_wolt_log';
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ) );
	}

	/**
	 * Log an exception with full context (file, line, trace).
	 */
	public static function exception( $e, $context = array() ) {
		$trace = $e->getTrace();
		$caller = isset( $trace[0] ) ? $trace[0] : array();
		$file   = isset( $caller['file'] ) ? $caller['file'] : 'unknown';
		$line   = isset( $caller['line'] ) ? $caller['line'] : 0;
		$func   = isset( $caller['function'] ) ? $caller['function'] : 'unknown';

		$ctx = array_merge( $context, array(
			'file'   => $file,
			'line'   => $line,
			'func'   => $func,
			'trace'  => substr( $e->getTraceAsString(), 0, 3000 ),
		) );

		self::error( $e->getMessage(), $ctx );
	}
}
