/**
 * The block checkout's date field (SPEC F3): show only this cart's dates, the right label, the help
 * text and the preselected date, following each cart change. The registered select lists every date
 * that could be offered, and the server check refuses the rest, so if this script fails the shopper
 * can still order (SPEC §6 rule 1).
 *
 * WooCommerce 11.4 renders the field as a <select id="order-perfdd-date"> inside
 * .wc-block-components-select-input-perfdd-date, reads the cart from the wc/store/cart data store
 * (getCartData().extensions) and takes the value through wc/store/checkout's setAdditionalFields().
 */
( function () {
	'use strict';

	var config = window.perfddCheckoutBlocks || {};
	var FIELD = 'perfdd/date';
	var SLOT = 'perfdd/slot';
	var data = window.wp && window.wp.data;
	if ( ! data ) {
		return;
	}

	var last = '';
	var lastChoice = null; // null: keep the value WooCommerce restored (a reload).
	var busy = false;

	function select() {
		return document.getElementById( 'order-perfdd-date' );
	}

	function wrapperOf( el ) {
		return el.closest( '.wc-block-components-select-input' ) || el.parentNode;
	}

	/** The paragraph after the field's wrapper that holds the help text or the no-date message. */
	function note( wrapper ) {
		var p = wrapper.nextElementSibling;
		if ( ! p || ! p.classList.contains( 'perfdd-note' ) ) {
			p = document.createElement( 'p' );
			p.className = 'perfdd-note wc-block-components-checkout-step__description';
			p.id = 'perfdd-date-note';
			wrapper.parentNode.insertBefore( p, wrapper.nextSibling );
		}
		return p;
	}

	function currentValue( field ) {
		var fields = data.select( 'wc/store/checkout' ).getAdditionalFields() || {};
		field = field || FIELD;
		return typeof fields[ field ] === 'string' ? fields[ field ] : '';
	}

	function setValue( value, field ) {
		field = field || FIELD;
		if ( currentValue( field ) === value ) {
			return;
		}
		var update = {};
		update[ field ] = value;
		data.dispatch( 'wc/store/checkout' ).setAdditionalFields( update );
	}

	/**
	 * Keep only the offered options, removed rather than hidden so screen readers read only those.
	 * WooCommerce's option nodes are kept aside and put back in their order when a later cart offers them.
	 */
	function keepOptions( el, values, keepEmpty ) {
		if ( ! el.perfddOptions ) {
			el.perfddOptions = Array.prototype.slice.call( el.options );
		}
		el.perfddOptions.forEach( function ( option ) {
			var keep = '' === option.value ? keepEmpty : -1 !== values.indexOf( option.value );
			if ( keep ) {
				el.appendChild( option ); // Moves it to the end, so the kept ones end up in their first order.
			} else if ( option.parentNode ) {
				option.remove();
			}
		} );
	}

	function setLabel( el, info, base ) {
		var label = document.querySelector( 'label[for="' + el.id + '"]' );
		if ( ! label ) {
			return;
		}
		if ( undefined === label.dataset.perfddText ) {
			// WooCommerce's own text: the registered label with its "(optional)" mark.
			label.dataset.perfddText = label.textContent;
		}
		var original = label.dataset.perfddText;
		var text = info.label;
		if ( ! info.required && base && -1 !== original.indexOf( base ) ) {
			text = original.replace( base, info.label );
		}
		if ( label.textContent !== text ) {
			label.textContent = text;
		}
	}

	function showSelect( el, show ) {
		var box = el.closest( '.wc-blocks-components-select' ) || el;
		box.hidden = ! show;
	}

	/** The time window field (SPEC F10): only the chosen date's windows; hidden when there is nothing to choose. */
	function applySlot( info ) {
		var el = document.getElementById( 'order-perfdd-slot' );
		if ( ! el ) {
			return;
		}
		var wrapper = wrapperOf( el );
		var all = info && info.slot_windows ? info.slot_windows : [];
		var set = info && info.slots && info.slot_sets ? info.slot_sets[ info.slots[ currentValue() ] ] : null;
		var values = ( set || [] ).map( function ( i ) {
			return all[ i ] ? all[ i ].value : '';
		} );
		if ( ! info || ! info.ask || ! info.slot_ask || 'off' === info.slot_ask || ! values.length ) {
			wrapper.hidden = true;
			setValue( '', SLOT );
			return;
		}
		var optional = 'optional' === info.slot_ask;
		wrapper.hidden = false;
		keepOptions( el, values, true );
		var empty = el.querySelector( 'option[value=""]' );
		if ( empty && optional ) {
			empty.textContent = config.noPreference || empty.textContent;
		}
		setLabel(
			el,
			{ label: 'pickup' === info.choice ? config.slotPickup : config.slotDelivery, required: ! optional },
			config.slotFieldLabel || ''
		);
		var chosen = currentValue( SLOT );
		var value = -1 !== values.indexOf( chosen ) ? chosen : '';
		el.value = value;
		setValue( value, SLOT );
	}

	function apply( info ) {
		var el = select();
		if ( ! el ) {
			return;
		}
		var wrapper = wrapperOf( el );
		var p = note( wrapper );
		if ( ! info || ! info.ask ) {
			wrapper.hidden = true;
			p.hidden = true;
			setValue( '' );
			return;
		}
		wrapper.hidden = false;
		var values = ( info.dates || [] ).map( function ( d ) {
			return d.value;
		} );
		var noDate = 'no_date' === info.status;
		keepOptions( el, values, ! info.required || noDate );
		setLabel( el, info, config.fieldLabel || '' );

		if ( noDate ) {
			lastChoice = null;
			showSelect( el, false );
			p.textContent = 'pickup' === info.choice ? config.noPickup : config.noDelivery;
			p.hidden = false;
			setValue( '' );
			return;
		}
		showSelect( el, true );
		p.textContent = info.help || '';
		p.hidden = ! info.help;
		if ( info.help ) {
			el.setAttribute( 'aria-describedby', p.id );
		} else {
			el.removeAttribute( 'aria-describedby' );
		}

		// A date chosen for delivery is not carried over to pickup, or back (as in the classic checkout).
		var chosen = null === lastChoice || info.choice === lastChoice ? currentValue() : '';
		lastChoice = info.choice;
		var value = -1 !== values.indexOf( chosen ) ? chosen : info.selected || '';
		el.value = value;
		setValue( value );
	}

	function slotKey() {
		var el = document.getElementById( 'order-perfdd-slot' );
		return ( el ? el.options.length : 0 ) + '|' + currentValue( SLOT );
	}

	function update() {
		var cart = data.select( 'wc/store/cart' ).getCartData();
		var info = cart && cart.extensions ? cart.extensions.perfdd : null;
		var el = select();
		var key = JSON.stringify( info ) + '|' + ( el ? el.options.length : 0 ) + '|' + currentValue() + '|' + slotKey();
		if ( busy || key === last || ! el ) {
			return; // Our own change, nothing changed, or the field is not on the page yet.
		}
		busy = true;
		try {
			apply( info );
			applySlot( info );
		} finally {
			busy = false;
		}
		last = JSON.stringify( info ) + '|' + el.options.length + '|' + currentValue() + '|' + slotKey();
	}

	data.subscribe( function () {
		try {
			update();
		} catch ( e ) {
			// Leave WooCommerce's field as it is: the server still checks the date (SPEC §6 rule 1).
		}
	} );
} )();
