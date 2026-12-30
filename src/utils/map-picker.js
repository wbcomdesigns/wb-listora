/**
 * Location map picker — shared by the submission wizard and wp-admin.
 *
 * Extracted from `src/blocks/listing-submission/view.js` in 1.6.0 so the
 * wp-admin listing editor can offer the same picker without a second map
 * implementation. The admin metabox reuses the frontend field renderer, which
 * prints the picker div — but the div only becomes a map when Leaflet and this
 * initialiser are both present, and neither was ever enqueued in wp-admin.
 *
 * Nothing here assumes the wizard: `initMapPickers()` takes any root element
 * and initialises every `.listora-submission__map-picker` inside it.
 *
 * @package WBListora
 */

import { abortableFetch } from './abortable-fetch.js';

/**
 * Registry of provider-specific map-picker initializers.
 *
 * Extension point for add-ons that render the Add Listing location picker with
 * a different map engine than the bundled Leaflet/OpenStreetMap one. The
 * provider key matches the admin's Settings → Maps → Provider value (and the
 * `wb_listora_map_provider` filter), surfaced on each picker element as
 * `data-provider`. 'osm' is handled natively below; any other provider is
 * delegated here.
 *
 * Contract — a registered initializer is called as:
 *
 *     window.wbListoraMapPickers[ provider ]( el, {
 *         parent,        // .listora-submission__map-field wrapper (or null)
 *         initialLat,    // number — resolved start latitude
 *         initialLng,    // number — resolved start longitude
 *         initialZoom,   // number — resolved start zoom
 *         hasExisting,   // boolean — true in edit mode (coords pre-filled)
 *         updateLatLngFields, // fn( {lat,lng}, parent ) — writes hidden lat/lng inputs
 *         reverseGeocode,     // fn( lat, lng, parent ) — fills address fields from coords
 *         fillPinAddress,     // fn( address, parent ) — street address after a pin move; keeps a typed or saved one
 *         forwardGeocode,     // fn( addressString, mapRef, markerRef, parent ) — Leaflet-only; pass own geocoder
 *         fillAddressParts,   // fn( parent, address ) — city, state, postcode, country from a geocoder result
 *         addressSearch,      // fn( place, { lookup, suggest } ) — the address box with its list of matches
 *         useOsm,             // fn() — the service refused the site: swap this map for the OpenStreetMap one
 *     } )
 *
 * The initializer OWNS the element from that point: it must build the map,
 * wire marker drag / map click → updateLatLngFields + (its own) reverse
 * geocode, wire the address field → forward geocode, and set a truthy guard
 * (e.g. `el.dataset.providerMapInit = '1'`) so it doesn't double-init. Returning
 * a truthy value tells Free the picker was handled; returning falsy lets Free
 * fall back to the Leaflet/OSM engine below.
 *
 * Example (Pro, after its Google Maps JS API loader is ready):
 *
 *     window.wbListoraMapPickers = window.wbListoraMapPickers || {};
 *     window.wbListoraMapPickers.google = function ( el, ctx ) { … return true; };
 *
 * @type {Object.<string, Function>}
 */
if ( typeof window.wbListoraMapPickers === 'undefined' ) {
	window.wbListoraMapPickers = {};
}

/**
 * Turn the address field into a search box with a list of matches.
 *
 * It never geocodes per keystroke or applies the FIRST result silently: a
 * member typing "12 High Street" would get a pin on whichever High Street the
 * geocoder liked, with no way to see or correct the choice, and per-keystroke
 * lookups are what OSM's usage policy forbids, with the site's IP as the thing
 * that gets blocked.
 *
 * Instead: type, press Enter (or click Find), pick from what comes back. One
 * request per search. The pattern members already know from booking and
 * delivery forms.
 *
 * Combobox semantics so it is usable without a mouse: the input owns the
 * listbox, Up/Down move the active option, Enter takes it, Escape closes.
 * No option is active until the member moves to one, so Enter on a fresh
 * list never swaps what they typed for a match they did not choose.
 *
 * A map service that allows type-ahead passes `suggest`: matches then also
 * show while typing. A result with `load()` fetches its details when chosen.
 *
 * @param {HTMLInputElement} input             The address field.
 * @param {Function}         place             fn( lat, lng ) - puts the pin there and shows it.
 * @param {HTMLElement}      parent            The .listora-submission__map-field container.
 * @param {Object}           [service]         Where matches come from.
 * @param {Function}         [service.lookup]  fn( query ) => Promise<Array>, for Enter and Find.
 * @param {Function}         [service.suggest] fn( query ) => Promise<Array>, while typing.
 */
