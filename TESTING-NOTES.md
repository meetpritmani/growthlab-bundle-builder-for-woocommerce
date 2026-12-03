# GrowthLab Bundle Builder 1.3.0 — Testing Notes

For the tester (Claude in Chrome). Not shipped in the release zip.

- **Site:** `http://test.local`. The brief mentioned `growthlab-test.local`; the real Local site is **test.local**.
- **Stack:** WordPress 7.2-RC4, WooCommerce 11.3.1, theme Twenty Twenty-Five (block theme), PHP 8.2, currency INR, HPOS on.
- **Store setup:**
  - The real Cart (`/cart/`) and Checkout (`/checkout/`) pages use the **blocks**.
  - Two extra pages exercise the **classic** shortcode cart and checkout.
  - Cash on delivery is enabled, and taxes are off.
- **Admin login:** user `admin`. Ask Meet for the password.

**Before testing:** Meet resets the data by running the seed from Local's site shell:
`wp eval-file wp-content/plugins/growthlab-bundle-builder-for-woocommerce/tools/seed-test-data.php`

The seed restores stock levels and bundle settings. Re-run it between rounds, because test orders use up stock.

Please report each issue with: severity (Critical / High / Medium / Low), URL, steps, expected vs actual, screen width, and any browser-console errors.

---

## Round 4 — after re-test 3 (no bugs found)

Two small follow-ups from the UX notes. An optional spot-check is enough:

- **Desktop summary bar:** a notice now takes its own full-width row at the top of the bar, so the count, price and "Pick … more" reason stay in order beneath it. When it is dismissed, the bar returns to its normal height.
- **Asset caching during development:** with `SCRIPT_DEBUG` on in wp-config.php, the plugin's CSS and JS are versioned by file modification time (`?ver=1.3.0.<timestamp>`), so a hard refresh is no longer needed after a code change. In production they stay `?ver=1.3.0`.

