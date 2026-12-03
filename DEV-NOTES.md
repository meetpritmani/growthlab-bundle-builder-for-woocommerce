# GrowthLab Bundle Builder — Developer Notes

Internal notes. Not shipped in the release zip.

## 1. Architecture as of 1.2.1 (before this release)

### Bootstrap
- `growthlab-bundle-builder-for-woocommerce.php` defines constants and boots `GLBBWC_Plugin` (singleton).
- `GLBBWC_Plugin` declares HPOS (`custom_order_tables`) and `cart_checkout_blocks` compatibility on `before_woocommerce_init`. On `plugins_loaded` it bails with an admin notice unless WooCommerce 8.0 or newer is active, then instantiates every subsystem.
- 1.2.1 had no DB version option and no upgrade routine. Older data was handled entirely by read-time fallbacks in the model.

### Data model: bundles
A bundle is a `glbbwc_bundle` custom post (public, `show_in_rest => false`, so it uses the classic editor; listed under the WooCommerce menu). Settings are post meta:

| Meta key | Since | Meaning |
|---|---|---|
| `_glbbwc_slots` | 1.1 | List of `{id, categories[], count}`; since 1.3 also `min`, `max`, `repeat` |
| `_glbbwc_categories` | 1.0 | Union of all slot categories (kept in sync for legacy reads) |
| `_glbbwc_item_count` | 1.0 | Sum of slot counts; since 1.3, the sum of slot maximums |
| `_glbbwc_price` | 1.0 | Flat bundle price (used by the `fixed` pricing mode) |
| `_glbbwc_pricing_mode` | 1.3 | `fixed` / `sum` / `percent` / `fixed_off`; absent → `fixed` |
| `_glbbwc_discount` | 1.3 | Percentage or amount for `percent` / `fixed_off` |
| `_glbbwc_active` | 1.0 | `yes` / `no` |
| `_glbbwc_product_id` | 1.0 | ID of the backing WC product |
| `_glbbwc_catalog_visible` | 1.2 | `yes`, or absent (absent means hidden) |
| `_glbbwc_shop_categories` | 1.2 | Where the bundle itself is listed in the shop |
| `_glbbwc_gallery_ids` | 1.2 | Gallery attachment IDs |
| `_glbbwc_stock_limit` | 1.2 | Optional cap; `''` means none |

- **Backing product.** Each bundle owns a virtual `WC_Product_Simple` (`sync_product()`), which carries `_glbbwc_bundle_id` pointing back at the bundle.
  - Its status mirrors the bundle's, and its visibility and categories come from the Shop Listing box.
  - `manage_stock` is false. Its stock **status** is derived from component stock.
  - Since 1.3 its price is the bundle's lowest possible price (`get_from_price()`).
- **Availability** (`get_buildable_quantity()`) is the minimum across slots, found by binary search per slot. See §3.3 for the 1.3 generalisation.

### Cart, orders, discounts (unchanged in shape)
- A bundle is **one cart line**: the backing product, with the selection in cart item data. Pricing is set at `woocommerce_before_calculate_totals` @20.
- The picks are listed via `woocommerce_get_item_data`. Every cart and checkout load re-validates the line (`woocommerce_check_cart_items`).
- At checkout each pick becomes a **zero-priced child `WC_Order_Item_Product`**, so WooCommerce reduces and restores stock natively.
- BOGO / tiered rules (`GLBBWC_Discount_Rules`) apply a virtual `fixed_cart` coupon at `woocommerce_before_calculate_totals` @5. **Bundle lines are excluded.**

## 2. Discrepancies found and how they were resolved

1. **Pricing.** The brief described "sum of items" as the current behaviour, but 1.2.1 charged a **fixed price**. Bundles without a stored mode therefore resolve to `fixed`, and the upgrade routine stores `fixed` explicitly. New bundles also default to `fixed`.
2. **PHP version.** The header said PHP 8.0 and the brief said 7.4. **1.3.0 requires PHP 7.4**.
   - The code was scanned for PHP 8-only syntax and functions.
   - It lints clean on PHP 8.5, and the Local site runs PHP 8.2 with an empty debug log.
   - It has not been executed on a real PHP 7.4 runtime; see TESTING-NOTES.
3. **Shortcode.** `[glbbwc_bundle id=""]` already existed. The new block renders through the same method (`GLBBWC_Frontend::shortcode()`).
4. **WordPress 7.2.** It is at RC4 (final planned for 2026-12-08). The test site runs 7.2-RC4.
   - No new default theme is announced for 7.2, so Twenty Twenty-Five (block theme) is the reference.
   - `WC tested up to: 11.3` (latest stable on wordpress.org: 11.3.1).
