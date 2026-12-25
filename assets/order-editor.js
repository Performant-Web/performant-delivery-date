/**
 * Order screen: "Copy to customer note" puts the new date into WooCommerce's order note box as a note to the customer.
 * The owner reviews it and clicks WooCommerce's own "Add"; this script sends nothing (SPEC F7, §6 rule 6).
 */
( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.perfdd-copy-note' ) : null;
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		var note = document.getElementById( 'add_order_note' );
		var type = document.getElementById( 'order_note_type' );
		if ( ! note ) {
			return;
		}
		note.value = button.getAttribute( 'data-perfdd-note' ) || '';
		if ( type ) {
			type.value = 'customer';
		}
		note.focus();
	} );
}() );