Unchanged by design:
- **Decided by Meet:** sold-out simple products stay hidden (as in 1.2 and WooCommerce's default); sold-out variations are shown disabled. Please don't report this again.
- Arrow keys skip a disabled (sold-out) option in a radio group; this is native browser behaviour.

---
## Round 3 — fixed since the re-test report (please re-test)

Re-run the seed first: the re-test orders used up low-stock variations such as Hoodie M/Blue.

| Item | Fix | How to re-test |
|---|---|---|
| **BUG-08** Medium — notice stuck in the sticky bar | Every notice in the bar has a **×** dismiss button. A success notice collapses on its own after 8 s, but waits while the pointer is over it or a control inside it (e.g. View cart) has focus. On phones the notice and its View cart button are smaller. | At 390×844, add Weekend Set: the bar grows briefly, then returns to its compact height after about 8 s. The × closes it at once and focus moves to the Add button. |
| **BUG-09** Low — "Add all to cart" unstyled | The button now carries the block-theme button class, plus a fallback style for themes that style neither class. | http://test.local/product/classic-tee/ — the button matches the theme's buttons. |
| UX — classic-cart edit landed on /cart/ | Saving an edit returns to the cart page it was opened from: the classic cart page, the block Cart, or any page with a cart shortcode or block. | Classic cart → Edit bundle → Update → you are back on /classic-cart-test/. |
| UX — focus fell to BODY after "Add to bundle" | Focus moves to the picked entry's Remove button (or its quantity stepper in repeat slots). | Keyboard: choose options, press Enter on Add to bundle; focus is on "Remove". |
| UX — BOGO + TEST10 counted the free item | Rule discounts are applied **before** customer coupons. | Rule Accessories buy 2 get 1 + Build Your Look + Cap + Belt + Socks + TEST10: the rule takes ₹199 (Socks → ₹0) and TEST10 takes ₹219.60 (10% of 1,398 + 299 + 499); the total discount is ₹418.60. |
| UX — "Choose Size / Colour…" in success green | Shown in the neutral grey used for hints. | Any variable tile before choosing. |
| UX — Store API message for the draft bundle's product | Logged in as an admin (who can buy drafts), the refusal now says "This bundle is not currently available." Logged out, WooCommerce's own "This item is not available for purchase." appears first. | Store API add of product #158. |

**Still by design:** sold-out simple products are hidden while sold-out variations are shown disabled. **Decided by Meet:** keep it this way.

---
## 0. Round 2 — fixed since the first test report (please re-test)

**Re-run the seed first.** It now also creates product and variation images, a draft bundle and recommendation partners, and the bundle URLs have changed (see §1).

| Bug | Fix | How to re-test |
|---|---|---|
| **BUG-01** Critical — bundle-only orders skipped shipping | A bundle line now needs shipping whenever any picked item does, and carries the picked items' combined weight. This was a 1.0-era bug: the bundle's cart product was virtual. | Empty the cart and add only a bundle. Both checkouts must show the shipping address and methods (this store offers Free shipping in India), and the order gets a shipping line. Verified by me with order #163 (1 shipping line). |
| **BUG-02** High — BOGO discount spread over all lines | The rule's discount is now applied only to the lines whose units earned it. This was a 1.1-era bug. It needs WooCommerce 8.8+, which this store has. | Rule: Accessories, buy 2 get 1 free. Cart: Build Your Look bundle + Cap + Leather Belt + Socks 3-Pack. The Socks line goes ₹199 → ₹0; the bundle, Cap and Belt lines are untouched; the total discount is ₹199. |
| **BUG-03** High — order #76 children above parent | Orders saved before 1.3.0 are re-sequenced when shown; nothing is rewritten in the database. New orders were already correct. | Open order #76: "Legacy 1.2.1 Bundle" first, then "↳ Legacy Tee Black", "↳ Legacy Tee White". The emails for old orders also list them in this order. |
| **BUG-04** Medium — confirmation off-screen, mini cart stale | Success and error messages now appear **inside the sticky summary bar**, and keyboard focus moves to them. The header mini cart refreshes immediately. | Add any bundle with "Redirect to the cart page after successful addition" off. The message appears in the bar, and the mini cart reads "Number of items in the cart: 1" without reloading. |
| **BUG-05** Medium — no guidance when no variation chosen | Under each variable product, the line above "Add to bundle" says what is missing ("Choose Size / Colour to add this item."), and the button is linked to it for screen readers. | Open any picker and look at Graphic Tee before choosing anything, then after choosing only a size. |
| **BUG-06** Low — bundle quantity could exceed component stock | The quantity selector of a bundle line is capped by its picked items' stock, net of the rest of the cart: Store API `quantity_limits.maximum` in the block Cart and the input `max` in the classic cart. The server still refuses more. | Bundle with Hoodie M/Blue (stock 1): "+" is disabled at 1 in the block Cart. (I verified `quantity_limits.maximum` = 1 and that a Store API update to 2 is refused; not checked visually.) |
| **BUG-07** Low — progress bar full while a slot was unmet | The bar now counts only picks towards each slot's minimum. | Build Your Look: pick 2 Tops and no Bottom. The bar is at ⅔, not full. |

**Also changed from the UX notes:**
- **Status line:** lists every unmet slot ("Pick 1 more from Tops. Pick 1 more from Bottoms.").
- **Variable products in a no-repeat slot:** re-choosing the *same* variation disables "Add to bundle" with "Already in your bundle."; choosing a different one shows **Replace in bundle**.
- **Tile images:** decorative (`alt=""`), so tile names no longer start with "Placeholder".
- **Phone summary bar:** shorter. The "Regular total" and "Bundle price" labels are visually hidden below 600 px (screen readers still hear them); the struck-through amount and the price remain.
- **Discount Rules screen:** shows category paths ("Clothing › Accessories").
- **Bundle URLs:** now follow the titles. Old URLs redirect.
- **Test data:** variation images (C1.2), "Frequently Bundled With" partners on Classic Tee (D1), and a draft bundle with its own test page (D5).

**Not changed, by design:**
- **Sold-out items:** sold-out *simple* products stay hidden, matching WooCommerce's usual catalogue behaviour and 1.2. Sold-out *variations* are shown disabled, so shoppers can see that a size exists but is sold out. **Decided by Meet:** keep this behaviour.
- **Arrow keys onto a disabled radio:** this is native browser radio-group behaviour.

**Not explained:** during my re-test run, nginx logged one `admin-ajax.php` request timing out at the PHP upstream (14:56 IST). It never reproduced across about ten further identical runs, each taking 4–6 s. Please note it if you see a picker request hang.

---

## 1. Test data (after the seed)

**Categories:** Tops, Bottoms, Accessories (slugs `glb-tops`, `glb-bottoms`, `glb-accessories`). WooCommerce's own sample "Clothing › Accessories" category also exists; it is a different category.

| Category | Product | Price (₹) | Stock |
|---|---|---|---|
| Tops | Classic Tee | 399 | 25 |
| Tops | Linen Shirt | 899 | 8 |
| Tops | Polo Shirt | 599 | not tracked |
| Tops | Tank Top (sold out) | 299 | 0 — must **not** appear in pickers |
| Tops | **Graphic Tee** (variable, Size S/M/L × Colour Red/Blue) | 499 | 10 each; **L / Red = 0 (sold out)**; **S / Blue = 2 (low)** |
| Tops | **Hoodie** (variable, Size × Colour) | 1299; **L = 1399** | 10 each; **M / Blue = 1 (low)** |
| Bottoms | Slim Jeans | 1299 | 12 |
| Bottoms | Chinos | 999 | **3** |
| Bottoms | Shorts | 599 | 20 |
| Bottoms | Joggers (sold out) | 799 | 0 — not shown |
| Accessories | Cap | 299 | 30 |
| Accessories | Socks 3-Pack | 199 | 50 |
| Accessories | Leather Belt | 499 | 4 |
| Accessories | Wool Scarf (sold out) | 399 | 0 — not shown |

**Bundles** (all published, active and listed in the shop):

| ID | Bundle | URL | Pricing | Slots |
|---|---|---|---|---|
| 103 | Outfit Box — Any 3 for ₹999 | http://test.local/bundle/outfit-box-any-3-for-999/ | Fixed ₹999 | Tops 1, Bottoms 1, Accessories 1 |
| 105 | Mix & Match — 15% Off | http://test.local/bundle/mix-match-15-off/ | 15% off | Tops 1–3 (**repeats allowed**), Bottoms 1, Accessories 0–2 (**optional**) |
| 107 | Weekend Set — ₹200 Off | http://test.local/bundle/weekend-set-200-off/ | ₹200 off | Tops exactly 2, Bottoms 0–1 (**optional**), Accessories 1–2 (**repeats allowed**) |
| 109 | Build Your Look — Sum of Items | http://test.local/bundle/build-your-look-sum-of-items/ | Sum of items | Tops 1–2, Bottoms 1, Accessories 0–1 (**optional**) |
| 72 | Legacy 1.2.1 Bundle | http://test.local/bundle/legacy-1-2-1-bundle/ | Fixed ₹450 (created with 1.2.1) | Legacy Tees exactly 2 |
| 74 | Legacy 1.0 Bundle | http://test.local/bundle/legacy-1-0-bundle/ | Fixed ₹199 (1.0 format, no slot data) | Legacy Tees exactly 1 |
| 157 | Draft Bundle — Not For Sale | (draft; shown via http://test.local/draft-bundle-test/) | Fixed ₹1 | Tops 1. Must say "not currently available" and must not be purchasable. |

**Images:** every seeded product has a generated, labelled image (blue = Tops, green = Bottoms, orange = Accessories). Every Graphic Tee and Hoodie variation has its own red or blue image showing its size, so image swaps are visible.

**Frequently Bundled With:** Classic Tee (http://test.local/product/classic-tee/) recommends Slim Jeans and Cap.

**Other:**
- Coupon `TEST10`: 10% off.
- Completed order **#76** was placed with the 1.2.1 code, for upgrade checks.

## 2. URLs

**Shop pages**

| What | URL |
|---|---|
| Shortcode page (percent bundle) | http://test.local/bundle-shortcode-test/ |
| Block page (₹200-off bundle) | http://test.local/bundle-block-test/ |
| Block Cart | http://test.local/cart/ |
| Block Checkout | http://test.local/checkout/ |
| Classic cart | http://test.local/classic-cart-test/ |
| Classic checkout | http://test.local/classic-checkout-test/ |
| Shop (bundles listed) | http://test.local/shop/ |

**Admin screens**

| What | URL |
|---|---|
| Bundle list (Orders / Revenue columns) | http://test.local/wp-admin/edit.php?post_type=glbbwc_bundle |
| Edit a bundle (e.g. #105) | http://test.local/wp-admin/post.php?post=105&action=edit |
| Edit the legacy bundle | http://test.local/wp-admin/post.php?post=72&action=edit |
| Discount Rules | http://test.local/wp-admin/admin.php?page=glbbwc-discount-rules |
| Orders (HPOS) | http://test.local/wp-admin/admin.php?page=wc-orders |
| Legacy order #76 | http://test.local/wp-admin/admin.php?page=wc-orders&action=edit&id=76 |
| Graphic Tee (variable product) | http://test.local/wp-admin/post.php?post=89&action=edit |
| Block editor, block test page | Pages → "Bundle Block Test" → Edit |
| Test emails (Mailpit) | Local app → the site → Tools → Mailpit (http://localhost:10000) |

---

## 3. What changed, and what to test

### 3.1 Variable products (main feature)
- **Change:** variable products appear in slots. Each one shows Size and Colour as button-style radio choices plus an **Add to bundle** button.
- **Tests:**
  1. On http://test.local/bundle/mix-match-15-off/, choose Graphic Tee → Size **L**. **Red** must turn disabled (dashed, struck through) but stay visible. A screen reader should hear "Red (out of stock)".
  2. Choose S → Blue. Stock reads "Only 2 left in stock". The tile image and price follow the variation (all seeded images are placeholders, so only the price visibly changes; Hoodie L shows ₹1,399).
  3. Add it. The picked variation is listed on the tile as "S / Blue". In a slot without repeats, choosing another variation and clicking Add **replaces** it.
  4. In a repeat slot (Tops on bundle 105), add M / Red twice. The quantity becomes 2, and **+** stops at the stock limit or the slot maximum.
  5. Complete the bundle and add it to the cart. The cart, checkout, order-received page, customer email and admin order screen must all show the options, e.g. "Graphic Tee (M / Red) × 2". The child line "↳ Graphic Tee - M, Red" must appear directly under the bundle line on the order.
  6. After the order, the stock of **that variation** drops (Products → Graphic Tee → Variations).
  7. **Availability:** reduce Graphic Tee variation stock or all Tops stock in the admin. The "Only N left" notice on the picker and the bundle list's **Available** column should update.

### 3.2 Pricing modes
Expected prices (taxes off):

| Bundle | Selection | Regular total | Bundle price | You save |
|---|---|---|---|---|
| 103 fixed | Classic Tee + Slim Jeans + Cap | ₹1,997.00 | ₹999.00 | ₹998.00 |
| 105 percent | Graphic Tee M/Red ×2 + Chinos + Cap | ₹2,296.00 | ₹1,951.60 | ₹344.40 |
| 107 amount off | Classic Tee + Graphic Tee S/Blue + Cap ×2 | ₹1,496.00 | ₹1,296.00 | ₹200.00 |
| 109 sum | Hoodie L/Blue + Shorts | ₹1,998.00 | ₹1,998.00 | — (no saving shown) |

- The picker's sticky bar and the cart must show the regular total struck through, the bundle price and "You save".
  - The block Cart also shows a native "Save ₹…" badge.
  - The classic cart shows ~~regular~~ price in the Price column.
- With TEST10 on the 105 example: the total becomes **₹1,756.44** (10% of 1,951.60 = 195.16).
- **BOGO and bundles don't stack:**
  1. Create a rule under Discount Rules: Tops, buy 1 get 1, free.
  2. Put a bundle containing a Top **and** two loose Classic Tees in the cart.
  3. Only one loose Classic Tee (₹399) should be discounted. The bundle line is never discounted by a rule.
  4. Delete the rule afterwards.
- **Taxes** (optional; Meet can enable): with an 18% standard rate and prices entered excluding tax, the ₹999 bundle carries ₹179.82 tax. With TEST10: discount ₹99.90, tax ₹161.84, total ₹1,060.94.
- **Admin:** on a bundle's edit screen, switching the Pricing radio shows only that mode's field. Saving persists the mode.

### 3.3 Quantity and slot rules
- Each slot row in the admin has **Minimum picks**, **Maximum picks** and **Allow the same product more than once**. Setting a minimum above the maximum raises the maximum automatically.
- **Picker:**
  - Each slot shows its own counter: "1 of 1 picked", "2 picked (choose 1–3)", or "0 picked (optional, up to 2)".
  - An optional slot can be left empty.
  - A full slot disables its other tiles.
  - Validation reads, for example, "Pick 2 more from Tops."
- **Server checks** (Critical if they fail). Use devtools to edit the `items` sent to admin-ajax, or tamper with the config JSON. The server must reject:
  - a repeat in a non-repeat slot;
  - more than the maximum;
  - a product from another slot;
  - a sold-out variation;
  - a variation of a different product;
  - a variable product without a variation;
  - an invented slot ID;
  - more units than in stock.

### 3.4 Picker UX (mobile first)
Test at **360 px** wide (devtools device toolbar):
- There must be no horizontal scrolling.
- The sticky bar stays at the bottom and shows: overall progress text and bar, Regular total / Bundle price / You save, the reason line, and Add to cart.
- **Add to cart** stays disabled until every rule is met. The reason is visible ("Pick 1 more from Bottoms.", then "Your bundle is ready.").
- **Keyboard:**
  - Tab reaches every tile.
  - Space or Enter toggles a simple product.
  - Arrow keys move between options within an attribute group.
  - The Add, Remove and +/− buttons are reachable.
  - Focus stays in place after +/−.
- **Screen reader:** totals are announced politely (`aria-live`). Additions and removals are announced ("Cap added to your bundle.").
- For dynamic pricing, the bundle price shows "—" until something is picked.
- Repeat on a wide desktop screen.

### 3.5 Cart grouping and Edit bundle
- **Block Cart** (http://test.local/cart/): the bundle is one line, with its picks listed beneath in a slightly indented group (Tops / Bottoms / Accessories / Regular total / You save) and an **Edit bundle** link. There is no separate remove or quantity control per pick. Removing the line removes the whole bundle. Changing the line quantity multiplies everything, and stock is checked against the new quantity.
- **Classic cart** (http://test.local/classic-cart-test/): the same grouping, with an "Edit bundle" link under the bundle name.
- **Edit bundle:** click it. The picker opens with the current picks pre-filled, an "editing" notice, and an **Update bundle** button. Change something and update. You return to the cart, **the same line** shows the new picks in the same position with the same quantity, and no "Undo" notice appears for the old line.
- Clicking the bundle's name or image in the block Cart also opens the edit view.
- An edit link copied into another browser (a different cart) opens a normal, empty picker.
- **Cross-line stock** (Chinos has 3):
  1. Add three Outfit Box bundles that each include Chinos (any other picks).
  2. A fourth bundle with Chinos must be refused: "…together with the rest of your cart".

### 3.6 Shortcode and block
- http://test.local/bundle-shortcode-test/ renders bundle 105, and http://test.local/bundle-block-test/ renders bundle 107. Both behave exactly like the bundle pages.
- **In the block editor:**
  1. Insert "GrowthLab Bundle" (category WooCommerce).
  2. A placeholder with a bundle dropdown appears. The same dropdown is in the sidebar under "Bundle settings".
  3. Choosing a bundle shows a server-rendered (non-interactive) preview.
  4. Saving and viewing the page shows the live picker.
- The picker's CSS/JS load only on pages that contain a picker (bundle pages, the shortcode, the block). Cart pages load only the stylesheet; the block Cart page also loads a small helper script (`bundle-cart-blocks.js`). Nothing loads on, e.g., the home page or the shop (verified by me).

### 3.7 Bundle stats
- The bundle list has **Orders** and **Revenue** columns, counting processing and completed orders. Revenue is the bundle line total excluding tax, after coupons; refunds are not subtracted (explained under the table).
- Place a COD order (status Processing). The Orders count rises on the next list load.
- Change an order to Cancelled. It drops out.

### 3.8 Backward compatibility
- The legacy bundles (72, 74) still render and buy at **₹450** / **₹199**.
- On the legacy bundle's edit screen, the Pricing mode shows **Fixed bundle price** and the slot shows min 2 / max 2.
- Saving the legacy bundle without changes keeps it identical.
- Order #76 (1.2.1) still displays correctly in the admin.
- "Order again" on a 1.2.1 or 1.3.0 order (as the customer) restores the bundle line at the right price, provided the items are still in stock.

### 3.9 Block theme bundle page
- On Twenty Twenty-Five, a bundle page shows the site header, title, description, picker and footer, **without** the "Written by … in …" line the theme's generic post template used to print.

---

## 4. Known limitations
- **Tax class:** one bundle line uses the bundle product's tax class. Components with different tax classes are not taxed separately inside one bundle; this is unchanged from 1.2.
- **Picker totals vs cart:** the picker's live totals are an estimate in the cart's display basis. The cart is authoritative, and they only differ in stores mixing tax-inclusive and tax-exclusive display.
- **Sold-out items:** sold-out *simple* products are hidden from pickers, as in 1.2. Sold-out *variations* are shown disabled.
- **Variation limit:** at most 100 variations per product are sent to the picker (filter `glbbwc_picker_max_variations`).
- **Block Cart edit link:** added by a small script that relies on WooCommerce's block Cart CSS classes. If a future WooCommerce changes them, the bundle name still links to the edit view.
- **Mini cart:** the mini-cart block has no explicit Edit link; the bundle name links to the edit view.
- **"From" price:** a dynamic bundle's catalog "From" price refreshes when the bundle is saved or a component's stock changes. It does not refresh when a component's *price* changes.
- **Stats:** refunds are not subtracted from revenue.
- **BOGO allocation on old WooCommerce:** putting a BOGO discount on the exact items uses a WooCommerce 8.8+ filter. On 8.0–8.7 the total discount is correct but spread across lines, as in 1.2.
- **Shipping class:** a bundle line ships with its picked items' combined weight but no shipping class, so per-class flat-rate costs of the picked items are not applied.
- **No stock hold:** stock is not reserved while a shopper is picking; it is checked on add, in the cart and at checkout.

## 5. What I could not verify myself
- **WordPress 7.2 final** isn't released (RC4 tested). No new default theme for 7.2 has been announced, so Twenty Twenty-Five was used.
- **PHP 7.4 / 8.3 / 8.4 runtimes:** the code was statically scanned for PHP 8-only syntax and lints clean on PHP 8.5. Runtime testing was on PHP 8.2 with an empty debug log. It has not been executed on 7.4, 8.3 or 8.4.
- **Real screen readers** (NVDA, VoiceOver): ARIA roles, labels and live regions are in place and keyboard operation was tested in headless Chrome. No assistive-technology testing was done.
- **Real devices:** the 360 px checks were in headless Chrome, not on real phones. Safari/iOS was not tested.
- **Classic (non-block) themes:** the template path is unchanged from 1.2, but no classic theme is installed on test.local.
- **Translations:** the `.pot` is regenerated (230 strings). No translated language was loaded to test.
- **Third-party payment gateways:** only Cash on delivery was used. Stripe is active on the site but was not tested.

## 6. Already verified on my side
- **HTTP end-to-end:** 49 checks of the AJAX and Store API flow passed with HPOS on and with HPOS off: picker data, every negative case above, add, coupon, edit in place, refused bare bundle add, legacy payloads, and checkout.
- **Extra cases:** 13 checks of taxes, BOGO interplay and cross-line stock passed.
- **Headless Chrome:** 60 checks at 360 px and desktop passed — interactions, keyboard, block and classic cart, edit flow, shortcode and block pages, shop "From" price, admin list and editor, block editor preview. The only console messages were WordPress core's own "unload" permissions-policy warnings on the classic post editor.
- **Admin save form:** pricing mode, slot min/max/repeat and the legacy bundle re-save all store correctly.
- **Orders and emails:** variation child lines, stock reduction, order email content, and order-again for 1.3.0 and 1.2.1 orders are correct.
- **Coding standards:** PHPCS (WordPress standard) reports 0 errors and 0 warnings, and Plugin Check on the release zip reports "No errors found".
