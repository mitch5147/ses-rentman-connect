/* Address suggestions and the map pin at checkout, by Geoapify. */
( function ( wp, wc, config ) {
	if ( ! config || ! config.key ) {
		return;
	}
	const API = 'https://api.geoapify.com/v1/geocode/';
	const SYDNEY = [ -33.8688, 151.2093 ];
	const STATES = { 'New South Wales': 'NSW', Victoria: 'VIC', Queensland: 'QLD', 'South Australia': 'SA', 'Western Australia': 'WA', Tasmania: 'TAS', 'Northern Territory': 'NT', 'Australian Capital Territory': 'ACT' };
	const cache = new Map();

	const get = async ( path, params ) => {
		const query = new URLSearchParams( { ...params, format: 'json', lang: 'en', apiKey: config.key } );
		const reply = await fetch( API + path + '?' + query, { referrerPolicy: 'strict-origin-when-cross-origin' } );
		return reply.ok ? ( await reply.json() ).results || [] : [];
	};

	const label = ( place ) => ( place.formatted || '' ).replace( /,\s*Australia$/, '' );

	// Many Australian house numbers aren't on the map: keep the number the customer typed.
	const withNumber = ( place, typed ) => {
		const number = ( typed.trim().match( /^(?:unit\s+)?\d+[a-z]?(?:\s*[/-]\s*\d+[a-z]?)?(?=\s)/i ) || [] )[ 0 ];
		if ( ! number || place.housenumber || ! place.street || ! label( place ).startsWith( place.street ) ) {
			return place;
		}
		return { ...place, housenumber: number, formatted: number + ' ' + place.formatted };
	};

	const search = async ( typed, country = 'au' ) => {
		const text = typed.trim();
		if ( text.length < 4 ) {
			return [];
		}
		const key = country + ':' + text.toLowerCase();
		if ( ! cache.has( key ) ) {
			const params = { text, filter: 'countrycode:' + country.toLowerCase(), limit: 5 };
			if ( country.toLowerCase() === 'au' ) {
				params.bias = 'proximity:' + SYDNEY[ 1 ] + ',' + SYDNEY[ 0 ];
			}
			const seen = new Set();
			cache.set( key, ( await get( 'autocomplete', params ) ).map( ( place ) => withNumber( place, text ) ).filter( ( place ) => {
				const fresh = label( place ) && ! seen.has( label( place ) );
				seen.add( label( place ) );
				return fresh;
			} ) );
		}
		return cache.get( key );
	};

	/* ---------- Billing address: WooCommerce shows the list, we supply it ---------- */

	const found = new Map();
	let billingTimer = null;
	wc?.addressAutocomplete?.registerAddressAutocompleteProvider?.( {
		id: 'ses-geoapify',
		canSearch: () => true,
		search: ( text, country ) => new Promise( ( resolve ) => {
			clearTimeout( billingTimer );
			billingTimer = setTimeout( async () => {
				try {
					resolve( ( await search( text, country ) ).map( ( place ) => {
						const id = place.place_id || label( place );
						found.set( id, place );
						return { id, label: label( place ), matchedSubstrings: [] };
					} ) );
				} catch ( e ) {
					resolve( [] );
				}
			}, 300 );
		} ),
		select: async ( id ) => {
			const place = found.get( id ) || {};
			return {
				address_1: [ place.housenumber, place.street ].filter( Boolean ).join( ' ' ) || place.address_line1 || '',
				address_2: '',
				city: place.suburb || place.city || '',
				state: STATES[ place.state ] || place.state_code || '',
				postcode: place.postcode || '',
				country: ( place.country_code || 'au' ).toUpperCase(),
			};
		},
	} );

	/* ---------- Event address and map pin ---------- */

	const make = ( tag, props = {}, ...children ) => {
		const node = Object.assign( document.createElement( tag ), props );
		node.append( ...children );
		return node;
	};
	let pin = config.pin || null; // { lat, lon, number, street, postcode, city }
	let map = null;
	let marker = null;
	let input = null;

	const save = () => {
		wc.blocksCheckout.extensionCartUpdate( { namespace: 'ses-venue-pin', data: pin || {} } ).catch( () => {} );
	};

	const box = make( 'div', { className: 'ses-venue' } );
	const list = make( 'ul', { className: 'ses-places', id: 'ses-places', hidden: true } );
	list.setAttribute( 'role', 'listbox' );
	const open = make( 'button', { type: 'button', className: 'ses-pin-open', textContent: '📍 Drop a pin on the map' } );
	const note = make( 'p', { className: 'ses-pin-note', textContent: 'Drag the pin, or tap the map, to show the exact spot.' } );
	const remove = make( 'button', { type: 'button', className: 'ses-pin-open', textContent: 'Remove pin' } );
	const canvas = make( 'div', { className: 'ses-map' } );
	const mapBox = make( 'div', { hidden: true }, note, canvas, remove );
	box.append( list, open, mapBox );

	const load = ( () => {
		let ready = null;
		return () => ( ready = ready || new Promise( ( resolve, reject ) => {
			document.head.append( make( 'link', { rel: 'stylesheet', href: config.leaflet + 'leaflet.css' } ) );
			document.head.append( make( 'script', { src: config.leaflet + 'leaflet.js', onload: resolve, onerror: reject } ) );
		} ) );
	} )();

	const place = ( lat, lon ) => {
		const L = window.L;
		if ( ! marker ) {
			const icon = L.divIcon( {
				className: '',
				iconSize: [ 36, 48 ],
				iconAnchor: [ 18, 46 ],
				html: '<svg width="36" height="48" viewBox="0 0 36 48"><path d="M18 46C18 46 34 28 34 17A16 16 0 1 0 2 17C2 28 18 46 18 46Z" fill="#0300B4" stroke="#fff" stroke-width="2"/><circle cx="18" cy="17" r="6" fill="#fff"/></svg>',
			} );
			marker = L.marker( [ lat, lon ], { icon, draggable: true, autoPan: true, title: 'Event location' } ).addTo( map );
			marker.on( 'dragend', () => dropped( marker.getLatLng() ) );
		}
		marker.setLatLng( [ lat, lon ] );
		remove.hidden = false;
	};

	const showMap = async ( centre, zoom ) => {
		try {
			await load();
		} catch ( e ) {
			return;
		}
		open.hidden = true;
		mapBox.hidden = false;
		if ( ! map ) {
			const L = window.L;
			map = L.map( canvas, { scrollWheelZoom: false } ).setView( centre, zoom );
			map.attributionControl.setPrefix( false );
			L.tileLayer( 'https://maps.geoapify.com/v1/tile/osm-bright/{z}/{x}/{y}{r}.png?apiKey=' + encodeURIComponent( config.key ), {
				maxZoom: 20,
				attribution: 'Powered by <a href="https://www.geoapify.com/" target="_blank" rel="noopener">Geoapify</a> | © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors © OpenMapTiles',
			} ).addTo( map );
			map.on( 'click', ( event ) => dropped( event.latlng ) );
		} else {
			map.invalidateSize();
			map.setView( centre, zoom );
		}
	};

	const typeIn = ( text ) => {
		Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' ).set.call( input, text );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	};

	// The pin was dropped by hand. Fill in the address only if there isn't one: the customer's own words win.
	const dropped = async ( { lat, lng } ) => {
		pin = { ...( pin || {} ), lat, lon: lng };
		place( lat, lng );
		save();
		if ( input.value.trim() ) {
			return;
		}
		try {
			const [ near ] = await get( 'reverse', { lat, lon: lng } );
			if ( near && ! input.value.trim() ) {
				pin = { ...pin, ...parts( near ) };
				typeIn( label( near ) );
				save();
			}
		} catch ( e ) {}
	};

	const parts = ( item ) => ( {
		number: item.housenumber || '',
		street: item.street || '',
		postcode: item.postcode || '',
		city: item.suburb || item.city || '',
	} );

	const unpin = () => {
		pin = null;
		marker?.remove();
		marker = null;
		mapBox.hidden = true;
		open.hidden = false;
		save();
	};
	remove.addEventListener( 'click', unpin );
	open.addEventListener( 'click', async () => {
		let centre = SYDNEY;
		let zoom = 11;
		try {
			const [ near ] = await search( input.value );
			if ( near ) {
				centre = [ near.lat, near.lon ];
				zoom = 16;
			}
		} catch ( e ) {}
		await showMap( centre, zoom );
		remove.hidden = ! marker;
	} );

	let results = [];
	let active = -1;
	let timer = null;
	let asked = 0;
	const close = () => {
		list.hidden = true;
		active = -1;
		asked++;
		clearTimeout( timer );
		input?.setAttribute( 'aria-expanded', 'false' );
		input?.removeAttribute( 'aria-activedescendant' );
	};
	const pick = async ( item ) => {
		close();
		pin = { lat: item.lat, lon: item.lon, ...parts( item ) };
		typeIn( label( item ) );
		close();
		save();
		await showMap( [ item.lat, item.lon ], 17 );
		if ( map && pin ) {
			place( pin.lat, pin.lon );
		}
	};
	const mark = ( index ) => {
		active = index;
		[ ...list.querySelectorAll( '[role=option]' ) ].forEach( ( row, i ) => row.setAttribute( 'aria-selected', i === index ) );
		input.setAttribute( 'aria-activedescendant', 'ses-place-' + index );
	};
	const suggest = async () => {
		const mine = ++asked;
		try {
			results = await search( input.value );
		} catch ( e ) {
			results = [];
		}
		if ( mine !== asked || document.activeElement !== input ) {
			return;
		}
		if ( ! results.length ) {
			close();
			return;
		}
		list.replaceChildren( ...results.map( ( item, i ) => {
			const row = make( 'li', { id: 'ses-place-' + i, textContent: label( item ) } );
			row.setAttribute( 'role', 'option' );
			row.addEventListener( 'mousedown', ( event ) => event.preventDefault() );
			row.addEventListener( 'click', () => pick( item ) );
			return row;
		} ), make( 'li', { className: 'ses-places-by', textContent: 'Powered by Geoapify' } ) );
		list.lastChild.setAttribute( 'role', 'presentation' );
		active = -1;
		list.hidden = false;
		input.setAttribute( 'aria-expanded', 'true' );
	};

	const onInput = ( event ) => {
		if ( ! event.isTrusted ) {
			return; // Filled in by us.
		}
		// A different street was typed, so the old pin is for somewhere else.
		const text = input.value.toLowerCase();
		if ( pin && ( ! text.trim() || ( pin.street && ! text.includes( pin.street.toLowerCase() ) ) ) ) {
			unpin();
		}
		clearTimeout( timer );
		timer = setTimeout( suggest, 300 );
	};
	const onKey = ( event ) => {
		if ( list.hidden ) {
			return;
		}
		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			mark( ( active + ( event.key === 'ArrowDown' ? 1 : active < 0 ? 0 : -1 ) + results.length ) % results.length );
		} else if ( event.key === 'Enter' && active >= 0 ) {
			event.preventDefault();
			pick( results[ active ] );
		} else if ( event.key === 'Escape' ) {
			close();
		}
	};

	// React draws the field, and may draw it again: keep our part right under it.
	const attach = () => {
		const field = document.querySelector( '.wc-block-checkout input[id$="ses-venue-address"], .wc-block-checkout input[id$="ses/venue-address"]' );
		if ( ! field ) {
			return;
		}
		const row = field.closest( '.wc-block-components-text-input' );
		if ( row.nextElementSibling !== box ) {
			row.after( box );
		}
		if ( field === input ) {
			return;
		}
		input = field;
		input.autocomplete = 'off';
		input.setAttribute( 'role', 'combobox' );
		input.setAttribute( 'aria-autocomplete', 'list' );
		input.setAttribute( 'aria-controls', 'ses-places' );
		input.setAttribute( 'aria-expanded', 'false' );
		input.addEventListener( 'input', onInput );
		input.addEventListener( 'keydown', onKey );
		input.addEventListener( 'blur', close );
		if ( pin && ! map ) {
			showMap( [ pin.lat, pin.lon ], 17 ).then( () => map && pin && place( pin.lat, pin.lon ) );
		}
	};
	let waiting = null;
	wp.data.subscribe( () => {
		clearTimeout( waiting );
		waiting = setTimeout( attach, 100 );
	} );
	attach();
} )( window.wp, window.wc, window.sesRcPlaces );
