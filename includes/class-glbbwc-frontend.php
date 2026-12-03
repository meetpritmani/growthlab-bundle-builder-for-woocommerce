<?php
/**
 * Frontend rendering: shortcode, single template, assets.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the bundle picker and loads its assets only where it is used.
 *
 * @since 1.0.0
 */
class GLBBWC_Frontend {

	/**
	 * Nonce action used by the add-to-cart request.
	 */
	const NONCE_ACTION = 'glbbwc_add_bundle_to_cart';

	/**
	 * Single instance.
	 *
	 * @var GLBBWC_Frontend|null
	 */
	protected static $instance = null;

	/**
	 * Whether assets have already been enqueued this request.
	 *
	 * @var bool
	 */
	protected $assets_enqueued = false;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return GLBBWC_Frontend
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
		add_shortcode( 'glbbwc_bundle', array( $this, 'shortcode' ) );

		add_action( 'init', array( $this, 'register_styles' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_assets' ), 20 );
		add_filter( 'template_include', array( $this, 'template_include' ) );
		add_filter( 'the_content', array( $this, 'append_picker_to_content' ) );
		add_action( 'template_redirect', array( $this, 'redirect_bundle_products' ) );

		// A listed bundle is a real catalog tile, so its loop button must lead to
		// the picker rather than drop an unconfigured bundle straight in the cart.
		add_filter( 'woocommerce_loop_add_to_cart_link', array( $this, 'loop_add_to_cart_link' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'add_to_cart_url' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'add_to_cart_text' ), 10, 2 );
		add_filter( 'woocommerce_product_supports', array( $this, 'disable_ajax_add_to_cart' ), 10, 3 );
		add_filter( 'woocommerce_get_price_html', array( $this, 'bundle_price_html' ), 10, 2 );
	}

	/**
	 * Prefix a dynamically priced bundle's catalog price with "From".
	 *
	 * The backing product carries the lowest price a shopper can pay; the real
	 * price depends on what they pick.
	 *
	 * @since 1.3.0
	 *
	 * @param string     $html    Price markup.
	 * @param WC_Product $product Product being rendered.
	 *
	 * @return string
	 */
	public function bundle_price_html( $html, $product ) {
		if ( ! $product instanceof WC_Product || ! $product->get_meta( GLBBWC_Bundle::PRODUCT_META_BUNDLE_ID ) ) {
			return $html;
		}

		$bundle = GLBBWC_Bundle::from_product_id( $product->get_id() );

		if ( ! $bundle || ! $bundle->has_dynamic_price() ) {
			return $html;
		}

		/* translators: %s: lowest possible bundle price. */
		return sprintf( __( 'From %s', 'growthlab-bundle-builder-for-woocommerce' ), $html );
	}

	/**
	 * Point a bundle tile's catalog button at the picker.
	 *
	 * @since 1.2.0
	 *
	 * @param string     $html    Rendered button markup.
	 * @param WC_Product $product Product being rendered.
	 *
	 * @return string
	 */
	public function loop_add_to_cart_link( $html, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $html;
		}

		$bundle = GLBBWC_Bundle::from_product_id( $product->get_id() );

		if ( ! $bundle ) {
			return $html;
		}

		return sprintf(
			'<a href="%1$s" class="button glbbwc-loop-button">%2$s</a>',
			esc_url( $bundle->get_permalink() ),
			esc_html( $this->build_bundle_button_text( $bundle ) )
		);
	}

	/**
	 * Send a bundle product's add-to-cart URL to the picker.
	 *
	 * @since 1.2.0
	 *
	 * @param string     $url     Add-to-cart URL.
	 * @param WC_Product $product Product being rendered.
	 *
	 * @return string
	 */
	public function add_to_cart_url( $url, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $url;
		}

		$bundle = GLBBWC_Bundle::from_product_id( $product->get_id() );

