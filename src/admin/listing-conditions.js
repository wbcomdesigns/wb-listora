/**
 * Conditional fields in the wp-admin listing editor, by the same rules as the Add Listing form.
 *
 * The categories and a field's trigger can sit outside these boxes; such a field stays visible here,
 * because the administrator could not open it any other way.
 */
import { evaluateConditionals } from '../utils/conditional-fields.js';

function update() {
	document.querySelectorAll( '.listora-admin-fields [data-listora-condition]' ).forEach( ( field ) => {
		field.classList.remove( 'listora-submission__field--conditional-hidden' );
	} );
	evaluateConditionals( document.body );
	if ( ! document.querySelector( '[name="category"]' ) ) {
		document.querySelectorAll( '.listora-admin-fields [data-listora-condition*="_category"]' ).forEach( ( field ) => {
			field.classList.remove( 'listora-submission__field--conditional-hidden' );
		} );
	}
}

document.addEventListener( 'change', ( event ) => {
	if ( event.target.closest( '.listora-admin-fields' ) ) {
		update();
	}
} );
if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', update );
} else {
	update();
}
