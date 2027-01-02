/* Visitor numbers for Google Analytics, Facebook and Microsoft Clarity. What is counted, and what is never sent: see class-ses-rc-stats.php. */
( function ( page ) {
	if ( ! page ) {
		return;
	}
	const store = ( area, key, value ) => {
		try {
			if ( value === undefined ) {
				return window[ area ].getItem( key );
			}
			return value === null ? window[ area ].removeItem( key ) : window[ area ].setItem( key, value );
		} catch ( e ) {
			return null; // Storage is blocked.
		}
	};

	// "Don't count this device", for staff. /?ses-stats=off and /?ses-stats=on. Signing in as staff does it too.
	const OFF = 'ses-stats-off';
	const asked = new URLSearchParams( location.search ).get( 'ses-stats' );
	if ( asked === 'off' || page.staff ) {
		store( 'localStorage', OFF, '1' );
	} else if ( asked === 'on' ) {
		store( 'localStorage', OFF, null );
	}
	const off = page.staff || store( 'localStorage', OFF ) === '1';
	if ( asked === 'off' || asked === 'on' ) {
		const note = Object.assign( document.createElement( 'p' ), { textContent: off ? 'Done. Visits from this device are not counted.' : 'Visits from this device are counted again.' } );
		note.setAttribute( 'role', 'status' );
		note.style.cssText = 'position:fixed;z-index:99999;left:16px;right:16px;bottom:16px;margin:0;padding:16px 20px;background:#231F20;color:#fff;border-radius:4px;font-size:18px;text-align:center';
		document.body.append( note );
	}

	// Anything that looks like an email or a phone number stays here.
	const isPrivate = ( text ) => /@|%40/.test( text ) || /(?:\d[\s().+-]*){8,}/.test( text );
	const safe = ( text ) => ( isPrivate( text ) ? '(removed)' : text );
	const KEEP = /^(utm_[a-z_]+|gclid|gbraid|wbraid|srsltid|s|post_type|ses_next)$/;
	const cleanUrl = ( address ) => {
		try {
			const url = new URL( address );
			if ( url.host !== location.host ) {
				return url.origin + '/';
			}
			const query = new URLSearchParams();
			url.searchParams.forEach( ( value, key ) => KEEP.test( key ) && query.append( key, key === 's' || /@/.test( value ) ? safe( value ) : value ) );
			const path = url.pathname.replace( /\/(order-received|order-pay|view-order)\/.*/, '/$1/' );
			return url.origin + path + ( query.toString() ? '?' + query : '' );
		} catch ( e ) {
			return '';
		}
	};

	// Google's script can read what people type into a form, so it never gets to see a page that has one.
	const term = new URLSearchParams( location.search ).get( 's' ) || '';
	const fromHere = document.referrer.startsWith( location.origin + '/' );
	const sealed = page.sealed || isPrivate( term ) || /@|%40/.test( location.search ) || ( fromHere && cleanUrl( document.referrer ) !== document.referrer ) || !! document.querySelector( 'input[type="email"],input[type="tel"],textarea' );

	const sent = []; // Everything counted on this page. On the test site this is where it ends.
	let google = null;
	const waiting = [];
	const gtag = function () {
		// eslint-disable-next-line prefer-rest-params
		( google || waiting ).push( arguments );
	};
	const send = ( name, details = {} ) => {
		const data = { ...details };
		if ( data.search_term !== undefined ) {
			data.search_term = safe( data.search_term );
		}
		sent.push( [ name, data ] );
		if ( page.live && ! off ) {
			if ( page.id ) {
				gtag( 'event', name, data );
			}
			facebook( name, data );
		}
	};
	window.sesStats = { sent, sealed, off, live: page.live };

	const about = {
		page_location: cleanUrl( location.href ),
		page_referrer: cleanUrl( document.referrer ),
		page_title: isPrivate( document.title ) || isPrivate( term ) ? 'Search' : document.title,
	};
	window.sesStats.about = about;

	// Europe, the UK and Switzerland need a yes first, and we don't ask. Google works out the country itself.
	let zone = '';
	try {
		zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
	} catch ( e ) {} // Too old to say.
	const europe = /^(Europe\/|Atlantic\/(Azores|Canary|Faroe|Madeira|Reykjavik)|Asia\/(Nicosia|Famagusta)|Arctic\/|GB|Eire|Portugal|Poland|Iceland)/.test( zone );

	// Facebook gets a picture request for each step. Its own script, which can read the page, is never loaded.
	const FACEBOOK = {
		view_item: 'ViewContent',
		add_to_cart: 'AddToCart',
		begin_checkout: 'InitiateCheckout',
		add_payment_info: 'AddPaymentInfo',
		purchase: 'Purchase',
		generate_lead: 'Lead',
		sign_up: 'CompleteRegistration',
		phone_click: 'Contact',
		email_click: 'Contact',
	};
	const cookie = ( name ) => document.cookie.split( '; ' ).find( ( part ) => part.startsWith( name + '=' ) )?.slice( name.length + 1 ) || '';
	const remember = ( name, value ) => {
		document.cookie = name + '=' + value + '; path=/; max-age=7776000; SameSite=Lax; domain=' + location.hostname.replace( /^www\./, '' );
		return value;
	};
	let told = 0;
	const tell = ( event, details = {} ) => {
		const click = new URLSearchParams( location.search ).get( 'fbclid' ) || '';
		const from = /^[\w-]{10,500}$/.test( click ) && ! cookie( '_fbc' ).endsWith( '.' + click ) ? remember( '_fbc', 'fb.1.' + Date.now() + '.' + click ) : cookie( '_fbc' );
		const query = new URLSearchParams( {
			id: page.pixel,
			ev: event,
			dl: about.page_location,
			rl: about.page_referrer,
			if: 'false',
			ts: Date.now() + told++,
			fbp: cookie( '_fbp' ) || remember( '_fbp', 'fb.1.' + Date.now() + '.' + Math.floor( 1e9 + Math.random() * 9e9 ) ),
		} );
		if ( from ) {
			query.set( 'fbc', from );
		}
		Object.keys( details ).forEach( ( key ) => query.set( 'cd[' + key + ']', details[ key ] ) );
		const picture = new Image( 1, 1 );
		picture.referrerPolicy = 'origin';
		picture.src = 'https://www.facebook.com/tr/?' + query;
	};
	const facebook = ( name, data = {} ) => {
		if ( ! page.pixel || europe || ! FACEBOOK[ name ] ) {
			return;
		}
		tell( FACEBOOK[ name ], data.items ? {
			value: data.value,
			currency: data.currency,
			content_type: 'product',
			content_ids: JSON.stringify( data.items.map( ( item ) => item.item_id ) ),
			num_items: data.items.reduce( ( sum, item ) => sum + item.quantity, 0 ),
		} : {} );
	};
	if ( page.live && ! off && page.pixel && ! europe ) {
		tell( 'PageView' );
		if ( term ) {
			tell( 'Search', { search_string: safe( term ) } );
		}
	}

	// Clarity films the page, so never one with a form, and never a signed-in customer (then there is no ID here).
	if ( page.live && ! off && page.clarity && ! sealed ) {
		window.clarity = window.clarity || function () {
			// eslint-disable-next-line prefer-rest-params
			( window.clarity.q = window.clarity.q || [] ).push( arguments );
		};
		window.clarity( 'consentv2', { ad_Storage: 'denied', analytics_Storage: europe ? 'denied' : 'granted' } );
		document.head.append( Object.assign( document.createElement( 'script' ), { async: true, src: 'https://www.clarity.ms/tag/' + page.clarity } ) );
	}

	const start = ( win ) => {
		google = win.dataLayer = win.dataLayer || [];
		waiting.splice( 0 ).forEach( ( args ) => google.push( args ) );
		const script = win.document.createElement( 'script' );
		script.async = true;
		script.src = 'https://www.googletagmanager.com/gtag/js?id=' + page.id;
		win.document.head.append( script );
	};
	if ( page.live && ! off && page.id ) {
		const no = { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' };
		gtag( 'consent', 'default', { ...no, analytics_storage: 'granted' } );
		// Europe, the UK and Switzerland need a yes first, and we don't ask, so no cookies there.
		gtag( 'consent', 'default', { ...no, analytics_storage: 'denied', region: 'AT BE BG CH CY CZ DE DK EE ES FI FR GB GR HR HU IE IS IT LI LT LU LV MT NL NO PL PT RO SE SI SK'.split( ' ' ) } );
		gtag( 'set', about );
		gtag( 'js', new Date() );
		gtag( 'config', page.id, { ...about, allow_google_signals: false, allow_ad_personalization_signals: false } );
		if ( sealed ) {
			const frame = Object.assign( document.createElement( 'iframe' ), { title: 'Visitor count', tabIndex: -1, referrerPolicy: 'no-referrer' } );
			frame.style.cssText = 'position:absolute;left:0;top:0;width:100px;height:100px;border:0;opacity:0;pointer-events:none'; // Not hidden or tiny: Google would count the page as read to the end.
			frame.setAttribute( 'aria-hidden', 'true' );
			frame.addEventListener( 'load', () => start( frame.contentWindow ), { once: true } );
			frame.src = page.frame;
			document.body.append( frame );
		} else {
			start( window );
		}
	}

	// Made an account a moment ago?
	if ( document.cookie.split( '; ' ).includes( page.cookie + '=1' ) ) {
		document.cookie = page.cookie + '=; path=/; max-age=0';
		send( 'sign_up' );
	}

	const STARTED = 'ses-stats-checkout';
	page.events.forEach( ( [ name, details ] ) => {
		if ( name === 'begin_checkout' ) { // The sign-in page and the form after it are one checkout.
			if ( store( 'sessionStorage', STARTED ) ) {
				return;
			}
			store( 'sessionStorage', STARTED, '1' );
		}
		if ( name === 'purchase' ) {
			const key = 'ses-stats-booking-' + details.transaction_id;
			if ( store( 'localStorage', key ) ) {
				return;
			}
			store( 'localStorage', key, '1' );
			store( 'sessionStorage', STARTED, null );
		}
		send( name, details );
	} );

	// Into the cart: from the gear's own page, and from a list.
	const view = page.events.find( ( event ) => event[ 0 ] === 'view_item' );
	const added = ( item, quantity ) => send( 'add_to_cart', { currency: 'AUD', value: Math.round( item.price * quantity * 100 ) / 100, items: [ { ...item, quantity } ] } );
	document.addEventListener( 'submit', ( event ) => {
		if ( view && event.target.matches( 'form.cart' ) ) {
			added( view[ 1 ].items[ 0 ], parseInt( event.target.querySelector( '[name="quantity"]' )?.value, 10 ) || 1 );
		}
	} );
	if ( window.jQuery ) {
		window.jQuery( document.body ).on( 'added_to_cart', ( event, parts, hash, button ) => {
			const item = button?.[ 0 ]?.dataset.sesItem;
			if ( item ) {
				added( JSON.parse( item ), 1 );
			}
		} );
	}

	// Calls, emails and contact form messages. Only that it happened.
	document.addEventListener( 'click', ( event ) => {
		const link = event.target.closest?.( 'a[href^="tel:"],a[href^="mailto:"]' );
		if ( link ) {
			send( link.protocol === 'tel:' ? 'phone_click' : 'email_click' );
		}
	} );
	document.querySelectorAll( '.wp-block-themeisle-blocks-form' ).forEach( ( form ) => {
		const watch = new MutationObserver( () => {
			if ( form.querySelector( '.o-success' ) ) {
				watch.disconnect();
				send( 'generate_lead' );
			}
		} );
		watch.observe( form, { subtree: true, childList: true, attributes: true, attributeFilter: [ 'class' ] } );
	} );

	// Booking form: dates and delivery filled in, then "Hold my card and book" pressed.
	const data = window.wp?.data;
	const { checkoutStore, paymentStore } = window.wc?.wcBlocksData || {};
	const begun = page.events.find( ( event ) => event[ 0 ] === 'begin_checkout' );
	if ( data && checkoutStore && begun && document.querySelector( '.wp-block-woocommerce-checkout' ) ) {
		const steps = {
			add_shipping_info() {
				const fields = data.select( checkoutStore ).getAdditionalFields?.() || {};
				return fields[ 'ses/hire-start' ] && fields[ 'ses/hire-end' ] && fields[ 'ses/delivery' ] ? { shipping_tier: fields[ 'ses/delivery' ] } : null;
			},
			add_payment_info() {
				const checkout = data.select( checkoutStore );
				return checkout.isProcessing() || checkout.isAfterProcessing() ? { payment_type: data.select( paymentStore )?.getActivePaymentMethod?.() || 'request' } : null;
			},
		};
		const stop = data.subscribe( () => {
			Object.keys( steps ).forEach( ( name ) => {
				const details = steps[ name ]();
				if ( details ) {
					delete steps[ name ];
					send( name, { ...begun[ 1 ], ...details } );
				}
			} );
			if ( ! Object.keys( steps ).length ) {
				stop();
			}
		} );
	}
} )( window.sesRcStats );
