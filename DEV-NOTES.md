# GrowthLab Bundle Builder — Developer Notes

Internal notes. Not shipped in the release zip.

## 1. Current architecture (as of 1.2.1)

### Bootstrap
- `growthlab-bundle-builder-for-woocommerce.php` defines constants and boots `GLBBWC_Plugin` (singleton).
- `GLBBWC_Plugin` declares HPOS (`custom_order_tables`) and `cart_checkout_blocks` compatibility on `before_woocommerce_init`. On `plugins_loaded` it bails with an admin notice unless WooCommerce 8.0 or newer is active, then instantiates every subsystem.
- There is no DB version option and no upgrade routine. Older data is handled by **read-time fallbacks** in the model.

### Data model: bundles
A bundle is a `glbbwc_bundle` custom post (public, `show_in_rest => false`, so it uses the classic editor and is listed under the WooCommerce menu). Its settings are post meta:

| Meta key | Since | Meaning |
|---|---|---|
| `_glbbwc_slots` | 1.1 | List of `{id, categories[], count}`; `id` is `slot-N` |
| `_glbbwc_categories` | 1.0 | Union of all slot categories (kept in sync for legacy reads) |
| `_glbbwc_item_count` | 1.0 | Sum of slot counts (kept in sync) |
| `_glbbwc_price` | 1.0 | **Flat bundle price**, the only pricing behaviour today |
| `_glbbwc_active` | 1.0 | `yes`/`no` |
| `_glbbwc_product_id` | 1.0 | ID of the backing WC product |
| `_glbbwc_catalog_visible` | 1.2 | `yes`/absent; when absent the bundle stays hidden |
| `_glbbwc_shop_categories` | 1.2 | Where the bundle itself is listed in the shop |
| `_glbbwc_gallery_ids` | 1.2 | Gallery attachment IDs |
| `_glbbwc_stock_limit` | 1.2 | Optional cap; `''` means none |

- `GLBBWC_Bundle::get_slots()` normalises slots. A pre-1.1 bundle without slot meta becomes one slot built from `_glbbwc_categories` + `_glbbwc_item_count`.
- The admin dedupes categories across slots, so each category belongs to exactly one slot.
- **Backing product:** each bundle owns a virtual `WC_Product_Simple` (`sync_product()`), priced at the flat price. It carries the meta `_glbbwc_bundle_id` pointing back at the bundle. Its status mirrors the bundle's, and its visibility and categories come from the Shop Listing box. It has `manage_stock = false` and its stock **status** is derived from component stock.
- **Eligible products** (`get_eligible_product_ids( $slot_id )`) are published, **simple-only** (`product_type = simple`), not `outofstock`, purchasable, in the slot's categories (children included), and never another bundle's backing product. The result is filterable and authoritative.
- **Availability** (`get_buildable_quantity()`) is the minimum across slots. For each slot it binary-searches the largest K such that `sum(min(stock_i, K)) + unlimited*K >= K*count`, because each product supplies at most one unit per bundle. The stock cap is then applied. Unmanaged stock or backorders count as unlimited. Stock changes queue a re-derive on `shutdown` (`GLBBWC_Post_Type`).

### Picker (frontend)
- `GLBBWC_Frontend::render()` outputs one `.glbbwc-bundle` root per bundle, with a `.glbbwc-bundle__slot` per slot containing `.glbbwc-product` tiles (toggle buttons). It also renders a live preview strip and a sticky `.glbbwc-bundle__bar` holding a counter, the flat price and the submit button.
- Entry points:
  - the bundle permalink (`the_content` filter appends the picker; the classic template lives in `templates/`; block themes use core templates);
  - the existing `[glbbwc_bundle id=""]` shortcode.
- Assets are registered on `wp_enqueue_scripts` and enqueued only on singular bundles, posts containing the shortcode, or lazily from `render()`.
- `assets/js/bundle-builder.js` is vanilla JS with no build step. State is held per slot as `selected[]` product IDs, there are no repeats, and the exact count is enforced.

### Add to cart
- AJAX `glbbwc_add_bundle_to_cart` (nonce `glbbwc_add_bundle_to_cart`, available to guests) accepts `slots[slot_id][]`, or the legacy flat `products[]`.
- `GLBBWC_Bundle::validate_selection()` re-checks everything: configured, active and published, buildable quantity, each pick assigned to a slot, exact count per slot, eligibility, in stock, and enough stock for the requested quantity.
- The bundle enters the cart as **one cart line**: the backing product, with cart item data
  - `glbbwc_bundle_id`,
  - `glbbwc_selected_ids` (int[]),
  - `glbbwc_price`,
  - `glbbwc_slot_map` (multi-slot bundles only, so single-slot hashes match 1.0).
