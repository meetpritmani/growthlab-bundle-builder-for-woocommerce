<?php
/**
 * Cart integration.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prices bundle lines, describes them, and re-validates them on every cart load.
 *
 * A bundle is one real cart line — the bundle's backing product — with the
 * picked items grouped beneath it as line details. Because the picks are not
 * cart lines of their own, they cannot be removed or re-quantified on their
 * own, and removing the bundle takes them with it, in the classic and block
 * cart alike. Each pick becomes its own (zero-priced) order line at checkout,
 * which is what lets WooCommerce manage component stock natively.
 *
 * @since 1.0.0
 */
class GLBBWC_Cart {

	/**
	 * Query argument that opens the picker on an existing cart line.
	 *
	 * @since 1.3.0
	 */
	const EDIT_QUERY_ARG = 'glbbwc_edit';

	/**
	 * Single instance.
	 *
	 * @var GLBBWC_Cart|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return GLBBWC_Cart
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Hook into WooCommerce.
	 */
	protected function __construct() {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'set_bundle_prices' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'display_selection' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_permalink', array( $this, 'cart_item_permalink' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'cart_item_price' ), 10, 2 );
		add_action( 'woocommerce_after_cart_item_name', array( $this, 'edit_link' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'revalidate_cart' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'block_unbuilt_bundles' ), 10, 6 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_block_cart_script' ) );

		// Shipping and quantity limits follow the picked items, line by line.
		add_filter( 'woocommerce_add_cart_item', array( $this, 'prepare_added_line' ), 20 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'prepare_added_line' ), 20 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( $this, 'store_api_quantity_maximum' ), 10, 3 );
		add_filter( 'woocommerce_quantity_input_max', array( $this, 'quantity_input_max' ), 10, 2 );
	}

	/**
	 * Meta key, on the line's runtime product object only, holding its quantity cap.
	 *
	 * @since 1.3.0
	 */
	const LINE_MAX_META = '_glbbwc_line_max';

	/**
	 * Make a bundle line ship like the items in it.
	 *
	 * The bundle's backing product is virtual, so a cart holding only bundles
	 * used to skip shipping entirely even though every pick is a physical
	 * product. Each line's runtime product object (never the stored product)
	 * becomes shippable when any pick needs shipping, and carries the picks'
	 * combined weight so weight-based shipping rates see the real parcel.
	 *
	 * @since 1.3.0
	 *
	 * @param array $cart_item Cart item.
	 *
	 * @return void
	 */
	public static function apply_line_shipping( $cart_item ) {
		if ( ! self::is_bundle_item( $cart_item ) || ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
			return;
		}

		$needs_shipping = false;
		$weight         = 0.0;

		foreach ( GLBBWC_Selection::from_cart_item( $cart_item ) as $item ) {
			$unit = wc_get_product( GLBBWC_Selection::unit_id( $item ) );

			if ( $unit instanceof WC_Product && $unit->needs_shipping() ) {
				$needs_shipping = true;
				$weight        += (float) $unit->get_weight() * (int) $item['qty'];
			}
		}

		$cart_item['data']->set_virtual( ! $needs_shipping );
		$cart_item['data']->set_weight( $needs_shipping && $weight > 0 ? wc_format_decimal( $weight ) : '' );
	}

	/**
	 * Prepare a bundle line as it enters the cart or is restored from the session.
	 *
	 * @since 1.3.0
	 *
	 * @param array $cart_item Cart item.
	 *
	 * @return array
	 */
	public function prepare_added_line( $cart_item ) {
		self::apply_line_shipping( $cart_item );

		return $cart_item;
	}

	/**
	 * How many copies of a bundle line the stock still allows.
	 *
	 * Counts what the rest of the cart already needs, so two lines sharing a
	 * product cannot each be raised to that product's full stock.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 *
	 * @return int|null Maximum, or null when nothing in the line limits it.
	 */
	public static function get_line_max_quantity( $cart_item, $cart_item_key ) {
		$per_bundle = array();
		$units      = array();

		foreach ( GLBBWC_Selection::from_cart_item( $cart_item ) as $item ) {
			$unit = wc_get_product( GLBBWC_Selection::unit_id( $item ) );

			if ( ! $unit instanceof WC_Product || ! $unit->managing_stock() || $unit->backorders_allowed() ) {
				continue;
			}

			$owner                = $unit->get_stock_managed_by_id();
			$units[ $owner ]      = $unit;
			$per_bundle[ $owner ] = ( isset( $per_bundle[ $owner ] ) ? $per_bundle[ $owner ] : 0 ) + (int) $item['qty'];
		}

		$max    = null;
		$others = self::get_cart_demand( (string) $cart_item_key );

		foreach ( $per_bundle as $owner => $needed ) {
			$available = (int) $units[ $owner ]->get_stock_quantity() - ( isset( $others[ $owner ] ) ? $others[ $owner ]['qty'] : 0 );
			$fits      = (int) floor( max( 0, $available ) / max( 1, $needed ) );
			$max       = null === $max ? $fits : min( $max, $fits );
		}

		$bundle = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );
		$limit  = $bundle ? $bundle->get_stock_limit() : null;

