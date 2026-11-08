# BMAGNIV Wolt Integration - Changelog

## Version 0.5.0 (2026-11-08)

### Critical Fixes

#### 1. Duplicate Orders Prevention (class-orders.php)
- **Problem**: `get_posts` only searches 'publish' status, missing existing orders in other statuses
- **Fix**: Replaced with `wc_get_orders()` which searches all order statuses by default
- **Files**: `class-orders.php` - `create_wc_order_from_wolt()`, `update_wc_order_status()`, `update_wc_order_from_wolt()`

#### 2. Undefined $item Variable in add_order_items (class-orders.php)
- **Problem**: `$item->add_meta_data()` called on undefined variable when product found
- **Fix**: Use `$item_id = $order->add_product()` return value, then `$item = $order->get_item($item_id)`
- **File**: `class-orders.php` - `add_order_items()`

#### 3. External ID Prefix Removal (class-helpers.php)
- **Problem**: `get_product_external_id()` added "sku_" prefix, breaking Wolt matching
- **Fix**: Return raw SKU for simple products, variation SKU for variations; fallback to WC ID
- **File**: `class-helpers.php` - `get_product_external_id()`

#### 4. Products Without Stock Management (class-menu.php, class-helpers.php)
- **Problem**: Products without stock management sent with quantity=0, marked as out of stock
- **Fix**: Send `null` quantity (omitted from PATCH), only send `in_stock` boolean
- **Files**: `class-menu.php` - `sync_products_to_venue()`, `class-helpers.php` - `build_inventory_patch()`

#### 5. Remove Full Menu Push Button (class-menu.php, class-admin.php)
- **Problem**: Full menu push (POST) deprecated; Wolt creates items via UI, we only PATCH price/stock
- **Fix**: Removed "full" sync type from admin, deprecated `push_full_menu()`, only batch (PATCH) available
- **Files**: `class-menu.php`, `class-admin.php`

### Money & Stock Fixes

#### 6. VAT Rate Update: 17% → 18% (class-helpers.php, class-orders.php)
- **Problem**: VAT hardcoded at 17%, Israel VAT is 18%
- **Fix**: Updated `build_menu_item()` to 18%; `set_order_total()` calculates tax as `total * 18/118`
- **Files**: `class-helpers.php` - `build_menu_item()`, `class-orders.php` - `set_order_total()`

#### 7. Stock Reduction on Order Creation (class-orders.php)
- **Problem**: Wolt orders didn't reduce WooCommerce stock
- **Fix**: Added `wc_reduce_stock_levels($order_id)` after order creation
- **File**: `class-orders.php` - `create_wc_order_from_wolt()`

#### 8. Order Status Mapping & Cancellation Handling (class-orders.php)
- **Problem**: `ready` → `completed` (wrong), no cancellation handling, no stock restoration
- **Fix**: 
  - `ready` → `wc-processing` (not completed)
  - `delivered` → `wc-completed`
  - `rejected`/`cancelled` → `wc-cancelled` + `wc_increase_stock_levels()` to restore stock
- **File**: `class-orders.php` - `update_wc_order_status()`

#### 9. Remove Product Tag from Orders (class-orders.php)
- **Problem**: `wp_set_object_terms($order_id, 'wolt', 'product_tag')` - wrong taxonomy for orders
- **Fix**: Removed tag assignment; `_wolt_order_id` meta is sufficient
- **File**: `class-orders.php` - `create_wc_order_from_wolt()`

#### 10. Price Rounding to .90 Endings (class-helpers.php)
- **Problem**: Standard rounding, need upward rounding to .90 endings
- **Fix**: `calculate_wolt_price()` rounds UP to nearest .90 (e.g., 259.87→259.90, 260.10→260.90)
- **File**: `class-helpers.php` - `calculate_wolt_price()`

### Security Improvements