function initAddressSearch( input, place, parent, service = {} ) {
	if ( input.listoraAddressSearch ) {
		input.listoraAddressSearch( place, service ); // Another map took over: keep the box, change what is behind it.
		return;
	}

	const i18n = ( window.listoraI18n || {} );
	const listId = `listora-address-matches-${ Math.random().toString( 36 ).slice( 2, 9 ) }`;

	const list = document.createElement( 'ul' );
	list.className = 'listora-address-search__matches';
	list.id = listId;
	list.setAttribute( 'role', 'listbox' );
	list.hidden = true;

	const status = document.createElement( 'p' );
	status.className = 'listora-address-search__status';
	status.setAttribute( 'role', 'status' );
	status.setAttribute( 'aria-live', 'polite' );
	status.hidden = true;

	const button = document.createElement( 'button' );
	button.type = 'button'; // Never submit the wizard step.
	button.className = 'listora-btn listora-btn--secondary listora-address-search__btn';
	button.textContent = i18n.findAddress || 'Find';

	input.setAttribute( 'role', 'combobox' );
	input.setAttribute( 'aria-expanded', 'false' );
	input.setAttribute( 'aria-controls', listId );
	input.setAttribute( 'aria-autocomplete', 'list' );
	input.setAttribute( 'autocomplete', 'off' );

	const wrap = document.createElement( 'div' );
	wrap.className = 'listora-address-search';
	input.parentNode.insertBefore( wrap, input );
	wrap.appendChild( input );
	wrap.appendChild( button );
	wrap.appendChild( status );
	wrap.appendChild( list );

	let active = -1;
	let latest = 0; // An answer to an older question is dropped.
	let searching = false;
	let timer;

	input.listoraAddressSearch = ( newPlace, newService ) => {
		place = newPlace;
		service = newService;
		if ( searching ) search();
	};

	function close() {
		list.hidden = true;
		list.innerHTML = '';
		active = -1;
		input.setAttribute( 'aria-expanded', 'false' );
		input.removeAttribute( 'aria-activedescendant' );
	}

	function setActive( next ) {
		const options = [ ...list.querySelectorAll( '[role="option"]' ) ];
		if ( ! options.length ) return;

		active = ( next + options.length ) % options.length;

		options.forEach( ( option, index ) => {
			const isActive = index === active;
			option.classList.toggle( 'is-active', isActive );
			option.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
			if ( isActive ) input.setAttribute( 'aria-activedescendant', option.id );
		} );
	}

	function say( text ) {
		status.hidden = ! text;
		status.textContent = text;
	}

	function noMatches() {
		say( i18n.noAddressMatches || 'No matching addresses. Try a different spelling, or drop the pin on the map.' );
	}

	function choose( picked ) {
		latest++;
		close();
		input.focus();
		Promise.resolve( picked.load ? picked.load() : picked ).then( ( result ) => {
			applyGeocodeResult( result, place, parent );
			// A street address, not the geocoder's full display name: the match
			// list showed the long form to pick from, but the listing stores and
			// shows the short one.
			const formatted = formatStreetAddress( result );
			if ( formatted ) input.value = formatted;
			say( '' );
		} ).catch( noMatches );
	}

	function show( results ) {
		close();
		if ( ! results.length ) return;

		results.forEach( ( result, index ) => {
			const option = document.createElement( 'li' );
			option.id = `${ listId }-${ index }`;
			option.className = 'listora-address-search__match';
			option.setAttribute( 'role', 'option' );
			option.setAttribute( 'aria-selected', 'false' );
			option.tabIndex = -1;
			option.textContent = result.display_name || '';
			option.addEventListener( 'click', () => choose( result ) );
			list.appendChild( option );
		} );

		list.hidden = false;
		input.setAttribute( 'aria-expanded', 'true' );
	}

	function search() {
		const query = input.value.trim();
		const asked = ++latest;
		clearTimeout( timer );

		if ( query.length < 3 ) {
			close();
			return;
		}

		say( i18n.searchingAddress || 'Searching…' );
		button.disabled = true;
		searching = true;

		( service.lookup || geocodeAddress )( query ).catch( () => [] ).then( ( results ) => {
			if ( asked !== latest ) return;
			button.disabled = false;
			searching = false;
			say( '' );
			show( results );
			if ( ! results.length ) noMatches();
		} );
	}

	function suggest() {
		const asked = ++latest;
		service.suggest( input.value.trim() ).then( ( results ) => {
			if ( asked === latest && document.activeElement === input ) show( results );
		} ).catch( () => {} ); // Enter and Find still look the address up.
	}

	button.addEventListener( 'click', search );

	input.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Enter' ) {
			// Enter in a wizard step would otherwise submit it.
			event.preventDefault();

			const options = [ ...list.querySelectorAll( '[role="option"]' ) ];
			if ( ! list.hidden && active > -1 && options[ active ] ) {
				options[ active ].click();
			} else {
				search();
			}
			return;
		}

		if ( list.hidden ) return;

		if ( event.key === 'ArrowDown' ) {
			event.preventDefault();
			setActive( active + 1 );
		} else if ( event.key === 'ArrowUp' ) {
			event.preventDefault();
			setActive( active - 1 );
		} else if ( event.key === 'Escape' ) {
			close();
		}
	} );

	// Typing again invalidates the list, but must NOT fire a request unless
	// the service allows type-ahead.
	input.addEventListener( 'input', () => {
		clearTimeout( timer );
		latest++;
		button.disabled = false;
		if ( searching ) say( '' );
		searching = false;
		if ( service.suggest && input.value.trim().length > 2 ) {
			timer = setTimeout( suggest, 300 );
		} else if ( ! list.hidden ) {
			close();
		}
	} );

	wrap.addEventListener( 'focusout', ( event ) => {
		if ( event.relatedTarget && ! wrap.contains( event.relatedTarget ) ) close();
	} );

	document.addEventListener( 'click', ( event ) => {
		if ( ! wrap.contains( event.target ) ) close();
	} );
}

