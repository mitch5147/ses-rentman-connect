/* Apple Pay and Google Pay wait for the booking form, and send what the guest typed. See class-ses-rc-wallets.php. */
( function ( wp, wc ) {
	if ( ! wp || ! wp.data || ! wc || ! wc.wcBlocksData ) {
		return;
	}
	const { cartStore, checkoutStore, validationStore } = wc.wcBlocksData;
	const select = wp.data.select;

	const missing = () => select( validationStore ).hasValidationErrors();
	const busy = () => select( checkoutStore ).isCalculating() || select( cartStore ).isCustomerDataUpdating();

	let waiting = null;
	const update = () => {
		const now = missing() || busy();
		if ( now !== waiting ) {
			waiting = now;
			document.body.classList.toggle( 'ses-wallet-wait', now );
		}
	};
	wp.data.subscribe( update );
	update();

	// The buttons let clicks through while waiting, so a click lands here and shows what is missing.
	document.addEventListener( 'click', ( event ) => {
		if ( ! waiting || ! event.target.closest( '.wc-block-components-express-payment__event-buttons' ) || ! missing() ) {
			return;
		}
		wp.data.dispatch( validationStore ).showAllValidationErrors();
		setTimeout( () => {
			const field = document.querySelector( '.wc-block-checkout .has-error input, .wc-block-checkout .has-error select' );
			if ( field ) {
				field.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				field.focus( { preventScroll: true } );
			}
		}, 100 );
	} );

	wp.hooks.addFilter( 'wcstripe.express-checkout.cart-place-order-extension-data', 'ses-rentman-connect', ( data ) => {
		const customer = select( cartStore ).getCustomerData();
		return {
			...data,
			'ses-rentman-wallet': {
				billing_address: customer.billingAddress,
				shipping_address: customer.shippingAddress,
				total: select( cartStore ).getCartTotals().total_price,
			},
		};
	} );
} )( window.wp, window.wc );
