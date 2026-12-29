/**
 * User Dashboard — Interactivity API view module.
 *
 * Handles tab switching, URL hash sync, keyboard nav, and listing menus.
 *
 * @package WBListora
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import '../../interactivity/store.js';
import { t, tf, tn } from '../../utils/i18n.js';
import {
	abortableApiFetch,
	abortableFetch,
	isAbortError,
	NETWORK_SLOW_MESSAGE,
} from '../../utils/abortable-fetch.js';

/**
 * Show one dashboard tab and its panel.
 *
 * Shared by a member's click and by the initial load. The load path calls this
 * directly: a synthetic `.click()` on the nav link bubbled to WordPress's
 * Customizer preview, which read it as navigation and reloaded the preview
 * forever.
 *
 * @param {HTMLElement} dashboard The `.listora-dashboard` root.
 * @param {string}      tabId     Tab slug.
 * @param {boolean}     syncUrl   Write `?tab=` to the address bar (a member's switch, not the load).
 */
function activateDashTab( dashboard, tabId, syncUrl ) {
	// Deactivate all tabs and panels.
	dashboard.querySelectorAll( '.listora-dashboard__nav-item, .listora-dashboard__tab' ).forEach( ( tab ) => {
		tab.classList.remove( 'is-active' );
		tab.setAttribute( 'aria-selected', 'false' );
	} );
	dashboard.querySelectorAll( '.listora-dashboard__panel' ).forEach( ( panel ) => {
		panel.hidden = true;
	} );

	// Activate clicked tab and panel.
	const tab = dashboard.querySelector( `#dash-tab-${ tabId }` );
	const panel = dashboard.querySelector( `#dash-panel-${ tabId }` );

	if ( tab ) {
		tab.classList.add( 'is-active' );
		tab.setAttribute( 'aria-selected', 'true' );
	}
	if ( panel ) {
		panel.hidden = false;
	}

	// Header actions follow the tab: Add Listing is filled only where adding is the task
	// (the server lists those tabs), and a phone hides the actions elsewhere.
	const actions = dashboard.querySelector( '.listora-dashboard__header-actions' );
	if ( actions ) {
		const onTask = ( actions.dataset.listoraTaskTabs || '' ).split( ' ' ).includes( tabId );
		actions.classList.toggle( 'is-off-task', ! onTask );
		const add = actions.querySelector( '.listora-dashboard__add-listing' );
		if ( add ) {
			add.classList.toggle( 'listora-btn--primary', onTask );
			add.classList.toggle( 'listora-btn--secondary', ! onTask );
		}
	}

	// The address bar carries `?tab=`, the same shape the links use, so
	// what a member copies is what the server renders on load. Applying the
	// tab the URL already names must not rewrite it (it would drop `?action=edit&id=N`).
	if ( syncUrl && typeof window !== 'undefined' ) {
		const url = new URL( window.location.href );
		url.searchParams.set( 'tab', tabId );
		// `?action=edit&id=N` (an edit-listing deep link
		// into this tab) survived a client-side tab switch, so navigating
		// away to e.g. Credits and back re-triggered edit mode for a
		// listing the member was no longer looking at.
		url.searchParams.delete( 'action' );
		url.searchParams.delete( 'id' );
		url.hash = '';
		window.history.replaceState( null, '', url.toString() );
	}

	/*
	 * Rename the document to the tab the member is actually on.
	 *
	 * The dashboard lives on a page called "My Listings", so the
	 * browser tab, the history entry and the screen-reader page
	 * announcement all still said "My Listings" while the member was
	 * reading Credits or Claims. Tabs switch client
	 * side, so nothing ever re-titled the document.
	 *
	 * The theme's own <h1 class="entry-title"> also says "My Listings"
	 * and is rendered from the page title — that one is the theme's to
	 * draw and cannot be corrected from here. This fixes the parts the
	 * plugin owns and marks the active panel for assistive tech.
	 */
	if ( typeof document !== 'undefined' && tab ) {
		// The clean label, NOT textContent — the button also carries a
		// count badge, so textContent titled the page "Credits 48.00".
		// Server-stamped from the same map the document title uses.
		const tabLabel = (
			tab.dataset.listoraTabLabel ||
			( tab.textContent || '' ).replace( /\s+/g, ' ' ).trim()
		).trim();
		if ( tabLabel ) {
			// The phone switcher names the section and closes once one is chosen.
			const switcher = dashboard.querySelector( '.listora-dashboard__switcher' );
			if ( switcher ) {
				switcher.querySelector( '.listora-dashboard__switcher-label' ).textContent = tabLabel;
				switcher.open = false;
			}
			if ( ! dashboard.dataset.listoraBaseTitle ) {
				// Everything after the first separator is the site name.
				dashboard.dataset.listoraBaseTitle =
					document.title.split( /\s[–|-]\s/ ).slice( 1 ).join( ' – ' ) || document.title;
			}
			const suffix = dashboard.dataset.listoraBaseTitle;
			document.title = suffix ? `${ tabLabel } – ${ suffix }` : tabLabel;

			// The VISIBLE heading too. Updating only document.title
			// left the member looking at a heading naming a different
			// section than the panel below it.
			const heading = dashboard.querySelector( '[data-listora-dash-heading]' );
			if ( heading ) {
				heading.textContent = tabLabel;
				heading.classList.toggle(
					'is-page-title',
					tabLabel === heading.dataset.pageTitle
				);
			}
		}
	}

	if ( panel ) {
		// Move focus intent to the panel without stealing it: a screen
		// reader user tabbing on lands inside the content they chose.
		panel.setAttribute( 'tabindex', '-1' );
	}
}

