// Run: node --test tests/js/*.test.mjs - the map area stays through every search until another place replaces it.
import test from 'node:test';
import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';

// The Interactivity API as the browser has it: server state first, the script's own state on top.
const AREA = { ne_lat: 51.6, ne_lng: 0.1, sw_lat: 51.4, sw_lng: -0.3 };
const server = { mapBounds: AREA, searchQuery: '', selectedType: '', selectedCategory: '', selectedLocation: '', sortBy: '', filters: {}, userLat: null, userLng: null, searchRadius: 25, currentPage: 1 };
const merged = { state: server, actions: {}, callbacks: {} };
let ref;
let context = {};
globalThis.iapi = {
	store: ( ns, given = {} ) => {
		for ( const part of [ 'state', 'actions', 'callbacks' ] ) {
			Object.defineProperties( merged[ part ], Object.getOwnPropertyDescriptors( given[ part ] || {} ) );
		}
		return merged;
	},
	getContext: () => context,
	getElement: () => ( { ref } ),
};
registerHooks( {
	resolve: ( name, ctx, next ) => ( '@wordpress/interactivity' === name
		? { url: 'data:text/javascript,export const { store, getContext, getElement } = globalThis.iapi', shortCircuit: true }
		: next( name, ctx ) ),
} );

globalThis.window = globalThis;
// The page's watchers never stop on their own: do not let them hold the test run open.
const every = globalThis.setInterval;
globalThis.setInterval = ( ...args ) => every( ...args ).unref();
globalThis.location = { pathname: '/listings/', href: '', search: '' };
globalThis.document = { querySelectorAll: () => [], querySelector: () => null, addEventListener() {}, documentElement: { lang: 'en' }, readyState: 'complete' };
globalThis.addEventListener ??= () => {};
globalThis.localStorage ??= { getItem: () => null, setItem() {} };
await import( '../../src/blocks/listing-map/view.js' );
const { state, actions } = merged;

const area = () => new URLSearchParams( location.href.split( '?' )[ 1 ] ).get( 'listora_bounds[ne_lat]' );
const start = () => {
	state.mapBounds = { ...AREA };
	location.href = '';
};

test( 'the area in the address reaches the next search', async () => {
	assert.deepEqual( state.mapBounds, AREA );
	state.typeFilters = { hotel: [] };
	await actions.selectType( { target: { value: 'hotel' } } );
	assert.equal( area(), '51.6' );
	actions.setSort( { target: { value: 'newest' } } );
	assert.equal( area(), '51.6' );
} );

test( 'a new place, or Clear All Filters, replaces the area', () => {
	for ( const leave of [ () => actions.setLocation( { target: { value: 'Paris' } } ), () => actions.clearAllFilters() ] ) {
		start();
		assert.ok( state.hasActiveFilters );
		leave();
		actions.searchImmediate();
		assert.equal( area(), null );
	}
} );

test( 'Search this area asks the engine that drew the map', () => {
	start();
	const mapEl = { listoraBounds: () => ( { ne_lat: 40, ne_lng: 2, sw_lat: 39, sw_lng: 1 } ) };
	ref = { style: {}, closest: () => ( { querySelector: () => mapEl } ) };
	actions.searchMapArea();
	assert.equal( area(), '40' );
	assert.equal( ref.style.display, 'none' );
	assert.equal( window.listoraMapState, state );
} );

test( 'Search this area replaces the circle around the visitor', () => {
	start();
	Object.assign( state, { userLat: 48.857, userLng: 2.352, sortBy: 'distance' } );
	ref = { style: {}, closest: () => ( { querySelector: () => ( { listoraBounds: () => AREA } ) } ) };
	actions.searchMapArea();
	const query = new URLSearchParams( location.href.split( '?' )[ 1 ] );
	assert.deepEqual( [ 'lat', 'lng', 'radius', 'sort' ].filter( ( name ) => query.has( 'listora_' + name ) ), [] );
	assert.equal( area(), '51.6' );
} );

test( 'a search keeps the page and other plugins args, and drops our old ones', () => {
	start();
	Object.assign( state, { selectedType: '', searchQuery: 'cafe', typeFilters: { hotel: [ { key: 'stars' } ] } } );
	location.search = '?page_id=4&lang=de&type=hotel&stars_min=3&bounds[ne_lat]=1&listora_page=3&listora_type=hotel';
	actions.searchImmediate();
	const names = [ ...new URLSearchParams( location.href.split( '?' )[ 1 ] ).keys() ].filter( ( name ) => ! name.startsWith( 'listora_bounds' ) );
	assert.deepEqual( names, [ 'page_id', 'lang', 'listora_keyword' ] );
	location.search = '';
} );

test( 'every map block on a page draws its own map, and a search redraws them all', async () => {
	const drawn = [];
	const layer = () => ( { pins: [], clearLayers() { this.pins = []; }, addLayer( pin ) { this.pins.push( pin ); } } );
	globalThis.L = {
		map: ( el ) => {
			const map = { el, addLayer( l ) { this.layer = l; }, fitBounds() {} };
			drawn.push( map );
			return map;
		},
		tileLayer: () => ( { addTo() {} } ),
		featureGroup: layer,
		divIcon: () => ( {} ),
		marker: ( at ) => ( { at, on() {}, bindPopup() {} } ),
	};
	const pin = ( id ) => ( { id, lat: id, lng: id, title: 'Place ' + id } );
	const mount = ( markers ) => {
		context = { mapConfig: { markers } };
		ref = { closest: () => null };
		merged.callbacks.onMapInit();
		return ref;
	};

	const first = mount( [ pin( 1 ) ] );
	const second = mount( [ pin( 2 ), pin( 3 ) ] );
	assert.deepEqual( drawn.map( ( map ) => map.el ), [ first, second ] );

	// The second map's markers are not a search: the first keeps its own.
	const pins = () => drawn.map( ( map ) => map.layer.pins.length );
	await new Promise( ( done ) => setTimeout( done, 500 ) );
	assert.deepEqual( pins(), [ 1, 2 ] );

	state.markers = [ pin( 4 ), pin( 5 ), pin( 6 ) ];
	await new Promise( ( done ) => setTimeout( done, 500 ) );
	assert.deepEqual( pins(), [ 3, 3 ] );
} );
