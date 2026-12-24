/* Draws the QR code of the request number into every [data-qr] element of the return slip. */
( function () {
	document.querySelectorAll( '[data-qr]' ).forEach( function ( el ) {
		var qr = qrcode( 0, 'M' );
		qr.addData( el.getAttribute( 'data-qr' ) );
		qr.make();
		el.innerHTML = qr.createSvgTag( { cellSize: 4, margin: 0, scalable: true } );
	} );
}() );
