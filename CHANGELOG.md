# BMAGNIV Wolt Integration - Changelog

## Version 0.9.1 (2026-12-01)

### Fix: Options API PATCH uses external_id instead of external_data

- **Root cause**: `PATCH /venues/{venueId}/options/values` was sending `external_data`
  as the identifier field, but Wolt's PATCH endpoints expect `external_id`, `sku`, or
  `gtin` — exactly one of them. `external_data` is only valid on the menu **push**
  (`POST /v1/restaurants/{venueId}/menu`), not on update PATCHes.
- **Fix**: Changed the Options API PATCH payload to use `external_id` instead of
  `external_data`. All variation updates now send the correct identifier field.
- **Version bump:** 0.9.0 → 0.9.1

## Version 0.9.0 (2026-11-26)

### Production readiness: Options API, enabled field, 15-minute cron

- **Wolt API compliance (per Wolt integrations team requirements):**
  - `PATCH /venues/{venueId}/items` now sends `enabled` instead of `in_stock`
    (per Wolt spec: `in_stock` is retail-only and problematic; `enabled` controls
    visibility for restaurant venues).
  - `PATCH /venues/{venueId}/options/values` added for variable product variations.
    Each variation is sent as an option value with `external_data`, `enabled` and
    `price` (minor units). Simple products continue to use the Items API.
  - All PATCH calls batch items into `data[]` arrays (max 100 per call) to avoid
    per-item requests and production timeouts.
- **Cron schedule changed from 10 minutes to 15 minutes** to match Wolt's rate
  limit (1 request per 15 minutes per venue per operation) and prevent
  rate-limit blacklisting in production.
- **Security:** all admin actions verified with `check_admin_referer()` and
  `current_user_can('manage_options')`; REST webhook protected by HMAC-SHA256
  signature verification.
- **Version bump:** 0.8.1 → 0.9.0

## Version 0.8.1 (2026-11-23)

### Fix: stock not reduced for Wolt orders (variable product lookup)

- **Root cause**: Wolt sends the WC product post ID as the item `sku` (e.g. `117338`), but
  `find_product_by_wolt_id()` only looked up by `pos_id`, `sku` (via `wc_get_product_id_by_sku()`),
  and `gtin` — never by direct WC product ID. So the product was never found and stock was never reduced.
- **Fix**: Added a direct WC product ID lookup in `find_product_by_wolt_id()` — when the `sku` is numeric,
  it now tries `wc_get_product( (int) $sku )` as a fallback. Added detailed debug logging at every lookup step
  (pos_id, SKU, direct ID, GTIN) so the matching path is visible in the log.
