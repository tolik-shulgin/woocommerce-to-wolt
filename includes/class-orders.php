<?php
/**
 * Order handling: Create WC orders from Wolt orders.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Orders {

	const WOLT_TAG = 'wolt';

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
			return;
		}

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
			BMagniv_Wolt_Log::info( '[DRY RUN] התראה התקבלה (לא מעובד במצב בדיקה)', array(
				'notification_id' => $row->notification_id,
				'type' => $row->type,
				'wolt_order_id' => $row->wolt_order_id,
				'wolt_venue_id' => $row->wolt_venue_id,
				'order_status' => $row->order_status,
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
			return self::create_wc_order_from_wolt( $order_id, $venue_id );
		}

		// For status updates, update existing WC order if exists
		if ( in_array( $status, array( 'production', 'ready', 'delivered', 'rejected' ), true ) ) {
			return self::update_wc_order_status( $order_id, $status );
		}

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
			// Check if order already exists
			$existing = get_posts( array(
				'post_type'   => 'shop_order',
				'meta_key'    => '_wolt_order_id',
				'meta_value'  => $wolt_order_id,
				'posts_per_page' => 1,
			) );
			if ( $existing ) {
				BMagniv_Wolt_Log::info( 'הזמנה כבר קיימת בווקומרס', array( 'wolt_order_id' => $wolt_order_id ) );
				return self::update_wc_order_from_wolt( $existing[0]->ID, $wolt_order_id, $venue_id );
			}

			// Fetch full order details from Wolt
			$order_data = self::fetch_wolt_order( $wolt_order_id, $venue_id );
			if ( ! $order_data ) {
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

			// Add 'wolt' tag
			wp_set_object_terms( $order_id, self::WOLT_TAG, 'product_tag', true );

			// Add order items
			self::add_order_items( $order, $order_data );

			// Set billing/shipping from Wolt data
			self::set_order_address( $order, $order_data );

			// Set order total
			self::set_order_total( $order, $order_data );

			// Save order
			$order->save();

			BMagniv_Wolt_Log::info( 'הזמנת וולט נוצרה בווקומרס', array( 'wc_order_id' => $order_id, 'wolt_order_id' => $wolt_order_id ) );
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

		foreach ( $order_data['items'] as $item_data ) {
			// Try to find product by pos_id, sku, or gtin
			$product_id = self::find_product_by_wolt_id( $item_data );

			$name = $item_data['name'] ?? 'מוצר מוולט';
			$qty  = isset( $item_data['count'] ) ? (int) $item_data['count'] : 1;

			// Price in minor units -> major units
			$price = isset( $item_data['unit_price']['amount'] ) ? $item_data['unit_price']['amount'] / 100 : 0;

			if ( $product_id ) {
				$product = wc_get_product( $product_id );
				$order->add_product( $product, $qty );
			} else {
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
	 * Find WC product by Wolt identifiers.
	 *
	 * @param array $item_data
	 * @return int|null
	 */
	private static function find_product_by_wolt_id( $item_data ) {
		// Try pos_id first
		if ( ! empty( $item_data['pos_id'] ) ) {
			$products = wc_get_products( array(
				'meta_key'   => '_wolt_pos_id',
				'meta_value' => $item_data['pos_id'],
				'limit'      => 1,
			) );
			if ( $products ) {
				return $products[0]->get_id();
			}
		}

		// Try SKU
		if ( ! empty( $item_data['sku'] ) ) {
			$product_id = wc_get_product_id_by_sku( $item_data['sku'] );
			if ( $product_id ) {
				return $product_id;
			}
		}

		// Try GTIN
		if ( ! empty( $item_data['gtin'] ) ) {
			$products = wc_get_products( array(
				'meta_key'   => '_gtin',
				'meta_value' => $item_data['gtin'],
				'limit'      => 1,
			) );
			if ( $products ) {
				return $products[0]->get_id();
			}
		}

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
	 * Set order total from Wolt data.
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
		$order->set_cart_tax( 0 );
		$order->set_shipping_total( 0 );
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

			// Update status based on Wolt status
			$wolt_status = $order_data['order_status'] ?? '';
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
		$map = array(
			'received'    => 'wc-processing',
			'fetched'     => 'wc-processing',
			'acknowledged'=> 'wc-processing',
			'production'  => 'wc-processing',
			'ready'       => 'wc-completed', // ready for pickup/delivery
			'delivered'   => 'wc-completed',
			'rejected'    => 'wc-cancelled',
			'refunded'    => 'wc-refunded',
		);

		$wc_status = isset( $map[ $wolt_status ] ) ? $map[ $wolt_status ] : 'wc-processing';

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			// Try to find by Wolt order ID
			$orders = get_posts( array(
				'post_type'   => 'shop_order',
				'meta_key'    => '_wolt_order_id',
				'meta_value'  => $order_id,
				'posts_per_page' => 1,
			) );
			if ( $orders ) {
				$order = wc_get_order( $orders[0]->ID );
			}
		}

		if ( ! $order ) {
			BMagniv_Wolt_Log::error( 'הזמנה לא נמצאת לעדכון סטטוס', array( 'order_id' => $order_id, 'wolt_status' => $wolt_status ) );
			return false;
		}

		$current = $order->get_status();
		if ( $current !== $wc_status ) {
			$order->update_status( $wc_status, 'עודכן מוולט: ' . $wolt_status );
			BMagniv_Wolt_Log::info( 'סטטוס הזמנה עודכן', array( 'wc_order_id' => $order->get_id(), 'from' => $current, 'to' => $wc_status, 'wolt_status' => $wolt_status ) );
		}

		return true;
	}
}