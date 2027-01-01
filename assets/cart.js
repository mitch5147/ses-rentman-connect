/*
 * Gear priced on request: no $0.00 in the cart and checkout. See on_request_line() in class-ses-rc-shop.php.
 * Hire dates: the total follows them as soon as both are in. See accept_dates() in class-ses-rc-guest.php.
 */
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

	const { checkoutStore } = wc.wcBlocksData;
	if ( ! checkoutStore || ! document.querySelector( '.wp-block-woocommerce-checkout' ) ) {
		return;
	}
	const isDate = ( text ) => /^\s*\d{1,2}[/.-]\d{1,2}[/.-]\d{4}\s*$/.test( text || '' );
	let sent = '';
	let timer = null;
	const sendDates = () => {
		const fields = wp.data.select( checkoutStore ).getAdditionalFields() || {};
		const start = fields[ 'ses/hire-start' ];
		const end = fields[ 'ses/hire-end' ];
		const both = start + '|' + end;
		if ( both === sent || ! isDate( start ) || ! isDate( end ) ) {
			return;
		}
		sent = both;
		wc.blocksCheckout.extensionCartUpdate( { namespace: 'ses-rentman-dates', data: { start, end } } ).catch( () => {
			sent = '';
		} );
	};
	wp.data.subscribe( () => {
		clearTimeout( timer );
		timer = setTimeout( sendDates, 400 );
	} );
} )( window.wp, window.wc );
