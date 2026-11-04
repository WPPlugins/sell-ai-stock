/**
 * Sell.AI Stock – admin script: warehouse rows, confirmations, copy buttons.
 */
( function () {
	'use strict';

	var cfg = window.sellaiStockAdmin || {};

	// Add / remove warehouse rows.
	var addBtn = document.getElementById( 'sellai-stock-add-row' );
	var rows = document.getElementById( 'sellai-stock-rows' );
	var tpl = document.getElementById( 'sellai-stock-row-template' );

	if ( addBtn && rows && tpl ) {
		addBtn.addEventListener( 'click', function () {
			var index = 'n' + Date.now();
			var html = tpl.innerHTML.replace( /__i__/g, index );
			var tbody = document.createElement( 'tbody' );
			tbody.innerHTML = html;
			var row = tbody.querySelector( 'tr' );
			if ( row ) {
				rows.appendChild( row );
				var first = row.querySelector( 'input[type="text"]' );
				if ( first ) {
					first.focus();
				}
			}
		} );

		rows.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '.sellai-stock-remove-row' );
			if ( btn ) {
				e.preventDefault();
				var question = btn.getAttribute( 'data-remove-confirm' );
				if ( question && ! window.confirm( question ) ) {
					return;
				}
				btn.closest( 'tr' ).remove();
			}
		} );
	}

	// Warehouse codes: hidden unless asked for; new rows get a code made from the name.
	var registry = document.getElementById( 'sellai-stock-registry' );
	var showIds = document.getElementById( 'sellai-stock-show-ids' );
	if ( registry ) {
		if ( showIds ) {
			showIds.addEventListener( 'change', function () {
				registry.classList.toggle( 'show-ids', showIds.checked );
			} );
		}
		var slug = function ( name ) {
			var s = name.normalize ? name.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ) : name;
			s = s.replace( /[łŁ]/g, 'L' ).toUpperCase().replace( /[^A-Z0-9]+/g, '_' ).replace( /^_+|_+$/g, '' ).slice( 0, 20 );
			return s || 'WH';
		};
		var taken = function ( except ) {
			return Array.prototype.slice.call( registry.querySelectorAll( '.sellai-wh-id' ) ).filter( function ( el ) {
				return el !== except;
			} ).map( function ( el ) {
				return el.value;
			} );
		};
		registry.addEventListener( 'input', function ( e ) {
			var row = e.target.closest( 'tr' );
			var id = row ? row.querySelector( '.sellai-wh-id[data-auto]' ) : null;
			if ( ! id ) {
				return;
			}
			if ( e.target === id ) {
				// Typed by hand: stop following the name.
				id.removeAttribute( 'data-auto' );
				return;
			}
			if ( e.target.classList.contains( 'sellai-wh-name' ) ) {
				var base = slug( e.target.value );
				var code = base;
				var n = 2;
				var used = taken( id );
				while ( used.indexOf( code ) !== -1 ) {
					code = base + '_' + n++;
				}
				id.value = e.target.value.trim() ? code : '';
			}
		} );
	}

	// Confirmation for destructive buttons.
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-confirm]' );
		if ( btn && ! window.confirm( btn.getAttribute( 'data-confirm' ) ) ) {
			e.preventDefault();
		}
	} );

	// Copy to clipboard.
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.sellai-stock-copy' );
		if ( ! btn ) {
			return;
		}
		var target = document.getElementById( btn.getAttribute( 'data-copy-target' ) );
		if ( ! target || ! navigator.clipboard ) {
			return;
		}
		navigator.clipboard.writeText( target.textContent.trim() ).then( function () {
			var label = btn.textContent;
			btn.textContent = cfg.copied || 'Copied';
			window.setTimeout( function () {
				btn.textContent = label;
			}, 1500 );
		} );
	} );
} )();
