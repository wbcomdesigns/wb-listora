// Run: node --test tests/js/*.test.mjs - Reject on Listings > Pending opens the Listora dialog, never the browser's prompt.
import test from 'node:test';
import assert from 'node:assert/strict';

const { JSDOM } = await import( 'jsdom' ).catch( () => ( {} ) ); // Comes with @wordpress/scripts.

const wait = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

test( 'Reject asks for the reason in the Listora dialog', { skip: ! JSDOM && 'run npm install first' }, async () => {
	const { window } = new JSDOM(
		`<a href="http://localhost/#reject" class="listora-reject-listing" data-dialog-title="Reject &quot;Cafe&quot;?"
			data-input-label="Reason (optional, shown to the owner)" data-confirm-label="Reject" data-cancel-label="Cancel">Reject</a>`,
		{ url: 'http://localhost/', pretendToBeVisual: true }
	);
	let prompted = 0;
	window.prompt = () => {
		prompted++;
		return 'from prompt';
	};
	Object.assign( globalThis, { window, document: window.document, Event: window.Event } );
	await import( '../../assets/js/shared/confirm.js' );
	await import( '../../assets/js/admin/admin-delegation.js' );
	const link = document.querySelector( '.listora-reject-listing' );
	const dialog = () => document.querySelector( '.listora-confirm-overlay' );

	// Escape changes nothing.
	link.click();
	await wait( 30 );
	assert.equal( prompted, 0, 'No window.prompt.' );
	assert.ok( dialog(), 'The Listora dialog opens.' );
	const box = dialog().querySelector( 'textarea' );
	assert.equal( document.activeElement, box, 'The reason box has the keyboard focus.' );
	assert.equal( dialog().querySelector( `label[for="${ box.id }"]` ).textContent, 'Reason (optional, shown to the owner)' );
	document.dispatchEvent( new window.KeyboardEvent( 'keydown', { key: 'Escape' } ) );
	await wait( 200 );
	assert.equal( dialog(), null );
	assert.equal( window.location.hash, '', 'Escape does not reject.' );

	// A reason with quotes and a new line reaches the link.
	link.click();
	await wait( 30 );
	dialog().querySelector( 'textarea' ).value = 'Photos missing "logo"\nand hours';
	dialog().querySelector( '.listora-confirm__btn--danger' ).click();
	await wait( 200 );
	assert.equal( decodeURIComponent( window.location.hash.split( 'reason=' )[ 1 ] ), 'Photos missing "logo"\nand hours' );

	// An empty reason is allowed and sends none.
	window.location.hash = '';
	link.click();
	await wait( 30 );
	dialog().querySelector( '.listora-confirm__btn--danger' ).click();
	await wait( 200 );
	assert.equal( window.location.hash, '#reject' );
} );
