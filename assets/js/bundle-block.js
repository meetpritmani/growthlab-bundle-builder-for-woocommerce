/**
 * GrowthLab Bundle Builder for WooCommerce — "GrowthLab Bundle" block editor.
 *
 * Plain JavaScript on the globals WordPress ships, so there is no build step.
 * The block is dynamic: the preview comes from the server through
 * ServerSideRender, rendered by the same code as the [glbbwc_bundle] shortcode.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element ) {
		return;
	}

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var components = wp.components;
	var blockEditor = wp.blockEditor;
	var ServerSideRender = wp.serverSideRender;
	var data = window.glbbwcBlockData || { bundles: [], newUrl: '' };

	/**
	 * Options for the bundle dropdown.
	 *
	 * @return {Array} SelectControl options.
	 */
	function bundleOptions() {
		return [ { label: __( '— Select a bundle —', 'growthlab-bundle-builder-for-woocommerce' ), value: '0' } ].concat(
			( data.bundles || [] ).map( function ( bundle ) {
				return { label: bundle.title, value: String( bundle.id ) };
			} )
		);
	}

	/**
	 * The bundle dropdown, shared by the sidebar and the placeholder.
	 *
	 * @param {Object} props Block props.
	 * @return {Object} Element.
	 */
	function bundleSelect( props ) {
		return el( components.SelectControl, {
			label: __( 'Bundle', 'growthlab-bundle-builder-for-woocommerce' ),
			value: String( props.attributes.bundleId || 0 ),
			options: bundleOptions(),
			onChange: function ( value ) {
				props.setAttributes( { bundleId: parseInt( value, 10 ) || 0 } );
			},
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true
		} );
	}

	wp.blocks.registerBlockType( 'glbbwc/bundle', {
		edit: function ( props ) {
			var blockProps = blockEditor.useBlockProps();
			var hasBundles = ( data.bundles || [] ).length > 0;
			var body;

			var inspector = el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __( 'Bundle settings', 'growthlab-bundle-builder-for-woocommerce' ), initialOpen: true },
					bundleSelect( props )
				)
			);

			if ( ! props.attributes.bundleId ) {
				body = el(
					components.Placeholder,
					{
						icon: 'products',
						label: __( 'GrowthLab Bundle', 'growthlab-bundle-builder-for-woocommerce' ),
						instructions: hasBundles
							? __( 'Choose which bundle picker to show.', 'growthlab-bundle-builder-for-woocommerce' )
							: __( 'No published bundles yet. Create one under WooCommerce → Bundles.', 'growthlab-bundle-builder-for-woocommerce' )
					},
					hasBundles
						? bundleSelect( props )
						: data.newUrl
							? el( components.Button, { variant: 'secondary', href: data.newUrl }, __( 'Create a bundle', 'growthlab-bundle-builder-for-woocommerce' ) )
							: null
				);
			} else {
				// Disabled: the live picker script does not run inside the editor.
				body = el(
					components.Disabled,
					null,
					el( ServerSideRender, { block: 'glbbwc/bundle', attributes: props.attributes } )
				);
			}

			return el( 'div', blockProps, inspector, body );
		},

		save: function () {
			return null;
		}
	} );
} )( window.wp );