#### 11. Secrets Hidden in Admin (class-config.php, class-admin.php)
- **Problem**: Secrets (Encryption Key, Webhook Secret, Client ID/Secret) displayed in plain text
- **Fix**: Admin shows only "מוגדר" (configured) / "חסר" (missing); values must be set in wp-config.php
- **Files**: `class-config.php` - added `is_*_configured()` methods; `class-admin.php` - display status only

### Minor Improvements

#### - Batch Queue: Only Remove Successfully Sent Items (class-menu.php)
- **Problem**: Queue cleared even if API calls failed
- **Fix**: `process_batch()` tracks successes, only removes synced items from queue
- **File**: `class-menu.php` - `process_batch()`, `sync_products_to_venue()`

#### - Split Production Mode: Orders vs Sync (class-config.php, class-admin.php)
- **Problem**: Single toggle controlled both orders and product sync
- **Fix**: Two separate toggles: "מצב ייצור - הזמנות" and "מצב ייצור - סנכרון מוצרים"
- **Files**: `class-config.php` - `is_production_mode()` / `is_sync_production_mode()`, `class-admin.php` - two checkboxes

### Other Fixes

- **Log File Protection** (class-config.php, class-log.php): Log file moved outside web root when possible; .htaccess auto-generated to deny access
- **GTIN Logic** (class-export.php): Blank for SKUs starting with `1228322`, otherwise from `_gtin` meta
- **Category Filtering** (class-export.php): Removes "mirakl - " prefix from category names
- **Description Cleanup** (class-export.php): Strips HTML, removes price/sale/shipping/pickup lines
- **Image URLs** (class-export.php): Dynamic domain via `home_url()`, Hebrew filenames URL-encoded
- **Variation Size Names** (class-export.php): Properly decoded from URL-encoded slugs
- **SKU Concatenation Fix** (class-export.php): `Item_sku` uses parent SKU, `size_sku` uses variation SKU (single values)

---

## Version 0.4.4 (2026-11-08)

### Export File Fixes (class-export.php)
1. **Variation Size Names** - Fixed URL decoding for Hebrew size names (e.g., "גיל 3-4" instead of `%d7%92%d7%99%d7%9c-3-4`)
2. **Category Name** - Filters out "mirakl - " prefix from category names
3. **number_of_units** - Uses actual stock quantity for sync file
4. **Description Cleanup** - Strips HTML, removes price/sale/shipping/pickup lines
5. **Image URLs** - Dynamic domain via `home_url()`, Hebrew filenames URL-encoded
6. **SKU Concatenation Fix** - Single SKU values (parent for Item_sku, variation for size_sku)

---

## Version 0.4.3 (2026-11-08)

- Fixed duplicate Encryption Key / Webhook Secret fields in admin
- Log file protection (.htaccess auto-generation)
- GTIN logic: blank for SKUs starting with `1228322`
- PhpSpreadsheet optional (CSV fallback)
- Dynamic URLs for dev/prod environments

---

## Version 0.4.2 (2026-11-08)

- Fixed duplicate Encryption Key / Webhook Secret fields in admin (v0.4.2)

---

## Version 0.4.1 (2026-11-08)

- Complete rewrite of export to match Wolt's 22-column template
- Fixed headers: `category_name, Sub category name, Item name, Item_sku, Size, size_sku, description, Image URL 1-5, price, enabled, weight_in_grams, volume_in_ml, number_of_units, display_unit, vat_percentage, alcohol_percentage, gtin`
- Variation handling: parent SKU for Item_sku, variation SKU for size_sku
- Price = WC price + markup%

---

## Version 0.4.0 (2026-11-08)

- CSV fallback for export (no PhpSpreadsheet required)
- Auto-generated secrets on activation
- Dynamic redirect/webhook URLs
- Detailed sync logging

---

## Version 0.3.x (2026-11-02)

- Initial SSIO OAuth implementation
- Webhook handling with HMAC verification
- Token refresh cron
- Basic admin UI