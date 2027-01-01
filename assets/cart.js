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

	// GST on its own line under the total. Prices already include it.
	const el = wp.element.createElement;
	const Gst = ( { cart } ) => {
		const totals = cart?.cartTotals || {};
		const gst = Math.round( parseInt( totals.total_price || 0, 10 ) / 11 );
		if ( ! gst ) {
			return null;
		}
		const unit = totals.currency_minor_unit ?? 2;
		const price = ( totals.currency_prefix ?? '$' ) + ( gst / 10 ** unit ).toFixed( unit ).replace( /\B(?=(\d{3})+(?!\d))/g, ',' ) + ( totals.currency_suffix ?? '' );
		return el( 'div', { className: 'ses-gst' }, el( 'span', null, 'GST (10%), included in total' ), el( 'span', null, price ) );
	};
	if ( window.sesRcCart?.gst && wc.blocksCheckout.ExperimentalOrderMeta ) {
		wp.plugins.registerPlugin( 'ses-gst', {
			render: () => el( wc.blocksCheckout.ExperimentalOrderMeta, null, el( Gst ) ),
			scope: 'woocommerce-checkout',
		} );
	}

	// A click anywhere in a date box opens the calendar, and the end date can't be before the start.
	const dateBox = ( target ) => ( target?.matches?.( '.wc-block-checkout input[type="date"]' ) ? target : null );
	document.addEventListener( 'click', ( event ) => {
		try {
			dateBox( event.target )?.showPicker();
		} catch ( e ) {} // Older browsers open it from the calendar icon.
	} );

	const { checkoutStore } = wc.wcBlocksData;
	if ( ! checkoutStore || ! document.querySelector( '.wp-block-woocommerce-checkout' ) ) {
		return;
	}
	const isDate = ( text ) => /^\d{4}-\d{2}-\d{2}$/.test( text || '' );
	let sent = '';
	let timer = null;
	const sendDates = () => {
		const fields = wp.data.select( checkoutStore ).getAdditionalFields() || {};
		const start = fields[ 'ses/hire-start' ];
		const end = fields[ 'ses/hire-end' ];
		const endBox = document.querySelector( '.wc-block-checkout input[type="date"][id$="hire-end"]' );
		if ( endBox && isDate( start ) ) {
			endBox.min = start;
		}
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
