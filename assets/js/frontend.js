/**
 * Sell.AI Stock – storefront script (no dependencies, no build step).
 *
 * - Product page: updates price, stock text and max quantity when a warehouse is picked.
 * - Product tiles: opens a warehouse picker for multi-warehouse products.
 * - Cart: "Change warehouse" dialog.
 */
( function () {
	'use strict';

	var cfg = window.sellaiStock || {};
	var i18n = cfg.i18n || {};
	var cache = {};

	function t( key ) {
		return i18n[ key ] || key;
	}

	function sprintf( str, value ) {
		return String( str ).replace( '%s', value );
	}

	function closestMatch( el, selector ) {
		if ( ! selector || ! el || ! el.closest ) {
			return null;
		}
		try {
			return el.closest( selector );
		} catch ( err ) {
			return null; // Invalid selector entered in the settings.
		}
	}

	function post( action, data ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );
		Object.keys( data ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( res ) {
			return res.json();
		} );
	}

	function getProduct( productId ) {
		if ( cache[ productId ] ) {
			return Promise.resolve( cache[ productId ] );
		}
		var url = cfg.ajaxUrl + ( cfg.ajaxUrl.indexOf( '?' ) === -1 ? '?' : '&' ) + 'action=sellai_stock_product&product_id=' + encodeURIComponent( productId );
		return fetch( url, { credentials: 'same-origin' } )
			.then( function ( res ) {
				return res.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || t( 'error' ) );
				}
				cache[ productId ] = json.data;
				return json.data;
			} );
	}

	/* ------------------------------------------------------------------ */
	/* Product page                                                        */
	/* ------------------------------------------------------------------ */

	function selectedOption( selector ) {
		var select = selector.querySelector( 'select.sellai-stock-select' );
		if ( select ) {
			return select.selectedIndex >= 0 ? select.options[ select.selectedIndex ] : null;
		}
		var checked = selector.querySelector( 'input[type="radio"]:checked' );
		return checked ? checked.closest( '.sellai-stock-card' ) : null;
	}

	function applySelector( selector, form, scope ) {
		var checked = selector.querySelector( 'input[type="radio"]:checked' );
		Array.prototype.forEach.call( selector.querySelectorAll( '.sellai-stock-card' ), function ( card ) {
			card.classList.toggle( 'is-selected', !! checked && card.contains( checked ) );
		} );
		var option = selectedOption( selector );
		if ( ! option ) {
			return;
		}
		var stock = parseInt( option.getAttribute( 'data-stock' ), 10 );
		var backorders = option.getAttribute( 'data-backorders' ) === '1';

		var details = selector.querySelector( '.sellai-stock-selector__details' );
		if ( details ) {
			details.textContent = option.getAttribute( 'data-details' ) || '';
		}

		var priceHtml = option.getAttribute( 'data-price-html' );
		var priceEl = ( form && form.querySelector( '.woocommerce-variation-price .price' ) ) || closestPriceElement( scope );
		if ( priceEl && priceHtml ) {
			if ( ! priceEl.hasAttribute( 'data-sellai-stock-original' ) ) {
				priceEl.setAttribute( 'data-sellai-stock-original', priceEl.innerHTML );
			}
			priceEl.innerHTML = priceHtml; // Server-generated wc_price() markup.
		}

		if ( form ) {
			var qty = form.querySelector( 'input.qty, input[name="quantity"]' );
			if ( qty && ! backorders && stock > 0 ) {
				qty.setAttribute( 'max', String( stock ) );
				if ( parseFloat( qty.value ) > stock ) {
					qty.value = String( stock );
				}
			}
		}

		var stockEl = ( form && form.querySelector( '.woocommerce-variation-availability .stock' ) ) || scope.querySelector( '.stock' );
		if ( stockEl && cfg.showStockQty && stock > 0 ) {
			stockEl.textContent = sprintf( t( 'stockText' ), stock );
		}
	}

	function setEnabled( container, enabled ) {
		Array.prototype.forEach.call( container.querySelectorAll( 'input, select' ), function ( input ) {
			if ( ! enabled ) {
				input.disabled = true;
			} else if ( input.type === 'radio' ) {
				input.disabled = input.getAttribute( 'data-available' ) !== '1';
			} else {
				input.disabled = false;
			}
		} );
	}

	function initProductPage() {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-sellai-stock-selector]' ), function ( selector ) {
			var form = selector.closest( 'form' );
			var scope = ( form && form.closest( '.product' ) ) || document;
			selector.addEventListener( 'change', function () {
				applySelector( selector, form, scope );
			} );
			if ( ! selector.closest( '[data-sellai-stock-variations]' ) ) {
				applySelector( selector, form, scope );
			}
		} );

		// Variable products: show the selector of the chosen variation.
		Array.prototype.forEach.call( document.querySelectorAll( '[data-sellai-stock-variations]' ), function ( wrap ) {
			var form = wrap.closest( 'form' );
			if ( ! form || ! window.jQuery ) {
				return;
			}
			var scope = form.closest( '.product' ) || document;
			var blocks = wrap.querySelectorAll( '.sellai-stock-variation' );

			function showVariation( id ) {
				var found = false;
				Array.prototype.forEach.call( blocks, function ( block ) {
					if ( block.getAttribute( 'data-variation-id' ) === String( id ) ) {
						found = true;
					}
				} );
				if ( ! found ) {
					// Variation without warehouses or selection cleared: restore the original price.
					var restored = scope.querySelector( '[data-sellai-stock-original]' );
					if ( restored ) {
						restored.innerHTML = restored.getAttribute( 'data-sellai-stock-original' );
						restored.removeAttribute( 'data-sellai-stock-original' );
					}
				}
				Array.prototype.forEach.call( blocks, function ( block ) {
					var match = block.getAttribute( 'data-variation-id' ) === String( id );
					block.hidden = ! match;
					setEnabled( block, match );
					if ( match ) {
						var selector = block.querySelector( '[data-sellai-stock-selector]' );
						window.setTimeout( function () {
							applySelector( selector, form, scope );
						}, 0 );
					}
				} );
			}

			window.jQuery( form )
				.on( 'found_variation', function ( e, variation ) {
					showVariation( variation && variation.variation_id ? variation.variation_id : 0 );
				} )
				.on( 'reset_data hide_variation', function () {
					showVariation( 0 );
				} );
		} );
	}

	function closestPriceElement( scope ) {
		var list = String( cfg.priceSelector || '' ).split( ',' );
		for ( var i = 0; i < list.length; i++ ) {
			var sel = list[ i ].trim();
			if ( ! sel ) {
				continue;
			}
			try {
				var el = scope.querySelector( sel ) || document.querySelector( sel );
				if ( el ) {
					return el;
				}
			} catch ( err ) {
				// Ignore invalid selectors.
			}
		}
		return null;
	}

	/* ------------------------------------------------------------------ */
	/* Picker dialog                                                       */
	/* ------------------------------------------------------------------ */

	var modal = null;
	var state = {};

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	}

	function buildModal() {
		var root = el( 'div', 'sellai-stock-modal' );
		root.hidden = true;
		root.setAttribute( 'role', 'dialog' );
		root.setAttribute( 'aria-modal', 'true' );
		root.setAttribute( 'aria-labelledby', 'sellai-stock-modal-title' );

		var backdrop = el( 'div', 'sellai-stock-modal__backdrop' );
		var panel = el( 'div', 'sellai-stock-modal__panel' );

		var head = el( 'div', 'sellai-stock-modal__head' );
		var headText = el( 'div', 'sellai-stock-modal__head-text' );
		headText.appendChild( el( 'p', 'sellai-stock-modal__eyebrow', t( 'chooseWarehouse' ) ) );
		var title = el( 'h2', 'sellai-stock-modal__title' );
		title.id = 'sellai-stock-modal-title';
		headText.appendChild( title );
		var close = el( 'button', 'sellai-stock-modal__close', '×' );
		close.type = 'button';
		close.setAttribute( 'aria-label', t( 'close' ) );
		head.appendChild( headText );
		head.appendChild( close );

		var modalStyle = { list: 'list', dropdown: 'list', minimal: 'minimal' }[ cfg.style ] || 'cards';
		var list = el( 'div', 'sellai-stock-modal__list sellai-stock-style-' + modalStyle );
		list.setAttribute( 'role', 'radiogroup' );
		var minNotice = el( 'p', 'sellai-stock-modal__min' );
		minNotice.hidden = true;
		var multi = el( 'p', 'sellai-stock-modal__multi', t( 'multiNotice' ) );
		var error = el( 'p', 'sellai-stock-modal__error' );
		error.setAttribute( 'role', 'alert' );
		error.hidden = true;

		var footer = el( 'div', 'sellai-stock-modal__footer' );
		var qtyRow = el( 'div', 'sellai-stock-modal__qty' );
		var qtyLabel = el( 'label', 'sellai-stock-modal__qty-label', t( 'quantity' ) );
		qtyLabel.setAttribute( 'for', 'sellai-stock-modal-qty' );
		var dec = el( 'button', 'sellai-stock-modal__qty-btn', '−' );
		dec.type = 'button';
		dec.setAttribute( 'aria-label', t( 'decrease' ) );
		var qty = el( 'input', 'sellai-stock-modal__qty-input' );
		qty.type = 'number';
		qty.min = '1';
		qty.value = '1';
		qty.id = 'sellai-stock-modal-qty';
		var inc = el( 'button', 'sellai-stock-modal__qty-btn', '+' );
		inc.type = 'button';
		inc.setAttribute( 'aria-label', t( 'increase' ) );
		qtyRow.appendChild( qtyLabel );
		qtyRow.appendChild( dec );
		qtyRow.appendChild( qty );
		qtyRow.appendChild( inc );

		var submit = el( 'button', 'sellai-stock-modal__submit button alt' );
		submit.type = 'button';
		footer.appendChild( qtyRow );
		footer.appendChild( submit );

		panel.appendChild( head );
		panel.appendChild( list );
		panel.appendChild( minNotice );
		panel.appendChild( multi );
		panel.appendChild( error );
		panel.appendChild( footer );
		root.appendChild( backdrop );
		root.appendChild( panel );
		document.body.appendChild( root );

		backdrop.addEventListener( 'click', closeModal );
		close.addEventListener( 'click', closeModal );
		dec.addEventListener( 'click', function () {
			qty.value = String( Math.max( 1, ( parseInt( qty.value, 10 ) || 1 ) - 1 ) );
		} );
		inc.addEventListener( 'click', function () {
			var max = parseInt( qty.max, 10 );
			var next = ( parseInt( qty.value, 10 ) || 1 ) + 1;
			qty.value = String( max > 0 ? Math.min( max, next ) : next );
		} );
		list.addEventListener( 'change', onPick );
		submit.addEventListener( 'click', onSubmit );
		root.addEventListener( 'keydown', onKeydown );

		return {
			root: root,
			panel: panel,
			title: title,
			list: list,
			minNotice: minNotice,
			multi: multi,
			error: error,
			qtyRow: qtyRow,
			qty: qty,
			submit: submit,
			close: close
		};
	}

	function onKeydown( e ) {
		if ( e.key === 'Escape' ) {
			closeModal();
			return;
		}
		if ( e.key !== 'Tab' ) {
			return;
		}
		var focusable = modal.panel.querySelectorAll( 'button:not([disabled]), input:not([disabled])' );
		if ( ! focusable.length ) {
			return;
		}
		var first = focusable[ 0 ];
		var last = focusable[ focusable.length - 1 ];
		if ( e.shiftKey && document.activeElement === first ) {
			e.preventDefault();
			last.focus();
		} else if ( ! e.shiftKey && document.activeElement === last ) {
			e.preventDefault();
			first.focus();
		}
	}

	function selectedId() {
		var checked = modal.list.querySelector( 'input:checked' );
		return checked ? checked.value : '';
	}

	function findWarehouse( id ) {
		var list = ( state.product && state.product.warehouses ) || [];
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].id === id ) {
				return list[ i ];
			}
		}
		return null;
	}

	function onPick() {
		var id = selectedId();
		Array.prototype.forEach.call( modal.list.querySelectorAll( '.sellai-stock-card' ), function ( card ) {
			card.classList.toggle( 'is-selected', card.getAttribute( 'data-id' ) === id );
		} );
		var wh = findWarehouse( id );
		if ( wh && wh.minOrderHtml ) {
			modal.minNotice.innerHTML = '';
			var tmp = document.createElement( 'span' );
			tmp.innerHTML = wh.minOrderHtml; // Server-generated wc_price() markup.
			modal.minNotice.textContent = sprintf( t( 'minOrder' ), tmp.textContent );
			modal.minNotice.hidden = false;
		} else {
			modal.minNotice.hidden = true;
		}
		if ( wh && state.mode === 'add' && ! wh.backorders ) {
			modal.qty.max = wh.stock > 0 ? String( wh.stock ) : '';
		}
		modal.submit.disabled = ! id;
	}

	function renderList( product, currentId ) {
		modal.list.innerHTML = '';
		var preselect = currentId || '';
		if ( ! preselect ) {
			for ( var i = 0; i < product.warehouses.length; i++ ) {
				if ( product.warehouses[ i ].inStock ) {
					preselect = product.warehouses[ i ].id;
					break;
				}
			}
		}
		product.warehouses.forEach( function ( wh, index ) {
			var id = 'sellai-stock-modal-wh-' + index;
			var label = el( 'label', 'sellai-stock-card' + ( wh.inStock ? '' : ' is-unavailable' ) );
			label.setAttribute( 'for', id );
			label.setAttribute( 'data-id', wh.id );

			var input = el( 'input', 'sellai-stock-card__input' );
			input.type = 'radio';
			input.name = 'sellai_stock_modal_wh';
			input.id = id;
			input.value = wh.id;
			input.disabled = ! wh.inStock;
			input.checked = wh.id === preselect;

			var info = el( 'span', 'sellai-stock-card__info' );
			info.appendChild( el( 'span', 'sellai-stock-card__name', wh.name ) );
			var price = el( 'span', 'sellai-stock-card__price' );
			price.innerHTML = wh.priceHtml; // Server-generated wc_price() markup.
			info.appendChild( price );
			if ( wh.shippingInfo ) {
				var ship = el( 'span', 'sellai-stock-card__shipping', wh.shippingInfo );
				if ( wh.shippingEta ) {
					ship.setAttribute( 'data-sellai-eta', typeof wh.shippingEta === 'string' ? wh.shippingEta : JSON.stringify( wh.shippingEta ) );
				}
				info.appendChild( ship );
			}

			var badgeText = wh.stock > 0 ? ( cfg.showStockQty ? sprintf( t( 'inStockQty' ), wh.stock ) : t( 'inStock' ) ) : t( 'outOfStock' );
			var badge = el( 'span', 'sellai-stock-badge ' + ( wh.stock > 0 ? 'is-in' : 'is-out' ), badgeText );

			label.appendChild( input );
			label.appendChild( el( 'span', 'sellai-stock-card__radio' ) );
			label.appendChild( info );
			label.appendChild( badge );
			modal.list.appendChild( label );
		} );
		onPick();
		document.dispatchEvent( new CustomEvent( 'sellai_stock_rendered', { detail: { root: modal.list } } ) );
	}

	function openModal( product, options ) {
		if ( ! modal ) {
			modal = buildModal();
		}
		state = {
			product: product,
			mode: options.mode,
			trigger: options.trigger,
			cartKey: options.cartKey || ''
		};
		modal.title.textContent = options.name || product.name || '';
		modal.error.hidden = true;
		modal.qtyRow.hidden = options.mode !== 'add';
		modal.multi.hidden = options.mode !== 'add';
		modal.qty.value = '1';
		modal.qty.removeAttribute( 'max' );
		modal.submit.textContent = options.mode === 'add' ? t( 'addToCart' ) : t( 'changeWarehouse' );
		modal.submit.classList.remove( 'is-loading' );
		renderList( product, options.current || '' );

		modal.root.hidden = false;
		document.documentElement.classList.add( 'sellai-stock-modal-open' );
		var focusTarget = modal.list.querySelector( 'input:checked' ) || modal.close;
		window.setTimeout( function () {
			focusTarget.focus();
		}, 30 );
	}

	function closeModal() {
		if ( ! modal || modal.root.hidden ) {
			return;
		}
		modal.root.hidden = true;
		document.documentElement.classList.remove( 'sellai-stock-modal-open' );
		if ( state.trigger && state.trigger.focus ) {
			state.trigger.focus();
		}
		state = {};
	}

	function showError( message ) {
		modal.error.textContent = message || t( 'error' );
		modal.error.hidden = false;
	}

	function onSubmit() {
		var id = selectedId();
		if ( ! id || modal.submit.classList.contains( 'is-loading' ) ) {
			return;
		}
		modal.submit.classList.add( 'is-loading' );
		modal.submit.disabled = true;
		modal.error.hidden = true;

		var request = state.mode === 'add'
			? post( 'sellai_stock_add_to_cart', {
				product_id: state.product.productId,
				quantity: Math.max( 1, parseInt( modal.qty.value, 10 ) || 1 ),
				sellai_stock_wh: id
			} )
			: post( 'sellai_stock_change_cart_item', { cart_key: state.cartKey, warehouse: id } );

		request
			.then( function ( json ) {
				modal.submit.classList.remove( 'is-loading' );
				modal.submit.disabled = false;
				if ( ! json || ! json.success ) {
					showError( json && json.data && json.data.message );
					return;
				}
				if ( state.mode === 'add' ) {
					var trigger = state.trigger;
					if ( window.jQuery ) {
						window.jQuery( document.body ).trigger( 'added_to_cart', [ json.data.fragments || {}, json.data.cart_hash || '', window.jQuery( trigger ) ] );
					}
					document.dispatchEvent( new CustomEvent( 'sellai_stock_added_to_cart', { detail: { productId: state.product.productId, warehouse: id, data: json.data } } ) );
					modal.submit.textContent = t( 'added' );
					window.setTimeout( closeModal, 600 );
				} else if ( json.data && json.data.reload ) {
					window.location.reload();
				} else {
					closeModal();
				}
			} )
			[ 'catch' ]( function () {
				modal.submit.classList.remove( 'is-loading' );
				modal.submit.disabled = false;
				showError( t( 'error' ) );
			} );
	}

	/* ------------------------------------------------------------------ */
	/* Click interception                                                  */
	/* ------------------------------------------------------------------ */

	function productIdFrom( node ) {
		var attrs = [ 'data-product_id', 'data-product-id', 'data-id' ];
		var current = node;
		while ( current && current !== document.body ) {
			for ( var i = 0; i < attrs.length; i++ ) {
				var value = current.getAttribute && current.getAttribute( attrs[ i ] );
				if ( value && /^\d+$/.test( value ) ) {
					return value;
				}
			}
			current = current.parentElement;
		}
		return '';
	}

	var busy = false;

	document.addEventListener(
		'click',
		function ( e ) {
			// Cart: change warehouse.
			var change = e.target.closest && e.target.closest( '.sellai-stock-change-btn' );
			if ( change ) {
				e.preventDefault();
				getProduct( change.getAttribute( 'data-product-id' ) ).then( function ( product ) {
					openModal( product, {
						mode: 'change',
						trigger: change,
						cartKey: change.getAttribute( 'data-cart-key' ),
						current: change.getAttribute( 'data-current' ),
						name: change.getAttribute( 'data-product-name' )
					} );
				} );
				return;
			}

			// Standard WooCommerce tile buttons marked by the server.
			var marked = e.target.closest && e.target.closest( '[data-sellai-stock-picker]' );
			// Custom theme buttons configured in the settings.
			var custom = marked ? null : closestMatch( e.target, cfg.pickerSelectors );
			var trigger = marked || custom;
			if ( ! trigger || trigger.getAttribute( 'data-sellai-stock-pass' ) === '1' ) {
				return;
			}
			var productId = productIdFrom( trigger );
			if ( ! productId ) {
				return;
			}

			e.preventDefault();
			e.stopImmediatePropagation();
			if ( busy ) {
				return;
			}
			busy = true;

			getProduct( productId )
				.then( function ( product ) {
					busy = false;
					if ( product.purchasable && product.warehouses.length > 1 ) {
						openModal( product, { mode: 'add', trigger: trigger } );
						return;
					}
					// Zero or one warehouse: let the original handler run (the server assigns the warehouse).
					trigger.setAttribute( 'data-sellai-stock-pass', '1' );
					trigger.click();
					trigger.removeAttribute( 'data-sellai-stock-pass' );
				} )
				[ 'catch' ]( function () {
					busy = false;
					trigger.setAttribute( 'data-sellai-stock-pass', '1' );
					trigger.click();
					trigger.removeAttribute( 'data-sellai-stock-pass' );
				} );
		},
		true
	);

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initProductPage );
	} else {
		initProductPage();
	}
} )();