store( 'listora/directory', {
	actions: {
		/**
		 * Switch dashboard tab.
		 */
		switchDashTab( event ) {
			const ctx = getContext();
			const tabId = ctx.tabId;
			const el = getElement();
			const dashboard = el.ref.closest( '.listora-dashboard' );
			if ( ! dashboard ) return;

			// The nav items are real links (`?tab=`) so they open in a new tab
			// and share; a plain click switches in place instead of reloading.
			// A modified click keeps the browser's own behaviour.
			if ( event && ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || 1 === event.button ) ) {
				return;
			}
			if ( event && typeof event.preventDefault === 'function' ) {
				event.preventDefault();
			}

			activateDashTab( dashboard, tabId, true );
		},

		/**
		 * Toggle listing three-dot menu.
		 */
		toggleListingMenu() {
			const el = getElement();
			const dropdown = el.ref.closest( '.listora-dashboard__menu-wrap' )?.querySelector( '.listora-dashboard__menu-dropdown' );
			if ( ! dropdown ) return;

			const isOpen = ! dropdown.hidden;

			// Close all other open menus first.
			document.querySelectorAll( '.listora-dashboard__menu-dropdown' ).forEach( ( d ) => {
				d.hidden = true;
			} );

			dropdown.hidden = isOpen;

			// Close on outside click.
			if ( ! isOpen ) {
				const closeHandler = ( e ) => {
					if ( ! dropdown.contains( e.target ) && ! el.ref.contains( e.target ) ) {
						dropdown.hidden = true;
						document.removeEventListener( 'click', closeHandler );
					}
				};
				setTimeout( () => document.addEventListener( 'click', closeHandler ), 0 );
			}
		},
	},

	callbacks: {
		/**
		 * On dashboard init — restore tab from URL hash, setup keyboard nav.
		 */
		onDashboardInit() {
			if ( typeof window === 'undefined' ) return;

			const dashboard = document.querySelector( '.listora-dashboard' );
			if ( ! dashboard ) return;

			// Folded profile parts: keep each row's summary current, open a part holding a field
			// the browser refuses, and open the part a link points at (#listora-notifications).
			const recount = ( event ) => {
				const fold = event.target.closest?.( '.listora-dashboard__fold[data-fold-count]' );
				if ( ! fold ) return;
				const fields = [ ...fold.querySelectorAll( 'input' ) ];
				const used = fields.filter( ( f ) => ( 'checkbox' === f.type ? f.checked : f.value.trim() ) ).length;
				fold.querySelector( '.listora-dashboard__fold-state' ).textContent = fold.dataset.foldCount
					.replace( '%1$s', used )
					.replace( '%2$s', fields.length );
			};
			dashboard.addEventListener( 'change', recount );
			dashboard.addEventListener(
				'invalid',
				( event ) => {
					const fold = event.target.closest( '.listora-dashboard__fold' );
					if ( fold ) fold.open = true;
				},
				true
			);
			const section = new URLSearchParams( window.location.search ).get( 'section' );
			const target = window.location.hash.startsWith( '#listora-' ) ? window.location.hash.slice( 1 ) : `listora-${ section }`;
			const linked = document.getElementById( target );
			if ( linked && linked.classList.contains( 'listora-dashboard__fold' ) ) {
				linked.open = true;
				window.setTimeout( () => linked.scrollIntoView( { block: 'start' } ), 300 );
			}

			// Restore tab from URL — `?tab=...` query first (the
			// post-reply submitReply redirect path, the share-a-link
			// path), falling back to `#hash` for legacy bookmarks.
			// Without the query lookup the dashboard panels render
			// with their template-level `hidden` defaults (Reviews,
			// Favorites, Profile all start hidden) and stay hidden
			// after a `?tab=reviews` reload because no JS event ever
			// flips them — so the tab is applied here.
			const params  = new URLSearchParams( window.location.search );
			const queryTab = ( params.get( 'tab' ) || '' ).trim();
			// `?reply=ID`: put the cursor in that review's reply box.
			const replyId = parseInt( params.get( 'reply' ), 10 );
			if ( replyId ) {
				window.setTimeout( () => {
					const box = document.getElementById( `listora-reply-${ replyId }` );
					box?.scrollIntoView( { block: 'center' } );
					box?.focus( { preventScroll: true } );
				}, 300 );
			}
			// Hash can legally contain `?` / `&` (e.g. `#credits?autologin=1`
			// from a post-redirect chain). querySelector would barf on the
			// raw string, so isolate just the tab-slug shape.
			const hashRaw  = window.location.hash.replace( '#', '' );
			const hashTab  = ( hashRaw.match( /^[a-z][a-z0-9_-]*/ ) || [ '' ] )[ 0 ];
			const targetTab = ( queryTab || hashTab ).replace( /[^a-z0-9_-]/gi, '' );
			if ( targetTab ) {
				if ( dashboard.querySelector( `#dash-tab-${ targetTab }` ) ) {
					activateDashTab( dashboard, targetTab, false );
				}
			}

			// Keyboard navigation for sidebar items.
			const sidebar = dashboard.querySelector( '.listora-dashboard__sidebar' );
			if ( sidebar ) {
				sidebar.addEventListener( 'keydown', ( e ) => {
					if ( e.key !== 'ArrowDown' && e.key !== 'ArrowUp' ) return;
					e.preventDefault();

					const items = Array.from( sidebar.querySelectorAll( '.listora-dashboard__nav-item' ) );
					const current = document.activeElement;
					const idx = items.indexOf( current );

					let next;
					if ( e.key === 'ArrowDown' ) {
						next = items[ Math.min( idx + 1, items.length - 1 ) ];
					} else {
						next = items[ Math.max( idx - 1, 0 ) ];
					}

					if ( next ) {
						next.focus();
					}
				} );
			}
		},
	},
} );

