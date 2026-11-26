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
				// Log each product's "already in queue" state ONCE per request -
				// multiple hooks fire for the same save and would duplicate this line.
				static $already_logged = array();
				if ( ! in_array( $product_id, $already_logged, true ) ) {
					$already_logged[] = $product_id;
					$debug_context['will_sync'] = 'already in queue - will be picked up by the next batch run';
					BMagniv_Wolt_Log::debug( '[DEBUG] מוצר כבר נמצא בתור סנכרון', $debug_context );
				}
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

			// Light start log - the full item data is logged once in the
			// sync summary ('סיכום סנכרון לוולט - נתיב מלא') to keep the log clean.
			BMagniv_Wolt_Log::info( 'מתחיל עיבוד תור סנכרון', array(
				'count'       => count( $queue ),
				'product_ids' => $queue,
				'sync_mode'   => self::is_production() ? 'production (actually sends PATCH to Wolt)' : 'dry-run (does NOT send)',
				'wolt_env'    => BMagniv_Wolt_Config::env(),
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

			// Skip variation products: Wolt uses the parent product ID as SKU,
			// so variation inventory/price patches would not match any Wolt item.
			// Variable (parent) products handle everything: price comes from the
			// parent, stock is aggregated from variations below.
			if ( $product->is_type( 'variation' ) ) {
				continue;
			}

			// For variable products, stock is managed at the variation level,
			// not the parent. Wolt uses the parent product ID as SKU, so we
			// must aggregate stock from all variations that manage stock and
			// apply it to the parent product's inventory sync.
			if ( $product->is_type( 'variable' ) ) {
				$variations = $product->get_available_variations();
				$total_stock = 0;
				$any_manage_stock = false;
				$any_in_stock = false;
				foreach ( $variations as $variation_data ) {
					$variation = wc_get_product( $variation_data['variation_id'] );
					if ( ! $variation ) {
						continue;
					}
					if ( $variation->get_manage_stock() ) {
						$any_manage_stock = true;
						$var_stock = $variation->get_stock_quantity();
						if ( null !== $var_stock ) {
							$total_stock += (int) $var_stock;
						}
					}
					if ( $variation->is_in_stock() ) {
						$any_in_stock = true;
					}
				}
				$manage_stock = $any_manage_stock;
				$stock = $any_manage_stock ? $total_stock : null;
				$quantity = $any_manage_stock ? max( 0, (int) $total_stock ) : null;
				$in_stock = $any_in_stock;
			} else {
				$stock = $product->get_stock_quantity();
				$manage_stock = $product->get_manage_stock();
				$in_stock = $product->is_in_stock();
				$quantity = $manage_stock && null !== $stock ? max( 0, (int) $stock ) : null;
			}

			$external_id = BMagniv_Wolt_Helpers::get_product_external_id( $product );
			$wc_price = (float) $product->get_price();
			$wolt_price = BMagniv_Wolt_Helpers::calculate_wolt_price( $wc_price );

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

		// Validate identifiers against Wolt's live menu for every product:
		// 1) match by WC product SKU; 2) if not found, match by WC product ID;
		// 3) compare the item title to confirm it is the same item.
		// Unresolved products are NOT sent (Wolt PATCH silently ignores external_ids
		// that don't match any item on the menu).
		$id_map = self::resolve_external_ids( $venue_id, $product_ids );

		$resolved_items = array();
		foreach ( $sync_details['items'] as $k => $detail ) {
			$pid = $detail['product_id'];
			$resolution = isset( $id_map[ $pid ] ) ? $id_map[ $pid ] : null;
			$detail['wolt_external_id'] = $resolution ? $resolution['external_id'] : null;
			$detail['match_by']         = $resolution ? $resolution['match_by'] : 'NOT_FOUND';
			$detail['title_match']      = $resolution ? $resolution['title_match'] : null;
			$sync_details['items'][ $k ] = $detail;
			if ( $resolution ) {
				$resolved_items[ $pid ] = true;
			}
		}
		$sync_details['resolved_count']          = count( $resolved_items );
		$sync_details['unresolved_product_ids']  = array_values( array_diff( $product_ids, array_keys( $resolved_items ) ) );

		if ( ! $is_production ) {
			BMagniv_Wolt_Log::info( '[DRY RUN] מצב בדיקה - מה היה נשלח לוולט', $sync_details );
			return array();
		}

		if ( empty( $resolved_items ) ) {
			BMagniv_Wolt_Log::warning( 'אף מוצר בתור לא זוהה בתפריט וולט - לא נשלח כלום', $sync_details );
			return array();
		}

		BMagniv_Wolt_Log::info( 'שולח עדכונים לוולט (מצב סנכרון ייצור דלוק - שליחה אמיתית)', $sync_details );

		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			BMagniv_Wolt_Log::error( 'אין טוקן פעיל לסנכרון', array( 'venue' => $venue_id ) );
			return array();
		}

		$price_patches = array();
		$price_patch_products = array();
		$option_value_patches = array();
		$option_value_patch_products = array();
		$inventory_patches = array();
		$inventory_patch_products = array();
		$item_summaries = array(); // full sync path per item, for the final summary log

		foreach ( $sync_details['items'] as $detail ) {
			try {
				$pid = $detail['product_id'];
				if ( ! isset( $resolved_items[ $pid ] ) ) {
					continue; // unresolved - Wolt would silently ignore it
				}

				$product = wc_get_product( $pid );
				if ( ! $product ) {
					continue;
				}

				$price_minor = BMagniv_Wolt_Helpers::to_minor_units( $detail['wolt_price'] );

				if ( $product->is_type( 'variable' ) ) {
					// Variable product: Wolt requires variant management via Options API,
					// not the Items API. Send each variation as an option value.
					// 'enabled' controls visibility per Wolt spec (NOT 'in_stock').
					$variations = $product->get_available_variations();
					foreach ( $variations as $variation_data ) {
						$variation = wc_get_product( $variation_data['variation_id'] );
						if ( ! $variation ) {
							continue;
						}

						$variation_id   = $variation_data['variation_id'];
						$variation_sku  = $variation->get_sku();
						$variation_price_wolt = BMagniv_Wolt_Helpers::calculate_wolt_price( (float) $variation->get_price() );
						$variation_price_minor = BMagniv_Wolt_Helpers::to_minor_units( $variation_price_wolt );
						$variation_in_stock = $variation->is_in_stock();
						$variation_stock    = $variation->get_stock_quantity();

						// Use variation SKU as external_data if available, otherwise variation ID.
						$external_id = $variation_sku ? (string) $variation_sku : (string) $variation_id;

						$option_value_patches[] = array(
							'external_data' => $external_id,
							'enabled'       => (bool) $variation_in_stock,
							'price'         => $variation_price_minor,
						);
						$option_value_patch_products[] = $variation_id;

						// Inventory patch for variations that manage stock.
						if ( $variation->managing_stock() && null !== $variation_stock ) {
							$inventory_patch = array(
								'sku'       => $external_id,
								'inventory' => max( 0, (int) $variation_stock ),
							);
							$inventory_patches[] = $inventory_patch;
							$inventory_patch_products[] = $variation_id;
						}
					}

					$item_summaries[ $pid ] = array(
						'product_id'    => $pid,
						'name'          => $detail['name'],
						'sku'           => $detail['sku'],
						'wolt_sku'      => $pid,
						'wc_sku'        => $detail['sku'],
						'match_by'      => $detail['match_by'],
						'title_match'   => $detail['title_match'],
						'wc_price'      => $detail['wc_price'],
						'wolt_price'    => $detail['wolt_price'],
						'price_minor'   => $price_minor,
						'quantity'      => $detail['quantity'],
						'in_stock'      => $detail['in_stock'],
						'type'          => 'variable',
						'variation_count' => count( $product->get_available_variations() ),
					);

					BMagniv_Wolt_Log::debug( '[DEBUG] בונה OPTIONS PATCH לוולט (מוצר משתנה)', array(
						'venue'          => $venue_id,
						'product_id'     => $pid,
						'type'           => 'variable',
						'match_by'       => $detail['match_by'],
						'variation_count'=> count( $product->get_available_variations() ),
					) );
				} else {
					// Simple product: send via Items API.
					// 'enabled' controls visibility per Wolt spec (NOT 'in_stock').
					$price_patches[] = array(
						'sku'     => $pid,
						'price'   => $price_minor,
						'enabled' => (bool) $detail['in_stock'],
					);
					$price_patch_products[] = $pid;

					// Build inventory patch.
					// Only send inventory for products that actually manage stock.
					if ( $detail['manage_stock'] && null !== $detail['quantity'] ) {
						$inventory_patch = array(
							'sku'       => $pid,
							'inventory' => max( 0, (int) $detail['quantity'] ),
						);
						$inventory_patches[] = $inventory_patch;
						$inventory_patch_products[] = $pid;
					}

					$item_summaries[ $pid ] = array(
						'product_id'    => $pid,
						'name'          => $detail['name'],
						'sku'           => $detail['sku'],
						'wolt_sku'      => $pid,   // sent as 'sku' in payload
						'wc_sku'        => $detail['sku'], // WC product SKU (not sent in payload)
						'match_by'      => $detail['match_by'],
						'title_match'   => $detail['title_match'],
						'wc_price'      => $detail['wc_price'],
						'wolt_price'    => $detail['wolt_price'],
						'price_minor'   => $price_minor,
						'quantity'      => $detail['quantity'],
						'in_stock'      => $detail['in_stock'],
						'type'          => 'simple',
					);

					// One consolidated debug line per item with the full patch data.
					BMagniv_Wolt_Log::debug( '[DEBUG] בונה PATCH לוולט', array(
						'venue'       => $venue_id,
						'product_id'  => $pid,
						'type'        => 'simple',
						'sku'         => $pid,
						'wc_sku'      => $detail['sku'],
						'match_by'    => $detail['match_by'],
						'wc_price'    => $detail['wc_price'],
						'wolt_price'  => $detail['wolt_price'],
						'price_minor' => $price_minor,
						'stock'       => $detail['stock'],
						'manage_stock'=> $detail['manage_stock'],
						'in_stock'    => $detail['in_stock'],
					) );
				}
			} catch ( Exception $e ) {
				BMagniv_Wolt_Log::exception( $e, array( 'product_id' => $detail['product_id'], 'venue' => $venue_id ) );
			}
		}

		$successfully_synced_products = array();
		$steps = array(); // full response from Wolt for each step

		// Send in batches of 100 (Wolt API limit)
		$batch_size = 100;

		// Send item price updates in batches (simple products only).
		// Wolt rate limit: 1 request per 15 minutes per venue per operation.
		// We batch all changed items into a single data[] array per window.
		if ( ! empty( $price_patches ) ) {
			for ( $i = 0; $i < count( $price_patches ); $i += $batch_size ) {
				$batch = array_slice( $price_patches, $i, $batch_size );
				$batch_products = array_slice( $price_patch_products, $i, $batch_size );
				$result = self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/items', array( 'data' => $batch ), 'items-price' );
				$steps['items-price'][] = array(
					'http' => $result['http'],
					'skus' => array_column( $batch, 'sku' ),
				);
				if ( $result['ok'] ) {
					$successfully_synced_products = array_merge( $successfully_synced_products, $batch_products );
				}
			}
		}

		// Send option value updates in batches (variable product variations via Options API).
		if ( ! empty( $option_value_patches ) ) {
			for ( $i = 0; $i < count( $option_value_patches ); $i += $batch_size ) {
				$batch = array_slice( $option_value_patches, $i, $batch_size );
				$batch_products = array_slice( $option_value_patch_products, $i, $batch_size );
				$result = self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/options/values', array( 'data' => $batch ), 'options-values' );
				$steps['options-values'][] = array(
					'http' => $result['http'],
					'external_data' => array_column( $batch, 'external_data' ),
				);
				if ( $result['ok'] ) {
					$successfully_synced_products = array_merge( $successfully_synced_products, $batch_products );
				}
			}
		}

		// Send inventory updates in batches
		if ( ! empty( $inventory_patches ) ) {
			for ( $i = 0; $i < count( $inventory_patches ); $i += $batch_size ) {
				$batch = array_slice( $inventory_patches, $i, $batch_size );
				$batch_products = array_slice( $inventory_patch_products, $i, $batch_size );
				$result = self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/items/inventory', array( 'data' => $batch ), 'inventory' );
				$steps['inventory'][] = array(
					'http' => $result['http'],
					'skus' => array_column( $batch, 'sku' ),
				);
				if ( $result['ok'] ) {
					$successfully_synced_products = array_merge( $successfully_synced_products, $batch_products );
				}
			}
		}

		// Final sync-path summary: item data + calculated price (with markup) +
		// Wolt's full response for every step.
		BMagniv_Wolt_Log::info( 'סיכום סנכרון לוולט - נתיב מלא', array(
			'venue'              => $venue_id,
			'wolt_env'           => BMagniv_Wolt_Config::env(),
			'items'              => array_values( $item_summaries ),
			'steps'              => $steps,
			'synced_product_ids' => array_values( array_unique( $successfully_synced_products ) ),
		) );

		return array_values( array_unique( $successfully_synced_products ) );
	}

	/**
	 * Normalize a product title for comparison (lowercase, single spaces).
	 */
	private static function normalize_title( $title ) {
		$title = mb_strtolower( trim( (string) $title ) );
		return preg_replace( '/\s+/u', ' ', $title );
	}

	/**
	 * Resolve the external_id to use for each product by validating against
	 * Wolt's live menu:
	 *   1) Match by WC product SKU (against external_id AND sku on Wolt).
	 *   2) If not found, match by the WC product ID.
	 *   3) Compare the item title to confirm it is the same item.
	 *
	 * Products that cannot be resolved are NOT synced - Wolt's PATCH silently
	 * ignores external_ids that don't match any menu item.
	 *
	 * @param string $venue_id
	 * @param array  $product_ids
	 * @return array product_id => array(external_id, match_by, title_match)
	 */
	private static function resolve_external_ids( $venue_id, $product_ids ) {
		$map = array();

		try {
			$snap = self::get_menu_snapshot( $venue_id );

			if ( ! $snap['ok'] ) {
				// Cannot validate right now - fall back to SKU so sync can still run.
				BMagniv_Wolt_Log::warning( 'לא ניתן לאמת מזהי מוצרים מול תפריט וולט - ממשיך עם SKU ללא אימות', array(
					'venue' => $venue_id,
					'error' => $snap['message'],
				) );
				foreach ( $product_ids as $product_id ) {
					$p = wc_get_product( $product_id );
					if ( $p ) {
						$map[ $product_id ] = array(
							'external_id' => BMagniv_Wolt_Helpers::get_product_external_id( $p ),
							'match_by'    => 'unverified-sku-fallback',
							'title_match' => null,
						);
					}
				}
				return $map;
			}

			// Index Wolt's menu items by external_id and by sku.
			$by_external = array();
			$by_sku = array();
			foreach ( $snap['items'] as $item ) {
				$ext = isset( $item['product']['external_id'] ) ? (string) $item['product']['external_id'] : '';
				$sku = isset( $item['product']['sku'] ) ? (string) $item['product']['sku'] : '';
				if ( '' !== $ext ) {
					$by_external[ $ext ] = $item;
				}
				if ( '' !== $sku ) {
					$by_sku[ $sku ] = $item;
				}
			}

			foreach ( $product_ids as $product_id ) {
				$p = wc_get_product( $product_id );
				if ( ! $p ) {
					continue;
				}

				$wc_name = self::normalize_title( $p->get_name() );
				$sku = $p->get_sku();

				// Candidates in priority order: WC SKU first, then WC product ID.
				$candidates = array();
				if ( $sku && (string) $sku !== (string) $product_id ) {
					$candidates[] = array( 'key' => (string) $sku, 'by' => 'sku' );
				}
				$candidates[] = array( 'key' => (string) $product_id, 'by' => 'wc-product-id' );

				foreach ( $candidates as $candidate ) {
					$item = isset( $by_external[ $candidate['key'] ] )
						? $by_external[ $candidate['key'] ]
						: ( isset( $by_sku[ $candidate['key'] ] ) ? $by_sku[ $candidate['key'] ] : null );
					if ( ! $item ) {
						continue;
					}

					$wolt_name = '';
					if ( isset( $item['product']['name'] ) && is_array( $item['product']['name'] ) && ! empty( $item['product']['name'] ) ) {
						$wolt_name = self::normalize_title( $item['product']['name'][0]['value'] );
					}

					$title_match = false;
					if ( '' !== $wolt_name ) {
						if ( $wolt_name === $wc_name ) {
							$title_match = true;
						} else {
							similar_text( $wc_name, $wolt_name, $percent );
							$title_match = $percent >= 75;
						}
					}

					if ( $title_match ) {
						$map[ $product_id ] = array(
							'external_id' => $candidate['key'],
							'match_by'    => $candidate['by'],
							'title_match' => true,
						);
						BMagniv_Wolt_Log::debug( '[DEBUG] מזהה מוצר אומת מול וולט', array(
							'venue'            => $venue_id,
							'product_id'       => $product_id,
							'sku'              => $sku,
							'wolt_external_id' => $candidate['key'],
							'match_by'         => $candidate['by'],
							'wc_name'          => $p->get_name(),
							'wolt_name'        => $wolt_name,
						) );
						break; // resolved on this candidate
					}

					// Found by id/sku but the title doesn't match - probably a
					// different item; try the next candidate (WC product ID).
					BMagniv_Wolt_Log::warning( 'מזהה נמצא בוולט אבל הכותרת לא תואמת - בודק מזהה חלופי', array(
						'venue'      => $venue_id,
						'product_id' => $product_id,
						'sku'        => $sku,
						'candidate'  => $candidate['key'],
						'match_by'   => $candidate['by'],
						'wc_name'    => $p->get_name(),
						'wolt_name'  => $wolt_name,
					) );
				}

				if ( ! isset( $map[ $product_id ] ) ) {
					BMagniv_Wolt_Log::warning( 'המוצר לא נמצא בתפריט וולט לפי SKU ולפי מזהה ווקומרס - לא יישלח', array(
						'venue'      => $venue_id,
						'product_id' => $product_id,
						'sku'        => $sku,
					) );
				}
			}
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'resolve_external_ids', 'venue' => $venue_id ) );
		}

		return $map;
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
	/**
	 * Send PATCH request to Wolt API.
	 *
	 * @param string $venue_id
	 * @param string $path
	 * @param array  $body
	 * @param string $type
	 * @return array{ok: bool, http: int, response: string} Full response from Wolt.
	 */
	private static function send_patch( $venue_id, $path, $body, $type ) {
		$result = array( 'ok' => false, 'http' => 0, 'response' => '' );

		try {
			$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
			if ( ! $token ) {
				BMagniv_Wolt_Log::error( "שליחת {$type} נכשלה - אין טוקן פעיל", array( 'venue' => $venue_id ) );
				$result['response'] = 'no active token';
				return $result;
			}

			$request_url = BMagniv_Wolt_Config::host( 'api' ) . $path;
			$request_body = wp_json_encode( $body );

			$r = wp_remote_post(
				$request_url,
				array(
					'method'  => 'PATCH',
					'timeout' => 30,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
					),
					'body'    => $request_body,
				)
			);

			// Full request + response in ONE log line - meant to be shared with
			// the Wolt development team. The Authorization token is masked;
			// everything else (full URL + full payload) is included.
			$api_log = array(
				'request'  => array(
					'method'  => 'PATCH',
					'url'     => $request_url,
					'headers' => array(
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
						'Authorization' => 'Bearer ***masked***',
					),
					'body'    => $body,
				),
				'venue'    => $venue_id,
				'wolt_env' => BMagniv_Wolt_Config::env(),
			);

			if ( is_wp_error( $r ) ) {
				$result['response'] = 'WP_Error: ' . $r->get_error_message();
				$api_log['response'] = array( 'error' => $result['response'] );
				BMagniv_Wolt_Log::error( "Wolt API PATCH {$type} - שגיאת רשת", $api_log );
				return $result;
			}

			$code = (int) wp_remote_retrieve_response_code( $r );
			$response = (string) wp_remote_retrieve_body( $r );
			$result['http'] = $code;
			$result['response'] = $response;
			$result['ok'] = ( $code >= 200 && $code < 300 );

			$api_log['response'] = array(
				'http'   => $code,
				'reason' => wp_remote_retrieve_response_message( $r ),
				'body'   => $response, // FULL response body
			);

			if ( $result['ok'] ) {
				BMagniv_Wolt_Log::info( "Wolt API PATCH {$type} - HTTP {$code}", $api_log );
			} else {
				BMagniv_Wolt_Log::error( "Wolt API PATCH {$type} - HTTP {$code}", $api_log );
			}
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'send_patch', 'type' => $type, 'venue' => $venue_id ) );
		}

		return $result;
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
		try {
			return self::get_menu_snapshot_raw( $venue_id );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'get_menu_snapshot', 'venue' => $venue_id ) );
			return array( 'ok' => false, 'message' => 'שגיאה בקריאת תפריט: ' . $e->getMessage(), 'items' => null );
		}
	}

	private static function get_menu_snapshot_raw( $venue_id ) {
		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			BMagniv_Wolt_Log::error( 'קריאת תפריט וולט - אין טוקן פעיל', array( 'venue' => $venue_id ) );
			return array( 'ok' => false, 'message' => 'אין טוקן פעיל לחנות', 'items' => null );
		}

		// Step 1: request a menu snapshot.
		$menu_url = BMagniv_Wolt_Config::host( 'api' ) . '/v2/venues/' . rawurlencode( $venue_id ) . '/menu';
		$r = wp_remote_get(
			$menu_url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $r ) ) {
			BMagniv_Wolt_Log::error( 'Wolt API GET menu - שגיאת רשת', array(
				'request'  => array( 'method' => 'GET', 'url' => $menu_url ),
				'response' => array( 'error' => $r->get_error_message() ),
				'venue'    => $venue_id,
				'wolt_env' => BMagniv_Wolt_Config::env(),
			) );
			return array( 'ok' => false, 'message' => 'שגיאת רשת: ' . $r->get_error_message(), 'items' => null );
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$raw_body = (string) wp_remote_retrieve_body( $r );
		$body = json_decode( $raw_body, true );
		$resource_url = isset( $body['resource_url'] ) ? $body['resource_url'] : '';

		// Full request + response in ONE log line (full URL + full body,
		// including the presigned resource_url) - for the Wolt development team.
		BMagniv_Wolt_Log::info( "Wolt API GET menu - HTTP {$code}", array(
			'request'  => array( 'method' => 'GET', 'url' => $menu_url ),
			'response' => array( 'http' => $code, 'body' => $raw_body ),
			'venue'    => $venue_id,
			'wolt_env' => BMagniv_Wolt_Config::env(),
		) );

		if ( ! ( $code >= 200 && $code < 300 ) || ! $resource_url ) {
			return array( 'ok' => false, 'message' => 'HTTP ' . $code . ': ' . substr( $raw_body, 0, 300 ), 'items' => null );
		}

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

			// Full request + response for the poll (full presigned URL included).
			// A READY body is the entire menu - capped to keep the log usable;
			// the full catalog is available via `wp bmagniv-wolt items`.
			$poll_log = array(
				'request'  => array( 'method' => 'GET', 'url' => $resource_url ),
				'response' => array(
					'http'   => $poll_code,
					'status' => $status,
					'body'   => ( 'READY' === $status && strlen( $poll_raw ) > 3000 )
						? substr( $poll_raw, 0, 3000 ) . ' … [truncated in log, full body is ' . strlen( $poll_raw ) . ' bytes]'
						: $poll_raw,
				),
				'venue'    => $venue_id,
				'attempt'  => $i + 1,
			);

			BMagniv_Wolt_Log::debug( '[DEBUG] poll menu snapshot - HTTP ' . $poll_code, $poll_log );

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
		try {
			return self::fetch_venue_item_raw( $venue_id, $external_id );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'fetch_venue_item', 'venue' => $venue_id, 'external_id' => $external_id ) );
			return array( 'ok' => false, 'message' => 'שגיאה בבדיקת הפריט מול וולט: ' . $e->getMessage() );
		}
	}

	private static function fetch_venue_item_raw( $venue_id, $external_id ) {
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