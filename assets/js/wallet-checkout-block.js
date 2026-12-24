/* "Use store credit" checkbox for the Checkout block. Plain script: only WordPress/WooCommerce globals, no build. */
( function ( wp, wc ) {
	const { registerPlugin } = wp.plugins;
	const { createElement: h } = wp.element;
	const { useSelect } = wp.data;
	const { ExperimentalOrderMeta, extensionCartUpdate } = wc.blocksCheckout;
	const namespace = wc.wcSettings.getSetting( 'wa-zwrotka-wallet_data' ).namespace;

	function Wallet() {
		const data = useSelect( ( select ) => {
			const cart = select( wc.wcBlocksData.CART_STORE_KEY ).getCartData();
			return ( cart.extensions || {} )[ namespace ] || null;
		}, [] );
		if ( ! data || ! data.available ) {
			return null;
		}
		return h(
			'label',
			{ className: 'wa-zwrotka-wallet-use' },
			h( 'input', {
				type: 'checkbox',
				checked: !! data.applied,
				onChange: ( e ) =>
					extensionCartUpdate( { namespace, data: { use: e.target.checked } } ),
			} ),
			' ' + data.label + ' (' + data.display + ')'
		);
	}

	registerPlugin( namespace, {
		scope: 'woocommerce-checkout',
		render: () => h( ExperimentalOrderMeta, null, h( Wallet ) ),
	} );
} )( window.wp, window.wc );