- **Wolt badge CSS**: added `admin_head` output with light blue (#54bce1) badge styling for Wolt orders,
  matching the Super-Pharm badge style but in Wolt colors.

## Version 0.8.0 (2026-11-23)

### Variable product stock reduction + Wolt order badge

- **Variable product stock reduction**: when a Wolt order contains a variable
  product (Wolt sends the parent WC product ID as SKU), stock is now reduced
  from the variation with the highest available stock quantity, instead of
  relying on `wc_reduce_stock_levels()` which cannot determine the correct
  variation. Simple products continue to have stock reduced directly.
  - Added `BMagniv_Wolt_Orders::reduce_wolt_order_stock()` - iterates Wolt
    order items, finds the matching WC product, and reduces stock per item.
    Variable products: finds the variation managing stock with the highest qty
    and reduces stock from it. Simple products: reduces stock directly.
  - Replaced `wc_reduce_stock_levels()` call in `create_wc_order_from_wolt()`
    with the new method.
- **Wolt order badge**: integrated "Super-Pharm" style badge for Wolt orders
  (based on `_wolt_order_id` meta, same concept as `_mirakl_order_id`).
  - Badge appears on the WooCommerce orders list (legacy + HPOS) and on the
    order edit page, showing order status (completed/cancelled/open) and a
    zero-amount warning when applicable.
  - Added quick filter "כל הזמנות וולט" (all Wolt orders) on the orders list.
  - Added `bm_wolt_is()`, `bm_wolt_badge()`, and related admin display methods
    in `class-admin.php`.

## Version 0.7.0 (2026-11-22)

### Webhook signature diagnostics + order queue logging

- **Webhook signature debug logging**: `verify_signature()` now logs when the
  Wolt-SIGNATURE header or webhook secret is missing, and logs the received vs
  computed signature prefixes (secret first/last 4 chars only - never the full
  secret) when verification fails, so webhook 401 rejections are diagnosable.
- **Inbox stored logging**: `receive()` now logs when a new notification is
  stored in `bmagniv_wolt_inbox` (and when duplicates are skipped), so you can
  confirm Wolt notifications are reaching WordPress.
- **Inbox queue logging**: `process_inbox()` now logs the count of unprocessed
  notifications in the queue (or that the queue is empty).
- **Order creation hints**: dry-run notifications now include a hint to enable
  "מצב ייצור - הזמנות"; order creation and Wolt order fetch failures are
  logged explicitly.
- **Order item match logging**: `add_order_items()` now includes `match_by`
  (found/not_found) per item so unmatched Wolt order line items are visible.

## Version 0.6.9 (2026-11-18)

### Log rotation (max 10 MB) + order sync debug logging

- **Log file rotation**: the debug log file is now capped at 10 MB. When it exceeds
  the limit, the oldest lines are trimmed to keep the file under ~9 MB, so new
  lines can keep being written. Prevents the log file from growing unbounded.
- **Order sync debug logging**: added detailed log lines at every step of the
  Wolt order flow so you can trace exactly what happens when an order is placed:
  - Webhook received and stored in inbox
  - Order notification processed (dry-run vs production mode)
  - WC order created from Wolt order
  - Stock reduced on WC products (`wc_reduce_stock_levels`)
  - Each order item matched to a WC product by SKU/pos_id/gtin (or logged as
    unmatched if no product found)
  - Unknown order statuses logged as warnings

## Version 0.6.8 (2026-11-18)

### Cron deduplication fix

- **Root cause of duplicate cron log lines**: `schedule()` runs on every
  `init()` (every page load + every wp-cron.php hit). When the server cron
  hits `wp-cron.php`, the same cron event could fire multiple times
  simultaneously, producing duplicate `Cron התחיל/הסתיים` log lines.
- **Fix**: added static deduplication in each cron run method
  (`run`, `run_batch`, `run_inbox`, `run_order_reconcile`) — tracks the
  last `started_at` per hook name and skips duplicate calls with the same
  timestamp.
- **Queue note**: `bmagniv_wolt_sync_queue` items stay in the DB option
  until `process_batch()` successfully syncs and removes them. Failed syncs
  (earlier HTTP 400 errors) leave items in the queue — that's why items show
  even without making changes.

## Version 0.6.7 (2026-11-18)

### Cron scheduling fix: register schedules on every plugin load

- **Root cause**: `schedule()` was only called via `register_activation_hook`, so
  updating the plugin while already active never registered the new
  `bmagniv_wolt_order_reconcile` cron event — the order reconciliation cron
  never ran.
- **Fix**: `schedule()` is now called from `init()` on every plugin load, so
  new cron schedules are registered immediately after an update.
- Reminder: WordPress cron is triggered by page loads, not a real server timer.
  If you use `DISABLE_WP_CRON`, configure a real server cron to call
  `wp-cron.php` regularly (or use `wp bmagniv-wolt refresh` for token refresh).

## Version 0.6.6 (2026-11-18)

### Order reconciliation cron + cron start/end logging

- **New cron: order reconciliation** (`bmagniv_wolt_order_reconcile`, every 15 minutes).
  - Finds WC orders created from Wolt (`_wolt_order_id` meta) that haven't been
    marked as stock-deducted yet (webhook may have been missed or failed).
  - For each order, fetches full details from Wolt via `GET /v2/orders/{orderId}`,
    extracts item SKU + ordered qty, finds the matching WC product by SKU, and
    reduces stock on that product.
  - Marks each processed order with `_wolt_stock_deducted = 'yes'` to prevent
    double stock reduction.
  - Note: Wolt has **no order-listing API** (only `GET` by order ID), so this
    reconciles orders we already know about from WC — it cannot discover orders
    we never heard about. Webhooks remain the primary order path.
- **Cron start/end time logging**: every cron job (daily token refresh, batch
  sync, inbox processing, order reconciliation) now logs `Cron התחיל: <name>`
  at start and `Cron הסתיים: <name>` at end with duration in ms, so you can
  verify crons are running correctly.

## Version 0.6.5 (2026-11-18)

### Variable product inventory fix: aggregate stock from variations (class-menu.php)

- **Root cause**: For variable products, stock is managed at the variation level,
  but Wolt uses the **parent product ID** as SKU. The parent product typically has
  `manage_stock = false`, so the inventory PATCH was skipped entirely — Wolt's
  inventory count was never updated, even when variation stock changed.
- **Fix**:
  - Variable (parent) products now aggregate stock from all variations that
    manage stock: sums `stock_quantity` across variations, sets `manage_stock`
    and `quantity` accordingly for the inventory PATCH.
  - Variation products are **skipped** in the sync entirely — Wolt uses the
    parent product ID as SKU, so variation patches would never match a Wolt item.
    The parent handles both price and inventory.
- Price sync continues to work as before (parent price is sent).

## Version 0.6.4 (2026-11-18)

### Inventory sync fix: only send inventory for stock-managed products (class-menu.php)

- **Root cause**: the inventory PATCH was sending `inventory: 0` for every product
  that doesn't manage stock (manage_stock=false, quantity=null). Wolt interpreted
  this as "set inventory to 0", overwriting any manually-set inventory count in
  Wolt's admin dashboard. The user reported: set inventory to 10 in Wolt, after
  sync it shows 0.
- **Per Wolt kit docs**: `in_stock` controls visibility (on `PATCH /items`),
  `inventory` is an optional count (on `PATCH /items/inventory`) that does NOT
  change visibility. Sending `inventory: 0` alone leaves the item on sale but
  sets the count to 0.
- **Fix**:
  - Price PATCH (`/items`): now includes `in_stock` field (was missing).
  - Inventory PATCH (`/items/inventory`): only includes products that actually
    manage stock (`manage_stock=true` AND `quantity` is not null). Products
    without stock management are excluded — their inventory count is never
    reset to 0.
  - Removed `in_stock` from the inventory PATCH (it belongs on the items PATCH).

## Version 0.6.3 (2026-11-18)

### PATCH payload: send only sku (= WordPress product post ID), drop external_id (class-menu.php)

- **Root cause of HTTP 400**: Wolt's PATCH requires **exactly one** of `external_id`, `sku`, or `gtin` per item. We were sending both `sku` AND `external_id`, which Wolt rejects. Empty `external_id` values also caused "Must not be blank" and "No duplicates allowed for external_id" errors.
- **Fix**: The PATCH payload now sends ONLY `sku` (= WordPress product post ID). `external_id` is no longer included in the payload at all — per Wolt dev team instruction ("פיילואד שיהיה sku ולא external_id").
- **Inventory PATCH**: `inventory` field is now always included (0 when stock is not managed/unknown). Wolt requires it on every item in the inventory PATCH — previously it was omitted for unmanaged stock, causing "Missing required creator property 'inventory'".
- Price stays in minor units (unchanged, e.g. 2590 for ₪25.90).
- Debug log and sync-path summary updated to reflect `sku`-only payload.

## Version 0.6.2 (2026-11-18)

### Payload now sends sku (= WordPress product post ID) instead of external_id (class-menu.php)

- **Per Wolt development team feedback**: the PATCH payload now includes `sku`
  (set to the WordPress product post ID) as the item identifier, and
  `external_id` set to the WooCommerce product's actual SKU. Previously only
  `external_id` was sent, which Wolt does not use for matching.
- Price PATCH and inventory PATCH payloads both carry `sku` + `external_id`.
- Sync-path summary and debug log now show both `wolt_sku` (sent as `sku`) and
  `external_id` (sent as `external_id`) per item.
- Queue removal maps back by product_id (tracked per batch) instead of
  comparing external_id strings.
- Pricing is unchanged (already in minor units, e.g. 1290 for ₪12.90).

## Version 0.6.1 (2026-11-17)

### Full Request + Response Logging for Every Wolt API Call (class-menu.php)

- **PATCH** (`send_patch`): every call now logs one clean line `Wolt API PATCH {price|inventory} - HTTP {code}` containing the FULL request (method, full URL, headers with the Authorization token masked as `Bearer ***masked***`, full JSON payload) and the FULL response (HTTP code, reason phrase, complete response body) - including network errors (`WP_Error`) and error statuses. Nothing is truncated.
- **GET menu snapshot** (`get_menu_snapshot_raw`): logs `Wolt API GET menu - HTTP {code}` with the full URL and the full response body, including the presigned `resource_url` Wolt returns for the snapshot download.
- **Snapshot poll** (`poll`): logs `[DEBUG] poll menu snapshot - HTTP {code}` with the full presigned URL and the full response body; a READY snapshot body (the entire menu, typically hundreds of KB) is capped at 3000 chars in the log with a byte-size note, since the full catalog is available via `wp bmagniv-wolt items`.
- **Summary dedup**: the final sync-path summary ('סיכום סנכרון לוולט - נתיב מלא') no longer duplicates response bodies - it references the per-step HTTP codes, while the per-call lines above hold the full request/response data.
- Purpose: the log file can be shared as-is with the Wolt development team for debugging, with no secrets exposed.

## Version 0.6.0 (2026-11-17)

### New Feature - External ID Validation Against Wolt's Menu (class-menu.php)

- **Bug fixed**: Wolt's PATCH only updates items that already exist on the menu (matched by external_id/sku/gtin) and silently ignores unknown ids - so syncs could return 202 without doing anything.
- **Fix**: Before each sync, every product is validated against Wolt's live menu:
  1. Match by WC product SKU (against external_id AND sku in Wolt)
  2. If not found, match by the WC product ID (handles venues where items were created with the WC ID)
  3. Compare the item title (normalized, 75% similarity threshold) to confirm it is the same item
- Unresolved products are NOT sent, with a clear warning log. Syncs only proceed with verified identifiers.

### Logging Overhaul (all files)

- **Deduplication**: removed the repeated "חישוב מחיר וולט" line (fired per calculation), and "already in queue" now logs once per product per request instead of once per hook.
- **Single consolidated debug line per item** ('בונה PATCH לוולט') with the full patch data.
- **Full sync-path summary**: every sync ends with 'סיכום סנכרון לוולט - נתיב מלא' containing per-item data (product, sku, resolved external_id, match method, title match, WC price, Wolt price after markup, price in minor units, quantity) and the FULL Wolt response for each step (price PATCH, inventory PATCH).
- **Admin display**: log contexts longer than 300 chars are truncated in the table (full data remains in the log table and file).
- **Clear log**: new "נקה יומן" button on the admin page truncates the log table and deletes the log file.
- **Log file protection**: the fallback wp-content directory is now fully denied (Apache 2.4 `Require all denied` + 2.2 `Deny from all`, whole directory not just the file) with an index.php guard; when possible the log stays outside the web root entirely.
- **Sync mode clarity**: logs now explicitly distinguish the plugin's sync-mode toggle from the Wolt API environment (`sync_mode` + `wolt_env`).

### Robustness

- try/catch wrappers added around the menu snapshot fetch, item verification, PATCH sending, and clear-log action.

## Version 0.5.2 (2026-11-17)

### Critical Fix - Products Not Entering Sync Queue (class-menu.php)

- **Problem**: Products whose price or quantity was updated in the admin never entered `bmagniv_wolt_sync_queue`, so Wolt never received the price/qty update via API.
- **Root cause**: Coverage of WooCommerce save hooks was incomplete, and `woocommerce_product_set_stock(_status)` was registered with wrong arg counts. Price-only edits (admin edit, quick edit, bulk edit, REST, import) triggered nothing.
- **Fix**: Now hooks the real WooCommerce save hooks with correct signatures:
  - `woocommerce_update_product` / `woocommerce_new_product` (admin edit, quick edit, bulk edit, REST, import)
  - `woocommerce_update_product_variation` / `woocommerce_new_product_variation`
  - `woocommerce_product_object_updated_props` (logs exactly which props changed - price, regular_price, sale_price, stock_quantity...)
  - `woocommerce_(product|variation)_set_stock(_status)` with correct arg counts (3 for status hooks)
- **Guarantees**: Every **published** product whose price or qty is updated enters the sync queue (variations queue their parent too). Non-published products are skipped with a debug log explaining why.
- **Files**: `class-menu.php`

### Debug Logging (class-menu.php, class-helpers.php, class-log.php, class-config.php, class-admin.php)

- New `debug` log level + `BMagniv_Wolt_Log::debug()`, controlled by a "לוג דיבוג - סנכרון מוצרים" toggle in settings (default: ON).
- Debug entries now cover the whole price/qty sync pipeline:
  - Which props changed on each product save (`changed_props`, `sync_triggers`)
  - Why a product was queued or skipped (hook source, status, price, regular/sale price, stock, manage_stock, in_stock, already-in-queue)
  - PATCH payload construction (`build_price_patch`, `build_inventory_patch`)
  - Wolt API PATCH results (sent external_ids, HTTP code, response body)

### Fix - Missing BMagniv_Wolt_Log::warning() (class-log.php)

- **Problem**: `class-menu.php` (`process_batch`, `push_full_menu`) calls `BMagniv_Wolt_Log::warning()` but the method did not exist - a PHP fatal error whenever a batch sync failed.
- **Fix**: Added `warning()` method.
- **File**: `class-log.php`

### New Feature - Verify Item Price in Wolt (class-menu.php, class-admin.php, class-cli.php)

- **Problem**: `PATCH /venues/{id}/items` returns `202 Accepted` with an empty body - Wolt processes the update asynchronously, so there is no way to see from the PATCH response whether the price actually changed.
- **Fix**: New `BMagniv_Wolt_Menu::fetch_venue_item()` uses `GET /v2/venues/{id}/menu`, polls the returned `resource_url` until status `READY`, then looks up the item by external_id/SKU and reports its live `price` (minor + major units), `enabled` and `inventory_mode`.
- **Admin**: New test "בדיקת מחיר מוצר בוולט (לפי SKU/מזהה)" in the manual tests form (requires venue + item external_id).
- **CLI**: `wp bmagniv-wolt item <sku>` - e.g. `wp bmagniv-wolt item 1228322863052`.
- **Fix (poll)**: The S3 presigned `resource_url` must be polled WITHOUT the `Authorization` header - S3 rejects requests carrying both a query signature and an Authorization header. Also polls up to 8 attempts and logs the raw poll response (HTTP + body snippet) when status is empty or PENDING.
- **Fix (log table)**: The log table overflowed under the fixed admin sidebar. Now wrapped in a scroll container with fixed layout and word-breaking on the JSON context column; shows debug/warning level labels and 50 entries.

### Clarification & Diagnostics (class-menu.php, class-cli.php)

- **Log wording**: "שולח עדכונים לוולט (Production)" renamed to "שולח עדכונים לוולט (מצב סנכרון ייצור דלוק - שליחה אמיתית)". The sync_details context now includes `wolt_env` (development/production) and `sync_mode`, so the plugin's sync-mode toggle is no longer confused with the Wolt API environment.
- **Item-not-found diagnostics**: when the price check can't find the SKU in Wolt's menu, the debug log now dumps every item on Wolt's menu (external_id, sku, name, price) so the external_id mapping can be compared and fixed. New CLI command `wp bmagniv-wolt items [--venue=<id>]` lists the same.

## Version 0.5.1 (2026-11-08)

### Security Fixes (Critical)

#### 1. Admin Settings: Secret Fields Removed from POST Handling (class-admin.php)
- **Problem**: `action_save_settings()` was still calling `update_option()` for secret fields (shop_id, client_id, client_secret, enc_key, webhook_secret) even though they were removed from the admin form
- **Fix**: Removed 5 `update_option()` calls for secret fields; secrets now ONLY come from wp-config.php constants
- **File**: `class-admin.php` - `action_save_settings()`

#### 2. Secret Generation: Production-Safe (class-store.php, class-config.php)
- **Problem**: `maybe_generate_secrets()` ran on every activation, even in production; getters fell back to DB options in production
- **Fix**: 
  - `maybe_generate_secrets()` only runs in development environment
  - In production, all secrets (enc_key, webhook_secret, client_id, client_secret, shop_id) ONLY come from wp-config.php constants
  - Removed logging of key_prefix/secret_prefix
  - Added `is_*_configured()` methods for admin UI status display
- **Files**: `class-store.php`, `class-config.php`

#### 3. Path Traversal Protection in Export Download (class-admin.php)
- **Problem**: `action_download_export()` used user-supplied filename directly in `WP_CONTENT_DIR . '/' . $filename` with `unlink()` - path traversal via `../` possible
- **Fix**: 
  - `basename()` on filename
  - Regex validation: `^bmagniv-wolt-export-\d{8}-\d{6}\.(csv|xlsx)$`
- **File**: `class-admin.php` - `action_download_export()`

#### 4. Webhook Invalid Signature Rate Limiting (class-webhook.php)
- **Problem**: Every invalid signature request logged to DB and file - could flood logs
- **Fix**: Rate limit invalid signature logging to max 1 per 10 minutes using transient
- **File**: `class-webhook.php` - `receive()`

#### 5. OAuth Activation Link Logging (class-oauth.php)
- **Problem**: `build_activation_link()` logged full state and activation URL
- **Fix**: Removed `state` and `activation_link` from log output
- **File**: `class-oauth.php` - `build_activation_link()`

#### 6. Duplicate Admin Action Registration (class-admin.php, class-menu.php)
- **Problem**: `admin_post_bmagniv_wolt_sync_menu` registered twice (Admin + Menu); Admin version called private method
- **Fix**: Removed duplicate registration from class-admin.php; only class-menu.php registers it
- **Files**: `class-admin.php`, `class-menu.php`

### Functional Fixes

#### 7. Variation SKU Handling & Correct Hooks (class-menu.php, class-helpers.php)
- **Problem**: Variable products sent with parent SKU; `woocommerce_product_save` not a real WC hook
- **Fix**: 
  - Replaced `woocommerce_product_save` with `woocommerce_update_product` and `woocommerce_update_product_variation`
  - `get_product_external_id()` returns raw SKU (variation SKU for variations)
  - Batch sending in chunks of 100 items
- **Files**: `class-menu.php` (init, sync_products_to_venue), `class-helpers.php` (`get_product_external_id`)

#### 8. Order Status strtolower & Mapping (class-orders.php)
- **Problem**: `update_wc_order_from_wolt` didn't lowercase status; `ready` incorrectly mapped to completed
- **Fix**: 
  - Added `strtolower()` in `update_wc_order_from_wolt`
  - Added 'canceled' (single L) to status map
  - Prevent backward transitions from completed/cancelled/refunded/failed
  - `ready` → `wc-processing` (not completed); `delivered` → `wc-completed`
- **File**: `class-orders.php` - `update_wc_order_from_wolt()`, `update_wc_order_status()`

#### 9. Order Line Prices from Wolt unit_price (class-orders.php)
- **Problem**: Line items used site price, total used Wolt price - invoice mismatch
- **Fix**: Line items already use `unit_price['amount']` from Wolt (minor units → major); verified correct
- **File**: `class-orders.php` - `add_order_items()`

#### 10. Price Calc Test Expectation (class-admin.php)
- **Problem**: Test expected 130.00 but new rounding gives 130.90
- **Fix**: Updated test expectation to 130.90 with explanatory message
- **File**: `class-admin.php` - `run_test()` price_calc case

### Minor Improvements

- **Split Production Mode**: Two separate toggles - "הזמנות" (orders) and "סנכרון מוצרים" (sync)
- **Batch Queue**: Only removes successfully sent items from queue (`process_batch`)
- **Log File Protection**: Auto .htaccess, outside web root when possible

---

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