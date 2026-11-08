<?php
/**
 * Export functionality: Create CSV/XLSX import file for Wolt from WC products.
 * Fixed Wolt template format with 22 columns in exact order.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Load PhpSpreadsheet classes if available
if ( ! class_exists( 'PhpOffice\PhpSpreadsheet\IOFactory' ) ) {
	$vendor_autoload = BMAGNIV_WOLT_DIR . 'vendor/autoload.php';
	if ( file_exists( $vendor_autoload ) ) {
		require_once $vendor_autoload;
	}
}

class BMagniv_Wolt_Export {

	/** Required Wolt template headers in exact order (22 columns). */
	private static function get_wolt_headers() {
		return array(
			'category_name',
			'Sub category name',
			'Item name',
			'Item_sku',
			'Size',
			'size_sku',
			'description',
			'Image URL 1',
			'Image URL 2',
			'Image URL 3',
			'Image URL 4',
			'Image URL 5',
			'price',
			'enabled',
			'weight_in_grams',
			'volume_in_ml',
			'number_of_units',
			'display_unit',
			'vat_percentage',
			'alcohol_percentage',
			'gtin',
		);
	}

	/**
	 * Create export file (XLSX preferred, CSV fallback).
	 *
	 * @param string $format 'xlsx' or 'csv'
	 * @return string|false Path to created file or false on failure.
	 */
	public static function create_export_file( $format = 'xlsx' ) {
		$format = strtolower( $format );
		
		if ( 'csv' === $format ) {
			return self::create_csv_export();
		}

		// Try XLSX first
		$xlsx_path = self::create_xlsx_export();
		if ( $xlsx_path ) {
			return $xlsx_path;
		}

		// Fallback to CSV if XLSX fails
		BMagniv_Wolt_Log::info( 'XLSX export failed, falling back to CSV' );
		return self::create_csv_export();
	}

	/**
	 * Get product IDs to export.
	 * Uses test product IDs if set, otherwise all published products.
	 *
	 * @return array
	 */
	private static function get_product_ids_to_export() {
		$test_ids = BMagniv_Wolt_Config::test_product_ids();
		if ( ! empty( $test_ids ) ) {
			return $test_ids;
		}

		// Get all published products (simple + variable)
		$products = wc_get_products( array(
			'status'  => 'publish',
			'limit'   => -1,
			'type'    => array( 'simple', 'variable' ),
		) );

		return wp_list_pluck( $products, 'id' );
	}

	/**
	 * Create XLSX export using PhpSpreadsheet.
	 *
	 * @return string|false
	 */
	private static function create_xlsx_export() {
		try {
			$product_ids = self::get_product_ids_to_export();
			if ( empty( $product_ids ) ) {
				BMagniv_Wolt_Log::error( 'אין מוצרים לייצוא' );
				return false;
			}

			if ( ! class_exists( 'PhpOffice\PhpSpreadsheet\IOFactory' ) ) {
				BMagniv_Wolt_Log::error( 'PhpSpreadsheet לא מותקן. נדרש composer require phpoffice/phpspreadsheet' );
				return false;
			}

			$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
			$sheet = $spreadsheet->getActiveSheet();

			// Set fixed headers
			$headers = self::get_wolt_headers();
			foreach ( $headers as $col => $header ) {
				$sheet->setCellValueByColumnAndRow( $col + 1, 1, $header );
			}

			// Get all rows data
			$all_rows = array();
			foreach ( $product_ids as $product_id ) {
				$product = wc_get_product( $product_id );
				if ( ! $product ) {
					continue;
				}
				$rows = self::prepare_product_rows( $product );
				$all_rows = array_merge( $all_rows, $rows );
			}

			if ( empty( $all_rows ) ) {
				BMagniv_Wolt_Log::error( 'לא נמצאו נתוני מוצרים תקינים' );
				return false;
			}

			// Write data rows
			$row_num = 2;
			foreach ( $all_rows as $row ) {
				foreach ( $row as $col => $value ) {
					$sheet->setCellValueByColumnAndRow( $col + 1, $row_num, $value );
				}
				$row_num++;
			}

			// Save to export file
			$export_path = BMagniv_Wolt_Config::export_file_path();
			$writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter( $spreadsheet, 'Xlsx' );
			$writer->save( $export_path );

			BMagniv_Wolt_Log::info( 'קובץ ייצוא XLSX נוצר בהצלחה', array(
				'file' => $export_path,
				'total_rows' => count( $all_rows ),
				'headers' => $headers
			) );

			return $export_path;

		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'create_xlsx_export' ) );
			return false;
		}
	}

	/**
	 * Create CSV export (no dependencies, works out of the box).
	 *
	 * @return string|false
	 */
	public static function create_csv_export() {
		try {
			$product_ids = self::get_product_ids_to_export();
			if ( empty( $product_ids ) ) {
				BMagniv_Wolt_Log::error( 'אין מוצרים לייצוא' );
				return false;
			}

			$headers = self::get_wolt_headers();

			// Get all rows data
			$all_rows = array();
			foreach ( $product_ids as $product_id ) {
				$product = wc_get_product( $product_id );
				if ( ! $product ) {
					continue;
				}
				$rows = self::prepare_product_rows( $product );
				$all_rows = array_merge( $all_rows, $rows );
			}

			if ( empty( $all_rows ) ) {
				BMagniv_Wolt_Log::error( 'לא נמצאו נתוני מוצרים תקינים' );
				return false;
			}

			// Build CSV
			$export_path = WP_CONTENT_DIR . '/bmagniv-wolt-export-' . date( 'Ymd-His' ) . '.csv';
			$handle = fopen( $export_path, 'w' );

			// Write BOM for UTF-8 Excel compatibility
			fwrite( $handle, "\xEF\xBB\xBF" );

			// Write header row
			fputcsv( $handle, $headers );

			// Write data rows
			foreach ( $all_rows as $row ) {
				fputcsv( $handle, $row );
			}

			fclose( $handle );

			BMagniv_Wolt_Log::info( 'קובץ ייצוא CSV נוצר בהצלחה', array(
				'file' => $export_path,
				'total_rows' => count( $all_rows ),
				'headers' => $headers
			) );

			return $export_path;

		} catch ( Exception $e ) {
			BMagniv_Wolt_Log::exception( $e, array( 'context' => 'create_csv_export' ) );
			return false;
		}
	}

	/**
	 * Clean product description for Wolt import.
	 * Strips HTML, removes price/sale lines, shipping/pickup lines.
	 */
	private static function clean_description( $description ) {
		if ( empty( $description ) ) {
			return '';
		}

		// Strip HTML tags
		$clean = wp_strip_all_tags( $description, true );

		// Remove lines containing price/sale keywords
		$lines = explode( "\n", $clean );
		$filtered_lines = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( empty( $line ) ) {
				continue;
			}
			$lower = mb_strtolower( $line );
			// Skip lines with price/sale/shipping/pickup keywords
			if ( 
				preg_match( '/(מחיר|מבצע|sale|price|משלוח|איסוף|pickup|shipping|delivery|coupon|קופון)/iu', $lower )
			) {
				continue;
			}
			$filtered_lines[] = $line;
		}

		// Rejoin and limit length
		$clean = implode( ' ', $filtered_lines );
		$clean = preg_replace( '/\s+/', ' ', $clean );
		$clean = trim( $clean );

		// Limit to reasonable length for Wolt
		if ( mb_strlen( $clean ) > 500 ) {
			$clean = mb_substr( $clean, 0, 500 ) . '...';
		}

		return $clean;
	}

	/**
	 * Get clean category name - filters out "mirakl - " prefixes.
	 * Uses bmagniv_get_product_display_category if available, otherwise filters manually.
	 */
	private static function get_display_category( $product ) {
		$cats = $product->get_category_ids();
		if ( empty( $cats ) ) {
			return array( '', '' );
		}

		// Try custom function first
		if ( function_exists( 'bmagniv_get_product_display_category' ) ) {
			$display = bmagniv_get_product_display_category( $product );
			if ( is_array( $display ) ) {
				return $display;
			}
			if ( is_string( $display ) && $display ) {
				return array( $display, '' );
			}
		}

		// Fallback: get primary category and filter out "mirakl - " prefixes
		$primary_cat = get_term( $cats[0], 'product_cat' );
		$primary_name = '';
		$sub_name = '';

		if ( $primary_cat && ! is_wp_error( $primary_cat ) ) {
			$primary_name = $primary_cat->name;
			// Remove "mirakl - " prefix if present
			if ( preg_match( '/^mirakl\s*-\s*(.+)$/iu', $primary_name, $matches ) ) {
				$primary_name = trim( $matches[1] );
			}

			// Check for child categories
			$children = get_term_children( $primary_cat->term_id, 'product_cat' );
			if ( ! empty( $children ) ) {
				$sub_cat = get_term( $children[0], 'product_cat' );
				if ( $sub_cat && ! is_wp_error( $sub_cat ) ) {
					$sub_name = $sub_cat->name;
					// Remove "mirakl - " prefix if present
					if ( preg_match( '/^mirakl\s*-\s*(.+)$/iu', $sub_name, $matches ) ) {
						$sub_name = trim( $matches[1] );
					}
				}
			}
		}

		return array( $primary_name, $sub_name );
	}

	/**
	 * Get image URLs with proper encoding for Hebrew filenames.
	 * Uses dynamic site URL.
	 */
	private static function get_image_urls( $product ) {
		$gallery_images = array();
		$attachment_ids = $product->get_gallery_image_ids();
		$main_image_id = $product->get_image_id();
		$site_url = home_url( '/' );

		if ( $main_image_id ) {
			$main_url = wp_get_attachment_image_url( $main_image_id, 'full' );
			if ( $main_url ) {
				// Ensure URL uses current site domain and encode Hebrew filenames
				$gallery_images[] = self::normalize_image_url( $main_url, $site_url );
			}
		}

		foreach ( $attachment_ids as $att_id ) {
			$url = wp_get_attachment_image_url( $att_id, 'full' );
			if ( $url && ! in_array( $url, $gallery_images ) ) {
				$gallery_images[] = self::normalize_image_url( $url, $site_url );
			}
		}

		// Pad to 5 images
		while ( count( $gallery_images ) < 5 ) {
			$gallery_images[] = '';
		}

		return $gallery_images;
	}

	/**
	 * Normalize image URL to use current site domain and encode Hebrew paths.
	 */
	private static function normalize_image_url( $url, $site_url ) {
		// Parse the URL
		$parsed = parse_url( $url );
		if ( ! $parsed || empty( $parsed['path'] ) ) {
			return $url;
		}

		// Rebuild with current site domain
		$path = $parsed['path'];
		$query = isset( $parsed['query'] ) ? '?' . $parsed['query'] : '';

		// URL-encode the path components (handles Hebrew filenames)
		$path_parts = explode( '/', $path );
		$encoded_parts = array();
		foreach ( $path_parts as $part ) {
			if ( $part !== '' ) {
				$encoded_parts[] = rawurlencode( $part );
			} else {
				$encoded_parts[] = '';
			}
		}
		$encoded_path = implode( '/', $encoded_parts );

		return rtrim( $site_url, '/' ) . $encoded_path . $query;
	}

	/**
	 * Get clean variation size name from attributes.
	 */
	private static function get_variation_size_name( $variation_data, $variation ) {
		$size_parts = array();

		if ( isset( $variation_data['attributes'] ) && is_array( $variation_data['attributes'] ) ) {
			foreach ( $variation_data['attributes'] as $attr_name => $attr_value ) {
				$decoded_slug = urldecode( $attr_value );
				$taxonomy = str_replace( 'attribute_', '', $attr_name );
				$term = get_term_by( 'slug', $decoded_slug, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) {
					$size_parts[] = $term->name;
				} else {
					// Fallback: try variation object
					$var_attrs = $variation->get_attributes();
					if ( isset( $var_attrs[ $attr_name ] ) ) {
						$size_parts[] = $var_attrs[ $attr_name ];
					} else {
						$size_parts[] = $decoded_slug;
					}
				}
			}
		}

		return implode( ', ', $size_parts );
	}

	/**
	 * Prepare all rows for a product (simple = 1 row, variable = 1 row per variation).
	 *
	 * @param WC_Product $product
	 * @return array Array of rows (each row is array of 22 values)
	 */
	private static function prepare_product_rows( $product ) {
		$rows = array();
		
		$parent_sku = $product->get_sku() ?: '';
		$parent_name = $product->get_name();
		$description = self::clean_description( $product->get_description() ?: '' );
		$wc_price = (float) $product->get_price();
		$markup = BMagniv_Wolt_Config::price_markup_percent();
		
		// Get display categories (filters mirakl prefixes)
		list( $primary_cat_name, $sub_cat_name ) = self::get_display_category( $product );

		// Get all gallery images with proper URL encoding
		$gallery_images = self::get_image_urls( $product );

		// Calculate base Wolt price
		$wolt_price = round( $wc_price * ( 1 + $markup / 100 ), 2 );

		if ( $product->is_type( 'variable' ) ) {
			// Variable product: one row per variation
			$variations = $product->get_available_variations();
			foreach ( $variations as $variation_data ) {
				$variation = wc_get_product( $variation_data['variation_id'] );
				if ( ! $variation ) {
					continue;
				}

				// Get variation size name (decoded, human-readable)
				$size = self::get_variation_size_name( $variation_data, $variation );

				// Variation price
				$var_price = (float) $variation->get_price();
				if ( $var_price > 0 ) {
					$var_wolt_price = round( $var_price * ( 1 + $markup / 100 ), 2 );
				} else {
					$var_wolt_price = $wolt_price;
				}

				// Variation SKU (for size_sku field) - get single SKU, not concatenated
				$var_sku = $variation->get_sku() ?: '';

				// Variation stock handling - use actual stock for this sync file
				$var_stock = $variation->get_stock_quantity();
				$var_manage_stock = $variation->get_manage_stock();
				$var_in_stock = $variation->is_in_stock();
				$var_quantity = $var_manage_stock && null !== $var_stock ? max( 0, (int) $var_stock ) : 0;
				
				// For this one-time sync file, use actual stock quantity
				$number_of_units = $var_quantity > 0 ? $var_quantity : ( $var_in_stock ? 1 : 0 );
				
				// Enabled field
				$enabled = $var_in_stock ? 'YES' : 'NO';

				// Item name: product title + variation size name
				$item_name = $parent_name;
				if ( $size ) {
					$item_name .= ' | ' . $size;
				}

				// Get GTIN from product meta, but leave blank for SKUs starting with 1228322
				$gtin = '';
				if ( $parent_sku && 0 !== strpos( $parent_sku, '1228322' ) ) {
					$gtin = $product->get_meta( '_gtin' ) ?: '';
				}

				$rows[] = array(
					$primary_cat_name,           // category_name
					$sub_cat_name,               // Sub category name
					$item_name,                  // Item name
					$parent_sku,                 // Item_sku (parent SKU, not variation SKU)
					$size,                       // Size (human-readable variation name)
					$var_sku,                    // size_sku (variation SKU, blank for simple)
					$description,                // description (cleaned)
					$gallery_images[0] ?: '',    // Image URL 1
					$gallery_images[1] ?: '',    // Image URL 2
					$gallery_images[2] ?: '',    // Image URL 3
					$gallery_images[3] ?: '',    // Image URL 4
					$gallery_images[4] ?: '',    // Image URL 5
					$var_wolt_price,             // price (with markup)
					$enabled,                    // enabled (YES/NO)
					'',                          // weight_in_grams (blank)
					'',                          // volume_in_ml (blank)
					$number_of_units,            // number_of_units (actual stock for sync)
					'units',                     // display_unit
					18,                          // vat_percentage
					0,                           // alcohol_percentage
					$gtin,                       // gtin (from _gtin meta, blank if SKU starts with 1228322)
				);
			}
		} else {
			// Simple product: one row
			
			// Stock handling for simple product - use actual stock for sync
			$stock = $product->get_stock_quantity();
			$manage_stock = $product->get_manage_stock();
			$in_stock = $product->is_in_stock();
			$quantity = $manage_stock && null !== $stock ? max( 0, (int) $stock ) : 0;
			
			// For this one-time sync file, use actual stock quantity
			$number_of_units = $quantity > 0 ? $quantity : ( $in_stock ? 1 : 0 );
			
			// Enabled field
			$enabled = $in_stock ? 'YES' : 'NO';

			// Get GTIN from product meta, but leave blank for SKUs starting with 1228322
			$gtin = '';
			if ( $parent_sku && 0 !== strpos( $parent_sku, '1228322' ) ) {
				$gtin = $product->get_meta( '_gtin' ) ?: '';
			}

			$rows[] = array(
				$primary_cat_name,           // category_name
				$sub_cat_name,               // Sub category name
				$parent_name,                // Item name
				$parent_sku,                 // Item_sku
				'',                          // Size (blank for simple)
				'',                          // size_sku (blank for simple)
				$description,                // description (cleaned)
				$gallery_images[0] ?: '',    // Image URL 1
				$gallery_images[1] ?: '',    // Image URL 2
				$gallery_images[2] ?: '',    // Image URL 3
				$gallery_images[3] ?: '',    // Image URL 4
				$gallery_images[4] ?: '',    // Image URL 5
				$wolt_price,                 // price (with markup)
				$enabled,                    // enabled (YES/NO)
				'',                          // weight_in_grams (blank)
				'',                          // volume_in_ml (blank)
				$number_of_units,            // number_of_units (actual stock for sync)
				'units',                     // display_unit
				18,                          // vat_percentage
				0,                           // alcohol_percentage
				$gtin,                       // gtin (from _gtin meta, blank if SKU starts with 1228322)
			);
		}

		return $rows;
	}
}