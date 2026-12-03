<?php
/**
 * Versioned data upgrades.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs one-off data upgrades once per data version.
 *
 * Every reader in the plugin already understands older data (see
 * GLBBWC_Bundle::normalise_slot() and GLBBWC_Selection), so an upgrade only
 * makes the stored state explicit. That keeps the routine safe to run twice
 * and means nothing breaks in the moments before it has run.
 *
 * @since 1.3.0
 */
class GLBBWC_Upgrade {

	/**
	 * Option holding the data version the site was last upgraded to.
	 */
	const OPTION = 'glbbwc_db_version';

	/**
	 * Data version this build expects.
	 */
	const DB_VERSION = '1.3.0';

	/**
	 * Short-lived lock so two simultaneous requests do not both upgrade.
	 */
	const LOCK = 'glbbwc_upgrade_lock';

	/**
	 * Run any upgrades the stored data version has not seen yet.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$current = (string) get_option( self::OPTION, '' );

		if ( '' !== $current && version_compare( $current, self::DB_VERSION, '>=' ) ) {
			return;
		}

		if ( get_transient( self::LOCK ) ) {
			return;
		}

		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );

		if ( '' === $current || version_compare( $current, '1.3.0', '<' ) ) {
			self::upgrade_130();
		}

		update_option( self::OPTION, self::DB_VERSION );
		delete_transient( self::LOCK );

		/**
		 * Fires after the plugin's stored data has been upgraded.
		 *
		 * @since 1.3.0
		 *
		 * @param string $from Previous data version ('' on first run).
		 * @param string $to   New data version.
		 */
		do_action( 'glbbwc_upgraded', $current, self::DB_VERSION );
	}

	/**
	 * 1.3.0: record the pricing mode and per-slot rules explicitly.
	 *
	 * Every existing bundle charged a flat price, so it is stored as the
	 * "fixed" mode. Each slot's exact pick count becomes min = max = count with
	 * repeats off. Only missing values are written, so running it again — or
	 * on a bundle saved by 1.3.0 already — changes nothing.
	 *
	 * @return void
	 */
	protected static function upgrade_130() {
		$bundle_ids = get_posts(
			array(
				'post_type'        => GLBBWC_Bundle::POST_TYPE,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ),
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);

		foreach ( array_map( 'absint', (array) $bundle_ids ) as $bundle_id ) {
			if ( '' === (string) get_post_meta( $bundle_id, GLBBWC_Bundle::META_PRICING_MODE, true ) ) {
				update_post_meta( $bundle_id, GLBBWC_Bundle::META_PRICING_MODE, GLBBWC_Bundle::PRICING_FIXED );
			}

			$raw  = get_post_meta( $bundle_id, GLBBWC_Bundle::META_SLOTS, true );
			$rows = is_array( $raw ) && $raw ? $raw : array(
				array(
					'categories' => get_post_meta( $bundle_id, GLBBWC_Bundle::META_CATEGORIES, true ),
					'count'      => (int) get_post_meta( $bundle_id, GLBBWC_Bundle::META_ITEM_COUNT, true ),
				),
			);

			$slots = array();
			$index = 0;

			foreach ( $rows as $row ) {
				$slot = is_array( $row ) ? GLBBWC_Bundle::normalise_slot( $row, 'slot-' . $index ) : null;

				if ( ! $slot ) {
					continue;
				}

				$slots[] = $slot;
				++$index;
			}

			if ( $slots && $slots !== $raw ) {
				update_post_meta( $bundle_id, GLBBWC_Bundle::META_SLOTS, $slots );
			}
		}
	}
}
