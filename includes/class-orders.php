<?php
/**
 * Order handling: Create WC orders from Wolt orders.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Orders {

	/**
	 * Initialize hooks for order processing.
	 */
	public static function init() {
		// Process inbox notifications
		add_action( 'bmagniv_wolt_process_inbox', array( __CLASS__, 'process_inbox' ) );

		// Add cron to process inbox every minute
		add_action( 'bmagniv_wolt_process_inbox_cron', array( __CLASS__, 'process_inbox_cron' ) );
	}

	/**
	 * Cron callback to process inbox.
	 */
	public static function process_inbox_cron() {
		self::process_inbox( 50 );
	}

	/**
	 * Process pending inbox notifications.
	 *
	 * @param int $limit
	 */
	public static function process_inbox( $limit = 50 ) {
		global $wpdb;
		$table = BMagniv_Wolt_Store::inbox_table();

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE processed_at IS NULL ORDER BY id ASC LIMIT %d",
			$limit
		) );

		if ( ! $rows ) {
			BMagniv_Wolt_Log::debug( 'תור התראות ריק - אין התראות לא מעובדות לעיבוד', array(
				'table' => $table,
				'limit' => $limit,
			) );
			return;
		}

		BMagniv_Wolt_Log::info( 'נמצאו התראות לא מעובדות בתור', array(
			'count' => count( $rows ),
			'limit' => $limit,
		) );

		foreach ( $rows as $row ) {
			try {
				$result = self::handle_notification( $row );
				if ( $result ) {
					$wpdb->update(
						$table,
						array( 'processed_at' => current_time( 'mysql', true ) ),
						array( 'id' => $row->id )
					);
				}
			} catch ( Exception $e ) {
				BMagniv_Wolt_Log::exception( $e, array( 'notification_id' => $row->id, 'context' => 'process_inbox' ) );
			}
		}
	}

	/**
	 * Handle a single notification.
	 *
	 * @param object $row
	 * @return bool
	 */
	private static function handle_notification( $row ) {
		$is_production = BMagniv_Wolt_Config::is_production_mode();

		if ( ! $is_production ) {
			// In test mode, just log and mark as processed
			BMagniv_Wolt_Log::info( '[DRY RUN] התראה התקבלה (לא מעובד במצב בדיקה - הזמנות לא ייווצרו)', array(
				'notification_id' => $row->notification_id,
				'type' => $row->type,
				'wolt_order_id' => $row->wolt_order_id,
				'wolt_venue_id' => $row->wolt_venue_id,
				'order_status' => $row->order_status,
				'hint' => 'הפעל "מצב ייצור - הזמנות" בהגדרות התוסף כדי ליצור הזמנות בווקומרס',
			) );
			return true;
		}

		$body = json_decode( $row->body, true );
		if ( ! is_array( $body ) ) {
			return false;
		}

		$type = $row->type;

		switch ( $type ) {
			case 'order.notification':
				return self::handle_order_notification( $body, $row );

			case 'pickup_completed.notification':
			case 'courier.notification':
			case 'order_review.notification':
				BMagniv_Wolt_Log::info( "התראת {$type} התקבלה", array( 'order_id' => $row->wolt_order_id ) );
				return true;

			default:
				BMagniv_Wolt_Log::info( "התראה לא מטופלת: {$type}", array( 'order_id' => $row->wolt_order_id ) );
				return true; // mark as processed to avoid retry
		}
	}

	/**
	 * Handle order notification (new order, status change).
	 *
	 * @param array  $body
	 * @param object $row
	 * @return bool
	 */
	private static function handle_order_notification( $body, $row ) {
		$order_id = $row->wolt_order_id;
		$venue_id = $row->wolt_venue_id;
		$status   = isset( $body['order']['status'] ) ? strtolower( $body['order']['status'] ) : 'unknown';

		BMagniv_Wolt_Log::info( "עיבוד הזמנה מוולט", array( 'wolt_order_id' => $order_id, 'venue' => $venue_id, 'status' => $status ) );

		// For new orders (CREATED/ACKNOWLEDGED), create WC order
		if ( in_array( strtoupper( $status ), array( 'CREATED', 'ACKNOWLEDGED', 'RECEIVED', 'FETCHED' ), true ) ) {
			BMagniv_Wolt_Log::info( 'סטטוס הזמנה דורש יצירת הזמנה בווקומרס', array(
				'wolt_order_id' => $order_id,
				'venue'         => $venue_id,
				'status'        => $status,
			) );
			return self::create_wc_order_from_wolt( $order_id, $venue_id );
		}

		// For status updates, update existing WC order if exists
		if ( in_array( $status, array( 'production', 'ready', 'delivered', 'rejected', 'cancelled' ), true ) ) {
			return self::update_wc_order_status( $order_id, $status );
		}

		BMagniv_Wolt_Log::warning( 'סטטוס הזמנה לא מוכר - לא יבוצע כלום', array(
			'wolt_order_id' => $order_id,
			'status'        => $status,
		) );
		return true;
	}

	/**
	 * Create WooCommerce order from Wolt order.
	 *
	 * @param string $wolt_order_id
	 * @param string $venue_id
	 * @return bool
	 */
	private static function create_wc_order_from_wolt( $wolt_order_id, $venue_id ) {
		try {
			// Check if order already exists using wc_get_orders (includes all statuses)
			$existing_orders = wc_get_orders( array(
				'meta_key'   => '_wolt_order_id',
				'meta_value' => $wolt_order_id,
				'limit'      => 1,
				'orderby'    => 'date',
				'order'      => 'DESC',
				'return'     => 'ids',
			) );

			if ( ! empty( $existing_orders ) ) {
				$wc_order_id = $existing_orders[0];
				BMagniv_Wolt_Log::info( 'הזמנה כבר קיימת בווקומרס', array( 'wolt_order_id' => $wolt_order_id, 'wc_order_id' => $wc_order_id ) );
				return self::update_wc_order_from_wolt( $wc_order_id, $wolt_order_id, $venue_id );
			}

			// Fetch full order details from Wolt
			$order_data = self::fetch_wolt_order( $wolt_order_id, $venue_id );
			if ( ! $order_data ) {
				BMagniv_Wolt_Log::error( 'לא ניתן להביא פרטי הזמנה מוולט - יצירת הזמנה בווקומרס בוטלה', array(
					'wolt_order_id' => $wolt_order_id,
					'venue'         => $venue_id,
				) );
				return false;
			}

			// Create WC order
			$order = wc_create_order( array( 'status' => 'wc-processing' ) );
			if ( is_wp_error( $order ) ) {
				BMagniv_Wolt_Log::error( 'יצירת הזמנה בווקומרס נכשלה', array( 'error' => $order->get_error_message() ) );
				return false;
			}

			$order_id = $order->get_id();

			// Set Wolt metadata
			update_post_meta( $order_id, '_wolt_order_id', $wolt_order_id );
			update_post_meta( $order_id, '_wolt_venue_id', $venue_id );

			// Add order items
			self::add_order_items( $order, $order_data );

			// Set billing/shipping from Wolt data
			self::set_order_address( $order, $order_data );

			// Set order total with proper tax handling
			self::set_order_total( $order, $order_data );

			// Reduce stock levels for this order.
			// For variable products, reduce stock from the variation with the
			// highest available stock (Wolt only sends the parent product ID).
			self::reduce_wolt_order_stock( $order, $order_data );

			BMagniv_Wolt_Log::info( 'מלאי הופחת למוצרים בהזמנה', array(
				'wc_order_id'  => $order_id,
				'wolt_order_id' => $wolt_order_id,
			) );

			// Save order
			$order->save();

			BMagniv_Wolt_Log::info( 'הזמנת וולט נוצרה בווקומרס עם הפחתת מלאי', array(
				'wc_order_id'  => $order_id,
				'wolt_order_id' => $wolt_order_id,
			) );
			return true;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'wolt_order_id' => $wolt_order_id, 'venue' => $venue_id, 'context' => 'create_wc_order_from_wolt' ) );
			return false;
		}
	}

	/**
	 * Fetch full order from Wolt API.
	 *
	 * @param string $wolt_order_id
	 * @param string $venue_id
	 * @return array|null
	 */
	private static function fetch_wolt_order( $wolt_order_id, $venue_id ) {
		$token = BMagniv_Wolt_OAuth::access_token( $venue_id );
		if ( ! $token ) {
			BMagniv_Wolt_Log::error( 'אין טוקן פעיל לקבלת הזמנה', array( 'venue' => $venue_id ) );
			return null;
		}

		$r = wp_remote_get(
			BMagniv_Wolt_Config::host( 'api' ) . '/v2/orders/' . rawurlencode( $wolt_order_id ),
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $r ) ) {
			BMagniv_Wolt_Log::error( 'קבלת הזמנה מוולט נכשלה', array( 'error' => $r->get_error_message() ) );
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = wp_remote_retrieve_body( $r );

		if ( $code >= 200 && $code < 300 ) {
			return json_decode( $body, true );
		}

		BMagniv_Wolt_Log::error( 'קבלת הזמנה מוולט החזירה שגיאה', array( 'http' => $code, 'body' => substr( $body, 0, 1000 ) ) );
		return null;
	}

	/**
	 * Add order items from Wolt order data.
	 *
	 * @param WC_Order $order
	 * @param array    $order_data
	 */
	private static function add_order_items( $order, $order_data ) {
		if ( empty( $order_data['items'] ) ) {
			return;
		}

		BMagniv_Wolt_Log::info( 'מוסיף פריטים להזמנה מוולט', array(
			'wc_order_id' => $order->get_id(),
			'item_count'  => count( $order_data['items'] ),
		) );

		foreach ( $order_data['items'] as $item_data ) {
			// Try to find product by pos_id, sku, or gtin
			$product_id = self::find_product_by_wolt_id( $item_data );

			$name = $item_data['name'] ?? 'מוצר מוולט';
			$matched_by = $product_id ? 'found' : 'not_found';
			$qty  = isset( $item_data['count'] ) ? (int) $item_data['count'] : 1;

			// Price in minor units -> major units
			$price = isset( $item_data['unit_price']['amount'] ) ? $item_data['unit_price']['amount'] / 100 : 0;

			if ( $product_id ) {
				$product = wc_get_product( $product_id );
				$item_id = $order->add_product( $product, $qty );
				$item = $order->get_item( $item_id );

				BMagniv_Wolt_Log::info ( 'פריט שויך למוצר בווקומרס', array(
					'wc_order_id' => $order->get_id(),
					'product_id'  => $product_id,
					'product_name'=> $product->get_name(),
					'sku'         => $item_data['sku'] ?? '',
					'qty'         => $qty,
				) );
			} else {
				BMagniv_Wolt_Log::warning( 'פריט לא שויך למוצר בווקומרס - יתווסף כשורה מותאמת אישית', array(
					'wc_order_id' => $order->get_id(),
					'item_name'   => $name,
					'sku'         => $item_data['sku'] ?? '',
					'pos_id'      => $item_data['pos_id'] ?? '',
					'gtin'        => $item_data['gtin'] ?? '',
					'qty'         => $qty,
					'match_by'    => $matched_by,
				) );
				// Add as custom line item
				$item = new WC_Order_Item_Product();
				$item->set_name( $name );
				$item->set_quantity( $qty );
				$item->set_total( $price * $qty );
				$item->set_subtotal( $price * $qty );
				$order->add_item( $item );
			}

			// Add meta for Wolt mapping
			if ( isset( $item_data['pos_id'] ) ) {
				$item->add_meta_data( '_wolt_pos_id', $item_data['pos_id'], true );
			}
			if ( isset( $item_data['sku'] ) ) {
				$item->add_meta_data( '_wolt_sku', $item_data['sku'], true );
			}
			if ( isset( $item_data['gtin'] ) ) {
				$item->add_meta_data( '_wolt_gtin', $item_data['gtin'], true );
			}
		}
	}

	/**
	 * Reduce stock for a Wolt order.
	 *
	 * For simple products: reduces stock directly from the product.
	 * For variable products: Wolt only sends the parent product ID (as SKU), so
	 * we find all variations that manage stock and reduce stock from the one
	 * with the highest available stock quantity.
	 *
	 * @param WC_Order $order
	 * @param array    $order_data Full Wolt order data (contains 'items').
	 */
	private static function reduce_wolt_order_stock( $order, $order_data ) {
		if ( empty( $order_data['items'] ) ) {
			return;
		}

		foreach ( $order_data['items'] as $item_data ) {
			$qty = isset( $item_data['count'] ) ? (int) $item_data['count'] : 1;
			if ( $qty <= 0 ) {
				continue;
			}

			$product_id = self::find_product_by_wolt_id( $item_data );
			if ( ! $product_id ) {
				BMagniv_Wolt_Log::warning( 'מלאי לא הופחת - מוצר לא נמצא בווקומרס', array(
					'wc_order_id' => $order->get_id(),
					'sku'         => $item_data['sku'] ?? '',
					'pos_id'      => $item_data['pos_id'] ?? '',
					'gtin'        => $item_data['gtin'] ?? '',
					'qty'         => $qty,
				) );
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			if ( $product->is_type( 'variable' ) ) {
				// Variable product: find the variation with the highest stock
				// and reduce stock from that variation.
				$variations = $product->get_available_variations();
				$best_variation_id = null;
				$best_stock = -1;

				foreach ( $variations as $variation_data ) {
					$variation = wc_get_product( $variation_data['variation_id'] );
					if ( ! $variation || ! $variation->managing_stock() ) {
						continue;
					}
					$stock = $variation->get_stock_quantity();
					if ( null === $stock ) {
						continue;
					}
					if ( $stock > $best_stock ) {
						$best_stock = $stock;
						$best_variation_id = $variation_data['variation_id'];
					}
				}

				if ( $best_variation_id ) {
					$variation = wc_get_product( $best_variation_id );
					$variation->reduce_stock( $qty );
					$variation->save();
					BMagniv_Wolt_Log::info( 'מלאי הופחת משינויה במוצר משתנה (כמות הגבוהה ביותר)', array(
						'wc_order_id'  => $order->get_id(),
						'wolt_order_id'=> $order->get_meta( '_wolt_order_id' ),
						'product_id'   => $product_id,
						'variation_id' => $best_variation_id,
						'variation_stock_before' => $best_stock,
						'qty'          => $qty,
					) );
				} else {
					BMagniv_Wolt_Log::warning( 'מוצר משתנה - לא נמצא שינויה עם ניהול מלאי להורדה ממנו', array(
						'wc_order_id' => $order->get_id(),
						'product_id'  => $product_id,
						'qty'         => $qty,
					) );
				}
			} else {
				// Simple product: reduce stock directly.
				if ( $product->managing_stock() ) {
					$stock_before = $product->get_stock_quantity();
					$product->reduce_stock( $qty );
					$product->save();
					BMagniv_Wolt_Log::info( 'מלאי הופחת ממוצר רגיל', array(
						'wc_order_id'       => $order->get_id(),
						'wolt_order_id'     => $order->get_meta( '_wolt_order_id' ),
						'product_id'        => $product_id,
						'stock_before'      => $stock_before,
						'qty'               => $qty,
					) );
				}
			}
		}
	}

	/**
	 * Find WC product by Wolt identifiers.
	 *
	 * @param array $item_data
	 * @return int|null
	 */
	private static function find_product_by_wolt_id( $item_data ) {
		$sku   = isset( $item_data['sku'] ) ? $item_data['sku'] : '';
		$pos   = isset( $item_data['pos_id'] ) ? $item_data['pos_id'] : '';
		$gtin  = isset( $item_data['gtin'] ) ? $item_data['gtin'] : '';

		BMagniv_Wolt_Log::debug( '[DEBUG] find_product_by_wolt_id attempting lookups', array(
			'sku'   => $sku,
			'pos_id'=> $pos,
			'gtin'  => $gtin,
		) );

		// Try pos_id first (matches external_data from menu push)
		if ( ! empty( $pos ) ) {
			$products = wc_get_products( array(
				'meta_key'   => '_wolt_pos_id',
				'meta_value' => $pos,
				'limit'      => 1,
			) );
			if ( $products ) {
				$pid = $products[0]->get_id();
				BMagniv_Wolt_Log::debug( '[DEBUG] find_product_by_wolt_id matched by pos_id', array(
					'pos_id'   => $pos,
					'product_id' => $pid,
				) );
				return $pid;
			}
		}

		// Try SKU (matches external_data from menu push)
		if ( ! empty( $sku ) ) {
			$product_id = wc_get_product_id_by_sku( $sku );
			if ( $product_id ) {
				BMagniv_Wolt_Log::debug( '[DEBUG] find_product_by_wolt_id matched by SKU', array(
					'sku'        => $sku,
					'product_id' => $product_id,
				) );
				return $product_id;
			}
		}

		// Try direct WC product ID lookup - Wolt may send the product post ID as 'sku'
		if ( ! empty( $sku ) && is_numeric( $sku ) ) {
			$product = wc_get_product( (int) $sku );
			if ( $product ) {
				BMagniv_Wolt_Log::debug( '[DEBUG] find_product_by_wolt_id matched by direct WC product ID', array(
					'sku_as_id'  => $sku,
					'product_id' => (int) $sku,
				) );
				return (int) $sku;
			}
		}

		// Try GTIN
		if ( ! empty( $gtin ) ) {
			$products = wc_get_products( array(
				'meta_key'   => '_gtin',
				'meta_value' => $gtin,
				'limit'      => 1,
			) );
			if ( $products ) {
				$pid = $products[0]->get_id();
				BMagniv_Wolt_Log::debug( '[DEBUG] find_product_by_wolt_id matched by GTIN', array(
					'gtin'       => $gtin,
					'product_id' => $pid,
				) );
				return $pid;
			}
		}

		BMagniv_Wolt_Log::warning( 'פריט לא שויך למוצר בווקומרס - כל אפשרויות הזיהוי נכשלו', array(
			'sku'   => $sku,
			'pos_id'=> $pos,
			'gtin'  => $gtin,
		) );

		return null;
	}

	/**
	 * Set order billing/shipping address from Wolt data.
	 *
	 * @param WC_Order $order
	 * @param array    $order_data
	 */
	private static function set_order_address( $order, $order_data ) {
		$delivery = $order_data['delivery'] ?? array();
		$location = $delivery['location'] ?? array();

		$address = array(
			'first_name' => $order_data['consumer_name'] ?? 'לקוח וולט',
			'last_name'  => '',
			'address_1'  => $location['street_address'] ?? '',
			'address_2'  => $location['apartment'] ?? '',
			'city'       => $location['city'] ?? '',
			'postcode'   => $location['zip_code'] ?? '',
			'country'    => $location['country'] ?? 'IL',
			'phone'      => $order_data['consumer_phone_number'] ?? '',
			'email'      => '', // Wolt doesn't provide email
		);

		$order->set_address( $address, 'billing' );
		$order->set_address( $address, 'shipping' );
	}

	/**
	 * Set order total from Wolt data with proper tax handling.
	 *
	 * @param WC_Order $order
	 * @param array    $order_data
	 */
	private static function set_order_total( $order, $order_data ) {
		$total = 0;
		if ( isset( $order_data['basket_price']['total']['amount'] ) ) {
			$total = $order_data['basket_price']['total']['amount'] / 100;
		} elseif ( isset( $order_data['price']['amount'] ) ) {
			$total = $order_data['price']['amount'] / 100;
		}

		$order->set_total( $total );
		
		// Calculate tax at 18% (Israel VAT)
		// Total includes tax, so tax = total * 18/118
		$tax_total = round( $total * ( 18 / 118 ), 2 );
		$order->set_cart_tax( $tax_total );
		$order->set_shipping_total( 0 );
		$order->set_shipping_tax( 0 );
	}

	/**
	 * Update existing WC order from Wolt (for status changes).
	 *
	 * @param int    $wc_order_id
	 * @param string $wolt_order_id
	 * @param string $venue_id
	 * @return bool
	 */
	private static function update_wc_order_from_wolt( $wc_order_id, $wolt_order_id, $venue_id ) {
		try {
			$order_data = self::fetch_wolt_order( $wolt_order_id, $venue_id );
			if ( ! $order_data ) {
				return false;
			}

			$order = wc_get_order( $wc_order_id );
			if ( ! $order ) {
				return false;
			}

			// Update status based on Wolt status (ensure lowercase)
			$wolt_status = isset( $order_data['order_status'] ) ? strtolower( $order_data['order_status'] ) : '';
			self::update_wc_order_status( $wc_order_id, $wolt_status );

			return true;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'wc_order_id' => $wc_order_id, 'context' => 'update_wc_order_from_wolt' ) );
			return false;
		}
	}

	/**
	 * Map Wolt status to WC status and update order.
	 *
	 * @param int|string $order_id
	 * @param string     $wolt_status
	 * @return bool
	 */
	public static function update_wc_order_status( $order_id, $wolt_status ) {
		// Ensure lowercase and support both 'cancelled' and 'canceled'
		$wolt_status = strtolower( $wolt_status );

		$map = array(
			'received'     => 'wc-processing',
			'fetched'      => 'wc-processing',
			'acknowledged' => 'wc-processing',
			'production'   => 'wc-processing',
			'ready'        => 'wc-processing', // ready for pickup/delivery, not completed yet
			'delivered'    => 'wc-completed',
			'rejected'     => 'wc-cancelled',
			'cancelled'    => 'wc-cancelled',
			'canceled'     => 'wc-cancelled',
			'refunded'     => 'wc-refunded',
		);

		$wc_status = isset( $map[ $wolt_status ] ) ? $map[ $wolt_status ] : 'wc-processing';

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			// Try to find by Wolt order ID using wc_get_orders
			$orders = wc_get_orders( array(
				'meta_key'   => '_wolt_order_id',
				'meta_value' => $order_id,
				'limit'      => 1,
				'return'     => 'ids',
			) );
			if ( ! empty( $orders ) ) {
				$order = wc_get_order( $orders[0] );
			}
		}

		if ( ! $order ) {
			BMagniv_Wolt_Log::error( 'הזמנה לא נמצאת לעדכון סטטוס', array( 'order_id' => $order_id, 'wolt_status' => $wolt_status ) );
			return false;
		}

		$current = $order->get_status();

		// Prevent backward transitions: don't move back from completed or cancelled
		$terminal_statuses = array( 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed' );
		if ( in_array( $current, $terminal_statuses, true ) && $current !== $wc_status ) {
			BMagniv_Wolt_Log::info( 'מניעת מעבר אחורה מסטטוס סופי', array( 'wc_order_id' => $order->get_id(), 'current' => $current, 'target' => $wc_status ) );
			return true;
		}

		// Handle cancellation: restore stock
		if ( 'wc-cancelled' === $wc_status && 0 !== strpos( $current, 'cancelled' ) ) {
			$order->update_status( $wc_status, 'בוטל מוולט: ' . $wolt_status );
			// Restore stock for cancelled order
			wc_increase_stock_levels( $order->get_id() );
			BMagniv_Wolt_Log::info( 'הזמנה בוטלה - מלאי הוחזר', array( 'wc_order_id' => $order->get_id(), 'wolt_status' => $wolt_status ) );
			return true;
		}

		if ( $current !== $wc_status ) {
			$order->update_status( $wc_status, 'עודכן מוולט: ' . $wolt_status );
			BMagniv_Wolt_Log::info( 'סטטוס הזמנה עודכן', array( 'wc_order_id' => $order->get_id(), 'from' => $current, 'to' => $wc_status, 'wolt_status' => $wolt_status ) );
		}

		return true;
	}

	/**
	 * Reconcile Wolt orders: find WC orders created from Wolt that may not have
	 * had stock deducted (webhook missed or failed), fetch each order from Wolt
	 * via GET /v2/orders/{orderId}, get item SKU + qty, find the WC product and
	 * decrease stock.
	 *
	 * Wolt has no order-listing API (only GET by ID), so reconciliation works on
	 * orders we already know about — WC orders with _wolt_order_id meta.
	 *
	 * @return array Summary: venues, orders_checked, orders_deducted, errors
	 */
	public static function reconcile_orders() {
		global $wpdb;

		$result = array(
			'venues'            => 0,
			'orders_checked'    => 0,
			'orders_deducted'   => 0,
			'orders_skipped'    => 0,
			'errors'            => 0,
			'deducted_details'  => array(),
		);

		$venues = BMagniv_Wolt_Store::venues( true );
		if ( ! $venues ) {
			return $result;
		}
		$result['venues'] = count( $venues );

		foreach ( $venues as $venue ) {
			$venue_id = $venue->wolt_venue_id;

			// Find WC orders for this venue that have a Wolt order ID but
			// haven't been marked as stock-deducted yet.
			$orders = wc_get_orders( array(
				'meta_query' => array(
					'relation' => 'AND',
					array(
						'key'     => '_wolt_venue_id',
						'value'   => $venue_id,
					),
					array(
						'key'     => '_wolt_order_id',
						'value'   => '',
						'compare' => '!=',
					),
					array(
						'key'     => '_wolt_stock_deducted',
						'value'   => 'yes',
						'compare' => '!=',
					),
				),
				'status'    => array( 'wc-pending', 'wc-processing', 'wc-on-hold' ),
				'limit'     => 50,
				'return'    => 'ids',
			) );

			if ( empty( $orders ) ) {
				continue;
			}

			$result['orders_checked'] += count( $orders );

			foreach ( $orders as $wc_order_id ) {
				try {
					$order = wc_get_order( $wc_order_id );
					if ( ! $order ) {
						continue;
					}

					$wolt_order_id = $order->get_meta( '_wolt_order_id' );
					if ( empty( $wolt_order_id ) ) {
						continue;
					}

					// Fetch full order from Wolt
					$order_data = self::fetch_wolt_order( $wolt_order_id, $venue_id );
					if ( ! $order_data ) {
						$result['errors']++;
						continue;
					}

					$items = isset( $order_data['items'] ) ? $order_data['items'] : array();
					if ( empty( $items ) ) {
						// No items to deduct; mark as processed to avoid re-checking
						update_post_meta( $wc_order_id, '_wolt_stock_deducted', 'yes' );
						$result['orders_skipped']++;
						continue;
					}

					$deducted_any = false;

					foreach ( $items as $item_data ) {
						// Get SKU from Wolt order item
						$sku = isset( $item_data['sku'] ) ? $item_data['sku'] : '';
						if ( empty( $sku ) ) {
							continue;
						}

						$qty = isset( $item_data['count'] ) ? (int) $item_data['count'] : 1;
						if ( $qty <= 0 ) {
							continue;
						}

						// Find WC product by SKU
						$product_id = wc_get_product_id_by_sku( $sku );
						if ( ! $product_id ) {
							BMagniv_Wolt_Log::warning( 'מוצר לא נמצא בווקומרס לפי SKU בהזנת וולט', array(
								'wolt_order_id' => $wolt_order_id,
								'wc_order_id'   => $wc_order_id,
								'sku'           => $sku,
							) );
							continue;
						}

						$product = wc_get_product( $product_id );
						if ( ! $product || ! $product->managing_stock() ) {
							continue;
						}

						// Reduce stock on the WC product
						$product->reduce_stock( $qty );
						$product->save();

						$deducted_any = true;
						$result['deducted_details'][] = array(
							'wolt_order_id' => $wolt_order_id,
							'wc_order_id'   => $wc_order_id,
							'product_id'    => $product_id,
							'sku'           => $sku,
							'qty'           => $qty,
						);

						BMagniv_Wolt_Log::info( 'מלאי הופחת בהזנת וולט (פיוס)', array(
							'wolt_order_id' => $wolt_order_id,
							'wc_order_id'   => $wc_order_id,
							'product_id'    => $product_id,
							'sku'           => $sku,
							'qty'           => $qty,
						) );
					}

					if ( $deducted_any ) {
						$result['orders_deducted']++;
					} else {
						$result['orders_skipped']++;
					}

					// Mark as processed so we don't re-check this order
					update_post_meta( $wc_order_id, '_wolt_stock_deducted', 'yes' );

				} catch ( Exception $e ) {
					BMagniv_Wolt_Log::exception( $e, array( 'wc_order_id' => $wc_order_id, 'context' => 'reconcile_orders' ) );
					$result['errors']++;
				}
			}
		}

		return $result;
	}
}