<?php
/**
 * Selection helpers.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalises, converts and describes bundle selections.
 *
 * Since 1.3.0 a selection is a list of *items* rather than a flat list of
 * product IDs, because a pick can now be a variation, carry chosen attributes,
 * and appear more than once:
 *
 *     array(
 *         'slot'         => 'slot-0',
 *         'product_id'   => 12,        // Parent product for variations.
 *         'variation_id' => 0,         // 0 for simple products.
 *         'attributes'   => array( 'attribute_pa_size' => 'm' ),
 *         'qty'          => 1,
 *     )
 *
 * Cart lines and orders written by 1.0–1.2 carry only `glbbwc_selected_ids`
 * (and `glbbwc_slot_map` for multi-slot bundles). Every reader goes through
 * this class, which converts those on the fly, so old carts and orders keep
 * working without a migration touching customer data.
 *
 * @since 1.3.0
 */
class GLBBWC_Selection {

	/**
	 * Highest quantity a single item may carry.
	 */
	const MAX_ITEM_QTY = 50;

	/**
	 * Clean an untrusted item list into the canonical shape.
	 *
	 * Identical items (same slot, product, variation and attributes) are merged
	 * by adding their quantities, so a "pick once" rule cannot be dodged by
	 * posting the same product twice.
	 *
	 * @param mixed $raw Raw item list.
	 *
	 * @return array[] Normalised items.
	 */
	public static function normalise_items( $raw ) {
		$items = array();

		if ( ! is_array( $raw ) ) {
			return $items;
		}

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$product_id = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;

			if ( ! $product_id ) {
				continue;
			}

			$attributes = array();

			if ( isset( $row['attributes'] ) && is_array( $row['attributes'] ) ) {
				foreach ( $row['attributes'] as $key => $value ) {
					$key = self::normalise_attribute_key( (string) $key );

					if ( '' === $key || ! is_scalar( $value ) ) {
						continue;
					}

					$attributes[ $key ] = sanitize_text_field( (string) $value );
				}

				ksort( $attributes );
			}

			$item = array(
				'slot'         => isset( $row['slot'] ) ? sanitize_key( (string) $row['slot'] ) : '',
				'product_id'   => $product_id,
				'variation_id' => isset( $row['variation_id'] ) ? absint( $row['variation_id'] ) : 0,
				'attributes'   => $attributes,
				'qty'          => isset( $row['qty'] ) ? min( self::MAX_ITEM_QTY, max( 1, (int) $row['qty'] ) ) : 1,
			);

			$signature = self::signature( $item );

			if ( isset( $items[ $signature ] ) ) {
				$items[ $signature ]['qty'] = min( self::MAX_ITEM_QTY, $items[ $signature ]['qty'] + $item['qty'] );
				continue;
			}

			$items[ $signature ] = $item;
		}