5. **SVN trunk readme.** Trunk's readme had lost the "Frequently Bundled With" section that the GitHub copy has. It is restored.

## 3. What 1.3.0 changes

### 3.1 New and changed files
- `includes/class-glbbwc-selection.php` — normalises, converts and describes selections (items). **All** readers of cart and order data go through it.
- `includes/class-glbbwc-upgrade.php` — the `glbbwc_db_version` routine.
- `includes/class-glbbwc-stats.php` — orders and revenue per bundle (HPOS-aware SQL, cached in a transient).
- `includes/class-glbbwc-block.php`, `blocks/bundle/block.json`, `assets/js/bundle-block.js` — the dynamic block, plus the Single Bundle block template.
- `assets/js/bundle-cart-blocks.js` — the block-Cart helper (bundle class and "Edit bundle" link).
- `assets/js/bundle-builder.js` — the picker, rewritten. It reads a per-picker JSON config instead of data attributes.
- Bundle, Cart, Order, Ajax, Frontend and Admin classes — extended in place. Every 1.0–1.2 public method and hook still exists.

### 3.2 Selection items (the new data shape)
```
[ 'slot' => 'slot-0', 'product_id' => 12, 'variation_id' => 0, 'attributes' => [ 'attribute_pa_size' => 'm' ], 'qty' => 1 ]
```
- **Cart item data:**
  - `glbbwc_items` (new);
  - `glbbwc_selected_ids` (still written: the unique product or variation IDs);
  - `glbbwc_price`;
  - `glbbwc_slot_map` (still written for multi-slot bundles).
- **Order line meta:** `_glbbwc_items` and `_glbbwc_regular_total` (new), alongside the 1.x keys.
- **Older data.** Lines and orders without `glbbwc_items` / `_glbbwc_items` are converted on the fly by `GLBBWC_Selection::from_cart_item()` / `from_order_item()`, using the stored slot map or deriving one exactly as 1.1 did.
- **Identical items** (same slot, product, variation and attributes) are merged by adding quantities. A repeat therefore cannot be smuggled into a "pick once" slot by posting the item twice.
- **Variation attributes** are *resolved on the server* (`resolve_variation_attributes()`). Values the variation fixes always win. "Any" values must be options the parent product actually offers.

### 3.3 Slot rules and availability
- Each slot has `min` (0–50), `max` (1–50, ≥ min) and `repeat`. A row without them reads as min = max = count, with no repeats.
- In the admin, a minimum above the maximum raises the maximum (in the browser and on the server).
- **Availability per slot:**
  - *need* is the slot **minimum**; an optional slot never limits the bundle.
  - Each product contributes at most *cap* units per bundle: *cap* is 1, or *need* when repeats are allowed.
  - A variable product's supply is the pooled stock of its purchasable, in-stock variations. Variations managed by the parent share one pool, keyed by `get_stock_managed_by_id()`.
  - With repeats off and min = max, the maths is identical to 1.2.

### 3.4 Order of operations for pricing
Applied per bundle cart line, in this order:

1. **Component sum:** Σ (unit active price × item qty). It uses the variation or product `get_price()`, so component sale prices are included, in the store's "prices entered with/without tax" basis.
2. **Pricing mode** (`GLBBWC_Bundle::calculate_price()`):
   - `sum`: unchanged;
   - `fixed`: `_glbbwc_price`;
   - `percent`: sum × (1 − p/100);
   - `fixed_off`: max(0, sum − amount).

   The result is rounded to store decimals and filtered by `glbbwc_bundle_calculated_price`. The legacy `glbbwc_cart_item_price` filter then runs last.
3. **The line is priced once**, at `woocommerce_before_calculate_totals` @20.
   - The component sum is set as the line's *regular* price, so the block Cart shows the strike-through and the "Save" badge natively.
   - **No sale price is set**, so `is_on_sale()` stays false and coupons with "exclude sale items" behave exactly as in 1.2.
4. **BOGO / tiered rules** (@5) skip bundle lines, and components inside a bundle never count toward a rule set. A bundle discount and a rule discount can never apply to the same unit. This was verified with a "Tops buy 1 get 1" rule: loose tees were discounted, the tee inside the bundle was not.
5. **Customer coupons** (e.g. `TEST10`) are applied by WooCommerce core to the bundle line's price.
6. **Tax** is calculated by WooCommerce on the post-coupon line, using the backing product's tax class. This was verified with an 18% rate: ₹999 bundle → tax ₹179.82; with TEST10 → discount ₹99.90, tax ₹161.84.

"Regular total", "Bundle price" and "You save" are display values: Regular total = step 1, bundle price = step 2, and You save = 1 − 2, shown when greater than 0. The picker computes the same figures in JS, converted to the display basis by a tax ratio taken from the backing product. The cart is always the authority.

