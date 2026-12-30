// Run: node --test tests/js/*.test.mjs - the address box with its list of matches, on any map service.
import test from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const { window } = new JSDOM( `<div id="f" class="listora-submission__map-field"><input name="a[address]"><input name="a[city]"><input name="a[lat]"><input name="a[lng]"><div class="listora-submission__map-picker" data-provider="stub"></div></div><input id="next">` );
Object.assign( globalThis, { window, document: window.document, Event: window.Event } );
const { initMapPickers } = await import( '../../src/utils/map-picker.js' );
const wait = ( ms = 5 ) => new Promise( ( done ) => setTimeout( done, ms ) );
const $ = ( sel ) => document.querySelector( sel );
const options = () => [ ...document.querySelectorAll( '[role="option"]' ) ].map( ( o ) => o.textContent );
const press = ( key ) => $( '[name="a[address]"]' ).dispatchEvent( new window.KeyboardEvent( 'keydown', { key, bubbles: true, cancelable: true } ) );
const type = ( text ) => {
	const input = $( '[name="a[address]"]' );
	input.focus();
	input.value = text;
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
};

let ctx;
window.wbListoraMapPickers.stub = ( el, given ) => ( ctx = given );
initMapPickers( document );
const placed = [];
const place = { lat: 1, lon: 2, display_name: '8 Bridge Row', formatted_address: '8 Bridge Row, Thorncastle', address: { city: 'Thorncastle' } };

test( 'matches show while typing, and the chosen one is fetched and fills the form', async () => {
	ctx.addressSearch( ( ...at ) => placed.push( at ), { suggest: async ( q ) => [ { display_name: q + ' Row', load: async () => place } ] } );
	type( '8 Bridge' );
	assert.deepEqual( options(), [] );
	await wait( 320 );
	assert.deepEqual( options(), [ '8 Bridge Row' ] );
	press( 'ArrowDown' );
	press( 'Enter' );
	await wait();
	assert.deepEqual( placed, [ [ 1, 2 ] ] );
	assert.equal( $( '[name="a[address]"]' ).value, '8 Bridge Row, Thorncastle' );
	assert.equal( $( '[name="a[city]"]' ).value, 'Thorncastle' );
	assert.equal( $( '[name="a[lat]"]' ).value, '1.0000000' );
} );

test( 'a service without type-ahead is asked on Enter only', async () => {
	const asked = [];
	ctx.addressSearch( () => {}, { lookup: async ( q ) => ( asked.push( q ), [ place ] ) } );
	type( '8 Bridge' );
	await wait( 320 );
	assert.deepEqual( asked, [] );
	press( 'Enter' );
	await wait();
	assert.deepEqual( asked, [ '8 Bridge' ] );
	assert.deepEqual( options(), [ '8 Bridge Row' ] );
} );

test( 'a refused service: the OpenStreetMap picker takes over and the waiting search is answered', async () => {
	const pins = [];
	const chain = ( extra ) => new Proxy( extra, { get: ( o, k ) => o[ k ] || ( () => chain( extra ) ) } );
	globalThis.L = window.L = { map: () => chain( {} ), marker: () => chain( { setLatLng: ( at ) => ( pins.push( at ), chain( {} ) ) } ), latLng: ( lat, lng ) => ( { lat, lng } ) };
	globalThis.fetch = async () => ( { json: async () => [ { lat: '3', lon: '4', display_name: 'From OSM', address: { road: 'Bridge Row', city: 'Milford' } } ] } );
	ctx.addressSearch( () => {}, { lookup: () => new Promise( () => {} ) } ); // Google emptied its own functions: no answer, ever.
	type( '8 Bridge' );
	press( 'Enter' );
	ctx.useOsm();
	ctx.useOsm();
	await wait( 30 );
	assert.equal( $( '.listora-submission__map-picker' ).dataset.provider, 'osm' );
	assert.equal( document.querySelectorAll( '.listora-address-search__btn' ).length, 1 );
	assert.deepEqual( options(), [ 'From OSM' ] );
	$( '[role="option"]' ).click();
	await wait();
	assert.deepEqual( pins, [ { lat: 3, lng: 4 } ] );
	assert.equal( $( '[name="a[address]"]' ).value, 'Bridge Row, Milford' );
} );
