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
		// "Hold my card and book" is wrong when they pick bank transfer.
		const bank = wc.wcBlocksRegistry?.getPaymentMethods?.().bacs;
		if ( bank && ! bank.placeOrderButtonLabel ) {
			bank.placeOrderButtonLabel = 'Send my booking';
		}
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

	// Delivery as its own line, apart from the gear. Once it has a price, WooCommerce shows that line itself.
	const DeliveryLine = ( { extensions } ) => {
		const how = wp.data.useSelect( ( select ) => ( select( wc.wcBlocksData.checkoutStore ).getAdditionalFields?.() || {} )[ 'ses/delivery' ], [] );
		return how === 'delivery' && ! extensions?.[ 'ses-delivery' ]?.price ? el( 'div', { className: 'ses-gst ses-delivery-line' }, el( 'span', null, 'Delivery, not in the total' ), el( 'span', null, 'We\'ll confirm' ) ) : null;
	};
	if ( wc.wcBlocksData.checkoutStore && wc.blocksCheckout.ExperimentalOrderMeta ) {
		wp.plugins.registerPlugin( 'ses-delivery', {
			render: () => el( wc.blocksCheckout.ExperimentalOrderMeta, null, el( DeliveryLine ) ),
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

	// Cart: "Clear cart" under the gear. It asks first.
	const button = ( text, className, onclick ) => Object.assign( document.createElement( 'button' ), { type: 'button', textContent: text, className, onclick } );
	if ( document.querySelector( '.wp-block-woocommerce-cart' ) ) {
		const bar = Object.assign( document.createElement( 'div' ), { className: 'ses-clear-list' } );
		const ask = () => {
			const yes = button( 'Yes, clear it', 'ses-clear-yes', () => {
				yes.disabled = true;
				yes.textContent = 'Clearing…';
				wp.apiFetch( { path: '/wc/store/v1/cart/items', method: 'DELETE' } ).then( () => window.location.assign( window.location.pathname ), () => {
					bar.replaceChildren( 'That didn\'t work. Please refresh the page and try again.' );
				} );
			} );
			bar.replaceChildren( 'Remove all gear from your cart?', yes, button( 'No, keep it', 'ses-clear-no', start ) );
			yes.focus();
		};
		const start = () => bar.replaceChildren( button( 'Clear cart', 'ses-clear-no', ask ) );
		start();
		const show = () => {
			const table = document.querySelector( '.wc-block-cart .wc-block-cart-items' );
			if ( table && ! bar.isConnected ) {
				table.after( bar );
			}
		};
		wp.data.subscribe( () => setTimeout( show, 50 ) );
		show();
	}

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

	// A small x to empty the boxes people retype most.
	const clearable = { 'hire-start': 'hire start date', 'hire-end': 'hire end date', venue: 'venue name', 'venue-address': 'event address' };
	const clear = ( input, name ) => {
		Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' ).set.call( input, '' );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		document.dispatchEvent( new CustomEvent( 'ses-cleared', { detail: name } ) );
		if ( input.type === 'date' ) {
			if ( name === 'hire-start' ) {
				document.querySelector( '.wc-block-checkout input[type="date"][id$="hire-end"]' )?.removeAttribute( 'min' );
			}
			if ( sent ) { // Back to the one-day price until there are two dates again.
				sent = '';
				wc.blocksCheckout.extensionCartUpdate( { namespace: 'ses-rentman-dates', data: {} } ).catch( () => {} );
			}
		} else {
			input.focus();
		}
	};
	const addTermsLink = () => {
		const row = document.querySelector( '.wc-block-checkout input[type="checkbox"][id$="ses-terms"]' )?.closest( '.wc-block-components-checkbox' );
		if ( row && window.sesRcCart?.terms && ! row.nextElementSibling?.matches( '.ses-terms-link' ) ) {
			row.after( Object.assign( document.createElement( 'a' ), { className: 'ses-terms-link', href: window.sesRcCart.terms, target: '_blank', rel: 'noopener', textContent: 'Read the hire terms (opens in a new tab)' } ) );
		}
	};
	// The price follows the answers, like the dates above.
	let told = '';
	const sendDelivery = () => {
		const fields = wp.data.select( checkoutStore ).getAdditionalFields() || {};
		const data = { how: fields[ 'ses/delivery' ] || '', where: fields[ 'ses/delivery-access' ] || '' };
		const now = data.how + '|' + data.where;
		const quote = wp.data.select( wc.wcBlocksData.cartStore ).getCartData().extensions?.[ 'ses-delivery' ] || {};
		if ( now === told || ( ! told && ! data.how && ! quote.price && ! quote.why ) ) {
			return;
		}
		told = now;
		wc.blocksCheckout.extensionCartUpdate( { namespace: 'ses-delivery', data } ).catch( () => {
			told = '';
		} );
	};
	// Delivery costs extra, and people have to know that before they book.
	const LATER = ' It isn\'t in the total yet. We\'ll confirm the price with you before you pay for it.';
	const WHY = {
		where: ' Tell us where we unload to see the price.',
		pin: ' To see the price, choose your event address from the list as you type. If you can\'t find it, we\'ll confirm the price with you before you pay for it.',
		carry: ' Stairs, lifts and long carries need extra crew too.' + LATER,
		big: ' This order may need a bigger vehicle.' + LATER,
		far: ' We don\'t have a set price for your area.' + LATER,
		request: LATER,
	};
	const addDeliveryNote = () => {
		sendDelivery();
		const box = document.querySelector( '.wc-block-checkout select[id$="ses-delivery"]' )?.closest( '.wc-blocks-components-select, .wc-block-components-select-input' );
		if ( ! box ) {
			return;
		}
		let note = document.querySelector( '.ses-delivery-note' );
		if ( ! note ) {
			note = Object.assign( document.createElement( 'div' ), { className: 'ses-delivery-note' } );
			note.setAttribute( 'role', 'status' );
			note.append( document.createElement( 'strong' ), document.createElement( 'span' ) );
		}
		// Under "Where do we unload?" when that shows, so the answer is right above the price.
		const where = document.querySelector( '.wc-block-checkout select[id$="ses-delivery-access"]' )?.closest( '.wc-blocks-components-select, .wc-block-components-select-input' );
		if ( ( where || box ).nextElementSibling !== note ) {
			( where || box ).after( note );
		}
		const quote = wp.data.select( wc.wcBlocksData.cartStore ).getCartData().extensions?.[ 'ses-delivery' ] || {};
		const text = quote.price
			? [ 'Delivery is $' + quote.price.toFixed( 2 ).replace( /\.00$/, '' ) + '.', ' That covers dropping off and collecting (' + ( quote.area === 'Local' ? 'local area' : quote.area ) + ', GST included), and it\'s now in your total.' ]
			: [ 'Delivery costs extra.', WHY[ quote.why ] || LATER ];
		text.forEach( ( words, i ) => {
			if ( note.childNodes[ i ].textContent !== words ) {
				note.childNodes[ i ].textContent = words;
			}
		} );
		note.classList.toggle( 'ses-delivery-priced', !! quote.price );
		note.hidden = ( wp.data.select( checkoutStore ).getAdditionalFields() || {} )[ 'ses/delivery' ] !== 'delivery';
	};
	const addClear = () => {
		addTermsLink();
		addDeliveryNote();
		Object.entries( clearable ).forEach( ( [ name, label ] ) => {
			const input = document.querySelector( '.wc-block-checkout input[id$="ses-' + name + '"]' );
			const row = input?.closest( '.wc-block-components-text-input' );
			if ( ! row ) {
				return;
			}
			let x = row.querySelector( '.ses-x' );
			if ( ! x ) {
				x = button( '×', input.type === 'date' ? 'ses-x ses-x-date' : 'ses-x', () => clear( row.querySelector( 'input' ), name ) );
				x.setAttribute( 'aria-label', 'Clear ' + label );
				row.append( x );
				row.classList.add( 'ses-has-x' );
			}
			x.hidden = ! input.value;
		} );
	};
	wp.data.subscribe( () => {
		clearTimeout( timer );
		timer = setTimeout( () => {
			sendDates();
			addClear();
		}, 400 );
	} );
	document.addEventListener( 'input', ( event ) => event.target.closest?.( '.ses-has-x' ) && setTimeout( addClear ) );
} )( window.wp, window.wc );