/**
 * A street address from a Nominatim result: "350 5th Avenue, New York, NY
 * 10118". The geocoder's display_name lists every administrative layer
 * ("..., Koreatown, Manhattan Community Board 5, Manhattan, New York
 * County, ..."), which is what the listing page then showed.
 * Falls back to display_name when the parts are missing. A service that writes
 * the postal address itself (Google) sends it as formatted_address.
 *
 * @param {Object} result Nominatim result with an `address` object.
 * @return {string} Formatted address.
 */
export function formatStreetAddress( result ) {
	const a = ( result && result.address ) || {};
	const street = [ a.house_number, a.road || a.pedestrian || a.footway || a.neighbourhood ]
		.filter( Boolean )
		.join( ' ' );
	const city = a.city || a.town || a.village || a.municipality || a.hamlet || a.suburb || '';
	// No street (a square, park or district): lead with the place itself, or
	// "Connaught Place, New Delhi" came out as just "New Delhi".
	const place = street ? '' : ( result && result.name ) || a.suburb || a.quarter || '';
	const region = [ a.state, a.postcode ].filter( Boolean ).join( ' ' );
	const parts = [ street || place, city, region, a.country ].filter( Boolean );
	const formatted = ( result && result.formatted_address ) || parts.filter( ( part, i ) => parts.indexOf( part ) === i ).join( ', ' );
	const fallback = formatted || ( result && result.display_name ) || '';

	// Sites reshape it (drop the country on a one-country directory, local
	// order) with wp.hooks: addFilter( 'wbListora.formatAddress', ns, fn ).
	const hooks = window.wp && window.wp.hooks;
	return hooks ? String( hooks.applyFilters( 'wbListora.formatAddress', fallback, result ) ) : fallback;
}

