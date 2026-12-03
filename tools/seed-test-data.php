<?php
/**
 * Seed a test store for GrowthLab Bundle Builder 1.3.0.
 *
 * Development tool — excluded from the release zip. Run from Local's site shell:
 *
 *     wp eval-file wp-content/plugins/growthlab-bundle-builder-for-woocommerce/tools/seed-test-data.php
 *
 * Safe to run any number of times. Everything is found by a stable key (SKU,
 * slug, coupon code or a seed meta key) and *reset* to the state below, so a
 * second run also restores stock levels and bundle settings after testing.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions -- CLI tool.

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'GLBBWC_Bundle' ) ) {
	WP_CLI::error( 'WooCommerce and GrowthLab Bundle Builder must both be active.' );
}

/**
 * Log a line.
 *
 * @param string $message Message.
 */
function glbbwc_seed_log( $message ) {
	WP_CLI::log( $message );
}

/**
 * First administrator, used as the author of seeded content.
 *
 * @return int User ID.
 */
function glbbwc_seed_author() {
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);

	return $admins ? (int) $admins[0] : 0;
}

/**
 * Find or create a product category.
 *
 * @param string $name Name (the slug is `glb-{name}`).
 * @return int Term ID.
 */
function glbbwc_seed_category( $name ) {
	// A dedicated slug keeps WooCommerce's sample "Accessories" (and its products) out of the test bundles.
	$slug = 'glb-' . sanitize_title( $name );
	$term = get_term_by( 'slug', $slug, 'product_cat' );

	if ( $term ) {
		return (int) $term->term_id;
	}

	$created = wp_insert_term( $name, 'product_cat', array( 'slug' => $slug ) );

	if ( is_wp_error( $created ) ) {
		WP_CLI::error( $created->get_error_message() );
	}

	return (int) $created['term_id'];
}

/**
 * Find or create a global attribute with terms.
 *
 * @param string   $name  Attribute name.
 * @param string[] $terms Term names.
 * @return array{id:int,taxonomy:string,terms:array<string,int>}
 */
function glbbwc_seed_attribute( $name, array $terms ) {
	$slug     = sanitize_title( $name );
	$taxonomy = wc_attribute_taxonomy_name( $slug );
	$id       = wc_attribute_taxonomy_id_by_name( $slug );

	if ( ! $id ) {
		$id = wc_create_attribute(
			array(
				'name'         => $name,
				'slug'         => $slug,
				'type'         => 'select',
				'order_by'     => 'menu_order',
				'has_archives' => false,
			)
		);

		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
	}

	// A new attribute's taxonomy is only registered on the next request.
	if ( ! taxonomy_exists( $taxonomy ) ) {
		register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false ) );
	}

	$ids = array();

	foreach ( $terms as $order => $term_name ) {
		$term = get_term_by( 'name', $term_name, $taxonomy );

		if ( ! $term ) {
			$created = wp_insert_term( $term_name, $taxonomy, array( 'slug' => sanitize_title( $term_name ) ) );
			$term_id = is_wp_error( $created ) ? 0 : (int) $created['term_id'];
		} else {
			$term_id = (int) $term->term_id;
		}

		if ( $term_id ) {
			update_term_meta( $term_id, 'order', $order );
			$ids[ sanitize_title( $term_name ) ] = $term_id;
		}
	}

	return array(
		'id'       => (int) $id,
		'taxonomy' => $taxonomy,
		'terms'    => $ids,
	);
}

/**
 * Load a product by SKU, or a new object of the given class.
 *
 * @param string $sku   SKU.
 * @param string $class_name Product class.
 * @return WC_Product
 */
function glbbwc_seed_product_object( $sku, $class_name ) {
	$id = wc_get_product_id_by_sku( $sku );

	if ( $id ) {
		$product = wc_get_product( $id );

		if ( $product instanceof $class_name ) {
			return $product;
		}

		// Wrong type from an older run: start again cleanly.
		wp_delete_post( $id, true );
	}

	$product = new $class_name();
	$product->set_sku( $sku );

	return $product;
}

/**
 * Find or generate a labelled, solid-colour product image.
 *
 * Lets the tester see images change per variation without any real photos.
 * Needs PHP's GD extension; returns 0 (no image) without it.
 *
 * @param string $key   Stable key.
 * @param string $label Text drawn on the image.
 * @param int[]  $rgb   Background colour.
 * @return int Attachment ID, or 0.
 */
