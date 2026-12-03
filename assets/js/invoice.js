/**
 * Print one invoice without printing the rest of the page.
 *
 * The print stylesheet hides everything except .checkflow-invoice, so the
 * shopper gets the invoice alone in the browser's print / save-as-PDF dialog.
 */
( function () {
	'use strict';

	function printInvoice( button ) {
		var scope = button.closest( '.checkflow-invoice' );
		document.body.classList.add( 'checkflow-invoice-printing' );
		document.querySelectorAll( '.checkflow-invoice' ).forEach( function ( invoice ) {
			invoice.classList.toggle( 'is-printing', ! scope || invoice === scope );
		} );
		var cleanup = function () {
			document.body.classList.remove( 'checkflow-invoice-printing' );
			document.querySelectorAll( '.checkflow-invoice.is-printing' ).forEach( function ( invoice ) {
				invoice.classList.remove( 'is-printing' );
			} );
			window.removeEventListener( 'afterprint', cleanup );
		};
		window.addEventListener( 'afterprint', cleanup );
		window.print();
		window.setTimeout( cleanup, 2000 );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-checkflow-invoice-print]' ) : null;
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		printInvoice( button );
	} );
} )();
