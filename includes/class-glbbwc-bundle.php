<?php
/**
 * Bundle model.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read/write wrapper around a single `glbbwc_bundle` post.
 *
 * Owns everything that answers "what is this bundle and what may go in it" —
 * settings, eligible products, selection validation, and the hidden
 * WooCommerce product that represents the bundle in the cart.
 *
 * @since 1.0.0
 */
class GLBBWC_Bundle {

	const POST_TYPE = 'glbbwc_bundle';

	const META_CATEGORIES = '_glbbwc_categories';
	const META_ITEM_COUNT = '_glbbwc_item_count';
	const META_PRICE      = '_glbbwc_price';
	const META_ACTIVE     = '_glbbwc_active';
	const META_PRODUCT_ID = '_glbbwc_product_id';

	/**
	 * Product categories the bundle itself is listed under, added in 1.2.0.
	 *
	 * Deliberately separate from META_CATEGORIES: that key says which products a
	 * customer may pick, this one says where the finished bundle appears in the
	 * shop. Conflating them would put the bundle inside its own picker.
	 *
	 * @since 1.2.0
	 */
	const META_SHOP_CATEGORIES = '_glbbwc_shop_categories';

	/**
	 * Attachment IDs shown in the bundle's product gallery, added in 1.2.0.
	 *
	 * @since 1.2.0
	 */
	const META_GALLERY_IDS = '_glbbwc_gallery_ids';

	/**
	 * Whether the bundle is listed in the shop catalog, added in 1.2.0.
	 *
	 * Absent on bundles saved before 1.2.0, which stay hidden exactly as they
	 * were so an upgrade never publishes a bundle the store did not choose to
	 * list.
	 *
	 * @since 1.2.0
	 */
	const META_CATALOG_VISIBLE = '_glbbwc_catalog_visible';

	/**
	 * Optional manual ceiling on how many bundles may be sold, added in 1.2.0.
	 *
	 * Empty means "no ceiling" — availability is then purely what the component
	 * stock supports. See get_buildable_quantity().
	 *
	 * @since 1.2.0
	 */
	const META_STOCK_LIMIT = '_glbbwc_stock_limit';

	/**
	 * Category slots, added in 1.1.0.
	 *
	 * Stored as a list of `array( 'id', 'categories', 'count' )`; since 1.3.0
	 * each slot also carries `min`, `max` and `repeat`. Bundles saved before
	 * 1.1.0 have no value here and are represented by a single slot derived
	 * from META_CATEGORIES + META_ITEM_COUNT, so they keep behaving exactly as
	 * they did in 1.0. A slot without `min`/`max` reads as min = max = count.
	 */
	const META_SLOTS = '_glbbwc_slots';

	/**
	 * Pricing mode, added in 1.3.0. One of the PRICING_* constants.
	 *
	 * Absent on bundles saved before 1.3.0, which read as PRICING_FIXED — the
	 * only behaviour those versions had — so an upgrade never reprices a bundle.
	 *
	 * @since 1.3.0
	 */
	const META_PRICING_MODE = '_glbbwc_pricing_mode';

	/**
	 * Discount value for the percentage and amount-off modes, added in 1.3.0.
	 *
	 * @since 1.3.0
	 */
	const META_DISCOUNT = '_glbbwc_discount';

	/**
	 * Charge the sum of the picked items' own prices.
	 *
	 * @since 1.3.0
	 */
	const PRICING_SUM = 'sum';

	/**
	 * Charge one flat price whatever is picked (the 1.0–1.2 behaviour).
	 *
	 * @since 1.3.0
	 */
	const PRICING_FIXED = 'fixed';

	/**
	 * Charge the sum of the picked items less a percentage.
	 *
	 * @since 1.3.0
	 */
	const PRICING_PERCENT = 'percent';

	/**
	 * Charge the sum of the picked items less a fixed amount.
	 *
	 * @since 1.3.0
	 */
	const PRICING_FIXED_OFF = 'fixed_off';

	/**
	 * Most picks one slot may ask for.
	 *
	 * @since 1.3.0
	 */
	const MAX_SLOT_PICKS = 50;

	/**
	 * Meta key written on the hidden product pointing back at the bundle.
	 */
	const PRODUCT_META_BUNDLE_ID = '_glbbwc_bundle_id';

	/**
	 * Bundle post ID.
	 *
	 * @var int
	 */
	protected $id = 0;

	/**
	 * Bundle post object.
	 *
	 * @var WP_Post|null
	 */
	protected $post = null;

	/**
	 * Memoised buildable quantity for this request.
	 *
	 * Holds `false` until computed, then an int or null (unlimited). Component
	 * stock cannot change within a single request in any way that matters here,
	 * and the figure is re-derived from live data on every add-to-cart.
	 *
	 * @since 1.2.0
	 *
	 * @var int|null|false
	 */
	protected $buildable = false;

	/**
	 * Constructor.
	 *
	 * @param int|WP_Post $bundle Bundle post ID or object.
	 */
	public function __construct( $bundle ) {
		$post = get_post( $bundle );

		if ( $post instanceof WP_Post && self::POST_TYPE === $post->post_type ) {
			$this->post = $post;
			$this->id   = (int) $post->ID;
		}
	}

	/**
	 * Load a bundle, or null when the ID is not a bundle.
	 *
	 * @param int|WP_Post $bundle Bundle post ID or object.
	 *
	 * @return GLBBWC_Bundle|null
	 */
	public static function get( $bundle ) {
		$instance = new self( $bundle );

		return $instance->exists() ? $instance : null;
	}

	/**
	 * Whether the underlying post resolved.
	 *
	 * @return bool
	 */
	public function exists() {
		return $this->id > 0;
	}

	/**
	 * Bundle post ID.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Bundle post object.
	 *
	 * @return WP_Post|null
	 */
	public function get_post() {
		return $this->post;
	}

	/**
	 * Bundle title.
	 *
	 * @return string
	 */
	public function get_title() {
		return $this->post ? $this->post->post_title : '';
	}

	/**
	 * Bundle permalink.
	 *
	 * @return string
	 */
	public function get_permalink() {
		return $this->exists() ? (string) get_permalink( $this->id ) : '';
	}