/**
 * Resend verification email — wires the dashboard "Resend verification email"
 * buttons rendered next to listings stuck in pending_verification.
 */
function initVerifyResend() {
	document.querySelectorAll( '.listora-dashboard__verify-resend' ).forEach( ( btn ) => {
		if ( btn.dataset.listoraVerifyBound === '1' ) return;
		btn.dataset.listoraVerifyBound = '1';

		btn.addEventListener( 'click', () => {
			const listingId = parseInt( btn.dataset.listingId || '0', 10 );
			if ( ! listingId ) return;

			const wrap = btn.closest( '.listora-dashboard__verify-note' );
			const status = wrap ? wrap.querySelector( '.listora-dashboard__verify-status' ) : null;
			const original = btn.textContent;

			btn.disabled = true;
			btn.textContent = t( 'jsSending', 'Sending...' );
			if ( status ) status.hidden = true;

			abortableApiFetch( {
				path: '/listora/v1/submission/resend-verification',
				method: 'POST',
				data: { listing_id: listingId },
			} ).then( ( res ) => {
				if ( res && res.sent ) {
					if ( status ) {
						status.hidden = false;
						status.textContent = ' ✓ A fresh verification email is on its way.';
					}
					btn.textContent = t( 'jsSent', 'Sent' );
					setTimeout( () => {
						btn.disabled = false;
						btn.textContent = original;
					}, 60000 );
				} else if ( res && res.error === 'rate_limited' ) {
					if ( status ) {
						status.hidden = false;
						status.textContent = ' Please wait ' + ( res.retry_after || 60 ) + 's before resending.';
					}
					btn.textContent = original;
					setTimeout( () => {
						btn.disabled = false;
					}, ( res.retry_after || 60 ) * 1000 );
				} else {
					if ( status ) {
						status.hidden = false;
						status.textContent = ' Could not send the email — try again later.';
					}
					btn.disabled = false;
					btn.textContent = original;
				}
			} ).catch( ( err ) => {
				const data = err && err.data;
				if ( isAbortError( err ) ) {
					if ( status ) {
						status.hidden = false;
						status.textContent = ' ' + NETWORK_SLOW_MESSAGE;
					}
				} else if ( data && data.error === 'rate_limited' ) {
					if ( status ) {
						status.hidden = false;
						status.textContent = ' Please wait ' + ( data.retry_after || 60 ) + 's before resending.';
					}
				} else if ( status ) {
					status.hidden = false;
					status.textContent = ' Could not send the email — try again later.';
				}
				btn.disabled = false;
				btn.textContent = original;
			} );
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initVerifyResend );
} else {
	initVerifyResend();
}

/**
 * Renewal flow — confirm modal, REST POST, toast feedback.
 *
 * Flow:
 *   1. User clicks .listora-dashboard__renew-btn (or "Renew" menu item).
 *   2. We GET /listings/{id}/renewal-quote and populate the modal.
 *   3. User clicks "Confirm renewal" → POST /listings/{id}/renew.
 *   4. On 200: update DOM, hide button, success toast.
 *   5. On 402: show "Buy more credits" link inside modal.
 */
function initRenewalFlow() {
	const root = document.querySelector( '.listora-dashboard' );
	if ( ! root ) return;
	if ( root.dataset.listoraRenewBound === '1' ) return;
	root.dataset.listoraRenewBound = '1';

	const modal = root.querySelector( '[data-listora-renew-modal]' );
	if ( ! modal ) return;

	const titleEl = modal.querySelector( '.listora-dashboard__renew-modal-listing' );
	const planEl = modal.querySelector( '[data-listora-renew-plan]' );
	const costEl = modal.querySelector( '[data-listora-renew-cost]' );
	const durEl = modal.querySelector( '[data-listora-renew-duration]' );
	const balEl = modal.querySelector( '[data-listora-renew-balance]' );
	const balLabelEl = modal.querySelector( '[data-listora-renew-balance-label]' );
	const errEl = modal.querySelector( '[data-listora-renew-error]' );
	const confirmBtn = modal.querySelector( '[data-listora-renew-confirm]' );
	const buyBtn = modal.querySelector( '[data-listora-renew-buy]' );
	const toastStack = root.querySelector( '[data-listora-toast-stack]' );

	let activeListingId = 0;
	let activeQuote = null;

	const apiFetch = ( opts ) => {
		if ( window.wp && window.wp.apiFetch ) {
			return abortableApiFetch( opts );
		}
		// Minimal fallback — uses abortableFetch so a hung host doesn't
		// trap the renewal modal indefinitely.
		return abortableFetch(
			( opts.path.startsWith( '/' ) ? '/wp-json' + opts.path : opts.path ),
			{
				method: opts.method || 'GET',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.wpApiSettings ? window.wpApiSettings.nonce : '' },
				credentials: 'same-origin',
				body: opts.data ? JSON.stringify( opts.data ) : undefined,
			}
		).then( async ( res ) => {
			const body = await res.json().catch( () => ( {} ) );
			if ( ! res.ok ) {
				const err = new Error( body.message || res.statusText );
				err.code = body.code;
				err.data = Object.assign( { status: res.status }, body.data || {} );
				throw err;
			}
			return body;
		} );
	};

	const showToast = ( message, variant = 'success' ) => {
		if ( ! toastStack ) return;
		const toast = document.createElement( 'div' );
		toast.className = 'listora-dashboard__toast listora-dashboard__toast--' + variant;
		toast.textContent = message;
		toastStack.appendChild( toast );
		setTimeout( () => {
			toast.classList.add( 'is-fading' );
			setTimeout( () => toast.remove(), 320 );
		}, 4000 );
	};

	const closeModal = () => {
		modal.hidden = true;
		errEl.hidden = true;
		errEl.textContent = '';
		buyBtn.hidden = true;
		confirmBtn.disabled = false;
		confirmBtn.textContent = confirmBtn.dataset.originalText || 'Confirm renewal';
		activeListingId = 0;
		activeQuote = null;
	};

	const openModal = async ( listingId, listingTitle ) => {
		activeListingId = parseInt( listingId, 10 );
		if ( ! activeListingId ) return;

		titleEl.textContent = listingTitle || '';
		planEl.textContent = '…';
		costEl.textContent = '…';
		durEl.textContent = '…';
		balEl.textContent = '…';
		errEl.hidden = true;
		errEl.textContent = '';
		buyBtn.hidden = true;
		confirmBtn.disabled = true;
		if ( ! confirmBtn.dataset.originalText ) {
			confirmBtn.dataset.originalText = confirmBtn.textContent;
		}
		modal.hidden = false;

		try {
			const quote = await apiFetch( { path: '/listora/v1/listings/' + activeListingId + '/renewal-quote' } );
			activeQuote = quote;
			planEl.textContent = quote.plan_name ? quote.plan_name : t( 'jsRenewDefaultPlan', 'Standard' );
			costEl.textContent = ( quote.cost > 0 ) ? tn( 'jsRenewCredits', '%s credit', '%s credits', quote.cost, quote.cost ) : t( 'jsRenewFree', 'Free' );
			// 0 = the listing no longer expires after renewing.
			durEl.textContent = quote.duration_days > 0 ? tn( 'jsRenewDays', '%s day', '%s days', quote.duration_days, quote.duration_days ) : t( 'jsRenewNoExpiry', 'No expiry' );
			balEl.textContent = tn( 'jsRenewCredits', '%s credit', '%s credits', quote.balance, quote.balance );
			balEl.hidden = balLabelEl.hidden = ! ( quote.cost > 0 );

			if ( ! quote.can_renew_now ) {
				errEl.hidden = false;
				errEl.textContent = quote.reason || 'Listing not ready to renew yet.';
				confirmBtn.disabled = true;
				return;
			}

			if ( quote.cost > 0 && quote.balance < quote.cost ) {
				errEl.hidden = false;
				errEl.textContent = tn( 'jsNeedCredits', 'You need %1$s credit to renew (you have %2$s).', 'You need %1$s credits to renew (you have %2$s).', quote.cost, quote.cost, quote.balance );
				confirmBtn.disabled = true;
				if ( quote.purchase_url ) {
					buyBtn.href = quote.purchase_url;
					buyBtn.hidden = false;
				}
				return;
			}

			confirmBtn.disabled = false;
		} catch ( err ) {
			errEl.hidden = false;
			errEl.textContent = isAbortError( err )
				? NETWORK_SLOW_MESSAGE
				: ( ( err && err.message ) ? err.message : t( 'jsRenewLoadFailed', 'Could not load renewal pricing.' ) );
		}
	};

	const doRenew = async () => {
		if ( ! activeListingId ) return;
		confirmBtn.disabled = true;
		confirmBtn.textContent = t( 'jsRenewing', 'Renewing...' );
		errEl.hidden = true;
		errEl.textContent = '';
		buyBtn.hidden = true;

		try {
			const res = await apiFetch( {
				path: '/listora/v1/listings/' + activeListingId + '/renew',
				method: 'POST',
				data: {},
			} );

			if ( res && res.renewed ) {
				showToast( res.message || tf( 'jsRenewedUntil', 'Renewed until %s', res.new_expiry_human ) );

				// Update DOM: remove "Renew Now" buttons + warning pill on this row,
				// flip the row state to active, replace status pill if expired.
				const row = root.querySelector( '.listora-dashboard__listing-row[data-listora-listing-id="' + activeListingId + '"]' );
				if ( row ) {
					row.dataset.listoraState = 'active';
					row.querySelectorAll( '[data-listora-renew-listing]' ).forEach( ( el ) => el.remove() );
					const expiringPill = row.querySelector( '.listora-dashboard__status--expiring' );
					if ( expiringPill ) expiringPill.remove();
					const expiredPill = row.querySelector( '.listora-dashboard__status--expired' );
					if ( expiredPill ) {
						expiredPill.classList.remove( 'listora-dashboard__status--expired' );
						expiredPill.classList.add( 'listora-dashboard__status--publish' );
						expiredPill.textContent = t( 'jsPublished', 'Published' );
					}
					// Printed hidden for a listing that can be renewed.
					const expires = row.querySelector( '.listora-dashboard__listing-expires' );
					if ( expires ) {
						expires.hidden = ! res.new_expiry_human;
						expires.textContent = tf( 'jsExpires', 'Expires %s', res.new_expiry_human );
					}
					const viewLink = row.querySelector( '[data-listora-view-link]' );
					if ( viewLink ) viewLink.hidden = false;
				}

				closeModal();
				return;
			}

			errEl.hidden = false;
			errEl.textContent = ( res && res.message ) ? res.message : 'Renewal failed.';
			confirmBtn.disabled = false;
			confirmBtn.textContent = confirmBtn.dataset.originalText;
		} catch ( err ) {
			const data = ( err && err.data ) || {};
			confirmBtn.disabled = false;
			confirmBtn.textContent = confirmBtn.dataset.originalText;

			if ( isAbortError( err ) ) {
				errEl.hidden = false;
				errEl.textContent = NETWORK_SLOW_MESSAGE;
				showToast( NETWORK_SLOW_MESSAGE, 'error' );
				return;
			}

			if ( err && err.code === 'insufficient_credits' ) {
				errEl.hidden = false;
				errEl.textContent = err.message || 'Insufficient credits.';
				if ( data.balance !== undefined && balEl ) {
					balEl.textContent = tn( 'jsRenewCredits', '%s credit', '%s credits', data.balance, data.balance );
				}
				if ( data.purchase_url ) {
					buyBtn.href = data.purchase_url;
					buyBtn.hidden = false;
				}
				return;
			}

			errEl.hidden = false;
			errEl.textContent = ( err && err.message ) ? err.message : t( 'jsRenewFailed', 'Renewal failed. Try again.' );
			showToast( errEl.textContent, 'error' );
		}
	};

	// Wire renew triggers (delegated so dynamic rows still work).
	root.addEventListener( 'click', ( e ) => {
		const trigger = e.target.closest( '[data-listora-renew-listing]' );
		if ( trigger ) {
			e.preventDefault();
			openModal( trigger.getAttribute( 'data-listora-renew-listing' ), trigger.getAttribute( 'data-listing-title' ) );
			return;
		}
		const closer = e.target.closest( '[data-listora-renew-close]' );
		if ( closer ) {
			e.preventDefault();
			closeModal();
			return;
		}
		if ( e.target.closest( '[data-listora-renew-confirm]' ) ) {
			e.preventDefault();
			doRenew();
		}
	} );

	// Esc to close modal.
	document.addEventListener( 'keydown', ( e ) => {
		if ( ! modal.hidden && e.key === 'Escape' ) {
			closeModal();
		}
	} );

	// Filters are a GET form the server applies across every page:
	// hiding rows here only ever saw the 20 on screen. A select
	// change submits at once; the search box waits for Enter or Apply.
	const filtersForm = root.querySelector( '[data-listora-listing-filters]' );
	if ( filtersForm ) {
		filtersForm.querySelectorAll( '[data-listora-listing-filter]' ).forEach( ( select ) => {
			select.addEventListener( 'change', () => {
				if ( typeof filtersForm.requestSubmit === 'function' ) {
					filtersForm.requestSubmit();
				} else {
					filtersForm.submit();
				}
			} );
		} );
	}

	// Auto-open modal when arriving via ?renew={id} (e.g. from email CTA).
	const params = new URLSearchParams( window.location.search );
	const autoRenew = parseInt( params.get( 'renew' ) || '0', 10 );
	if ( autoRenew > 0 ) {
		const row = root.querySelector( '.listora-dashboard__listing-row[data-listora-listing-id="' + autoRenew + '"]' );
		if ( row ) {
			const trigger = row.querySelector( '[data-listora-renew-listing]' );
			const title = trigger ? trigger.getAttribute( 'data-listing-title' ) : '';
			openModal( autoRenew, title );
		}
	}
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initRenewalFlow );
} else {
	initRenewalFlow();
}

/**
 * Direct-payment-gateway checkout — Stripe / PayPal "Buy with X" buttons in
 * the credits tab pack cards. Click → POST /checkout/{gateway} → redirect.
 *
 * Out of band of the IAPI store because checkout is a one-shot navigation,
 * not a stateful interaction.
 */
const CHECKOUT_TIMEOUT_MS = 10000;

function handleDirectCheckoutClick( event ) {
	const button = event.target.closest( '[data-listora-credits-checkout]' );
	if ( ! button ) {
		return;
	}
	event.preventDefault();
	if ( button.disabled ) {
		return;
	}

	const gateway      = button.getAttribute( 'data-gateway' ) || '';
	const credits      = parseInt( button.getAttribute( 'data-credits' ) || '0', 10 );
	const priceCents   = parseInt( button.getAttribute( 'data-price-cents' ) || '0', 10 );
	const currency     = button.getAttribute( 'data-currency' ) || 'USD';
	const checkoutBase = button.getAttribute( 'data-checkout-base' ) || '';
	const returnUrl    = button.getAttribute( 'data-return-url' ) || '';
	const restNonce    = button.getAttribute( 'data-rest-nonce' ) || '';

	if ( ! gateway || ! checkoutBase || ! credits || ! priceCents ) {
		showCheckoutError( button, 'Invalid pack configuration. Please contact the site administrator.' );
		return;
	}

	// Billing details the gateway needs (credit-billing.js). Not ok = the form
	// was just shown or has a gap: the member fills it in and clicks Buy again.
	const billingCheck = window.listoraCreditBilling ? window.listoraCreditBilling.collect() : { ok: true };
	if ( ! billingCheck.ok ) {
		return;
	}

	const originalLabel = button.textContent;
	button.disabled = true;
	button.classList.add( 'is-busy' );
	button.textContent = t( 'jsRedirecting', 'Redirecting...' );

	const controller = new AbortController();
	const timer = setTimeout( () => controller.abort(), CHECKOUT_TIMEOUT_MS );

	fetch( checkoutBase + encodeURIComponent( gateway ), {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': restNonce,
		},
		body: JSON.stringify( {
			credits,
			price_cents: priceCents,
			currency,
			return_url: returnUrl,
			...( billingCheck.billing ? { billing: billingCheck.billing } : {} ),
		} ),
		signal: controller.signal,
	} )
		.then( async ( response ) => {
			const data = await response.json().catch( () => null );
			if ( ! response.ok || ! data || ! data.url ) {
				// Missing billing details is something the member can fix: open
				// the form and say so, instead of the generic "try again".
				// Listora's words per SDK error code; the SDK's own message stays
				// in the console.
				const known = ( data && ( window.listoraCreditErrors || {} )[ data.code ] ) || '';
				if ( data && 'billing_incomplete' === data.code && window.listoraCreditBilling && window.listoraCreditBilling.reveal( known ) ) {
					throw new Error( known );
				}
				if ( data && data.message ) {
					// eslint-disable-next-line no-console
					console.warn( 'Listora checkout:', data.code || '', data.message );
				}
				throw new Error( known || button.getAttribute( 'data-error-text' ) || 'Could not start checkout. Please try again.' );
			}
			window.location.href = data.url;
		} )
		.catch( ( err ) => {
			clearTimeout( timer );
			button.disabled = false;
			button.classList.remove( 'is-busy' );
			button.textContent = originalLabel;
			const message = err && err.name === 'AbortError'
				? NETWORK_SLOW_MESSAGE
				: ( err.message || 'Could not start checkout. Please try again.' );
			showCheckoutError( button, message );
		} )
		.finally( () => {
			clearTimeout( timer );
		} );
}

