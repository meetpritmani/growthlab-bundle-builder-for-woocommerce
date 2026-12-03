<?php
/**
 * Order integration.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Persists bundle selections onto orders and materialises them as zero-priced
 * child line items so WooCommerce handles stock natively.
 *
 * Because each picked product becomes a real order line item, stock reduction,
 * restock-on-refund, low-stock notifications, and reports all work without any
 * custom inventory code. Since 1.3.0 a picked variation becomes a child line
 * for that variation, carrying its attributes, so variation stock is handled
 * natively too and the options show on the order screen and in emails.
 *
 * @since 1.0.0
 */
class GLBBWC_Order {

	const ITEM_META_BUNDLE_ID  = '_glbbwc_bundle_id';
	const ITEM_META_SELECTED   = '_glbbwc_selected_ids';
	const ITEM_META_PARENT     = '_glbbwc_bundle_parent';
	const ITEM_META_PARENT_KEY = '_glbbwc_bundle_parent_key';

	/**
	 * Slot map recorded on multi-slot bundle lines, added in 1.1.0.
	 */
	const ITEM_META_SLOT_MAP = '_glbbwc_slot_map';

	/**
	 * Full selection items recorded on bundle lines, added in 1.3.0.
	 *
	 * @since 1.3.0
	 */
	const ITEM_META_ITEMS = '_glbbwc_items';

	/**
	 * Sum of the picked items' prices (per bundle) on bundle lines, added in 1.3.0.
	 *
	 * @since 1.3.0
	 */
	const ITEM_META_REGULAR = '_glbbwc_regular_total';

	/**
	 * Single instance.
	 *
	 * @var GLBBWC_Order|null
	 */
	protected static $instance = null;

	/**
	 * Set while re-ordering, to skip re-adding zero-priced child items.
	 *
	 * @var bool
	 */
	protected $skip_next_add_to_cart = false;

	/**
	 * Child items waiting for their parent line to be added, per order object.
	 *
	 * WooCommerce adds a line to the order only *after* the line-item hook has
	 * run, so children added inside the hook would land above their parent.
	 * They are queued instead and added as soon as the parent is in place.
	 *
	 * @since 1.3.0
	 *
	 * @var array<int,WC_Order_Item_Product[]>
	 */
	protected $pending_children = array();

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return GLBBWC_Order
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
		// Priority 1 flushes the previous bundle's children, whose parent has just
		// been added, before this line's own hook work at priority 10.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'flush_children_before_next_line' ), 1, 4 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'create_order_line_item' ), 10, 4 );
		add_action( 'woocommerce_before_order_object_save', array( $this, 'flush_pending_children' ) );
		add_filter( 'woocommerce_order_get_items', array( $this, 'group_legacy_children' ) );
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'display_meta_key' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_item_meta' ) );
		add_filter( 'woocommerce_order_item_name', array( $this, 'order_item_name' ), 10, 2 );