function glbbwc_seed_image( $key, $label, array $rgb ) {
	$existing = get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'meta_key'       => '_glbbwc_seed_image', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);

	if ( $existing ) {
		return (int) $existing[0];
	}

	if ( ! function_exists( 'imagecreatetruecolor' ) ) {
		return 0;
	}

	// Draw small, then scale up, so the built-in GD font is big enough to read.
	$small = imagecreatetruecolor( 160, 160 );
	imagefill( $small, 0, 0, imagecolorallocate( $small, $rgb[0], $rgb[1], $rgb[2] ) );
	$white = imagecolorallocate( $small, 255, 255, 255 );
	$lines = explode( "\n", wordwrap( $label, 18, "\n", true ) );
	$top   = (int) ( ( 160 - count( $lines ) * 18 ) / 2 );

	foreach ( $lines as $index => $line ) {
		imagestring( $small, 5, (int) ( ( 160 - strlen( $line ) * 9 ) / 2 ), $top + $index * 18, $line, $white );
	}

	$image = imagecreatetruecolor( 640, 640 );
	imagecopyresized( $image, $small, 0, 0, 0, 0, 640, 640, 160, 160 );

	ob_start();
	imagepng( $image );
	$png = ob_get_clean();

	imagedestroy( $small );
	imagedestroy( $image );

	$upload = wp_upload_bits( 'glbbwc-seed-' . sanitize_title( $key ) . '.png', null, $png );

	if ( ! empty( $upload['error'] ) ) {
		return 0;
	}

	$attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => $label,
			'post_status'    => 'inherit',
		),
		$upload['file']
	);

	require_once ABSPATH . 'wp-admin/includes/image.php';

	wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
	update_post_meta( $attachment_id, '_glbbwc_seed_image', $key );

	return (int) $attachment_id;
}

/**
 * Background colour for a category's images.
 *
 * @param int $category Category ID.
 * @return int[]
 */
function glbbwc_seed_colour( $category ) {
	$term = get_term( $category, 'product_cat' );
	$slug = $term instanceof WP_Term ? $term->slug : '';

	$colours = array(
		'glb-tops'        => array( 52, 92, 150 ),
		'glb-bottoms'     => array( 46, 125, 50 ),
		'glb-accessories' => array( 191, 110, 20 ),
	);

	return isset( $colours[ $slug ] ) ? $colours[ $slug ] : array( 90, 90, 90 );
}

/**
 * Create or reset a simple product.
 *
 * @param string   $sku      SKU.
 * @param string   $name     Name.
 * @param float    $price    Regular price.
 * @param int      $category Category ID.
 * @param int|null $stock    Stock quantity (0 = out of stock), or null for unmanaged.
 * @return int Product ID.
 */
function glbbwc_seed_simple( $sku, $name, $price, $category, $stock ) {
	$product = glbbwc_seed_product_object( $sku, 'WC_Product_Simple' );

	$product->set_image_id( glbbwc_seed_image( $sku, $name, glbbwc_seed_colour( $category ) ) );
	$product->set_name( $name );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'visible' );
	$product->set_regular_price( (string) $price );
	$product->set_sale_price( '' );
	$product->set_category_ids( array( $category ) );
	$product->set_short_description( 'Seeded test product for GrowthLab Bundle Builder.' );

	if ( null === $stock ) {
		$product->set_manage_stock( false );
		$product->set_stock_status( 'instock' );
	} else {
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock );
		$product->set_backorders( 'no' );
		$product->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );
	}

	return (int) $product->save();
}

/**
 * Create or reset a variable product with Size × Colour variations.
 *
 * @param string $sku        SKU.
 * @param string $name       Name.
 * @param float  $price      Default variation price.
 * @param int    $category   Category ID.
 * @param array  $size       Size attribute (from glbbwc_seed_attribute()).
 * @param array  $colour     Colour attribute.
 * @param array  $overrides  `size-colour` => array( 'stock' => int, 'price' => float ).
 * @return int Product ID.
 */
