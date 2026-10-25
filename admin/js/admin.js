/**
 * Demfilz Quantity Discounts admin: tier rows, scope fields and the product panel mode.
 */
( function () {
	'use strict';

	var params = window.dqdwAdmin || {};

	function closest( el, selector ) {
		return el && el.closest ? el.closest( selector ) : null;
	}

	function tierTable( el ) {
		var field = closest( el, '.dqdw-tiers-field' );
		return field ? field.querySelector( '.dqdw-tiers' ) : null;
	}

	function syncAddButton( table ) {
		var field = closest( table, '.dqdw-tiers-field' );
		var button = field ? field.querySelector( '.dqdw-add-tier' ) : null;
		var max = parseInt( table.getAttribute( 'data-max' ), 10 ) || 20;
		if ( button ) {
			button.disabled = table.tBodies[ 0 ].rows.length >= max;
		}
	}

	function addTier( button ) {
		var table = tierTable( button );
		var body = table ? table.tBodies[ 0 ] : null;
		if ( ! body || ! body.rows.length ) {
			return;
		}
		var max = parseInt( table.getAttribute( 'data-max' ), 10 ) || 20;
		if ( body.rows.length >= max ) {
			return;
		}
		var last = body.rows[ body.rows.length - 1 ];
		var row = last.cloneNode( true );
		var inputs = row.querySelectorAll( 'input' );
		var lastMin = parseInt( last.querySelector( 'input' ).value, 10 );
		for ( var i = 0; i < inputs.length; i++ ) {
			inputs[ i ].value = '';
			inputs[ i ].removeAttribute( 'placeholder' );
		}
		if ( ! isNaN( lastMin ) ) {
			inputs[ 0 ].value = String( lastMin * 2 );
		}
		body.appendChild( row );
		inputs[ isNaN( lastMin ) ? 0 : 1 ].focus();
		syncAddButton( table );
	}

	function removeTier( button ) {
		var row = closest( button, 'tr' );
		var body = row ? row.parentNode : null;
		var table = closest( button, 'table' );
		if ( ! body ) {
			return;
		}
		if ( body.rows.length > 1 ) {
			var neighbour = row.nextElementSibling || row.previousElementSibling;
			body.removeChild( row );
			var target = neighbour ? neighbour.querySelector( '.dqdw-remove-tier' ) : null;
			if ( target ) {
				target.focus();
			}
		} else {
			var inputs = row.querySelectorAll( 'input' );
			for ( var i = 0; i < inputs.length; i++ ) {
				inputs[ i ].value = '';
			}
			inputs[ 0 ].focus();
		}
		if ( table ) {
			syncAddButton( table );
		}
	}

	function syncHeading( select ) {
		var scope = closest( select, 'form' ) || document;
		var table = scope.querySelector( '.dqdw-tiers' );
		if ( ! table ) {
			return;
		}
		var headings = {};
		try {
			headings = JSON.parse( table.getAttribute( 'data-headings' ) || '{}' );
		} catch ( e ) {
			return;
		}
		var th = table.querySelector( '.dqdw-amount-heading' );
		if ( th && headings[ select.value ] ) {
			th.textContent = headings[ select.value ];
		}
	}

	function syncScope() {
		var select = document.querySelector( '.dqdw-scope' );
		if ( ! select ) {
			return;
		}
		var cats = document.querySelector( '.dqdw-scope-categories' );
		var prods = document.querySelector( '.dqdw-scope-products' );
		if ( cats ) {
			cats.hidden = 'categories' !== select.value;
		}
		if ( prods ) {
			prods.hidden = 'products' !== select.value;
		}
	}

	function syncMode() {
		var select = document.querySelector( '.dqdw-mode' );
		if ( ! select ) {
			return;
		}
		var custom = document.querySelector( '#dqdw_product_data .dqdw-custom' );
		var note = document.querySelector( '#dqdw_product_data .dqdw-inherit-note' );
		if ( custom ) {
			custom.hidden = 'custom' !== select.value;
		}
		if ( note ) {
			note.hidden = 'inherit' !== select.value;
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( closest( target, '.dqdw-add-tier' ) ) {
			event.preventDefault();
			addTier( closest( target, '.dqdw-add-tier' ) );
		} else if ( closest( target, '.dqdw-remove-tier' ) ) {
			event.preventDefault();
			removeTier( closest( target, '.dqdw-remove-tier' ) );
		} else if ( closest( target, '.dqdw-delete' ) ) {
			if ( ! window.confirm( params.confirmDelete || 'Delete?' ) ) {
				event.preventDefault();
			}
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		var target = event.target;
		if ( target.classList.contains( 'dqdw-type' ) ) {
			syncHeading( target );
		} else if ( target.classList.contains( 'dqdw-scope' ) ) {
			syncScope();
		} else if ( target.classList.contains( 'dqdw-mode' ) ) {
			syncMode();
		}
	} );

	syncScope();
	syncMode();
	var tables = document.querySelectorAll( '.dqdw-tiers' );
	for ( var t = 0; t < tables.length; t++ ) {
		syncAddButton( tables[ t ] );
	}
}() );
