/**
 * Demfilz Quantity Discounts: highlights the pricing table row for the chosen quantity,
 * swaps in each variation's rows and prices, and shows the live line total.
 */
( function () {
	'use strict';

	var params = window.dqdwTable || {};

	// Round half up like PHP's number_format(), so the totals match the cart to the cent.
	function formatMoney( value ) {
		var decimals = parseInt( params.decimals, 10 );
		if ( isNaN( decimals ) ) {
			decimals = 2;
		}
		var factor = Math.pow( 10, decimals );
		var rounded = Math.round( Number( ( Math.abs( value ) * factor ).toPrecision( 15 ) ) ) / factor;
		var fixed = rounded.toFixed( decimals );
		if ( params.trimZeros && decimals > 0 ) {
			fixed = fixed.replace( /\.0+$/, '' );
		}
		var parts = fixed.split( '.' );
		parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, params.thouSep || '' );
		var number = parts.join( params.decSep || '.' );
		var format = params.format || '%1$s%2$s';
		var out = format.replace( '%1$s', params.symbol || '' ).replace( '%2$s', number ).replace( /&nbsp;/g, '\u00a0' );
		return ( value < 0 && rounded > 0 ? '-' : '' ) + out;
	}

	function sprintf( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;
		return template.replace( /%(?:(\d)\$)?s/g, function ( match, n ) {
			return n ? args[ parseInt( n, 10 ) - 1 ] : args[ next++ ];
		} );
	}

	function isFormFor( form, id ) {
		if ( ! form || 'FORM' !== form.tagName ) {
			return false;
		}
		if ( form.getAttribute( 'data-product_id' ) === id ) {
			return true;
		}
		var field = form.querySelector( '[name="add-to-cart"]' );
		return !! field && field.value === id;
	}

	// The add to cart form of this table's product: around the table, in the same product, or anywhere.
	function findForm( wrap, id ) {
		var own = wrap.closest( 'form' );
		if ( isFormFor( own, id ) ) {
			return own;
		}
		var scopes = [ wrap.closest( '.product' ), document ];
		for ( var s = 0; s < scopes.length; s++ ) {
			if ( ! scopes[ s ] ) {
				continue;
			}
			var forms = scopes[ s ].querySelectorAll( 'form' );
			for ( var i = 0; i < forms.length; i++ ) {
				if ( isFormFor( forms[ i ], id ) ) {
					return forms[ i ];
				}
			}
		}
		return null;
	}

	function init( wrap ) {
		var config;
		try {
			config = JSON.parse( wrap.getAttribute( 'data-dqdw' ) || '{}' );
		} catch ( e ) {
			return;
		}
		if ( ! config.model || ! config.model.rows ) {
			return;
		}

		var jq = window.jQuery;
		var id = wrap.getAttribute( 'data-product' );
		var table = wrap.querySelector( 'table' );
		var tbody = table ? table.tBodies[ 0 ] : null;
		var live = wrap.querySelector( '.dqdw-pricing__live' );
		var note = wrap.querySelector( '.dqdw-pricing__note' );
		var form = findForm( wrap, id );
		var input = form ? ( form.querySelector( '[name="quantity"]' ) || form.querySelector( 'input.qty' ) ) : null;
		var columns = config.columns || {};
		var model = config.model;
		var off = false;
		var timer = null;

		if ( ! tbody ) {
			return;
		}
		// Without a quantity box (a shortcode table on another page) the table is a plain price list.
		if ( ! input && live ) {
			live.parentNode.removeChild( live );
			live = null;
		}

		function quantity() {
			var q = input ? parseFloat( input.value ) : NaN;
			return isNaN( q ) || q < 1 ? 1 : q;
		}

		function rowIndex( qty ) {
			var found = -1;
			for ( var i = 0; i < model.rows.length; i++ ) {
				if ( qty >= model.rows[ i ].min ) {
					found = i;
				}
			}
			return found;
		}

		function highlight() {
			var index = input && ! off ? rowIndex( quantity() ) : -1;
			for ( var r = 0; r < tbody.rows.length; r++ ) {
				var active = r === index;
				tbody.rows[ r ].classList.toggle( 'is-active', active );
				if ( active ) {
					tbody.rows[ r ].setAttribute( 'aria-current', 'true' );
				} else {
					tbody.rows[ r ].removeAttribute( 'aria-current' );
				}
			}
		}

		function announce() {
			if ( ! live ) {
				return;
			}
			var text = '';
			var qty = quantity();
			var row = off ? null : model.rows[ rowIndex( qty ) ];
			if ( row && 'number' === typeof row.price ) {
				var saved = 'number' === typeof model.base ? ( model.base - row.price ) * qty : 0;
				if ( saved > 0.004 ) {
					text = sprintf( params.liveSave || '%1$s x %2$s = %3$s (%4$s)', String( qty ), formatMoney( row.price ), formatMoney( row.price * qty ), formatMoney( saved ) );
				} else {
					text = sprintf( params.live || '%1$s x %2$s = %3$s', String( qty ), formatMoney( row.price ), formatMoney( row.price * qty ) );
				}
			}
			if ( live.textContent !== text ) {
				live.textContent = text;
			}
		}

		function update() {
			highlight();
			window.clearTimeout( timer );
			timer = window.setTimeout( announce, 300 );
		}

		function render( next ) {
			model = next;
			while ( tbody.firstChild ) {
				tbody.removeChild( tbody.firstChild );
			}
			for ( var i = 0; i < model.rows.length; i++ ) {
				var row = model.rows[ i ];
				var tr = document.createElement( 'tr' );
				tr.className = 'dqdw-pricing__row';
				tr.setAttribute( 'data-min', row.min );
				tr.setAttribute( 'data-max', row.max );
				var th = document.createElement( 'th' );
				th.scope = 'row';
				th.textContent = row.range;
				tr.appendChild( th );
				if ( columns.discount ) {
					var td = document.createElement( 'td' );
					td.textContent = row.label || '-';
					tr.appendChild( td );
				}
				if ( columns.price ) {
					var cell = document.createElement( 'td' );
					cell.className = 'dqdw-pricing__price';
					cell.textContent = row.priceText || '-';
					tr.appendChild( cell );
				}
				tbody.appendChild( tr );
			}
			update();
		}

		// A variation's own rows; false = this variation gets no quantity discount; null = back to the overview.
		function showVariation( variationModel ) {
			off = false === variationModel;
			wrap.classList.toggle( 'dqdw-pricing--off', off );
			if ( note ) {
				note.hidden = ! off;
			}
			render( variationModel ? variationModel : config.model );
		}

		function modelFor( variation ) {
			if ( ! variation ) {
				return null;
			}
			var key = String( variation.variation_id );
			if ( config.variations && Object.prototype.hasOwnProperty.call( config.variations, key ) ) {
				return config.variations[ key ];
			}
			return 'undefined' === typeof variation.dqdw ? null : variation.dqdw;
		}

		if ( input ) {
			if ( jq ) {
				// jQuery handlers also hear the change events WooCommerce triggers when it sets a variation's minimum.
				jq( input ).on( 'input change', update );
			} else {
				input.addEventListener( 'input', update );
				input.addEventListener( 'change', update );
			}
			// Theme plus and minus buttons may change the value without firing an event.
			form.addEventListener( 'click', function () {
				window.setTimeout( update, 0 );
			} );
		}

		if ( config.variable && form ) {
			var chosen = form.querySelector( '[name="variation_id"]' );
			if ( jq && form.classList.contains( 'variations_form' ) ) {
				var $form = jq( form );
				$form.on( 'found_variation', function ( event, variation ) {
					showVariation( modelFor( variation ) );
				} );
				$form.on( 'reset_data', function () {
					showVariation( null );
				} );
				// The script loaded late and a variation is already chosen: catch up.
				if ( chosen && chosen.value ) {
					var list = $form.data( 'product_variations' );
					var match = null;
					if ( list && list.length ) {
						for ( var v = 0; v < list.length; v++ ) {
							if ( String( list[ v ].variation_id ) === String( chosen.value ) ) {
								match = list[ v ];
							}
						}
					}
					showVariation( modelFor( match || { variation_id: chosen.value } ) );
				}
			} else if ( chosen ) {
				// Forms without WooCommerce's variation events (the Add to Cart with Options block)
				// keep the chosen variation in a hidden field.
				var last = '';
				var poll = function () {
					if ( chosen.value === last ) {
						return;
					}
					last = chosen.value;
					showVariation( last ? modelFor( { variation_id: last } ) : null );
				};
				form.addEventListener( 'change', function () {
					window.setTimeout( poll, 0 );
				} );
				form.addEventListener( 'click', function () {
					window.setTimeout( poll, 50 );
				} );
				poll();
			}
		}

		update();
	}

	function boot() {
		var tables = document.querySelectorAll( '.dqdw-pricing[data-dqdw]' );
		for ( var i = 0; i < tables.length; i++ ) {
			init( tables[ i ] );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
