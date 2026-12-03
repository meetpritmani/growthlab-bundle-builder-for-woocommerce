<?php
/**
 * GrowthLab Bundle block.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * A dynamic block that renders a bundle picker.
 *
 * Rendered on the server by exactly the same code as the `[glbbwc_bundle]`
 * shortcode, so the block, the shortcode and the bundle page can never drift
 * apart. The editor script is plain JavaScript using the globals WordPress
 * already ships — no build step, matching the rest of the plugin.
 *
 * @since 1.3.0
 */
class GLBBWC_Block {

	/**
	 * Registered block name.
	 */
	const BLOCK_NAME = 'glbbwc/bundle';

	/**
	 * Editor script handle.
	 */
	const EDITOR_SCRIPT = 'glbbwc-bundle-block-editor';

	/**
	 * Single instance.
	 *
	 * @var GLBBWC_Block|null
	 */
	protected static $instance = null;

	/**
	 * Retrieve the singleton instance.
	 *
	 * @return GLBBWC_Block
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
		// After GLBBWC_Frontend registers the stylesheet the block uses in the editor.
		add_action( 'init', array( $this, 'register' ), 20 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_data' ) );
	}

	/**
	 * Register the editor script and the block.
	 *
	 * @return void
	 */
	public function register() {
		wp_register_script(
			self::EDITOR_SCRIPT,
			GLBBWC_PLUGIN_URL . 'assets/js/bundle-block.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n' ),
			GLBBWC_Plugin::asset_version( 'assets/js/bundle-block.js' ),
			true
		);

		wp_set_script_translations( self::EDITOR_SCRIPT, 'growthlab-bundle-builder-for-woocommerce' );

		register_block_type(
			GLBBWC_PLUGIN_DIR . 'blocks/bundle',
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);

		$this->register_single_template();
	}

	/**
	 * Give block themes a purpose-built bundle page template.
	 *
	 * Without one, a block theme falls back to its generic single-post template,
	 * which prints post-only details such as "Written by … in …" above the
	 * picker. A theme that ships its own `single-glbbwc_bundle.html` still wins,
	 * and the template can be edited in the Site Editor like any other.
	 *
	 * Requires WordPress 6.7 (`register_block_template()`); older versions keep
	 * the theme's single template, exactly as 1.2 did.
	 *
	 * @return void
	 */
	protected function register_single_template() {
		if ( ! function_exists( 'register_block_template' ) ) {
			return;
		}

		register_block_template(
			'growthlab-bundle-builder-for-woocommerce//single-glbbwc_bundle',
			array(
				'title'       => __( 'Single Bundle', 'growthlab-bundle-builder-for-woocommerce' ),
				'description' => __( 'Displays a GrowthLab bundle with its picker.', 'growthlab-bundle-builder-for-woocommerce' ),
				'post_types'  => array( GLBBWC_Bundle::POST_TYPE ),
				'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->
<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} -->
<main class="wp-block-group"><!-- wp:post-title {"level":1} /-->
<!-- wp:post-featured-image /-->
<!-- wp:post-content {"layout":{"type":"constrained"}} /--></main>
<!-- /wp:group -->
<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
			)
		);
	}

	/**
	 * Hand the editor the list of bundles to choose from.
	 *
	 * Bundles are not exposed over the REST API (their editor is the classic
	 * screen), so the list is printed with the script instead.
	 *
	 * @return void
	 */
	public function editor_data() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$bundles = array();

		$posts = get_posts(
			array(
				'post_type'      => GLBBWC_Bundle::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Editor-only list of bundle titles, fields-light; stores rarely approach this.
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		foreach ( $posts as $post ) {
			$bundle = GLBBWC_Bundle::get( $post );

			if ( ! $bundle ) {
				continue;
			}

			$title = '' !== $bundle->get_title() ? $bundle->get_title() : sprintf( /* translators: %d: bundle ID. */ __( 'Bundle #%d', 'growthlab-bundle-builder-for-woocommerce' ), $bundle->get_id() );

			$bundles[] = array(
				'id'    => $bundle->get_id(),
				'title' => $bundle->is_active() ? $title : sprintf( /* translators: %s: bundle title. */ __( '%s (inactive)', 'growthlab-bundle-builder-for-woocommerce' ), $title ),
			);
		}

		wp_add_inline_script(
			self::EDITOR_SCRIPT,
			'window.glbbwcBlockData = ' . wp_json_encode(
				array(
					'bundles' => $bundles,
					'newUrl'  => current_user_can( 'manage_woocommerce' ) ? admin_url( 'post-new.php?post_type=' . GLBBWC_Bundle::POST_TYPE ) : '',
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Render the block on the server.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return string
	 */
	public function render( $attributes ) {
		$bundle_id = isset( $attributes['bundleId'] ) ? absint( $attributes['bundleId'] ) : 0;

		if ( ! $bundle_id ) {
			return '';
		}

		return sprintf(
			'<div %1$s>%2$s</div>',
			get_block_wrapper_attributes( array( 'class' => 'glbbwc-bundle-block' ) ),
			GLBBWC_Frontend::instance()->shortcode( array( 'id' => $bundle_id ) )
		);
	}
}
