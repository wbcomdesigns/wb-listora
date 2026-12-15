/**
 * Listing Reviews — Interactivity API view module.
 *
 * Handles review form toggle, submission, helpful votes, report, reply.
 *
 * @package WBListora
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import '../../interactivity/store.js';
import { t } from '../../utils/i18n.js';
import {
	abortableApiFetch,
	isAbortError,
	NETWORK_SLOW_MESSAGE,
} from '../../utils/abortable-fetch.js';

store( 'listora/directory', {
	actions: {
		/**
		 * Sort reviews by changing URL parameter — server re-renders in new order.
		 */
		sortReviews() {
			const el = getElement();
			const sort = el.ref.value;
			const url = new URL( window.location.href );
			if ( sort && sort !== 'newest' ) {
				url.searchParams.set( 'review_sort', sort );
			} else {
				url.searchParams.delete( 'review_sort' );
			}
			window.location.href = url.toString();
		},

		/**
		 * Toggle review form visibility.
		 */
		toggleReviewForm() {
			const el = getElement();
			const block = el.ref.closest( '.listora-reviews' );
			const form = block?.querySelector( '#listora-review-form' );
			if ( form ) {
				form.hidden = ! form.hidden;
				if ( ! form.hidden ) {
					const firstInput = form.querySelector( 'input[type="radio"], input[type="text"]' );
					if ( firstInput ) firstInput.focus();
				}
			}
		},

		/**
		 * Submit review via REST API.
		 */
		// One review submit for the reviews block and the listing page (store.js submitDetailReviewForm);
		// this name stays for templates that still call it.
		submitReviewForm( event ) {
			return store( 'listora/directory' ).actions.submitDetailReviewForm( event );
		},

		async voteReviewHelpful() {
			const ctx = getContext();
			const el = getElement();
			const btn = el.ref;

			try {
				const response = await abortableApiFetch( {
					path: `/listora/v1/reviews/${ ctx.reviewId }/helpful`,
					method: 'POST',
				} );

				// Update count in UI safely.
				let countSpan = btn.querySelector( '.listora-reviews__helpful-count' );
				if ( countSpan ) {
					countSpan.textContent = `(${ response.helpful_count })`;
				} else {
					countSpan = document.createElement( 'span' );
					countSpan.className = 'listora-reviews__helpful-count';
					countSpan.textContent = `(${ response.helpful_count })`;
					btn.appendChild( countSpan );
				}

				btn.disabled = true;
				btn.style.color = 'var(--listora-primary)';
			} catch ( error ) {
				// Already voted, network error, or timeout — silently handle.
				// Surface a toast for timeout so the user knows to retry.
				if ( isAbortError( error ) && window.listoraToast ) {
					window.listoraToast( NETWORK_SLOW_MESSAGE, 'error' );
				}
				btn.style.opacity = '0.5';
			}
		},

		// `showReportModal` now lives in src/interactivity/store.js — it opens
		// the accessible, focus-managed page-level review-report dialog
		// (templates/blocks/listing-reviews/reviews.php) instead of the former
		// native prompt(), which was inaccessible to screen readers and blocked
		// under strict Content-Security-Policy. Per the plugin's IAPI rule, all
		// actions live in the shared store, not in individual view.js files.

		/**
		 * Show reply form for listing owner.
		 */
		showReplyForm() {
			const ctx = getContext();
			const el = getElement();
			const review = el.ref.closest( '.listora-reviews__review' );
			if ( ! review ) return;

			// Check if form already exists.
			if ( review.querySelector( '.listora-reviews__reply-form' ) ) return;

			const form = document.createElement( 'div' );
			form.className = 'listora-reviews__reply-form';
			form.style.cssText = 'margin-top:0.75rem;margin-left:var(--listora-space-4);';

			const textarea = document.createElement( 'textarea' );
			textarea.className = 'listora-input listora-submission__textarea';
			textarea.rows = 3;
			textarea.placeholder = t( 'jsReplyPlaceholder', 'Write your reply...' );
			textarea.required = true;
			form.appendChild( textarea );

			const btnRow = document.createElement( 'div' );
			btnRow.style.cssText = 'display:flex;gap:0.5rem;margin-top:0.5rem;';

			const submitBtn = document.createElement( 'button' );
			submitBtn.className = 'listora-btn listora-btn--primary';
			submitBtn.textContent = t( 'jsReply', 'Reply' );
			submitBtn.style.fontSize = '0.85rem';
			submitBtn.addEventListener( 'click', async () => {
				const content = textarea.value.trim();
				if ( ! content ) return;

				submitBtn.disabled = true;
				submitBtn.textContent = t( 'jsSending', 'Sending...' );

				try {
					await abortableApiFetch( {
						path: `/listora/v1/reviews/${ ctx.reviewId }/reply`,
						method: 'POST',
						data: { content },
					} );
					window.location.reload();
				} catch ( error ) {
					if ( window.listoraToast ) {
						const msg = isAbortError( error )
							? NETWORK_SLOW_MESSAGE
							: ( error.message || 'Failed to reply.' );
						listoraToast( msg, { type: 'error' } );
					}
					submitBtn.disabled = false;
					submitBtn.textContent = t( 'jsReply', 'Reply' );
				}
			} );
			btnRow.appendChild( submitBtn );

			const cancelBtn = document.createElement( 'button' );
			cancelBtn.className = 'listora-btn listora-btn--text';
			cancelBtn.textContent = t( 'jsCancel', 'Cancel' );
			cancelBtn.style.fontSize = '0.85rem';
			cancelBtn.addEventListener( 'click', () => form.remove() );
			btnRow.appendChild( cancelBtn );

			form.appendChild( btnRow );
			el.ref.replaceWith( form );
		},

		/**
		 * Load more reviews.
		 */
		async loadMoreReviews() {
			// For v1, reload page — in v2, use AJAX pagination.
			window.location.hash = 'reviews';
			window.location.reload();
		},
	},
} );