function showCheckoutError( button, message ) {
	const card = button.closest( '.listora-dashboard__credit-pack' );
	const host = card || button.parentElement;
	if ( ! host ) {
		return;
	}
	let target = host.querySelector( '.listora-dashboard__credit-pack-error' );
	if ( ! target ) {
		target = document.createElement( 'p' );
		target.className = 'listora-dashboard__credit-pack-error';
		target.setAttribute( 'role', 'alert' );
		host.appendChild( target );
	}
	target.textContent = String( message );
}

document.addEventListener( 'click', handleDirectCheckoutClick );

/**
 * Close the post-checkout banner without a round trip.
 *
 * The banner is rendered from `?wbcom_credits=…`, so it returned on every
 * reload and had nothing to close it - a member who had read it was left with
 * a purchase announcement on their dashboard indefinitely.
 *
 * The control is a link whose href already drops the query args, so this only
 * has to improve on that: remove the node in place, and rewrite the URL so
 * neither a reload nor the Back button brings it straight back.
 *
 * @param {MouseEvent} event Click event.
 * @return {void}
 */
function handleCreditsBannerDismiss( event ) {
	const trigger = event.target.closest( '[data-listora-credits-banner-dismiss]' );
	if ( ! trigger ) {
		return;
	}

	const banner = trigger.closest( '[data-listora-credits-banner]' );
	if ( ! banner ) {
		return; // No banner to close: let the link navigate.
	}

	event.preventDefault();
	banner.remove();

	try {
		// replaceState, not pushState: the banner URL should not stay in
		// history as somewhere Back can return to.
		window.history.replaceState( {}, '', trigger.getAttribute( 'href' ) || window.location.pathname );
	} catch ( e ) {
		// A browser that refuses the rewrite still got the banner removed;
		// the link's own href handles the next navigation.
	}
}