		return $bundle && $bundle->get_permalink() ? $bundle->get_permalink() : $url;
	}

	/**
	 * Label a bundle's catalog button for what it actually does.
	 *
	 * @since 1.2.0
	 *
	 * @param string     $text    Button text.
	 * @param WC_Product $product Product being rendered.
	 *
	 * @return string
	 */
	public function add_to_cart_text( $text, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $text;
		}

		$bundle = GLBBWC_Bundle::from_product_id( $product->get_id() );

		return $bundle ? $this->build_bundle_button_text( $bundle ) : $text;
	}

	/**
	 * Wording for a bundle's catalog button.
	 *
	 * @since 1.2.0
	 *
	 * @param GLBBWC_Bundle $bundle Bundle instance.
	 *
	 * @return string
	 */
	protected function build_bundle_button_text( GLBBWC_Bundle $bundle ) {
		if ( ! $bundle->is_in_stock() ) {
			return __( 'Out of stock', 'growthlab-bundle-builder-for-woocommerce' );
		}

		return __( 'Build your bundle', 'growthlab-bundle-builder-for-woocommerce' );
	}

	/**
	 * Stop WooCommerce offering AJAX add-to-cart for a bundle tile.
	 *
	 * Without this the catalog's one-click button would add a bundle carrying no
	 * selection at all, at the full bundle price.
	 *
	 * @since 1.2.0
	 *
	 * @param bool       $supports Whether the feature is supported.
	 * @param string     $feature  Feature being queried.
	 * @param WC_Product $product  Product being queried.
	 *
	 * @return bool
	 */
	public function disable_ajax_add_to_cart( $supports, $feature, $product ) {
		if ( 'ajax_add_to_cart' !== $feature || ! $product instanceof WC_Product ) {
			return $supports;
		}

		return GLBBWC_Bundle::from_product_id( $product->get_id() ) ? false : $supports;
	}

	/**
	 * Register the picker stylesheet.
	 *
	 * Registered on `init` rather than `wp_enqueue_scripts` so the block editor
	 * can use it for the GrowthLab Bundle block's preview too.
	 *
	 * @since 1.3.0
	 *
	 * @return void
	 */
	public function register_styles() {
		wp_register_style(
			'glbbwc-bundle-builder',
			GLBBWC_PLUGIN_URL . 'assets/css/bundle-builder.css',
			array(),
			GLBBWC_Plugin::asset_version( 'assets/css/bundle-builder.css' )
		);
	}

	/**
	 * Register (but do not enqueue) the picker script.
	 *
	 * @return void
	 */
	public function register_assets() {
		wp_register_script(
			'glbbwc-bundle-builder',
			GLBBWC_PLUGIN_URL . 'assets/js/bundle-builder.js',
			array(),
			GLBBWC_Plugin::asset_version( 'assets/js/bundle-builder.js' ),
			true
		);

		wp_localize_script(
			'glbbwc-bundle-builder',
			'glbbwcParams',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE_ACTION ),
				// Offered next to the success notice when the shopper stays on the
				// picker, so they still have a one-click route to the cart.
				'cartUrl'  => wc_get_cart_url(),
				'currency' => array(
					'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, get_bloginfo( 'charset' ) ),
					'format'    => html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, get_bloginfo( 'charset' ) ),
					'decimals'  => wc_get_price_decimals(),
					'decimal'   => wc_get_price_decimal_separator(),
					'thousand'  => wc_get_price_thousand_separator(),
					'trimZeros' => (bool) apply_filters( 'woocommerce_price_trim_zeros', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, read so the picker formats prices exactly as wc_price() does.
				),
				'i18n'     => array(
					/* translators: 1: number picked, 2: number required. */
					'counterExact'    => __( '%1$d of %2$d picked', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: 1: number picked, 2: minimum, 3: maximum. */
					'counterRange'    => __( '%1$d picked (choose %2$d–%3$d)', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: 1: number picked, 2: maximum. */
					'counterOptional' => __( '%1$d picked (optional, up to %2$d)', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: 1: number of items still needed, 2: slot name. */
					'shortfall'       => __( 'Pick %1$d more from %2$s.', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: slot name. */
					'slotFull'        => __( 'You have picked the maximum from %s. Remove one to swap it.', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: product name. */
					'onlyOnce'        => __( '"%s" can only be picked once here.', 'growthlab-bundle-builder-for-woocommerce' ),
					'emptyBundle'     => __( 'Pick at least one item.', 'growthlab-bundle-builder-for-woocommerce' ),
					'ready'           => __( 'Your bundle is ready.', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: product name. */
					'chooseOptions'   => __( 'Choose options for "%s" to add it.', 'growthlab-bundle-builder-for-woocommerce' ),
					'addToBundle'     => __( 'Add to bundle', 'growthlab-bundle-builder-for-woocommerce' ),
					'replaceInBundle' => __( 'Replace in bundle', 'growthlab-bundle-builder-for-woocommerce' ),
					'alreadyPicked'   => __( 'Already in your bundle.', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: option names still to choose, such as "Size / Colour". */
					'chooseFirst'     => __( 'Choose %s to add this item.', 'growthlab-bundle-builder-for-woocommerce' ),
					'remove'          => __( 'Remove', 'growthlab-bundle-builder-for-woocommerce' ),
					'dismiss'         => __( 'Dismiss', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: item name. */
					'removeItem'      => __( 'Remove %s', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: item name. */
					'decrease'        => __( 'Remove one %s', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: item name. */
					'increase'        => __( 'Add another %s', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: item name. */
					'quantityOf'      => __( 'Quantity of %s', 'growthlab-bundle-builder-for-woocommerce' ),
					'outOfStock'      => __( 'Out of stock', 'growthlab-bundle-builder-for-woocommerce' ),
					'inStock'         => __( 'In stock', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %d: units left. */
					'lowStock'        => __( 'Only %d left in stock', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: option name such as "Large". */
					'optionOut'       => __( '%s (out of stock)', 'growthlab-bundle-builder-for-woocommerce' ),
					'unavailable'     => __( 'This combination is unavailable.', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: 1: product name, 2: chosen options such as "M / Red". */
					'withOptions'     => __( '%1$s (%2$s)', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: 1: product label, 2: quantity. */
					'times'           => __( '%1$s × %2$d', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: item name. */
					'added'           => __( '%s added to your bundle.', 'growthlab-bundle-builder-for-woocommerce' ),
					/* translators: %s: item name. */
					'removed'         => __( '%s removed from your bundle.', 'growthlab-bundle-builder-for-woocommerce' ),
					'adding'          => __( 'Adding…', 'growthlab-bundle-builder-for-woocommerce' ),
					'updating'        => __( 'Updating…', 'growthlab-bundle-builder-for-woocommerce' ),
					'viewCart'        => __( 'View cart', 'growthlab-bundle-builder-for-woocommerce' ),
					'genericErr'      => __( 'Something went wrong. Please refresh the page and try again.', 'growthlab-bundle-builder-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Enqueue assets when the current page will render a picker.
	 *
	 * @since 1.3.0 Also detects the GrowthLab Bundle block.
	 *
	 * @return void
	 */
	public function maybe_enqueue_assets() {
		if ( is_singular( GLBBWC_Bundle::POST_TYPE ) ) {
			$this->enqueue_assets();

			return;
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || ! is_singular() ) {
			return;
		}

		if ( has_shortcode( (string) $post->post_content, 'glbbwc_bundle' ) || has_block( GLBBWC_Block::BLOCK_NAME, $post ) ) {
			$this->enqueue_assets();
		}
	}

	/**
	 * Enqueue the picker assets once.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		if ( $this->assets_enqueued ) {
			return;
		}

		wp_enqueue_style( 'glbbwc-bundle-builder' );
		wp_enqueue_script( 'glbbwc-bundle-builder' );

		$this->assets_enqueued = true;
	}

	/**
	 * Render the `[glbbwc_bundle]` shortcode.
	 *
	 * The GrowthLab Bundle block renders through this same method.
	 *
	 * @param array $atts Shortcode attributes.
	 *
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'id' => 0,
			),
			$atts,
			'glbbwc_bundle'
		);

		$bundle_id = absint( $atts['id'] );

		if ( ! $bundle_id && is_singular( GLBBWC_Bundle::POST_TYPE ) ) {
			$bundle_id = (int) get_the_ID();
		}

		$bundle = GLBBWC_Bundle::get( $bundle_id );

		if ( ! $bundle ) {
			return $this->notice( __( 'Bundle not found.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		return $this->render( $bundle );
	}

	/**
	 * Append the picker below the bundle content on its own page.
	 *
	 * Skipped when the content already contains the shortcode or block, so the
	 * admin can position it manually.
	 *
	 * @param string $content Post content.
	 *
	 * @return string
	 */
	public function append_picker_to_content( $content ) {
		if ( ! is_singular( GLBBWC_Bundle::POST_TYPE ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		if ( has_shortcode( (string) $content, 'glbbwc_bundle' ) || false !== strpos( (string) $content, 'glbbwc-bundle' ) ) {
			return $content;
		}

		$bundle = GLBBWC_Bundle::get( get_the_ID() );

		if ( ! $bundle ) {
			return $content;
		}

		return $content . $this->render( $bundle );
	}

	/**
	 * Use the plugin's single-bundle template, allowing theme overrides.
	 *
	 * @param string $template Resolved template path.
	 *
	 * @return string
	 */
	public function template_include( $template ) {
		if ( ! is_singular( GLBBWC_Bundle::POST_TYPE ) ) {
			return $template;
		}

		$theme_template = locate_template(
			array(
				'growthlab-bundle-builder-for-woocommerce/single-glbbwc_bundle.php',
				'single-glbbwc_bundle.php',
			)
		);

		if ( $theme_template ) {
			return $theme_template;
		}

		/*
		 * Block themes have no header.php/footer.php, so the classic template's
		 * get_header()/get_footer() calls would both log deprecation notices and
		 * strip the site header, navigation and footer from the bundle page.
		 * Let core resolve the block template instead — append_picker_to_content()
		 * still puts the picker on the page.
		 */
		if ( wp_is_block_theme() ) {
			return $template;
		}

		$plugin_template = GLBBWC_PLUGIN_DIR . 'templates/single-glbbwc_bundle.php';

		return file_exists( $plugin_template ) ? $plugin_template : $template;
	}

	/**
	 * Send visitors who land on a bundle's product page to the bundle page.
	 *
	 * @since 1.2.0 Renamed from `redirect_hidden_products()`; bundle products are
	 *              no longer necessarily hidden, but the picker still lives on the
	 *              bundle post, so the redirect applies either way.
	 *
	 * @return void
	 */
	public function redirect_bundle_products() {
		if ( ! is_singular( 'product' ) ) {
			return;
		}

		// template_redirect runs before the loop, so use the queried object.
		$bundle = GLBBWC_Bundle::from_product_id( get_queried_object_id() );

		if ( $bundle && $bundle->get_permalink() ) {
			wp_safe_redirect( $bundle->get_permalink(), 302 );
			exit;
		}
	}

	/**
	 * The cart line being edited on this request, if it belongs to the bundle.
	 *
	 * Read-only: the key only selects which of the shopper's *own* cart lines
	 * pre-fills the picker, and saving goes through the nonce-checked AJAX
	 * handler, so no nonce is needed to open the edit view.
	 *
	 * @since 1.3.0
	 *
	 * @param GLBBWC_Bundle $bundle Bundle being rendered.
	 *
	 * @return array{key:string,item:array}|null
	 */
	protected function get_edit_line( GLBBWC_Bundle $bundle ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup in the visitor's own cart; see docblock.
		$key = isset( $_GET[ GLBBWC_Cart::EDIT_QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ GLBBWC_Cart::EDIT_QUERY_ARG ] ) ) : '';

		if ( '' === $key ) {
			return null;
		}

		$line = GLBBWC_Cart::get_editable_line( $key, $bundle );

		return $line ? array(
			'key'  => $key,
			'item' => $line,
		) : null;
	}

	/**
	 * Picker data for one product, consumed by the frontend script.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Simple or variable product.
	 *
	 * @return array
	 */
	protected function get_product_data( WC_Product $product ) {
		$data = array(
			'id'    => $product->get_id(),
			'type'  => $product->is_type( 'variable' ) ? 'variable' : 'simple',
			'name'  => wp_strip_all_tags( $product->get_name() ),
			'price' => (float) $product->get_price(),
			'max'   => self::get_unit_max( $product ),
		);

		if ( 'variable' === $data['type'] ) {
			$data['attributes'] = $this->get_attribute_options( $product );
			$data['variations'] = $this->get_variation_data( $product );
		}

		return $data;
	}

	/**
	 * Most units of a product or variation that can be bought, or null.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $unit Product or variation.
	 *
	 * @return int|null
	 */
	protected static function get_unit_max( WC_Product $unit ) {
		if ( ! $unit->managing_stock() || $unit->backorders_allowed() ) {
			return null;
		}

		return max( 0, (int) $unit->get_stock_quantity() );
	}

	/**
	 * Attribute choices offered by a variable product, in display order.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Variable product.
	 *
	 * @return array[] List of `array( 'key', 'label', 'options' => array( array( 'value', 'label' ) ) )`.
	 */
	protected function get_attribute_options( WC_Product $product ) {
		$attributes = array();

		foreach ( $product->get_variation_attributes() as $name => $values ) {
			$options = array();

			if ( taxonomy_exists( $name ) ) {
				// Term order, as configured on the attribute, not the stored order.
				foreach ( wc_get_product_terms( $product->get_id(), $name, array( 'fields' => 'all' ) ) as $term ) {
					if ( in_array( $term->slug, (array) $values, true ) ) {
						$options[] = array(
							'value' => $term->slug,
							'label' => $term->name,
						);
					}
				}
			} else {
				foreach ( (array) $values as $value ) {
					$options[] = array(
						'value' => (string) $value,
						'label' => (string) $value,
					);
				}
			}

			$attributes[] = array(
				'key'     => 'attribute_' . sanitize_title( $name ),
				'label'   => wc_attribute_label( $name, $product ),
				'options' => $options,
			);
		}

		return $attributes;
	}

	/**
	 * Every purchasable variation of a product, out-of-stock ones included.
	 *
	 * Out-of-stock variations are sent too, flagged, so the picker can show
	 * those options disabled rather than hiding them.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Variable product.
	 *
	 * @return array[]
	 */
	protected function get_variation_data( WC_Product $product ) {
		/**
		 * Filter the most variations of one product sent to the picker.
		 *
		 * @since 1.3.0
		 *
		 * @param int        $limit   Maximum variations.
		 * @param WC_Product $product Variable product.
		 */
		$limit      = (int) apply_filters( 'glbbwc_picker_max_variations', 100, $product );
		$variations = array();

		foreach ( array_slice( $product->get_children(), 0, max( 1, $limit ) ) as $child_id ) {
			$variation = wc_get_product( $child_id );

			if ( ! $variation instanceof WC_Product_Variation || 'publish' !== $variation->get_status() || ! $variation->is_purchasable() ) {
				continue;
			}

			$image    = null;
			$image_id = (int) $variation->get_image_id( 'edit' );

			if ( $image_id ) {
				$src = wp_get_attachment_image_src( $image_id, 'woocommerce_thumbnail' );

				if ( $src ) {
					$image = array(
						'src'    => $src[0],
						'srcset' => (string) wp_get_attachment_image_srcset( $image_id, 'woocommerce_thumbnail' ),
						'sizes'  => (string) wp_get_attachment_image_sizes( $image_id, 'woocommerce_thumbnail' ),
						'alt'    => wp_strip_all_tags( $variation->get_name() ),
					);
				}
			}

			$variations[] = array(
				'id'         => $variation->get_id(),
				'attributes' => $variation->get_variation_attributes(),
				'price'      => (float) $variation->get_price(),
				'priceHtml'  => wp_kses_post( $variation->get_price_html() ),
				'inStock'    => $variation->is_in_stock(),
				'max'        => self::get_unit_max( $variation ),
				'image'      => $image,
			);
		}

		return $variations;
	}

	/**
	 * Multiplier turning entered prices into displayed prices for the bundle.
	 *
	 * Lets the picker show totals in the same tax basis the cart will, without
	 * a request per change. The cart is always the authority.
	 *
	 * @since 1.3.0
	 *
	 * @param GLBBWC_Bundle $bundle Bundle.
	 *
	 * @return float
	 */
	protected function get_tax_ratio( GLBBWC_Bundle $bundle ) {
		$product = $bundle->get_product();

		if ( ! $product instanceof WC_Product || ! wc_tax_enabled() ) {
			return 1.0;
		}

		return round( (float) wc_get_price_to_display( $product, array( 'price' => 1000 ) ) / 1000, 6 );
	}

	/**
	 * Build the picker markup for a bundle.
	 *
	 * Shared by the bundle page, the `[glbbwc_bundle]` shortcode and the
	 * GrowthLab Bundle block.
	 *
	 * @since 1.3.0 Variable products, per-slot ranges and repeats, pricing modes,
	 *              and an edit mode pre-filled from a cart line.
	 *
	 * @param GLBBWC_Bundle $bundle Bundle instance.
	 *
	 * @return string
	 */
	public function render( GLBBWC_Bundle $bundle ) {
		static $instance = 0;

		// An unpublished bundle is shown the same way an inactive one is, so a
		// shortcode pointing at a draft never renders a picker nobody can buy from.
		if ( ! $bundle->is_active() || ! $bundle->is_published() ) {
			return $this->notice( __( 'This bundle is not currently available.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		if ( ! $bundle->is_configured() ) {
			return $this->notice( __( 'This bundle has not been fully configured yet.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		$slots = array();

		// Each required slot must be able to fill itself, otherwise the bundle is
		// unbuildable. An optional slot with nothing to offer is simply left out.
		foreach ( $bundle->get_slots() as $slot ) {
			$slot['products'] = $bundle->get_eligible_products( $slot['id'] );

			if ( ! $slot['products'] ) {
				if ( $slot['min'] > 0 ) {
					return $this->notice( __( 'There are no products available in this bundle right now.', 'growthlab-bundle-builder-for-woocommerce' ) );
				}

				continue;
			}

			if ( ! $slot['repeat'] && count( $slot['products'] ) < $slot['min'] ) {
				return $this->notice( __( 'There are not enough products in stock to build this bundle right now.', 'growthlab-bundle-builder-for-woocommerce' ) );
			}

			$slots[] = $slot;
		}

		if ( ! $slots ) {
			return $this->notice( __( 'There are no products available in this bundle right now.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		if ( ! $bundle->is_in_stock() ) {
			return $this->notice( __( 'This bundle is out of stock — there are not enough products left to build it.', 'growthlab-bundle-builder-for-woocommerce' ) );
		}

		$this->enqueue_assets();

		++$instance;

		$uid       = 'glbbwc-' . $bundle->get_id() . '-' . $instance;
		$is_multi  = count( $slots ) > 1;
		$buildable = $bundle->get_buildable_quantity();
		$edit      = $this->get_edit_line( $bundle );
		$min_total = (int) array_sum( wp_list_pluck( $slots, 'min' ) );
		$max_total = (int) array_sum( wp_list_pluck( $slots, 'max' ) );
		$products  = array();

		foreach ( $slots as $slot ) {
			foreach ( $slot['products'] as $product ) {
				if ( ! isset( $products[ $product->get_id() ] ) ) {
					$products[ $product->get_id() ] = $this->get_product_data( $product );
				}
			}
		}

		$config = array(
			'uid'        => $uid,
			'bundleId'   => $bundle->get_id(),
			'mode'       => $bundle->get_pricing_mode(),
			'fixedPrice' => $bundle->get_price(),
			'discount'   => $bundle->get_discount_value(),
			'taxRatio'   => $this->get_tax_ratio( $bundle ),
			'minTotal'   => $min_total,
			'maxTotal'   => $max_total,
			'slots'      => array_map(
				static function ( $slot ) {
					return array(
						'id'     => $slot['id'],
						'label'  => $slot['label'],
						'min'    => $slot['min'],
						'max'    => $slot['max'],
						'repeat' => $slot['repeat'],
					);
				},
				$slots
			),
			'products'   => (object) $products,
			'editKey'    => $edit ? $edit['key'] : '',
			'prefill'    => $edit ? GLBBWC_Selection::from_cart_item( $edit['item'] ) : array(),
		);

		/**
		 * Filter the data handed to the picker script.
		 *
		 * @since 1.3.0
		 *
		 * @param array         $config Picker configuration.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		$config = apply_filters( 'glbbwc_picker_config', $config, $bundle );

		/**
		 * Filter the level at which a bundle starts warning about low stock.
		 *
		 * @since 1.2.0
		 *
		 * @param int           $threshold Bundles remaining at or below which to warn.
		 * @param GLBBWC_Bundle $bundle    Bundle instance.
		 */
		$low_stock_threshold = (int) apply_filters( 'glbbwc_bundle_low_stock_threshold', 5, $bundle );

		$classes = array( 'glbbwc-bundle' );

		if ( $is_multi ) {
			$classes[] = 'glbbwc-bundle--multi-slot';
		}

		if ( $edit ) {
			$classes[] = 'glbbwc-bundle--editing';
		}

		ob_start();
		?>
		<div
			class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
			id="<?php echo esc_attr( $uid ); ?>"
			data-bundle-id="<?php echo esc_attr( (string) $bundle->get_id() ); ?>"
			data-required="<?php echo esc_attr( (string) $min_total ); ?>"
		>
			<script type="application/json" class="glbbwc-bundle__config"><?php echo wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, >, & and quotes hex-encoded cannot break out of the script element. ?></script>

			<?php
			/**
			 * Fires before the bundle picker grid is rendered.
			 *
			 * @since 1.0.0
			 *
			 * @param GLBBWC_Bundle $bundle Bundle instance.
			 */
			do_action( 'glbbwc_before_bundle_picker', $bundle );
			?>

			<div class="glbbwc-bundle__intro">
				<p class="glbbwc-bundle__summary"><?php echo esc_html( $bundle->get_summary() ); ?></p>
				<?php if ( $edit ) : ?>
					<p class="glbbwc-bundle__editing"><?php esc_html_e( 'You are editing a bundle in your cart. Change your picks, then choose Update bundle.', 'growthlab-bundle-builder-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php if ( null !== $buildable && $buildable <= $low_stock_threshold ) : ?>
					<p class="glbbwc-bundle__stock">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of bundles left. */
								_n( 'Only %d left — built from the stock of the items below.', 'Only %d left — built from the stock of the items below.', $buildable, 'growthlab-bundle-builder-for-woocommerce' ),
								$buildable
							)
						);
						?>
					</p>
				<?php endif; ?>
			</div>

			<?php
			/*
			 * The preview is populated by JavaScript from the items the customer
			 * picks, so it ships empty and is hidden until the script fills it —
			 * no image is duplicated into the page twice.
			 */
			?>
			<div class="glbbwc-bundle__preview" aria-hidden="true" hidden>
				<h3 class="glbbwc-bundle__preview-title"><?php esc_html_e( 'Your bundle', 'growthlab-bundle-builder-for-woocommerce' ); ?></h3>
				<ul class="glbbwc-bundle__preview-list"></ul>
			</div>

			<?php foreach ( $slots as $slot ) : ?>
				<?php $slot_uid = $uid . '-' . $slot['id']; ?>
				<section
					class="glbbwc-bundle__slot"
					data-slot-id="<?php echo esc_attr( $slot['id'] ); ?>"
					data-slot-required="<?php echo esc_attr( (string) $slot['min'] ); ?>"
					aria-labelledby="<?php echo esc_attr( $slot_uid . '-title' ); ?>"
				>
					<div class="glbbwc-bundle__slot-header">
						<h3 class="glbbwc-bundle__slot-title" id="<?php echo esc_attr( $slot_uid . '-title' ); ?>">
							<?php echo esc_html( $is_multi ? $slot['label'] : __( 'Choose your items', 'growthlab-bundle-builder-for-woocommerce' ) ); ?>
						</h3>
						<span class="glbbwc-bundle__slot-counter"><?php echo esc_html( $this->describe_progress( 0, $slot['min'], $slot['max'] ) ); ?></span>
						<?php if ( $slot['repeat'] ) : ?>
							<span class="glbbwc-bundle__slot-hint"><?php esc_html_e( 'You can pick the same item more than once.', 'growthlab-bundle-builder-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</div>

					<ul class="glbbwc-bundle__grid">
						<?php foreach ( $slot['products'] as $product ) : ?>
							<?php $this->render_tile( $product, $slot_uid ); ?>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endforeach; ?>

			<div class="glbbwc-bundle__announcer screen-reader-text" aria-live="polite"></div>

			<div class="glbbwc-bundle__bar">
				<?php // Inside the sticky bar so success and error messages appear where the shopper just clicked. ?>
				<div class="glbbwc-bundle__notices" role="alert" aria-live="assertive" tabindex="-1"></div>
				<div class="glbbwc-bundle__status">
					<div class="glbbwc-bundle__progress-wrap">
						<span class="glbbwc-bundle__counter" id="<?php echo esc_attr( $uid . '-counter' ); ?>"><?php echo esc_html( $this->describe_progress( 0, $min_total, $max_total ) ); ?></span>
						<span
							class="glbbwc-bundle__progress"
							role="progressbar"
							aria-labelledby="<?php echo esc_attr( $uid . '-counter' ); ?>"
							aria-valuemin="0"
							aria-valuemax="<?php echo esc_attr( (string) max( 1, $min_total ) ); ?>"
							aria-valuenow="0"
						><span class="glbbwc-bundle__progress-fill"></span></span>
					</div>
					<div class="glbbwc-bundle__totals" aria-live="polite" aria-atomic="true">
						<span class="glbbwc-bundle__regular" hidden>
							<span class="glbbwc-bundle__total-label"><?php esc_html_e( 'Regular total', 'growthlab-bundle-builder-for-woocommerce' ); ?></span>
							<del class="glbbwc-bundle__regular-value"></del>
						</span>
						<span class="glbbwc-bundle__total">
							<span class="glbbwc-bundle__total-label"><?php esc_html_e( 'Bundle price', 'growthlab-bundle-builder-for-woocommerce' ); ?></span>
							<span class="glbbwc-bundle__total-value"><?php echo $bundle->has_dynamic_price() ? '&mdash;' : wp_kses_post( wc_price( $bundle->get_price() ) ); ?></span>
						</span>
						<span class="glbbwc-bundle__saving" hidden>
							<span class="glbbwc-bundle__total-label"><?php esc_html_e( 'You save', 'growthlab-bundle-builder-for-woocommerce' ); ?></span>
							<strong class="glbbwc-bundle__saving-value"></strong>
						</span>
					</div>
				</div>
				<p class="glbbwc-bundle__reason" id="<?php echo esc_attr( $uid . '-reason' ); ?>"></p>
				<button type="button" class="glbbwc-bundle__submit button alt wp-element-button" disabled aria-describedby="<?php echo esc_attr( $uid . '-reason' ); ?>">
					<?php echo esc_html( $edit ? __( 'Update bundle', 'growthlab-bundle-builder-for-woocommerce' ) : __( 'Add Bundle to Cart', 'growthlab-bundle-builder-for-woocommerce' ) ); ?>
				</button>
			</div>

			<?php
			/**
			 * Fires after the bundle picker has been rendered.
			 *
			 * @since 1.0.0
			 *
			 * @param GLBBWC_Bundle $bundle Bundle instance.
			 */
			do_action( 'glbbwc_after_bundle_picker', $bundle );
			?>
		</div>
		<?php

		/**
		 * Filter the rendered bundle picker markup.
		 *
		 * @since 1.0.0
		 *
		 * @param string        $html   Picker markup.
		 * @param GLBBWC_Bundle $bundle Bundle instance.
		 */
		return apply_filters( 'glbbwc_bundle_picker_html', (string) ob_get_clean(), $bundle );
	}

	/**
	 * Server-rendered progress text, matching what the script shows.
	 *
	 * @since 1.3.0
	 *
	 * @param int $picked Picks made.
	 * @param int $min    Minimum picks.
	 * @param int $max    Maximum picks.
	 *
	 * @return string
	 */
	protected function describe_progress( $picked, $min, $max ) {
		if ( $min === $max ) {
			/* translators: 1: number picked, 2: number required. */
			return sprintf( __( '%1$d of %2$d picked', 'growthlab-bundle-builder-for-woocommerce' ), $picked, $max );
		}

		if ( 0 === $min ) {
			/* translators: 1: number picked, 2: maximum. */
			return sprintf( __( '%1$d picked (optional, up to %2$d)', 'growthlab-bundle-builder-for-woocommerce' ), $picked, $max );
		}

		/* translators: 1: number picked, 2: minimum, 3: maximum. */
		return sprintf( __( '%1$d picked (choose %2$d–%3$d)', 'growthlab-bundle-builder-for-woocommerce' ), $picked, $min, $max );
	}

	/**
	 * Render one product tile.
	 *
	 * Simple products are a single toggle button. Variable products show their
	 * attribute choices as radio groups (styled as buttons) plus an "Add to
	 * bundle" button; the script disables options with no in-stock variation.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product  Product.
	 * @param string     $slot_uid Unique ID prefix for the slot.
	 *
	 * @return void
	 */
	protected function render_tile( WC_Product $product, $slot_uid ) {
		$is_variable = $product->is_type( 'variable' );
		$tile_uid    = $slot_uid . '-p' . $product->get_id();
		?>
		<li
			class="glbbwc-product <?php echo esc_attr( $is_variable ? 'glbbwc-product--variable' : 'glbbwc-product--simple' ); ?>"
			data-product-id="<?php echo esc_attr( (string) $product->get_id() ); ?>"
		>
			<div class="glbbwc-product__card">
				<?php if ( ! $is_variable ) : ?>
					<button type="button" class="glbbwc-product__toggle" aria-pressed="false" id="<?php echo esc_attr( $tile_uid ); ?>">
						<?php $this->render_tile_summary( $product ); ?>
					</button>
				<?php else : ?>
					<div class="glbbwc-product__toggle glbbwc-product__toggle--static" id="<?php echo esc_attr( $tile_uid ); ?>">
						<?php $this->render_tile_summary( $product ); ?>
					</div>

					<div class="glbbwc-product__options">
						<?php foreach ( $this->get_attribute_options( $product ) as $attribute ) : ?>
							<fieldset class="glbbwc-attr" data-attribute="<?php echo esc_attr( $attribute['key'] ); ?>">
								<legend class="glbbwc-attr__label"><?php echo esc_html( $attribute['label'] ); ?></legend>
								<div class="glbbwc-attr__options">
									<?php foreach ( $attribute['options'] as $option ) : ?>
										<label class="glbbwc-attr__option">
											<input
												type="radio"
												name="<?php echo esc_attr( $tile_uid . '-' . $attribute['key'] ); ?>"
												value="<?php echo esc_attr( $option['value'] ); ?>"
											/>
											<span class="glbbwc-attr__text"><?php echo esc_html( $option['label'] ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
							</fieldset>
						<?php endforeach; ?>

						<p class="glbbwc-product__stock" id="<?php echo esc_attr( $tile_uid . '-stock' ); ?>" aria-live="polite"></p>

						<button type="button" class="glbbwc-product__add button wp-element-button" aria-describedby="<?php echo esc_attr( $tile_uid . '-stock' ); ?>" disabled>
							<?php esc_html_e( 'Add to bundle', 'growthlab-bundle-builder-for-woocommerce' ); ?>
						</button>
					</div>
				<?php endif; ?>

				<ul class="glbbwc-product__picked" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: product name. */ __( 'Picked from %s', 'growthlab-bundle-builder-for-woocommerce' ), $product->get_name() ) ); ?>"></ul>
			</div>
		</li>
		<?php
	}

	/**
	 * Image, name and price shared by both tile kinds.
	 *
	 * @since 1.3.0
	 *
	 * @param WC_Product $product Product.
	 *
	 * @return void
	 */
	protected function render_tile_summary( WC_Product $product ) {
		?>
		<span class="glbbwc-product__media">
			<?php // Decorative: the name follows, so the image must not prefix it ("Placeholder Chinos"). ?>
			<?php echo wp_kses_post( $product->get_image( 'woocommerce_thumbnail', array( 'alt' => '' ) ) ); ?>
			<span class="glbbwc-product__check" aria-hidden="true"></span>
		</span>
		<span class="glbbwc-product__title"><?php echo esc_html( $product->get_name() ); ?></span>
		<span class="glbbwc-product__price"><?php echo wp_kses_post( $product->get_price_html() ); ?></span>
		<?php
	}

	/**
	 * Render a standalone notice block.
	 *
	 * @param string $message Notice text.
	 *
	 * @return string
	 */
	protected function notice( $message ) {
		return sprintf( '<p class="glbbwc-notice">%s</p>', esc_html( $message ) );
	}
}
