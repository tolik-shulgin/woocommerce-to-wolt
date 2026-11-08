<?php
/**
 * Menu synchronization with Wolt.
 * Handles: full menu push, price updates, inventory updates.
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
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'queue_product_update' ), 10, 2 );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'queue_product_update' ), 10, 2 );
		add_action( 'woocommerce_product_save', array( __CLASS__, 'queue_product_update' ) );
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

			// Process each venue
			foreach ( $venues as $venue ) {
				self::sync_products_to_venue( $venue->wolt_venue_id, $queue );
			}

			// Clear queue after processing
			update_option( 'bmagniv_wolt_sync_queue', array(), false );
			BMagniv_Wolt_Log::info( 'עיבוד תור סנכרון הושלם', array( 'processed_count' => count( $queue ) ) );
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'process_batch' ) );
		}
	}

	/**
	 * Check if we're in production mode (actually send to Wolt).
	 *
	 * @return bool
	 */
	private static function is_production() {
		return BMagniv_Wolt_Config::is_production_mode();
	}

	/**
	 * Sync queued products to a specific venue.
	 *
	 * @param string $venue_id
	 * @param array  $product_ids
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
			$quantity = $manage_stock && null !== $stock ? max( 0, (int) $stock ) : 0;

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
			return;
		}

		BMagniv_Wolt_Log::info( 'שולח עדכונים לוולט (Production)', $sync_details );

		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			BMagniv_Wolt_Log::error( 'אין טוקן פעיל לסנכרון', array( 'venue' => $venue_id ) );
			return;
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

				// Build price patch (minor units)
				$price_patches[] = BMagniv_Wolt_Helpers::build_price_patch( $external_id, $wc_price );

				// Build inventory patch
				$quantity = $manage_stock && null !== $stock ? max( 0, (int) $stock ) : 0;
				$inventory_patches[] = BMagniv_Wolt_Helpers::build_inventory_patch( $external_id, $quantity, $in_stock );

			} catch ( Exception $e ) {
				BMagniv_Wolt_Log::exception( $e, array( 'product_id' => $product_id, 'venue' => $venue_id ) );
			}
		}

		// Send price updates if any
		if ( ! empty( $price_patches ) ) {
			self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/items', array( 'data' => $price_patches ), 'price' );
		}

		// Send inventory updates if any
		if ( ! empty( $inventory_patches ) ) {
			self::send_patch( $venue_id, '/venues/' . rawurlencode( $venue_id ) . '/items/inventory', array( 'data' => $inventory_patches ), 'inventory' );
		}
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
	 * Full menu push (initial setup).
	 *
	 * @param string $venue_id
	 * @return bool
	 */
	public static function push_full_menu( $venue_id ) {
		try {
			$is_production = self::is_production();

			$products = wc_get_products( array(
				'status'  => 'publish',
				'limit'   => -1,
				'type'    => array( 'simple', 'variable' ),
			) );

			// Build detailed log of what will be pushed
			$push_details = array(
				'venue'         => $venue_id,
				'production'    => $is_production,
				'product_count' => count( $products ),
				'items'         => array(),
			);

			$total_items = 0;
			foreach ( $products as $product ) {
				$external_id = BMagniv_Wolt_Helpers::get_product_external_id( $product );
				$wc_price = (float) $product->get_price();
				$wolt_price = BMagniv_Wolt_Helpers::calculate_wolt_price( $wc_price );

				if ( $product->is_type( 'variable' ) ) {
					$variations = $product->get_available_variations();
					$total_items += count( $variations );
					foreach ( $variations as $var_data ) {
						$variation = wc_get_product( $var_data['variation_id'] );
						if ( $variation ) {
							$var_price = (float) $variation->get_price();
							$var_wolt_price = $var_price > 0 
								? round( $var_price * ( 1 + BMagniv_Wolt_Config::price_markup_percent() / 100 ), 2 )
								: $wolt_price;
							$push_details['items'][] = array(
								'product_id'  => $product->get_id(),
								'name'        => $product->get_name(),
								'type'        => 'variation',
								'variation_id'=> $var_data['variation_id'],
								'sku'         => $product->get_sku(), // parent SKU
								'external_id' => $external_id,
								'wc_price'    => $var_price,
								'wolt_price'  => $var_wolt_price,
							);
						}
					}
				} else {
					$total_items++;
					$push_details['items'][] = array(
						'product_id'  => $product->get_id(),
						'name'        => $product->get_name(),
						'type'        => 'simple',
						'sku'         => $product->get_sku(),
						'external_id' => $external_id,
						'wc_price'    => $wc_price,
						'wolt_price'  => $wolt_price,
					);
				}
			}

			$push_details['total_items'] = $total_items;

			if ( ! $is_production ) {
				BMagniv_Wolt_Log::info( '[DRY RUN] תפריט מלא - מה היה נדחף לוולט', $push_details );
				return true;
			}

			BMagniv_Wolt_Log::info( 'דוחף תפריט מלא לוולט (Production)', $push_details );

			$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
			if ( ! $token ) {
				BMagniv_Wolt_Log::error( 'אין טוקן פעיל לדחיפת תפריט מלא', array( 'venue' => $venue_id ) );
				return false;
			}

			$categories = array();
			$items = array();

			foreach ( $products as $product ) {
				if ( $product->is_type( 'variable' ) ) {
					$variations = $product->get_available_variations();
					foreach ( $variations as $var_data ) {
						$variation = wc_get_product( $var_data['variation_id'] );
						if ( $variation ) {
							$items[] = BMagniv_Wolt_Helpers::build_menu_item( $variation );
						}
					}
				} else {
					$items[] = BMagniv_Wolt_Helpers::build_menu_item( $product );
				}
			}

			// Group items by category
			$cat_map = array();
			foreach ( $products as $product ) {
				$cats = $product->get_category_ids();
				foreach ( $cats as $cat_id ) {
					$cat = get_term( $cat_id, 'product_cat' );
					if ( $cat && ! is_wp_error( $cat ) ) {
						$cat_map[ $cat->term_id ] = array(
							'id'   => 'cat_' . $cat->term_id,
							'name' => array( array( 'lang' => 'he', 'value' => $cat->name ) ),
						);
					}
				}
			}

			$categories = array_values( $cat_map );

			$payload = array(
				'id'               => 'menu_' . $venue_id,
				'currency'         => 'ILS',
				'primary_language' => 'he',
				'categories'       => array(
					array(
						'id'    => 'all',
						'name'  => array( array( 'lang' => 'he', 'value' => 'כל המוצרים' ) ),
						'items' => $items,
					),
				),
			);

			$r = wp_remote_post(
				BMagniv_Wolt_Config::host( 'api' ) . '/v1/restaurants/' . rawurlencode( $venue_id ) . '/menu',
				array(
					'timeout' => 60,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
						'Accept'        => 'application/json',
					),
					'body'    => wp_json_encode( $payload ),
				)
			);

			if ( is_wp_error( $r ) ) {
				BMagniv_Wolt_Log::error( 'דחיפת תפריט מלא נכשלה', array( 'venue' => $venue_id, 'error' => $r->get_error_message() ) );
				return false;
			}

			$code = (int) wp_remote_retrieve_response_code( $r );
			$response = wp_remote_retrieve_body( $r );

			if ( $code >= 200 && $code < 300 ) {
				BMagniv_Wolt_Log::info( 'תפריט מלא נדחף בהצלחה', array( 'venue' => $venue_id, 'http' => $code, 'items' => count( $items ) ) );
				return true;
			}

			BMagniv_Wolt_Log::error( 'דחיפת תפריט מלא החזירה שגיאה', array( 'venue' => $venue_id, 'http' => $code, 'response' => substr( $response, 0, 2000 ) ) );
			return false;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'push_full_menu', 'venue' => $venue_id ) );
			return false;
		}
	}

	/**
	 * Admin action for manual menu sync.
	 */
	public static function action_sync_menu() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'אין הרשאה' );
		}
		check_admin_referer( 'bmagniv_wolt_sync_menu' );

		$venue_id = isset( $_POST['venue'] ) ? sanitize_text_field( wp_unslash( $_POST['venue'] ) ) : '';
		$type     = isset( $_POST['sync_type'] ) ? sanitize_text_field( wp_unslash( $_POST['sync_type'] ) ) : 'full';

		try {
			$ok = false;
			if ( 'full' === $type && $venue_id ) {
				$ok = self::push_full_menu( $venue_id );
			} elseif ( 'batch' === $type ) {
				$queue = get_option( 'bmagniv_wolt_sync_queue', array() );
				if ( $venue_id ) {
					self::sync_products_to_venue( $venue_id, $queue );
					$ok = true;
				}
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