=== GrowthLab Bundle Builder for WooCommerce ===
Contributors: meetgrowthlab
Tags: bundle, build your own, mix and match, product bundle, bogo
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Build-your-own bundles with variable products and flexible pricing, curated cross-sells and automatic BOGO rules, with stock handled by WooCommerce.

== Description ==

Three merchandising tools in one lightweight plugin: **build-your-own bundles** with multi-category slots, **curated "Frequently Bundled With" cross-sells**, and **automatic BOGO / tiered cart discounts**.

= What makes this different =

Most bundle plugins have to reimplement inventory. This one doesn't.

* **WooCommerce handles the stock, not the plugin.** Every product a customer picks — including the exact variation — is written to the order as its own zero-priced line item. WooCommerce then reduces stock, restocks on refund or cancellation, fires low-stock notifications and reports on the components natively — there is no parallel inventory system to drift out of sync. Buy a bundle at quantity 2 and each picked product decrements by exactly 2.
* **Bundle availability is derived, never typed in.** You are not asked how many bundles you have; the plugin works it out from the stock of the products and variations a customer can pick. A "pick 2 from Tops" bundle backed by shirts with 3, 5 and 1 in stock can be sold four times — not nine — because no bundle may take the same shirt twice. That figure updates itself as components sell.
* **The picker previews what the customer is building.** Choices assemble into a live bundle preview as they are made, with a running total and the saving.
* **Three tools, one codebase.** Bundles, curated cross-sells and automatic BOGO rules normally mean three separate plugins. Here they share one plugin and one settings surface.
* **Discounts use WooCommerce's own discount machinery.** BOGO rules are applied as runtime coupons rather than negative fees, so tax apportions correctly and the discount carries through to the order, the emails and the reports.
* **Built for the current stack.** Works with the block Cart and Checkout (Store API), High-Performance Order Storage, and block themes — not just the classic shortcode cart.
* **Nothing phones home.** No external requests, no telemetry, no bundled libraries, no licence checks, no build step and no jQuery.

= Bundles with category slots =

A bundle is made of one or more **slots**, each a group of categories with its own rules — for example 2 items from Tops plus 1 item from Bottoms. For each slot you choose:

* a **minimum and maximum** number of picks (the same number for an exact count, or a range such as 1–3);
* whether the slot is **optional** (a minimum of 0);
* whether the customer may pick **the same product more than once**.

The customer sees a section per slot with its own progress counter, an overall "2 of 3 picked" progress bar, and clear guidance such as "Pick 2 more from Tops". Add to Cart stays disabled — with the reason shown — until every rule is met. The whole selection enters the cart as one line.

= Variable products =

Variable products (size, colour and so on) can be offered in any slot. The shopper chooses the options right inside the picker using button-style choices; the price, image and stock update for the chosen variation, and sold-out combinations are shown disabled rather than hidden. The chosen options appear in the cart, at checkout, in order emails and on the admin order screen, and WooCommerce reduces that variation's stock.

= Four pricing modes =

Choose one per bundle:

* **Fixed bundle price** — e.g. pick any 3 for ₹999.
* **Sum of picked items** — each item at its own price, grouped as a bundle.
* **Percentage off** the picked items — e.g. 15% off whatever they choose.
* **Fixed amount off** the picked items — e.g. ₹200 off the total.

The picker and the cart show the regular total, the bundle price and how much the customer saves.

= Edit a bundle from the cart =

Every bundle line in the classic and block cart has an **Edit bundle** link. It reopens the picker with the current selection filled in, and saving updates that same cart line — same place, same quantity.

= Display anywhere =

Send customers to the bundle's own page, use the shortcode `[glbbwc_bundle id="123"]`, or add the **GrowthLab Bundle** block and choose the bundle in the sidebar. All three render the same picker.

= Bundle stats =

The bundle list shows how many orders included each bundle and the revenue it brought in, counted from processing and completed orders.

= Frequently Bundled With =

