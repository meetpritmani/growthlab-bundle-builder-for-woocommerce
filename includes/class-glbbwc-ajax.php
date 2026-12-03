<?php
/**
 * AJAX endpoints.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-side add-to-cart handler.
 *
 * The browser's count is never trusted — every selection is re-validated here
 * against the bundle's own rules before it may reach the cart.
 *
 * @since 1.0.0
 */
class GLBBWC_Ajax {

	/**
	 * Single instance.
	 *
	 * @var GLBBWC_Ajax|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return GLBBWC_Ajax
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Hook into WordPress.
	 */
	protected function __construct() {
		add_action( 'wp_ajax_glbbwc_add_bundle_to_cart', array( $this, 'add_bundle_to_cart' ) );
		add_action( 'wp_ajax_nopriv_glbbwc_add_bundle_to_cart', array( $this, 'add_bundle_to_cart' ) );
	}

	/**
	 * Read the 1.3.0 `items` payload: a JSON-encoded list of selection items.
	 *
	 * Every field is re-sanitised by GLBBWC_Selection::normalise_items(), and
	 * then checked against the bundle by GLBBWC_Bundle::validate_items().
	 *
	 * @since 1.3.0
	 *
	 * @return array[]|null Items, or null when the request used an older format.
	 */
	protected function parse_posted_items() {
		// Nonce is verified by the caller, add_bundle_to_cart().
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['items'] ) ) {
			return null;
		}

		// Decoded, then every field is sanitised by normalise_items().
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = wp_unslash( $_POST['items'] );

		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}

		return GLBBWC_Selection::normalise_items( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Read the posted `slots[<slot_id>][]` payload into a slot map.
	 *
	 * Unknown slot IDs are dropped rather than trusted, so the browser cannot
	 * invent a slot to smuggle products past per-slot validation.
	 *
	 * @since 1.1.0
	 *
	 * @param GLBBWC_Bundle $bundle Bundle being added.
	 *
	 * @return array|null Map of `slot_id => int[]`, or null when the request used
	 *                    the 1.0 flat `products[]` format.
	 */
	protected function parse_posted_slot_map( GLBBWC_Bundle $bundle ) {
		// Nonce is verified by the caller, add_bundle_to_cart().
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['slots'] ) || ! is_array( $_POST['slots'] ) ) {
			return null;
		}

		// Sanitised on access; each value is re-cast with absint() below.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw = map_deep( wp_unslash( (array) $_POST['slots'] ), 'absint' );
		$map = array();

		foreach ( $bundle->get_slots() as $slot ) {
			$picked = isset( $raw[ $slot['id'] ] ) ? (array) $raw[ $slot['id'] ] : array();

			$map[ $slot['id'] ] = array_values( array_unique( array_filter( array_map( 'absint', $picked ) ) ) );
		}

		return $map;
	}

	/**
	 * Read whichever selection format the request used into items.
	 *
	 * 1.3.0 posts `items`; 1.1–1.2 posted `slots[<slot_id>][]`; 1.0 posted a
	 * flat `products[]`. All three are accepted, so a cached script or a
	 * third-party integration written against an older endpoint keeps working.
	 *
	 * @since 1.3.0
	 *
	 * @param GLBBWC_Bundle $bundle Bundle being added.
	 *
	 * @return array[]
	 */
	protected function parse_posted_selection( GLBBWC_Bundle $bundle ) {
		$items = $this->parse_posted_items();

		if ( null !== $items ) {
			return $items;
		}

		$slot_map = $this->parse_posted_slot_map( $bundle );

		if ( null !== $slot_map ) {
			$product_ids = array();

			foreach ( $slot_map as $picked ) {
				$product_ids = array_merge( $product_ids, $picked );
			}

			return GLBBWC_Selection::items_from_ids( $product_ids, $slot_map );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by add_bundle_to_cart().
		$raw_products = isset( $_POST['products'] ) ? array_map( 'absint', wp_unslash( (array) $_POST['products'] ) ) : array();
		$product_ids  = array_values( array_unique( array_filter( $raw_products ) ) );

		return GLBBWC_Selection::items_from_ids( $product_ids, $bundle->get_slot_map_for( $product_ids ) );
	}

	/**
	 * Send a JSON error response with de-duplicated messages.
	 *
	 * @since 1.3.0
	 *
	 * @param string[] $messages Messages.
	 * @param int      $status   HTTP status.
	 *
	 * @return void
	 */
	protected function fail( array $messages, $status = 400 ) {
		wp_send_json_error( array( 'messages' => array_values( array_unique( array_map( 'wp_strip_all_tags', $messages ) ) ) ), $status );
	}

	/**
	 * Validate a selection and add the bundle to the cart.
	 *
	 * @since 1.3.0 Accepts `items`, and `cart_item_key` to replace an existing
	 *              bundle line in place ("Edit bundle").
	 *
	 * @return void
	 */
	public function add_bundle_to_cart() {
		check_ajax_referer( GLBBWC_Frontend::NONCE_ACTION, 'nonce' );

		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			$this->fail( array( __( 'The cart is unavailable. Please reload the page.', 'growthlab-bundle-builder-for-woocommerce' ) ), 500 );
		}

		$bundle_id = isset( $_POST['bundle_id'] ) ? absint( wp_unslash( $_POST['bundle_id'] ) ) : 0;
		$quantity  = isset( $_POST['quantity'] ) ? absint( wp_unslash( $_POST['quantity'] ) ) : 1;
		$quantity  = max( 1, $quantity );
		$edit_key  = isset( $_POST['cart_item_key'] ) ? sanitize_key( wp_unslash( $_POST['cart_item_key'] ) ) : '';

		$bundle = GLBBWC_Bundle::get( $bundle_id );

		if ( ! $bundle ) {
			$this->fail( array( __( 'That bundle no longer exists.', 'growthlab-bundle-builder-for-woocommerce' ) ), 404 );
		}

		// Editing keeps the line's quantity; only the selection changes.
		if ( '' !== $edit_key ) {
			$existing = GLBBWC_Cart::get_editable_line( $edit_key, $bundle );

			if ( ! $existing ) {
				$this->fail( array( __( 'This bundle is no longer in your cart. Please add it again.', 'growthlab-bundle-builder-for-woocommerce' ) ), 409 );
			}

			$quantity = max( 1, (int) $existing['quantity'] );
		}

		$items      = $this->parse_posted_selection( $bundle );
		$validation = $bundle->validate_items( $items, $quantity );

		if ( is_wp_error( $validation ) ) {
			$this->fail( $validation->get_error_messages() );
		}

		$items = $bundle->prepare_items( $items );

		// Stock shared with other lines already in the cart.
		$demand = GLBBWC_Cart::check_combined_stock( $items, $quantity, $edit_key );

		if ( is_wp_error( $demand ) ) {
			$this->fail( $demand->get_error_messages() );
		}

		$product_id = $bundle->get_product_id();

		if ( ! $product_id || ! wc_get_product( $product_id ) ) {
			// Self-heal a bundle whose hidden product was deleted outside the admin screen.
			$product_id = $bundle->sync_product();
		}

		if ( ! $product_id ) {
			$this->fail( array( __( 'This bundle cannot be purchased right now. Please contact the store.', 'growthlab-bundle-builder-for-woocommerce' ) ), 500 );
		}

		$product_ids    = GLBBWC_Selection::unit_ids( $items );
		$cart_item_data = array(
			'glbbwc_bundle_id'    => $bundle->get_id(),
			'glbbwc_selected_ids' => $product_ids,
			'glbbwc_items'        => $items,
			'glbbwc_price'        => $bundle->calculate_price( $bundle->get_component_sum( $items ) ),
		);

		// Kept for code written against 1.1–1.2, which read the slot map.
		if ( $bundle->has_multiple_slots() ) {
			$cart_item_data['glbbwc_slot_map'] = GLBBWC_Selection::slot_map( $items );
		}

		/**
		 * Filter the cart item data stored against a bundle line.
		 *
		 * Keys added here become part of the cart item hash, so two selections
		 * that differ only by custom data will occupy separate cart lines.
		 *
		 * @since 1.0.0
		 *
		 * @param array         $cart_item_data Cart item data.
		 * @param GLBBWC_Bundle $bundle         Bundle instance.
		 * @param int[]         $product_ids    Selected product (or variation) IDs.
		 */
		$cart_item_data = apply_filters( 'glbbwc_bundle_cart_item_data', $cart_item_data, $bundle, $product_ids );

		/**
		 * Fires immediately before a validated bundle is added to the cart.
		 *
		 * @since 1.0.0
		 *
		 * @param GLBBWC_Bundle $bundle         Bundle instance.
		 * @param int[]         $product_ids    Selected product (or variation) IDs.
		 * @param int           $quantity       Bundle quantity.
		 * @param array         $cart_item_data Cart item data about to be stored.
		 */
		do_action( 'glbbwc_before_add_bundle_to_cart', $bundle, $product_ids, $quantity, $cart_item_data );

		/*
		 * `$cart_item_data` carries the validated selection, which is what marks
		 * this line as a built bundle for GLBBWC_Cart::block_unbuilt_bundles().
		 */
		$cart_item_key = '' !== $edit_key
			? GLBBWC_Cart::replace_line( $edit_key, $product_id, $quantity, $cart_item_data )
			: WC()->cart->add_to_cart( $product_id, $quantity, 0, array(), $cart_item_data );

		if ( ! $cart_item_key ) {
			$messages = wc_get_notices( 'error' );
			wc_clear_notices();

			$messages = $messages
				? wp_list_pluck( $messages, 'notice' )
				: array( __( 'The bundle could not be added to your cart. Please try again.', 'growthlab-bundle-builder-for-woocommerce' ) );

			$this->fail( $messages );
		}

		/**
		 * Fires after a bundle has been added to the cart.
		 *
		 * @since 1.0.0
		 *
		 * @param string        $cart_item_key Cart item key.
		 * @param GLBBWC_Bundle $bundle        Bundle instance.
		 * @param int[]         $product_ids   Selected product (or variation) IDs.
		 * @param int           $quantity      Bundle quantity.
		 */
		do_action( 'glbbwc_after_add_bundle_to_cart', $cart_item_key, $bundle, $product_ids, $quantity );

		/*
		 * Follow the store's own "Redirect to the cart page after successful
		 * addition" setting rather than forcing the cart on every add, so a
		 * bundle behaves like every other product in the shop. When the setting
		 * is off the picker stays put, shows its success notice and clears the
		 * selection for the next build. An edit always returns to the cart,
		 * which is where the shopper came from.
		 */
		$redirect = '' !== $edit_key || 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ? wc_get_cart_url() : '';

		// An edit returns to the cart page it was started from (e.g. a classic cart page).
		if ( '' !== $edit_key && isset( $_POST['return_url'] ) ) {
			$return = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['return_url'] ) ), '' );
			$page   = $return ? url_to_postid( $return ) : 0;

			if ( $page && ( (int) wc_get_page_id( 'cart' ) === $page || has_shortcode( (string) get_post_field( 'post_content', $page ), 'woocommerce_cart' ) || has_block( 'woocommerce/cart', $page ) ) ) {
				$redirect = $return;
			}
		}

		/**
		 * Filter where the customer is sent after adding a bundle.
		 *
		 * Defaults to the store's cart-redirect setting. Return an empty string
		 * to keep them on the picker, or a URL to always send them somewhere.
		 *
		 * @since 1.0.0
		 *
		 * @param string        $url    Redirect URL.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		$redirect = apply_filters( 'glbbwc_add_to_cart_redirect', $redirect, $bundle );

		wp_send_json_success(
			array(
				'cartItemKey' => $cart_item_key,
				'redirect'    => $redirect,
				'message'     => sprintf(
					'' !== $edit_key
						/* translators: %s: bundle name. */
						? __( '"%s" has been updated in your cart.', 'growthlab-bundle-builder-for-woocommerce' )
						/* translators: %s: bundle name. */
						: __( '"%s" has been added to your cart.', 'growthlab-bundle-builder-for-woocommerce' ),
					$bundle->get_title()
				),
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied so mini-cart widgets can refresh; not a hook this plugin owns.
				'fragments'   => apply_filters( 'woocommerce_add_to_cart_fragments', array() ),
				'cartHash'    => WC()->cart->get_cart_hash(),
			)
		);
	}
}