### 3.5 Validation
`GLBBWC_Bundle::validate_items()` is the single authority. It runs on add, on edit, on every cart and checkout load, and on order-again.

It checks:
- configured, active and published;
- buildable quantity;
- each item's slot exists and its product is eligible for that slot;
- the repeat rule;
- simple products carry no variation, and variable products carry a published, purchasable child variation with valid attributes;
- in stock;
- per-slot min/max ("Pick 2 more from Tops." / "You can pick at most 3 from Tops.");
- at least one pick in total;
- stock demand per stock owner, multiplied by the bundle quantity.

`validate_selection()` (the 1.0–1.2 signature) converts to items and delegates.

Both filters still fire: `glbbwc_validate_bundle_selection` (legacy arguments) and `glbbwc_validate_bundle_items` (new).

**Cross-line stock check (new).** `GLBBWC_Cart::get_cart_demand()` totals the stock needed across all bundle lines plus plain lines. The add/edit handler and `revalidate_cart()` reject a selection that only fails when combined with the rest of the cart (e.g. two bundles both taking the last pair of Chinos).

### 3.6 Edit bundle
- **Link.** `GLBBWC_Cart::get_edit_url()` builds `bundle-permalink?glbbwc_edit=<cart key>`. The cart item permalink points there (the block Cart's name and image link), the classic cart prints an explicit link, and `bundle-cart-blocks.js` adds one in the block Cart.
- **Opening.** `GLBBWC_Frontend::get_edit_line()` looks the key up in the visitor's **own** cart session only, so an unknown or foreign key is ignored. It is read-only, so no nonce is needed to open the view; saving goes through the nonce-checked AJAX handler.
- **Saving.** The AJAX handler is called with `cart_item_key`. It keeps the line's quantity, validates, then calls `GLBBWC_Cart::replace_line()`:
  1. remove the old line;
  2. add the new one, restoring the old line if the add fails;
  3. drop the old line from "removed items" (no stray Undo link);
  4. move the new line to the old position.

### 3.7 Orders
- Child lines carry `variation_id` and the same `pa_size => m` meta that WooCommerce writes, so the order screen, emails and reports show the options and variation stock is reduced.
- The children are **queued** and added after their parent line: at priority 1 of the next line's hook, or on `woocommerce_before_order_object_save`. They therefore sit directly beneath their bundle in both the classic and Store API checkout. In 1.2 they appeared above it.

### 3.8 Stats
- `GLBBWC_Stats::query()` runs one grouped query over `woocommerce_order_items` / `itemmeta`. It joins `wc_orders` when HPOS is on, `posts` otherwise, and filters statuses with `FIND_IN_SET( status, %s )`.
- It counts processing and completed orders (filterable via `glbbwc_stats_order_statuses`). Revenue is the bundle line's `_line_total` (excluding tax, after coupons); refunds are not subtracted.
- The result is cached in the `glbbwc_bundle_stats` transient (12 h). The transient is cleared on order status change, refund, trash, untrash and delete.
- Verified with HPOS on and off: both give identical figures.

### 3.9 Upgrade routine
- `GLBBWC_Upgrade::maybe_upgrade()` runs on `init` @20 while `glbbwc_db_version` is below `1.3.0`, with a 5-minute lock transient.
- For every bundle (any status, including trash) it writes `_glbbwc_pricing_mode = fixed` if missing, and rewrites the slots into the canonical `{id, categories, min, max, repeat, count}` form (1.0 bundles get a slot built from their categories and item count).
- It only fills in missing values, so it is idempotent, and every reader also falls back on its own.
- Verified against a 1.2.1 bundle, a 1.0 bundle with no slot meta, and a 1.2.1 order: all keep their price and selection, and order-again restores the legacy line at ₹450.

### 3.10 New hooks
- **Filters:**
  - `glbbwc_bundle_pricing_mode`
  - `glbbwc_bundle_calculated_price`
  - `glbbwc_bundle_product_types` (can only narrow `simple`, `variable`)
  - `glbbwc_validate_bundle_items`
  - `glbbwc_picker_config`
  - `glbbwc_picker_max_variations` (default 100)
  - `glbbwc_stats_order_statuses`
- **Action:** `glbbwc_upgraded`
- **JS event:** `glbbwc:selection-change` now also carries `items`, `totals`, `complete`, and per-slot `min` / `max`.

## 4. Tooling (dev only)
- **Seed the test store:** `tools/seed-test-data.php`. It finds everything by SKU, slug, coupon code or seed key and resets it, so re-running it also restores stock. Its categories use `glb-*` slugs, which keeps WooCommerce's sample "Accessories" out of the test bundles.
- **Build the release zip:** `php tools/build-zip.php [outdir]`. Needs the zip extension; left out of the zip itself.
- **Coding standards:** `.phpcs.xml.dist` uses the WordPress standard (WPCS 3). It was run with the PHPCS bundled in the Plugin Check plugin; result: 0 errors, 0 warnings.
- **Plugin Check:** on the built release, "No errors found". On the dev folder it only flags the dev files the zip leaves out.
- **Local WP-CLI:** run from Local's site shell, or with Local's PHP 8.2 binary, its run-time `php.ini` and `mysqli.default_port=10005`.

## 5. Round 2 — fixes after the first test report

- **Shipping (BUG-01).** The backing product is virtual (true since 1.0), so a cart holding only bundles skipped shipping.
  - `GLBBWC_Cart::apply_line_shipping()` sets each bundle line's **runtime** product object to non-virtual when any picked unit `needs_shipping()`, with the picks' combined weight. The stored product is never touched.
  - It runs on `woocommerce_add_cart_item`, on `woocommerce_get_cart_item_from_session`, and in the price pass, which re-runs after an edit.
  - No shipping class is set on the line (documented limitation).
- **BOGO allocation (BUG-02).** A `fixed_cart` coupon is spread by WooCommerce across every line, because `is_valid_for_cart()` is true for every item.
  - `calculate_discount()` now records which product IDs the discounted (cheapest) units belong to.
  - `limit_coupon_items()` on `woocommerce_coupon_get_items_to_apply` (WooCommerce 8.8+) keeps only those lines.
  - On older WooCommerce the total is right but spread, as before.
- **Legacy order layout (BUG-03).** `GLBBWC_Order::group_legacy_children()` on `woocommerce_order_get_items` re-sequences items when read, but only for orders whose first bundle-related item is a child (the pre-1.3 layout). Children are attached to the next bundle line with the same bundle ID. Nothing is written back.
- **Quantity cap (BUG-06).** `GLBBWC_Cart::get_line_max_quantity()` returns min over managed units of floor((stock − demand from other lines) / units per bundle), capped by the bundle's availability cap. It is applied through:
  - `woocommerce_store_api_product_quantity_maximum` (block Cart);
  - a runtime meta (`_glbbwc_line_max`) on the line's product object, read by `woocommerce_quantity_input_max` (classic cart).

  The line is never capped below 1, so an over-limit line can still be reduced.
- **Picker (BUG-04, BUG-05, BUG-07):**
  - Notices live inside the sticky bar and take focus.
  - Mini carts refresh via `wc-blocks_store_sync_required` (the WooCommerce 10+ iAPI cart store), `wc-blocks_added_to_cart`, `wp.data` invalidation and jQuery `added_to_cart`.
  - Variable tiles explain what is missing.
  - Progress = Σ min(slot picks, slot min) / Σ slot min.
- **Test harness note.** Cookie jars must have unique names. curl writes the jar after a script's cleanup, and Windows reuses PIDs, which made one run inherit another's cart.

## 6. Round 3 — fixes after the re-test report

- **BUG-08.** Notices in the sticky bar get a dismiss button, and success notices collapse after 8 s via `scheduleCollapse()`. The collapse is postponed while the pointer hovers the notice or focus is on a control inside it, so View cart stays usable for keyboard users.
- **BUG-09.** `.wp-element-button` on the recommendations button, plus a zero-specificity `:where()` fallback style.
- **Coupon order.** `GLBBWC_Discount_Rules::apply_rules_first()` on `woocommerce_coupon_sort` returns -1 for rule coupons, so they are computed before customer coupons (WooCommerce's defaults are 1–3 by type).
- **Edit return.** The picker posts `document.referrer` as `return_url` on an edit. The server uses it only if `wp_validate_redirect()` accepts it **and** it resolves to the cart page or a page containing a cart shortcode or block. Otherwise it falls back to `wc_get_cart_url()`.
- **Unavailable bundle product.** `block_unbuilt_bundles()` says "not currently available" for draft or inactive bundles instead of pointing at a picker that does not exist.
## 7. Round 4 — after re-test 3 (clean)

- `GLBBWC_Plugin::asset_version( $relative )` returns `GLBBWC_VERSION`, or with `SCRIPT_DEBUG` on, `GLBBWC_VERSION . '.' . filemtime()`. Every asset registration uses it.
- In the desktop bar grid the notice is pinned to row 1 across both columns. Status, reason and submit move to rows 2–3. `:has( > .glbbwc-bundle__notices:empty )` collapses the empty row; browsers without `:has()` just show a small extra gap.