document.addEventListener( 'click', handleCreditsBannerDismiss );

/**
 * Post-checkout balance refresh — when the credits tab loads with a
 * `?wbcom_credits=success` banner, fetch the latest balance from the
 * SDK's REST endpoint. The webhook may have already credited the user
 * (we hide the "Updating your balance…" hint and replace it with the new
 * total) or may still be in-flight (we poll every 3s for up to 30s).
 */
async function refreshCreditsBalanceAfterCheckout() {
	const banner = document.querySelector( '[data-listora-credits-banner][data-status="success"]' );
	if ( ! banner ) {
		return;
	}

	const balanceLabel = document.querySelector( '[data-listora-credits-balance-status]' );
	const balanceEl    = document.querySelector( '.listora-dashboard__balance-number' );
	if ( ! balanceLabel || ! balanceEl ) {
		return;
	}

	/*
	 * Everything below is in the balance route's own MINOR units, because that
	 * is what the route returns. The card displays MAJOR units, so the value is
	 * converted and formatted at the one point it is written.
	 *
	 * `startBalance` is not read by stripping punctuation out of the
	 * rendered text - "100.00" becomes 10000, which matches minor
	 * units for a 2-decimal currency and silently does not for any other. The
	 * server states both numbers outright.
	 */
	const balanceDecimals = Math.max( 0, parseInt( banner.getAttribute( 'data-balance-decimals' ) || '0', 10 ) || 0 );
	const balanceScale    = Math.pow( 10, balanceDecimals );

	const startAttr    = banner.getAttribute( 'data-start-balance' );
	const startBalance = null === startAttr
		? parseInt( ( balanceEl.textContent || '0' ).replace( /[^0-9-]/g, '' ), 10 )
		: parseInt( startAttr, 10 ) || 0;

	const expected = parseInt( banner.getAttribute( 'data-credits' ) || '0', 10 );

	/**
	 * Render a minor-unit balance the way the server rendered the card.
	 *
	 * @param {number} minor Balance in the route's minor units.
	 * @return {string} Major-unit figure, localised.
	 */
	const formatBalance = ( minor ) => {
		const major = minor / balanceScale;

		try {
			return new Intl.NumberFormat( undefined, {
				minimumFractionDigits: 0,
				maximumFractionDigits: balanceDecimals,
			} ).format( major );
		} catch ( e ) {
			return String( +major.toFixed( balanceDecimals ) );
		}
	};

	/*
	 * Claim the payment on return, instead of only waiting for the webhook.
	 *
	 * Stripe sends the member back with `session_id=cs_…` in the URL. The SDK
	 * exposes `POST /claim/{gateway}` for exactly this: it verifies the session
	 * with the gateway and credits the account, idempotently, so calling it when
	 * the webhook has already landed is a no-op rather than a double-credit.
	 *
	 * Without it the page only POLLED the balance for 30 seconds. On any site
	 * where the webhook is slow, misconfigured, or unreachable — a local install,
	 * a firewalled host, a webhook the owner never set up — the member had paid
	 * and the credits simply never arrived. Claiming makes the return path
	 * self-sufficient and leaves the webhook as the backup, not the only route.
	 */
	const params   = new URLSearchParams( window.location.search );
	const gateway   = banner.getAttribute( 'data-gateway' ) || params.get( 'gateway' ) || 'stripe';
	// Stripe returns `session_id`; PayPal returns the order id as `token`. The
	// SDK claim captures and credits a PayPal order from that id (SDK 1.7.1),
	// so a PayPal return must claim with that id.
	const sessionId = params.get( 'session_id' ) || ( 'paypal' === gateway ? params.get( 'token' ) || '' : '' );

	/*
	 * One place that answers "what nonce do we send?".
	 *
	 * This file had three different answers: the checkout button read a
	 * data-rest-nonce attribute (correct), this block read
	 * window.listoraDashboard.restNonce (a global nothing ever localized, so
	 * always empty), and the balance poll sent no nonce at all. Core logs a
	 * cookie-authenticated request out entirely when X-WP-Nonce is missing,
	 * so both of those ran as anonymous and got a 401 from an authenticated
	 * route -- which looked exactly like the wrong-URL bug that preceded it.
	 */
	const restNonce = () =>
		banner.getAttribute( 'data-rest-nonce' ) ||
		( window.wpApiSettings && window.wpApiSettings.nonce ) ||
		'';

	/*
	 * What the claim said, so the page reports the real outcome. The claim answer must not be ignored: an unknown or foreign
	 * session would still read "Adding N credits…" and then "will appear shortly",
	 * and a reload of the success URL after crediting would never settle because
	 * the balance has already risen before the page rendered.
	 *
	 *   'credited' - credited now, earlier (`already`), or by a racing webhook (`duplicate`)
	 *   'failed'   - no such checkout for this account; nothing is coming
	 *   'pending'  - provider has not confirmed yet (202), or no answer: poll
	 */
	const claimOnce = async () => {
		if ( ! sessionId ) {
			return 'pending';
		}

		try {
			const r = await fetch( ( banner.getAttribute( 'data-claim-url' ) || '' ) + encodeURIComponent( gateway ), {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					// The route is authenticated and must not be callable
					// cross-site.
					'X-WP-Nonce': restNonce(),
				},
				body: JSON.stringify( { session_id: sessionId } ),
			} );
			const j = ( await r.json().catch( () => null ) ) || {};
			const code = j.code || j.error || '';
			if ( r.status === 202 ) {
				return 'pending';
			}
			if ( r.ok && j.received && ! j.error ) {
				return 'credited';
			}
			// A 5xx, or a nonce that expired while the member was on the
			// provider's page, can resolve on its own - keep polling. Every
			// other refusal (unknown or foreign session, amount mismatch,
			// gateway no longer configured) means nothing is coming, and
			// saying "will appear" would be untrue.
			if ( r.status >= 500 || code === 'rest_cookie_invalid_nonce' ) {
				return 'pending';
			}
			return 'failed';
		} catch ( e ) {
			// Network blip: the webhook is still a valid path, so fall back to
			// polling rather than alarming a paying member.
		}
		return 'pending';
	};

	const claim = await claimOnce();

	if ( claim === 'failed' ) {
		// Replace the whole banner: "Payment received. Adding N credits…" is
		// exactly the claim that is not true here.
		banner.classList.remove( 'listora-dashboard__credits-banner--success' );
		banner.classList.add( 'listora-dashboard__credits-banner--error' );
		// A fresh alert node: adding role="alert" to an existing live region
		// at the moment its text changes is not announced by every reader.
		const alert = document.createElement( 'span' );
		alert.setAttribute( 'role', 'alert' );
		alert.textContent = banner.getAttribute( 'data-failed-text' ) || '';
		/*
		 * Carry the dismiss control across the rewrite.
		 *
		 * replaceChildren() would take it with everything else, so a member
		 * whose claim failed - the one path a real Stripe return always takes
		 * when something is wrong - would be left with an error they could not
		 * close and a URL that brings it back on reload, on the path that
		 * matters most.
		 */
		const dismiss = banner.querySelector( '[data-listora-credits-banner-dismiss]' );
		if ( dismiss ) {
			banner.replaceChildren( alert, dismiss );
		} else {
			banner.replaceChildren( alert );
		}
		return;
	}

	const tryFetch = async () => {
		try {
			const r = await fetch( banner.getAttribute( 'data-balance-url' ) || '', {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': restNonce() },
			} );
			if ( ! r.ok ) return null;
			const j = await r.json();
			return typeof j.balance === 'number' ? j.balance : null;
		} catch ( e ) {
			return null;
		}
	};

	const settle = ( newBalance ) => {
		if ( typeof newBalance !== 'number' ) return false;
		// A confirmed claim settles on the current balance even when it did
		// not rise during this page view (credited before render, or a reload).
		if ( newBalance > startBalance || claim === 'credited' ) {
			balanceEl.textContent = formatBalance( newBalance );
			// The same balance, said twice more on this page.
			const badge = document.querySelector( '#dash-tab-credits .listora-dashboard__nav-count' );
			if ( badge ) {
				badge.textContent = balanceEl.textContent;
			}
			if ( newBalance >= 0 && newBalance >= Number( banner.getAttribute( 'data-low-below' ) ) ) {
				const card = balanceEl.closest( '.listora-dashboard__balance-card' );
				card.classList.remove( 'listora-dashboard__balance-card--low' );
				card.querySelector( '.listora-dashboard__balance-warning' )?.remove();
			}
			/*
			 * Confirm, rather than blanking the line. The banner above now says
			 * "Adding N credits…", so clearing this left the member on a
			 * half-finished sentence with no statement that it worked.
			 */
			balanceLabel.textContent = banner.getAttribute( 'data-confirmed-text' ) || '';
			refreshCreditHistory();
			return true;
		}
		return false;
	};

	// Immediate try.
	const first = await tryFetch();
	if ( settle( first ) ) return;

	// Poll up to 10 attempts, 3 seconds apart (~30s total).
	let attempts = 0;
	const interval = setInterval( async () => {
		attempts += 1;
		const next = await tryFetch();
		if ( settle( next ) || attempts >= 10 ) {
			clearInterval( interval );
			if ( attempts >= 10 ) {
				// A confirmed claim is confirmed even when the balance read
				// keeps failing; only an unconfirmed payment is "pending".
				balanceLabel.textContent = claim === 'credited'
					? banner.getAttribute( 'data-confirmed-text' ) || ''
					: banner.getAttribute( 'data-pending-text' ) || '';
			}
		}
	}, 3000 );
}

