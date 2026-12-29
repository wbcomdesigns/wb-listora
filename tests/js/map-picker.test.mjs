// Run: node --test tests/js/*.test.mjs - a pin move keeps the street the person typed or saved.
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = { listoraI18n: {} };
globalThis.document = { createElement: () => ( { setAttribute() {} } ) };
globalThis.fetch = async () => ( {
	json: async () => ( { address: { town: 'Thorncastle', country: 'United Kingdom', country_code: 'gb' } } ),
} );
const { initMapPickers } = await import( '../../src/utils/map-picker.js' );

// The pin callback every map engine gets, on a form whose address box holds `address`.
function form( address ) {
	const input = { value: address, dataset: {} };
	const parent = { dataset: {}, querySelectorAll: () => [], querySelector: ( sel ) => ( sel.includes( '[address]' ) ? input : null ) };
	let ctx;
	window.wbListoraMapPickers.stub = ( el, given ) => ( ctx = given );
	const el = { dataset: { provider: 'stub' }, closest: () => parent, after() {} };
	initMapPickers( { querySelectorAll: () => [ el ] } );
	return { input, move: async () => {
		ctx.reverseGeocode( 1, 2, parent );
		await new Promise( ( done ) => setTimeout( done, 20 ) );
	} };
}

test( 'a typed or saved street stays', async () => {
	const { input, move } = form( '8 Bridge Row, Thorncastle' );
	await move();
	assert.equal( input.value, '8 Bridge Row, Thorncastle' );
} );

test( 'an empty box is filled, and follows the pin until it is edited', async () => {
	const { input, move } = form( '' );
	await move();
	assert.equal( input.value, 'Thorncastle, United Kingdom' );
	globalThis.fetch = async () => ( { json: async () => ( { address: { town: 'Milford', country: 'United Kingdom' } } ) } );
	await move();
	assert.equal( input.value, 'Milford, United Kingdom' );
	input.value = '3 Milford Lane';
	await move();
	assert.equal( input.value, '3 Milford Lane' );
} );
