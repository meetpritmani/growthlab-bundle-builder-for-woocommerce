/**
 * GrowthLab Bundle Builder for WooCommerce — frontend picker.
 *
 * Vanilla JS, no dependencies. Each picker reads its own JSON configuration
 * (printed by GLBBWC_Frontend::render()) so several pickers can coexist on a
 * page.
 *
 * Since 1.3.0 a selection is a list of items per slot — product, optional
 * variation and attributes, and quantity — matching what the server stores.
 * The browser only ever *proposes* a selection: the server re-validates every
 * rule, price and stock level before anything reaches the cart.
 *
 * @package GrowthLab_Bundle_Builder_For_WooCommerce
 */

( function () {
	'use strict';

	var params = window.glbbwcParams || {};
	var i18n = params.i18n || {};
	var currency = params.currency || {};

	/**
	 * Minimal printf for the `%1$d` / `%2$s` / `%s` / `%d` placeholders we use.
	 *
	 * @param {string} template Template string.
	 * @param {Array}  args     Replacement values.
	 * @return {string} Formatted string.
	 */
	function format( template, args ) {
		var position = 0;

		return String( template || '' ).replace( /%(?:(\d+)\$)?[ds]/g, function ( match, index ) {
			var value = index ? args[ parseInt( index, 10 ) - 1 ] : args[ position++ ];

			return typeof value === 'undefined' ? match : value;
		} );
	}

	/**
	 * Store decimals, defaulting to 2.
	 *
	 * @return {number} Decimals.
	 */
	function decimals() {
		var value = parseInt( currency.decimals, 10 );

		return isNaN( value ) ? 2 : value;
	}

	/**
	 * Format an amount the way wc_price() does, from the store's settings.
	 *
	 * @param {number} amount Amount.
	 * @return {string} Formatted price.
	 */
	function money( amount ) {
		var places = decimals();
		var parts = Math.abs( amount ).toFixed( places ).split( '.' );
		var separator = currency.decimal || '.';

		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, currency.thousand || '' );

		var number = parts.length > 1 ? parts[ 0 ] + separator + parts[ 1 ] : parts[ 0 ];

		if ( currency.trimZeros && places > 0 && /^0+$/.test( parts[ 1 ] || '' ) ) {
			number = parts[ 0 ];
		}

		return ( amount < 0 ? '-' : '' ) + format( currency.format || '%1$s%2$s', [ currency.symbol || '', number ] );
	}

	/**
	 * Round to the store's decimals, as the server does.
	 *
	 * @param {number} amount Amount.
	 * @return {number} Rounded amount.
	 */
	function round( amount ) {
		var factor = Math.pow( 10, decimals() );

		return Math.round( amount * factor ) / factor;
	}

	/**
	 * Wire up a single bundle picker.
	 *
	 * @param {HTMLElement} root Bundle root element.
	 */
	function initBundle( root ) {
		if ( root.dataset.glbbwcReady === '1' ) {
			return;
		}

		var configNode = root.querySelector( '.glbbwc-bundle__config' );
		var config;

		try {
			config = JSON.parse( configNode ? configNode.textContent : '{}' );
		} catch ( e ) {
			return;
		}

		if ( ! config || ! config.slots ) {
			return;
		}

		root.dataset.glbbwcReady = '1';

		var products = config.products || {};
		var counter = root.querySelector( '.glbbwc-bundle__counter' );
		var progress = root.querySelector( '.glbbwc-bundle__progress' );
		var progressFill = root.querySelector( '.glbbwc-bundle__progress-fill' );
		var submit = root.querySelector( '.glbbwc-bundle__submit' );
		var reason = root.querySelector( '.glbbwc-bundle__reason' );
		var notices = root.querySelector( '.glbbwc-bundle__notices' );
		var announcer = root.querySelector( '.glbbwc-bundle__announcer' );
		var preview = root.querySelector( '.glbbwc-bundle__preview' );
		var previewList = preview ? preview.querySelector( '.glbbwc-bundle__preview-list' ) : null;
		var totals = {
			regularWrap: root.querySelector( '.glbbwc-bundle__regular' ),
			regular: root.querySelector( '.glbbwc-bundle__regular-value' ),
			price: root.querySelector( '.glbbwc-bundle__total-value' ),
			savingWrap: root.querySelector( '.glbbwc-bundle__saving' ),
			saving: root.querySelector( '.glbbwc-bundle__saving-value' )
		};
		var submitLabel = submit ? submit.textContent.trim() : '';
		var busy = false;
		var noticeTimer = null;

		// One record per slot, holding its rules, its tiles and its picked items.
		var slots = config.slots.map( function ( slotConfig ) {
			var element = root.querySelector( '.glbbwc-bundle__slot[data-slot-id="' + slotConfig.id + '"]' );

			return {
				id: slotConfig.id,
				label: slotConfig.label,
				min: parseInt( slotConfig.min, 10 ) || 0,
				max: parseInt( slotConfig.max, 10 ) || 0,
				repeat: !! slotConfig.repeat,
				element: element,
				counter: element ? element.querySelector( '.glbbwc-bundle__slot-counter' ) : null,
				tiles: [],
				items: []
			};
		} );

		/* ------------------------------------------------------------------
		 * Messages
		 * ------------------------------------------------------------------ */

		/**
		 * Replace the notice area contents.
		 *
		 * @param {Array}  messages List of messages.
		 * @param {string} type     Either 'error', 'info' or 'success'.
		 * @param {Object} action   Optional `{ url, label }` follow-up link.
		 */
		function setNotices( messages, type, action ) {
			if ( ! notices ) {
				return;
			}

			window.clearTimeout( noticeTimer );

			notices.innerHTML = '';
			notices.className = 'glbbwc-bundle__notices';

			if ( ! messages || ! messages.length ) {
				return;
			}

			notices.classList.add( 'glbbwc-bundle__notices--' + ( type || 'error' ) );

			var list = document.createElement( 'ul' );

			messages.forEach( function ( message ) {
				var item = document.createElement( 'li' );

				item.textContent = message;
				list.appendChild( item );
			} );

			// An optional follow-up link, e.g. "View cart" once a bundle has been
			// added and the shopper has been left on the picker.
			if ( action && action.url && action.label ) {
				var actionItem = document.createElement( 'li' );
				var link = document.createElement( 'a' );

				actionItem.className = 'glbbwc-bundle__notice-action';
				link.className = 'glbbwc-bundle__view-cart button';
				link.href = action.url;
				link.textContent = action.label;

				actionItem.appendChild( link );
				list.appendChild( actionItem );
			}

			// The notice sits in the sticky bar, so it must never take up the
			// screen for good: it can be dismissed, and a success notice
			// collapses on its own unless the shopper is reading or using it.
			var dismiss = document.createElement( 'button' );

			dismiss.type = 'button';
			dismiss.className = 'glbbwc-bundle__notice-dismiss';
			dismiss.setAttribute( 'aria-label', i18n.dismiss || 'Dismiss' );
			dismiss.textContent = '×';
			dismiss.addEventListener( 'click', function () {
				var hadFocus = notices.contains( document.activeElement );

				setNotices( [] );

				if ( hadFocus && submit ) {
					submit.focus();
				}
			} );

			notices.appendChild( dismiss );
			notices.appendChild( list );

			if ( 'success' === type ) {
				scheduleCollapse();
			}
		}

		/**
		 * Collapse a success notice after a while, unless it is in use.
		 */
		function scheduleCollapse() {
			window.clearTimeout( noticeTimer );

			noticeTimer = window.setTimeout( function () {
				var inUse = notices.matches( ':hover' ) || ( notices.contains( document.activeElement ) && document.activeElement !== notices );

				if ( inUse ) {
					scheduleCollapse();

					return;
				}

				var hadFocus = document.activeElement === notices;

				setNotices( [] );

				if ( hadFocus && submit ) {
					submit.focus( { preventScroll: true } );
				}
			}, 8000 );
		}

		/**
		 * Move focus to the notice in the summary bar, so keyboard and
		 * screen-reader users land on the result of what they just did.
		 */
		function focusNotices() {
			if ( notices && notices.children.length ) {
				notices.focus( { preventScroll: true } );
			}
		}

		/**
		 * Tell every kind of mini cart that the cart changed.
		 *
		 * The bundle is added through this plugin's endpoint rather than the
		 * Store API, so nothing refreshes on its own. Each event is the one a
		 * mini cart already listens for: the block mini cart (current and
		 * pre-Interactivity versions) and classic cart fragments.
		 *
		 * @param {Object} data Add-to-cart response.
		 */
		function refreshMiniCarts( data ) {
			try {
				window.dispatchEvent( new CustomEvent( 'wc-blocks_store_sync_required', { detail: { type: 'from_@wordpress/data' } } ) );
				document.body.dispatchEvent( new CustomEvent( 'wc-blocks_added_to_cart', { bubbles: true, cancelable: true, detail: { preserveCartData: false } } ) );

				if ( window.wp && window.wp.data && window.wp.data.dispatch && window.wp.data.select && window.wp.data.select( 'wc/store/cart' ) ) {
					window.wp.data.dispatch( 'wc/store/cart' ).invalidateResolutionForStore();
				}

				if ( window.jQuery && data.fragments ) {
					window.jQuery( document.body ).trigger( 'added_to_cart', [ data.fragments, data.cartHash ] );
				}
			} catch ( e ) {
				// A mini cart that cannot refresh shows the right count on the next page.
			}
		}

		/**
		 * Say something to screen-reader users without moving focus.
		 *
		 * @param {string} message Message.
		 */
		function announce( message ) {
			if ( ! announcer ) {
				return;
			}

			announcer.textContent = '';

			window.setTimeout( function () {
				announcer.textContent = message;
			}, 50 );
		}

		/* ------------------------------------------------------------------
		 * Selection model
		 * ------------------------------------------------------------------ */

		/**
		 * Picks in a slot, counting quantities.
		 *
		 * @param {Object} slot Slot record.
		 * @return {number} Count.
		 */
		function slotCount( slot ) {
			return slot.items.reduce( function ( carry, item ) {
				return carry + item.qty;
			}, 0 );
		}

		/**
		 * Picks across the bundle.
		 *
		 * @return {number} Count.
		 */
		function totalCount() {
			return slots.reduce( function ( carry, slot ) {
				return carry + slotCount( slot );
			}, 0 );
		}

		/**
		 * Stock-tracked unit for an item: the variation, or the product.
		 *
		 * @param {Object} item Item.
		 * @return {Object|null} Unit data with `price` and `max`.
		 */
		function unitFor( item ) {
			var product = products[ item.productId ];

			if ( ! product ) {
				return null;
			}

			if ( ! item.variationId ) {
				return product.type === 'simple' ? product : null;
			}

			for ( var i = 0; i < ( product.variations || [] ).length; i++ ) {
				if ( product.variations[ i ].id === item.variationId ) {
					return product.variations[ i ];
				}
			}

			return null;
		}

		/**
		 * Units of one product or variation already picked anywhere in the bundle.
		 *
		 * @param {number} productId   Product ID.
		 * @param {number} variationId Variation ID, or 0.
		 * @return {number} Units.
		 */
		function unitsPicked( productId, variationId ) {
			return slots.reduce( function ( carry, slot ) {
				return carry + slot.items.reduce( function ( sum, item ) {
					return item.productId === productId && item.variationId === variationId ? sum + item.qty : sum;
				}, 0 );
			}, 0 );
		}

		/**
		 * Whether another unit of this product/variation is still in stock.
		 *
		 * @param {Object} unit        Unit data.
		 * @param {number} productId   Product ID.
		 * @param {number} variationId Variation ID, or 0.
		 * @return {boolean} True when one more may be added.
		 */
		function hasStockForAnother( unit, productId, variationId ) {
			if ( ! unit || unit.inStock === false ) {
				return false;
			}

			return unit.max === null || typeof unit.max === 'undefined' || unitsPicked( productId, variationId ) < unit.max;
		}

		/**
		 * Chosen option names of an item, e.g. "M / Red".
		 *
		 * @param {Object} item Item.
		 * @return {string} Option names, or an empty string.
		 */
		function optionsLabel( item ) {
			var product = products[ item.productId ];
			var values = [];

			( ( product && product.attributes ) || [] ).forEach( function ( attribute ) {
				var value = item.attributes[ attribute.key ];

				attribute.options.forEach( function ( option ) {
					if ( option.value === value ) {
						values.push( option.label );
					}
				} );
			} );

			return values.join( ' / ' );
		}

		/**
		 * Display label for an item, e.g. "Classic Tee (M / Red)".
		 *
		 * @param {Object} item Item.
		 * @return {string} Label.
		 */
		function itemLabel( item ) {
			var product = products[ item.productId ];
			var name = product ? product.name : '';
			var options = optionsLabel( item );

			return options ? format( i18n.withOptions || '%1$s (%2$s)', [ name, options ] ) : name;
		}

		/**
		 * Totals for the current selection, in the cart's display basis.
		 *
		 * Mirrors GLBBWC_Bundle::calculate_price(); the cart recalculates on
		 * the server either way.
		 *
		 * @return {Object} `{ regular, price, saving }`.
		 */
		function computeTotals() {
			var regular = 0;

			slots.forEach( function ( slot ) {
				slot.items.forEach( function ( item ) {
					var unit = unitFor( item );

					if ( unit ) {
						regular += ( parseFloat( unit.price ) || 0 ) * item.qty;
					}
				} );
			} );

			regular = round( regular );

			var price;
			var discount = parseFloat( config.discount ) || 0;

			switch ( config.mode ) {
				case 'sum':
					price = regular;
					break;
				case 'percent':
					price = regular * ( 1 - Math.min( 100, discount ) / 100 );
					break;
				case 'fixed_off':
					price = Math.max( 0, regular - discount );
					break;
				default:
					price = parseFloat( config.fixedPrice ) || 0;
			}

			price = round( Math.max( 0, price ) );

			var ratio = parseFloat( config.taxRatio ) || 1;

			return {
				regular: round( regular * ratio ),
				price: round( price * ratio ),
				saving: round( Math.max( 0, regular - price ) * ratio )
			};
		}

		/* ------------------------------------------------------------------
		 * Tiles
		 * ------------------------------------------------------------------ */

		/**
		 * Build a small quantity stepper.
		 *
		 * @param {Object}   item     Item it controls.
		 * @param {Function} onChange Called with +1 or -1.
		 * @param {boolean}  canAdd   Whether "+" is allowed.
		 * @return {HTMLElement} Stepper element.
		 */
		function buildStepper( item, onChange, canAdd ) {
			var label = itemLabel( item );
			var wrap = document.createElement( 'span' );
			var minus = document.createElement( 'button' );
			var value = document.createElement( 'span' );
			var plus = document.createElement( 'button' );

			wrap.className = 'glbbwc-qty';
			wrap.setAttribute( 'role', 'group' );
			wrap.setAttribute( 'aria-label', format( i18n.quantityOf || 'Quantity of %s', [ label ] ) );

			minus.type = 'button';
			minus.className = 'glbbwc-qty__button glbbwc-qty__minus';
			minus.setAttribute( 'aria-label', format( i18n.decrease || 'Remove one %s', [ label ] ) );
			minus.textContent = '−';

			value.className = 'glbbwc-qty__value';
			value.textContent = String( item.qty );

			plus.type = 'button';
			plus.className = 'glbbwc-qty__button glbbwc-qty__plus';
			plus.setAttribute( 'aria-label', format( i18n.increase || 'Add another %s', [ label ] ) );
			plus.textContent = '+';
			plus.disabled = ! canAdd;

			minus.addEventListener( 'click', function () {
				onChange( -1 );
			} );
			plus.addEventListener( 'click', function () {
				onChange( 1 );
			} );

			wrap.appendChild( minus );
			wrap.appendChild( value );
			wrap.appendChild( plus );

			return wrap;
		}

		/**
		 * Controller for one product tile within one slot.
		 *
		 * @param {Object}      slot    Slot record.
		 * @param {HTMLElement} element Tile element.
		 * @return {Object|null} Tile record.
		 */
		function createTile( slot, element ) {
			var productId = parseInt( element.dataset.productId, 10 );
			var product = products[ productId ];

			if ( ! product ) {
				return null;
			}

			var tile = {
				productId: productId,
				product: product,
				element: element,
				toggle: element.querySelector( 'button.glbbwc-product__toggle' ),
				picked: element.querySelector( '.glbbwc-product__picked' ),
				addButton: element.querySelector( '.glbbwc-product__add' ),
				stock: element.querySelector( '.glbbwc-product__stock' ),
				priceNode: element.querySelector( '.glbbwc-product__price' ),
				image: element.querySelector( '.glbbwc-product__media img' ),
				fieldsets: Array.prototype.slice.call( element.querySelectorAll( '.glbbwc-attr' ) )
			};

			tile.originalPrice = tile.priceNode ? tile.priceNode.innerHTML : '';

			if ( tile.image ) {
				tile.originalImage = {
					src: tile.image.getAttribute( 'src' ),
					srcset: tile.image.getAttribute( 'srcset' ),
					sizes: tile.image.getAttribute( 'sizes' )
				};
			}

			if ( tile.toggle ) {
				tile.toggle.addEventListener( 'click', function ( event ) {
					event.preventDefault();
					toggleSimple( slot, tile );
				} );
			}

			tile.fieldsets.forEach( function ( fieldset ) {
				fieldset.addEventListener( 'change', function () {
					refresh();
				} );
			} );

			if ( tile.addButton ) {
				tile.addButton.addEventListener( 'click', function ( event ) {
					event.preventDefault();
					addVariation( slot, tile );
				} );
			}

			return tile;
		}

		/**
		 * The shopper's current attribute choices on a variable tile.
		 *
		 * @param {Object} tile Tile record.
		 * @return {Object} `attribute_* => value`.
		 */
		function chosenAttributes( tile ) {
			var chosen = {};

			tile.fieldsets.forEach( function ( fieldset ) {
				var checked = fieldset.querySelector( 'input:checked' );

				if ( checked ) {
					chosen[ fieldset.dataset.attribute ] = checked.value;
				}
			} );

			return chosen;
		}

		/**
		 * Whether a variation fits a set of choices ("Any" matches everything).
		 *
		 * @param {Object} variation Variation data.
		 * @param {Object} chosen    Choices.
		 * @param {string} skip      Attribute key to ignore.
		 * @return {boolean} True when compatible.
		 */
		function variationFits( variation, chosen, skip ) {
			return Object.keys( chosen ).every( function ( key ) {
				if ( key === skip ) {
					return true;
				}

				var value = variation.attributes[ key ];

				return ! value || value === chosen[ key ];
			} );
		}

		/**
		 * The variation matching a complete set of choices.
		 *
		 * @param {Object} tile   Tile record.
		 * @param {Object} chosen Choices.
		 * @return {Object|null} Variation data.
		 */
		function findVariation( tile, chosen ) {
			if ( Object.keys( chosen ).length < ( tile.product.attributes || [] ).length ) {
				return null;
			}

			var variations = tile.product.variations || [];

			for ( var i = 0; i < variations.length; i++ ) {
				if ( variationFits( variations[ i ], chosen, null ) ) {
					return variations[ i ];
				}
			}

			return null;
		}

		/**
		 * Disable (never hide) options with no in-stock variation.
		 *
		 * An option is judged against the shopper's *other* choices, so picking
		 * "Red" disables the sizes that are sold out in red only.
		 *
		 * @param {Object} tile   Tile record.
		 * @param {Object} chosen Current choices.
		 */
		function refreshOptions( tile, chosen ) {
			tile.fieldsets.forEach( function ( fieldset ) {
				var key = fieldset.dataset.attribute;

				Array.prototype.forEach.call( fieldset.querySelectorAll( 'input' ), function ( input ) {
					var available = ( tile.product.variations || [] ).some( function ( variation ) {
						var value = variation.attributes[ key ];

						return variation.inStock && ( ! value || value === input.value ) && variationFits( variation, chosen, key );
					} );

					var label = input.closest( '.glbbwc-attr__option' );
					var text = label ? label.querySelector( '.glbbwc-attr__text' ) : null;

					input.disabled = ! available;

					if ( label ) {
						label.classList.toggle( 'is-unavailable', ! available );
					}

					if ( text ) {
						if ( ! text.dataset.label ) {
							text.dataset.label = text.textContent;
						}

						// Spelled out for screen readers; the strike-through is visual only.
						input.setAttribute( 'aria-label', available ? text.dataset.label : format( i18n.optionOut || '%s (out of stock)', [ text.dataset.label ] ) );
					}

					if ( ! available && input.checked ) {
						input.checked = false;
					}
				} );
			} );
		}

		/**
		 * Show a variation's own image, price and stock on its tile.
		 *
		 * @param {Object}      tile      Tile record.
		 * @param {Object|null} variation Matched variation.
		 * @param {boolean}     complete  Whether every attribute is chosen.
		 * @param {Object}      chosen    Current choices.
		 */
		function showVariation( tile, variation, complete, chosen ) {
			if ( tile.priceNode ) {
				tile.priceNode.innerHTML = variation && variation.priceHtml ? variation.priceHtml : tile.originalPrice;
			}

			if ( tile.image && tile.originalImage ) {
				var image = variation && variation.image ? variation.image : tile.originalImage;

				tile.image.setAttribute( 'src', image.src );

				if ( image.srcset ) {
					tile.image.setAttribute( 'srcset', image.srcset );
				} else {
					tile.image.removeAttribute( 'srcset' );
				}

				if ( image.sizes ) {
					tile.image.setAttribute( 'sizes', image.sizes );
				}
			}

			if ( tile.stock ) {
				var text = '';

				if ( variation ) {
					if ( ! variation.inStock ) {
						text = i18n.outOfStock || 'Out of stock';
					} else if ( variation.max !== null && typeof variation.max !== 'undefined' && variation.max <= 5 ) {
						text = format( i18n.lowStock || 'Only %d left in stock', [ variation.max ] );
					} else {
						text = i18n.inStock || 'In stock';
					}
				} else if ( complete ) {
					text = i18n.unavailable || 'This combination is unavailable.';
				} else {
					// Say what is still missing, so a disabled button is never unexplained.
					var missing = ( tile.product.attributes || [] )
						.filter( function ( attribute ) {
							return ! chosen[ attribute.key ];
						} )
						.map( function ( attribute ) {
							return attribute.label;
						} );

					text = format( i18n.chooseFirst || 'Choose %s to add this item.', [ missing.join( ' / ' ) ] );
				}

				tile.stock.textContent = text;
				tile.stock.classList.toggle( 'is-out', !! variation && ! variation.inStock );
				// An instruction, not a status: shown in a neutral colour.
				tile.stock.classList.toggle( 'is-hint', ! variation );
			}
		}

		/**
		 * Find the tile record for a product in a slot.
		 *
		 * @param {Object} slot      Slot record.
		 * @param {number} productId Product ID.
		 * @return {Object|null} Tile record.
		 */
		function tileFor( slot, productId ) {
			for ( var i = 0; i < slot.tiles.length; i++ ) {
				if ( slot.tiles[ i ].productId === productId ) {
					return slot.tiles[ i ];
				}
			}

			return null;
		}

		/**
		 * Select or deselect a simple product.
		 *
		 * @param {Object} slot Slot record.
		 * @param {Object} tile Tile record.
		 */
		function toggleSimple( slot, tile ) {
			var index = -1;

			slot.items.forEach( function ( item, i ) {
				if ( item.productId === tile.productId ) {
					index = i;
				}
			} );

			if ( index !== -1 ) {
				var removed = slot.items.splice( index, 1 )[ 0 ];

				setNotices( [] );
				announce( format( i18n.removed || '%s removed from your bundle.', [ itemLabel( removed ) ] ) );
				refresh();

				return;
			}

			if ( slotCount( slot ) >= slot.max ) {
				setNotices( [ format( i18n.slotFull, [ slot.label ] ) ], 'info' );

				return;
			}

			var item = { productId: tile.productId, variationId: 0, attributes: {}, qty: 1 };

			slot.items.push( item );
			setNotices( [] );
			announce( format( i18n.added || '%s added to your bundle.', [ itemLabel( item ) ] ) );
			refresh();
		}

		/**
		 * Add the chosen variation of a variable product.
		 *
		 * Without repeats a product holds one variation per slot, so choosing a
		 * different one replaces it. With repeats, the same variation again
		 * raises its quantity and a different one is added alongside.
		 *
		 * @param {Object} slot Slot record.
		 * @param {Object} tile Tile record.
		 */
		function addVariation( slot, tile ) {
			var chosen = chosenAttributes( tile );
			var variation = findVariation( tile, chosen );

			if ( ! variation || ! variation.inStock ) {
				setNotices( [ format( i18n.chooseOptions, [ tile.product.name ] ) ], 'info' );

				return;
			}

			var attributes = {};

			( tile.product.attributes || [] ).forEach( function ( attribute ) {
				attributes[ attribute.key ] = chosen[ attribute.key ] || '';
			} );

			var signature = JSON.stringify( attributes );
			var existing = null;
			var sameProduct = -1;

			slot.items.forEach( function ( item, i ) {
				if ( item.productId !== tile.productId ) {
					return;
				}

				sameProduct = i;

				if ( item.variationId === variation.id && JSON.stringify( item.attributes ) === signature ) {
					existing = item;
				}
			} );

			if ( ! slot.repeat && sameProduct !== -1 ) {
				// Swap the product's variation; the count does not change.
				slot.items[ sameProduct ] = { productId: tile.productId, variationId: variation.id, attributes: attributes, qty: 1 };
				announce( format( i18n.added || '%s added to your bundle.', [ itemLabel( slot.items[ sameProduct ] ) ] ) );
				setNotices( [] );
				refresh();
				keepFocusAfterAdd( tile );

				return;
			}

			if ( slotCount( slot ) >= slot.max ) {
				setNotices( [ format( i18n.slotFull, [ slot.label ] ) ], 'info' );

				return;
			}

			if ( ! hasStockForAnother( variation, tile.productId, variation.id ) ) {
				setNotices( [ i18n.outOfStock || 'Out of stock' ], 'info' );

				return;
			}

			if ( existing ) {
				existing.qty++;
			} else {
				existing = { productId: tile.productId, variationId: variation.id, attributes: attributes, qty: 1 };
				slot.items.push( existing );
			}

			setNotices( [] );
			announce( format( i18n.added || '%s added to your bundle.', [ itemLabel( existing ) ] ) );
			refresh();
			keepFocusAfterAdd( tile );
		}

		/**
		 * Keep keyboard focus on the tile after "Add to bundle".
		 *
		 * The button usually disables itself once the item is picked, which
		 * would drop focus to the page. Focus moves to the picked entry's own
		 * control (Remove, or the quantity stepper) instead.
		 *
		 * @param {Object} tile Tile record.
		 */
		function keepFocusAfterAdd( tile ) {
			if ( ! tile.addButton || ! tile.addButton.disabled || ! tile.picked ) {
				return;
			}

			var target = tile.picked.querySelector( '.glbbwc-product__remove, .glbbwc-qty__button:not([disabled])' );

			if ( target ) {
				target.focus();
			}
		}

		/**
		 * Change an item's quantity, removing it at zero.
		 *
		 * @param {Object} slot  Slot record.
		 * @param {Object} item  Item.
		 * @param {number} delta +1 or -1.
		 */
		function changeQty( slot, item, delta ) {
			if ( delta > 0 ) {
				if ( slotCount( slot ) >= slot.max ) {
					setNotices( [ format( i18n.slotFull, [ slot.label ] ) ], 'info' );

					return;
				}

				if ( ! hasStockForAnother( unitFor( item ), item.productId, item.variationId ) ) {
					return;
				}

				item.qty++;
				announce( format( i18n.times || '%1$s × %2$d', [ itemLabel( item ), item.qty ] ) );
			} else {
				item.qty--;

				if ( item.qty < 1 ) {
					slot.items.splice( slot.items.indexOf( item ), 1 );
					announce( format( i18n.removed || '%s removed from your bundle.', [ itemLabel( item ) ] ) );
				} else {
					announce( format( i18n.times || '%1$s × %2$d', [ itemLabel( item ), item.qty ] ) );
				}
			}

			setNotices( [] );
			refresh();
		}

		/**
		 * Render the list of picked entries under a tile.
		 *
		 * @param {Object}  slot Slot record.
		 * @param {Object}  tile Tile record.
		 * @param {Array}   mine Items of this product in the slot.
		 * @param {boolean} full Whether the slot is at its maximum.
		 */
		function renderPicked( slot, tile, mine, full ) {
			if ( ! tile.picked ) {
				return;
			}

			var focused = tile.picked.contains( document.activeElement ) ? document.activeElement.className : '';

			tile.picked.innerHTML = '';

			mine.forEach( function ( item ) {
				var isVariable = !! item.variationId;

				// A simple product without repeats is shown by its toggle alone.
				if ( ! isVariable && ! slot.repeat ) {
					return;
				}

				var row = document.createElement( 'li' );
				var label = document.createElement( 'span' );

				row.className = 'glbbwc-product__picked-item';
				label.className = 'glbbwc-product__picked-label';
				label.textContent = isVariable ? optionsLabel( item ) : tile.product.name;
				row.appendChild( label );

				if ( slot.repeat ) {
					row.appendChild(
						buildStepper(
							item,
							function ( delta ) {
								changeQty( slot, item, delta );
							},
							! full && hasStockForAnother( unitFor( item ), item.productId, item.variationId )
						)
					);
				} else {
					var remove = document.createElement( 'button' );

					remove.type = 'button';
					remove.className = 'glbbwc-product__remove';
					remove.textContent = i18n.remove || 'Remove';
					remove.setAttribute( 'aria-label', format( i18n.removeItem || 'Remove %s', [ itemLabel( item ) ] ) );
					remove.addEventListener( 'click', function () {
						changeQty( slot, item, -1 );
					} );

					row.appendChild( remove );
				}

				tile.picked.appendChild( row );
			} );

			tile.picked.hidden = ! tile.picked.children.length;

			// Re-rendering replaces the buttons; keep keyboard focus in place.
			if ( focused ) {
				var target = tile.picked.querySelector( '.' + focused.split( ' ' ).join( '.' ) + ':not([disabled])' );

				if ( target ) {
					target.focus();
				} else if ( tile.toggle ) {
					tile.toggle.focus();
				} else if ( tile.addButton ) {
					tile.addButton.focus();
				}
			}
		}

		/* ------------------------------------------------------------------
		 * Rendering
		 * ------------------------------------------------------------------ */

		/**
		 * Progress text for a count against a range.
		 *
		 * @param {number} picked Picks.
		 * @param {number} min    Minimum.
		 * @param {number} max    Maximum.
		 * @return {string} Text.
		 */
		function describeProgress( picked, min, max ) {
			if ( min === max ) {
				return format( i18n.counterExact || '%1$d of %2$d picked', [ picked, max ] );
			}

			if ( min === 0 ) {
				return format( i18n.counterOptional || '%1$d picked (optional, up to %2$d)', [ picked, max ] );
			}

			return format( i18n.counterRange || '%1$d picked (choose %2$d–%3$d)', [ picked, min, max ] );
		}

		/**
		 * Every unmet rule, or null when the bundle is complete.
		 *
		 * Lists each slot still short ("Pick 1 more from Tops. Pick 1 more from
		 * Bottoms."), not only the first, so nothing comes as a surprise.
		 *
		 * @return {string|null} Reason.
		 */
		function firstProblem() {
			var problems = [];

			slots.forEach( function ( slot ) {
				var count = slotCount( slot );

				if ( count < slot.min ) {
					problems.push( format( i18n.shortfall || 'Pick %1$d more from %2$s.', [ slot.min - count, slot.label ] ) );
				}
			} );

			if ( problems.length ) {
				return problems.join( ' ' );
			}

			return totalCount() < 1 ? i18n.emptyBundle || 'Pick at least one item.' : null;
		}

		/**
		 * Picks that count toward the slot minimums.
		 *
		 * Extra picks in one slot never make up for a slot that is still short,
		 * so the progress bar cannot read full while a rule is unmet.
		 *
		 * @return {number} Picks toward the required total.
		 */
		function requiredProgress() {
			return slots.reduce( function ( carry, slot ) {
				return carry + Math.min( slotCount( slot ), slot.min );
			}, 0 );
		}

		/**
		 * Rebuild the bundle preview from the current selection.
		 */
		function renderPreview() {
			if ( ! previewList ) {
				return;
			}

			previewList.innerHTML = '';

			var picked = 0;

			slots.forEach( function ( slot ) {
				slot.items.forEach( function ( item ) {
					var tile = tileFor( slot, item.productId );
					var position = document.createElement( 'li' );
					var unit = unitFor( item );
					var image = tile && tile.image ? tile.image.cloneNode( false ) : null;

					position.className = 'glbbwc-bundle__preview-slot';

					if ( image ) {
						image.removeAttribute( 'id' );
						image.setAttribute( 'alt', '' );
						image.setAttribute( 'loading', 'lazy' );

						var source = unit && unit.image ? unit.image : tile.originalImage;

						if ( source ) {
							image.setAttribute( 'src', source.src );

							if ( source.srcset ) {
								image.setAttribute( 'srcset', source.srcset );
							} else {
								image.removeAttribute( 'srcset' );
							}
						}

						position.appendChild( image );
					}

					var caption = document.createElement( 'span' );

					caption.className = 'glbbwc-bundle__preview-caption';
					caption.textContent = itemLabel( item );
					position.appendChild( caption );

					if ( item.qty > 1 ) {
						var badge = document.createElement( 'span' );

						badge.className = 'glbbwc-bundle__preview-qty';
						badge.textContent = '×' + item.qty;
						position.appendChild( badge );
					}

					previewList.appendChild( position );
					picked += item.qty;
				} );
			} );

			// Numbered placeholders for what the minimum still needs (capped).
			var remaining = Math.min( 12, Math.max( 0, ( parseInt( config.minTotal, 10 ) || 0 ) - picked ) );

			for ( var i = 0; i < remaining; i++ ) {
				var empty = document.createElement( 'li' );
				var placeholder = document.createElement( 'span' );

				empty.className = 'glbbwc-bundle__preview-slot is-empty';
				placeholder.className = 'glbbwc-bundle__preview-placeholder';
				placeholder.textContent = String( picked + i + 1 );
				empty.appendChild( placeholder );
				previewList.appendChild( empty );
			}

			preview.classList.toggle( 'is-filled', picked > 0 );
		}

		/**
		 * The selection in the shape the server expects.
		 *
		 * @return {Array} Items.
		 */
		function serialise() {
			var items = [];

			slots.forEach( function ( slot ) {
				slot.items.forEach( function ( item ) {
					items.push( {
						slot: slot.id,
						product_id: item.productId,
						variation_id: item.variationId,
						attributes: item.attributes,
						qty: item.qty
					} );
				} );
			} );

			return items;
		}

		/**
		 * Reflect the current selection everywhere in the UI.
		 */
		function refresh() {
			slots.forEach( function ( slot ) {
				var count = slotCount( slot );
				var full = count >= slot.max;

				slot.tiles.forEach( function ( tile ) {
					var mine = slot.items.filter( function ( item ) {
						return item.productId === tile.productId;
					} );
					var isSelected = mine.length > 0;

					tile.element.classList.toggle( 'is-selected', isSelected );

					if ( tile.toggle ) {
						var blocked = ! isSelected && ( full || ! hasStockForAnother( tile.product, tile.productId, 0 ) );

						tile.toggle.setAttribute( 'aria-pressed', isSelected ? 'true' : 'false' );
						tile.toggle.disabled = blocked;
						tile.element.classList.toggle( 'is-disabled', blocked );
					}

					if ( tile.fieldsets.length ) {
						refreshOptions( tile, chosenAttributes( tile ) );

						var chosen = chosenAttributes( tile );
						var variation = findVariation( tile, chosen );
						var complete = Object.keys( chosen ).length === tile.fieldsets.length;

						showVariation( tile, variation, complete, chosen );

						if ( tile.addButton ) {
							// Without repeats, swapping a picked variation is always allowed.
							var swapping = ! slot.repeat && isSelected;
							var alreadyPicked = swapping && !! variation && mine.some( function ( item ) {
								return item.variationId === variation.id && Object.keys( chosen ).every( function ( key ) {
									return item.attributes[ key ] === chosen[ key ];
								} );
							} );

							tile.addButton.disabled = alreadyPicked || ! variation || ! variation.inStock || ( ! swapping && ( full || ! hasStockForAnother( variation, tile.productId, variation.id ) ) );
							tile.addButton.textContent = swapping && ! alreadyPicked ? i18n.replaceInBundle || 'Replace in bundle' : i18n.addToBundle || 'Add to bundle';

							if ( alreadyPicked && tile.stock ) {
								tile.stock.textContent = i18n.alreadyPicked || 'Already in your bundle.';
							}
						}

						tile.element.classList.toggle( 'is-disabled', full && ! isSelected );
					}

					renderPicked( slot, tile, mine, full );
				} );

				if ( slot.element ) {
					slot.element.classList.toggle( 'is-complete', count >= slot.min && count > 0 );
					slot.element.classList.toggle( 'is-full', full );
				}

				if ( slot.counter ) {
					slot.counter.textContent = describeProgress( count, slot.min, slot.max );
				}
			} );

			renderPreview();

			var total = totalCount();
			var minTotal = parseInt( config.minTotal, 10 ) || 0;
			var maxTotal = parseInt( config.maxTotal, 10 ) || 0;
			var problem = firstProblem();
			var complete = ! problem;
			var sums = computeTotals();
			var goal = Math.max( 1, minTotal );
			var items = serialise();
			// With every slot optional, any single pick completes the bundle.
			var done = minTotal > 0 ? requiredProgress() : Math.min( total, 1 );

			if ( counter ) {
				counter.textContent = describeProgress( total, minTotal, maxTotal );
			}

			if ( progress ) {
				progress.setAttribute( 'aria-valuenow', String( done ) );
			}

			if ( progressFill ) {
				progressFill.style.width = Math.min( 100, ( done / goal ) * 100 ) + '%';
			}

			if ( totals.price ) {
				// A price that depends on the picks means nothing until something is picked.
				totals.price.textContent = total > 0 || config.mode === 'fixed' ? money( sums.price ) : '—';
			}

			var showSaving = total > 0 && sums.saving > 0;

			if ( totals.regularWrap ) {
				totals.regularWrap.hidden = ! showSaving;
				totals.regular.textContent = money( sums.regular );
			}

			if ( totals.savingWrap ) {
				totals.savingWrap.hidden = ! showSaving;
				totals.saving.textContent = money( sums.saving );
			}

			if ( reason ) {
				reason.textContent = problem || i18n.ready || '';
				reason.classList.toggle( 'is-ready', complete );
			}

			if ( submit && ! busy ) {
				submit.disabled = ! complete;
			}

			root.classList.toggle( 'is-complete', complete );

			/**
			 * Let extensions react to selection changes (e.g. live surcharges).
			 */
			root.dispatchEvent(
				new CustomEvent( 'glbbwc:selection-change', {
					bubbles: true,
					detail: {
						bundleId: config.bundleId,
						selected: items.map( function ( item ) {
							return item.variation_id || item.product_id;
						} ),
						required: minTotal,
						items: items,
						totals: sums,
						complete: complete,
						slots: slots.map( function ( slot ) {
							return {
								id: slot.id,
								required: slot.min,
								min: slot.min,
								max: slot.max,
								selected: slot.items.map( function ( item ) {
									return item.variationId || item.productId;
								} )
							};
						} )
					}
				} )
			);
		}

		/**
		 * Clear every pick and every option choice.
		 */
		function reset() {
			slots.forEach( function ( slot ) {
				slot.items = [];
				slot.tiles.forEach( function ( tile ) {
					tile.fieldsets.forEach( function ( fieldset ) {
						Array.prototype.forEach.call( fieldset.querySelectorAll( 'input' ), function ( input ) {
							input.checked = false;
						} );
					} );
				} );
			} );
		}

		/**
		 * Load a selection from the server (the cart line being edited).
		 *
		 * @param {Array} items Server-shaped items.
		 */
		function prefill( items ) {
			( items || [] ).forEach( function ( raw ) {
				var slot = null;

				slots.forEach( function ( candidate ) {
					if ( candidate.id === raw.slot ) {
						slot = candidate;
					}
				} );

				var productId = parseInt( raw.product_id, 10 );

				if ( ! slot || ! tileFor( slot, productId ) ) {
					return;
				}

				var item = {
					productId: productId,
					variationId: parseInt( raw.variation_id, 10 ) || 0,
					attributes: raw.attributes && ! Array.isArray( raw.attributes ) ? raw.attributes : {},
					qty: Math.max( 1, parseInt( raw.qty, 10 ) || 1 )
				};

				if ( unitFor( item ) ) {
					slot.items.push( item );
				}
			} );
		}

		/* ------------------------------------------------------------------
		 * Boot
		 * ------------------------------------------------------------------ */

		slots.forEach( function ( slot ) {
			if ( ! slot.element ) {
				return;
			}

			Array.prototype.forEach.call( slot.element.querySelectorAll( '.glbbwc-product' ), function ( element ) {
				var tile = createTile( slot, element );

				if ( tile ) {
					slot.tiles.push( tile );
				}
			} );
		} );

		prefill( config.prefill );

		/*
		 * Revealed only once the script is running: without JS the preview would
		 * sit there as a row of empty boxes that never fill.
		 */
		if ( preview ) {
			preview.hidden = false;
		}

		if ( submit ) {
			submit.addEventListener( 'click', function ( event ) {
				event.preventDefault();

				if ( submit.disabled || busy ) {
					return;
				}

				busy = true;
				submit.disabled = true;
				submit.textContent = config.editKey ? i18n.updating || 'Updating…' : i18n.adding || 'Adding…';
				root.classList.add( 'is-busy' );
				root.setAttribute( 'aria-busy', 'true' );
				setNotices( [] );

				var body = new FormData();

				body.append( 'action', 'glbbwc_add_bundle_to_cart' );
				body.append( 'nonce', params.nonce || '' );
				body.append( 'bundle_id', config.bundleId );
				body.append( 'quantity', 1 );
				body.append( 'items', JSON.stringify( serialise() ) );

				if ( config.editKey ) {
					body.append( 'cart_item_key', config.editKey );
					// Lets the server return the shopper to the cart page they came from.
					body.append( 'return_url', document.referrer || '' );
				}

				fetch( params.ajaxUrl, {
					method: 'POST',
					credentials: 'same-origin',
					body: body
				} )
					.then( function ( response ) {
						return response.json().catch( function () {
							return { success: false };
						} );
					} )
					.then( function ( payload ) {
						if ( payload && payload.success ) {
							var data = payload.data || {};

							document.body.dispatchEvent( new CustomEvent( 'glbbwc:added-to-cart', { detail: data } ) );

							if ( data.redirect ) {
								window.location.href = data.redirect;

								return;
							}

							refreshMiniCarts( data );

							setNotices( [ data.message ], 'success', {
								url: params.cartUrl,
								label: i18n.viewCart
							} );

							reset();
							focusNotices();
						} else {
							var messages = ( payload && payload.data && payload.data.messages ) || [ i18n.genericErr ];

							setNotices( messages, 'error' );
							focusNotices();
						}
					} )
					.catch( function () {
						setNotices( [ i18n.genericErr ], 'error' );
					} )
					.then( function () {
						busy = false;
						root.classList.remove( 'is-busy' );
						root.removeAttribute( 'aria-busy' );
						submit.textContent = submitLabel;
						refresh();
					} );
			} );
		}

		refresh();
	}

	/**
	 * Initialise every picker on the page.
	 */
	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( '.glbbwc-bundle' ), initBundle );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	// Expose for pickers injected after load (e.g. by a page builder preview).
	window.glbbwcInitBundles = init;
} )();
