/**
 * Admin UI event delegation — replaces inline onclick handlers.
 *
 * Patterns handled:
 *
 *   .listora-copy-field__input   Select the input text on click (for copy fields).
 *
 *   [data-listora-reveal]        Show or hide the password input it names
 *                                (data-listora-reveal="#field-id", with
 *                                data-show-label / data-hide-label), so a
 *                                secret stays masked on screen shares.
 *
 *   [data-listora-action]        Dispatches to a global function defined in the
 *                                enclosing admin page (tools tab):
 *                                  reset-defaults   → window.listoraResetDefaults()
 *                                  export-settings  → window.listoraExportSettings()
 *                                  import-settings  → window.listoraImportSettings()
 *
 *   .listora-reject-listing      Opens the shared Listora dialog (listoraConfirm)
 *                                with an optional reason box before following the
 *                                Reject row-action link, so the author's rejection
 *                                email can say why instead of always reading
 *                                "No reason provided". Labels come from the link's
 *                                data-* attributes (translated in PHP).
 *
 * The submit-lock pattern lives in assets/js/shared/submit-lock.js so it works on
 * both admin and frontend templates.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target || ! target.closest ) {
			return;
		}

		var reveal = target.closest( '[data-listora-reveal]' );
		var secret = reveal ? document.querySelector( reveal.getAttribute( 'data-listora-reveal' ) ) : null;
		if ( secret ) {
			var show = 'password' === secret.type;
			secret.type = show ? 'text' : 'password';
			reveal.textContent = reveal.getAttribute( show ? 'data-hide-label' : 'data-show-label' );
			reveal.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
			return;
		}

		var copyField = target.closest( '.listora-copy-field__input' );
		if ( copyField && typeof copyField.select === 'function' ) {
			copyField.select();
			return;
		}

		var rejectLink = target.closest( '.listora-reject-listing' );
		if ( rejectLink ) {
			event.preventDefault();
			var d = rejectLink.dataset;
			window.listoraConfirm( {
				title: d.dialogTitle || '',
				message: d.dialogMessage || '',
				input: d.inputLabel || 'Reason (optional, shown to the owner)',
				confirmLabel: d.confirmLabel || 'Reject',
				cancelLabel: d.cancelLabel || 'Cancel',
				tone: 'danger',
			} ).then( function ( answer ) {
				if ( ! answer ) {
					return; // Cancel, Escape or a click outside changes nothing.
				}
				var url = rejectLink.href;
				if ( answer.value ) {
					url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'reason=' + encodeURIComponent( answer.value );
				}
				window.location.href = url;
			} );
			return;
		}

		var actionEl = target.closest( '[data-listora-action]' );
		if ( ! actionEl ) {
			return;
		}

		var action = actionEl.getAttribute( 'data-listora-action' );
		var map = {
			'reset-defaults':  'listoraResetDefaults',
			'reset-features':  'listoraResetFeatures',
			'export-settings': 'listoraExportSettings',
			'import-settings': 'listoraImportSettings',
		};
		var fnName = map[ action ];
		if ( fnName && typeof window[ fnName ] === 'function' ) {
			event.preventDefault();
			window[ fnName ]( actionEl );
		}
	} );

	// Map tile presets (Settings > Maps, Setup Wizard): fill the tile URL and
	// credit inputs from the chosen source. "My own provider" leaves them to the owner.
	document.addEventListener( 'change', function ( event ) {
		var select = event.target;
		if ( ! select || ! select.matches || ! select.matches( '[data-listora-tile-preset]' ) ) {
			return;
		}
		var opt   = select.options[ select.selectedIndex ];
		var note  = select.parentNode.parentNode.querySelector( '[data-listora-tile-note]' );
		var url   = document.getElementById( select.getAttribute( 'data-url-input' ) );
		var attr  = document.getElementById( select.getAttribute( 'data-attribution-input' ) );
		if ( note ) {
			note.textContent = opt.getAttribute( 'data-note' ) || '';
		}
		// Setup wizard: OpenStreetMap needs no address or credit line from the owner.
		var fields = document.querySelector( '[data-listora-tile-fields]' );
		if ( fields ) {
			fields.hidden = 'osm' === select.value;
		}
		if ( ! opt.getAttribute( 'data-url' ) ) {
			if ( 'custom' === select.value && url ) {
				url.focus();
			}
			return;
		}
		[ [ url, opt.getAttribute( 'data-url' ) ], [ attr, opt.getAttribute( 'data-attribution' ) ] ].forEach( function ( pair ) {
			if ( pair[ 0 ] ) {
				pair[ 0 ].value = pair[ 1 ];
				// Let the Settings unsaved-changes guard see the edit.
				pair[ 0 ].dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}
		} );
		// A keyed provider: select the placeholder so the owner pastes over it.
		var keyAt = url ? url.value.indexOf( 'YOUR_KEY' ) : -1;
		if ( keyAt > -1 ) {
			url.focus();
			url.setSelectionRange( keyAt, keyAt + 'YOUR_KEY'.length );
		}
	} );

	// Conditional rows: data-listora-show-if="<select id>" with
	// data-listora-show-not="<value>" hides the row while that select has
	// that value (CAPTCHA keys while the provider is None), and
	// data-listora-show-only="<a> <b>" shows it only for those values (the
	// Maps tile URL). The server sets the starting state, so no flash.
	document.addEventListener( 'change', function ( event ) {
		var source = event.target;
		if ( ! source || ! source.id ) {
			return;
		}
		document.querySelectorAll( '[data-listora-show-if="' + source.id + '"]' ).forEach( function ( row ) {
			var only = row.getAttribute( 'data-listora-show-only' );
			row.hidden = null !== only
				? only.split( ' ' ).indexOf( source.value ) === -1
				: source.value === row.getAttribute( 'data-listora-show-not' );
		} );
	} );
}() );
