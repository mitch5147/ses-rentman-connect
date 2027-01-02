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

	// Venues by name. Geoapify's place-only search misses parks and its open search misses some halls, so ask both.
	const NOT_VENUES = /^(public_transport|parking|highway|railway|service\.vehicle)/;
	const plain = ( text ) => ( text || '' ).toLowerCase().replace( /^the\s+/, '' ).replace( /[^a-z0-9]+/g, ' ' ).trim();
	const searchVenues = async ( typed ) => {
		const text = typed.trim();
		if ( text.length < 3 ) {
			return [];
		}
		const key = 'venue:' + text.toLowerCase();
		if ( ! cache.has( key ) ) {
			const params = { text, filter: 'countrycode:au', bias: 'proximity:' + SYDNEY[ 1 ] + ',' + SYDNEY[ 0 ], limit: 8 };
			const [ places, any ] = await Promise.all( [ get( 'autocomplete', { ...params, type: 'amenity' } ), get( 'autocomplete', params ).catch( () => [] ) ] );
			const wanted = plain( text );
			const score = ( item ) => ( plain( item.name ) === wanted ? 0 : plain( item.name ).startsWith( wanted ) ? 1 : plain( item.name ).includes( wanted ) ? 2 : 3 );
			const seen = new Set();
			cache.set( key, [ ...places, ...any ].filter( ( item ) => {
				const same = plain( item.name ) + '|' + ( item.street || item.suburb || item.city || '' );
				const keep = item.name && item.result_type === 'amenity' && ! NOT_VENUES.test( item.category || '' ) && ! /\b(opp|before|after|stand [a-z0-9]+|set down|car park)\b/i.test( item.name ) && ! seen.has( same );
				seen.add( same );
				return keep;
			} ).sort( ( a, b ) => score( a ) - score( b ) || ( score( a ) < 3 ? a.name.length - b.name.length : 0 ) ).slice( 0, 5 ) );
		}
		return cache.get( key );
	};

	// "Carriageworks, 245 Wilson Street, Eveleigh" is a venue name and an address.
	const addressOf = ( item ) => {
		const full = label( item );
		return item.result_type === 'amenity' && item.name && full.startsWith( item.name + ', ' ) ? full.slice( item.name.length + 2 ) : full;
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
	const open = make( 'button', { type: 'button', className: 'ses-pin-open', textContent: '📍 Drop a pin on the map' } );
	const HINT = 'Drag the pin, or tap the map, to show the exact spot.';
	const note = make( 'p', { className: 'ses-pin-note', textContent: HINT } );
	note.setAttribute( 'role', 'status' );
	const remove = make( 'button', { type: 'button', className: 'ses-pin-open', textContent: 'Remove pin' } );
	const canvas = make( 'div', { className: 'ses-map' } );
	const mapBox = make( 'div', { hidden: true }, note, canvas, remove );
	box.append( open, mapBox );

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
				html: '<svg width="36" height="48" viewBox="0 0 36 48"><path d="M18 46C18 46 34 28 34 17A16 16 0 1 0 2 17C2 28 18 46 18 46Z" fill="#E60979" stroke="#fff" stroke-width="2"/><circle cx="18" cy="17" r="6" fill="#fff"/></svg>',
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

	const typeIn = ( input, text ) => {
		Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' ).set.call( input, text );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	};

	// The pin was moved by hand: say where it is now and ask if that's right. It's saved straight away, and can be put back.
	let before = null; // Where things were before the first move that isn't confirmed yet.
	let moves = 0;
	const settled = ( text ) => {
		before = null;
		moves++;
		marker?.closePopup().unbindPopup();
		note.textContent = text || HINT;
	};
	const dropped = async ( { lat, lng } ) => {
		const move = ++moves;
		before = before || { pin, text: input.value };
		pin = { ...( pin || {} ), lat, lon: lng, postcode: '' };
		place( lat, lng );
		save();

		const where = make( 'p', { textContent: 'Finding the nearest address…' } );
		const yes = make( 'button', { type: 'button', className: 'ses-yes', textContent: 'Yes, that\'s right' } );
		const back = make( 'button', { type: 'button', className: 'ses-back', textContent: before.pin ? 'Put it back' : 'Remove pin' } );
		const ask = make( 'div', { className: 'ses-ask' }, make( 'b', { textContent: 'Is the pin in the right spot?' } ), where, make( 'div', {}, yes, back ) );
		yes.addEventListener( 'click', () => settled( '✓ Pin confirmed. You can still drag it if you need to.' ) );
		back.addEventListener( 'click', () => {
			const old = before;
			settled();
			if ( input.value !== old.text ) {
				typeIn( input, old.text );
			}
			if ( ! old.pin ) {
				unpin();
				return;
			}
			pin = old.pin;
			place( pin.lat, pin.lon );
			map.panTo( [ pin.lat, pin.lon ] );
			save();
		} );
		note.textContent = HINT;
		marker.unbindPopup().bindPopup( ask, { closeButton: false, closeOnClick: false, autoClose: false, closeOnEscapeKey: false, offset: [ 0, -36 ], minWidth: 210, maxWidth: 250 } ).openPopup();

		let near = null;
		try {
			[ near ] = await get( 'reverse', { lat, lon: lng } );
		} catch ( e ) {}
		if ( move !== moves ) {
			return;
		}
		if ( near?.postcode && pin ) {
			pin = { ...pin, postcode: near.postcode }; // The delivery price goes by where the pin is.
			save();
		}
		where.textContent = near ? 'You moved it near ' + label( near ) : 'You moved it to a spot with no address nearby.';
		marker.getPopup()?.update();
		// Fill in the address only if there isn't one: the customer's own words win.
		if ( near && ! input.value.trim() ) {
			pin = { ...pin, ...parts( near ) };
			typeIn( input, addressOf( near ) );
			save();
		}
	};

	const parts = ( item ) => ( {
		number: item.housenumber || '',
		street: item.street || '',
		postcode: item.postcode || '',
		city: item.suburb || item.city || '',
	} );

	const unpin = () => {
		settled();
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

	let venue = null;
	const pick = async ( item ) => {
		settled();
		pin = { lat: item.lat, lon: item.lon, ...parts( item ) };
		typeIn( input, addressOf( item ) );
		save();
		await showMap( [ item.lat, item.lon ], 17 );
		if ( map && pin ) {
			place( pin.lat, pin.lon );
		}
	};

	/* A list of suggestions under a text box. */
	const suggestions = ( id, find, chosen, typed = () => {} ) => {
		const list = make( 'ul', { className: 'ses-places', id, hidden: true } );
		list.setAttribute( 'role', 'listbox' );
		const holder = make( 'div', { className: 'ses-places-at' }, list );
		let field = null;
		let results = [];
		let active = -1;
		let timer = null;
		let asked = 0;

		const close = () => {
			list.hidden = true;
			active = -1;
			asked++;
			clearTimeout( timer );
			field?.setAttribute( 'aria-expanded', 'false' );
			field?.removeAttribute( 'aria-activedescendant' );
		};
		const choose = ( item ) => {
			close();
			chosen( item );
			close();
		};
		const mark = ( index ) => {
			active = index;
			[ ...list.querySelectorAll( '[role=option]' ) ].forEach( ( row, i ) => row.setAttribute( 'aria-selected', i === index ) );
			field.setAttribute( 'aria-activedescendant', id + '-' + index );
		};
		const suggest = async () => {
			const mine = ++asked;
			try {
				results = await find( field.value );
			} catch ( e ) {
				results = [];
			}
			if ( mine !== asked || document.activeElement !== field ) {
				return;
			}
			if ( ! results.length ) {
				close();
				return;
			}
			list.replaceChildren( ...results.map( ( item, i ) => {
				const row = make( 'li', { id: id + '-' + i } );
				if ( item.result_type === 'amenity' && item.name ) {
					row.append( make( 'b', { textContent: item.name } ), make( 'span', { textContent: addressOf( item ) } ) );
				} else {
					row.textContent = label( item );
				}
				row.setAttribute( 'role', 'option' );
				row.addEventListener( 'mousedown', ( event ) => event.preventDefault() );
				row.addEventListener( 'click', () => choose( item ) );
				return row;
			} ), make( 'li', { className: 'ses-places-by', textContent: 'Powered by Geoapify' } ) );
			list.lastChild.setAttribute( 'role', 'presentation' );
			active = -1;
			list.hidden = false;
			field.setAttribute( 'aria-expanded', 'true' );
		};
		const onInput = ( event ) => {
			if ( ! event.isTrusted ) {
				return; // Filled in by us.
			}
			typed();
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
				choose( results[ active ] );
			} else if ( event.key === 'Escape' ) {
				close();
			}
		};
		return ( next ) => {
			const row = next.closest( '.wc-block-components-text-input' );
			if ( row.nextElementSibling !== holder ) {
				row.after( holder );
			}
			if ( next === field ) {
				return;
			}
			field = next;
			field.autocomplete = 'off';
			field.setAttribute( 'role', 'combobox' );
			field.setAttribute( 'aria-autocomplete', 'list' );
			field.setAttribute( 'aria-controls', id );
			field.setAttribute( 'aria-expanded', 'false' );
			field.addEventListener( 'input', onInput );
			field.addEventListener( 'keydown', onKey );
			field.addEventListener( 'blur', close );
		};
	};

	const onAddress = suggestions( 'ses-places', search, ( item ) => {
		if ( item.result_type === 'amenity' && item.name && venue && ! venue.value.trim() ) {
			typeIn( venue, item.name );
		}
		pick( item );
	}, () => {
		// A different street was typed, so the old pin is for somewhere else.
		const text = input.value.toLowerCase();
		if ( pin && ( ! text.trim() || ( pin.street && ! text.includes( pin.street.toLowerCase() ) ) ) ) {
			unpin();
		}
	} );
	const onVenue = suggestions( 'ses-venues', searchVenues, ( item ) => {
		typeIn( venue, item.name );
		pick( item );
	} );

	document.addEventListener( 'ses-cleared', ( event ) => event.detail === 'venue-address' && pin && unpin() );

	// React draws the fields, and may draw them again: keep our parts right under them.
	const fieldFor = ( name ) => document.querySelector( '.wc-block-checkout input[id$="ses-' + name + '"], .wc-block-checkout input[id$="ses/' + name + '"]' );
	const attach = () => {
		const field = fieldFor( 'venue-address' );
		if ( ! field ) {
			return;
		}
		input = field;
		onAddress( field );
		const holder = field.closest( '.wc-block-components-text-input' ).nextElementSibling;
		if ( holder.nextElementSibling !== box ) {
			holder.after( box );
		}
		venue = fieldFor( 'venue' );
		if ( venue ) {
			onVenue( venue );
		}
		if ( pin && ! map && ! restoring ) {
			restoring = true;
			showMap( [ pin.lat, pin.lon ], 17 ).then( () => map && pin && place( pin.lat, pin.lon ) );
		}
	};
	let restoring = false;
	let waiting = null;
	wp.data.subscribe( () => {
		clearTimeout( waiting );
		waiting = setTimeout( attach, 100 );
	} );
	attach();
} )( window.wp, window.wc, window.sesRcPlaces );
