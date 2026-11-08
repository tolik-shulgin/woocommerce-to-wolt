<?php
/**
 * Menu synchronization with Wolt.
 * Handles: price updates, inventory updates (PATCH only - no full menu push).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Menu {

	const MENU_TABLE = 'bmagniv_wolt_menu_items';

	/**
	 * Initialize hooks for product sync.
	 */
	public static function init() {
		// Queue product updates when price/stock changes
		// Use correct WooCommerce hooks: woocommerce_update_product and woocommerce_update_product_variation
		add_action( 'woocommerce_update_product', array( __CLASS__, 'queue_product_update' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'queue_product_update' ) );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'queue_product_update' ), 10, 2 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'queue_product_update' ), 10, 2 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'queue_product_update' ), 10, 2 );
		add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'queue_product_update' ), 10, 2 );

		// Cron for batch processing every 10 minutes
		add_action( 'bmagniv_wolt_batch_sync', array( __CLASS__, 'process_batch' ) );

		// Admin action for manual sync
		add_action( 'admin_post_bmagniv_wolt_sync_menu', array( __CLASS__, 'action_sync_menu' ) );
	}

	/**
	 * Queue a product for batch sync to Wolt.
	 *
	 * @param int|WC_Product $product_id_or_product
	 */
	public static function queue_product_update( $product_id_or_product ) {
		try {
			$product_id = $product_id_or_product instanceof WC_Product ? $product_id_or_product->get_id() : (int) $product_id_or_product;
			if ( ! $product_id ) {
				return;
			}

			$queue = get_option( 'bmagniv_wolt_sync_queue', array() );
			if ( ! in_array( $product_id, $queue, true ) ) {
				$queue[] = $product_id;
				update_option( 'bmagniv_wolt_sync_queue', $queue, false );
				BMagniv_Wolt_Log::info( 'מוצר נוסף לתור סנכרון', array( 'product_id' => $product_id, 'queue_size' => count( $queue ) ) );
			}
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'queue_product_update' ) );
		}
	}

	/**
	 * Process the batch sync queue (runs every 10 minutes via cron).
	 * Only removes successfully sent items from queue.
	 */
	public static function process_batch() {
		try {
			$queue = get_option( 'bmagniv_wolt_sync_queue', array() );
			if ( empty( $queue ) ) {
				BMagniv_Wolt_Log::info( 'תור סנכרון ריק, מדלג' );
				return;
			}

			// Log detailed info about what's in the queue
			$queue_details = array();
			foreach ( $queue as $product_id ) {
				$product = wc_get_product( $product_id );
				if ( $product ) {
					$queue_details[] = array(
						'id'          => $product_id,
						'name'        => $product->get_name(),
						'type'        => $product->get_type(),
						'sku'         => $product->get_sku(),
						'price'       => (float) $product->get_price(),
						'stock'       => $product->get_stock_quantity(),
						'in_stock'    => $product->is_in_stock(),
						'variations'  => $product->is_type( 'variable' ) ? count( $product->get_available_variations() ) : 0,
					);
				}
			}

			BMagniv_Wolt_Log::info( 'מתחיל עיבוד תור סנכרון', array(
				'count'         => count( $queue ),
				'products'      => $queue_details,
				'production'    => self::is_production(),
			) );

			$venues = BMagniv_Wolt_Store::venues( true );
			if ( empty( $venues ) ) {
				BMagniv_Wolt_Log::error( 'אין חנויות מחוברות לסנכרון' );
				return;
			}

			$successfully_synced = array();

			// Process each venue
			foreach ( $venues as $venue ) {
				$venue_synced = self::sync_products_to_venue( $venue->wolt_venue_id, $queue );
				if ( is_array( $venue_synced ) ) {
					$successfully_synced = array_merge( $successfully_synced, $venue_synced );
				}
			}

			// Only remove successfully synced items from queue
			if ( ! empty( $successfully_synced ) ) {
				$queue = array_values( array_diff( $queue, $successfully_synced ) );
				update_option( 'bmagniv_wolt_sync_queue', $queue, false );
				BMagniv_Wolt_Log::info( 'עיבוד תור סנכרון הושלם', array(
					'total' => count( $queue ) + count( $successfully_synced ),
					'synced' => count( $successfully_synced ),
					'remaining' => count( $queue ),
				) );
			} else {
				BMagniv_Wolt_Log::warning( 'סנכרון לא הצליח, התור נשאר ללא שינוי', array( 'queue_size' => count( $queue ) ) );
			}
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'process_batch' ) );
		}
	}

	/**
	 * Check if we're in production mode for menu sync.
	 *
	 * @return bool
	 */
	private static function is_production() {
		return BMagniv_Wolt_Config::is_sync_production_mode();
	}

	/**
	 * Sync queued products to a specific venue.
	 * Returns array of successfully synced product IDs.
	 *
	 * @param string $venue_id
	 * @param array  $product_ids
	 * @return array
	 */
	private static function sync_products_to_venue( $venue_id, $product_ids ) {
		$is_production = self::is_production();

		// Build detailed log of what we're about to sync
		$sync_details = array(
			'venue'         => $venue_id,
			'production'    => $is_production,
			'product_count' => count( $product_ids ),
			'items'         => array(),
		);

		foreach ( $product_ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			$external_id = BMagniv_Wolt_Helpers::get_product_external_id( $product );
			$wc_price = (float) $product->get_price();
			$wolt_price = BMagniv_Wolt_Helpers::calculate_wolt_price( $wc_price );
			$stock = $product->get_stock_quantity();
			$manage_stock = $product->get_manage_stock();
			$in_stock = $product->is_in_stock();

			// For products without stock management, don't send quantity (0), only in_stock
			$quantity = $manage_stock && null !== $stock ? max( 0, (int) $stock ) : null;

			$sync_details['items'][] = array(
				'product_id'    => $product_id,
				'name'          => $product->get_name(),
				'type'          => $product->get_type(),
				'sku'           => $product->get_sku(),
				'external_id'   => $external_id,
				'wc_price'      => $wc_price,
				'wolt_price'    => $wolt_price,
				'stock'         => $stock,
				'quantity'      => $quantity,
				'manage_stock'  => $manage_stock,
				'in_stock'      => $in_stock,
				'variations'    => $product->is_type( 'variable' ) ? count( $product->get_available_variations() ) : 0,
			);
		}

		if ( ! $is_production ) {
			BMagniv_Wolt_Log::info( '[DRY RUN] מצב בדיקה - מה היה נשלח לוולט', $sync_details );
			return array();
		}

		BMagniv_Wolt_Log::info( 'שולח עדכונים לוולט (Production)', $sync_details );

		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			BMagniv_Wolt_Log::error( 'אין טוקן פעיל לסנכרון', array( 'venue' => $venue_id ) );
			return array();
		}

		$price_patches = array();
		$inventory_patches = array();

		foreach ( $product_ids as $product_id ) {
			try {
				$product = wc_get_product( $product_id );
				if ( ! $product ) {
					continue;
				}

				$external_id = BMagniv_Wolt_Helpers::get_product_external_id( $product );
				$wc_price = (float) $product->get_price();
				$stock = $product->get_stock_quantity();
				$manage_stock = $product->get_manage_stock();
				$in_stock = $product->is_in_stock();

				// Build price patch (minor units) - always send price
				$price_patches[] = BMagniv_Wolt_Helpers::build_price_patch( $external_id, $wc_price );

				// Build inventory patch - only send quantity if stock is managed
				$quantity = $manage_stock && null !== $stock ? max( 0, (int) $stock ) : null;
				$inventory_patches[] = BMagniv_Wolt_Helpers::build_inventory_patch( $external_id, $quantity, $in_stock );

			} catch ( Exception $e ) {
				BMagniv_Wolt_Log::exception( $e, array( 'product_id' => $product_id, 'venue' => $venue_id ) );
			}
		}

		$successfully_synced = array();

		// Send in batches of 100 (Wolt API limit)
		$batch_size = 100;

		// Send price updates in batches
		if ( ! empty( $price_patches ) ) {
			for ( $i = 0; $i < count( $price_patches ); $i += $batch_size ) {
				$batch = array_slice( $price_patches, $i, $batch_size );
				$price_result = self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/items', array( 'data' => $batch ), 'price' );
				if ( $price_result ) {
					$successfully_synced = array_merge( $successfully_synced, array_column( $batch, 'external_id' ) );
				}
			}
		}

		// Send inventory updates in batches
		if ( ! empty( $inventory_patches ) ) {
			for ( $i = 0; $i < count( $inventory_patches ); $i += $batch_size ) {
				$batch = array_slice( $inventory_patches, $i, $batch_size );
				$inventory_result = self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/items/inventory', array( 'data' => $batch ), 'inventory' );
				if ( $inventory_result ) {
					$successfully_synced = array_merge( $successfully_synced, array_column( $batch, 'external_id' ) );
				}
			}
		}

		// Map external_ids back to product_ids for queue removal
		$successfully_synced_products = array();
		foreach ( $product_ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$external_id = BMagniv_Wolt_Helpers::get_product_external_id( $product );
				if ( in_array( $external_id, $successfully_synced, true ) ) {
					$successfully_synced_products[] = $product_id;
				}
			}
		}

		return $successfully_synced_products;
	}

	/**
	 * Send PATCH request to Wolt API.
	 *
	 * @param string $venue_id
	 * @param string $path
	 * @param array  $body
	 * @param string $type
	 * @return bool
	 */
	private static function send_patch( $venue_id, $path, $body, $type ) {
		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			return false;
		}

		$r = wp_remote_post(
			BMagniv_Wolt_Config::host( 'api' ) . $path,
			array(
				'method'  => 'PATCH',
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $r ) ) {
			BMagniv_Wolt_Log::error( "שליחת {$type} נכשלה", array( 'venue' => $venue_id, 'error' => $r->get_error_message() ) );
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$response = wp_remote_retrieve_body( $r );

		if ( $code >= 200 && $code < 300 ) {
			BMagniv_Wolt_Log::info( "עדכון {$type} נשלח בהצלחה", array( 'venue' => $venue_id, 'http' => $code, 'items' => count( $body['data'] ) ) );
			return true;
		}

		BMagniv_Wolt_Log::error( "שליחת {$type} החזירה שגיאה", array( 'venue' => $venue_id, 'http' => $code, 'response' => substr( $response, 0, 1000 ) ) );
		return false;
	}

	/**
	 * Full menu push is DEPRECATED - Wolt creates items, we only update price/stock via PATCH.
	 * This method is kept for reference but should not be used.
	 *
	 * @param string $venue_id
	 * @return bool
	 * @deprecated
	 */
	public static function push_full_menu( $venue_id ) {
		BMagniv_Wolt_Log::warning( 'push_full_menu is deprecated - Wolt creates items via their UI, we only sync price/stock via PATCH', array( 'venue' => $venue_id ) );
		return false;
	}

	/**
	 * Admin action for manual menu sync (batch only).
	 */
	public static function action_sync_menu() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_sync_menu' );

		$venue_id = isset( $_POST['venue'] ) ? sanitize_text_field( wp_unslash( $_POST['venue'] ) ) : '';
		$type     = isset( $_POST['sync_type'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_type'] ) ) : 'batch';

		try {
			$ok = false;
			if ( 'batch' === $type && $venue_id ) {
				$queue = get_option( 'bmagniv_wolt_sync_queue', array() );
				self::sync_products_to_venue( $venue_id, $queue );
				$ok = true;
			}

			$msg = $ok ? 'menu_sync_ok' : 'menu_sync_failed';
			wp_safe_redirect( add_query_arg( array( 'page' => 'bmagniv-wolt', 'wolt_msg' => $msg ), admin_url( 'admin.php' ) ) );
			exit;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'action_sync_menu' ) );
			wp_safe_redirect( add_query_arg( array( 'page' => 'bmagniv-wolt', 'wolt_msg' => 'menu_sync_failed' ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}
}