Hand-pick up to four partner products on any product, and they appear beneath it with an "Add all to cart" button. This is a convenience multi-add rather than a fixed-price bundle: each product enters the cart as its own line at its own price. Recommendations are curated by you, so nothing is guessed from order history.

Falls back to `[glbbwc_recommended_with id="123"]` for themes that need it.

= BOGO and tiered discount rules =

Create rules such as "buy 2 from Skincare, get 1 free" or "buy 2, get 1 at 50% off". They apply automatically whenever the cart matches — no coupon code for the customer to find, and no per-product configuration. The discount always targets the cheapest qualifying items, so nobody games it by adding an expensive item to get it free. Bundle lines are never part of a rule, so a bundle discount and a rule discount never stack.

= Server-side validation =

Selections are re-checked on the server every time: when the bundle is added or edited, on every cart and checkout load, and again if the customer re-orders. Slot rules, category membership, the chosen variation and its options, and stock are all verified — including stock shared between several bundles in the same cart. The browser is never trusted.

= Requirements =

* WordPress 6.4 or newer
* WooCommerce 8.0 or newer
* PHP 7.4 or newer

No paid extensions or third-party services are required.

== Installation ==

1. Upload the `growthlab-bundle-builder-for-woocommerce` folder to `/wp-content/plugins/`, or install the ZIP through Plugins → Add New → Upload Plugin.
2. Activate the plugin through the Plugins screen.
3. Go to **WooCommerce → Bundles → Add New** to create your first bundle.
4. Add `[glbbwc_bundle id="123"]` or the GrowthLab Bundle block to a page, or link customers to the bundle's permalink.

== Frequently Asked Questions ==

= Which products can customers pick? =

Published, purchasable, in-stock **simple and variable** products in the slot's categories. Child categories are included automatically. Sold-out simple products are left out of the picker; sold-out variations of an available product are shown disabled so the customer can see the option exists.

= How do variable products work in a bundle? =

Add the variable product's category to a slot — nothing else to set up. In the picker the customer chooses the options (for example Size and Colour), sees that variation's price, image and stock, and adds it to the bundle. If the slot allows repeats, they can add several variations of the same product. The chosen options are listed under the bundle in the cart and saved on the order, where WooCommerce reduces the stock of exactly that variation.

= Which pricing mode should I use? =

Use **Fixed bundle price** for "any 3 for ₹999" offers, where the price never changes. Use **Percentage off** or **Fixed amount off** when products vary a lot in price and you want the discount to scale with what is picked. Use **Sum of picked items** to sell a curated set at normal prices. Existing bundles keep the fixed price they had before 1.3.0.

= How do bundle prices interact with BOGO rules and coupons? =

The bundle price is worked out first, from the picked items and the pricing mode. BOGO / tiered rules never include bundle lines, so the two discounts cannot stack, and a rule's discount is applied to the exact items that earned it. Coupons the customer enters then apply to the bundle price like any other product, and tax is calculated on the discounted price.

= Can customers pick the same product twice? =

Only in slots where you tick "Allow the same product more than once". In those slots the picker shows a quantity stepper, limited by the product's stock and the slot's maximum.

= Can a slot be optional? =

Yes. Set its minimum picks to 0. The customer may skip it or pick up to its maximum.

= How is stock reduced? =

Every picked product or variation is added to the order as its own line item priced at 0.00, shown indented beneath the bundle. WooCommerce then handles stock reduction and restocking natively. The order total still equals the bundle price.

= Do I have to set a stock quantity for a bundle? =

No, and there is no field asking you to. Availability is calculated from the stock of the products and variations the bundle can draw on. If you want to sell fewer bundles than that allows, the optional Availability cap in the Shop Listing box sets a ceiling.

= Will my existing bundles change after upgrading to 1.3.0? =

No. Existing bundles keep their fixed price and exact pick counts (stored as the same minimum and maximum), and bundles already in carts or orders keep working. The upgrade runs once, automatically.