/**
 * Update lat/lng hidden fields from marker position.
 *
 * @param {L.LatLng}     pos    Marker position.
 * @param {HTMLElement}  parent The .listora-submission__map-field container.
 */
/**
 * The field a picker writes one coordinate to: the element named by the
 * container's data-{key}-input id (Settings > Maps writes straight into its
 * default-location fields), else the container's own `[{key}]` input (the
 * submission form and the listing editor).
 *
 * @param {HTMLElement|null} parent The .listora-submission__map-field container.
 * @param {string}           key    'lat', 'lng' or 'zoom'.
 * @return {HTMLInputElement|null} The input.
 */
function coordField( parent, key ) {
	if ( ! parent ) return null;
	const id = parent.dataset[ key + 'Input' ];
	return id ? document.getElementById( id ) : parent.querySelector( `[name$="[${ key }]"]` );
}

export function updateLatLngFields( pos, parent ) {
	if ( ! parent ) return;
	parent.querySelector( '.listora-map-picker__note' )?.remove();
	const latInput = coordField( parent, 'lat' );
	const lngInput = coordField( parent, 'lng' );
	[ [ latInput, pos.lat ], [ lngInput, pos.lng ] ].forEach( ( [ input, value ] ) => {
		if ( input ) {
			input.value = value.toFixed( 7 );
			// Let a form's unsaved-changes guard see the edit.
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		}
	} );
}

/**
 * Reverse-geocode coordinates via Nominatim and populate address fields.
 *
 * @param {number}      lat    Latitude.
 * @param {number}      lng    Longitude.
 * @param {HTMLElement} parent The .listora-submission__map-field container.
 */
function reverseGeocode( lat, lng, parent ) {
	if ( ! parent ) return;

	const url = `https://nominatim.openstreetmap.org/reverse?lat=${ lat }&lon=${ lng }&format=json&addressdetails=1`;

	abortableFetch( url, { headers: { Accept: 'application/json' } } )
		.then( ( res ) => res.json() )
		.then( ( data ) => {
			if ( ! data || data.error ) return;

			const addr = data.address || {};
			fillPinAddress( formatStreetAddress( data ), parent );
			fillAddressParts( parent, addr );
		} )
		.catch( () => {
			// Silently fail — user can still type the address manually.
		} );
}

/**
 * Fill the street address after the pin moved. A street the member typed, picked
 * or saved stays; an empty box, or one an earlier pin move filled, is written.
 *
 * @param {string}           address Address of the place under the pin.
 * @param {HTMLElement|null} parent  The .listora-submission__map-field container.
 */
export function fillPinAddress( address, parent ) {
	const input = parent && parent.querySelector( '[name$="[address]"]' );
	if ( ! input || ! address || ( input.value.trim() && input.value !== input.dataset.listoraPinAddress ) ) return;
	input.value = address;
	input.dataset.listoraPinAddress = address;
}

/**
 * Fill city, state, postal code and country from a geocoder result.
 *
 * A new pick describes a new place, so it replaces what the form loaded with;
 * only a box the member edited in this session is kept. A result with no city
 * part clears City rather than leaving the previous place's city behind.
 *
 * @param {HTMLElement} parent The .listora-submission__map-field container.
 * @param {Object}      addr   Nominatim-style `address` object.
 */
function fillAddressParts( parent, addr ) {
	const parts = {
		city: addr.city || addr.town || addr.village || addr.municipality || addr.suburb || '',
		state: addr.state || '',
		postal_code: addr.postcode || '',
	};
	Object.keys( parts ).forEach( ( key ) => {
		const input = parent.querySelector( `[name$="[${ key }]"]` );
		if ( input && '1' !== input.dataset.listoraEdited ) {
			input.value = parts[ key ];
		}
	} );

	const countryInput = parent.querySelector( '[name$="[country]"]' );
	if ( countryInput ) countryInput.value = addr.country || '';

	// The ISO code, which does not depend on the visitor's language.
	const countryCodeInput = parent.querySelector( '[name$="[country_code]"]' );
	if ( countryCodeInput ) countryCodeInput.value = ( addr.country_code || '' ).toUpperCase();
}

