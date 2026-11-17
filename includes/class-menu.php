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
	 *
	 * IMPORTANT: we hook every WooCommerce product-save path that can change
	 * price or quantity, because a Wolt sync must be queued for each of them.
	 */
	public static function init() {
		// Stock quantity / status changes (stock hooks pass a WC_Product for _set_stock
		// and ($product_id, $status, $product) for _set_stock_status).
		add_action( 'woocommerce_product_set_stock', function ( $product ) {
			self::queue_product_update( $product, 'woocommerce_product_set_stock' );
		} );
		add_action( 'woocommerce_product_set_stock_status', function ( $product_id, $status, $product ) {
			self::queue_product_update( $product ? $product : $product_id, 'woocommerce_product_set_stock_status' );
		}, 10, 3 );
		add_action( 'woocommerce_variation_set_stock', function ( $product ) {
			self::queue_product_update( $product, 'woocommerce_variation_set_stock' );
		} );
		add_action( 'woocommerce_variation_set_stock_status', function ( $product_id, $status, $product ) {
			self::queue_product_update( $product ? $product : $product_id, 'woocommerce_variation_set_stock_status' );
		}, 10, 3 );

		// Every product save: admin edit, quick edit, bulk edit, REST API, import.
		// Fires for price changes, stock changes and any other save.
		add_action( 'woocommerce_new_product', function ( $product_id, $product ) {
			self::queue_product_update( $product ? $product : $product_id, 'woocommerce_new_product' );
		}, 10, 2 );
		add_action( 'woocommerce_update_product', function ( $product_id, $product ) {
			self::queue_product_update( $product ? $product : $product_id, 'woocommerce_update_product' );
		}, 10, 2 );
		add_action( 'woocommerce_new_product_variation', function ( $variation_id, $variation ) {
			self::queue_product_update( $variation ? $variation : $variation_id, 'woocommerce_new_product_variation' );
		}, 10, 2 );
		add_action( 'woocommerce_update_product_variation', function ( $variation_id, $variation ) {
			self::queue_product_update( $variation ? $variation : $variation_id, 'woocommerce_update_product_variation' );
		}, 10, 2 );

		// Fires inside the data store after props were persisted, with the exact list
		// of changed props (price, regular_price, sale_price, stock_quantity...).
		// Best debug point: logs precisely WHICH fields changed, and queues when
		// a price or stock prop was among them.
		add_action( 'woocommerce_product_object_updated_props', function ( $product, $changed_props ) {
			self::queue_on_changed_props( $product, $changed_props );
		}, 10, 2 );

		// Cron for batch processing every 10 minutes
		add_action( 'bmagniv_wolt_batch_sync', array( __CLASS__, 'process_batch' ) );

		// Admin action for manual sync
		add_action( 'admin_post_bmagniv_wolt_sync_menu', array( __CLASS__, 'action_sync_menu' ) );
	}

	/**
	 * Props that require a Wolt sync when changed on a product save.
	 */
	private static function sync_trigger_props() {
		return array( 'price', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'stock_quantity', 'stock_status', 'manage_stock', 'manage_stock_status', 'low_stock_amount' );
	}

	/**
	 * Called after the data store persisted a product. Logs the changed props and
	 * queues the product for Wolt sync when a price/stock prop is among them.
	 *
	 * @param WC_Product $product
	 * @param array      $changed_props
	 */
	public static function queue_on_changed_props( $product, $changed_props ) {
		try {
			if ( ! $product instanceof WC_Product || empty( $changed_props ) || ! is_array( $changed_props ) ) {
				return;
			}

			$triggers = array_intersect( self::sync_trigger_props(), $changed_props );

			BMagniv_Wolt_Log::debug( '[DEBUG] product props שונו בשמירה', array(
				'hook'           => 'woocommerce_product_object_updated_props',
				'product_id'     => $product->get_id(),
				'type'           => $product->get_type(),
				'status'         => $product->get_status(),
				'changed_props'  => array_values( $changed_props ),
				'sync_triggers'  => array_values( $triggers ),
			) );

			// Queue regardless of which props changed (covers any price/qty path),
			// but the log above shows exactly which fields triggered it.
			self::queue_product_update( $product, 'woocommerce_product_object_updated_props' );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'queue_on_changed_props' ) );
		}
	}

	/**
	 * Queue a product for batch sync to Wolt.
	 * Every published product whose price or quantity was updated MUST end up here.
	 * Variations also queue their parent product.
	 *
	 * @param int|WC_Product $product_id_or_product
	 * @param string         $source Hook that triggered the queue.
	 * @return bool True when the product qualifies for sync and is in the queue.
	 */
	public static function queue_product_update( $product_id_or_product, $source = 'unknown' ) {
		try {
			// Resolve the product object from id or object.
			if ( $product_id_or_product instanceof WC_Product ) {
				$product    = $product_id_or_product;
				$product_id = $product->get_id();
			} else {
				$product_id = (int) $product_id_or_product;
				$product    = $product_id ? wc_get_product( $product_id ) : false;
			}

			if ( ! $product_id || ! $product ) {
				BMagniv_Wolt_Log::debug( '[DEBUG] ניסיון הוספה לתור נכשל - מוצר לא נמצא', array(
					'source' => $source,
					'input'  => is_object( $product_id_or_product ) ? get_class( $product_id_or_product ) : $product_id_or_product,
				) );
				return false;
			}

			$is_variation = $product->is_type( 'variation' );

			// For variations, publication is determined by the PARENT product,
			// and we queue BOTH the variation (its own SKU/price/stock in Wolt) and the parent.
			$status_product = $product;
			$ids_to_queue   = array( $product_id );
			if ( $is_variation ) {
				$parent = wc_get_product( $product->get_parent_id() );
				if ( $parent ) {
					$status_product = $parent;
					$ids_to_queue[] = $parent->get_id();
				}
			}

			$status = $status_product->get_status();

			// Full debug snapshot: what was updated and why it will/won't sync.
			$stock = $product->get_stock_quantity();
			$debug_context = array(
				'hook'            => $source,
				'product_id'      => $product_id,
				'type'            => $product->get_type(),
				'status'          => $status,
				'parent_id'       => $is_variation ? $product->get_parent_id() : 0,
				'sku'             => $product->get_sku(),
				'wc_price'        => (float) $product->get_price(),
				'regular_price'   => (float) $product->get_regular_price(),
				'sale_price'      => $product->get_sale_price() !== '' ? (float) $product->get_sale_price() : null,
				'stock_quantity'  => $stock,
				'manage_stock'    => $product->get_manage_stock(),
				'stock_status'    => $product->get_stock_status(),
				'is_published'    => ( 'publish' === $status ),
			);

			// Only PUBLISHED products go to the Wolt sync queue.
			if ( 'publish' !== $status ) {
				$debug_context['queued'] = false;
				$debug_context['reason'] = 'product not published (status: ' . $status . ')';
				BMagniv_Wolt_Log::debug( '[DEBUG] מוצר לא נכנס לתור סנכרון - לא מפורסם', $debug_context );
				return false;
			}

			// Deduplicate against the existing queue.
			$queue  = get_option( 'bmagniv_wolt_sync_queue', array() );
			if ( ! is_array( $queue ) ) {
				$queue = array();
			}

			$added   = array();
			$skipped = array();
			foreach ( $ids_to_queue as $id ) {
				if ( ! in_array( $id, $queue, true ) ) {
					$queue[] = $id;
					$added[] = $id;
				} else {
					$skipped[] = $id;
				}
			}

			if ( ! empty( $added ) ) {
				update_option( 'bmagniv_wolt_sync_queue', array_values( $queue ), false );
			}

			$debug_context['queued']           = true;
			$debug_context['added_to_queue']   = $added;
			$debug_context['already_in_queue'] = $skipped;
			$debug_context['queue_size']       = count( $queue );

			if ( ! empty( $added ) ) {
				$debug_context['will_sync'] = 'yes - product will be synced to Wolt via API (batch cron every 10 minutes)';
				BMagniv_Wolt_Log::info( 'מוצר נוסף לתור סנכרון (עדכון מחיר/מלאי)', $debug_context );
			} else {
				$debug_context['will_sync'] = 'already in queue - will be picked up by the next batch run';
				BMagniv_Wolt_Log::debug( '[DEBUG] מוצר כבר נמצא בתור סנכרון', $debug_context );
			}

			return true;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'queue_product_update', 'source' => $source ) );
			return false;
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
			'sync_mode'     => $is_production ? 'production (actually sends PATCH to Wolt)' : 'dry-run (does NOT send)',
			'wolt_env'      => BMagniv_Wolt_Config::env(),
			'product_count' => count( $product_ids ),
			'items'         => array(),
		);

		foreach ( $product_ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				BMagniv_Wolt_Log::debug( '[DEBUG] sync_products_to_venue - מוצר בתור לא נמצא במערכת', array(
					'venue'      => $venue_id,
					'product_id' => $product_id,
				) );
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

		BMagniv_Wolt_Log::info( 'שולח עדכונים לוולט (מצב סנכרון ייצור דלוק - שליחה אמיתית)', $sync_details );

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

				BMagniv_Wolt_Log::debug( '[DEBUG] בונה PATCH לוולט', array(
					'venue'       => $venue_id,
					'product_id'  => $product_id,
					'type'        => $product->get_type(),
					'external_id' => $external_id,
					'wc_price'    => $wc_price,
					'stock'       => $stock,
					'manage_stock'=> $manage_stock,
					'in_stock'    => $in_stock,
				) );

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
			BMagniv_Wolt_Log::debug( '[DEBUG] PATCH WP_Error מלא', array( 'type' => $type, 'venue' => $venue_id, 'path' => $path, 'item_count' => isset( $body['data'] ) ? count( $body['data'] ) : 0 ) );
			return false;
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$response = wp_remote_retrieve_body( $r );

		if ( $code >= 200 && $code < 300 ) {
			BMagniv_Wolt_Log::info( "עדכון {$type} נשלח בהצלחה", array( 'venue' => $venue_id, 'http' => $code, 'items' => count( $body['data'] ) ) );
			BMagniv_Wolt_Log::debug( '[DEBUG] PATCH התקבל בוולט', array(
				'type'         => $type,
				'venue'        => $venue_id,
				'path'         => $path,
				'http'         => $code,
				'external_ids' => array_column( $body['data'], 'external_id' ),
				'response'     => substr( $response, 0, 500 ),
			) );
			return true;
		}

		BMagniv_Wolt_Log::error( "שליחת {$type} החזירה שגיאה", array( 'venue' => $venue_id, 'http' => $code, 'response' => substr( $response, 0, 1000 ) ) );
		BMagniv_Wolt_Log::debug( '[DEBUG] PATCH נדחה', array( 'type' => $type, 'venue' => $venue_id, 'path' => $path, 'http' => $code, 'sent_external_ids' => array_column( $body['data'], 'external_id' ) ) );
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
	 * Fetch the current menu snapshot from Wolt.
	 *
	 * GET /v2/venues/{id}/menu returns a `resource_url` that must be polled until
	 * status is READY, then the menu document (with all items) is available.
	 *
	 * @param string $venue_id
	 * @return array{ok: bool, message: string, items: array|null}
	 */
	public static function get_menu_snapshot( $venue_id ) {
		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			BMagniv_Wolt_Log::error( 'קריאת תפריט וולט - אין טוקן פעיל', array( 'venue' => $venue_id ) );
			return array( 'ok' => false, 'message' => 'אין טוקן פעיל לחנות', 'items' => null );
		}

		// Step 1: request a menu snapshot.
		$r = wp_remote_get(
			BMagniv_Wolt_Config::host( 'api' ) . '/v2/venues/' . rawurlencode( $venue_id ) . '/menu',
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'message' => 'שגיאת רשת: ' . $r->get_error_message(), 'items' => null );
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		$resource_url = isset( $body['resource_url'] ) ? $body['resource_url'] : '';

		if ( ! ( $code >= 200 && $code < 300 ) || ! $resource_url ) {
			BMagniv_Wolt_Log::debug( '[DEBUG] GET menu נדחה', array(
				'venue' => $venue_id,
				'http'  => $code,
				'body'  => substr( (string) wp_remote_retrieve_body( $r ), 0, 500 ),
			) );
			return array( 'ok' => false, 'message' => 'HTTP ' . $code . ': ' . substr( (string) wp_remote_retrieve_body( $r ), 0, 300 ), 'items' => null );
		}

		BMagniv_Wolt_Log::debug( '[DEBUG] GET menu התקבל, ממתין לסנפשוט', array(
			'venue'        => $venue_id,
			'request_id'   => isset( $body['request_id'] ) ? $body['request_id'] : '',
			'resource_url' => substr( $resource_url, 0, 120 ) . '...',
		) );

		// Step 2: poll the resource_url until READY (max 8 attempts, 2s apart).
		// IMPORTANT: do NOT send an Authorization header here - the S3 URL is
		// already pre-signed, and S3 rejects requests that carry BOTH a query
		// signature and an Authorization header ("Only one auth mechanism allowed").
		for ( $i = 0; $i < 8; $i++ ) {
			sleep( 2 );

			$poll = wp_remote_get( $resource_url, array(
				'timeout' => 30,
				'headers' => array(
					'Accept' => 'application/json',
				),
			) );

			if ( is_wp_error( $poll ) ) {
				return array( 'ok' => false, 'message' => 'שגיאת רשת בבדיקת סנפשוט: ' . $poll->get_error_message(), 'items' => null );
			}

			$poll_code = (int) wp_remote_retrieve_response_code( $poll );
			$poll_raw  = wp_remote_retrieve_body( $poll );
			$poll_body = json_decode( $poll_raw, true );
			$status    = ( is_array( $poll_body ) && isset( $poll_body['status'] ) ) ? $poll_body['status'] : '';

			BMagniv_Wolt_Log::debug( '[DEBUG] poll menu snapshot', array(
				'venue'   => $venue_id,
				'attempt' => $i + 1,
				'http'    => $poll_code,
				'status'  => $status,
				'body'    => ( '' === $status || 'PENDING' === $status ) ? substr( $poll_raw, 0, 300 ) : '',
			) );

			if ( $poll_code < 200 || $poll_code >= 300 ) {
				return array( 'ok' => false, 'message' => 'קריאת סנפשוט התפריט נכשלה (HTTP ' . $poll_code . '): ' . substr( $poll_raw, 0, 300 ), 'items' => null );
			}

			if ( 'ERROR' === $status ) {
				return array( 'ok' => false, 'message' => 'וולט החזיר שגיאה בבקשת התפריט: ' . ( is_array( $poll_body ) && isset( $poll_body['error'] ) ? $poll_body['error'] : 'unknown' ), 'items' => null );
			}

			if ( 'READY' === $status && ! empty( $poll_body['menu']['items'] ) ) {
				return array( 'ok' => true, 'message' => 'READY', 'items' => $poll_body['menu']['items'] );
			}
		}

		return array( 'ok' => false, 'message' => 'פג זמן ההמתנה לתפריט וולט (status PENDING) - נסה שוב בעוד רגע. בדוק את הלוג לפרטי התשובה המלאים.', 'items' => null );
	}

	/**
	 * Fetch the current state of a single item from Wolt's live menu.
	 *
	 * Wolt's PATCH /venues/{id}/items returns 202 (accepted, processed asynchronously)
	 * with no body - and it only UPDATES items that already exist on Wolt's menu
	 * (matched by external_id/sku/gtin). So if the item is not on Wolt's menu,
	 * the 202-accepted PATCH silently does nothing. This method verifies the item
	 * exists and reports its live state.
	 *
	 * @param string $venue_id
	 * @param string $external_id Item external_id or SKU (e.g. the product SKU).
	 * @return array{ok: bool, message: string}
	 */
	public static function fetch_venue_item( $venue_id, $external_id ) {
		$external_id = (string) $external_id;

		$snap = self::get_menu_snapshot( $venue_id );
		if ( ! $snap['ok'] ) {
			return array( 'ok' => false, 'message' => $snap['message'] );
		}

		// Step 3: find our item by external_id or SKU.
		foreach ( $snap['items'] as $item ) {
			$item_external = isset( $item['product']['external_id'] ) ? (string) $item['product']['external_id'] : '';
			$item_sku      = isset( $item['product']['sku'] ) ? (string) $item['product']['sku'] : '';

			if ( $item_external === $external_id || ( '' !== $item_sku && $item_sku === $external_id ) ) {
				$price_minor = isset( $item['price'] ) ? (int) $item['price'] : null;

				$result = array(
					'external_id'    => $item_external,
					'sku'            => $item_sku,
					'name'           => isset( $item['product']['name'][0]['value'] ) ? $item['product']['name'][0]['value'] : '',
					'price_minor'    => $price_minor,
					'price_major'    => null !== $price_minor ? round( $price_minor / 100, 2 ) : null,
					'enabled'        => isset( $item['enabled']['enabled'] ) ? (bool) $item['enabled']['enabled'] : null,
					'inventory_mode' => isset( $item['inventory_mode'] ) ? $item['inventory_mode'] : '',
				);

				BMagniv_Wolt_Log::debug( '[DEBUG] מצב מוצר מול וולט', array( 'venue' => $venue_id, 'item' => $result ) );

				return array(
					'ok' => true,
					'message' => sprintf(
						'נמצא בוולט: %s | מחיר: %s (minor: %s) | enabled: %s | inventory_mode: %s',
						$result['name'] ? $result['name'] : $external_id,
						null !== $result['price_major'] ? $result['price_major'] : '?',
						null !== $price_minor ? $price_minor : '?',
						null === $result['enabled'] ? '?' : ( $result['enabled'] ? 'true' : 'false' ),
						$result['inventory_mode'] ? $result['inventory_mode'] : '-'
					),
				);
			}
		}

		// Not found: dump the identifiers of every item on Wolt's menu so the
		// mapping (external_id/sku) can be compared and fixed.
		$catalog = array();
		foreach ( $snap['items'] as $item ) {
			$catalog[] = array(
				'external_id' => isset( $item['product']['external_id'] ) ? (string) $item['product']['external_id'] : '',
				'sku'         => isset( $item['product']['sku'] ) ? (string) $item['product']['sku'] : '',
				'name'        => isset( $item['product']['name'][0]['value'] ) ? $item['product']['name'][0]['value'] : '',
				'price_minor' => isset( $item['price'] ) ? (int) $item['price'] : null,
			);
		}

		BMagniv_Wolt_Log::debug( '[DEBUG] הפריט לא נמצא בוולט - רשימת כל הפריטים בתפריט (מזהים + מחירים)', array(
			'venue'        => $venue_id,
			'searched_for' => $external_id,
			'items_count'  => count( $catalog ),
			'items'        => $catalog,
		) );

		return array(
			'ok'      => false,
			'message' => 'הפריט ' . $external_id . ' לא נמצא בתפריט וולט (' . count( $catalog ) . ' פריטים בתפריט). PATCH מוולט מעדכן רק פריטים שכבר קיימים בתפריט - יש לוודא שהפריט נוצר בוולט עם external_id/SKU זהה. ראה לוג דיבוג לרשימת המזהים בתפריט.',
		);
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