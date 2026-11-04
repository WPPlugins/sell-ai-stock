/**
 * Sell.AI Stock – Cart & Checkout blocks (no build step: wp.element without JSX).
 *
 * Adds a panel to the block order summary with the multi-warehouse notice and a
 * warehouse selector for every item that can be moved to another warehouse.
 */
( function ( wp, wc ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wc || ! wc.blocksCheckout ) {
		return;
	}

	var h = wp.element.createElement;
	var useState = wp.element.useState;
	var ExperimentalOrderMeta = wc.blocksCheckout.ExperimentalOrderMeta;
	var extensionCartUpdate = wc.blocksCheckout.extensionCartUpdate;
	var decode = wp.htmlEntities && wp.htmlEntities.decodeEntities ? wp.htmlEntities.decodeEntities : function ( s ) {
		return s;
	};
	var settings = wc.wcSettings && wc.wcSettings.getSetting ? wc.wcSettings.getSetting( 'sell-ai-stock_data', {} ) : {};
	var i18n = settings.i18n || {};
	var NS = 'sell-ai-stock';

	if ( ! ExperimentalOrderMeta || ! extensionCartUpdate ) {
		return;
	}

	function ext( item ) {
		return ( item && item.extensions && item.extensions[ NS ] ) || {};
	}

	function Panel( props ) {
		var items = ( props.cart && props.cart.cartItems ) || [];
		var busyState = useState( '' );
		var errorState = useState( '' );
		var busy = busyState[ 0 ];
		var setBusy = busyState[ 1 ];
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];

		var names = [];
		items.forEach( function ( item ) {
			var name = ext( item ).warehouse_name;
			if ( name && names.indexOf( name ) === -1 ) {
				names.push( name );
			}
		} );
		var changeable = items.filter( function ( item ) {
			var options = ext( item ).options;
			return options && options.length > 1;
		} );

		if ( names.length < 2 && ! changeable.length ) {
			return null;
		}

		function onChange( item, warehouse ) {
			setBusy( item.key );
			setError( '' );
			extensionCartUpdate( { namespace: NS, data: { key: item.key, warehouse: warehouse } } )
				.then( function () {
					setBusy( '' );
				} )
				[ 'catch' ]( function ( err ) {
					setBusy( '' );
					setError( err && err.message ? decode( err.message ) : i18n.error );
				} );
		}

		var children = [];

		if ( names.length > 1 ) {
			var text = String( i18n.from || '' ).replace( '%s', names.join( ', ' ) );
			if ( settings.splitPackages ) {
				text += ' ' + String( i18n.parcels || '' ).replace( '%d', names.length );
			}
			children.push(
				h(
					'div',
					{ key: 'notice', className: 'sellai-stock-notice sellai-stock-notice--blocks', role: 'status' },
					h( 'div', null, h( 'strong', { className: 'sellai-stock-notice__title' }, i18n.title ), h( 'p', { className: 'sellai-stock-notice__text' }, text ) )
				)
			);
		}

		if ( changeable.length ) {
			children.push(
				h(
					'div',
					{ key: 'items', className: 'sellai-stock-blocks__items' },
					h( 'p', { className: 'sellai-stock-blocks__heading' }, i18n.warehouses ),
					changeable.map( function ( item ) {
						var data = ext( item );
						var id = 'sellai-stock-block-' + item.key;
						return h(
							'div',
							{ key: item.key, className: 'sellai-stock-blocks__item' },
							h( 'label', { htmlFor: id, className: 'sellai-stock-blocks__name' }, decode( item.name ) + ' × ' + item.quantity ),
							h(
								'select',
								{
									id: id,
									className: 'sellai-stock-select',
									value: data.warehouse,
									disabled: busy !== '',
									onChange: function ( e ) {
										onChange( item, e.target.value );
									},
								},
								data.options.map( function ( option ) {
									return h( 'option', { key: option.id, value: option.id, disabled: option.disabled }, decode( option.label ) );
								} )
							)
						);
					} )
				)
			);
		}

		if ( error ) {
			children.push( h( 'p', { key: 'error', className: 'sellai-stock-modal__error', role: 'alert' }, error ) );
		}

		return h( 'div', { className: 'sellai-stock-blocks' }, children );
	}

	wp.plugins.registerPlugin( 'sell-ai-stock', {
		scope: 'woocommerce-checkout',
		render: function () {
			return h( ExperimentalOrderMeta, null, h( Panel, null ) );
		},
	} );
} )( window.wp, window.wc );