function glbbwc_seed_variable( $sku, $name, $price, $category, array $size, array $colour, array $overrides ) {
	$product = glbbwc_seed_product_object( $sku, 'WC_Product_Variable' );

	$attributes = array();

	foreach ( array( $size, $colour ) as $position => $definition ) {
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( $definition['id'] );
		$attribute->set_name( $definition['taxonomy'] );
		$attribute->set_options( array_values( $definition['terms'] ) );
		$attribute->set_position( $position );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$attributes[] = $attribute;
	}

	$product->set_image_id( glbbwc_seed_image( $sku, $name, glbbwc_seed_colour( $category ) ) );
	$product->set_name( $name );
	$product->set_status( 'publish' );
	$product->set_catalog_visibility( 'visible' );
	$product->set_category_ids( array( $category ) );
	$product->set_attributes( $attributes );
	$product->set_manage_stock( false );
	$product->set_short_description( 'Seeded variable test product for GrowthLab Bundle Builder.' );

	$product_id = (int) $product->save();

	foreach ( array_keys( $size['terms'] ) as $size_slug ) {
		foreach ( array_keys( $colour['terms'] ) as $colour_slug ) {
			$key           = $size_slug . '-' . $colour_slug;
			$variation_sku = $sku . '-' . strtoupper( $key );
			$variation     = glbbwc_seed_product_object( $variation_sku, 'WC_Product_Variation' );
			$settings      = isset( $overrides[ $key ] ) ? $overrides[ $key ] : array();
			$stock         = isset( $settings['stock'] ) ? (int) $settings['stock'] : 10;

			// Each variation gets its own image in its colour, so image swaps are visible.
			$variation_rgb = 'red' === $colour_slug ? array( 183, 28, 28 ) : array( 21, 101, 192 );

			$variation->set_image_id( glbbwc_seed_image( $variation_sku, $name . ' ' . strtoupper( $size_slug ) . ' ' . ucfirst( $colour_slug ), $variation_rgb ) );
			$variation->set_parent_id( $product_id );
			$variation->set_status( 'publish' );
			$variation->set_attributes(
				array(
					$size['taxonomy']   => $size_slug,
					$colour['taxonomy'] => $colour_slug,
				)
			);
			$variation->set_regular_price( (string) ( isset( $settings['price'] ) ? $settings['price'] : $price ) );
			$variation->set_manage_stock( true );
			$variation->set_stock_quantity( $stock );
			$variation->set_backorders( 'no' );
			$variation->set_stock_status( $stock > 0 ? 'instock' : 'outofstock' );
			$variation->save();
		}
	}

	WC_Product_Variable::sync( $product_id );
	wc_delete_product_transients( $product_id );

	return $product_id;
}

/**
 * Create or reset a bundle, saved the same way the admin screen saves one.
 *
 * @param string $key      Stable seed key.
 * @param string $title    Title.
 * @param string $content  Description.
 * @param string $mode     Pricing mode.
 * @param float  $price    Fixed price (fixed mode).
 * @param float  $discount Percentage or amount (percent / fixed_off modes).
 * @param array  $slots    Slots: categories, min, max, repeat.
 * @param string $status   Post status.
 * @return int Bundle ID.
 */
function glbbwc_seed_bundle( $key, $title, $content, $mode, $price, $discount, array $slots, $status = 'publish' ) {
	$existing = get_posts(
		array(
			'post_type'      => GLBBWC_Bundle::POST_TYPE,
			'post_status'    => 'any',
			'meta_key'       => '_glbbwc_seed_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);

	$postarr = array(
		'post_type'    => GLBBWC_Bundle::POST_TYPE,
		'post_status'  => $status,
		'post_title'   => $title,
		'post_author'  => glbbwc_seed_author(),
		// Readable slugs, without the currency sign the titles contain.
		'post_name'    => sanitize_title( str_replace( '₹', '', $title ) ),
		'post_content' => $content,
		'post_excerpt' => $content,
	);

	if ( $existing ) {
		$postarr['ID'] = (int) $existing[0];
		$bundle_id     = wp_update_post( $postarr );
	} else {
		$bundle_id = wp_insert_post( $postarr );
	}

	$stored     = array();
	$categories = array();
	$count      = 0;

	foreach ( array_values( $slots ) as $index => $slot ) {
		$stored[]   = array(
			'id'         => 'slot-' . $index,
			'categories' => $slot['categories'],
			'min'        => $slot['min'],
			'max'        => $slot['max'],
			'repeat'     => $slot['repeat'],
			'count'      => $slot['max'],
		);
		$categories = array_merge( $categories, $slot['categories'] );
		$count     += $slot['max'];
	}

	update_post_meta( $bundle_id, '_glbbwc_seed_key', $key );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_SLOTS, $stored );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_CATEGORIES, array_values( array_unique( $categories ) ) );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_ITEM_COUNT, $count );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_PRICE, $price );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_PRICING_MODE, $mode );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_DISCOUNT, $discount );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_ACTIVE, 'yes' );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_CATALOG_VISIBLE, 'yes' );
	update_post_meta( $bundle_id, GLBBWC_Bundle::META_STOCK_LIMIT, '' );

	$bundle = GLBBWC_Bundle::get( $bundle_id );
	$bundle->sync_product();

	return (int) $bundle_id;
}