/**
 * The history was rendered before the payment was confirmed: show it with the new entry.
 * If the page cannot be read again, the list stays as it is until a reload.
 */
async function refreshCreditHistory() {
	const pick = ( doc ) => doc.querySelector( '[aria-labelledby="listora-credit-history-heading"]' );
	try {
		const page = await fetch( window.location.href, { credentials: 'same-origin' } );
		const next = page.ok && pick( new DOMParser().parseFromString( await page.text(), 'text/html' ) );
		if ( next ) pick( document )?.replaceWith( next );
	} catch {}
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', refreshCreditsBalanceAfterCheckout );
} else {
	refreshCreditsBalanceAfterCheckout();
}

/*
 * Leads tab: send a reply from the site (POST /leads/{id}/reply).
 *
 * Delegated, so it covers every lead card on the page with one listener.
 */
document.addEventListener( 'submit', async ( event ) => {
	const form = event.target.closest?.( '.listora-dashboard__lead-reply-form' );
	if ( ! form ) {
		return;
	}
	event.preventDefault();

	const row = form.closest( '[data-listora-lead]' );
	const field = form.querySelector( 'textarea' );
	const error = form.querySelector( '.listora-dashboard__lead-error' );
	const button = form.querySelector( 'button[type="submit"]' );
	const showError = ( text ) => {
		error.textContent = text;
		error.hidden = false;
	};

	error.hidden = true;
	button.disabled = true;
	try {
		const response = await fetch( form.dataset.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': form.dataset.restNonce || '' },
			body: JSON.stringify( { reply: field.value } ),
		} );
		const data = await response.json().catch( () => ( {} ) );
		if ( ! response.ok ) {
			showError( data.message || t( 'jsLeadReplyFailed', 'The reply could not be sent. Try again, or reply from your own email.' ) );
			return;
		}
		const sent = row.querySelector( '[data-listora-lead-sent]' );
		// The answer carries the stored text ("&lt;"); show the characters.
		row.querySelector( '[data-listora-lead-sent-text]' ).textContent = new window.DOMParser().parseFromString( data.reply, 'text/html' ).body.textContent;
		sent.hidden = false;
		const status = row.querySelector( '[data-listora-lead-status]' );
		status.textContent = form.dataset.sentText;
		status.classList.replace( 'listora-badge--warning', 'listora-badge--success' );
		field.value = '';
		const details = form.closest( 'details' );
		const summary = details.querySelector( 'summary' );
		summary.textContent = summary.dataset.againText || summary.textContent;
		details.open = false;
		window.listoraToast?.( t( 'jsLeadReplySent', 'Reply sent.' ), 'success' );
	} catch ( e ) {
		showError( t( 'jsLeadReplyFailed', 'The reply could not be sent. Try again, or reply from your own email.' ) );
	} finally {
		button.disabled = false;
	}
} );
