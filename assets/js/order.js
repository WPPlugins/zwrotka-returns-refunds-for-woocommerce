/* Order screen: pick the request a refund is for. */
jQuery( function ( $ ) {
	var data = window.zwrotkaOrder;
	var picked = function () {
		var box = document.querySelector( '.wc-order-refund-items .' + data.template );
		return box && box.querySelector( 'input' ).checked ? box.querySelector( 'select' ).value : '';
	};
	// The order items panel is re-rendered by WooCommerce, so the field is added when the panel opens.
	// Capture phase: WooCommerce's own click handler stops the event from bubbling.
	document.addEventListener( 'click', function ( event ) {
		var actions = document.querySelector( '.wc-order-refund-items .refund-actions' );
		var template = document.getElementById( data.template );
		if ( event.target.closest( 'button.refund-items' ) && actions && template && ! document.querySelector( '.wc-order-refund-items .' + data.template ) ) {
			actions.parentNode.insertBefore( template.content.cloneNode( true ), actions );
		}
	}, true );
	$( document ).on( 'change', '.wc-order-refund-items .' + data.template + ' input', function () {
		this.closest( 'div' ).querySelector( 'select' ).disabled = ! this.checked;
	} );
	$.ajaxPrefilter( function ( options ) {
		if ( 'string' === typeof options.data && -1 !== options.data.indexOf( 'action=woocommerce_refund_line_items' ) && picked() ) {
			options.data += '&' + data.field + '=' + encodeURIComponent( picked() );
		}
	} );
} );
