<?php
/**
 * Shared helper functions.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BMagniv_Wolt_Helpers {

	/**
	 * Calculate Wolt price from WooCommerce price.
	 * Wolt price = WC price + markup% (default 30%), then round UP to nearest .90 ending.
	 * Examples: 199.90 * 1.3 = 259.87 -> 259.90; 260.10 -> 260.90
	 *
	 * @param float $wc_price WooCommerce price (major units, e.g., 100.00)
	 * @return float Wolt price (major units, decimal)
	 */
	public static function calculate_wolt_price( $wc_price ) {
		try {
			$markup = BMagniv_Wolt_Config::price_markup_percent();
			$raw_price = $wc_price * ( 1 + $markup / 100 );
			
			// Round UP to nearest .90 ending
			// e.g., 259.87 -> 259.90; 259.10 -> 259.90; 259.95 -> 260.90
			$integer_part = floor( $raw_price );
			$decimal_part = $raw_price - $integer_part;
			
			if ( $decimal_part <= 0.90 ) {
				$wolt_price = $integer_part + 0.90;
			} else {
				$wolt_price = $integer_part + 1.90;
			}
			
			// Handle edge case where we cross integer boundary (e.g., 259.95 -> 260.90)
			if ( $wolt_price - $raw_price > 1.0 ) {
				$wolt_price = $integer_part + 0.90;
			}
			
			BMagniv_Wolt_Log::info( 'חישוב מחיר וולט', array( 
				'wc_price' => $wc_price, 
				'markup' => $markup, 
				'raw_price' => $raw_price,
				'wolt_price' => $wolt_price 
			) );
			return $wolt_price;
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'wc_price' => $wc_price ) );
			return $wc_price; // fallback
		}
	}

	/**
	 * Convert major units (e.g., 19.90) to minor units (cents, e.g., 1990).
	 * Used for Wolt PATCH operations.
	 *
	 * @param float $major
	 * @return int
	 */
	public static function to_minor_units( $major ) {
		return (int) round( $major * 100 );
	}

	/**
	 * Convert minor units (cents) to major units.
	 *
	 * @param int $minor
	 * @return float
	 */
	public static function to_major_units( $minor ) {
		return round( $minor / 100, 2 );
	}

	/**
	 * Get product external ID for Wolt mapping.
	 * Returns the raw SKU for simple products, variation SKU for variations.
	 * Falls back to WC post ID if no SKU.
	 *
	 * @param WC_Product $product
	 * @return string
	 */
	public static function get_product_external_id( $product ) {
		$sku = $product->get_sku();
		if ( $sku ) {
			return $sku; // Return raw SKU without prefix
		}
		return (string) $product->get_id(); // Fallback to WC ID
	}

	/**
	 * Build menu item payload for Wolt from WC product.
	 *
	 * @param WC_Product $product
	 * @return array
	 */
	public static function build_menu_item( $product ) {
		$wc_price = (float) $product->get_price();
		$wolt_price = self::calculate_wolt_price( $wc_price );

		$stock = $product->get_stock_quantity();
		$manage_stock = $product->get_manage_stock();
		$in_stock = $product->is_in_stock();

		$item = array(
			'external_data' => self::get_product_external_id( $product ),
			'name'          => array( array( 'lang' => 'he', 'value' => $product->get_name() ) ),
			'description'   => array( array( 'lang' => 'he', 'value' => $product->get_description() ?: '' ) ),
			'price'         => $wolt_price, // decimal major units for POST menu
			'enabled'       => $in_stock && 'publish' === $product->get_status(),
			'delivery_methods' => array( 'homedelivery', 'takeaway' ),
			'quantity'      => $manage_stock && null !== $stock ? (int) $stock : 0,
			'sales_tax_percentage' => 18.0, // Israel VAT updated to 18%
		);

		$image_id = $product->get_image_id();
		if ( $image_id ) {
			$image_url = wp_get_attachment_image_url( $image_id, 'full' );
			if ( $image_url ) {
				$item['image_url'] = $image_url;
			}
		}

		return $item;
	}

	/**
	 * Build PATCH payload for price update (minor units).
	 *
	 * @param string $external_id
	 * @param float  $wc_price
	 * @return array
	 */
	public static function build_price_patch( $external_id, $wc_price ) {
		$wolt_price = self::calculate_wolt_price( $wc_price );
		$patch = array(
			'external_id' => $external_id,
			'price'       => self::to_minor_units( $wolt_price ), // minor units for PATCH
		);

		BMagniv_Wolt_Log::debug( '[DEBUG] build_price_patch', array(
			'external_id' => $external_id,
			'wc_price'    => $wc_price,
			'wolt_price'  => $wolt_price,
			'price_minor' => $patch['price'],
		) );

		return $patch;
	}

	/**
	 * Build PATCH payload for inventory update.
	 *
	 * @param string $external_id
	 * @param int|null $quantity - null for products without stock management
	 * @param bool   $in_stock
	 * @return array
	 */
	public static function build_inventory_patch( $external_id, $quantity, $in_stock ) {
		$patch = array(
			'external_id' => $external_id,
			'in_stock'    => (bool) $in_stock,
		);

		// Only include inventory for products with stock management
		if ( null !== $quantity ) {
			$patch['inventory'] = max( 0, (int) $quantity );
		}

		BMagniv_Wolt_Log::debug( '[DEBUG] build_inventory_patch', array(
			'external_id'    => $external_id,
			'quantity'       => null !== $quantity ? (int) $quantity : null,
			'in_stock'       => (bool) $in_stock,
			'inventory_sent' => isset( $patch['inventory'] ) ? $patch['inventory'] : null,
		) );

		return $patch;
	}

	/**
	 * Safe wrapper for API calls with error logging.
	 *
	 * @param callable $callback
	 * @param string   $context
	 * @return mixed|null
	 */
	public static function safe_api_call( $callback, $context ) {
		try {
			return $callback();
		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => $context ) );
			return null;
		}
	}
}