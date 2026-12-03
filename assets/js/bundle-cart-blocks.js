/**
 * GrowthLab Bundle Builder for WooCommerce — block Cart helper.
 *
 * The block Cart renders a bundle as one line with its picks listed beneath
 * (Store API item data), exactly like the classic cart. This script only adds
 * what the block Cart has no slot for: a class to style bundle lines as a group
 * and an explicit "Edit bundle" link. Both are recognised from the line's
 * permalink, which the server points at the picker's edit view.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

( function () {
	'use strict';

	var params = window.glbbwcCartParams || {};
	var editQuery = params.editQuery || 'glbbwc_edit';
	var marker = editQuery + '=';

	/**
	 * Whether a URL is a bundle edit link.
	 *
	 * @param {string} url URL.
	 * @return {boolean} True for bundle lines.
	 */
	function isBundleUrl( url ) {
		return typeof url === 'string' && url.indexOf( marker ) !== -1;
	}

	var checkout = window.wc && window.wc.blocksCheckout;

	if ( checkout && typeof checkout.registerCheckoutFilters === 'function' ) {
		checkout.registerCheckoutFilters( 'glbbwc', {
			cartItemClass: function ( value, extensions, args ) {
				var item = args && args.cartItem;

				return item && isBundleUrl( item.permalink ) ? ( value ? value + ' ' : '' ) + 'glbbwc-cart-bundle' : value;
			}
		} );
	}

	/**
	 * Add an "Edit bundle" link under every bundle line that lacks one.
	 *
	 * Re-run on every DOM change, because the Cart block re-renders lines
	 * whenever quantities or totals change.
	 */
	function decorate() {
		var links = document.querySelectorAll( '.wc-block-cart-items__row a.wc-block-components-product-name' );

		Array.prototype.forEach.call( links, function ( link ) {
			if ( ! isBundleUrl( link.getAttribute( 'href' ) ) ) {
				return;
			}

			var row = link.closest( '.wc-block-cart-items__row' );

			if ( ! row || row.querySelector( '.glbbwc-edit-bundle' ) ) {
				return;
			}

			row.classList.add( 'glbbwc-cart-bundle' );

			var wrap = document.createElement( 'div' );
			var edit = document.createElement( 'a' );

			wrap.className = 'glbbwc-edit-bundle';
			edit.href = link.getAttribute( 'href' );
			edit.textContent = params.editLabel || 'Edit bundle';

			wrap.appendChild( edit );

			var anchor = row.querySelector( '.wc-block-components-product-metadata' ) || link;

			anchor.parentNode.insertBefore( wrap, anchor.nextSibling );
		} );
	}

	var scheduled = false;

	function schedule() {
		if ( scheduled ) {
			return;
		}

		scheduled = true;

		window.requestAnimationFrame( function () {
			scheduled = false;
			decorate();
		} );
	}

	function start() {
		decorate();

		if ( window.MutationObserver ) {
			new window.MutationObserver( schedule ).observe( document.body, { childList: true, subtree: true } );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )();
