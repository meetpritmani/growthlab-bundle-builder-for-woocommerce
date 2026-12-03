<?php
/**
 * Bundle sales statistics.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Orders count and revenue per bundle, for the bundle list screen.
 *
 * Every bundle's figures come from one grouped query over the order items
 * tables, cached in a single transient that is dropped whenever an order
 * changes status, is trashed or deleted, or is refunded. The query reads
 * whichever order table WooCommerce treats as authoritative, so it is correct
 * with High-Performance Order Storage on or off.
 *
 * Revenue is the bundle line total excluding tax (after coupons), as recorded
 * on processing and completed orders. Refunds are not subtracted.
 *
 * @since 1.3.0
 */
class GLBBWC_Stats {

	/**
	 * Transient holding every bundle's figures.
	 */
	const TRANSIENT = 'glbbwc_bundle_stats';

	/**
	 * Single instance.
	 *
	 * @var GLBBWC_Stats|null
	 */
	protected static $instance = null;

	/**
	 * Figures memoised for the current request.
	 *
	 * @var array|null
	 */
	protected $stats = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return GLBBWC_Stats
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Hook the cache invalidation.
	 */
	protected function __construct() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'flush' ) );
		add_action( 'woocommerce_order_refunded', array( $this, 'flush' ) );
		add_action( 'woocommerce_delete_order', array( $this, 'flush' ) );
		add_action( 'woocommerce_trash_order', array( $this, 'flush' ) );
		add_action( 'woocommerce_untrash_order', array( $this, 'flush' ) );
	}

	/**
	 * Order statuses whose sales count.
	 *
	 * @return string[] Statuses without the `wc-` prefix.
	 */
	public static function get_counted_statuses() {
		/**
		 * Filter the order statuses counted in bundle statistics.
		 *
		 * @since 1.3.0
		 *
		 * @param string[] $statuses Statuses without the `wc-` prefix.
		 */
		return array_values( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'glbbwc_stats_order_statuses', array( 'completed', 'processing' ) ) ) ) );
	}

	/**
	 * Figures for one bundle.
	 *
	 * @param int $bundle_id Bundle post ID.
	 *
	 * @return array{orders:int,revenue:float}
	 */
	public function get_bundle_stats( $bundle_id ) {
		$all = $this->get_all();

		return isset( $all[ (int) $bundle_id ] ) ? $all[ (int) $bundle_id ] : array(
			'orders'  => 0,
			'revenue' => 0.0,
		);
	}

	/**
	 * Figures for every bundle that has sold.
	 *
	 * @return array<int,array{orders:int,revenue:float}>
	 */
	public function get_all() {
		if ( null !== $this->stats ) {
			return $this->stats;
		}

		$cached = get_transient( self::TRANSIENT );

		if ( is_array( $cached ) ) {
			$this->stats = $cached;

			return $this->stats;
		}

		$this->stats = $this->query();

		set_transient( self::TRANSIENT, $this->stats, 12 * HOUR_IN_SECONDS );

		return $this->stats;
	}

	/**
	 * Run the grouped query.
	 *
	 * @return array<int,array{orders:int,revenue:float}>
	 */
	protected function query() {
		global $wpdb;

		$statuses = array_map(
			static function ( $status ) {
				return 'wc-' . $status;
			},
			self::get_counted_statuses()
		);

		if ( ! $statuses ) {
			return array();
		}

		$hpos         = class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		if ( $hpos ) {
			$orders_table = OrderUtil::get_table_for_orders();
			$join         = "INNER JOIN {$orders_table} AS o ON o.id = oi.order_id";
			$where        = "o.type = 'shop_order' AND o.status IN ({$placeholders})";
		} else {
			$join  = "INNER JOIN {$wpdb->posts} AS o ON o.ID = oi.order_id";
			$where = "o.post_type = 'shop_order' AND o.post_status IN ({$placeholders})";
		}

		/*
		 * Table names come from $wpdb and OrderUtil, never from input; the only
		 * variable values are the statuses, which go through prepare().
		 */
		$sql = "SELECT bundle.meta_value AS bundle_id,
				COUNT( DISTINCT oi.order_id ) AS orders,
				SUM( CAST( total.meta_value AS DECIMAL( 19, 4 ) ) ) AS revenue
			FROM {$wpdb->prefix}woocommerce_order_items AS oi
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS bundle
				ON bundle.order_item_id = oi.order_item_id AND bundle.meta_key = '_glbbwc_bundle_id'
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta AS total
				ON total.order_item_id = oi.order_item_id AND total.meta_key = '_line_total'
			{$join}
			WHERE oi.order_item_type = 'line_item' AND {$where}
			GROUP BY bundle.meta_value";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Aggregate over WooCommerce's own tables with no API equivalent; cached in a transient by get_all(); built above from trusted table names, statuses prepared here.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $statuses ), ARRAY_A );

		$stats = array();

		foreach ( (array) $rows as $row ) {
			$bundle_id = absint( $row['bundle_id'] );

			if ( $bundle_id ) {
				$stats[ $bundle_id ] = array(
					'orders'  => (int) $row['orders'],
					'revenue' => round( (float) $row['revenue'], wc_get_price_decimals() ),
				);
			}
		}

		return $stats;
	}

	/**
	 * Drop the cached figures.
	 *
	 * @return void
	 */
	public function flush() {
		$this->stats = null;

		delete_transient( self::TRANSIENT );
	}
}