/**
 * Create or reset a page by slug.
 *
 * @param string $slug    Slug.
 * @param string $title   Title.
 * @param string $content Content.
 * @return int Page ID.
 */
function glbbwc_seed_page( $slug, $title, $content ) {
	$page    = get_page_by_path( $slug, OBJECT, 'page' );
	$postarr = array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_author'  => glbbwc_seed_author(),
		'post_name'    => $slug,
		'post_title'   => $title,
		'post_content' => $content,
	);

	if ( $page ) {
		$postarr['ID'] = $page->ID;

		return (int) wp_update_post( $postarr );
	}

	return (int) wp_insert_post( $postarr );
}

/**
 * Seed everything.
 *
 * @return void
 */
function glbbwc_seed_run() {
	/*
	 * ---------------------------------------------------------------------------
	 * Catalogue
	 * ---------------------------------------------------------------------------
	 */

	$tops        = glbbwc_seed_category( 'Tops' );
	$bottoms     = glbbwc_seed_category( 'Bottoms' );
	$accessories = glbbwc_seed_category( 'Accessories' );

	glbbwc_seed_log( "Categories: Tops #$tops, Bottoms #$bottoms, Accessories #$accessories" );

	$size   = glbbwc_seed_attribute( 'Size', array( 'S', 'M', 'L' ) );
	$colour = glbbwc_seed_attribute( 'Colour', array( 'Red', 'Blue' ) );

	$simple = array(
		array( 'GLB-TOP-1', 'Classic Tee', 399, $tops, 25 ),
		array( 'GLB-TOP-2', 'Linen Shirt', 899, $tops, 8 ),
		array( 'GLB-TOP-3', 'Polo Shirt', 599, $tops, null ),
		array( 'GLB-TOP-4', 'Tank Top (sold out)', 299, $tops, 0 ),
		array( 'GLB-BOT-1', 'Slim Jeans', 1299, $bottoms, 12 ),
		array( 'GLB-BOT-2', 'Chinos', 999, $bottoms, 3 ),
		array( 'GLB-BOT-3', 'Shorts', 599, $bottoms, 20 ),
		array( 'GLB-BOT-4', 'Joggers (sold out)', 799, $bottoms, 0 ),
		array( 'GLB-ACC-1', 'Cap', 299, $accessories, 30 ),
		array( 'GLB-ACC-2', 'Socks 3-Pack', 199, $accessories, 50 ),
		array( 'GLB-ACC-3', 'Leather Belt', 499, $accessories, 4 ),
		array( 'GLB-ACC-4', 'Wool Scarf (sold out)', 399, $accessories, 0 ),
	);

	foreach ( $simple as $row ) {
		$id = glbbwc_seed_simple( $row[0], $row[1], $row[2], $row[3], $row[4] );
		glbbwc_seed_log( sprintf( 'Simple product #%d %s (%s)', $id, $row[1], null === $row[4] ? 'stock not managed' : 'stock ' . $row[4] ) );
	}

	$graphic_tee = glbbwc_seed_variable(
		'GLB-TOP-VAR-1',
		'Graphic Tee',
		499,
		$tops,
		$size,
		$colour,
		array(
			'l-red'  => array( 'stock' => 0 ),   // Out of stock: shown disabled.
			's-blue' => array( 'stock' => 2 ),   // Low stock.
		)
	);
	glbbwc_seed_log( "Variable product #$graphic_tee Graphic Tee (L/Red out of stock, S/Blue stock 2)" );

	$hoodie = glbbwc_seed_variable(
		'GLB-TOP-VAR-2',
		'Hoodie',
		1299,
		$tops,
		$size,
		$colour,
		array(
			'l-red'  => array( 'price' => 1399 ),
			'l-blue' => array( 'price' => 1399 ),
			'm-blue' => array( 'stock' => 1 ),   // Low stock.
		)
	);
	glbbwc_seed_log( "Variable product #$hoodie Hoodie (L costs 1399, M/Blue stock 1)" );

	/*
	 * ---------------------------------------------------------------------------
	 * Bundles: one per pricing mode, each drawing on all three categories
	 * ---------------------------------------------------------------------------
	 */

	$bundles = array();

	$bundles['fixed'] = glbbwc_seed_bundle(
		'fixed',
		'Outfit Box — Any 3 for ₹999',
		'Fixed bundle price. One top, one bottom and one accessory for a flat ₹999.',
		GLBBWC_Bundle::PRICING_FIXED,
		999,
		0,
		array(
			array(
				'categories' => array( $tops ),
				'min'        => 1,
				'max'        => 1,
				'repeat'     => false,
			),
			array(
				'categories' => array( $bottoms ),
				'min'        => 1,
				'max'        => 1,
				'repeat'     => false,
			),
			array(
				'categories' => array( $accessories ),
				'min'        => 1,
				'max'        => 1,
				'repeat'     => false,
			),
		)
	);

	$bundles['percent'] = glbbwc_seed_bundle(
		'percent',
		'Mix & Match — 15% Off',
		'Percentage off. Pick 1–3 tops (repeats allowed), 1 bottom, and up to 2 optional accessories, all 15% off.',
		GLBBWC_Bundle::PRICING_PERCENT,
		0,
		15,
		array(
			array(
				'categories' => array( $tops ),
				'min'        => 1,
				'max'        => 3,
				'repeat'     => true,
			),
			array(
				'categories' => array( $bottoms ),
				'min'        => 1,
				'max'        => 1,
				'repeat'     => false,
			),
			array(
				'categories' => array( $accessories ),
				'min'        => 0,
				'max'        => 2,
				'repeat'     => false,
			),
		)
	);

	$bundles['fixed_off'] = glbbwc_seed_bundle(
		'fixed_off',
		'Weekend Set — ₹200 Off',
		'Fixed amount off. Exactly 2 tops, an optional bottom, and 1–2 accessories (repeats allowed), ₹200 off the total.',
		GLBBWC_Bundle::PRICING_FIXED_OFF,
		0,
		200,
		array(
			array(
				'categories' => array( $tops ),
				'min'        => 2,
				'max'        => 2,
				'repeat'     => false,
			),
			array(
				'categories' => array( $bottoms ),
				'min'        => 0,
				'max'        => 1,
				'repeat'     => false,
			),
			array(
				'categories' => array( $accessories ),
				'min'        => 1,
				'max'        => 2,
				'repeat'     => true,
			),
		)
	);

	$bundles['sum'] = glbbwc_seed_bundle(
		'sum',
		'Build Your Look — Sum of Items',
		'Sum of items. No discount: you pay each item\'s own price. 1–2 tops, 1 bottom, and an optional accessory.',
		GLBBWC_Bundle::PRICING_SUM,
		0,
		0,
		array(
			array(
				'categories' => array( $tops ),
				'min'        => 1,
				'max'        => 2,
				'repeat'     => false,
			),
			array(
				'categories' => array( $bottoms ),
				'min'        => 1,
				'max'        => 1,
				'repeat'     => false,
			),
			array(
				'categories' => array( $accessories ),
				'min'        => 0,
				'max'        => 1,
				'repeat'     => false,
			),
		)
	);

	// A draft bundle: must never be purchasable (shown via a shortcode page below).
	$draft_bundle = glbbwc_seed_bundle(
		'draft',
		'Draft Bundle — Not For Sale',
		'A draft bundle. Its picker must not render and it must not be purchasable.',
		GLBBWC_Bundle::PRICING_FIXED,
		1,
		0,
		array(
			array(
				'categories' => array( $tops ),
				'min'        => 1,
				'max'        => 1,
				'repeat'     => false,
			),
		),
		'draft'
	);
	glbbwc_seed_log( sprintf( 'Draft bundle #%d', $draft_bundle ) );

	// "Frequently Bundled With" partners on Classic Tee.
	update_post_meta( wc_get_product_id_by_sku( 'GLB-TOP-1' ), GLBBWC_Recommendations::META_KEY, array( wc_get_product_id_by_sku( 'GLB-BOT-1' ), wc_get_product_id_by_sku( 'GLB-ACC-1' ) ) );
	glbbwc_seed_log( 'Classic Tee recommends Slim Jeans and Cap: ' . get_permalink( wc_get_product_id_by_sku( 'GLB-TOP-1' ) ) );

	foreach ( $bundles as $mode => $bundle_id ) {
		glbbwc_seed_log( sprintf( 'Bundle #%d (%s): %s', $bundle_id, $mode, get_permalink( $bundle_id ) ) );
	}

	/*
	 * ---------------------------------------------------------------------------
	 * Pages, coupon, payment
	 * ---------------------------------------------------------------------------
	 */

	$shortcode_page = glbbwc_seed_page(
		'bundle-shortcode-test',
		'Bundle Shortcode Test',
		sprintf( "<!-- wp:paragraph -->\n<p>Picker rendered by the shortcode.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[glbbwc_bundle id=\"%d\"]\n<!-- /wp:shortcode -->", $bundles['percent'] )
	);

	$block_page = glbbwc_seed_page(
		'bundle-block-test',
		'Bundle Block Test',
		sprintf( "<!-- wp:paragraph -->\n<p>Picker rendered by the GrowthLab Bundle block.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:glbbwc/bundle {\"bundleId\":%d} /-->", $bundles['fixed_off'] )
	);

	$draft_page = glbbwc_seed_page(
		'draft-bundle-test',
		'Draft Bundle Test',
		sprintf(
			'<!-- wp:paragraph -->
<p>Shortcode for a draft bundle: it must say the bundle is not available.</p>
<!-- /wp:paragraph -->

<!-- wp:shortcode -->
[glbbwc_bundle id="%d"]
<!-- /wp:shortcode -->',
			$draft_bundle
		)
	);
	glbbwc_seed_log( 'Page: ' . get_permalink( $draft_page ) );

	// The store's real cart and checkout use the blocks; these exercise the classic shortcodes.
	$classic_cart     = glbbwc_seed_page( 'classic-cart-test', 'Classic Cart Test', '<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->' );
	$classic_checkout = glbbwc_seed_page( 'classic-checkout-test', 'Classic Checkout Test', '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' );

	glbbwc_seed_log( 'Page: ' . get_permalink( $shortcode_page ) );
	glbbwc_seed_log( 'Page: ' . get_permalink( $block_page ) );
	glbbwc_seed_log( 'Page: ' . get_permalink( $classic_cart ) );
	glbbwc_seed_log( 'Page: ' . get_permalink( $classic_checkout ) );

	$coupon_id = wc_get_coupon_id_by_code( 'test10' );
	$coupon    = new WC_Coupon( $coupon_id ? $coupon_id : 0 );

	$coupon->set_code( 'TEST10' );
	$coupon->set_discount_type( 'percent' );
	$coupon->set_amount( 10 );
	$coupon->set_individual_use( false );
	$coupon->set_usage_limit( 0 );
	$coupon->set_description( 'Seeded 10% test coupon.' );
	$coupon->save();

	glbbwc_seed_log( 'Coupon TEST10 (10% off) #' . $coupon->get_id() );

	$cod            = get_option( 'woocommerce_cod_settings', array() );
	$cod            = is_array( $cod ) ? $cod : array();
	$cod['enabled'] = 'yes';

	if ( empty( $cod['title'] ) ) {
		$cod['title'] = 'Cash on delivery';
	}

	update_option( 'woocommerce_cod_settings', $cod );

	glbbwc_seed_log( 'Cash on delivery enabled.' );

	WP_CLI::success( 'GrowthLab test data is ready.' );
}

glbbwc_seed_run();
