// Run: node --test tests/js/*.test.mjs - the wp-admin hours script copies Monday, like the Add Listing form.
import test from 'node:test';
import assert from 'node:assert/strict';

const { JSDOM } = await import( 'jsdom' ).catch( () => ( {} ) ); // Comes with @wordpress/scripts.

test( 'Copy Monday fills the other days in wp-admin', { skip: ! JSDOM && 'run npm install first' }, async () => {
	const card = ( day ) => `<div class="listora-submission__hours-card"><span class="listora-submission__hours-day">D${ day }</span>
		<input type="checkbox" class="listora-submission__hours-24h"><input type="checkbox" class="listora-submission__hours-closed">
		<div class="listora-submission__hours-ranges"><div class="listora-submission__hours-times">
		<input class="listora-submission__hours-input" name="h[${ day }][ranges][0][open]"><input class="listora-submission__hours-input" name="h[${ day }][ranges][0][close]">
		</div><button class="listora-submission__hours-add"></button></div></div>`;
	const { window } = new JSDOM( `<div class="listora-submission__hours-builder">
		<button data-listora-hours-copy="all"></button><button data-listora-hours-copy="weekdays"></button>${ [ 1, 2, 3, 4, 5, 6, 0 ].map( card ).join( '' ) }</div>` );
	Object.assign( globalThis, { window, document: window.document, Event: window.Event } );
	await import( '../../src/admin/listing-hours-builder.js' );

	const day = ( n ) => [ 'open', 'close' ].map( ( key ) => document.querySelector( `[name="h[${ n }][ranges][0][${ key }]"]` ).value ).join( '-' );
	document.querySelector( '[name="h[1][ranges][0][open]"]' ).value = '09:00';
	document.querySelector( '[name="h[1][ranges][0][close]"]' ).value = '17:00';
	document.querySelector( '[data-listora-hours-copy="weekdays"]' ).click();
	assert.deepEqual( [ 2, 5, 6, 0 ].map( day ), [ '09:00-17:00', '09:00-17:00', '-', '-' ] );

	document.querySelector( '.listora-submission__hours-closed' ).checked = true;
	document.querySelector( '[data-listora-hours-copy="all"]' ).click();
	assert.equal( day( 0 ), '09:00-17:00' );
	assert.equal( document.querySelectorAll( '.listora-submission__hours-closed:checked' ).length, 7 );
	assert.ok( document.querySelector( '[name="h[0][ranges][0][open]"]' ).disabled );
} );
