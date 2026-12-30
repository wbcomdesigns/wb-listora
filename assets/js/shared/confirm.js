/**
 * Confirmation modal for WB Listora.
 *
 * Promise-based replacement for window.confirm().
 *
 * Usage:
 *   listoraConfirm( 'Delete this field?' ).then( function ( ok ) {
 *     if ( ok ) { ... }
 *   } );
 *
 *   Add `input: 'Reason (optional)'` for a text box; confirming then resolves { value }.
 *
 *   listoraConfirm( {
 *     title: 'Delete listing?',
 *     message: 'This cannot be undone.',
 *     confirmLabel: 'Delete',
 *     cancelLabel: 'Keep',
 *     tone: 'danger',
 *   } ).then( function ( ok ) { ... } );
 *
 * @package WBListora
 */
( function () {
	'use strict';

	if ( window.listoraConfirm ) {
		return;
	}

	var FOCUSABLE = 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';

	function normalize( opts ) {
		if ( typeof opts === 'string' ) {
			opts = { message: opts };
		}
		opts = opts || {};
		return {
			title:        opts.title || '',
			message:      opts.message || '',
			confirmLabel: opts.confirmLabel || 'Confirm',
			cancelLabel:  opts.cancelLabel || 'Cancel',
			tone:         opts.tone === 'danger' ? 'danger' : 'primary',
			input:        opts.input || '',
		};
	}

	function buildModal( o ) {
		var overlay = document.createElement( 'div' );
		overlay.className = 'listora-block listora-confirm-overlay';
		overlay.setAttribute( 'role', 'dialog' );
		overlay.setAttribute( 'aria-modal', 'true' );

		var dialog = document.createElement( 'div' );
		dialog.className = 'listora-confirm';
		dialog.setAttribute( 'tabindex', '-1' );

		if ( o.title ) {
			var titleId = 'listora-confirm-title-' + Date.now();
			var h = document.createElement( 'h2' );
			h.className = 'listora-confirm__title';
			h.id = titleId;
			h.textContent = o.title;
			dialog.appendChild( h );
			overlay.setAttribute( 'aria-labelledby', titleId );
		}

		var input = null;
		if ( o.input ) {
			input = document.createElement( 'textarea' );
			input.className = 'listora-confirm__input';
			input.rows = 3;
			input.maxLength = 500;
			input.placeholder = o.input;
			input.setAttribute( 'aria-label', o.input );
		}

		if ( o.message ) {
			var msgId = 'listora-confirm-msg-' + Date.now();
			var p = document.createElement( 'p' );
			p.className = 'listora-confirm__message';
			p.id = msgId;
			p.textContent = o.message;
			dialog.appendChild( p );
			overlay.setAttribute( 'aria-describedby', msgId );
		}
		if ( input ) {
			// A visible label: the placeholder goes away as soon as someone types.
			input.id = 'listora-confirm-input-' + Date.now();
			var label = document.createElement( 'label' );
			label.className = 'listora-confirm__label';
			label.htmlFor = input.id;
			label.textContent = o.input;
			input.removeAttribute( 'aria-label' );
			input.placeholder = '';
			dialog.appendChild( label );
			dialog.appendChild( input );
		}

		var actions = document.createElement( 'div' );
		actions.className = 'listora-confirm__actions';

		var cancel = document.createElement( 'button' );
		cancel.type = 'button';
		cancel.className = 'listora-confirm__btn listora-confirm__btn--cancel';
		cancel.textContent = o.cancelLabel;

		var confirm = document.createElement( 'button' );
		confirm.type = 'button';
		confirm.className = 'listora-confirm__btn listora-confirm__btn--' + o.tone;
		confirm.textContent = o.confirmLabel;

		actions.appendChild( cancel );
		actions.appendChild( confirm );
		dialog.appendChild( actions );
		overlay.appendChild( dialog );

		return { overlay: overlay, dialog: dialog, confirm: confirm, cancel: cancel, input: input };
	}

	window.listoraConfirm = function ( opts ) {
		var o = normalize( opts );

		return new Promise( function ( resolve ) {
			var parts = buildModal( o );
			var prevFocus = document.activeElement;

			function close( result ) {
				document.removeEventListener( 'keydown', onKey, true );
				parts.overlay.classList.remove( 'is-visible' );
				setTimeout( function () {
					if ( parts.overlay.parentNode ) {
						parts.overlay.parentNode.removeChild( parts.overlay );
					}
					if ( prevFocus && typeof prevFocus.focus === 'function' ) {
						prevFocus.focus();
					}
					resolve( result );
				}, 150 );
			}

			function onKey( e ) {
				if ( e.key === 'Escape' ) {
					e.preventDefault();
					close( false );
					return;
				}
				if ( e.key === 'Tab' ) {
					var nodes = parts.dialog.querySelectorAll( FOCUSABLE );
					if ( ! nodes.length ) {
						return;
					}
					var first = nodes[ 0 ];
					var last  = nodes[ nodes.length - 1 ];
					if ( e.shiftKey && document.activeElement === first ) {
						e.preventDefault();
						last.focus();
					} else if ( ! e.shiftKey && document.activeElement === last ) {
						e.preventDefault();
						first.focus();
					}
				}
			}

			parts.overlay.addEventListener( 'click', function ( e ) {
				if ( e.target === parts.overlay ) {
					close( false );
				}
			} );
			parts.cancel.addEventListener( 'click', function () {
				close( false );
			} );
			parts.confirm.addEventListener( 'click', function () {
				// With an `input` prompt the answer is { value }, still truthy, so `ok` checks work.
				close( parts.input ? { value: parts.input.value.trim() } : true );
			} );
			document.addEventListener( 'keydown', onKey, true );

			document.body.appendChild( parts.overlay );

			// Trigger transition. A danger dialog focuses Cancel, not Confirm —
			// an Enter keypress right after the triggering click (e.g. a
			// double-click, or a key still held down) must not immediately
			// confirm a destructive action.
			setTimeout( function () {
				parts.overlay.classList.add( 'is-visible' );
				// A reason box gets the focus: Enter there adds a line, it never confirms.
				( parts.input || ( 'danger' === o.tone ? parts.cancel : parts.confirm ) ).focus();
			}, 10 );
		} );
	};

	/*
	 * Declarative confirmation for plain forms:
	 *   <form data-listora-confirm-form data-confirm-message="Close this need?">
	 * The form posts only after the member confirms. Captured before other
	 * submit listeners, so a submit-lock does not freeze the button while the
	 * modal is open. The attribute shipped on "Close this need" with nothing
	 * reading it, so that form closed on one click.
	 */
	document.addEventListener(
		'submit',
		function ( e ) {
			var form = e.target;
			if ( ! form || ! form.matches || ! form.matches( 'form[data-listora-confirm-form]' ) ) {
				return;
			}
			if ( '1' === form.getAttribute( 'data-listora-confirmed' ) ) {
				form.removeAttribute( 'data-listora-confirmed' );
				return;
			}
			e.preventDefault();
			var submitter = e.submitter || null;
			window.listoraConfirm( {
				message: form.getAttribute( 'data-confirm-message' ) || '',
				tone: 'danger',
			} ).then( function ( ok ) {
				if ( ! ok ) {
					return;
				}
				form.setAttribute( 'data-listora-confirmed', '1' );
				if ( form.requestSubmit ) {
					form.requestSubmit( submitter );
				} else {
					form.submit();
				}
			} );
		},
		true
	);
} )();