		if ( null !== $limit ) {
			$max = null === $max ? $limit : min( $max, $limit );
		}

		return $max;
	}

	/**
	 * Cap a bundle line's quantity selector in the block Cart.
	 *
	 * @since 1.3.0
	 *
	 * @param mixed      $value     Maximum quantity.
	 * @param WC_Product $product   Product.
	 * @param array|null $cart_item Cart item, when the limit is for a cart line.
	 *
	 * @return mixed
	 */
	public function store_api_quantity_maximum( $value, $product, $cart_item = null ) {
		if ( ! is_array( $cart_item ) || ! self::is_bundle_item( $cart_item ) || empty( $cart_item['key'] ) ) {
			return $value;
		}

		$max = self::get_line_max_quantity( $cart_item, $cart_item['key'] );

		// At least 1, so a line that is already over the limit can still be reduced and kept.
		return null === $max ? $value : min( (int) $value, max( 1, $max ) );
	}

	/**
	 * Cap a bundle line's quantity input in the classic cart.
	 *
	 * The classic cart renders each line with that line's own runtime product
	 * object, which set_bundle_prices() tags with the line's maximum.
	 *
	 * @since 1.3.0
	 *
	 * @param int|float  $max     Maximum quantity (-1 for none).
	 * @param WC_Product $product Product.
	 *
	 * @return int|float
	 */
	public function quantity_input_max( $max, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $max;
		}

		$line_max = $product->get_meta( self::LINE_MAX_META, true );

		if ( '' === $line_max || null === $line_max ) {
			return $max;
		}

		$line_max = max( 1, (int) $line_max );

		return ( $max < 0 || '' === $max ) ? $line_max : min( (int) $max, $line_max );
	}

	/**
	 * Refuse a bundle product that arrives in the cart without a selection.
	 *
	 * WooCommerce applies this filter from the form handler, the AJAX handler,
	 * the Store API, and when a persistent cart is restored — but *not* from
	 * `WC_Cart::add_to_cart()` itself, which is how this plugin adds a bundle
	 * once it has validated the selection.
	 *
	 * The decision therefore rests on the cart item data rather than on any
	 * in-flight flag. A line carrying a bundle ID and a selection has been
	 * through GLBBWC_Bundle::validate_items(); one arriving bare came from a
	 * hand-written `?add-to-cart=` URL, a Store API call or a theme's catalog
	 * button, and would otherwise sell an empty bundle at the full price.
	 *
	 * Relying on a flag instead would drop legitimate bundles out of a returning
	 * customer's saved cart, because the session restore above runs with no such
	 * add in progress.
	 *
	 * @since 1.2.0
	 *
	 * @param bool  $passed         Whether validation has passed so far.
	 * @param int   $product_id     Product being added.
	 * @param int   $quantity       Quantity being added.
	 * @param int   $variation_id   Variation ID, unused for bundles.
	 * @param array $variations     Variation data, unused for bundles.
	 * @param array $cart_item_data Custom data travelling with the line.
	 *
	 * @return bool
	 */
	public function block_unbuilt_bundles( $passed, $product_id, $quantity = 1, $variation_id = 0, $variations = array(), $cart_item_data = array() ) {
		if ( ! $passed ) {
			return $passed;
		}

		$bundle = GLBBWC_Bundle::from_product_id( (int) $product_id );

		if ( ! $bundle ) {
			return $passed;
		}

		if ( self::is_bundle_item( (array) $cart_item_data ) ) {
			/*
			 * A built line. Whether its products are still purchasable is settled
			 * by revalidate_cart() on the next cart or checkout load, which can
			 * explain itself; refusing here would make the line disappear from a
			 * restored cart with no message at all.
			 */
			return $passed;
		}

		// A draft, trashed or switched-off bundle has no picker to send anyone to.
		if ( ! $bundle->is_published() || ! $bundle->is_active() ) {
			wc_add_notice( __( 'This bundle is not currently available.', 'growthlab-bundle-builder-for-woocommerce' ), 'error' );

			return false;
		}

		wc_add_notice(
			sprintf(
				/* translators: 1: opening link tag to the bundle page, 2: closing link tag. */
				__( 'Please choose the items for this bundle first — %1$sbuild your bundle%2$s.', 'growthlab-bundle-builder-for-woocommerce' ),
				'<a href="' . esc_url( $bundle->get_permalink() ) . '">',
				'</a>'
			),
			'error'
		);

		return false;
	}

	/**
	 * Whether a cart item is a bundle line.
	 *
	 * @param array $cart_item Cart item.
	 *
	 * @return bool
	 */
	public static function is_bundle_item( $cart_item ) {
		return ! empty( $cart_item['glbbwc_bundle_id'] ) && ( ! empty( $cart_item['glbbwc_selected_ids'] ) || ! empty( $cart_item['glbbwc_items'] ) );
	}

	/**
	 * Regular total and bundle price for a bundle line, per bundle.
	 *
	 * @since 1.3.0
	 *
	 * @param array $cart_item Cart item.
	 *
	 * @return array{regular:float,price:float,saving:float}
	 */
	public static function get_line_prices( $cart_item ) {
		$bundle  = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );
		$items   = GLBBWC_Selection::from_cart_item( $cart_item );
		$regular = $bundle ? $bundle->get_component_sum( $items ) : 0.0;
		$price   = $bundle ? $bundle->calculate_price( $regular ) : (float) ( $cart_item['glbbwc_price'] ?? 0 );

		/**
		 * Filter the price applied to a bundle cart line.
		 *
		 * This is the extension point for per-product surcharges: add the
		 * surcharge total for `$cart_item['glbbwc_items']` here and it flows
		 * through cart, checkout, and order totals unchanged.
		 *
		 * @since 1.0.0
		 * @since 1.3.0 Receives the price worked out by the bundle's pricing mode.
		 *
		 * @param float              $price     Bundle price.
		 * @param array              $cart_item Cart item.
		 * @param GLBBWC_Bundle|null $bundle    Bundle instance, if it still exists.
		 */
		$price = max( 0.0, (float) apply_filters( 'glbbwc_cart_item_price', $price, $cart_item, $bundle ) );

		return array(
			'regular' => $regular,
			'price'   => $price,
			'saving'  => max( 0.0, round( $regular - $price, wc_get_price_decimals() ) ),
		);
	}

	/**
	 * Price each bundle line from its pricing mode and selection.
	 *
	 * The component sum is also written as the line's *regular* price, so the
	 * block Cart and Checkout show the regular total struck through with the
	 * saving, natively. No sale price is set, so `is_on_sale()` stays false and
	 * coupons that exclude sale items treat bundles exactly as they did in 1.2.
	 *
	 * @since 1.3.0 Applies the bundle's pricing mode.
	 *
	 * @param WC_Cart $cart Cart instance.
	 *
	 * @return void
	 */
	public function set_bundle_prices( $cart ) {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		if ( ! $cart instanceof WC_Cart ) {
			return;
		}

		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( ! self::is_bundle_item( $cart_item ) || ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
				continue;
			}

			// An edit can change what ships, so shipping is re-derived with the price.
			self::apply_line_shipping( $cart_item );

			$max = self::get_line_max_quantity( $cart_item, $cart_item_key );

			if ( null === $max ) {
				$cart_item['data']->delete_meta_data( self::LINE_MAX_META );
			} else {
				$cart_item['data']->update_meta_data( self::LINE_MAX_META, $max );
			}

			$prices = self::get_line_prices( $cart_item );

			$cart_item['data']->set_price( $prices['price'] );
			$cart_item['data']->set_regular_price( $prices['saving'] > 0 ? $prices['regular'] : $prices['price'] );
			$cart_item['data']->set_sale_price( '' );
		}
	}

	/**
	 * Show the regular total struck through in the classic cart's price column.
	 *
	 * @since 1.3.0
	 *
	 * @param string $price_html Price markup.
	 * @param array  $cart_item  Cart item.
	 *
	 * @return string
	 */
	public function cart_item_price( $price_html, $cart_item ) {
		if ( ! self::is_bundle_item( $cart_item ) || ! isset( $cart_item['data'] ) || ! $cart_item['data'] instanceof WC_Product ) {
			return $price_html;
		}

		$prices = self::get_line_prices( $cart_item );

		if ( $prices['saving'] <= 0 ) {
			return $price_html;
		}

		$product = $cart_item['data'];
		$display = WC()->cart && WC()->cart->display_prices_including_tax() ? 'wc_get_price_including_tax' : 'wc_get_price_excluding_tax';

		return wc_format_sale_price(
			$display( $product, array( 'price' => $prices['regular'] ) ),
			$display( $product, array( 'price' => $prices['price'] ) )
		);
	}

	/**
	 * List the picked items under the bundle line, plus the saving.
	 *
	 * These rows are the "children" of the bundle line in every cart surface:
	 * classic cart, mini cart, classic checkout, and the block Cart/Checkout
	 * (which receive them through the Store API).
	 *
	 * @since 1.3.0 Lists variation options and quantities, and the saving.
	 *
	 * @param array $item_data Existing item data rows.
	 * @param array $cart_item Cart item.
	 *
	 * @return array
	 */
	public function display_selection( $item_data, $cart_item ) {
		if ( ! self::is_bundle_item( $cart_item ) ) {
			return $item_data;
		}

		$bundle = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );
		$items  = GLBBWC_Selection::from_cart_item( $cart_item );
		$groups = GLBBWC_Selection::group_labels( $bundle, $items );

		// Single-slot bundles keep the one "Your selection" row they had in 1.0.
		if ( ! $bundle || ! $bundle->has_multiple_slots() || isset( $groups[''] ) ) {
			$all    = array_merge( array(), ...array_values( $groups ) );
			$groups = $all ? array( __( 'Your selection', 'growthlab-bundle-builder-for-woocommerce' ) => $all ) : array();
		}

		foreach ( $groups as $label => $names ) {
			$item_data[] = array(
				'key'     => $label,
				'value'   => implode( ', ', $names ),
				'display' => self::format_names( $names ),
			);
		}

		$prices = self::get_line_prices( $cart_item );

		if ( $prices['saving'] > 0 ) {
			$item_data[] = array(
				'key'     => __( 'Regular total', 'growthlab-bundle-builder-for-woocommerce' ),
				'value'   => GLBBWC_Bundle::plain_price( $prices['regular'] ),
				'display' => esc_html( GLBBWC_Bundle::plain_price( $prices['regular'] ) ),
			);
			$item_data[] = array(
				'key'     => __( 'You save', 'growthlab-bundle-builder-for-woocommerce' ),
				'value'   => GLBBWC_Bundle::plain_price( $prices['saving'] ),
				'display' => esc_html( GLBBWC_Bundle::plain_price( $prices['saving'] ) ),
			);
		}

		return $item_data;
	}

	/**
	 * Render product names as inline, comma-separated markup.
	 *
	 * The block Cart and Checkout strip tags out of a meta row's `display` value
	 * rather than rendering them, so block-level markup such as `<ul><li>` would
	 * collapse into "ItemOneItemTwoItemThree" with no separator. Keeping the
	 * commas outside the spans means the names stay readable whether the markup
	 * survives or is stripped back to plain text.
	 *
	 * @since 1.1.0
	 *
	 * @param string[] $names Product names.
	 *
	 * @return string
	 */
	protected static function format_names( array $names ) {
		return implode(
			', ',
			array_map(
				static function ( $name ) {
					return '<span class="glbbwc-selection-item">' . esc_html( $name ) . '</span>';
				},
				$names
			)
		);
	}

	/**
	 * Group a bundle cart item's selection by slot label.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Labels include variation options and quantities.
	 *
	 * @param array $cart_item Cart item.
	 *
	 * @return array<string,string[]> Slot label => item labels, empty when the
	 *                                item is a single-slot or pre-1.1 line.
	 */
	public static function get_grouped_selection( $cart_item ) {
		$bundle = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );

		if ( ! $bundle || ! $bundle->has_multiple_slots() ) {
			return array();
		}

		$groups = GLBBWC_Selection::group_labels( $bundle, GLBBWC_Selection::from_cart_item( $cart_item ) );

		return isset( $groups[''] ) ? array() : $groups;
	}

	/**
	 * URL that reopens the picker pre-filled with a cart line.
	 *
	 * @since 1.3.0
	 *
	 * @param string        $cart_item_key Cart item key.
	 * @param GLBBWC_Bundle $bundle        Bundle.
	 *
	 * @return string
	 */
	public static function get_edit_url( $cart_item_key, GLBBWC_Bundle $bundle ) {
		$permalink = $bundle->get_permalink();

		return $permalink ? add_query_arg( self::EDIT_QUERY_ARG, rawurlencode( $cart_item_key ), $permalink ) : '';
	}

	/**
	 * Point the cart line at the picker, pre-filled for editing.
	 *
	 * The block Cart links each line's name and image through this permalink,
	 * so it doubles as the "Edit bundle" route there.
	 *
	 * @since 1.3.0 Links to the edit view of the line.
	 *
	 * @param string $permalink Product permalink.
	 * @param array  $cart_item Cart item.
	 *
	 * @return string
	 */
	public function cart_item_permalink( $permalink, $cart_item ) {
		if ( ! self::is_bundle_item( $cart_item ) ) {
			return $permalink;
		}

		$bundle = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );

		if ( ! $bundle ) {
			return $permalink;
		}

		return ! empty( $cart_item['key'] ) ? self::get_edit_url( (string) $cart_item['key'], $bundle ) : $bundle->get_permalink();
	}

	/**
	 * Print an "Edit bundle" link under the line in the classic cart.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Cart item key.
	 *
	 * @return void
	 */
	public function edit_link( $cart_item, $cart_item_key ) {
		if ( ! self::is_bundle_item( $cart_item ) ) {
			return;
		}

		$bundle = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );
		$url    = $bundle ? self::get_edit_url( (string) $cart_item_key, $bundle ) : '';

		if ( '' === $url ) {
			return;
		}

		printf(
			'<div class="glbbwc-edit-bundle"><a href="%1$s" aria-label="%2$s">%3$s</a></div>',
			esc_url( $url ),
			/* translators: %s: bundle name. */
			esc_attr( sprintf( __( 'Edit %s', 'growthlab-bundle-builder-for-woocommerce' ), $bundle->get_title() ) ),
			esc_html__( 'Edit bundle', 'growthlab-bundle-builder-for-woocommerce' )
		);
	}

	/**
	 * Load the cart styles, plus the block-Cart helper on a page built with the Cart block.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function enqueue_block_cart_script() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}

		// Styles the bundle grouping and Edit link in both the classic and block cart.
		wp_enqueue_style( 'glbbwc-bundle-builder' );

		if ( ! has_block( 'woocommerce/cart', get_queried_object_id() ) ) {
			return;
		}

		wp_enqueue_script(
			'glbbwc-cart-blocks',
			GLBBWC_PLUGIN_URL . 'assets/js/bundle-cart-blocks.js',
			array( 'wc-blocks-checkout' ),
			GLBBWC_Plugin::asset_version( 'assets/js/bundle-cart-blocks.js' ),
			true
		);

		wp_localize_script(
			'glbbwc-cart-blocks',
			'glbbwcCartParams',
			array(
				'editLabel' => __( 'Edit bundle', 'growthlab-bundle-builder-for-woocommerce' ),
				'editQuery' => self::EDIT_QUERY_ARG,
			)
		);
	}

	/**
	 * A cart line the shopper may edit, if it belongs to this bundle.
	 *
	 * Only the current session's own cart is consulted, so a guessed key can
	 * never reveal or alter anyone else's line.
	 *
	 * @since 1.3.0
	 *
	 * @param string        $cart_item_key Cart item key.
	 * @param GLBBWC_Bundle $bundle        Bundle being edited.
	 *
	 * @return array|null Cart item.
	 */
	public static function get_editable_line( $cart_item_key, GLBBWC_Bundle $bundle ) {
		if ( '' === $cart_item_key || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}

		$cart_item = WC()->cart->get_cart_item( $cart_item_key );

		if ( ! $cart_item || ! self::is_bundle_item( $cart_item ) || (int) $cart_item['glbbwc_bundle_id'] !== $bundle->get_id() ) {
			return null;
		}

		return $cart_item;
	}

	/**
	 * Replace a bundle line with a new selection, keeping its place in the cart.
	 *
	 * WooCommerce keys cart lines by a hash of their data, so a new selection
	 * always means a new key. The old line is removed, the new one added with
	 * the same quantity, and the cart re-ordered so it sits where the old one
	 * did. If the add fails the old line is put back untouched.
	 *
	 * @since 1.3.0
	 *
	 * @param string $old_key        Key of the line being edited.
	 * @param int    $product_id     Bundle's backing product.
	 * @param int    $quantity       Line quantity.
	 * @param array  $cart_item_data New cart item data.
	 *
	 * @return string|false New cart item key.
	 */
	public static function replace_line( $old_key, $product_id, $quantity, array $cart_item_data ) {
		$cart     = WC()->cart;
		$position = array_search( $old_key, array_keys( $cart->get_cart_contents() ), true );

		$cart->remove_cart_item( $old_key );

		$new_key = $cart->add_to_cart( $product_id, $quantity, 0, array(), $cart_item_data );

		if ( ! $new_key ) {
			$cart->restore_cart_item( $old_key );

			return false;
		}

		// Editing is not removing: no "Undo?" link for the old line.
		$removed = $cart->get_removed_cart_contents();
		unset( $removed[ $old_key ] );
		$cart->set_removed_cart_contents( $removed );

		$contents = $cart->get_cart_contents();

		if ( false !== $position && isset( $contents[ $new_key ] ) ) {
			$line = array( $new_key => $contents[ $new_key ] );
			unset( $contents[ $new_key ] );

			$contents = array_slice( $contents, 0, (int) $position, true ) + $line + array_slice( $contents, (int) $position, null, true );

			$cart->set_cart_contents( $contents );
		}

		$cart->calculate_totals();

		return $new_key;
	}

	/**
	 * Stock each managed product needs across the whole cart.
	 *
	 * WooCommerce checks stock line by line, and bundle components are not cart
	 * lines, so two bundles (or a bundle and a plain line) could each claim the
	 * last unit of the same product. This tally lets both the add-to-cart and
	 * the cart re-check see the combined demand.
	 *
	 * @since 1.3.0
	 *
	 * @param string $exclude_key Cart line to leave out (the one being edited).
	 *
	 * @return array<int,array{unit:WC_Product,qty:int,bundled:bool}> Keyed by stock owner ID.
	 */
	public static function get_cart_demand( $exclude_key = '' ) {
		$demand = array();

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $demand;
		}

		foreach ( WC()->cart->get_cart() as $key => $cart_item ) {
			if ( $key === $exclude_key ) {
				continue;
			}

			if ( self::is_bundle_item( $cart_item ) ) {
				foreach ( GLBBWC_Selection::from_cart_item( $cart_item ) as $item ) {
					$unit = wc_get_product( GLBBWC_Selection::unit_id( $item ) );

					if ( $unit instanceof WC_Product ) {
						self::add_demand( $demand, $unit, $item['qty'] * (int) $cart_item['quantity'], true );
					}
				}
			} elseif ( isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product && ! GLBBWC_Bundle::from_product_id( $cart_item['data']->get_id() ) ) {
				self::add_demand( $demand, $cart_item['data'], (int) $cart_item['quantity'], false );
			}
		}

		return $demand;
	}

	/**
	 * Add units to a demand tally, ignoring products with unlimited stock.
	 *
	 * @since 1.3.0
	 *
	 * @param array      $demand  Tally, by reference.
	 * @param WC_Product $unit    Product or variation.
	 * @param int        $qty     Units.
	 * @param bool       $bundled Whether the units come from a bundle.
	 *
	 * @return void
	 */
	protected static function add_demand( array &$demand, WC_Product $unit, $qty, $bundled ) {
		if ( ! $unit->managing_stock() || $unit->backorders_allowed() ) {
			return;
		}

		$owner = $unit->get_stock_managed_by_id();

		if ( ! isset( $demand[ $owner ] ) ) {
			$demand[ $owner ] = array(
				'unit'    => $unit,
				'qty'     => 0,
				'bundled' => false,
			);
		}

		$demand[ $owner ]['qty']    += (int) $qty;
		$demand[ $owner ]['bundled'] = $demand[ $owner ]['bundled'] || $bundled;
	}

	/**
	 * Whether a new selection fits alongside everything already in the cart.
	 *
	 * @since 1.3.0
	 *
	 * @param array[] $items       Selection items.
	 * @param int     $quantity    Bundle quantity.
	 * @param string  $exclude_key Cart line being replaced, if any.
	 *
	 * @return true|WP_Error
	 */
	public static function check_combined_stock( array $items, $quantity, $exclude_key = '' ) {
		$demand  = self::get_cart_demand( $exclude_key );
		$touched = array();

		foreach ( $items as $item ) {
			$unit = wc_get_product( GLBBWC_Selection::unit_id( $item ) );

			if ( $unit instanceof WC_Product ) {
				self::add_demand( $demand, $unit, $item['qty'] * max( 1, (int) $quantity ), true );
				$touched[ $unit->get_stock_managed_by_id() ] = true;
			}
		}

		$error = new WP_Error();

		foreach ( array_intersect_key( $demand, $touched ) as $row ) {
			if ( ! $row['unit']->has_enough_stock( $row['qty'] ) ) {
				$error->add( 'glbbwc_cart_stock', self::describe_stock_shortfall( $row['unit'] ) );
			}
		}

		return $error->has_errors() ? $error : true;
	}

	/**
	 * Message for a product the cart as a whole needs more of than exists.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $unit Product or variation.
	 *
	 * @return string
	 */
	protected static function describe_stock_shortfall( WC_Product $unit ) {
		return sprintf(
			/* translators: 1: product name, 2: quantity in stock. */
			__( 'There is not enough stock of "%1$s" (%2$s available) for this bundle together with the rest of your cart.', 'growthlab-bundle-builder-for-woocommerce' ),
			wp_strip_all_tags( $unit->get_name() ),
			wc_format_stock_quantity_for_display( (float) $unit->get_stock_quantity(), $unit )
		);
	}

	/**
	 * Re-check every bundle line whenever the cart or checkout is loaded.
	 *
	 * Catches products that sold out, left the category, or were deleted after
	 * the customer built their bundle — and, since 1.3.0, bundles that between
	 * them need more of a product than is left.
	 *
	 * @return void
	 */
	public function revalidate_cart() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$failed = false;

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( ! self::is_bundle_item( $cart_item ) ) {
				continue;
			}

			$bundle = GLBBWC_Bundle::get( (int) $cart_item['glbbwc_bundle_id'] );

			/*
			 * A trashed or unpublished bundle still resolves to an object, so the
			 * status has to be checked separately — otherwise trashing a bundle
			 * would leave it sitting in carts that already held it, still
			 * checkout-able.
			 */
			if ( ! $bundle || ! $bundle->is_published() ) {
				wc_add_notice( __( 'A bundle in your cart is no longer available and has been removed.', 'growthlab-bundle-builder-for-woocommerce' ), 'error' );
				WC()->cart->remove_cart_item( $cart_item_key );
				continue;
			}

			// Pre-1.3 lines carry no items; GLBBWC_Selection converts them.
			$validation = $bundle->validate_items( GLBBWC_Selection::from_cart_item( $cart_item ), (int) $cart_item['quantity'] );

			if ( is_wp_error( $validation ) ) {
				$failed = true;

				foreach ( array_unique( $validation->get_error_messages() ) as $message ) {
					wc_add_notice(
						esc_html(
							sprintf(
								/* translators: 1: bundle name, 2: reason the bundle is invalid. */
								__( '%1$s: %2$s', 'growthlab-bundle-builder-for-woocommerce' ),
								$bundle->get_title(),
								$message
							)
						),
						'error'
					);
				}
			}
		}

		// Line-level problems already explain themselves; only then look across lines.
		if ( $failed ) {
			return;
		}

		foreach ( self::get_cart_demand() as $row ) {
			if ( $row['bundled'] && ! $row['unit']->has_enough_stock( $row['qty'] ) ) {
				wc_add_notice( esc_html( self::describe_stock_shortfall( $row['unit'] ) ), 'error' );
			}
		}
	}

	/**
	 * Resolve product names for a set of IDs, falling back gracefully.
	 *
	 * @param int[] $product_ids Selected product IDs.
	 *
	 * @return string[]
	 */
	public static function get_selected_names( array $product_ids ) {
		$names = array();

		foreach ( array_map( 'absint', $product_ids ) as $product_id ) {
			$product = wc_get_product( $product_id );

			$names[] = $product instanceof WC_Product
				? $product->get_name()
				: sprintf(
					/* translators: %d: product ID. */
					__( 'Removed product (#%d)', 'growthlab-bundle-builder-for-woocommerce' ),
					$product_id
				);
		}

		return $names;
	}
}