- `GLBBWC_Cart::block_unbuilt_bundles()` refuses the backing product when it arrives without selection data (direct URL, Store API, catalog button).

### Cart pricing and display
- `woocommerce_before_calculate_totals` @20: `set_price( bundle->get_price() )`, filterable via `glbbwc_cart_item_price`.
- `woocommerce_get_item_data` lists picks under the line: "Your selection: A, B", or one row per slot label. The value is plain text with inline spans, because the block Cart strips HTML from item data.
- `woocommerce_check_cart_items` re-validates every bundle line and removes lines whose bundle is gone or unpublished.
- Block Cart/Checkout works because everything above is a standard cart item, its data and its price, all exposed through the Store API. There is no custom block JS today.

### Discounts (BOGO / tiered)
- `GLBBWC_Discount_Rules` stores rules in the `glbbwc_discount_rules` option. At `woocommerce_before_calculate_totals` @5 it computes each rule and applies a **virtual coupon** (`glbbwc-rule-{id}`, `fixed_cart`, data via `woocommerce_get_shop_coupon_data`).
- **Bundle lines are excluded** from rule calculation.

### Orders
- `woocommerce_checkout_create_order_line_item` writes `_glbbwc_bundle_id`, `_glbbwc_selected_ids` and `_glbbwc_slot_map` on the parent line, plus visible rows ("Your selection" or per-slot labels).
- It then adds one **zero-priced child `WC_Order_Item_Product` per pick**, with quantity equal to the bundle quantity and meta `_glbbwc_bundle_parent` / `_glbbwc_bundle_parent_key` / "Part of bundle". WooCommerce therefore reduces and restores component stock natively. Child names get a "↳ " prefix.
- "Order again" restores bundle lines (re-validated) and skips child lines.
- Everything goes through the order CRUD (no direct order SQL), so it is HPOS-safe.

### Recommendations
`GLBBWC_Recommendations` stores curated partners in product meta `_glbbwc_recommended_ids`. The AJAX "add all" re-reads the partners server-side. It is independent of bundles.

## 2. Discrepancies found while reading

1. **Pricing:** the 1.2.1 behaviour is a **fixed bundle price**, not "sum of items". To keep existing bundles unchanged, any bundle without a stored pricing mode must resolve to `fixed`.
2. **PHP:** the header and readme say `Requires PHP: 8.0`, while the 1.3.0 brief says "PHP 7.4 minimum stays".
3. **Shortcode:** `[glbbwc_bundle id=""]` already exists (1.0). The 1.3.0 work is the block plus making sure the shortcode and block share one renderer.
4. **Local site:** the Local site is `test.local` (`~/Local Sites/test`), currently running WP 7.1.3 and WC 11.2.1. The plugin is not installed there.
5. **Versions** (checked on 2026-12-03):
   - WordPress stable is 7.1.5; 7.2 is at RC4, with final planned for 2026-12-08.
   - WooCommerce stable is 11.3.1.
   - No new default theme is announced for 7.2; Twenty Twenty-Five is the current default.

## 3. Planned order of operations for pricing (1.3.0)

Applied per bundle cart line, in this order:

1. **Component sum:** Σ (unit active price of each pick × pick qty). The active price includes component sale prices and is in the store's "prices entered with/without tax" basis.
2. **Bundle pricing mode** on that sum:
   - `sum`: no change;
   - `fixed`: the flat price;
   - `percent`: sum × (1 − p/100);
   - `fixed_off`: max(0, sum − amount).

   The result is rounded to store decimals, and the `glbbwc_cart_item_price` filter still runs last. The line price is set once, at `woocommerce_before_calculate_totals` @20.
3. **BOGO / tiered rules** (@5) skip bundle lines entirely, and components inside a bundle never count toward a rule set. A bundle discount and a rule discount therefore never stack on the same unit.
4. **Customer coupons** (e.g. `TEST10`) are applied by WooCommerce core to the bundle line's discounted price, like any other line. The bundle line is *not* flagged as "on sale". Coupons with "exclude sale items" therefore keep applying to bundles exactly as they did in 1.2.1.
5. **Tax** is calculated by WooCommerce on the discounted line, using the backing product's tax class. This is unchanged from 1.2.1, and the limitation still applies: per-component tax classes are not mixed within one bundle line.

"Regular total", "Bundle price" and "You save" are display values only. Regular total = step 1, bundle price = step 2, and You save = 1 − 2, shown only when greater than 0.