= Will my bundles suddenly appear in the shop after upgrading? =

No. Listing a bundle in the catalog is opt-in per bundle, under Shop Listing on the bundle edit screen.

= What happens if someone opens the bundle's product URL directly? =

They are redirected to the bundle page, where the picker is. A bundle product cannot be added to the cart without a selection — direct add-to-cart links, Store API calls and theme catalog buttons are all refused with a message pointing at the picker.

= What happens if a product sells out while the customer is choosing? =

The add-to-cart request is rejected with a message naming the product, and the customer picks something else. Bundles already in the cart are re-validated on every cart and checkout load, so a sold-out item cannot slip through to payment.

= Can a customer buy more than one of the same bundle? =

Yes. Quantity is respected and stock is validated against the total — two copies of a bundle require two units of each picked product.

= Does it support per-product surcharges or premium items? =

Not directly. The `glbbwc_cart_item_price` filter is the documented extension point for adding surcharge logic without modifying the plugin.

= Do bundles need shipping? =

Yes, whenever any picked item needs shipping. The bundle line carries the combined weight of its picked items for weight-based rates. Shipping classes of individual picked items are not applied to the bundle line.

= Does it work with the Cart and Checkout blocks? =

Yes. Bundle lines, their picked items, the saving, the Edit bundle link and their pricing work in both the classic shortcode cart and the block-based Cart and Checkout.

= Is it compatible with High-Performance Order Storage? =

Yes. The plugin declares compatibility with HPOS (custom order tables), and the bundle statistics read whichever order storage is active.

== Screenshots ==

1. The bundle picker with a separate section and counter for each category slot, and a running total in the sticky action bar.
2. Bundle settings in the WordPress admin, showing the category slot repeater.
3. The bundle list table with categories, item counts, price, status and shortcode.
4. A bundle line item in the cart, listing what the customer picked.
5. The "Frequently Bundled With" section on a product page, with an add-all-to-cart button.
6. Automatic BOGO and tiered discount rules in the admin.

== Changelog ==

= 1.3.0 =
* New: variable products in bundles. Shoppers choose size, colour and other options inside the picker; price, image and stock follow the chosen variation, and sold-out options are shown disabled. Chosen options appear in the cart, checkout, emails and the admin order screen, and variation stock is reduced by WooCommerce.
* New: four pricing modes per bundle — fixed bundle price, sum of picked items, percentage off and fixed amount off — with the regular total, bundle price and saving shown in the picker and the cart.
* New: per-slot minimum and maximum picks, optional slots, and slots that allow the same product more than once.
* New: Edit bundle link in the classic and block cart, reopening the picker pre-filled and updating the same cart line.
* New: GrowthLab Bundle block, rendered by the same code as the shortcode.
* New: Orders and Revenue columns on the bundle list.
* New: a Single Bundle template for block themes, so bundle pages no longer show post-only details such as the author line.
* Improved: rebuilt, mobile-first picker with per-slot and overall progress, a compact sticky summary bar, a visible reason while Add to Cart is disabled, full keyboard support and screen-reader announcements. Works at 360px wide.
* Improved: stock is now checked across every bundle in the cart, so two bundles can no longer both claim the last unit of a product.
* Improved: a bundle's zero-priced item lines now sit directly beneath the bundle on the order, including on orders placed before 1.3.0.
* Improved: a bundle line's quantity in the cart is limited to what the stock of its picked items allows.
* Improved: the success message after adding a bundle now appears in the summary bar, keyboard focus moves to it, it can be dismissed and collapses on its own, and the mini cart updates straight away.
* Improved: automatic BOGO / tiered discounts are applied before coupons the customer enters, so a percentage coupon is no longer taken off an item the rule has already made free.
* Improved: saving an edited bundle returns the shopper to the cart page they started from.
* Fixed: the "Add all to cart" button under Frequently Bundled With was unstyled in block themes.
* Fixed: a cart holding only bundles skipped shipping, because the bundle's cart product was treated as virtual. Bundle lines now need shipping whenever a picked item does, and carry the picked items' weight.
* Fixed: an automatic BOGO / tiered discount was spread across every cart line, bundle lines included. It now lands on the cheapest qualifying items it was earned on (WooCommerce 8.8 or newer).
* Improved: category lists in the bundle editor show the parent category, so categories with the same name can be told apart.
* Compatibility: tested with WordPress 7.2 and WooCommerce 11.3. Minimum PHP is now 7.4.
* Existing bundles, carts and orders keep working unchanged; a one-time automatic upgrade records each existing bundle as "fixed price" with its exact pick count.