/**
 * Remember which address boxes the member typed in, so a later pick keeps them.
 *
 * @param {HTMLElement|null} parent The .listora-submission__map-field container.
 */
function trackEditedAddressParts( parent ) {
	if ( ! parent || parent.dataset.listoraEditTracking ) return;
	parent.dataset.listoraEditTracking = '1';
	parent.querySelectorAll( '[name$="[city]"], [name$="[state]"], [name$="[postal_code]"]' ).forEach( ( input ) => {
		input.addEventListener( 'input', () => {
			input.dataset.listoraEdited = '1';
		} );
	} );
}

/**
 * Move a Leaflet pin to a found place.
 *
 * @param {L.Map}    map    Leaflet map instance.
 * @param {L.Marker} marker Leaflet marker instance.
 * @return {Function} fn( lat, lng ).
 */
function leafletPlace( map, marker ) {
	return ( lat, lng ) => {
		const latlng = L.latLng( lat, lng );
		if ( marker ) marker.setLatLng( latlng );
		if ( marker && map ) marker.addTo( map );
		if ( map ) map.setView( latlng, 15 );
	};
}

/**
 * Put a found place on the map and in the form.
 *
 * @param {Object}      result Geocoder result.
 * @param {Function}    place  fn( lat, lng ) - puts the pin there.
 * @param {HTMLElement} parent The .listora-submission__map-field container.
 */
function applyGeocodeResult( result, place, parent ) {
	const lat = parseFloat( result.lat );
	const lng = parseFloat( result.lon );

	if ( Number.isNaN( lat ) || Number.isNaN( lng ) ) return;

	place( lat, lng );

	if ( ! parent ) return;
	parent.querySelector( '.listora-map-picker__note' )?.remove();

	const latInput = coordField( parent, 'lat' );
	const lngInput = coordField( parent, 'lng' );
	if ( latInput ) latInput.value = lat.toFixed( 7 );
	if ( lngInput ) lngInput.value = lng.toFixed( 7 );

	fillAddressParts( parent, result.address || {} );
}

/**
 * Look an address up and return candidates.
 *
 * Nominatim by default: no API key, no billing, works on every install. A
 * provider with a better index - Pro's Google Places, say - replaces this by
 * registering `window.wbListoraGeocoder`, which must return a Promise for an
 * array of `{ lat, lon, display_name, address }`.
 *
 * Called on ENTER or the Find button, never per keystroke: OSM's usage policy
 * caps Nominatim at roughly one request a second and forbids type-ahead, and
 * the penalty for ignoring it is the site's IP being blocked - which would
 * break geocoding for every member, not just the one typing.
 *
 * @param {string} query Address the member typed.
 * @return {Promise<Array>} Candidate results, best first.
 */
function geocodeAddress( query ) {
	if ( ! query || query.trim().length < 3 ) {
		return Promise.resolve( [] );
	}

	if ( typeof window.wbListoraGeocoder === 'function' ) {
		return Promise.resolve( window.wbListoraGeocoder( query ) ).then( ( r ) => ( Array.isArray( r ) ? r : [] ) );
	}

	const url = `https://nominatim.openstreetmap.org/search?q=${ encodeURIComponent( query ) }&format=json&addressdetails=1&limit=5`;

	return abortableFetch( url, { headers: { Accept: 'application/json' } } )
		.then( ( res ) => res.json() )
		.then( ( results ) => preferAddresses( Array.isArray( results ) ? results : [] ) )
		.catch( () => [] );
}

// Nominatim classes that name a business or facility rather than a place.
const POI_CLASSES = [ 'amenity', 'shop', 'office', 'tourism', 'leisure', 'craft', 'healthcare', 'club', 'emergency' ];

