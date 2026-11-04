/**
 * Sell.AI Stock – "Stock & prices" table: tracks edited rows and saves them over AJAX.
 */
( function () {
	'use strict';

	var cfg = window.sellaiStockGrid || {};
	var i18n = cfg.i18n || {};
	var table = document.getElementById( 'sellai-stock-grid' );
	var saveBtn = document.getElementById( 'sellai-stock-grid-save' );
	var status = document.getElementById( 'sellai-stock-grid-status' );
	if ( ! table || ! saveBtn ) {
		return;
	}

	var rows = Array.prototype.slice.call( table.querySelectorAll( 'tr.sellai-grid-row' ) );
	var saving = false;

	function inputs( row ) {
		return Array.prototype.slice.call( row.querySelectorAll( 'input' ) );
	}

	function remember( row ) {
		inputs( row ).forEach( function ( input ) {
			input.setAttribute( 'data-initial', input.value );
		} );
		row.classList.remove( 'is-dirty' );
	}

	function isDirty( row ) {
		return inputs( row ).some( function ( input ) {
			return input.value.trim() !== ( input.getAttribute( 'data-initial' ) || '' ).trim();
		} );
	}

	function dirtyRows() {
		return rows.filter( function ( row ) {
			return row.classList.contains( 'is-dirty' );
		} );
	}

	function refresh() {
		var count = dirtyRows().length;
		saveBtn.disabled = saving || 0 === count;
		saveBtn.textContent = count ? String( i18n.saveCount || '%d' ).replace( '%d', count ) : i18n.save;
	}

	function setStatus( text, isError ) {
		status.textContent = text || '';
		status.classList.toggle( 'sellai-stock-err', !! isError );
	}

	rows.forEach( remember );

	table.addEventListener( 'input', function ( e ) {
		var row = e.target.closest( 'tr.sellai-grid-row' );
		if ( ! row ) {
			return;
		}
		// The product price hint only makes sense where the product is sold from the warehouse.
		if ( e.target.classList.contains( 'sellai-grid-stock' ) ) {
			var price = row.querySelector( 'input.sellai-grid-price[data-wh="' + e.target.getAttribute( 'data-wh' ) + '"]' );
			if ( price ) {
				price.placeholder = '' === e.target.value.trim() ? '' : price.getAttribute( 'data-default' ) || '';
			}
		}
		row.classList.toggle( 'is-dirty', isDirty( row ) );
		row.classList.remove( 'is-saved', 'is-error' );
		refresh();
	} );

	// Enter / Shift+Enter: same column in the next / previous row.
	table.addEventListener( 'keydown', function ( e ) {
		if ( 'Enter' !== e.key || 'INPUT' !== e.target.tagName ) {
			return;
		}
		e.preventDefault();
		var row = e.target.closest( 'tr.sellai-grid-row' );
		var col = inputs( row ).indexOf( e.target );
		var next = rows[ rows.indexOf( row ) + ( e.shiftKey ? -1 : 1 ) ];
		if ( next ) {
			inputs( next )[ col ].focus();
			inputs( next )[ col ].select();
		}
	} );

	function payload( row ) {
		var cells = {};
		inputs( row ).forEach( function ( input ) {
			var wh = input.getAttribute( 'data-wh' );
			cells[ wh ] = cells[ wh ] || { stock: '', price: '' };
			cells[ wh ][ input.classList.contains( 'sellai-grid-price' ) ? 'price' : 'stock' ] = input.value.trim();
		} );
		var orig = {};
		try {
			orig = JSON.parse( row.getAttribute( 'data-orig' ) || '{}' );
		} catch ( err ) {
			orig = {};
		}
		return { id: Number( row.getAttribute( 'data-id' ) ), orig: orig, cells: cells };
	}

	function send( batch ) {
		var body = new URLSearchParams();
		body.append( 'action', 'sellai_stock_grid_save' );
		body.append( 'nonce', cfg.nonce || '' );
		body.append( 'rows', JSON.stringify( batch.map( payload ) ) );
		return fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		} ).then( function ( res ) {
			return res.json();
		} );
	}

	function apply( results ) {
		var problems = 0;
		results.forEach( function ( r ) {
			var row = table.querySelector( 'tr.sellai-grid-row[data-id="' + r.id + '"]' );
			if ( ! row ) {
				return;
			}
			if ( 'saved' === r.status || 'unchanged' === r.status ) {
				row.setAttribute( 'data-orig', JSON.stringify( r.orig || {} ) );
				var total = row.querySelector( '.sellai-grid-total' );
				if ( total ) {
					total.textContent = null === r.total || undefined === r.total ? '—' : String( r.total );
				}
				remember( row );
				row.classList.add( 'is-saved' );
				row.removeAttribute( 'title' );
			} else {
				problems++;
				row.classList.add( 'is-error' );
				row.setAttribute( 'title', r.message || '' );
			}
		} );
		return problems;
	}

	saveBtn.addEventListener( 'click', function () {
		var pending = dirtyRows();
		if ( ! pending.length || saving ) {
			return;
		}
		saving = true;
		refresh();
		setStatus( i18n.saving );

		var batches = [];
		for ( var i = 0; i < pending.length; i += 200 ) {
			batches.push( pending.slice( i, i + 200 ) );
		}
		var problems = 0;
		var messages = [];

		batches
			.reduce( function ( chain, batch ) {
				return chain.then( function () {
					return send( batch ).then( function ( json ) {
						if ( ! json || ! json.success ) {
							throw new Error( ( json && json.data && json.data.message ) || i18n.error );
						}
						problems += apply( json.data.rows );
						json.data.rows.forEach( function ( r ) {
							if ( r.message && 'saved' !== r.status && messages.length < 3 ) {
								messages.push( r.message );
							}
						} );
					} );
				} );
			}, Promise.resolve() )
			.then( function () {
				setStatus( problems ? String( i18n.problems ).replace( '%d', problems ) + ' ' + messages.join( ' ' ) : i18n.saved, problems > 0 );
			} )
			[ 'catch' ]( function ( err ) {
				setStatus( err && err.message ? err.message : i18n.error, true );
			} )
			.then( function () {
				saving = false;
				refresh();
			} );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( dirtyRows().length ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	refresh();
} )();