		return array_values( $items );
	}

	/**
	 * Stable identity of an item, ignoring its quantity.
	 *
	 * @param array $item Normalised item.
	 *
	 * @return string
	 */
	public static function signature( array $item ) {
		return $item['slot'] . '|' . $item['product_id'] . '|' . $item['variation_id'] . '|' . wp_json_encode( $item['attributes'] );
	}

	/**
	 * Coerce an attribute key to WooCommerce's `attribute_{slug}` form.
	 *
	 * @param string $key Raw key.
	 *
	 * @return string Empty string when unusable.
	 */
	public static function normalise_attribute_key( $key ) {
		$key = strtolower( trim( $key ) );

		if ( 0 === strpos( $key, 'attribute_' ) ) {
			$key = substr( $key, strlen( 'attribute_' ) );
		}

		$key = sanitize_title( $key );

		return '' === $key ? '' : 'attribute_' . $key;
	}

	/**
	 * Build items from a 1.0–1.2 style flat ID list and optional slot map.
	 *
	 * IDs the map could not place are kept with an empty slot, so validation
	 * reports them instead of silently dropping them.
	 *
	 * @param int[] $product_ids Picked product IDs.
	 * @param array $slot_map    `slot_id => int[]` map; may be empty.
	 *
	 * @return array[]
	 */
	public static function items_from_ids( array $product_ids, array $slot_map ) {
		$items  = array();
		$placed = array();

		foreach ( $slot_map as $slot_id => $ids ) {
			foreach ( (array) $ids as $id ) {
				$id = absint( $id );

				if ( ! $id ) {
					continue;
				}

				$items[]  = self::item_for_unit( $id, (string) $slot_id );
				$placed[] = $id;
			}
		}

		foreach ( array_diff( array_map( 'absint', $product_ids ), $placed ) as $stray ) {
			if ( $stray ) {
				$items[] = self::item_for_unit( $stray, '' );
			}
		}

		return self::normalise_items( $items );
	}

	/**
	 * Build an item for a product or variation ID.
	 *
	 * @param int    $unit_id Product or variation ID.
	 * @param string $slot_id Slot ID.
	 *
	 * @return array
	 */
	protected static function item_for_unit( $unit_id, $slot_id ) {
		$product = wc_get_product( $unit_id );

		if ( $product instanceof WC_Product_Variation ) {
			return array(
				'slot'         => $slot_id,
				'product_id'   => $product->get_parent_id(),
				'variation_id' => $product->get_id(),
				'attributes'   => $product->get_variation_attributes(),
				'qty'          => 1,
			);
		}

		return array(
			'slot'         => $slot_id,
			'product_id'   => $unit_id,
			'variation_id' => 0,
			'attributes'   => array(),
			'qty'          => 1,
		);
	}

	/**
	 * Items held by a cart line, converting pre-1.3 lines.
	 *
	 * @param array $cart_item Cart item.
	 *
	 * @return array[]
	 */
	public static function from_cart_item( $cart_item ) {
		if ( ! empty( $cart_item['glbbwc_items'] ) && is_array( $cart_item['glbbwc_items'] ) ) {
			return self::normalise_items( $cart_item['glbbwc_items'] );
		}

		$ids = isset( $cart_item['glbbwc_selected_ids'] ) ? array_map( 'absint', (array) $cart_item['glbbwc_selected_ids'] ) : array();
		$map = ! empty( $cart_item['glbbwc_slot_map'] ) && is_array( $cart_item['glbbwc_slot_map'] ) ? $cart_item['glbbwc_slot_map'] : null;

		return self::convert_legacy( isset( $cart_item['glbbwc_bundle_id'] ) ? (int) $cart_item['glbbwc_bundle_id'] : 0, $ids, $map );
	}

	/**
	 * Items held by a bundle order line, converting pre-1.3 lines.
	 *
	 * @param WC_Order_Item $item Order line.
	 *
	 * @return array[]
	 */
	public static function from_order_item( $item ) {
		$stored = $item->get_meta( GLBBWC_Order::ITEM_META_ITEMS, true );

		if ( is_array( $stored ) && $stored ) {
			return self::normalise_items( $stored );
		}

		$ids = array_map( 'absint', (array) $item->get_meta( GLBBWC_Order::ITEM_META_SELECTED, true ) );
		$map = $item->get_meta( GLBBWC_Order::ITEM_META_SLOT_MAP, true );

		return self::convert_legacy( (int) $item->get_meta( GLBBWC_Order::ITEM_META_BUNDLE_ID, true ), $ids, is_array( $map ) && $map ? $map : null );
	}

	/**
	 * Convert a legacy selection, deriving the slot map when absent.
	 *
	 * @param int        $bundle_id Bundle ID.
	 * @param int[]      $ids       Picked product IDs.
	 * @param array|null $map       Stored slot map, if any.
	 *
	 * @return array[]
	 */
	protected static function convert_legacy( $bundle_id, array $ids, $map ) {
		if ( null === $map ) {
			$bundle = GLBBWC_Bundle::get( $bundle_id );
			$map    = $bundle ? $bundle->get_slot_map_for( $ids ) : array();
		}

		return self::items_from_ids( $ids, $map );
	}

	/**
	 * The ID WooCommerce tracks stock and prices against for an item.
	 *
	 * @param array $item Normalised item.
	 *
	 * @return int
	 */
	public static function unit_id( array $item ) {
		return $item['variation_id'] ? (int) $item['variation_id'] : (int) $item['product_id'];
	}

	/**
	 * Unique unit IDs in a selection, for the legacy `glbbwc_selected_ids` key.
	 *
	 * @param array[] $items Normalised items.
	 *
	 * @return int[]
	 */
	public static function unit_ids( array $items ) {
		return array_values( array_unique( array_map( array( __CLASS__, 'unit_id' ), $items ) ) );
	}

	/**
	 * Group unit IDs by slot, for the legacy `glbbwc_slot_map` key.
	 *
	 * @param array[] $items Normalised items.
	 *
	 * @return array
	 */
	public static function slot_map( array $items ) {
		$map = array();

		foreach ( $items as $item ) {
			$map[ $item['slot'] ][] = self::unit_id( $item );
		}

		return $map;
	}

	/**
	 * Total picks across a selection, counting quantities.
	 *
	 * @param array[] $items Normalised items.
	 *
	 * @return int
	 */
	public static function count( array $items ) {
		return (int) array_sum( wp_list_pluck( $items, 'qty' ) );
	}

	/**
	 * Human-readable attribute values for an item, e.g. "M / Red".
	 *
	 * @param array $item Normalised item.
	 *
	 * @return string
	 */
	public static function describe_attributes( array $item ) {
		$values = array();

		$attributes = $item['attributes'];
		$product    = wc_get_product( $item['product_id'] );

		// Follow the product's own attribute order ("M / Red", not "Red / M").
		if ( $product instanceof WC_Product && $product->is_type( 'variable' ) ) {
			$ordered = array();

			foreach ( array_keys( $product->get_variation_attributes() ) as $name ) {
				$key = 'attribute_' . sanitize_title( $name );

				if ( isset( $attributes[ $key ] ) ) {
					$ordered[ $key ] = $attributes[ $key ];
				}
			}

			$attributes = $ordered + $attributes;
		}

		foreach ( $attributes as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}

			$taxonomy = substr( $key, strlen( 'attribute_' ) );

			if ( taxonomy_exists( $taxonomy ) ) {
				$term     = get_term_by( 'slug', $value, $taxonomy );
				$values[] = $term instanceof WP_Term ? $term->name : $value;
			} else {
				$values[] = $value;
			}
		}

		return implode( ' / ', $values );
	}

	/**
	 * Display label for one item: "Classic Tee (M / Red) × 2".
	 *
	 * @param array $item       Normalised item.
	 * @param bool  $with_qty   Append "× n" when the quantity exceeds one.
	 *
	 * @return string
	 */
	public static function label( array $item, $with_qty = true ) {
		$product = wc_get_product( $item['product_id'] );

		if ( ! $product instanceof WC_Product ) {
			$name = sprintf(
				/* translators: %d: product ID. */
				__( 'Removed product (#%d)', 'growthlab-bundle-builder-for-woocommerce' ),
				self::unit_id( $item )
			);
		} else {
			$name       = $product->get_name();
			$attributes = self::describe_attributes( $item );

			if ( '' !== $attributes ) {
				/* translators: 1: product name, 2: chosen options such as "M / Red". */
				$name = sprintf( __( '%1$s (%2$s)', 'growthlab-bundle-builder-for-woocommerce' ), $name, $attributes );
			}
		}

		if ( $with_qty && $item['qty'] > 1 ) {
			/* translators: 1: product label, 2: quantity. */
			$name = sprintf( __( '%1$s × %2$d', 'growthlab-bundle-builder-for-woocommerce' ), $name, $item['qty'] );
		}

		return $name;
	}

	/**
	 * Labels grouped by slot label, in slot order.
	 *
	 * @param GLBBWC_Bundle|null $bundle Bundle, or null when it no longer exists.
	 * @param array[]            $items  Normalised items.
	 *
	 * @return array<string,string[]> Slot label => item labels. A single group
	 *                                keyed by "" when slots cannot be resolved.
	 */
	public static function group_labels( $bundle, array $items ) {
		$groups = array();

		if ( $bundle ) {
			foreach ( $bundle->get_slots() as $slot ) {
				foreach ( $items as $item ) {
					if ( $item['slot'] === $slot['id'] ) {
						$groups[ $slot['label'] ][] = self::label( $item );
					}
				}
			}
		}

		$grouped = array();

		foreach ( $groups as $labels ) {
			$grouped = array_merge( $grouped, $labels );
		}

		// Anything whose slot no longer exists still has to be listed somewhere.
		if ( count( $grouped ) < count( $items ) ) {
			$groups = array( '' => array_map( array( __CLASS__, 'label' ), $items ) );
		}

		return $groups;
	}

	/**
	 * Resolve the full attribute set of a chosen variation.
	 *
	 * A variation set to "Any Size" stores an empty value, so the shopper's own
	 * choice fills it — but only with an option the parent actually offers.
	 * Values the variation fixes itself always win over whatever was posted.
	 *
	 * @param WC_Product           $product   Variable parent product.
	 * @param WC_Product_Variation $variation Chosen variation.
	 * @param array                $posted    Posted `attribute_*` values.
	 *
	 * @return array|WP_Error Complete `attribute_* => value` map.
	 */
	public static function resolve_variation_attributes( WC_Product $product, WC_Product_Variation $variation, array $posted ) {
		$fixed    = $variation->get_variation_attributes();
		$resolved = array();

		foreach ( $product->get_variation_attributes() as $name => $options ) {
			$key   = 'attribute_' . sanitize_title( $name );
			$value = isset( $fixed[ $key ] ) ? (string) $fixed[ $key ] : '';

			if ( '' === $value ) {
				$value = isset( $posted[ $key ] ) ? (string) $posted[ $key ] : '';

				if ( '' === $value || ! in_array( $value, array_map( 'strval', (array) $options ), true ) ) {
					return new WP_Error(
						'glbbwc_missing_attribute',
						sprintf(
							/* translators: 1: attribute name such as "Size", 2: product name. */
							__( 'Please choose a %1$s for "%2$s".', 'growthlab-bundle-builder-for-woocommerce' ),
							wc_attribute_label( $name, $product ),
							$product->get_name()
						)
					);
				}
			}

			$resolved[ $key ] = $value;
		}

		ksort( $resolved );

		return $resolved;
	}
}