/**
 * Addresses before businesses. Nominatim returns every business that shares
 * a street address ("28186 Bear Creek Road" gave the building plus four
 * shops and offices), and each one saves the same street string, so a wrong
 * pick could not be told from a right one. Businesses stay only when there is
 * no plain address match: a member searching their own business by name.
 *
 * @param {Array} results Nominatim results, best first.
 * @return {Array} Address results, or all results when none is an address.
 */
function preferAddresses( results ) {
	const addresses = results.filter( ( r ) => ! POI_CLASSES.includes( r.class ) );
	return addresses.length ? addresses : results;
}

/**
 * Kept for the provider contract: geocode and apply the best match directly.
 *
 * Registered map-picker initializers receive this as `forwardGeocode`, so its
 * signature cannot change without breaking them.
 *
 * @param {string}      query  Address string.
 * @param {L.Map}       map    Leaflet map instance.
 * @param {L.Marker}    marker Leaflet marker instance.
 * @param {HTMLElement} parent The .listora-submission__map-field container.
 */
function forwardGeocode( query, map, marker, parent ) {
	geocodeAddress( query ).then( ( results ) => {
		if ( results.length ) {
			applyGeocodeResult( results[ 0 ], leafletPlace( map, marker ), parent );
		}
	} );
}

/*
 * NOTE: this function moved here from
 * `src/blocks/listing-submission/view.js` when `initMapPickers()` was
 * extracted into this module. The extraction left it behind, so the call
 * below referenced an identifier that does not exist in this scope and
 * every picker threw `ReferenceError: recalcMapWhenVisible is not defined`
 * the moment its map was created — on the Add Listing wizard AND on the
 * wp-admin editor, which is the surface the extraction existed to serve.
 * The throw also took the 0-height tile fix with it.
 */
/**
 * Robustly recalc a Leaflet map's size once its container is laid out.
 *
 * Replaces the fragile single `setTimeout(() => invalidateSize(), 200)` that
 * raced the CSS step-reveal transition. Strategy:
 *   1. requestAnimationFrame loop — fire invalidateSize() as soon as the
 *      container reports a non-zero height (bounded retry count so we never
 *      spin forever if the step stays hidden).
 *   2. ResizeObserver — keep the map honest if the container changes size
 *      later (responsive reflow, late font load, sidebar toggle).
 *
 * @param {Object}      map Leaflet map instance.
 * @param {HTMLElement} el  Map container element.
 */
function recalcMapWhenVisible( map, el ) {
	let frames = 0;
	const maxFrames = 60; // ~1s at 60fps — generous backstop, then stop.

	const tick = () => {
		if ( ! el.isConnected ) return;
		if ( el.offsetHeight > 0 ) {
			map.invalidateSize();
			return;
		}
		if ( frames++ < maxFrames ) {
			( window.requestAnimationFrame || window.setTimeout )( tick );
		}
	};
	( window.requestAnimationFrame || window.setTimeout )( tick );

	if ( typeof window.ResizeObserver === 'function' && ! el._leafletResizeObserver ) {
		const ro = new window.ResizeObserver( () => {
			if ( el.offsetHeight > 0 ) {
				map.invalidateSize();
			}
		} );
		ro.observe( el );
		el._leafletResizeObserver = ro;
	}
}

/**
 * Init the location map pickers in the details step.
 *
 * Default engine is Leaflet/OpenStreetMap (bundled with Free). When the admin
 * selects a different provider (exposed per element as `data-provider`) and an
 * add-on has registered a matching initializer in `window.wbListoraMapPickers`,
 * that initializer takes over the element instead of Leaflet.
 *
 * Leaflet path creates a draggable marker that syncs with address fields:
 * - Drag marker or click map: reverse-geocodes to fill address fields.
 * - Type address: forward-geocodes to move the marker.
 * - On init: uses existing lat/lng values, or attempts browser geolocation.
 */