	/**
	 * Source category term IDs.
	 *
	 * @return int[]
	 */
	public function get_category_ids() {
		$categories = get_post_meta( $this->id, self::META_CATEGORIES, true );

		if ( ! is_array( $categories ) ) {
			$categories = array();
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $categories ) ) ) );
	}

	/**
	 * Product categories the finished bundle is listed under in the shop.
	 *
	 * @since 1.2.0
	 *
	 * @return int[]
	 */
	public function get_shop_category_ids() {
		$categories = get_post_meta( $this->id, self::META_SHOP_CATEGORIES, true );

		if ( ! is_array( $categories ) ) {
			$categories = array();
		}

		$categories = array_values( array_unique( array_filter( array_map( 'absint', $categories ) ) ) );

		/**
		 * Filter the product categories a bundle is listed under.
		 *
		 * @since 1.2.0
		 *
		 * @param int[]         $categories Term IDs.
		 * @param GLBBWC_Bundle $bundle     Bundle instance.
		 */
		return (array) apply_filters( 'glbbwc_bundle_shop_categories', $categories, $this );
	}

	/**
	 * Attachment IDs making up the bundle's product gallery.
	 *
	 * @since 1.2.0
	 *
	 * @return int[]
	 */
	public function get_gallery_image_ids() {
		$ids = get_post_meta( $this->id, self::META_GALLERY_IDS, true );

		if ( ! is_array( $ids ) ) {
			$ids = array();
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Whether the bundle should be listed in the shop catalog.
	 *
	 * Bundles saved before 1.2.0 have no stored value and stay hidden, matching
	 * how they behaved on the version the store installed.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function is_catalog_visible() {
		return 'yes' === get_post_meta( $this->id, self::META_CATALOG_VISIBLE, true );
	}

	/**
	 * Optional manual ceiling on how many bundles may be sold.
	 *
	 * @since 1.2.0
	 *
	 * @return int|null Ceiling, or null when the store has not set one.
	 */
	public function get_stock_limit() {
		$limit = get_post_meta( $this->id, self::META_STOCK_LIMIT, true );

		if ( '' === $limit || null === $limit ) {
			return null;
		}

		return max( 0, (int) $limit );
	}

	/**
	 * How many products the customer must pick.
	 *
	 * @return int
	 */
	public function get_item_count() {
		return max( 0, (int) get_post_meta( $this->id, self::META_ITEM_COUNT, true ) );
	}

	/**
	 * Fewest picks the whole bundle requires (sum of slot minimums).
	 *
	 * @since 1.3.0
	 *
	 * @return int
	 */
	public function get_min_total() {
		return (int) array_sum( wp_list_pluck( $this->get_slots(), 'min' ) );
	}

	/**
	 * Most picks the whole bundle allows (sum of slot maximums).
	 *
	 * @since 1.3.0
	 *
	 * @return int
	 */
	public function get_max_total() {
		return (int) array_sum( wp_list_pluck( $this->get_slots(), 'max' ) );
	}

	/**
	 * Coerce one stored slot row into the canonical shape.
	 *
	 * Rows written before 1.3.0 have only `count`, which becomes an exact
	 * requirement (min = max = count) with no repeats — the old behaviour.
	 *
	 * @since 1.3.0
	 *
	 * @param array  $slot       Raw slot row.
	 * @param string $default_id ID to use when the row carries none.
	 *
	 * @return array|null Null when the row is unusable.
	 */
	public static function normalise_slot( array $slot, $default_id ) {
		$categories = isset( $slot['categories'] ) ? (array) $slot['categories'] : array();
		$categories = array_values( array_unique( array_filter( array_map( 'absint', $categories ) ) ) );
		$count      = isset( $slot['count'] ) ? (int) $slot['count'] : 0;
		$has_range  = isset( $slot['min'] ) || isset( $slot['max'] );
		$max        = $has_range && isset( $slot['max'] ) ? (int) $slot['max'] : $count;
		$min        = $has_range && isset( $slot['min'] ) ? (int) $slot['min'] : $max;

		if ( ! $categories || $max < 1 ) {
			return null;
		}

		$max = min( self::MAX_SLOT_PICKS, $max );
		$min = min( $max, max( 0, $min ) );

		return array(
			'id'         => isset( $slot['id'] ) && '' !== $slot['id'] ? sanitize_key( $slot['id'] ) : $default_id,
			'categories' => $categories,
			'min'        => $min,
			'max'        => $max,
			'repeat'     => ! empty( $slot['repeat'] ),
			// Kept for code written against 1.1–1.2, which read an exact count.
			'count'      => $max,
		);
	}

	/**
	 * The bundle's category slots.
	 *
	 * Always returns at least one slot for a configured bundle. Bundles saved
	 * before 1.1.0 have no slot meta, so their categories and item count are
	 * folded into a single slot — which is why a legacy bundle spanning several
	 * categories still lets the customer pick freely across all of them.
	 *
	 * @since 1.1.0
	 * @since 1.3.0 Slots carry `min`, `max` and `repeat`; `count` equals `max`.
	 *
	 * @return array[] List of `array( 'id', 'categories', 'min', 'max', 'repeat', 'count', 'label' )`.
	 */
	public function get_slots() {
		$raw   = get_post_meta( $this->id, self::META_SLOTS, true );
		$slots = array();

		if ( is_array( $raw ) ) {
			$index = 0;

			foreach ( $raw as $slot ) {
				$slot = is_array( $slot ) ? self::normalise_slot( $slot, 'slot-' . $index ) : null;

				if ( ! $slot ) {
					continue;
				}

				$slot['label'] = $this->build_slot_label( $slot['categories'] );
				$slots[]       = $slot;

				++$index;
			}
		}

		if ( ! $slots ) {
			$slot = self::normalise_slot(
				array(
					'categories' => $this->get_category_ids(),
					'count'      => $this->get_item_count(),
				),
				'slot-0'
			);

			if ( $slot ) {
				$slot['label'] = $this->build_slot_label( $slot['categories'] );
				$slots[]       = $slot;
			}
		}

		/**
		 * Filter the bundle's category slots.
		 *
		 * @since 1.1.0
		 *
		 * @param array[]    $slots  Normalised slots.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		return (array) apply_filters( 'glbbwc_bundle_slots', $slots, $this );
	}

	/**
	 * A single slot by ID.
	 *
	 * @since 1.1.0
	 *
	 * @param string $slot_id Slot ID.
	 *
	 * @return array|null
	 */
	public function get_slot( $slot_id ) {
		foreach ( $this->get_slots() as $slot ) {
			if ( $slot['id'] === $slot_id ) {
				return $slot;
			}
		}

		return null;
	}

	/**
	 * Whether the bundle splits its picks across more than one slot.
	 *
	 * Single-slot bundles render and validate exactly as they did in 1.0.
	 *
	 * @since 1.1.0
	 *
	 * @return bool
	 */
	public function has_multiple_slots() {
		return count( $this->get_slots() ) > 1;
	}

	/**
	 * Human-readable name for a slot, built from its categories.
	 *
	 * @since 1.1.0
	 *
	 * @param int[] $categories Term IDs.
	 *
	 * @return string
	 */
	protected function build_slot_label( array $categories ) {
		$names = array();

		foreach ( $categories as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );

			if ( $term instanceof WP_Term ) {
				$names[] = $term->name;
			}
		}

		return $names ? implode( ' + ', $names ) : __( 'Products', 'growthlab-bundle-builder-for-woocommerce' );
	}

	/**
	 * Flat bundle price.
	 *
	 * @return float
	 */
	public function get_price() {
		$price = (float) get_post_meta( $this->id, self::META_PRICE, true );

		/**
		 * Filter the flat price charged for a bundle.
		 *
		 * Runs both when pricing the cart line and when rendering the picker, so
		 * dynamic pricing extensions stay consistent between the two.
		 *
		 * @since 1.0.0
		 *
		 * @param float      $price  Flat bundle price.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		return (float) apply_filters( 'glbbwc_bundle_price', $price, $this );
	}

	/**
	 * Whether the bundle is switched on.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === get_post_meta( $this->id, self::META_ACTIVE, true );
	}

	/**
	 * Whether the bundle post is actually published.
	 *
	 * `get_post()` resolves drafts, pending posts and trashed posts alike, so a
	 * GLBBWC_Bundle object existing says nothing about whether the store has
	 * published it. Without this check a draft bundle stays purchasable through
	 * the AJAX endpoint by anyone who knows its ID, and a trashed one lingers in
	 * carts that already hold it.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function is_published() {
		return 'publish' === get_post_status( $this->id );
	}

	/**
	 * Every pricing mode, keyed by mode, with its admin label.
	 *
	 * @since 1.3.0
	 *
	 * @return array<string,string>
	 */
	public static function get_pricing_modes() {
		return array(
			self::PRICING_FIXED     => __( 'Fixed bundle price', 'growthlab-bundle-builder-for-woocommerce' ),
			self::PRICING_SUM       => __( 'Sum of picked items', 'growthlab-bundle-builder-for-woocommerce' ),
			self::PRICING_PERCENT   => __( 'Percentage off the picked items', 'growthlab-bundle-builder-for-woocommerce' ),
			self::PRICING_FIXED_OFF => __( 'Fixed amount off the picked items', 'growthlab-bundle-builder-for-woocommerce' ),
		);
	}

	/**
	 * How this bundle is priced.
	 *
	 * @since 1.3.0
	 *
	 * @return string One of the PRICING_* constants.
	 */
	public function get_pricing_mode() {
		$mode = (string) get_post_meta( $this->id, self::META_PRICING_MODE, true );

		if ( ! array_key_exists( $mode, self::get_pricing_modes() ) ) {
			$mode = self::PRICING_FIXED;
		}

		/**
		 * Filter a bundle's pricing mode.
		 *
		 * @since 1.3.0
		 *
		 * @param string        $mode   Pricing mode.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		$mode = (string) apply_filters( 'glbbwc_bundle_pricing_mode', $mode, $this );

		return array_key_exists( $mode, self::get_pricing_modes() ) ? $mode : self::PRICING_FIXED;
	}

	/**
	 * Discount used by the percentage and amount-off modes.
	 *
	 * @since 1.3.0
	 *
	 * @return float Percentage (0–100) or amount (≥ 0), depending on the mode.
	 */
	public function get_discount_value() {
		$value = max( 0.0, (float) get_post_meta( $this->id, self::META_DISCOUNT, true ) );

		if ( self::PRICING_PERCENT === $this->get_pricing_mode() ) {
			$value = min( 100.0, $value );
		}

		return $value;
	}

	/**
	 * Whether the price depends on what the shopper picks.
	 *
	 * @since 1.3.0
	 *
	 * @return bool
	 */
	public function has_dynamic_price() {
		return self::PRICING_FIXED !== $this->get_pricing_mode();
	}

	/**
	 * Apply the bundle's pricing mode to the sum of the picked items.
	 *
	 * This is step 2 of the order of operations documented in DEV-NOTES.md: the
	 * component sum comes in, the bundle price goes out, and BOGO rules never
	 * touch bundle lines afterwards.
	 *
	 * @since 1.3.0
	 *
	 * @param float $component_sum Sum of the picked items' prices.
	 *
	 * @return float Bundle price, rounded to the store's decimals.
	 */
	public function calculate_price( $component_sum ) {
		$sum = max( 0.0, (float) $component_sum );

		switch ( $this->get_pricing_mode() ) {
			case self::PRICING_SUM:
				$price = $sum;
				break;

			case self::PRICING_PERCENT:
				$price = $sum * ( 1 - $this->get_discount_value() / 100 );
				break;

			case self::PRICING_FIXED_OFF:
				$price = max( 0.0, $sum - $this->get_discount_value() );
				break;

			default:
				$price = $this->get_price();
		}

		$price = round( max( 0.0, (float) $price ), wc_get_price_decimals() );

		/**
		 * Filter the bundle price worked out for a selection.
		 *
		 * @since 1.3.0
		 *
		 * @param float         $price         Bundle price.
		 * @param float         $component_sum Sum of the picked items' prices.
		 * @param GLBBWC_Bundle $bundle        Bundle instance.
		 */
		return (float) apply_filters( 'glbbwc_bundle_calculated_price', $price, $sum, $this );
	}

	/**
	 * Sum of the picked items' own prices.
	 *
	 * Uses each unit's active price (sale prices included), in the same tax
	 * basis the store enters prices in, so it is directly comparable with the
	 * price WooCommerce charges for that unit on its own.
	 *
	 * @since 1.3.0
	 *
	 * @param array[] $items Normalised selection items.
	 *
	 * @return float
	 */
	public function get_component_sum( array $items ) {
		$sum = 0.0;

		foreach ( $items as $item ) {
			$unit = wc_get_product( GLBBWC_Selection::unit_id( $item ) );

			if ( $unit instanceof WC_Product ) {
				$sum += (float) $unit->get_price() * (int) $item['qty'];
			}
		}

		return round( $sum, wc_get_price_decimals() );
	}

	/**
	 * Lowest price the bundle can currently be bought for.
	 *
	 * Used for the catalog listing and the "From" price of dynamic modes:
	 * the cheapest units filling every slot minimum (or the single cheapest unit
	 * when every slot is optional), run through the pricing mode.
	 *
	 * @since 1.3.0
	 *
	 * @return float
	 */
	public function get_from_price() {
		if ( ! $this->has_dynamic_price() ) {
			return $this->get_price();
		}

		$total    = 0.0;
		$cheapest = null;

		foreach ( $this->get_slots() as $slot ) {
			$prices = array();

			foreach ( $this->get_eligible_products( $slot['id'] ) as $product ) {
				$price = $product->is_type( 'variable' ) ? $product->get_variation_price( 'min' ) : $product->get_price();

				if ( '' !== $price && null !== $price ) {
					$prices[] = (float) $price;
				}
			}

			if ( ! $prices ) {
				continue;
			}

			sort( $prices, SORT_NUMERIC );

			$cheapest = null === $cheapest ? $prices[0] : min( $cheapest, $prices[0] );

			if ( $slot['min'] < 1 ) {
				continue;
			}

			$total += $slot['repeat']
				? $prices[0] * $slot['min']
				: array_sum( array_slice( $prices, 0, $slot['min'] ) );
		}

		if ( 0 === $this->get_min_total() && null !== $cheapest ) {
			$total = $cheapest;
		}

		return $this->calculate_price( $total );
	}

	/**
	 * Formatted price for the bundle page and catalog.
	 *
	 * @since 1.3.0
	 *
	 * @return string HTML.
	 */
	public function get_price_html() {
		$price = wc_price( $this->get_from_price() );

		if ( ! $this->has_dynamic_price() ) {
			return $price;
		}

		/* translators: %s: lowest possible bundle price. */
		return sprintf( __( 'From %s', 'growthlab-bundle-builder-for-woocommerce' ), $price );
	}

	/**
	 * Whether the bundle has everything it needs to be rendered and purchased.
	 *
	 * @since 1.3.0 Reads the slots rather than the legacy item count, so a bundle
	 *              made only of optional slots still counts as configured.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return $this->exists() && $this->get_slots() && $this->get_max_total() > 0 && $this->get_price() >= 0;
	}

	/**
	 * ID of the hidden WooCommerce product representing this bundle.
	 *
	 * @return int
	 */
	public function get_product_id() {
		return (int) get_post_meta( $this->id, self::META_PRODUCT_ID, true );
	}

	/**
	 * The hidden WooCommerce product representing this bundle.
	 *
	 * @return WC_Product|null
	 */
	public function get_product() {
		$product_id = $this->get_product_id();

		if ( ! $product_id ) {
			return null;
		}

		$product = wc_get_product( $product_id );

		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * Human-readable "Pick any N" label.
	 *
	 * @return string
	 */
	public function get_summary() {
		$slots = $this->get_slots();
		$mode  = $this->get_pricing_mode();
		$price = self::plain_price( $this->get_price() );

		// The exact 1.0–1.2 sentence for the case those versions supported, so
		// existing translations keep applying.
		if ( 1 === count( $slots ) && self::PRICING_FIXED === $mode && $slots[0]['min'] === $slots[0]['max'] ) {
			return sprintf(
				/* translators: 1: number of items to pick, 2: formatted bundle price. */
				__( 'Pick any %1$d for %2$s', 'growthlab-bundle-builder-for-woocommerce' ),
				$slots[0]['max'],
				$price
			);
		}

		$parts = array();

		foreach ( $slots as $slot ) {
			$parts[] = count( $slots ) > 1 ? self::describe_slot_rule( $slot ) : self::describe_single_slot_rule( $slot );
		}

		$rules = implode( ', ', $parts );

		switch ( $mode ) {
			case self::PRICING_SUM:
				/* translators: %s: pick rules such as "2 from Tops, 1 from Bottoms". */
				return sprintf( __( 'Pick %s', 'growthlab-bundle-builder-for-woocommerce' ), $rules );

			case self::PRICING_PERCENT:
			case self::PRICING_FIXED_OFF:
				$saving = self::PRICING_PERCENT === $mode
					? wc_format_localized_decimal( (string) (float) $this->get_discount_value() ) . '%'
					: self::plain_price( $this->get_discount_value() );

				return sprintf(
					/* translators: 1: pick rules such as "2 from Tops, 1 from Bottoms", 2: saving such as "10%" or "₹100". */
					__( 'Pick %1$s and save %2$s', 'growthlab-bundle-builder-for-woocommerce' ),
					$rules,
					$saving
				);

			default:
				return sprintf(
					/* translators: 1: per-slot breakdown such as "2 from Tops, 1 from Bottoms", 2: formatted bundle price. */
					__( 'Pick %1$s for %2$s', 'growthlab-bundle-builder-for-woocommerce' ),
					$rules,
					$price
				);
		}
	}

	/**
	 * A price as plain text, ready to be escaped once by the caller.
	 *
	 * @since 1.3.0
	 *
	 * @param float $amount Amount.
	 *
	 * @return string
	 */
	public static function plain_price( $amount ) {
		// wc_price() returns markup with HTML-encoded currency symbols; decode so
		// the caller can escape the finished string exactly once.
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * Pick rule for one slot of a multi-slot bundle, e.g. "1–2 from Tops".
	 *
	 * @since 1.3.0
	 *
	 * @param array $slot Slot.
	 *
	 * @return string
	 */
	public static function describe_slot_rule( array $slot ) {
		if ( $slot['min'] === $slot['max'] ) {
			/* translators: 1: number of items, 2: category name. */
			return sprintf( __( '%1$d from %2$s', 'growthlab-bundle-builder-for-woocommerce' ), $slot['max'], $slot['label'] );
		}

		if ( 0 === $slot['min'] ) {
			/* translators: 1: maximum number of items, 2: category name. */
			return sprintf( __( 'up to %1$d from %2$s', 'growthlab-bundle-builder-for-woocommerce' ), $slot['max'], $slot['label'] );
		}

		/* translators: 1: minimum number of items, 2: maximum number of items, 3: category name. */
		return sprintf( __( '%1$d–%2$d from %3$s', 'growthlab-bundle-builder-for-woocommerce' ), $slot['min'], $slot['max'], $slot['label'] );
	}

	/**
	 * Pick rule for a single-slot bundle, e.g. "any 3" or "2–4 items".
	 *
	 * @since 1.3.0
	 *
	 * @param array $slot Slot.
	 *
	 * @return string
	 */
	public static function describe_single_slot_rule( array $slot ) {
		if ( $slot['min'] === $slot['max'] ) {
			/* translators: %d: number of items. */
			return sprintf( __( 'any %d', 'growthlab-bundle-builder-for-woocommerce' ), $slot['max'] );
		}

		if ( 0 === $slot['min'] ) {
			/* translators: %d: maximum number of items. */
			return sprintf( __( 'up to %d items', 'growthlab-bundle-builder-for-woocommerce' ), $slot['max'] );
		}

		/* translators: 1: minimum number of items, 2: maximum number of items. */
		return sprintf( __( '%1$d–%2$d items', 'growthlab-bundle-builder-for-woocommerce' ), $slot['min'], $slot['max'] );
	}

	/**
	 * Product types a customer may pick.
	 *
	 * @since 1.3.0
	 *
	 * @param GLBBWC_Bundle|null $bundle Bundle being queried, if any.
	 *
	 * @return string[] Product type slugs.
	 */
	public static function get_supported_product_types( $bundle = null ) {
		/**
		 * Filter the product types a bundle may draw on.
		 *
		 * Only types the picker knows how to render are safe to add here.
		 *
		 * @since 1.3.0
		 *
		 * @param string[]           $types  Product type slugs.
		 * @param GLBBWC_Bundle|null $bundle Bundle instance.
		 */
		return array_values( array_intersect( (array) apply_filters( 'glbbwc_bundle_product_types', array( 'simple', 'variable' ), $bundle ), array( 'simple', 'variable' ) ) );
	}

	/**
	 * IDs of products a customer may choose from.
	 *
	 * Simple and variable, purchasable, published, in-stock products in the
	 * bundle's source categories (child categories included). A variable
	 * product is in stock when at least one of its variations is.
	 *
	 * @since 1.1.0 Accepts an optional slot ID to narrow the result to one slot.
	 * @since 1.3.0 Includes variable products.
	 *
	 * @param string|null $slot_id Slot to scope to, or null for every category
	 *                             the bundle draws from.
	 *
	 * @return int[]
	 */
	public function get_eligible_product_ids( $slot_id = null ) {
		$slot = null;

		if ( null !== $slot_id ) {
			$slot = $this->get_slot( $slot_id );

			if ( ! $slot ) {
				return array();
			}

			$categories = $slot['categories'];
		} else {
			$categories = $this->get_category_ids();
		}

		if ( ! $categories ) {
			return array();
		}

		/**
		 * Filter the maximum number of eligible products loaded for a bundle.
		 *
		 * Keeps the picker page from unbounded growth on large catalogs.
		 *
		 * @since 1.0.0
		 *
		 * @param int        $limit  Maximum products to load.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		$limit = (int) apply_filters( 'glbbwc_bundle_max_eligible_products', 200, $this );

		$args = array(
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'posts_per_page'      => $limit,
			'fields'              => 'ids',
			'orderby'             => 'title',
			'order'               => 'ASC',
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,

			/*
			 * Bundles are backed by simple products, so a bundle listed in one of
			 * its own source categories would otherwise show up inside its own
			 * picker — and nest, once picked. Excluding anything carrying the
			 * back-reference meta keeps bundles out of every bundle.
			 */
			'meta_query'          => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => self::PRODUCT_META_BUNDLE_ID,
					'compare' => 'NOT EXISTS',
				),
			),
			'tax_query'           => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				'relation' => 'AND',
				array(
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => $categories,
					'include_children' => true,
				),
				array(
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => self::get_supported_product_types( $this ),
				),
				array(
					'taxonomy' => 'product_visibility',
					'field'    => 'name',
					'terms'    => array( 'outofstock' ),
					'operator' => 'NOT IN',
				),
			),
		);

		/**
		 * Filter the WP_Query arguments used to find eligible products.
		 *
		 * @since 1.0.0
		 *
		 * @param array      $args   Query arguments.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 * @param array|null $slot   Slot being queried, or null for all categories.
		 */
		$args = apply_filters( 'glbbwc_bundle_eligible_products_query_args', $args, $this, $slot );

		$query = new WP_Query( $args );
		$ids   = array_map( 'absint', (array) $query->posts );

		// Belt and braces: the visibility term can drift out of sync with real stock state.
		$ids = array_values(
			array_filter(
				$ids,
				static function ( $product_id ) {
					// The meta_query above already drops bundle products; this
					// second check also covers IDs added by the query filter.
					if ( get_post_meta( $product_id, self::PRODUCT_META_BUNDLE_ID, true ) ) {
						return false;
					}

					$product = wc_get_product( $product_id );

					return $product instanceof WC_Product && $product->is_purchasable() && $product->is_in_stock();
				}
			)
		);

		/**
		 * Filter the products a customer may pick for a bundle.
		 *
		 * The returned IDs are authoritative: they drive both the rendered grid
		 * and server-side add-to-cart validation, so anything removed here
		 * becomes unpurchasable, not merely hidden.
		 *
		 * @since 1.0.0
		 *
		 * @param int[]      $ids    Eligible product IDs.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 * @param array|null $slot   Slot being queried, or null for all categories.
		 */
		$ids = apply_filters( 'glbbwc_bundle_eligible_products', $ids, $this, $slot );

		return array_values( array_unique( array_map( 'absint', (array) $ids ) ) );
	}

	/**
	 * Eligible products as WC_Product objects.
	 *
	 * @since 1.1.0 Accepts an optional slot ID.
	 *
	 * @param string|null $slot_id Slot to scope to, or null for every category.
	 *
	 * @return WC_Product[]
	 */
	public function get_eligible_products( $slot_id = null ) {
		$products = array();

		foreach ( $this->get_eligible_product_ids( $slot_id ) as $product_id ) {
			$product = wc_get_product( $product_id );

			if ( $product instanceof WC_Product ) {
				$products[] = $product;
			}
		}

		return $products;
	}

	/**
	 * How many complete bundles the current component stock supports.
	 *
	 * The store never types this number in — it is derived, which is the whole
	 * point: a "pick 2 from Tops" bundle backed by three shirts can be sold
	 * three times at most, and a hand-maintained figure drifts out of step the
	 * moment one of those shirts sells.
	 *
	 * @since 1.2.0
	 *
	 * @return int|null Number of bundles, or null when supply is effectively
	 *                  unlimited (no component manages stock).
	 */
	public function get_buildable_quantity() {
		if ( false !== $this->buildable ) {
			return $this->buildable;
		}

		$slots     = $this->get_slots();
		$buildable = null;

		if ( ! $slots ) {
			$buildable = 0;
		}

		foreach ( $slots as $slot ) {
			$available = $this->get_slot_buildable_quantity( $slot );

			// One empty slot makes the whole bundle unbuildable, so stop early.
			if ( 0 === $available ) {
				$buildable = 0;
				break;
			}

			if ( null === $available ) {
				continue;
			}

			$buildable = null === $buildable ? $available : min( $buildable, $available );
		}

		$limit = $this->get_stock_limit();

		if ( null !== $limit ) {
			$buildable = null === $buildable ? $limit : min( $buildable, $limit );
		}

		/**
		 * Filter how many complete bundles the current stock supports.
		 *
		 * @since 1.2.0
		 *
		 * @param int|null      $buildable Bundles available, or null for unlimited.
		 * @param GLBBWC_Bundle $bundle    Bundle instance.
		 */
		$buildable = apply_filters( 'glbbwc_bundle_buildable_quantity', $buildable, $this );

		$this->buildable = null === $buildable ? null : max( 0, (int) $buildable );

		return $this->buildable;
	}

	/**
	 * How many bundles one slot's stock can fill.
	 *
	 * A slot asking for `N` items draws `N` *different* products per bundle, so
	 * a product with 40 in stock still only contributes one unit to each bundle
	 * built. `K` bundles are therefore fillable exactly when
	 * `sum( min( stock, K ) ) >= K * N` across the slot's products — monotonic
	 * in `K`, so the largest workable `K` is found by binary search.
	 *
	 * Since 1.3.0 the requirement is the slot's *minimum* (an optional slot never
	 * limits the bundle), a variable product's supply is the pooled stock of its
	 * variations, and a slot that allows repeats lets one product supply up to
	 * `needed` units per bundle instead of one. With repeats off and min = max
	 * this reduces exactly to the 1.2 calculation.
	 *
	 * @since 1.2.0
	 *
	 * @param array $slot Slot definition.
	 *
	 * @return int|null Bundles this slot supports, or null when unlimited.
	 */
	protected function get_slot_buildable_quantity( array $slot ) {
		$needed = (int) $slot['min'];

		if ( $needed < 1 ) {
			return null;
		}

		$cap       = ! empty( $slot['repeat'] ) ? $needed : 1;
		$unlimited = 0;
		$stocks    = array();

		foreach ( $this->get_eligible_products( $slot['id'] ) as $product ) {
			$supply = self::get_product_supply( $product );

			if ( null === $supply ) {
				++$unlimited;
				continue;
			}

			if ( $supply > 0 ) {
				$stocks[] = $supply;
			}
		}

		// Enough bottomless products to fill the slot outright.
		if ( $unlimited * $cap >= $needed ) {
			return null;
		}

		if ( ! $stocks ) {
			return 0;
		}

		/*
		 * Each bundle needs `needed - unlimited * cap` units from the finite
		 * pool, so total finite stock divided by that shortfall bounds the
		 * search from above.
		 */
		$high = (int) floor( array_sum( $stocks ) / ( $needed - $unlimited * $cap ) );
		$low  = 0;

		while ( $low < $high ) {
			$mid = (int) ceil( ( $low + $high + 1 ) / 2 );

			if ( $this->slot_supports_quantity( $stocks, $unlimited, $needed, $mid, $cap ) ) {
				$low = $mid;
			} else {
				$high = $mid - 1;
			}
		}

		return $low;
	}

	/**
	 * Units of a product available for bundles.
	 *
	 * For a variable product this pools its purchasable, in-stock variations;
	 * variations whose stock is managed by the parent share one pool, counted
	 * once. Unmanaged stock or backorders anywhere make the product bottomless.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Simple or variable product.
	 *
	 * @return int|null Units available, or null when unlimited.
	 */
	public static function get_product_supply( WC_Product $product ) {
		$units = $product->is_type( 'variable' ) ? array() : array( $product );

		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$variation = wc_get_product( $child_id );

				if ( $variation instanceof WC_Product_Variation && 'publish' === $variation->get_status() && $variation->is_purchasable() && $variation->is_in_stock() ) {
					$units[] = $variation;
				}
			}
		}

		$pools = array();

		foreach ( $units as $unit ) {
			// Backorders make a managed product effectively bottomless too.
			if ( ! $unit->managing_stock() || $unit->backorders_allowed() ) {
				return null;
			}

			$pools[ $unit->get_stock_managed_by_id() ] = max( 0, (int) $unit->get_stock_quantity() );
		}

		return (int) array_sum( $pools );
	}

	/**
	 * Whether a slot's stock can fill a given number of bundles.
	 *
	 * @since 1.2.0
	 * @since 1.3.0 Added `$cap`, the most units one product may give a bundle.
	 *
	 * @param int[] $stocks    Stock quantity of each finite-stock product.
	 * @param int   $unlimited How many products carry unlimited stock.
	 * @param int   $needed    Items the slot asks for per bundle.
	 * @param int   $quantity  Bundles to test for.
	 * @param int   $cap       Units one product may contribute per bundle.
	 *
	 * @return bool
	 */
	protected function slot_supports_quantity( array $stocks, $unlimited, $needed, $quantity, $cap = 1 ) {
		if ( $quantity < 1 ) {
			return true;
		}

		// Each unlimited product can supply `cap` units to every bundle.
		$supply = $unlimited * $cap * $quantity;

		foreach ( $stocks as $stock ) {
			$supply += min( $stock, $cap * $quantity );

			// Short-circuit once the requirement is met on large catalogs.
			if ( $supply >= $quantity * $needed ) {
				return true;
			}
		}

		return $supply >= $quantity * $needed;
	}

	/**
	 * Whether the bundle can currently be built at all.
	 *
	 * @since 1.2.0
	 *
	 * @return bool
	 */
	public function is_in_stock() {
		$buildable = $this->get_buildable_quantity();

		return null === $buildable || $buildable > 0;
	}

	/**
	 * Forget the memoised buildable quantity.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function flush_stock_cache() {
		$this->buildable = false;
	}

	/**
	 * Re-derive the linked product's stock status from component stock.
	 *
	 * Only writes when the status actually flips, so the common case — a
	 * component selling one unit out of many — costs a read and nothing more.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public function refresh_stock_status() {
		$product = $this->get_product();

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$this->flush_stock_cache();

		$status         = $this->is_in_stock() ? 'instock' : 'outofstock';
		$status_changed = $product->get_stock_status() !== $status;
		$price_changed  = false;

		// A dynamic bundle's "From" price moves when its cheapest component
		// sells out, so it is refreshed on the same trigger as the status.
		if ( $this->has_dynamic_price() ) {
			$from = wc_format_decimal( $this->get_from_price(), wc_get_price_decimals() );

			if ( (string) $product->get_regular_price() !== (string) $from ) {
				$product->set_regular_price( $from );
				$product->set_price( $from );
				$price_changed = true;
			}
		}

		if ( ! $status_changed && ! $price_changed ) {
			return;
		}

		$product->set_stock_status( $status );
		$product->save();

		if ( ! $status_changed ) {
			return;
		}

		/**
		 * Fires when a bundle's derived stock status changes.
		 *
		 * @since 1.2.0
		 *
		 * @param string        $status New stock status.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		do_action( 'glbbwc_bundle_stock_status_changed', $status, $this );
	}

	/**
	 * IDs of every published bundle that can draw on a given product.
	 *
	 * A bundle listing a parent category also draws on its children, so the
	 * product's category ancestors are matched too.
	 *
	 * @since 1.2.0
	 *
	 * @param int $product_id Product whose stock changed.
	 *
	 * @return int[] Bundle post IDs.
	 */
	public static function get_bundle_ids_using_product( $product_id ) {
		$product_id = absint( $product_id );

		// Variations carry no categories of their own; their parent does.
		if ( $product_id && 'product_variation' === get_post_type( $product_id ) ) {
			$product_id = (int) wp_get_post_parent_id( $product_id );
		}

		// A bundle's own product is never a component of anything.
		if ( ! $product_id || get_post_meta( $product_id, self::PRODUCT_META_BUNDLE_ID, true ) ) {
			return array();
		}

		$terms = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );

		if ( is_wp_error( $terms ) || ! $terms ) {
			return array();
		}

		$categories = array_map( 'absint', $terms );

		foreach ( $terms as $term_id ) {
			$categories = array_merge( $categories, array_map( 'absint', get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ) );
		}

		$categories = array_unique( $categories );

		/**
		 * Filter how many bundles are examined when a product's stock changes.
		 *
		 * @since 1.2.0
		 *
		 * @param int $limit Maximum bundles to load.
		 */
		$limit = (int) apply_filters( 'glbbwc_stock_refresh_bundle_limit', 500 );

		$bundle_ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => 'publish',
				'posts_per_page'   => $limit,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);

		$matched = array();

		foreach ( array_map( 'absint', (array) $bundle_ids ) as $bundle_id ) {
			$sources = get_post_meta( $bundle_id, self::META_CATEGORIES, true );

			if ( ! is_array( $sources ) ) {
				continue;
			}

			if ( array_intersect( $categories, array_map( 'absint', $sources ) ) ) {
				$matched[] = $bundle_id;
			}
		}

		return $matched;
	}

	/**
	 * Validate a customer selection before it may enter the cart.
	 *
	 * Never trusts the browser: re-checks count, category membership, and stock.
	 *
	 * Kept for callers written against 1.0–1.2, which hold a flat list of
	 * product IDs. The selection is converted to items and checked by
	 * validate_items(), which applies every 1.3.0 rule as well.
	 *
	 * @since 1.1.0 Accepts an optional slot map so multi-slot bundles are checked
	 *              slot by slot. Omit it and the map is derived from the IDs,
	 *              which keeps 1.0 callers and pre-1.1 cart items working.
	 * @since 1.3.0 Delegates to validate_items().
	 *
	 * @param int[]      $product_ids Selected product IDs.
	 * @param int        $quantity    How many copies of the bundle.
	 * @param array|null $slot_map    Optional `slot_id => int[]` selection map.
	 *
	 * @return true|WP_Error True when the selection is purchasable.
	 */
	public function validate_selection( array $product_ids, $quantity = 1, $slot_map = null ) {
		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		$slot_map    = null === $slot_map ? $this->derive_slot_map( $product_ids ) : $this->normalise_slot_map( $slot_map );

		return $this->validate_items( GLBBWC_Selection::items_from_ids( $product_ids, null === $slot_map ? array() : $slot_map ), $quantity );
	}

	/**
	 * Validate a selection of items before it may enter (or stay in) the cart.
	 *
	 * The single authority on what may be bought: every add to cart, every cart
	 * and checkout load, every bundle edit and every "order again" runs through
	 * here. Nothing the browser sends — slot, variation, attributes, quantity —
	 * is taken on trust.
	 *
	 * @since 1.3.0
	 *
	 * @param array[] $items    Selection items (normalised here).
	 * @param int     $quantity How many copies of the bundle.
	 *
	 * @return true|WP_Error True when the selection is purchasable.
	 */
	public function validate_items( array $items, $quantity = 1 ) {
		$quantity = max( 1, (int) $quantity );
		$items    = GLBBWC_Selection::normalise_items( $items );
		$error    = new WP_Error();

		if ( ! $this->is_configured() ) {
			$error->add( 'glbbwc_not_configured', __( 'This bundle is not fully configured yet.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		if ( ! $this->is_active() || ! $this->is_published() ) {
			$error->add( 'glbbwc_inactive', __( 'This bundle is not currently available.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		/*
		 * Derived availability is checked ahead of the per-product stock loop
		 * below. That loop catches "this shirt has only 2 left"; this catches
		 * "three shirts between them cannot fill a pick-2 bundle four times",
		 * which no single product's stock reveals.
		 */
		$buildable = $this->get_buildable_quantity();

		if ( null !== $buildable && $buildable < $quantity ) {
			$error->add(
				'glbbwc_not_buildable',
				0 === $buildable
					? __( 'This bundle is out of stock — there are not enough products left to build it.', 'growthlab-bundle-builder-for-woocommerce' )
					: sprintf(
						/* translators: %d: number of bundles that can still be built. */
						_n(
							'Only %d of this bundle can be built from the products left in stock.',
							'Only %d of these bundles can be built from the products left in stock.',
							$buildable,
							'growthlab-bundle-builder-for-woocommerce'
						),
						$buildable
					)
			);
		}

		if ( ! $error->has_errors() ) {
			$this->check_items( $items, $quantity, $error );
		}

		$product_ids = GLBBWC_Selection::unit_ids( $items );
		$slot_map    = GLBBWC_Selection::slot_map( $items );

		/**
		 * Filter the validation result for a bundle selection.
		 *
		 * Add errors here to block an add-to-cart, or remove them to permit one.
		 *
		 * @since 1.0.0
		 * @since 1.1.0 Added the `$slot_map` argument.
		 *
		 * @param WP_Error      $error       Accumulated errors (may be empty).
		 * @param int[]         $product_ids Selected product (or variation) IDs.
		 * @param int           $quantity    Bundle quantity.
		 * @param GLBBWC_Bundle $bundle      Bundle instance.
		 * @param array|null    $slot_map    Selection grouped by slot ID.
		 */
		$error = apply_filters( 'glbbwc_validate_bundle_selection', $error, $product_ids, $quantity, $this, $slot_map );

		/**
		 * Filter the validation result for a bundle selection, with full items.
		 *
		 * @since 1.3.0
		 *
		 * @param WP_Error      $error    Accumulated errors (may be empty).
		 * @param array[]       $items    Normalised selection items.
		 * @param int           $quantity Bundle quantity.
		 * @param GLBBWC_Bundle $bundle   Bundle instance.
		 */
		$error = apply_filters( 'glbbwc_validate_bundle_items', $error, $items, $quantity, $this );

		return ( $error instanceof WP_Error && $error->has_errors() ) ? $error : true;
	}

	/**
	 * Apply the per-item and per-slot rules, adding to `$error`.
	 *
	 * @since 1.3.0
	 *
	 * @param array[]  $items    Normalised items.
	 * @param int      $quantity Bundle quantity.
	 * @param WP_Error $error    Error collector.
	 *
	 * @return void
	 */
	protected function check_items( array $items, $quantity, WP_Error $error ) {
		$slots    = array();
		$eligible = array();
		$counts   = array();
		$seen     = array();
		$demand   = array();

		foreach ( $this->get_slots() as $slot ) {
			$slots[ $slot['id'] ]  = $slot;
			$counts[ $slot['id'] ] = 0;
		}

		foreach ( $items as $item ) {
			$slot    = isset( $slots[ $item['slot'] ] ) ? $slots[ $item['slot'] ] : null;
			$product = wc_get_product( $item['product_id'] );

			if ( ! $product instanceof WC_Product ) {
				$error->add( 'glbbwc_missing_product', __( 'One of the selected products no longer exists. Please refresh and try again.', 'growthlab-bundle-builder-for-woocommerce' ) );
				continue;
			}

			if ( ! $slot ) {
				$error->add(
					'glbbwc_slot_unassignable',
					__( 'Some of the selected products do not fit this bundle. Please refresh and pick again.', 'growthlab-bundle-builder-for-woocommerce' )
				);
				continue;
			}

			if ( ! isset( $eligible[ $slot['id'] ] ) ) {
				$eligible[ $slot['id'] ] = $this->get_eligible_product_ids( $slot['id'] );
			}

			if ( ! in_array( $product->get_id(), $eligible[ $slot['id'] ], true ) ) {
				$error->add(
					'glbbwc_not_eligible',
					sprintf(
						/* translators: %s: product name. */
						__( '"%s" is no longer part of this bundle. Please refresh and pick another item.', 'growthlab-bundle-builder-for-woocommerce' ),
						$product->get_name()
					)
				);
				continue;
			}

			// One product may appear once per slot unless the slot allows repeats.
			if ( ! $slot['repeat'] && ( $item['qty'] > 1 || isset( $seen[ $slot['id'] ][ $product->get_id() ] ) ) ) {
				$error->add(
					'glbbwc_no_repeat',
					sprintf(
						/* translators: 1: product name, 2: slot name. */
						__( '"%1$s" can only be picked once from %2$s.', 'growthlab-bundle-builder-for-woocommerce' ),
						$product->get_name(),
						$slot['label']
					)
				);
			}

			$seen[ $slot['id'] ][ $product->get_id() ] = true;
			$counts[ $slot['id'] ]                    += $item['qty'];

			$unit = $this->resolve_unit( $product, $item, $error );

			if ( ! $unit ) {
				continue;
			}

			if ( ! $unit->is_in_stock() ) {
				$error->add(
					'glbbwc_out_of_stock',
					sprintf(
						/* translators: %s: product name. */
						__( '"%s" just went out of stock. Please pick another item.', 'growthlab-bundle-builder-for-woocommerce' ),
						GLBBWC_Selection::label( $item, false )
					)
				);
				continue;
			}

			// Aggregate by stock owner: variations can share their parent's stock.
			$owner = $unit->get_stock_managed_by_id();

			if ( ! isset( $demand[ $owner ] ) ) {
				$demand[ $owner ] = array(
					'unit'  => $unit,
					'label' => GLBBWC_Selection::label( $item, false ),
					'qty'   => 0,
				);
			}

			$demand[ $owner ]['qty'] += $item['qty'] * $quantity;
		}

		foreach ( $slots as $slot ) {
			$picked = $counts[ $slot['id'] ];

			if ( $picked < $slot['min'] ) {
				$error->add( 'glbbwc_wrong_count', self::describe_shortfall( $slot, $picked ) );
			} elseif ( $picked > $slot['max'] ) {
				$error->add(
					'glbbwc_wrong_count',
					sprintf(
						/* translators: 1: maximum number of items, 2: slot name. */
						__( 'You can pick at most %1$d from %2$s.', 'growthlab-bundle-builder-for-woocommerce' ),
						$slot['max'],
						$slot['label']
					)
				);
			}
		}

		if ( ! $error->has_errors() && GLBBWC_Selection::count( $items ) < 1 ) {
			$error->add( 'glbbwc_empty', __( 'Please pick at least one item for this bundle.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		foreach ( $demand as $row ) {
			if ( ! $row['unit']->has_enough_stock( $row['qty'] ) ) {
				$error->add(
					'glbbwc_insufficient_stock',
					sprintf(
						/* translators: 1: product name, 2: quantity in stock. */
						__( 'There is not enough stock of "%1$s" (%2$s available) for this many bundles.', 'growthlab-bundle-builder-for-woocommerce' ),
						$row['label'],
						wc_format_stock_quantity_for_display( (float) $row['unit']->get_stock_quantity(), $row['unit'] )
					)
				);
			}
		}
	}

	/**
	 * "Pick 2 more from Tops" — what a slot still needs.
	 *
	 * @since 1.3.0
	 *
	 * @param array $slot   Slot.
	 * @param int   $picked Picks made so far.
	 *
	 * @return string
	 */
	public static function describe_shortfall( array $slot, $picked ) {
		return sprintf(
			/* translators: 1: number of items still needed, 2: slot name. */
			__( 'Pick %1$d more from %2$s.', 'growthlab-bundle-builder-for-woocommerce' ),
			max( 0, (int) $slot['min'] - (int) $picked ),
			$slot['label']
		);
	}

	/**
	 * The purchasable unit behind an item: the product, or its chosen variation.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Picked product.
	 * @param array      $item    Normalised item.
	 * @param WP_Error   $error   Error collector.
	 *
	 * @return WC_Product|null
	 */
	protected function resolve_unit( WC_Product $product, array $item, WP_Error $error ) {
		if ( ! $product->is_type( 'variable' ) ) {
			if ( $item['variation_id'] || ! $product->is_purchasable() ) {
				$error->add(
					'glbbwc_not_purchasable',
					sprintf(
						/* translators: %s: product name. */
						__( '"%s" cannot be purchased right now. Please pick another item.', 'growthlab-bundle-builder-for-woocommerce' ),
						$product->get_name()
					)
				);

				return null;
			}

			return $product;
		}

		$variation = $item['variation_id'] ? wc_get_product( $item['variation_id'] ) : null;

		if ( ! $variation instanceof WC_Product_Variation ) {
			$error->add(
				'glbbwc_missing_variation',
				sprintf(
					/* translators: %s: product name. */
					__( 'Please choose options for "%s".', 'growthlab-bundle-builder-for-woocommerce' ),
					$product->get_name()
				)
			);

			return null;
		}

		if ( $variation->get_parent_id() !== $product->get_id() || 'publish' !== $variation->get_status() || ! $variation->is_purchasable() ) {
			$error->add(
				'glbbwc_invalid_variation',
				sprintf(
					/* translators: %s: product name. */
					__( 'The option chosen for "%s" is no longer available. Please choose again.', 'growthlab-bundle-builder-for-woocommerce' ),
					$product->get_name()
				)
			);

			return null;
		}

		$attributes = GLBBWC_Selection::resolve_variation_attributes( $product, $variation, $item['attributes'] );

		if ( is_wp_error( $attributes ) ) {
			$error->add( $attributes->get_error_code(), $attributes->get_error_message() );

			return null;
		}

		return $variation;
	}

	/**
	 * Complete a validated selection: resolve every variation's attributes.
	 *
	 * "Any" attributes are filled from the shopper's choice and fixed ones
	 * from the variation, so what is stored never depends on what was posted.
	 *
	 * @since 1.3.0
	 *
	 * @param array[] $items Selection items.
	 *
	 * @return array[]
	 */
	public function prepare_items( array $items ) {
		$prepared = array();

		foreach ( GLBBWC_Selection::normalise_items( $items ) as $item ) {
			$product   = wc_get_product( $item['product_id'] );
			$variation = $item['variation_id'] ? wc_get_product( $item['variation_id'] ) : null;

			if ( $product instanceof WC_Product && $variation instanceof WC_Product_Variation ) {
				$attributes = GLBBWC_Selection::resolve_variation_attributes( $product, $variation, $item['attributes'] );

				$item['attributes'] = is_wp_error( $attributes ) ? $variation->get_variation_attributes() : $attributes;
			} else {
				$item['attributes'] = array();
			}

			$prepared[] = $item;
		}

		return GLBBWC_Selection::normalise_items( $prepared );
	}

	/**
	 * Public wrapper around slot derivation, for callers holding a flat ID list.
	 *
	 * @since 1.1.0
	 *
	 * @param int[] $product_ids Selected product IDs.
	 *
	 * @return array Map of `slot_id => int[]`; empty when nothing could be placed.
	 */
	public function get_slot_map_for( array $product_ids ) {
		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		$map         = $this->derive_slot_map( $product_ids );

		return null === $map ? array() : $map;
	}

	/**
	 * Clean a caller-supplied slot map down to known slots and integer IDs.
	 *
	 * @since 1.1.0
	 *
	 * @param array $slot_map Raw `slot_id => int[]` map.
	 *
	 * @return array
	 */
	protected function normalise_slot_map( $slot_map ) {
		$clean = array();

		foreach ( $this->get_slots() as $slot ) {
			$picked = isset( $slot_map[ $slot['id'] ] ) ? (array) $slot_map[ $slot['id'] ] : array();

			$clean[ $slot['id'] ] = array_values( array_unique( array_filter( array_map( 'absint', $picked ) ) ) );
		}

		return $clean;
	}

	/**
	 * Work out which slot each picked product belongs to.
	 *
	 * Used for 1.0-era cart items and any caller that only has a flat list of
	 * IDs. Products that fit exactly one slot are placed first, so the harder
	 * cases — a product sitting in categories owned by two different slots —
	 * are resolved against whatever capacity is left.
	 *
	 * @since 1.1.0
	 *
	 * @param int[] $product_ids Selected product IDs.
	 *
	 * @return array|null Map of `slot_id => int[]`, or null if a product fits nowhere.
	 */
	protected function derive_slot_map( array $product_ids ) {
		$slots = $this->get_slots();

		if ( ! $slots ) {
			return null;
		}

		$map = array();

		foreach ( $slots as $slot ) {
			$map[ $slot['id'] ] = array();
		}

		// Single-slot bundles are the 1.0 case: everything lands in the one slot.
		if ( 1 === count( $slots ) ) {
			$map[ $slots[0]['id'] ] = $product_ids;

			return $map;
		}

		$eligible = array();

		foreach ( $slots as $slot ) {
			$eligible[ $slot['id'] ] = $this->get_eligible_product_ids( $slot['id'] );
		}

		$options = array();

		foreach ( $product_ids as $product_id ) {
			$fits = array();

			foreach ( $slots as $slot ) {
				if ( in_array( $product_id, $eligible[ $slot['id'] ], true ) ) {
					$fits[] = $slot['id'];
				}
			}

			if ( ! $fits ) {
				return null;
			}

			$options[ $product_id ] = $fits;
		}

		// Fewest possible homes first, so forced placements happen before guesses.
		uasort(
			$options,
			static function ( $a, $b ) {
				return count( $a ) <=> count( $b );
			}
		);

		$capacity = wp_list_pluck( $slots, 'count', 'id' );

		foreach ( $options as $product_id => $fits ) {
			$placed = false;

			foreach ( $fits as $slot_id ) {
				if ( count( $map[ $slot_id ] ) < $capacity[ $slot_id ] ) {
					$map[ $slot_id ][] = $product_id;
					$placed            = true;
					break;
				}
			}

			if ( ! $placed ) {
				// Every slot it could go in is already full — let the count check report it.
				$map[ $fits[0] ][] = $product_id;
			}
		}

		return $map;
	}

	/**
	 * Create or update the WooCommerce product backing this bundle.
	 *
	 * WooCommerce carts are keyed on real products, so each bundle owns one
	 * virtual product priced at the flat bundle price. Since 1.2.0 that product
	 * also carries the bundle's shop categories, gallery and derived stock
	 * status, which is what lets a bundle appear in the shop loop, category
	 * archives and search alongside ordinary products.
	 *
	 * @return int Product ID, or 0 on failure.
	 */
	public function sync_product() {
		if ( ! $this->exists() ) {
			return 0;
		}

		$product_id = $this->get_product_id();
		$product    = $product_id ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof WC_Product_Simple ) {
			$product = new WC_Product_Simple();
		}

		// Dynamic pricing modes list at the lowest price a shopper can pay; the
		// cart line is always repriced from the actual selection.
		$price  = wc_format_decimal( $this->get_from_price(), wc_get_price_decimals() );
		$post   = $this->get_post();
		$parent = $post instanceof WP_Post ? $post : null;

		$product->set_name( $this->get_title() ? $this->get_title() : __( 'Bundle', 'growthlab-bundle-builder-for-woocommerce' ) );

		/*
		 * The linked product mirrors the bundle's own status. Publishing it
		 * unconditionally would leave a draft bundle sitting in the catalog,
		 * purchasable, before the store had finished writing it.
		 */
		$product->set_status( $this->is_published() ? 'publish' : 'draft' );
		$product->set_catalog_visibility( $this->is_catalog_visible() ? 'visible' : 'hidden' );
		$product->set_virtual( true );
		$product->set_sold_individually( false );
		$product->set_regular_price( $price );
		$product->set_price( $price );
		$product->set_image_id( (int) get_post_thumbnail_id( $this->id ) );
		$product->set_gallery_image_ids( $this->get_gallery_image_ids() );
		$product->set_category_ids( $this->get_shop_category_ids() );
		$product->update_meta_data( self::PRODUCT_META_BUNDLE_ID, $this->id );

		// The listing needs something to say in the shop loop and search results.
		$product->set_short_description( $parent ? (string) $parent->post_excerpt : '' );

		/*
		 * Stock is derived, never stored as a count: WooCommerce would decrement
		 * a managed figure on checkout while the real constraint lives in the
		 * component products, which Woo decrements itself. Recording only the
		 * status keeps the shop badge honest without a second ledger to reconcile.
		 */
		$product->set_manage_stock( false );
		$product->set_stock_status( $this->is_in_stock() ? 'instock' : 'outofstock' );

		$product_id = $product->save();

		if ( $product_id ) {
			update_post_meta( $this->id, self::META_PRODUCT_ID, (int) $product_id );
		}

		/**
		 * Fires after a bundle's hidden product has been created or updated.
		 *
		 * @since 1.0.0
		 *
		 * @param int        $product_id Hidden product ID.
		 * @param GLBBWC_Bundle $bundle     Bundle instance.
		 */
		do_action( 'glbbwc_bundle_product_synced', (int) $product_id, $this );

		return (int) $product_id;
	}

	/**
	 * Look up a bundle from its hidden product ID.
	 *
	 * @param int $product_id Hidden product ID.
	 *
	 * @return GLBBWC_Bundle|null
	 */
	public static function from_product_id( $product_id ) {
		$bundle_id = (int) get_post_meta( (int) $product_id, self::PRODUCT_META_BUNDLE_ID, true );

		return $bundle_id ? self::get( $bundle_id ) : null;
	}
}