		// "Order again" support: restore bundle data, never re-add free child items.
		add_filter( 'woocommerce_order_again_cart_item_data', array( $this, 'order_again_cart_item_data' ), 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'maybe_skip_add_to_cart' ) );
	}

	/**
	 * Internal meta keys, never shown to customers or admins.
	 *
	 * @since 1.3.0
	 *
	 * @return string[]
	 */
	protected static function internal_keys() {
		return array(
			self::ITEM_META_BUNDLE_ID,
			self::ITEM_META_SELECTED,
			self::ITEM_META_SLOT_MAP,
			self::ITEM_META_ITEMS,
			self::ITEM_META_REGULAR,
			self::ITEM_META_PARENT,
			self::ITEM_META_PARENT_KEY,
		);
	}

	/**
	 * Write bundle meta onto the order line and add its child items.
	 *
	 * @param WC_Order_Item_Product $item          Order line item.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item values.
	 * @param WC_Order              $order         Order being created.
	 *
	 * @return void
	 */
	public function create_order_line_item( $item, $cart_item_key, $values, $order ) {
		if ( ! GLBBWC_Cart::is_bundle_item( $values ) ) {
			return;
		}

		$bundle_id = (int) $values['glbbwc_bundle_id'];
		$bundle    = GLBBWC_Bundle::get( $bundle_id );
		$items     = GLBBWC_Selection::from_cart_item( $values );
		$unit_ids  = GLBBWC_Selection::unit_ids( $items );
		$quantity  = max( 1, (int) $values['quantity'] );

		$item->add_meta_data( self::ITEM_META_BUNDLE_ID, $bundle_id, true );
		$item->add_meta_data( self::ITEM_META_SELECTED, $unit_ids, true );
		$item->add_meta_data( self::ITEM_META_ITEMS, $items, true );

		// Multi-slot bundles get one visible row per slot; single-slot bundles
		// keep the exact "Your selection" row they had in 1.0.
		$grouped = GLBBWC_Cart::get_grouped_selection( $values );

		if ( $grouped ) {
			$item->add_meta_data( self::ITEM_META_SLOT_MAP, GLBBWC_Selection::slot_map( $items ), true );

			foreach ( $grouped as $label => $group_names ) {
				$item->add_meta_data( $label, implode( ', ', $group_names ), true );
			}
		} else {
			$item->add_meta_data( __( 'Your selection', 'growthlab-bundle-builder-for-woocommerce' ), implode( ', ', array_map( array( 'GLBBWC_Selection', 'label' ), $items ) ), true );
		}

		$prices = GLBBWC_Cart::get_line_prices( $values );

		$item->add_meta_data( self::ITEM_META_REGULAR, $prices['regular'], true );

		if ( $prices['saving'] > 0 ) {
			$item->add_meta_data( __( 'Regular total', 'growthlab-bundle-builder-for-woocommerce' ), GLBBWC_Bundle::plain_price( $prices['regular'] ), true );
			$item->add_meta_data( __( 'You save', 'growthlab-bundle-builder-for-woocommerce' ), GLBBWC_Bundle::plain_price( $prices['saving'] ), true );
		}

		/**
		 * Fires while a bundle order line item is being created.
		 *
		 * @since 1.0.0
		 *
		 * @param WC_Order_Item_Product $item        Order line item.
		 * @param int                   $bundle_id   Bundle post ID.
		 * @param int[]                 $product_ids Selected product (or variation) IDs.
		 * @param WC_Order              $order       Order being created.
		 */
		do_action( 'glbbwc_create_order_line_item', $item, $bundle_id, $unit_ids, $order );

		/**
		 * Filter whether picked products are added as zero-priced child line items.
		 *
		 * Disabling this stops WooCommerce from reducing stock for the picked
		 * products — you would need to handle inventory yourself.
		 *
		 * @since 1.0.0
		 *
		 * @param bool     $enabled   Whether to add child line items.
		 * @param int      $bundle_id Bundle post ID.
		 * @param WC_Order $order     Order being created.
		 */
		if ( ! apply_filters( 'glbbwc_add_child_line_items', true, $bundle_id, $order ) ) {
			return;
		}

		$bundle_title = $bundle ? $bundle->get_title() : get_the_title( $bundle_id );

		foreach ( $items as $picked ) {
			$unit = wc_get_product( GLBBWC_Selection::unit_id( $picked ) );

			if ( ! $unit instanceof WC_Product ) {
				continue;
			}

			// Mirrors WC_Abstract_Order::add_product(), but priced at zero — the
			// bundle price is already carried by the parent line.
			$child = new WC_Order_Item_Product();
			$child->set_props(
				array(
					'name'         => $unit->get_name(),
					'tax_class'    => $unit->get_tax_class(),
					'product_id'   => $unit->is_type( 'variation' ) ? $unit->get_parent_id() : $unit->get_id(),
					'variation_id' => $unit->is_type( 'variation' ) ? $unit->get_id() : 0,
					'quantity'     => $quantity * (int) $picked['qty'],
					'subtotal'     => 0,
					'total'        => 0,
					'subtotal_tax' => 0,
					'total_tax'    => 0,
					'taxes'        => array(
						'total'    => array(),
						'subtotal' => array(),
					),
				)
			);
			$child->set_backorder_meta();

			// The same `pa_size => m` meta WooCommerce writes for a variation line,
			// so the order screen, emails and reports show the chosen options.
			foreach ( $picked['attributes'] as $key => $value ) {
				if ( '' !== $value ) {
					$child->add_meta_data( substr( $key, strlen( 'attribute_' ) ), $value, true );
				}
			}

			$child->add_meta_data( self::ITEM_META_PARENT, $bundle_id, true );
			$child->add_meta_data( self::ITEM_META_PARENT_KEY, $cart_item_key, true );
			$child->add_meta_data( __( 'Part of bundle', 'growthlab-bundle-builder-for-woocommerce' ), $bundle_title, true );

			$this->pending_children[ spl_object_id( $order ) ][] = $child;
		}
	}

	/**
	 * Add queued children before the next cart line is turned into an order line.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Order_Item_Product $item          Line about to be created (unused).
	 * @param string                $cart_item_key Cart item key (unused).
	 * @param array                 $values        Cart item values (unused).
	 * @param WC_Order              $order         Order being created.
	 *
	 * @return void
	 */
	public function flush_children_before_next_line( $item, $cart_item_key, $values, $order ) {
		$this->flush_pending_children( $order );
	}

	/**
	 * Add any queued children to the order, right after their parent line.
	 *
	 * Also runs just before the order is saved, which places the children of
	 * the last bundle line in the cart.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return void
	 */
	public function flush_pending_children( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$key = spl_object_id( $order );

		if ( empty( $this->pending_children[ $key ] ) ) {
			return;
		}

		$children = $this->pending_children[ $key ];
		unset( $this->pending_children[ $key ] );

		foreach ( $children as $child ) {
			$order->add_item( $child );
		}
	}

	/**
	 * List the children of orders saved before 1.3.0 beneath their bundle line.
	 *
	 * Up to 1.2 the zero-priced children were added to the order before their
	 * parent, so they were stored — and displayed — above it. The stored order
	 * is left alone; the items are only re-sequenced when read, and only for
	 * orders laid out that way (a child appears before any bundle line), so
	 * orders written by 1.3.0 are returned untouched.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Order_Item[] $items Items, keyed by item ID.
	 *
	 * @return WC_Order_Item[]
	 */
	public function group_legacy_children( $items ) {
		if ( ! is_array( $items ) || count( $items ) < 2 ) {
			return $items;
		}

		$legacy = false;

		foreach ( $items as $item ) {
			if ( self::is_child_item( $item ) ) {
				$legacy = true;
				break;
			}

			if ( self::is_bundle_item( $item ) ) {
				return $items;
			}
		}

		if ( ! $legacy ) {
			return $items;
		}

		$grouped = array();
		$pending = array();

		foreach ( $items as $item_id => $item ) {
			if ( self::is_child_item( $item ) ) {
				$pending[ $item_id ] = $item;
				continue;
			}

			$grouped[ $item_id ] = $item;

			if ( ! self::is_bundle_item( $item ) ) {
				continue;
			}

			$bundle_id = (int) $item->get_meta( self::ITEM_META_BUNDLE_ID, true );

			// In the legacy layout a bundle's children are the ones just before it.
			foreach ( $pending as $child_id => $child ) {
				if ( (int) $child->get_meta( self::ITEM_META_PARENT, true ) === $bundle_id ) {
					$grouped[ $child_id ] = $child;
					unset( $pending[ $child_id ] );
				}
			}
		}

		// Anything unmatched keeps its place at the end rather than disappearing.
		return $grouped + $pending;
	}

	/**
	 * Whether an order item is a zero-priced bundle child.
	 *
	 * @param WC_Order_Item $item Order item.
	 *
	 * @return bool
	 */
	public static function is_child_item( $item ) {
		return $item instanceof WC_Order_Item && (int) $item->get_meta( self::ITEM_META_PARENT, true ) > 0;
	}

	/**
	 * Whether an order item is a bundle line.
	 *
	 * @param WC_Order_Item $item Order item.
	 *
	 * @return bool
	 */
	public static function is_bundle_item( $item ) {
		return $item instanceof WC_Order_Item && (int) $item->get_meta( self::ITEM_META_BUNDLE_ID, true ) > 0;
	}

	/**
	 * Indent child items so the bundle grouping reads clearly.
	 *
	 * @param string        $name Item name.
	 * @param WC_Order_Item $item Order item.
	 *
	 * @return string
	 */
	public function order_item_name( $name, $item ) {
		if ( ! self::is_child_item( $item ) ) {
			return $name;
		}

		/**
		 * Filter the prefix shown before a bundle child line item's name.
		 *
		 * @since 1.0.0
		 *
		 * @param string        $prefix Prefix string.
		 * @param WC_Order_Item $item   Order item.
		 */
		$prefix = apply_filters( 'glbbwc_child_item_name_prefix', '↳ ', $item );

		return $prefix . $name;
	}

	/**
	 * Keep internal meta out of the customer-facing meta list.
	 *
	 * @param string $display_key Display key.
	 *
	 * @return string
	 */
	public function display_meta_key( $display_key ) {
		return in_array( $display_key, self::internal_keys(), true ) ? '' : $display_key;
	}

	/**
	 * Hide internal meta on the admin order screen.
	 *
	 * @param array $hidden Hidden meta keys.
	 *
	 * @return array
	 */
	public function hidden_item_meta( $hidden ) {
		return array_merge( (array) $hidden, self::internal_keys() );
	}

	/**
	 * Restore bundle data when a customer re-orders.
	 *
	 * Bundle lines keep their selection; the zero-priced child items are flagged
	 * to be skipped, otherwise re-ordering would drop free products in the cart.
	 *
	 * @param array         $data Cart item data.
	 * @param WC_Order_Item $item Order item being re-added.
	 *
	 * @return array
	 */
	public function order_again_cart_item_data( $data, $item ) {
		// Reset first: WC_Cart::add_to_cart can bail before our validation filter
		// runs, which would otherwise leave a stale flag set for the next item.
		$this->skip_next_add_to_cart = false;

		if ( self::is_child_item( $item ) ) {
			$this->skip_next_add_to_cart = true;

			return $data;
		}

		if ( ! self::is_bundle_item( $item ) ) {
			return $data;
		}

		$bundle = GLBBWC_Bundle::get( (int) $item->get_meta( self::ITEM_META_BUNDLE_ID, true ) );

		if ( ! $bundle ) {
			$this->skip_next_add_to_cart = true;

			return $data;
		}

		// Pre-1.3 lines carry no items; GLBBWC_Selection converts them.
		$items = GLBBWC_Selection::from_order_item( $item );

		if ( is_wp_error( $bundle->validate_items( $items, (int) $item->get_quantity() ) ) ) {
			// The old selection is no longer buyable — send them back to the picker instead.
			$this->skip_next_add_to_cart = true;

			return $data;
		}

		$items = $bundle->prepare_items( $items );

		$data['glbbwc_bundle_id']    = $bundle->get_id();
		$data['glbbwc_selected_ids'] = GLBBWC_Selection::unit_ids( $items );
		$data['glbbwc_items']        = $items;
		$data['glbbwc_price']        = $bundle->calculate_price( $bundle->get_component_sum( $items ) );

		if ( $bundle->has_multiple_slots() ) {
			$data['glbbwc_slot_map'] = GLBBWC_Selection::slot_map( $items );
		}

		return $data;
	}

	/**
	 * Consume the skip flag set during "order again".
	 *
	 * @param bool $passed Whether validation passed.
	 *
	 * @return bool
	 */
	public function maybe_skip_add_to_cart( $passed ) {
		if ( $this->skip_next_add_to_cart ) {
			$this->skip_next_add_to_cart = false;

			return false;
		}

		return $passed;
	}
}
