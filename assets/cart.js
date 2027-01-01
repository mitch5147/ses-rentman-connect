/* Gear priced on request: no $0.00 in the cart and checkout. See on_request_line() in class-ses-rc-shop.php. */
( function ( wp, wc ) {
	if ( ! wp || ! wp.data || ! wc || ! wc.blocksCheckout || ! wc.wcBlocksData ) {
		return;
	}
	const onRequest = ( item ) => ( item?.item_data || [] ).some( ( row ) => ( row.key || row.name ) === 'Price' && row.value === 'On request' );
	const { registerCheckoutFilters } = wc.blocksCheckout;
	const items = () => wp.data.select( wc.wcBlocksData.cartStore ).getCartData().items || [];

	registerCheckoutFilters( 'ses-rentman-connect', {
		cartItemClass: ( value, extensions, args ) => ( onRequest( args?.cartItem ) ? ( value + ' ses-on-request' ).trim() : value ),
		totalLabel: ( value ) => {
			const list = items();
			if ( ! list.some( onRequest ) ) {
				return value;
			}
			return list.every( onRequest ) ? 'We\'ll send you the price' : 'Total, not counting gear priced on request';
		},
	} );

	const update = () => {
		const list = items();
		document.body.classList.toggle( 'ses-all-on-request', list.length > 0 && list.every( onRequest ) );
	};
	wp.data.subscribe( update );
	update();
} )( window.wp, window.wc );