export function initMapPickers( step ) {
	step.querySelectorAll( '.listora-submission__map-picker' ).forEach( ( el ) => {
		if ( el._leafletMap || el.dataset.providerMapInit ) return;

		const parent = el.closest( '.listora-submission__map-field' );
		trackEditedAddressParts( parent );

		// Resolve provider — 'osm' (Leaflet) is the bundled default.
		const provider = ( el.dataset.provider || 'osm' ).toLowerCase();

		// Pre-compute the shared start position so every engine centers the same
		// way (edit-mode coords → admin default → NYC legacy fallback).
		const preLat = parseFloat( coordField( parent, 'lat' )?.value );
		const preLng = parseFloat( coordField( parent, 'lng' )?.value );
		const preHasExisting = ! isNaN( preLat ) && ! isNaN( preLng ) && preLat !== 0 && preLng !== 0;
		const dfLat = parseFloat( el.dataset.defaultLat );
		const dfLng = parseFloat( el.dataset.defaultLng );
		const dfZoom = parseInt( el.dataset.defaultZoom, 10 );
		const startLat = preHasExisting ? preLat : ( ! isNaN( dfLat ) ? dfLat : 40.7128 );
		const startLng = preHasExisting ? preLng : ( ! isNaN( dfLng ) ? dfLng : -74.006 );
		// A container that names its zoom field (Settings > Maps) opens at
		// that zoom; otherwise a saved pin zooms in close.
		const namedZoom = parent && parent.dataset.zoomInput ? parseInt( coordField( parent, 'zoom' )?.value, 10 ) : NaN;
		let startZoom = preHasExisting ? 15 : ( ! isNaN( dfZoom ) && dfZoom > 0 ? dfZoom : 12 );
		if ( ! isNaN( namedZoom ) && namedZoom > 0 ) {
			startZoom = namedZoom;
		}

		// Any engine: say that the place on the map is not the listing's own yet.
		if ( parent && ! preHasExisting ) {
			const note = document.createElement( 'p' );
			note.className = 'listora-map-picker__note listora-address-search__status';
			note.setAttribute( 'role', 'status' );
			note.textContent = ( window.listoraI18n || {} ).noMapSpot || 'No spot saved yet. Find the address, or click the map to drop the pin.';
			el.after( note );
		}

		// Non-OSM provider with a registered initializer → delegate and skip Leaflet.
		if (
			'osm' !== provider &&
			typeof window.wbListoraMapPickers[ provider ] === 'function'
		) {
			const handled = window.wbListoraMapPickers[ provider ]( el, {
				parent,
				initialLat: startLat,
				initialLng: startLng,
				initialZoom: startZoom,
				hasExisting: preHasExisting,
				updateLatLngFields,
				reverseGeocode,
				fillPinAddress,
				forwardGeocode,
				fillAddressParts,
				addressSearch: ( place, service ) => {
					const addressInput = parent && parent.querySelector( '[name$="[address]"]' );
					if ( addressInput ) initAddressSearch( addressInput, place, parent, service );
				},
				useOsm: () => {
					if ( ! el.isConnected ) return; // Already swapped: the service can refuse twice.
					const fresh = el.cloneNode( false );
					fresh.removeAttribute( 'style' );
					fresh.dataset.provider = 'osm';
					delete fresh.dataset.providerMapInit;
					delete fresh.dataset.listoraSdkMap;
					parent?.querySelector( '.listora-map-picker__note' )?.remove();
					el.replaceWith( fresh );
					initMapPickers( fresh.parentElement );
				},
			} );
			if ( handled ) {
				el.dataset.providerMapInit = '1';
				return;
			}
		}

		// No registered engine for this provider: fall back to Leaflet/OSM. When
		// Leaflet isn't present (e.g. a Pro provider deregistered it) the add-on
		// initializes the element off its own DOM scan — mirror the display map's
		// "skip itself when L is undefined" idiom rather than rendering OSM.
		if ( typeof L === 'undefined' ) return;

		// Default coords come from admin's Settings → Maps → Default location
		// (exposed by the renderer as data-default-* attributes), resolved into
		// startLat / startLng / startZoom above. Fall back to NYC only when those
		// attrs are missing — keeps the legacy out-of-the-box behaviour for
		// installs that haven't customised the map defaults.
		const hasExisting = preHasExisting;
		const initialLat = startLat;
		const initialLng = startLng;
		const initialZoom = startZoom;

		const map = L.map( el ).setView( [ initialLat, initialLng ], initialZoom );

		/*
		 * Tiles come from the site's configured source, never a literal.
		 *
		 * Never hardcode OpenStreetMap's public tiles: an owner who pointed
		 * Settings > Map at their own tile server must not see this picker hit
		 * OSM, and an unconfigured install must not lean on OSM's public
		 * infrastructure (their usage policy does not allow it at plugin
		 * distribution volume).
		 *
		 * An EMPTY url is a real answer, not a missing one: render no raster
		 * layer. The map still works - pan, zoom and the draggable marker are
		 * Leaflet, not the tiles - and an owner sees an unstyled map that
		 * prompts them to configure a source, rather than a working one quietly
		 * borrowing someone else's bandwidth.
		 */
		const tileUrl = ( el.dataset.tileUrl || '' ).trim();

		if ( tileUrl ) {
			L.tileLayer( tileUrl, {
				attribution: el.dataset.tileAttribution || '',
				maxZoom: 19,
			} ).addTo( map );
		}

		// No pin until there is a spot: one at the default place looks like the saved one.
		const marker = L.marker( [ initialLat, initialLng ], { draggable: true } );
		if ( hasExisting ) marker.addTo( map );

		// On marker drag: update coords and reverse-geocode.
		marker.on( 'dragend', () => {
			const pos = marker.getLatLng();
			updateLatLngFields( pos, parent );
			reverseGeocode( pos.lat, pos.lng, parent );
		} );

		// On map click: move marker, update coords, reverse-geocode.
		map.on( 'click', ( e ) => {
			marker.setLatLng( e.latlng ).addTo( map );
			updateLatLngFields( e.latlng, parent );
			reverseGeocode( e.latlng.lat, e.latlng.lng, parent );
		} );

		// On address search: offer the matches and let the member choose.
		if ( parent ) {
			const addressInput = parent.querySelector( '[name$="[address]"]' );
			if ( addressInput ) {
				initAddressSearch( addressInput, leafletPlace( map, marker ), parent );
			}
		}

		// If no existing coords, try browser geolocation.
		if ( ! hasExisting && 'geolocation' in navigator ) {
			navigator.geolocation.getCurrentPosition(
				( position ) => {
					// A place picked while the browser was still asking stays.
					if ( coordField( parent, 'lat' )?.value ) return;
					const lat = position.coords.latitude;
					const lng = position.coords.longitude;
					const latlng = L.latLng( lat, lng );

					marker.setLatLng( latlng ).addTo( map );
					map.setView( latlng, 14 );
					updateLatLngFields( latlng, parent );
				},
				() => {
					// Geolocation denied or unavailable — keep defaults.
				},
				{ timeout: 5000 }
			);
		}

		el._leafletMap = map;

		// A container that names a zoom field keeps it in step with the map.
		// Written only when it changes, so opening the page never marks the
		// form as edited.
		const zoomInput = coordField( parent, 'zoom' );
		if ( zoomInput && parent.dataset.zoomInput ) {
			map.on( 'zoomend', () => {
				const zoom = String( map.getZoom() );
				if ( zoomInput.value !== zoom ) {
					zoomInput.value = zoom;
					zoomInput.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				}
			} );
		}

		// Recalc tile geometry once the container is actually laid out. The
		// map is created the moment the Details step is revealed, but the
		// CSS step transition can leave the container at 0 height for a few
		// frames — a single fixed 200ms timeout (the old approach) raced that
		// transition and computed tiles against a 0-height box, so the map
		// only appeared after a resize / extra Continue click. Recalc via rAF once the box has height, keep a short
		// retry loop as a backstop, and observe later size changes with a
		// ResizeObserver. All paths are idempotent — invalidateSize() is safe
		// to call repeatedly.
		recalcMapWhenVisible( map, el );
	} );
}