= 1.2.1 =
* Confirmed compatibility with WordPress 7.1.1.

= 1.2.0 =
* Bundles can now be listed in the shop, category archives and search results, with their own product categories and gallery images. Clicking one opens the picker rather than adding an unbuilt bundle to the cart.
* New: bundle availability is worked out from the stock of the products a customer can pick, instead of being typed in and maintained by hand. A "pick 2 from Tops" bundle backed by three shirts correctly reports three, and drops as those shirts sell.
* New: optional availability cap, for selling fewer bundles than component stock would allow.
* New: the bundle picker now shows a live preview that assembles itself from the items the customer selects.
* Bundles are excluded from their own pickers, so listing a bundle in a category it also draws from can no longer nest it inside itself.
* Bundle products added to the cart without a selection — by direct URL, the Store API or a theme's catalog button — are now refused and the customer sent to the picker.
* Existing bundles stay hidden from the catalog until you tick the new Shop Listing box, so upgrading never publishes a bundle you did not choose to list.
* Fixed: a bundle saved as a draft was still purchasable by anyone with its link, and its product was listed in the catalog. A bundle's product now follows the bundle's own status, whether you change it from the edit screen, Quick Edit, bulk edit or a scheduled publish.
* Fixed: trashing a bundle left it sitting in carts that already held it, still able to reach checkout. Those lines are now removed with an explanation.

= 1.1.0 =
* Multi-category bundles: a bundle can now define several category "slots", each with its own exact pick count (e.g. 2 from Tops + 1 from Bottoms). Existing single-category bundles are unchanged.
* New "Frequently Bundled With" recommendations, curated per product, with an "Add all to cart" convenience button.
* New automatic BOGO / tiered discount rules under WooCommerce -> Discount Rules, always discounting the cheapest qualifying items.
* Fixed: bundle permalink pages lost the site header, navigation and footer on block themes, and logged a PHP deprecation on every view.
* Fixed: selected product names ran together without separators in the block Cart and Checkout.

= 1.0.0 =
* Initial release.
* Bundle custom post type with category, item count, flat price, and active/inactive settings.
* Frontend picker via `[glbbwc_bundle]` shortcode and a per-bundle permalink.
* Nonce-protected AJAX add-to-cart with full server-side validation.
* Flat bundle pricing in cart, checkout, and orders.
* Zero-priced child line items so WooCommerce handles stock natively.
* Cart re-validation for out-of-stock, removed, or re-categorised products.
* HPOS and Cart/Checkout blocks compatibility declared.

== Upgrade Notice ==

= 1.3.0 =
Adds variable products, four pricing modes, flexible slot rules, Edit bundle in the cart, a GrowthLab Bundle block and bundle sales stats. Existing bundles, carts and orders keep working unchanged.

= 1.2.1 =
Confirmed compatible with WordPress 7.1.1. No functional changes.

= 1.2.0 =
Bundles can now appear in the shop with their own categories and gallery, and their availability is derived from component stock instead of maintained by hand. Existing bundles keep working and stay hidden from the catalog until you opt in.

= 1.1.0 =
Adds multi-category bundle slots, product recommendations, and automatic BOGO discount rules. Existing bundles keep working unchanged.

= 1.0.0 =
Initial release.
