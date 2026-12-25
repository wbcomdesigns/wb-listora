/**
 * Listing Submission — Interactivity API view module.
 *
 * Handles multi-step navigation, form validation, draft saving, and submission.
 *
 * @package WBListora
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import '../../interactivity/store.js';
import { t, tf, tn } from '../../utils/i18n.js';
import { initMapPickers } from '../../utils/map-picker.js';
import {
	initBusinessHoursBuilder,
	initBusinessHoursPickers,
	renumberHoursRanges,
} from '../../utils/business-hours-builder.js';
import { captchaFields, resetCaptcha } from '../../utils/captcha.js';
import {
	abortableApiFetch,
	abortableFetch,
	isAbortError,
	NETWORK_SLOW_MESSAGE,
} from '../../utils/abortable-fetch.js';

store( 'listora/directory', {
	actions: {
		/**
		 * Move to next step.
		 */
		nextSubmissionStep() {
			const el = getElement();
			const form = el.ref.closest( '.listora-submission' );
			if ( ! form ) return;

			const steps = form.querySelectorAll( '.listora-submission__step' );
			const indicators = form.querySelectorAll( '.listora-submission__step-indicator' );
			const lines = form.querySelectorAll( '.listora-submission__step-line' );
			let currentIdx = -1;

			steps.forEach( ( step, i ) => {
				if ( ! step.hidden ) currentIdx = i;
			} );

			if ( ! validateStep( steps[ currentIdx ] ) ) return;

			if ( currentIdx < steps.length - 1 ) {
				steps[ currentIdx ].hidden = true;
				steps[ currentIdx + 1 ].hidden = false;
				dismissDraftNotice( form );

				if ( indicators[ currentIdx ] ) {
					indicators[ currentIdx ].classList.remove( 'is-current' );
					indicators[ currentIdx ].classList.add( 'is-completed' );
					indicators[ currentIdx ].removeAttribute( 'aria-current' );
				}
				if ( indicators[ currentIdx + 1 ] ) {
					indicators[ currentIdx + 1 ].classList.add( 'is-current' );
					indicators[ currentIdx + 1 ].setAttribute( 'aria-current', 'step' );
				}
				// Mark connecting line as completed.
				if ( lines[ currentIdx ] ) {
					lines[ currentIdx ].classList.add( 'is-completed' );
				}

				// Update progressbar's aria-valuenow so screen readers
				// announce step progression (the stepper.php server-side
				// markup ships aria-valuenow="1" — never updated until now).
				const progressbarNext = form.querySelector( '.listora-submission__progress' );
				if ( progressbarNext ) {
					progressbarNext.setAttribute( 'aria-valuenow', String( currentIdx + 2 ) );
				}

				updateNavButtons( form, currentIdx + 1, steps.length );

				// Rebuild preview whenever the user lands on
				// the preview step, regardless of how many steps were
				// traversed in this transition. Not gated on
				// `currentIdx + 1 === steps.length - 1` which is correct for
				// the single-step-forward case but missed paths where the
				// wizard collapses steps in edit-mode or jumps via the
				// Save Draft → resume flow.
				if ( steps[ currentIdx + 1 ].dataset.step === 'preview' ) {
					buildPreview( form );
					updateCreditBanner( form );
				}

				if ( steps[ currentIdx + 1 ].dataset.step === 'details' ) {
					initMapPickers( steps[ currentIdx + 1 ] );
				}

				form.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		},

		/**
		 * Move to previous step.
		 */
		prevSubmissionStep() {
			const el = getElement();
			const form = el.ref.closest( '.listora-submission' );
			if ( ! form ) return;

			const steps = form.querySelectorAll( '.listora-submission__step' );
			const indicators = form.querySelectorAll( '.listora-submission__step-indicator' );
			const lines = form.querySelectorAll( '.listora-submission__step-line' );
			let currentIdx = -1;

			steps.forEach( ( step, i ) => {
				if ( ! step.hidden ) currentIdx = i;
			} );

			if ( currentIdx > 0 ) {
				steps[ currentIdx ].hidden = true;
				steps[ currentIdx - 1 ].hidden = false;

				if ( indicators[ currentIdx ] ) {
					indicators[ currentIdx ].classList.remove( 'is-current' );
					indicators[ currentIdx ].removeAttribute( 'aria-current' );
				}
				if ( indicators[ currentIdx - 1 ] ) {
					indicators[ currentIdx - 1 ].classList.remove( 'is-completed' );
					indicators[ currentIdx - 1 ].classList.add( 'is-current' );
					indicators[ currentIdx - 1 ].setAttribute( 'aria-current', 'step' );
				}
				// Revert connecting line.
				if ( lines[ currentIdx - 1 ] ) {
					lines[ currentIdx - 1 ].classList.remove( 'is-completed' );
				}

				const progressbarPrev = form.querySelector( '.listora-submission__progress' );
				if ( progressbarPrev ) {
					progressbarPrev.setAttribute( 'aria-valuenow', String( currentIdx ) );
				}

				updateNavButtons( form, currentIdx - 1, steps.length );

				// If the user navigates BACK into the preview
				// step (e.g. went Submit → Cancel → Back), rebuild so any
				// edits they made on the way are reflected.
				if ( steps[ currentIdx - 1 ].dataset.step === 'preview' ) {
					buildPreview( form );
					updateCreditBanner( form );
				}

				form.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		},

		/**
		 * Select listing type — populate category dropdown + reveal type-specific fields.
		 *
		 * Category options are empty on first render when there's no pre-set
		 * listingType (the "Pick your type" flow). Fetch the type's allowed
		 * categories via REST and hydrate the select. The user advances to
		 * Step 2 explicitly via the Continue button — selecting a Type does
		 * NOT auto-advance, matching standard wizard UX (deterministic step
		 * navigation, no surprise page transitions on a single click).
		 */
		selectSubmissionType() {
			const el = getElement();
			const container = el.ref.closest( '.listora-submission' );
			const radio = el.ref.querySelector( 'input[type="radio"]' ) || el.ref.closest( 'label' )?.querySelector( 'input[type="radio"]' );
			const slug = radio?.value || '';

			if ( ! slug || ! container ) return;

			// 1) Hydrate the category dropdown from REST for the picked
			//    type. Do not short-circuit when the dropdown already has
			//    options, or switching from
			//    Place → Hotel keeps showing Place categories. Reset
			//    to the placeholder + a transient "Loading…" entry every
			//    time the user picks a type, then repopulate from REST.
			const categorySelect = container.querySelector( '[name="category"]' );

			/**
			 * Category is required only when the chosen type HAS categories.
			 *
			 * `allowed_categories` is a per-type allowlist and an empty one is a
			 * legitimate configuration — `business` ships that way. The template
			 * already suppresses the field when it knows the type
			 * (step-basic.php:43), but in the WIZARD no type is known at render
			 * time, so the select is always printed, always `required`, and the
			 * JS below is the only thing that ever fills it. For a type with no
			 * categories it stayed at the bare placeholder while still carrying
			 * `required` — a control with nothing to choose that refuses to let
			 * you past Basic Info. The form became unsubmittable for that type
			 * with no way to tell why.
			 *
			 * The server was never the blocker: `POST /submit` accepts a listing
			 * with no category and returns 201. This is a client-side dead end
			 * only, so the invariant is simply: required IFF there is something
			 * to pick. Applied on every path below — reset, success and failure —
			 * so a network blip cannot leave a permanently blocking control.
			 */
			const syncCategoryApplicability = () => {
				if ( ! categorySelect ) return;
				// options[0] is the always-present "Select a category" placeholder.
				const hasChoices = categorySelect.options.length > 1;
				const wrapper = categorySelect.closest( '.listora-submission__field' );

				categorySelect.required = hasChoices;
				if ( wrapper ) {
					wrapper.hidden = ! hasChoices;
				}
			};

			if ( categorySelect ) {
				if ( categorySelect.dataset.listoraTypeLoaded === slug ) {
					// Same type re-selected (e.g. label re-click) — nothing to do.
				} else {
					// Reset to placeholder. Keep first <option value="">…</option>
					// which the template renders so users always see a hint.
					while ( categorySelect.options.length > 1 ) {
						categorySelect.remove( 1 );
					}
					categorySelect.value = '';
					categorySelect.dataset.listoraTypeLoaded = slug;
					// Placeholder-only while the fetch is in flight — do not
					// block Continue on a control that has not loaded yet.
					syncCategoryApplicability();
					setUpCategoryPicker( categorySelect );

					abortableApiFetch( {
						path: `/listora/v1/listing-types/${ slug }/categories`,
					} )
						.then( ( categories ) => {
							// Race-guard: if user already picked a different
							// type while this fetch was in flight, drop the
							// stale response.
							if ( categorySelect.dataset.listoraTypeLoaded !== slug ) return;
							if ( ! Array.isArray( categories ) ) return;
							categories.forEach( ( cat ) => {
								const opt = document.createElement( 'option' );
								opt.value = cat.id;
								// Server sends parent-then-children order + depth;
								// indent so a subcategory
								// reads as belonging to the parent above it,
								// same convention WordPress's own category
								// dropdowns use.
								const depth = Number( cat.depth ) || 0;
								opt.textContent = '   '.repeat( depth ) + cat.name;
								opt.dataset.depth = String( depth );
								categorySelect.appendChild( opt );
							} );
							// An empty list is a legitimate answer, not an
							// error — hide the field rather than demanding a
							// choice that does not exist.
							syncCategoryApplicability();
							setUpCategoryPicker( categorySelect );
						} )
						.catch( () => {
							// Silently fail — user can still pick a type
							// again to retry, and the placeholder remains.
							if ( categorySelect.dataset.listoraTypeLoaded === slug ) {
								delete categorySelect.dataset.listoraTypeLoaded;
							}
							// Leave it non-required: an unreachable REST call
							// must not strand the member on Basic Info.
							syncCategoryApplicability();
						} );
				}
			}

			// 2) Mount the chosen type's fields from its inert <template>, so
			//    only one type's inputs are ever in the document.
			mountTypeFields( container, slug );
		},

		/**
		 * Handle form submission via REST API.
		 * When a listing_id hidden field is present (edit mode), uses POST /submit with the
		 * listing_id in the body — the server routes to update instead of create.
		 */
		async handleSubmission( event ) {
			event.preventDefault();

			const el = getElement();
			const form = el.ref.closest( '.listora-submission' );
			const formEl = form?.querySelector( '.listora-submission__form' );
			if ( ! formEl ) return;

			const hp = formEl.querySelector( '[name="listora_hp_field"]' );
			if ( hp && hp.value ) return;

			// Validate every step before submitting, in BOTH layouts.
			//
			// Not only for single-form, despite the wizard validating on each
			// Next: the wizard does not validate the
			// step it lands on, and the last step (Preview) is only ever
			// arrived at, never advanced past, so nothing else validates it.
			// Otherwise a listing could be submitted with the Terms of
			// Service checkbox untouched: add mode defaults to
			// the wizard layout.
			//
			// In wizard mode the failing step is usually hidden, so reveal it —
			// marking a field invalid on a step nobody can see reads as the
			// button doing nothing.
			const allSteps = Array.from(
				form.querySelectorAll( '.listora-submission__step' )
			);
			const isWizard = ! form.classList.contains(
				'listora-submission--single-form'
			);

			for ( let i = 0; i < allSteps.length; i++ ) {
				if ( ! validateStep( allSteps[ i ] ) ) {
					if ( isWizard && allSteps[ i ].hidden ) {
						showStepAt( form, i );
					}
					return;
				}
			}

			const submitBtn = form.querySelector( '.listora-submission__submit-btn' );
			const errorDiv = form.querySelector( '.listora-submission__error' );
			const successDiv = form.querySelector( '.listora-submission__success' );

			// Detect edit mode via hidden listing_id field.
			const listingIdInput = formEl.querySelector( '[name="listing_id"]' );
			const listingId = listingIdInput ? parseInt( listingIdInput.value, 10 ) : 0;
			const isEditMode = listingId > 0;

			const originalBtnText = submitBtn ? submitBtn.textContent.trim() : '';

			if ( submitBtn ) {
				submitBtn.disabled = true;
				submitBtn.textContent = isEditMode ? 'Updating...' : 'Submitting...';
			}
			if ( errorDiv ) errorDiv.hidden = true;

			try {
				// Refresh the CAPTCHA token; buildSubmissionData() reads the
				// hidden fields it fills.
				await captchaFields( formEl, 'listora_submit' );

				// Clear values of hidden conditional fields before submission.
				clearHiddenConditionalFields( formEl );

				const formData = buildSubmissionData( formEl );

				// Always use POST — the server detects listing_id in the body to route to update.
				// Use a longer timeout (60s) for submissions because file uploads can be slow.
				const response = await abortableApiFetch( {
					path: '/listora/v1/submit',
					method: 'POST',
					body: formData,
				}, 60000 );

				// The success view can still hand off to another
				// link/navigation (e.g. "View your listing"); mark the wizard done
				// so the beforeunload guard below doesn't warn on the way out, and
				// forget the remembered draft — this listing is no longer a draft
				// to offer resuming.
				formEl.dataset.listoraSubmitted = '1';
				forgetDraft();
				formEl.hidden = true;
				const progress = form.querySelector( '.listora-submission__progress' );
				if ( progress ) progress.remove();
				const nav = form.querySelector( '.listora-submission__nav' );
				if ( nav ) nav.remove();
				// Also hide the guest registration section.
				const guestReg = form.querySelector( '.listora-submission__guest-register' );
				if ( guestReg ) guestReg.hidden = true;
				// Also hide the duplicate review step if it was shown previously.
				const dupStep = form.querySelector( '.listora-submission__duplicate-review' );
				if ( dupStep ) dupStep.hidden = true;

				dismissDraftNotice( form );

				// Verification-required path — show the "Check your email" card
				// instead of the regular success message.
				if ( response && response.verification_required ) {
					showVerifyEmailCard( form, response );
				} else if ( successDiv ) {
					// The server words the outcome: live, pending review, waiting
					// for credits, or updated. A draft submitted from the edit
					// form is a submission, so its heading says so too.
					const successText = successDiv.querySelector( 'p' );
					if ( successText && response?.message ) {
						successText.textContent = response.message;
					}
					const heading = successDiv.querySelector( '[data-listora-submitted-title]' );
					if ( heading && response?.submitted ) {
						heading.textContent = heading.dataset.listoraSubmittedTitle;
					}
					successDiv.hidden = false;
				}
			} catch ( error ) {
				// The refused request used the single-use token; the retry needs a new one.
				resetCaptcha( formEl );
				// Detect duplicate-detected response (HTTP 409 with code "listora_duplicate_detected").
				const isDuplicate =
					error?.code === 'listora_duplicate_detected' ||
					error?.data?.status === 409 ||
					( Array.isArray( error?.duplicates ) && error.duplicates.length > 0 );

				if ( isDuplicate ) {
					const duplicates = Array.isArray( error.duplicates )
						? error.duplicates
						: ( error?.data?.duplicates || [] );

					showDuplicateReviewStep( form, duplicates );

					if ( submitBtn ) {
						submitBtn.disabled = false;
						submitBtn.textContent = originalBtnText || ( isEditMode ? 'Update Listing' : 'Submit Listing' );
					}
					return;
				}

				if ( errorDiv ) {
					errorDiv.hidden = false;
					const p = errorDiv.querySelector( 'p' );
					const msg = isAbortError( error )
						? NETWORK_SLOW_MESSAGE
						: ( error.message || 'Submission failed. Please try again.' );
					if ( p ) {
						p.textContent = msg;
						// 402: not enough credits for the submission cost.
						if ( error?.data?.credits_buy_url ) {
							const buy = document.createElement( 'a' );
							buy.href = error.data.credits_buy_url;
							buy.className = 'listora-btn listora-btn--secondary listora-btn--sm';
							buy.textContent = t( 'jsBuyCredits', 'Buy credits' );
							p.append( ' ', buy );
						}
					}
				}
				if ( submitBtn ) {
					submitBtn.disabled = false;
					submitBtn.textContent = originalBtnText || ( isEditMode ? 'Update Listing' : 'Submit Listing' );
				}
			}
		},


		/**
		 * Save draft via REST API.
		 * In edit mode, updates the existing listing. Otherwise creates a new draft.
		 */
		async saveDraft() {
			const el = getElement();
			const form = el.ref.closest( '.listora-submission' );
			const formEl = form?.querySelector( '.listora-submission__form' );
			// A theme's older copy of navigation.php may still show the button.
			if ( ! formEl || form.dataset.listoraNoDraft === '1' ) return;

			const btn = form.querySelector( '.listora-submission__save-draft' );
			const errorDiv = form.querySelector( '.listora-submission__error' );
			if ( btn ) btn.textContent = t( 'jsSaving', 'Saving...' );

			try {
				await persistDraft( formEl );
				if ( errorDiv ) errorDiv.hidden = true;

				if ( btn ) btn.textContent = '✓ Saved';
				setTimeout( () => {
					if ( btn ) btn.textContent = t( 'jsSaveDraft', 'Save Draft' );
				}, 2000 );
			} catch ( error ) {
				if ( btn ) btn.textContent = t( 'jsSaveDraft', 'Save Draft' );
				// Say why. A button that just flips back makes a refused save
				// (a 429, an expired session) look like nothing happened.
				// Same box the Submit path reports into.
				const p = errorDiv?.querySelector( 'p' );
				if ( p ) {
					p.textContent = isAbortError( error )
						? NETWORK_SLOW_MESSAGE
						: ( error?.message || t( 'jsDraftNotSaved', 'Your draft could not be saved. Please try again.' ) );
					errorDiv.hidden = false;
				}
			}
		},

		/**
		 * Auto-save draft (debounced, called on field changes).
		 */
		autoSaveDraft() {
			const el = getElement();
			const form = el.ref.closest( '.listora-submission' );
			const formEl = form?.querySelector( '.listora-submission__form' );
			if ( ! formEl ) return;
			scheduleAutoSave( formEl );
		},

		/**
		 * Evaluate conditional field visibility when a field value changes.
		 *
		 * Listens on inputs/selects with data-wp-on--change or data-wp-on--input.
		 * Finds all conditional fields in the form and shows/hides them based
		 * on their condition config.
		 */
		evaluateConditionalFields() {
			const el = getElement();
			const form = el.ref.closest( '.listora-submission__form' );
			if ( ! form ) return;

			evaluateConditionals( form );
		},

		/**
		 * Validate a field on blur.
		 *
		 * Radios and checkboxes have their state in `.checked` rather than
		 * `.value` — use group lookup so a user-selected Type passes
		 * validation and an unselected one is flagged.
		 */
		validateField() {
			const el = getElement();
			const field = el.ref.closest( '.listora-submission__field' );
			const input = el.ref;

			if ( ! field || ! input ) return;

			let hasValue;
			if ( input.type === 'radio' ) {
				const form = input.closest( 'form' );
				const checked = form
					? form.querySelector( 'input[type="radio"][name="' + CSS.escape( input.name ) + '"]:checked' )
					: ( input.checked ? input : null );
				hasValue = !! checked;
			} else if ( input.type === 'checkbox' ) {
				hasValue = !! input.checked;
			} else {
				hasValue = input.value.trim() !== '';
			}

			if ( input.required && ! hasValue ) {
				field.classList.remove( 'listora-submission__field--valid' );
				field.classList.add( 'listora-submission__field--error' );
			} else if ( hasValue ) {
				field.classList.remove( 'listora-submission__field--error' );
				field.classList.add( 'listora-submission__field--valid' );
			} else {
				field.classList.remove( 'listora-submission__field--valid', 'listora-submission__field--error' );
			}
		},

		/**
		 * Open WP media library for image uploads.
		 *
		 * Marks the click event so the delegated DOM fallback (defined at the
		 * bottom of this file) skips re-handling on visible elements where
		 * Interactivity API hydration succeeded.
		 */
		openMediaUpload( event ) {
			if ( event ) {
				event.__listoraMediaHandled = true;
			}
			const ctx = getContext();
			openMediaForTarget( ctx && ctx.uploadTarget ? ctx.uploadTarget : '' );
		},
	},
} );

/**
 * Commit a chosen attachment to the featured-image field and show its preview.
 *
 * Shared by the media-modal `select` handler and the drag-and-drop handler, so
 * the two entry points cannot drift on what "an image was chosen" means. Any
 * new upload path must call this rather than setting the input itself.
 *
 * @param {string} target     Upload target, e.g. `featured_image`.
 * @param {Object} attachment Attachment JSON (`id`, `url`, `sizes`).
 */
/**
 * Adopt the listing ID the server assigned to a freshly-saved draft.
 *
 * Both draft paths must keep the response, or the hidden input stays at
 * 0 and every later save posts as a brand-new listing. The server's duplicate
 * guard then rejects them, so only the FIRST save lands: the
 * member kept typing, the indicator keeps saying "Draft saved", and none of it
 * is stored. Writing the id back turns the second save into an update.
 *
 * @param {HTMLFormElement} formEl   The submission form.
 * @param {Object}          response Parsed REST response.
 */
function adoptDraftListingId( formEl, response ) {
	const id = parseInt( response?.listing_id ?? response?.id ?? 0, 10 );
	if ( ! id ) return;

	// The hidden listing_id field is only rendered in EDIT mode, so on a fresh
	// submission there is nothing to write to and the id would be dropped —
	// which is precisely the case that needs it, since every later save would
	// post as a brand-new listing again. Create the field when it is missing.
	let input = formEl.querySelector( '[name="listing_id"]' );
	if ( ! input ) {
		input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = 'listing_id';
		formEl.appendChild( input );
	}

	if ( ! parseInt( input.value, 10 ) ) {
		input.value = String( id );
	}
}

/**
 * The form's fields as FormData, with unticked checkboxes spelled out.
 *
 * A browser leaves an unchecked box out of the request entirely, and /submit
 * skips a field that is absent so a partial update cannot wipe it. Together
 * that made a toggle impossible to switch off from the edit form: untick
 * Position Filled, Submit, and it came back ticked. A hidden
 * "0" input would fix the POST but breaks the conditional-field lookup, which
 * finds the trigger by name and would find the hidden input first.
 *
 * @param {HTMLFormElement} formEl The submission form.
 * @return {FormData} The request body.
 */
function buildSubmissionData( formEl ) {
	const formData = new FormData( formEl );

	formEl.querySelectorAll( 'input[type="checkbox"][name^="meta_"]' ).forEach( ( box ) => {
		if ( box.disabled || formData.has( box.name ) ) {
			return;
		}
		// A single toggle sends "0"; a group (`name[]`) with nothing ticked
		// sends an empty value under its bare name, which sanitizes to [].
		formData.set( box.name.replace( /\[\]$/, '' ), box.name.endsWith( '[]' ) ? '' : '0' );
	} );

	return formData;
}

/**
 * Persist the wizard's current contents as a draft.
 *
 * The one place a draft is written. Three callers need it — the Save Draft
 * button, the 30-second autosave, and the buy-credits handoff — and a second
 * copy would be a second chance to forget adoptDraftListingId() and silently
 * stop saving, which is the bug this consolidates.
 *
 * @param {HTMLFormElement} formEl The submission form.
 * @return {Promise<number>} The draft's listing ID (0 if it could not be saved).
 */
async function persistDraft( formEl ) {
	const formData = buildSubmissionData( formEl );

	// Always say "draft". Sending it only for a NEW listing meant a second
	// Save Draft on the same draft arrived with no status, which /submit reads
	// as "submit it" - the draft went live with no plan. On a listing that is
	// not a draft the server ignores it and runs a normal, checked update.
	formData.set( 'status', 'draft' );

	const saved = await abortableApiFetch(
		{ path: '/listora/v1/submit', method: 'POST', body: formData },
		60000
	);
	adoptDraftListingId( formEl, saved );

	const draftId = parseInt(
		formEl.querySelector( '[name="listing_id"]' )?.value ?? 0,
		10
	);
	if ( draftId ) rememberDraft( draftId );

	return draftId;
}

/**
 * localStorage key remembering an in-progress draft's listing ID, so a
 * refresh or accidental close can offer to resume it
 * instead of starting the wizard over with everything gone. Scoped to this
 * browser only — the server-side draft is the real record; this is just a
 * pointer to it.
 */
const DRAFT_STORAGE_KEY = 'listora_draft_listing_id';

// Per member: on a shared browser the next person must not be offered someone else's draft.
const draftKey = () =>
	`${ DRAFT_STORAGE_KEY }_${ store( 'listora/directory' ).state.userId || 0 }`;

function rememberDraft( listingId ) {
	try {
		localStorage.setItem( draftKey(), String( listingId ) );
	} catch {
		// Private browsing / storage disabled: resume prompt just won't offer.
	}
}

function forgetDraft() {
	try {
		localStorage.removeItem( draftKey() );
	} catch {
		// Nothing to clean up if storage was never reachable.
	}
}

function getRememberedDraft() {
	try {
		return parseInt( localStorage.getItem( draftKey() ) ?? 0, 10 );
	} catch {
		return 0;
	}
}

/**
 * Auto-save a draft 30 seconds after the visitor stops typing/toggling
 * fields. Plain function (not an Interactivity API action) so both the
 * `autoSaveDraft` action and the delegated field-change listener below can
 * call it directly — same split as evaluateConditionals()/
 * evaluateConditionalFields() elsewhere in this file.
 *
 * @param {HTMLFormElement} formEl The submission form.
 */
function scheduleAutoSave( formEl ) {
	const wizard = formEl.closest( '.listora-submission' );
	const indicator = wizard?.querySelector( '.listora-submission__autosave' );

	// Not a draft: saving would change the listing itself, so it waits for
	// Update Listing. Leaving the page asks first (initUnsavedChangesGuard).
	if ( wizard.dataset.listoraNoDraft === '1' ) {
		wizard.dataset.listoraUnsaved = '1';
		return;
	}

	if ( wizard._autoSaveTimeout ) clearTimeout( wizard._autoSaveTimeout );

	wizard._autoSaveTimeout = setTimeout( async () => {
		// A draft needs a title and a listing type. Without them the server answers
		// 400 for a save the member never asked for, and the console fills with
		// errors on every incomplete step.
		const hasType =
			formEl.querySelector( 'input[name="listing_type"]:checked' )?.value ||
			formEl.querySelector( 'input[type="hidden"][name="listing_type"]' )?.value;
		if ( ! formEl.querySelector( '[name="title"]' )?.value.trim() || ! hasType ) {
			return;
		}

		if ( indicator ) {
			indicator.textContent = t( 'jsSaving', 'Saving...' );
			indicator.className = 'listora-submission__autosave listora-submission__autosave--saving';
		}

		try {
			await persistDraft( formEl );

			if ( indicator ) {
				indicator.textContent = t( 'jsDraftSaved', 'Draft saved' );
				indicator.className = 'listora-submission__autosave listora-submission__autosave--saved';
			}
		} catch {
			if ( indicator ) {
				indicator.textContent = '';
				indicator.className = 'listora-submission__autosave';
			}
		}
	}, 30000 );
}

function applyFeaturedAttachment( target, attachment ) {
	if ( ! attachment || ! attachment.id ) {
		return;
	}

	const input = document.querySelector( `input[name="${ target }"]` );
	if ( input ) {
		input.value = attachment.id;
		// Clears a "required" error shown for this field before the photo arrived.
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	// Show preview using safe DOM methods.
	const zone = document.querySelector( `[data-wp-context*="${ target }"]` );
	if ( zone ) {
		zone.textContent = '';
		const img = document.createElement( 'img' );
		img.src = attachment.sizes?.medium?.url || attachment.url;
		// The trigger is a <button> whose accessible name comes from its
		// content. Replacing the icon+prompt with an alt="" image would
		// leave it nameless — announced as just "button" — so the preview
		// carries the name instead. Matches the server-rendered edit-mode
		// markup in step-media.php.
		img.alt =
			( typeof window !== 'undefined' && window.listoraI18n?.featuredPreviewAlt ) ||
			'Featured image preview';
		img.classList.add( 'listora-submission__media-preview' );
		zone.appendChild( img );
	}
	toggleMediaActions( target, true );
}

/**
 * Report an upload problem through the toast, falling back to the inline alert.
 *
 * Mirrors the exact fallback chain the media-modal path already uses, so a
 * dropped file and a picked file report failures the same way.
 *
 * @param {string} target Upload target.
 * @param {string} msg    Human-readable message.
 */
function reportUploadError( target, msg ) {
	if ( window.listoraToast ) {
		window.listoraToast( msg, 'error' );
	} else {
		showUploaderInlineError( target, msg );
	}
}

/**
 * Wire drag-and-drop onto the featured-image upload zone.
 *
 * The zone's label has always read "Click to upload or drag & drop" and the
 * stylesheet has always carried an `.is-dragging` state — but no drop handling
 * was ever written, so the promise was copy and the style was dead code.
 * Dropping a file did nothing at all: no class change, no
 * upload, no error.
 *
 * Uploads go through `POST /listora/v1/media`, gated on the right to add a
 * listing, so members never need core `upload_files`. The resulting attachment is handed to
 * applyFeaturedAttachment() — the same function the modal's select handler
 * calls — so a dropped image and a picked image land in identical state.
 *
 * Validation deliberately duplicates nothing: the size check is the same
 * fileTooLargeReason() the picker uses, against the server's upload limit.
 */
function initFeaturedDropZone() {
	const zones = document.querySelectorAll(
		'.listora-submission__upload-trigger[data-wp-context*="featured_image"]'
	);

	zones.forEach( ( zone ) => {
		if ( zone.dataset.listoraDropReady === '1' ) {
			return;
		}
		zone.dataset.listoraDropReady = '1';

		const stop = ( event ) => {
			event.preventDefault();
			event.stopPropagation();
		};

		// dragenter AND dragover must both preventDefault or the browser
		// navigates to the dropped file instead of firing `drop`.
		[ 'dragenter', 'dragover' ].forEach( ( type ) => {
			zone.addEventListener( type, ( event ) => {
				stop( event );
				zone.classList.add( 'is-dragging' );
			} );
		} );

		zone.addEventListener( 'dragleave', ( event ) => {
			// Fires when moving over a CHILD element too, which would flicker
			// the highlight off while the pointer is still inside the zone.
			if ( event.relatedTarget && zone.contains( event.relatedTarget ) ) {
				return;
			}
			zone.classList.remove( 'is-dragging' );
		} );

		zone.addEventListener( 'drop', async ( event ) => {
			stop( event );
			zone.classList.remove( 'is-dragging' );

			const files = Array.from( event.dataTransfer?.files || [] );
			if ( ! files.length ) {
				return;
			}

			const image = files.find( ( f ) => f.type.startsWith( 'image/' ) );

			if ( ! image ) {
				reportUploadError(
					'featured_image',
					window.listoraI18n?.uploadNotAnImage ||
						'That file is not an image. Use a JPG, PNG or WebP.'
				);
				return;
			}

			const tooLarge = fileTooLargeReason( image );
			if ( tooLarge ) {
				reportUploadError( 'featured_image', tooLarge );
				return;
			}

			zone.classList.add( 'is-uploading' );

			try {
				// Same upload + same validation as the click path. This used to
				// inline its own fetch and call applyFeaturedAttachment()
				// directly, which meant the drop route quietly skipped every
				// check the modal route ran.
				const attachment = await uploadFileViaRest( image );
				applyPickedAttachments( 'featured_image', [ attachment ] );
			} catch ( err ) {
				reportUploadError(
					'featured_image',
					err?.message ||
						window.listoraI18n?.uploadFailed ||
						'Upload failed. Please try again.'
				);
			} finally {
				zone.classList.remove( 'is-uploading' );
			}
		} );
	} );
}

/**
 * Surface a validation/error message inline next to the upload trigger.
 *
 * Native alert() is a wppqa Rule 10 release blocker. This helper inserts a
 * `role="alert"` div directly after the upload trigger so screen readers
 * announce the message without dismissing the form. Falls back to a global
 * region pinned to the top of the submission form when the trigger cannot
 * be located.
 *
 * @param {string} target Upload target (e.g. `featured_image`, `gallery`).
 * @param {string} msg    Human-readable message.
 */
function showUploaderInlineError( target, msg ) {
	let trigger = null;
	if ( target ) {
		const candidates = document.querySelectorAll(
			'[data-wp-on--click="actions.openMediaUpload"]'
		);
		for ( const el of candidates ) {
			const raw = el.getAttribute( 'data-wp-context' );
			if ( raw ) {
				try {
					const parsed = JSON.parse( raw );
					if ( parsed && parsed.uploadTarget === target ) {
						trigger = el;
						break;
					}
				} catch ( _err ) {
					// Malformed JSON — keep searching.
				}
			}
		}
	}

	const anchor = trigger
		? trigger.closest( '.listora-submission__upload, .listora-form__row, fieldset' ) || trigger.parentElement
		: document.querySelector( '.listora-submission' ) || document.body;
	if ( ! anchor ) return;

	let alertEl = anchor.querySelector( ':scope > .listora-form__error[data-listora-upload-error]' );
	if ( ! alertEl ) {
		alertEl = document.createElement( 'div' );
		// field-error carries the form's error styling; form__error alone had none.
		alertEl.className = 'listora-form__error listora-submission__field-error';
		alertEl.setAttribute( 'role', 'alert' );
		alertEl.setAttribute( 'data-listora-upload-error', target || '1' );
		if ( trigger && trigger.nextSibling ) {
			anchor.insertBefore( alertEl, trigger.nextSibling );
		} else {
			anchor.appendChild( alertEl );
		}
	}
	alertEl.textContent = msg;
	alertEl.hidden = false;
}

/**
 * Validate a set of picked/uploaded attachments and attach them to a target.
 *
 * ONE implementation for both routes. The gallery cap and the preview wiring
 * must not live inside the wp.media `select` callback, or a member who never
 * sees that modal gets none of them. Both paths land here, which is the only way
 * these limits stay the same limits. File size is checked before upload, in
 * fileTooLargeReason(), so an oversized photo never becomes an orphan.
 *
 * @param {string} target Field name: 'featured_image', 'gallery', or a custom
 *                        image field such as 'meta_company_logo'.
 * @param {Array}  picked wp.media-shaped attachment objects.
 */
function applyPickedAttachments( target, picked ) {
	if ( ! Array.isArray( picked ) || ! picked.length ) {
		return;
	}

	const isGallery = target === 'gallery';

	if ( ! isGallery ) {
		applyFeaturedAttachment( target, picked[ 0 ] );
		return;
	}

	// Gallery-cap enforcement. The template renders "(up to N
	// photos)" but neither picker enforced it, so the limit is applied here,
	// before any thumb DOM exists.
	const input = document.querySelector( 'input[name="gallery"]' );
	const existing = ( input?.value || '' )
		.split( ',' )
		.map( ( v ) => v.trim() )
		.filter( Boolean );
	const maxGallery =
		( window.listoraI18n && Number( window.listoraI18n.maxGalleryImages ) ) || 20;
	const remaining = galleryRoom();

	if ( remaining === 0 ) {
		const msg = tn( 'galleryLimitReached', 'You can upload a maximum of %d gallery image.', 'You can upload a maximum of %d gallery images.', maxGallery, maxGallery );
		if ( window.listoraToast ) {
			window.listoraToast( msg, 'error' );
		} else {
			showUploaderInlineError( target, msg );
		}
		return;
	}

	if ( picked.length > remaining ) {
		const msg = tn( 'galleryLimitWouldExceed', 'You can add %1$d more image. You selected %2$d.', 'You can add %1$d more images. You selected %2$d.', remaining, remaining, picked.length );
		if ( window.listoraToast ) {
			window.listoraToast( msg, 'error' );
		} else {
			showUploaderInlineError( target, msg );
		}
		return;
	}

	const ids = [];
	picked.forEach( ( a ) => {
		ids.push( a.id );
		addGalleryThumb( a );
	} );
	if ( input ) {
		input.value = [ ...existing, ...ids ].join( ',' );
	}
}

/**
 * Upload one File through the REST API and return a wp.media-shaped attachment.
 *
 * POST /listora/v1/media, the same route the featured-image drop zone already used —
 * NOT wp-admin/async-upload.php, which is an admin entry point that plugins
 * routinely lock. Shaped to match `attachment.toJSON()` so a REST upload and a
 * library pick are interchangeable to everything downstream.
 */
async function uploadFileViaRest( file ) {
	const body = new FormData();
	body.append( 'file', file, file.name );

	// 60s, not the 10s default: a real file on whatever connection the member
	// has. Same budget the drop zone and the visual importer already use.
	const a = await abortableApiFetch(
		{ path: '/listora/v1/media', method: 'POST', body },
		60000
	);

	return {
		id: a.id,
		url: a.source_url,
		filename: a.slug || file.name,
		filesizeInBytes: file.size,
		sizes: {
			medium: {
				url: a.media_details?.sizes?.medium?.source_url || a.source_url,
			},
			thumbnail: {
				url:
					a.media_details?.sizes?.thumbnail?.source_url ||
					a.media_details?.sizes?.medium?.source_url ||
					a.source_url,
			},
		},
	};
}

/**
 * Why a file is refused before upload, or '' when it fits.
 *
 * The limit is the server's (wp_max_upload_size()), passed in as bytes; there
 * is no Listora cap on top of it any more. WordPress scales
 * large photos down itself once they are uploaded.
 *
 * @param {File} file Picked file.
 * @return {string} Message naming the file, or ''.
 */
function fileTooLargeReason( file ) {
	const max = Number( window.listoraI18n?.maxUploadBytes ) || 0;
	if ( ! max || file.size <= max ) {
		return '';
	}
	return (
		window.listoraI18n?.fileTooLarge || '%1$s is larger than the %2$s this site accepts.'
	)
		.replace( '%1$s', file.name )
		.replace( '%2$s', window.listoraI18n?.maxUploadLabel || '' );
}

/**
 * How many more photos the gallery takes before it reaches its cap.
 *
 * @return {number} Remaining slots.
 */
function galleryRoom() {
	const input = document.querySelector( 'input[name="gallery"]' );
	const existing = ( input?.value || '' ).split( ',' ).filter( ( v ) => v.trim() );
	const max = ( window.listoraI18n && Number( window.listoraI18n.maxGalleryImages ) ) || 20;
	return Math.max( 0, max - existing.length );
}

/**
 * Add a live "Uploading 1 of 3" line under an upload trigger.
 *
 * @param {Element|null} zone Upload trigger.
 * @return {Element|null} The status element, removed by the caller when done.
 */
function showUploadStatus( zone ) {
	if ( ! zone ) {
		return null;
	}
	const status = document.createElement( 'p' );
	status.className = 'listora-submission__upload-status';
	status.setAttribute( 'role', 'status' );
	zone.insertAdjacentElement( 'afterend', status );
	return status;
}

/**
 * Hide an earlier inline upload error for a target before a new pick.
 *
 * @param {string} target Upload target.
 */
function clearUploaderInlineError( target ) {
	document
		.querySelectorAll( `[data-listora-upload-error="${ target }"]` )
		.forEach( ( el ) => {
			el.hidden = true;
		} );
}

/**
 * Native file picker + REST upload, for members who cannot reach wp-admin.
 *
 * Opens the OS file dialog rather than the wp.media modal. Those members lose
 * nothing they could actually use: the modal's Library tab reads through
 * admin-ajax.php (which WooCommerce exempts, so it loads) but its Upload tab
 * posts to async-upload.php (which it does not, so it 302s). A modal whose only
 * working half is "browse things you were never able to upload" is worse than
 * a file dialog that works.
 */
function openRestUploader( target ) {
	const input = document.createElement( 'input' );
	input.type = 'file';
	input.accept = 'image/*';
	input.multiple = target === 'gallery';
	input.style.display = 'none';
	document.body.appendChild( input );

	input.addEventListener( 'change', async () => {
		const files = Array.from( input.files || [] );
		input.remove();
		if ( ! files.length ) {
			return;
		}

		const zone = document.querySelector( `[data-wp-context*="${ target }"]` );
		clearUploaderInlineError( target );

		// Only the server's own limit applies (owner decision): files over it are refused before they upload, files
		// past the gallery cap are not uploaded at all, and one failure no
		// longer throws away the rest of the pick.
		const refused = [];
		let queue = files.filter( ( file ) => {
			const reason = fileTooLargeReason( file );
			if ( reason ) {
				refused.push( reason );
			}
			return ! reason;
		} );
		if ( target === 'gallery' ) {
			const room = galleryRoom();
			if ( queue.length > room ) {
				refused.push(
					tn( 'galleryLimitWouldExceed', 'You can add %1$d more image. You selected %2$d.', 'You can add %1$d more images. You selected %2$d.', room, room, queue.length )
				);
				queue = queue.slice( 0, room );
			}
		}

		zone?.classList.add( 'is-uploading' );
		const status = showUploadStatus( zone );

		// Sequential, not Promise.all: a member picking eight gallery photos
		// on a phone connection should not open eight concurrent uploads.
		const uploaded = [];
		for ( const [ index, file ] of queue.entries() ) {
			if ( status ) {
				status.textContent = (
					window.listoraI18n?.uploadingProgress || 'Uploading photo %1$d of %2$d…'
				)
					.replace( '%1$d', String( index + 1 ) )
					.replace( '%2$d', String( queue.length ) );
			}
			try {
				uploaded.push( await uploadFileViaRest( file ) );
			} catch ( err ) {
				refused.push(
					`${ file.name }: ${
						err?.message ||
						window.listoraI18n?.uploadFailed ||
						'Upload failed. Please try again.'
					}`
				);
			}
		}

		status?.remove();
		zone?.classList.remove( 'is-uploading' );
		if ( uploaded.length ) {
			applyPickedAttachments( target, uploaded );
		}
		if ( refused.length ) {
			// Inline and persistent, not a toast: a member scrolling the form must
			// still be able to see which photos did not make it.
			showUploaderInlineError( target, refused.join( ' ' ) );
		}
	} );

	input.click();
}

/**
 * Shared media-upload handler — the ONE upload route for this form.
 *
 * Every upload surface on the wizard comes through here: the featured-image
 * zone, "Add Photos" for the gallery, and any custom image field a listing type
 * defines. All of them upload with POST /listora/v1/media.
 *
 * Do not open the wp.media modal: the form would depend on
 * wp-admin/async-upload.php. Plugins that lock wp-admin for ordinary members —
 * WooCommerce redirects every /wp-admin/*.php request to /my-account/ for a user
 * without `edit_posts`, and exempts only admin-post.php and admin-ajax.php —
 * break that route entirely. Featured Image has a drag-and-drop
 * fallback on the REST path; Gallery and custom image fields are buttons with no
 * drop zone, so for a subscriber they would have NO working path at all.
 *
 * One route for everyone rather than a capability branch: the native file dialog
 * multi-selects, which is what the modal was being used for, and a single path
 * cannot drift the way two did. The gallery cap sits in applyPickedAttachments(),
 * so it applies however the file arrived.
 */
function openMediaForTarget( target ) {
	if ( ! target ) return;
	openRestUploader( target );
}

initBusinessHoursBuilder();

/**
 * Delegated click fallback for media upload triggers.
 *
 * The Interactivity API does not always bind `data-wp-on--click` handlers
 * inside subtrees that start with the `hidden` attribute (type-specific
 * field blocks, the media step, etc.). Once the user navigates to those
 * sections, clicks reach the document but find no IAPI listener and the
 * upload never opens. This delegated listener guarantees the upload
 * works regardless of hydration state. When the IAPI handler does fire,
 * it marks the event so this listener no-ops to avoid opening twice.
 */
document.addEventListener( 'click', ( event ) => {
	const trigger = event.target && event.target.closest
		? event.target.closest( '[data-wp-on--click="actions.openMediaUpload"]' )
		: null;
	if ( ! trigger ) return;
	if ( event.__listoraMediaHandled ) return;
	event.__listoraMediaHandled = true;

	let target = '';
	const raw = trigger.getAttribute( 'data-wp-context' );
	if ( raw ) {
		try {
			const parsed = JSON.parse( raw );
			if ( parsed && parsed.uploadTarget ) {
				target = parsed.uploadTarget;
			}
		} catch ( _err ) {
			// Malformed JSON — silently fall through.
		}
	}
	if ( target ) {
		openMediaForTarget( target );
	}
} );

/**
 * The "resume your draft" offer belongs to the start of the wizard. Once the visitor
 * moves on, or has submitted, it is noise and could send them back to a stale draft.
 *
 * @param {HTMLElement} form Submission form.
 */
function dismissDraftNotice( form ) {
	form.closest( '.listora-submission' )?.querySelector( '.listora-submission__draft-resume' )?.remove();
}

/**
 * Reveal a wizard step by index, syncing stepper chrome with it.
 *
 * Extracted so `handleSubmission` can jump the user back to a step that
 * failed validation. Marking the field invalid is useless on a step the
 * wizard is not showing — the form would simply appear to do nothing.
 *
 * @param {HTMLElement} form      The `.listora-submission` root.
 * @param {number}      targetIdx Index of the step to reveal.
 */
function showStepAt( form, targetIdx ) {
	const steps = form.querySelectorAll( '.listora-submission__step' );
	const indicators = form.querySelectorAll(
		'.listora-submission__step-indicator'
	);
	const lines = form.querySelectorAll( '.listora-submission__step-line' );

	if ( ! steps[ targetIdx ] ) return;

	if ( targetIdx > 0 ) dismissDraftNotice( form );

	steps.forEach( ( step, i ) => {
		step.hidden = i !== targetIdx;
	} );

	indicators.forEach( ( indicator, i ) => {
		indicator.classList.toggle( 'is-current', i === targetIdx );
		indicator.classList.toggle( 'is-completed', i < targetIdx );
		if ( i === targetIdx ) {
			indicator.setAttribute( 'aria-current', 'step' );
		} else {
			indicator.removeAttribute( 'aria-current' );
		}
	} );

	lines.forEach( ( line, i ) => {
		line.classList.toggle( 'is-completed', i < targetIdx );
	} );

	const progressbar = form.querySelector( '.listora-submission__progress' );
	if ( progressbar ) {
		progressbar.setAttribute( 'aria-valuenow', String( targetIdx + 1 ) );
	}

	updateNavButtons( form, targetIdx, steps.length );
	form.scrollIntoView( { behavior: 'smooth', block: 'start' } );
}

/**
 * Validate required fields in the current step.
 *
 * Skips fields hidden by conditional rules (the renderer keeps `required`
 * on every field, so the DOM-level attribute alone is not authoritative)
 * and inactive type-specific blocks. Radios are checked via :checked
 * group lookup since `field.value` is the radio's value attribute, not
 * its checked state.
 */
function validateStep( step ) {
	if ( ! step ) return true;

	const radioGroupsSeen = new Set();
	let valid = true;

	const isFieldActive = ( field ) => {
		if ( field.disabled ) return false;
		if ( field.closest( '.listora-submission__field--conditional-hidden' ) ) {
			return false;
		}
		// Inactive dynamic-type blocks carry the `hidden` attribute.
		const typeBlock = field.closest( '.listora-submission__type-fields' );
		if ( typeBlock && typeBlock.hasAttribute( 'hidden' ) ) {
			return false;
		}
		// Generic `display: none` from custom JS or CSS rules. `offsetParent`
		// is null for genuinely hidden fields BUT ALSO for
		// `position: fixed` / `position: sticky` fields and inside elements
		// the browser still paints — so don't treat a null offsetParent as
		// hidden on its own. Confirm with both the computed display AND
		// getClientRects(): an element the browser lays out always reports at
		// least one client rect, so a field visible via either signal stays
		// active and isn't wrongly skipped.
		if ( field.offsetParent === null ) {
			const hiddenByDisplay = getComputedStyle( field ).display === 'none';
			const hasNoBox = field.getClientRects().length === 0;
			if ( hiddenByDisplay && hasNoBox ) {
				return false;
			}
		}
		return true;
	};

	const markInvalid = ( field ) => {
		valid = false;

		// Radios are visually 16px dots in the theme — applying .is-invalid
		// to the input itself produces no visible change. Mark the visible
		// type-card wrapper instead, and reveal a sibling error message
		// beneath the grid so the user has a clear cue.
		if ( field.type === 'radio' ) {
			const card = field.closest( '.listora-submission__type-card' );
			if ( card ) {
				card.classList.add( 'is-invalid' );
			}
			const grid = field.closest( '.listora-submission__type-grid' );
			if ( grid ) {
				let msg = grid.parentElement
					? grid.parentElement.querySelector( '.listora-submission__field-error' )
					: null;
				if ( ! msg ) {
					msg = document.createElement( 'p' );
					msg.className = 'listora-submission__field-error';
					msg.setAttribute( 'role', 'alert' );
					grid.parentElement?.insertBefore( msg, grid.nextSibling );
				}
				msg.textContent =
					( window.listoraI18n && window.listoraI18n.selectTypeError ) ||
					'Please select a listing type to continue.';
				msg.hidden = false;
			}

			/*
			 * Any other radio group (the Pro plan step, a custom radio field):
			 * flag the group container and show a message under it. Without
			 * this the group was marked invalid with nothing on screen, so
			 * "Update Listing" on a draft with no plan picked did nothing at
			 * all. The container may carry its own copy in
			 * `data-listora-required-message`.
			 */
			const group = card ? null : field.closest( '[role="radiogroup"], .listora-submission__field' );
			if ( group ) {
				group.classList.add( 'is-invalid' );
				let msg = group.parentElement
					? group.parentElement.querySelector( '.listora-submission__field-error[data-for="' + CSS.escape( field.name ) + '"]' )
					: null;
				if ( ! msg ) {
					msg = document.createElement( 'p' );
					msg.className = 'listora-submission__field-error';
					msg.dataset.for = field.name;
					msg.setAttribute( 'role', 'alert' );
					group.parentElement?.insertBefore( msg, group.nextSibling );
				}
				msg.textContent =
					group.dataset.listoraRequiredMessage ||
					( window.listoraI18n && window.listoraI18n.selectOptionError ) ||
					'Please choose an option to continue.';
				msg.hidden = false;
			}

			const groupName = field.name;
			const onChange = () => {
				document
					.querySelectorAll(
						`input[type="radio"][name="${ CSS.escape( groupName ) }"]`
					)
					.forEach( ( r ) => {
						const c = r.closest( '.listora-submission__type-card' );
						if ( c ) c.classList.remove( 'is-invalid' );
					} );
				const grid2 = field.closest( '.listora-submission__type-grid' );
				const msg2 = grid2 && grid2.parentElement
					? grid2.parentElement.querySelector( '.listora-submission__field-error' )
					: null;
				if ( msg2 ) msg2.hidden = true;
				if ( group ) {
					group.classList.remove( 'is-invalid' );
					const msg3 = group.parentElement
						? group.parentElement.querySelector( '.listora-submission__field-error[data-for="' + CSS.escape( groupName ) + '"]' )
						: null;
					if ( msg3 ) msg3.hidden = true;
				}
			};
			document
				.querySelectorAll( `input[type="radio"][name="${ CSS.escape( groupName ) }"]` )
				.forEach( ( r ) => r.addEventListener( 'change', onChange, { once: true } ) );
			return;
		}

		field.classList.add( 'is-invalid' );
		field.setAttribute( 'aria-invalid', 'true' );

		// Say why, not just a red border.
		let note = null;
		if ( field.id ) {
			note = document.getElementById( field.id + '-required' );
			if ( ! note ) {
				note = document.createElement( 'p' );
				note.id = field.id + '-required';
				note.className = 'listora-submission__field-error';
				note.setAttribute( 'role', 'alert' );
				field.insertAdjacentElement( 'afterend', note );
				field.setAttribute( 'aria-describedby', ( ( field.getAttribute( 'aria-describedby' ) || '' ) + ' ' + note.id ).trim() );
			}
			note.textContent = ( window.listoraI18n && window.listoraI18n.requiredFieldError ) || 'This field is required.';
			note.hidden = false;
		}

		const cleanup = () => {
			field.classList.remove( 'is-invalid' );
			field.removeAttribute( 'aria-invalid' );
			if ( note ) note.hidden = true;
		};
		field.addEventListener( 'input', cleanup, { once: true } );
		field.addEventListener( 'change', cleanup, { once: true } );
	};

	step.querySelectorAll( '[required]' ).forEach( ( field ) => {
		if ( ! isFieldActive( field ) ) return;

		if ( field.type === 'radio' ) {
			if ( radioGroupsSeen.has( field.name ) ) return;
			radioGroupsSeen.add( field.name );
			const checked = step.querySelector(
				'input[type="radio"][name="' + CSS.escape( field.name ) + '"]:checked'
			);
			if ( ! checked ) {
				markInvalid( field );
			}
			return;
		}

		if ( field.type === 'checkbox' ) {
			if ( ! field.checked ) markInvalid( field );
			return;
		}

		if ( ! field.value.trim() ) markInvalid( field );
	} );

	/*
	 * A required radio group whose options are ALL disabled (a Pro plan step
	 * for a member who cannot afford any plan) has no `[required]` radio for
	 * the loop above to find, so the step used to pass. The group opts in with
	 * `data-listora-required-group`; a group hidden by a type filter is skipped.
	 * With nothing selectable, the group's unselectable message replaces the
	 * generic one so the member is told what to do next.
	 */
	step.querySelectorAll( '[data-listora-required-group]' ).forEach( ( group ) => {
		if ( group.hidden || group.getClientRects().length === 0 ) return;
		if ( group.querySelector( 'input[type="radio"]:checked' ) ) return;
		const first = group.querySelector( 'input[type="radio"]' );
		if ( ! first ) return;
		if ( ! group.querySelector( 'input[type="radio"]:not(:disabled)' ) && group.dataset.listoraUnselectableMessage ) {
			group.dataset.listoraRequiredMessage = group.dataset.listoraUnselectableMessage;
		}
		markInvalid( first );
	} );

	// Custom-required: hidden inputs that represent a media-upload field
	// (`featured_image`, etc.) cannot use the `required` attribute because
	// they are intentionally `type="hidden"` and isFieldActive() rightly
	// skips DOM-hidden fields. They opt in to validation via
	// `data-listora-required="<context>"`, and the error message is shown
	// in a sibling `.listora-submission__field-error--<context>` element.
	step.querySelectorAll( '[data-listora-required]' ).forEach( ( field ) => {
		// `data-listora-required` mirrors the field's form name (e.g. `featured_image`)
		// so it stays meaningful in the HTML. The BEM error class uses kebab-case
		// (e.g. `…field-error--featured-image`), so map underscores to hyphens
		// when building the selector.
		const ctx      = field.dataset.listoraRequired || 'field';
		const ctxClass = ctx.replace( /_/g, '-' );
		const filled   = field.type === 'checkbox' ? field.checked : !! ( field.value || '' ).trim();
		if ( filled ) return;

		valid = false;
		const errorEl = step.querySelector(
			'.listora-submission__field-error--' + ctxClass
		);
		if ( errorEl ) {
			errorEl.hidden = false;
			// Field-aware prompt first ("Add a featured photo to continue."),
			// generic required copy only as the last resort.
			const ctxMessages =
				( window.listoraI18n && window.listoraI18n.requiredFieldMessages ) || {};
			errorEl.textContent =
				ctxMessages[ ctx ] ||
				( window.listoraI18n && window.listoraI18n.requiredFieldError ) ||
				'This field is required.';
		}
		const wrapper = field.closest( '.listora-submission__field' );
		if ( wrapper ) {
			wrapper.classList.add( 'is-invalid' );
			const cleanup = () => {
				wrapper.classList.remove( 'is-invalid' );
				if ( errorEl ) errorEl.hidden = true;
			};
			field.addEventListener( 'change', cleanup, { once: true } );
		}
	} );

	if ( ! valid ) {
		const firstInvalid = step.querySelector( '.is-invalid' );
		if ( firstInvalid ) {
			// Hidden inputs can't focus — focus their visible upload trigger instead.
			const focusTarget = firstInvalid.matches( 'input, select, textarea' )
				? firstInvalid
				: firstInvalid.querySelector( 'input[type="radio"]:not([disabled]), [data-wp-on--click], button, [tabindex]' ) || firstInvalid;
			if ( focusTarget && typeof focusTarget.focus === 'function' ) {
				focusTarget.focus();
			}
		}
	}

	return valid;
}

/**
 * Show/hide navigation buttons based on current step.
 *
 * Uses a CSS class (`.is-hidden`) instead of the HTML `hidden` attribute
 * because WooCommerce/theme front-end stylesheets ship a high-specificity
 * `button[type="submit"] { display: inline-block }` rule that overrides
 * the default `[hidden]` behaviour on the Submit button.
 */
function updateNavButtons( form, idx, total ) {
	const backBtn = form.querySelector( '.listora-submission__back' );
	const nextBtn = form.querySelector( '.listora-submission__next' );
	const submitBtn = form.querySelector( '.listora-submission__submit-btn' );
	const draftBtn = form.querySelector( '.listora-submission__save-draft' );

	const setHidden = ( el, hidden ) => {
		if ( ! el ) return;
		el.classList.toggle( 'is-hidden', hidden );
		// Keep the attribute in sync for accessibility tools that ignore
		// the class but honour the attribute.
		if ( hidden ) {
			el.setAttribute( 'hidden', 'hidden' );
		} else {
			el.removeAttribute( 'hidden' );
		}
	};

	// Single-form layout renders every step stacked and visible at once, so
	// the wizard's Back/Continue step navigation is meaningless. Hide both and
	// reveal Submit directly — otherwise Submit (shipped `hidden` in markup and
	// normally revealed only by stepping onto the last step) never appears and
	// the user has no way to submit. `handleSubmission` validates every step
	// for this layout. Centralised here so the load-time init and the
	// duplicate-review cancel path both produce the correct state.
	if ( form.classList.contains( 'listora-submission--single-form' ) ) {
		setHidden( backBtn, true );
		setHidden( nextBtn, true );
		setHidden( submitBtn, false );
		setHidden( draftBtn, false );
		return;
	}

	// Nothing to save on the Type step: it only picks a type, and a draft
	// needs a title.
	const step = form.querySelectorAll( '.listora-submission__step' )[ idx ];
	const onTypeStep = step?.dataset.step === 'type';

	setHidden( backBtn, idx === 0 );
	setHidden( nextBtn, idx === total - 1 );
	setHidden( submitBtn, idx !== total - 1 );
	setHidden( draftBtn, idx === total - 1 || onTypeStep );
}

/**
 * "credit" or "credits" in the site language, for the banner's trailing noun.
 *
 * @param {number} count Credits.
 * @return {string} The noun.
 */
function pluralizeCredits( count ) {
	return tn( 'creditNoun', 'credit', 'credits', count );
}

/**
 * Format credits the way wb_listora_format_credits() does: "10" when whole,
 * "12.5" when not, never "10.00". Credits are money-backed
 * and can be fractional, so this must not round to an integer.
 */
function formatCreditNumber( n ) {
	const value = Math.round( parseFloat( n ) * 100 ) / 100;
	if ( isNaN( value ) ) {
		return String( n );
	}
	try {
		return new Intl.NumberFormat( undefined, { maximumFractionDigits: 2 } ).format( value );
	} catch ( e ) {
		return String( value );
	}
}

/**
 * Refresh the credit-cost banner on the preview step.
 *
 * Reads cost from the selected plan radio (if present), otherwise falls back
 * to the default cost stored on the banner element. Balance is always the
 * server-rendered value on the banner — it does not change client-side.
 */
function updateCreditBanner( form ) {
	const banner = form.querySelector( '[data-listora-credit-banner]' );
	if ( ! banner ) return;

	// parseFloat, not parseInt: a balance of 12.5 credits is not 12.
	const defaultCost = parseFloat( banner.dataset.defaultCost || '0' ) || 0;
	const balance = parseFloat( banner.dataset.balance || '0' ) || 0;
	const purchaseUrl = banner.dataset.purchaseUrl || '';

	// If a plan is selected, its cost wins over the default.
	const selectedPlan = form.querySelector( 'input[name="plan_id"]:checked' );
	let cost = defaultCost;

	if ( selectedPlan ) {
		// Support both `data-credits` (preferred) and legacy `data-credit-cost`.
		// A coupon applied on the plan step (Pro) leaves its price here; the
		// member is charged that, so the banner must say that.
		const planCost = parseFloat(
			selectedPlan.dataset.discountedCredits ||
				selectedPlan.dataset.credits ||
				selectedPlan.dataset.creditCost ||
				''
		);
		if ( ! Number.isNaN( planCost ) ) {
			cost = planCost;
		}
	}

	// No cost and no default → hide the banner entirely. Submission is free.
	if ( cost <= 0 ) {
		banner.hidden = true;
		return;
	}
	banner.hidden = false;

	const insufficient = balance < cost;
	banner.classList.toggle( 'listora-submission__credit-banner--insufficient', insufficient );

	const costEl = banner.querySelector( '[data-listora-credit-cost]' );
	if ( costEl ) {
		costEl.textContent = formatCreditNumber( cost );
		const parent = costEl.parentElement;
		if ( parent ) {
			// Replace the trailing noun (everything after the cost span).
			const trailing = ' ' + pluralizeCredits( cost );
			// Walk text nodes after the span and replace them in one shot.
			let node = costEl.nextSibling;
			while ( node ) {
				const next = node.nextSibling;
				if ( node.nodeType === 3 /* TEXT_NODE */ ) {
					parent.removeChild( node );
				}
				node = next;
			}
			parent.appendChild( document.createTextNode( trailing ) );
		}
	}

	const remaining = Math.max( 0, balance - cost );
	const remainingLine = banner.querySelector( '[data-listora-credit-remaining-line]' );
	const remainingEl = banner.querySelector( '[data-listora-credit-remaining]' );
	if ( remainingEl ) {
		remainingEl.textContent = formatCreditNumber( remaining );
		const parent = remainingEl.parentElement;
		if ( parent ) {
			let node = remainingEl.nextSibling;
			while ( node ) {
				const next = node.nextSibling;
				if ( node.nodeType === 3 ) parent.removeChild( node );
				node = next;
			}
			parent.appendChild( document.createTextNode( ' ' + pluralizeCredits( remaining ) ) );
		}
	}
	if ( remainingLine ) {
		remainingLine.hidden = insufficient;
	}

	const buyBtn = banner.querySelector( '[data-listora-credit-buy]' );
	if ( buyBtn ) {
		if ( purchaseUrl ) {
			buyBtn.hidden = ! insufficient;
		} else {
			buyBtn.hidden = true;
		}
	}
}

/**
 * Put the chosen type's fields into the document.
 *
 * step-details.php ships every type's field groups inside an inert
 * <template>; this clones the chosen one into the single mount, so ids are
 * unique, labels resolve to the right control, and the details step is one
 * type long instead of nine. Switching type discards what was typed into the
 * previous type's fields: different types, different fields.
 *
 * A theme override that still pre-renders every type as sibling blocks gets
 * the old show/hide behaviour.
 *
 * @param {HTMLElement} container The `.listora-submission` root.
 * @param {string}      slug      Listing type slug.
 */
function mountTypeFields( container, slug ) {
	const wrap = container.querySelector( '.listora-submission__type-fields-wrap' );
	if ( ! wrap || ! slug ) return;

	const placeholder = wrap.querySelector( '[data-listora-type-placeholder]' );
	const mount = wrap.querySelector( '[data-listora-type-mount]' );
	let template = null;
	try {
		template = wrap.querySelector( `.listora-submission__type-template[data-type-slug="${ CSS.escape( slug ) }"]` );
	} catch ( _err ) {
		template = null;
	}

	if ( ! mount || ! template ) {
		if ( placeholder ) placeholder.hidden = true;
		wrap.querySelectorAll( '.listora-submission__type-fields' ).forEach( ( block ) => {
			const isActive = block.dataset.typeSlug === slug;
			block.hidden = ! isActive;
			block.classList.toggle( 'is-active', isActive );
			block.querySelectorAll( 'input, select, textarea' ).forEach( ( input ) => {
				input.disabled = ! isActive;
			} );
		} );
		return;
	}

	if ( placeholder ) placeholder.hidden = true;

	if ( mount.dataset.typeSlug !== slug ) {
		mount.replaceChildren( template.content.cloneNode( true ) );
		mount.dataset.typeSlug = slug;
		initBusinessHoursPickers( mount );
		evaluateConditionals( container.querySelector( '.listora-submission__form' ) || container );
		// The details step initialises its map pickers when it is shown; when
		// it already is (single-form layout) do it now.
		const step = mount.closest( '.listora-submission__step' );
		if ( step && step.offsetParent !== null ) {
			initMapPickers( step );
		}
	}

	mount.hidden = false;
	mount.classList.add( 'is-active' );
}

/**
 * A type pre-checked on load (the owner's default type, or a resumed draft)
 * never reached selectSubmissionType, which only runs on change: its fields
 * stayed hidden and its categories never loaded. Mount it, then replay the
 * change so the category fetch and feature allowlist run too.
 */
function initTypeMount() {
	document.querySelectorAll( '.listora-submission' ).forEach( ( form ) => {
		const checked = form.querySelector( 'input[name="listing_type"]:checked' );
		if ( ! checked ) return;
		mountTypeFields( form, checked.value );
		setTimeout( () => checked.dispatchEvent( new Event( 'change', { bubbles: true } ) ), 100 );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initTypeMount );
} else {
	initTypeMount();
}

/**
 * Tags as chips.
 *
 * The posted control stays the comma-separated `tags` text input; the chips
 * are a view of it. Enter or a comma adds what was typed, Backspace on an
 * empty box removes the last chip, and the input's value is kept as the
 * comma list at every step so the server sees what it always saw.
 */
function initTagChips() {
	document.querySelectorAll( '[data-listora-tags]' ).forEach( ( box ) => {
		if ( box.dataset.listoraTagsReady === '1' ) return;
		box.dataset.listoraTagsReady = '1';

		const input = box.querySelector( '.listora-tags-input__field' );
		const chips = box.querySelector( '[data-listora-tags-chips]' );
		if ( ! input || ! chips || ! input.name ) return;

		const i18n = ( typeof window !== 'undefined' && window.listoraI18n ) || {};

		// The posted value moves to a hidden input; the text box becomes the
		// place to type the next tag. Without JS the text box still posts.
		const hidden = document.createElement( 'input' );
		hidden.type = 'hidden';
		hidden.name = input.name;
		input.removeAttribute( 'name' );
		box.appendChild( hidden );

		const tags = input.value.split( ',' ).map( ( s ) => s.trim() ).filter( Boolean );
		input.value = '';

		const sync = () => {
			const typed = input.value.trim();
			hidden.value = tags.concat( typed ? [ typed ] : [] ).join( ', ' );
		};

		const render = () => {
			chips.textContent = '';
			tags.forEach( ( tag, index ) => {
				const chip = document.createElement( 'span' );
				chip.className = 'listora-tags-input__chip';
				const text = document.createElement( 'span' );
				text.textContent = tag;
				chip.appendChild( text );
				const remove = document.createElement( 'button' );
				remove.type = 'button';
				remove.className = 'listora-tags-input__remove';
				remove.setAttribute( 'aria-label', ( i18n.removeTag || 'Remove tag %s' ).replace( '%s', tag ) );
				remove.textContent = '\u00d7';
				remove.addEventListener( 'click', () => {
					tags.splice( index, 1 );
					render();
					sync();
					input.focus();
				} );
				chip.appendChild( remove );
				chips.appendChild( chip );
			} );
		};

		const commit = () => {
			input.value.split( ',' ).map( ( s ) => s.trim() ).filter( Boolean ).forEach( ( tag ) => {
				if ( ! tags.some( ( t ) => t.toLowerCase() === tag.toLowerCase() ) ) {
					tags.push( tag );
				}
			} );
			input.value = '';
			render();
			sync();
		};

		render();
		sync();

		input.addEventListener( 'input', () => {
			if ( input.value.includes( ',' ) ) {
				commit();
			} else {
				sync();
			}
		} );
		input.addEventListener( 'keydown', ( event ) => {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				commit();
			} else if ( 'Backspace' === event.key && '' === input.value && tags.length ) {
				tags.pop();
				render();
				sync();
			}
		} );
		input.addEventListener( 'blur', commit );
		box.addEventListener( 'click', ( event ) => {
			if ( event.target === box || event.target === chips ) input.focus();
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initTagChips );
} else {
	initTagChips();
}

/**
 * Parent first, then a child of it, over the one `category` select.
 *
 * A long tree in one select was hard to scan and members filed listings under a
 * parent. The `category` select stays the field the server, the conditional
 * fields and edit mode read: a "Category" select of top-level terms is added in
 * front of it, and it is narrowed to the chosen parent and its children, with
 * the parent itself pre-selected. A flat list is left as it is.
 *
 * When the owner requires a subcategory, a category with children is a heading that cannot be
 * chosen: it stays in the list because selectedCategoryIds() finds the parents there.
 *
 * @param {HTMLSelectElement|null} select The form's `category` select.
 */
function setUpCategoryPicker( select ) {
	const field = select?.closest( '.listora-submission__field' );
	if ( ! field ) {
		return;
	}
	const label = field.querySelector( 'label[for]' );
	let parentSelect = field.querySelector( '.listora-submission__category-parent' );
	const placeholder = select.options[ 0 ];
	select.dataset.placeholder ??= placeholder.textContent;
	placeholder.textContent = select.dataset.placeholder;

	// The full list, parents before children with depth, as the server or REST sent it.
	const all = Array.from( select.options )
		.slice( 1 )
		.map( ( o ) => ( { value: o.value, name: o.textContent.trim(), depth: Number( o.dataset.depth ) || 0 } ) );
	const groups = [];
	all.forEach( ( cat ) => {
		if ( 0 === cat.depth || ! groups.length ) {
			groups.push( { parent: cat, items: [ cat ] } );
		} else {
			groups[ groups.length - 1 ].items.push( cat );
		}
	} );

	if ( ! all.some( ( cat ) => cat.depth > 0 ) ) {
		if ( parentSelect ) {
			parentSelect.remove();
			select.hidden = false;
			select.removeAttribute( 'aria-label' );
			if ( label ) {
				label.htmlFor = select.id;
			}
		}
		return;
	}

	const required = select.required;
	const chosen = select.value;
	const mustNarrow = Boolean( window.listoraI18n?.requireSubcategory );

	if ( ! parentSelect ) {
		parentSelect = document.createElement( 'select' );
		parentSelect.className = 'listora-input listora-select listora-submission__category-parent';
		parentSelect.id = select.id + '-parent';
		select.before( parentSelect );
		parentSelect.addEventListener( 'change', () => {
			fill( groups.find( ( g ) => g.parent.value === parentSelect.value ) );
			select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
	}
	if ( label ) {
		label.htmlFor = parentSelect.id;
	}
	select.setAttribute( 'aria-label', t( 'jsSubcategory', 'Subcategory' ) );
	parentSelect.required = required;
	// The parent select is what the member fills; the narrowed one always holds a value once it shows.
	select.required = false;

	parentSelect.replaceChildren( new Option( select.dataset.placeholder, '' ) );
	groups.forEach( ( g ) => parentSelect.append( new Option( g.parent.name, g.parent.value ) ) );

	function fill( group ) {
		select.replaceChildren( placeholder );
		select.required = false;
		if ( ! group ) {
			select.value = '';
			select.hidden = true;
			return;
		}
		const asks = mustNarrow && group.items.length > 1;
		placeholder.textContent = asks ? t( 'jsSelectSubcategory', 'Select a subcategory' ) : select.dataset.placeholder;
		group.items.forEach( ( cat, i ) => {
			const text = 0 === cat.depth && ! asks ? tf( 'jsCategoryAllOf', 'All of %s', cat.name ) : '\u00a0\u00a0'.repeat( Math.max( 0, cat.depth - 1 ) ) + cat.name;
			const option = new Option( text, cat.value );
			option.dataset.depth = String( cat.depth );
			option.dataset.name = cat.name;
			option.disabled = asks && group.items[ i + 1 ]?.depth > cat.depth;
			select.append( option );
		} );
		select.value = asks ? '' : group.parent.value;
		select.required = asks && required;
		select.hidden = 1 === group.items.length;
	}

	const current = groups.find( ( g ) => g.items.some( ( cat ) => cat.value === chosen ) );
	parentSelect.value = current ? current.parent.value : '';
	fill( current );
	if ( current && ! Array.from( select.options ).find( ( o ) => o.value === chosen )?.disabled ) {
		select.value = chosen;
	}
}

function initCategoryPickers() {
	document.querySelectorAll( '.listora-submission__form [name="category"]' ).forEach( setUpCategoryPicker );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initCategoryPickers );
} else {
	initCategoryPickers();
}

/**
 * "Copy Monday to all days / weekdays" for the hours builder.
 * The first card is Monday; each target gets Monday's
 * range rows cloned (names re-keyed to its own day), its toggles copied,
 * and its pickers re-attached.
 */
document.addEventListener( 'click', ( event ) => {
	const btn = event.target.closest && event.target.closest( '[data-listora-hours-copy]' );
	if ( ! btn ) return;
	const builder = btn.closest( '.listora-submission__hours-builder' );
	if ( ! builder ) return;
	event.preventDefault();

	const cards = Array.from( builder.querySelectorAll( '.listora-submission__hours-card' ) );
	const source = cards[ 0 ];
	if ( ! source ) return;
	const limit = 'weekdays' === btn.dataset.listoraHoursCopy ? 5 : cards.length;
	const patterns = {
		open: builder.dataset.tplOpen || '%1$s opening time %2$d',
		close: builder.dataset.tplClose || '%1$s closing time %2$d',
		remove: builder.dataset.tplRemove || 'Remove %1$s time %2$d',
	};
	const sourceRows = Array.from( source.querySelectorAll( '.listora-submission__hours-times' ) );
	const src24 = source.querySelector( '.listora-submission__hours-24h' );
	const srcClosed = source.querySelector( '.listora-submission__hours-closed' );

	cards.slice( 1, limit ).forEach( ( card ) => {
		const ranges = card.querySelector( '.listora-submission__hours-ranges' );
		const firstInput = card.querySelector( 'input[name*="[ranges]"]' );
		const dayMatch = firstInput && firstInput.name.match( /\[(\d+)\]\[ranges]/ );
		if ( ! ranges || ! dayMatch ) return;
		const day = dayMatch[ 1 ];
		const addBtn = ranges.querySelector( '.listora-submission__hours-add' );

		ranges.querySelectorAll( '.listora-submission__hours-times' ).forEach( ( row ) => row.remove() );
		sourceRows.forEach( ( row, index ) => {
			const clone = row.cloneNode( true );
			clone.querySelectorAll( 'input' ).forEach( ( input, i ) => {
				input.name = input.name.replace( /\[\d+\]\[ranges]/, '[' + day + '][ranges]' );
				input.value = row.querySelectorAll( 'input' )[ i ].value;
				input.disabled = false;
				delete input.dataset.listoraFlatpickrAttached;
				input.classList.remove( 'flatpickr-input' );
				input.removeAttribute( 'readonly' );
			} );
			if ( index > 0 && ! clone.querySelector( '.listora-submission__hours-remove' ) ) {
				const remove = document.createElement( 'button' );
				remove.type = 'button';
				remove.className = 'listora-submission__hours-remove';
				remove.textContent = '\u00d7';
				clone.appendChild( remove );
			}
			if ( 0 === index ) {
				const remove = clone.querySelector( '.listora-submission__hours-remove' );
				if ( remove ) remove.remove();
			}
			if ( addBtn ) {
				ranges.insertBefore( clone, addBtn );
			} else {
				ranges.appendChild( clone );
			}
		} );

		const dayEl = card.querySelector( '.listora-submission__hours-day' );
		renumberHoursRanges( ranges, dayEl ? dayEl.textContent.trim() : '', patterns );
		initBusinessHoursPickers( card );

		const cb24 = card.querySelector( '.listora-submission__hours-24h' );
		const cbClosed = card.querySelector( '.listora-submission__hours-closed' );
		if ( cbClosed ) {
			cbClosed.checked = !! ( srcClosed && srcClosed.checked );
			cbClosed.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
		if ( cb24 ) {
			cb24.checked = !! ( src24 && src24.checked );
			cb24.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	} );
} );

/**
 * Featured image Replace, and gallery reorder.
 */
document.addEventListener( 'click', ( event ) => {
	const replace = event.target.closest && event.target.closest( '[data-listora-replace-media]' );
	if ( replace ) {
		event.preventDefault();
		const zone = document.querySelector( `[data-wp-context*="${ replace.dataset.listoraReplaceMedia }"]` );
		if ( zone ) zone.click();
		return;
	}
	const move = event.target.closest && event.target.closest( '[data-listora-gallery-move]' );
	if ( ! move ) return;
	event.preventDefault();
	const thumb = move.closest( '.listora-submission__gallery-thumb' );
	const strip = thumb && thumb.parentElement;
	if ( ! thumb || ! strip ) return;
	if ( '-1' === move.dataset.listoraGalleryMove && thumb.previousElementSibling ) {
		strip.insertBefore( thumb, thumb.previousElementSibling );
	} else if ( '1' === move.dataset.listoraGalleryMove && thumb.nextElementSibling ) {
		strip.insertBefore( thumb.nextElementSibling, thumb );
	}
	const input = document.querySelector( 'input[name="gallery"]' );
	if ( input ) {
		input.value = Array.from( strip.querySelectorAll( '.listora-submission__gallery-thumb' ) )
			.map( ( t ) => t.dataset.attachmentId )
			.filter( Boolean )
			.join( ',' );
	}
	move.focus();
} );

/**
 * Show or hide the featured image's Replace/Remove row.
 *
 * @param {string}  target Upload target, e.g. featured_image.
 * @param {boolean} show   Whether a photo is present.
 */
function toggleMediaActions( target, show ) {
	const actions = document.querySelector( `[data-listora-media-actions="${ target }"]` );
	if ( actions ) actions.hidden = ! show;
}

/**
 * Build a preview from form data using safe DOM methods.
 *
 * The listing as the grid card will show it, then every section the member
 * filled in (Basic info, each Details group, Photos, Plan), each with an Edit
 * link back to its step.
 */
function buildPreview( form ) {
	const preview = form.querySelector( '#listora-preview-content' );
	if ( ! preview ) return;

	const formEl = form.querySelector( '.listora-submission__form' ) || form;
	const i18n = ( typeof window !== 'undefined' && window.listoraI18n ) || {};

	// Preserve the server-rendered placeholder so we can restore it if the
	// build genuinely produces nothing — clearing the container up-front (as
	// before) left the Preview step blank whenever every section bailed.
	// Snapshot it, then clear; we re-insert it at the end
	// only when no real content was appended.
	const placeholder = preview.querySelector( '.listora-submission__field-placeholder' );
	const placeholderClone = placeholder ? placeholder.cloneNode( true ) : null;

	preview.textContent = '';

	// Resilient sub-call wrapper. Each preview section is built by a
	// helper; one helper throwing should NOT bail the entire preview.
	// A helper that throws would otherwise make the preview bail
	// silently, with no way to tell which sub-call failed. This wrapper guarantees
	// the rest of the preview still renders + surfaces the exception
	// in the console so future sessions can pin the bail point.
	const safely = ( label, fn ) => {
		try { fn(); }
		catch ( e ) {
			// eslint-disable-next-line no-console -- diagnostic surface for preview failures
			console.error( '[wb-listora] preview section "' + label + '" failed:', e );
		}
	};

	const steps = Array.from( form.querySelectorAll( '.listora-submission__step' ) );
	const stepIndex = ( name ) => steps.findIndex( ( s ) => s.dataset.step === name );
	const stepEl = ( name ) => steps[ stepIndex( name ) ] || null;

	const skipNames = new Set( [
		'title', 'description', 'category', 'listing_id',
		'listora_hp_field', 'listora_nonce', 'gallery',
		// featured_image is rendered via appendMediaPreview(); skip it in the
		// generic field loop so it doesn't ALSO show as a "Featured Image:
		// 1234" attachment-ID row.
		'featured_image',
		// listing_type + plan_id are picked on dedicated wizard steps (Type
		// chooser + Plan step) which render their own human-readable summary.
		// Their hidden inputs have no <label>, so resolvePreviewLabel() fell
		// back to the raw field name and surfaced "listing_type: business".
		'listing_type', 'plan_id', 'coupon_code',
		// _wp_http_referer + listora_dup_* round out the housekeeping fields
		// the wizard ships but that have no customer-meaningful value.
		'_wp_http_referer', 'listora_dup_confirm', 'listora_dup_explanation',
	] );

	const makeList = () => {
		const list = document.createElement( 'dl' );
		list.classList.add( 'listora-submission__preview-list' );
		return list;
	};

	const addRow = ( list, label, value ) => {
		const dt = document.createElement( 'dt' );
		dt.textContent = label;
		const dd = document.createElement( 'dd' );
		dd.textContent = value;
		list.appendChild( dt );
		list.appendChild( dd );
		return { dt, dd };
	};

	/**
	 * Label → value rows for every visible, filled field under `root`.
	 *
	 * @param {HTMLElement}     root  Element whose fields are read.
	 * @param {HTMLDListElement} list Preview <dl> being built.
	 * @param {string[]}        extraSkip Field names to leave out.
	 */
	const appendRows = ( root, list, extraSkip = [] ) => {
		const seenLabels = new Set();
		// name -> the single row an array field accumulates its picks into.
		const arrayRows = new Map();

		root.querySelectorAll( 'input[name], select[name], textarea[name]' ).forEach( ( field ) => {
			try {
				const name = field.name;
				if ( ! name || skipNames.has( name ) || extraSkip.includes( name ) ) return;
				if ( field.type === 'hidden' || field.type === 'file' ) return;
				if ( name.startsWith( 'notification_prefs' ) ) return;
				// Business hours render as one schedule table via
				// appendBusinessHoursPreview(); the renderer prefixes meta keys
				// with `meta_`, so both name shapes are skipped here.
				if ( name.startsWith( 'business_hours[' ) || name.startsWith( 'meta_business_hours[' ) ) return;
				// Skip fields hidden by conditional rules or inside inactive type-blocks.
				if ( field.disabled ) return;
				if ( field.closest( '.listora-submission__field--conditional-hidden' ) ) return;
				const typeBlock = field.closest( '.listora-submission__type-fields' );
				if ( typeBlock && typeBlock.hasAttribute( 'hidden' ) ) return;

				const label = resolvePreviewLabel( field );
				const value = resolvePreviewValue( field );
				if ( ! label || value === '' ) return;
				// Coalesce repeated labels (radio groups, multi-checkbox arrays share a label).
				const dedupeKey = label + '|' + value;
				if ( seenLabels.has( dedupeKey ) ) return;
				seenLabels.add( dedupeKey );

				/*
				 * An ARRAY field is ONE answer with several parts, so it gets one
				 * row listing them -- "Features & Amenities: WiFi, Parking" -- not
				 * a repeated heading per tick.
				 * Keyed by name rather than label so two array fields that happen
				 * to share a heading cannot merge into each other's row.
				 */
				if ( name.endsWith( '[]' ) ) {
					const existing = arrayRows.get( name );
					if ( existing ) {
						existing.dd.textContent += ', ' + value;
						return;
					}
					arrayRows.set( name, addRow( list, label, value ) );
					return;
				}

				addRow( list, label, value );
			} catch ( e ) {
				// eslint-disable-next-line no-console -- diagnostic surface for preview failures
				console.error( '[wb-listora] preview field row failed for', field?.name, e );
			}
		} );
	};

	/**
	 * One preview section: heading, an Edit link back to its step, and a body.
	 * Sections with nothing to show are not rendered.
	 *
	 * @param {string}   title    Section heading.
	 * @param {string}   stepName `data-step` of the step that owns the fields.
	 * @param {Function} build    Fills the body element.
	 */
	const addSection = ( title, stepName, build ) => {
		const body = document.createElement( 'div' );
		body.className = 'listora-submission__preview-section-body';
		safely( title, () => build( body ) );
		if ( ! body.hasChildNodes() ) return;

		const section = document.createElement( 'section' );
		section.className = 'listora-submission__preview-section';

		const head = document.createElement( 'div' );
		head.className = 'listora-submission__preview-section-head';
		const h3 = document.createElement( 'h3' );
		h3.className = 'listora-submission__preview-section-title';
		h3.textContent = title;
		head.appendChild( h3 );

		const idx = stepIndex( stepName );
		if ( idx >= 0 ) {
			const edit = document.createElement( 'button' );
			edit.type = 'button';
			edit.className = 'listora-btn listora-btn--text listora-btn--sm listora-submission__preview-edit';
			edit.dataset.listoraPreviewEdit = String( idx );
			edit.textContent = i18n.edit || 'Edit';
			edit.setAttribute( 'aria-label', ( i18n.editSection || 'Edit %s' ).replace( '%s', title ) );
			head.appendChild( edit );
		}

		section.appendChild( head );
		section.appendChild( body );
		preview.appendChild( section );
	};

	// 1. The listing as the directory grid will show it.
	safely( 'card', () => preview.appendChild( buildPreviewCard( formEl, i18n ) ) );

	// 2. Basic information: the description in full, then the rest of the
	//    step's fields (tags and anything an extension adds).
	addSection( i18n.previewBasic || 'Basic information', 'basic', ( body ) => {
		const root = stepEl( 'basic' ) || formEl;
		const desc = root.querySelector( '[name="description"]' )?.value?.trim() || '';
		if ( desc ) {
			const p = document.createElement( 'p' );
			p.classList.add( 'listora-submission__preview-desc' );
			p.textContent = desc;
			body.appendChild( p );
		}
		const list = makeList();
		appendRows( root, list );
		// Tags post through a hidden input once the chips take over.
		const tagsField = root.querySelector( 'input[name="tags"]' );
		if ( tagsField && tagsField.value.trim() ) {
			addRow( list, resolvePreviewLabel( tagsField ), tagsField.value.trim() );
		}
		if ( list.children.length ) body.appendChild( list );
	} );

	// 3. Details: one section per field group, titled by its legend, so the
	//    preview reads like the published page's tabs.
	const detailsRoot = stepEl( 'details' );
	if ( detailsRoot ) {
		detailsRoot.querySelectorAll( 'fieldset.listora-submission__fieldset' ).forEach( ( fieldset ) => {
			const block = fieldset.closest( '.listora-submission__type-fields' );
			if ( block && block.hasAttribute( 'hidden' ) ) return;
			const legend = fieldset.querySelector( 'legend' );
			const title = legend ? legend.textContent.trim() : ( i18n.details || 'Details' );
			addSection( title, 'details', ( body ) => {
				const list = makeList();
				appendRows( fieldset, list );
				appendBusinessHoursPreview( fieldset, list );
				if ( list.children.length ) body.appendChild( list );
			} );
		} );

		// A theme override that renders fields outside any fieldset.
		addSection( i18n.details || 'Details', 'details', ( body ) => {
			const list = makeList();
			const loose = document.createElement( 'div' );
			detailsRoot.querySelectorAll( 'input[name], select[name], textarea[name]' ).forEach( ( field ) => {
				if ( ! field.closest( 'fieldset.listora-submission__fieldset' ) ) {
					loose.appendChild( field.cloneNode( true ) );
				}
			} );
			if ( loose.children.length ) appendRows( loose, list );
			if ( list.children.length ) body.appendChild( list );
		} );
	}

	// 4. Photos & Media — featured image, gallery, video.
	addSection( i18n.previewMedia || 'Photos & Media', 'media', ( body ) => {
		appendMediaPreview( formEl, body );
		const video = formEl.querySelector( '[name="video"]' );
		if ( video && video.value.trim() ) {
			const list = makeList();
			addRow( list, resolvePreviewLabel( video ), video.value.trim() );
			body.appendChild( list );
		}
	} );

	// 5. Plan (Pro's step): the chosen plan card's own name and price.
	addSection( i18n.previewPlan || 'Plan', 'plan', ( body ) => {
		const radio = formEl.querySelector( 'input[name="plan_id"]:checked' );
		if ( ! radio ) return;
		const card = radio.closest( '.listora-plan-card' );
		const name = card?.querySelector( '.listora-plan-card__name' )?.textContent.trim() || radio.value;
		const priceEl = card?.querySelector( '.listora-plan-card__price' );
		const price = priceEl
			? Array.from( priceEl.childNodes )
				.filter( ( n ) => n.nodeType === Node.TEXT_NODE )
				.map( ( n ) => n.textContent.trim() )
				.filter( Boolean )
				.join( ' ' )
			: '';
		const list = makeList();
		addRow( list, i18n.previewPlan || 'Plan', name );
		if ( price ) addRow( list, i18n.previewCost || 'Cost', price );
		const coupon = formEl.querySelector( '[name="coupon_code"]' );
		if ( coupon && coupon.value.trim() ) {
			addRow( list, i18n.previewCoupon || 'Coupon', coupon.value.trim() );
		}
		body.appendChild( list );
	} );

	// 6. Any other step an extension added.
	steps.forEach( ( step ) => {
		const name = step.dataset.step;
		if ( [ 'type', 'basic', 'details', 'media', 'plan', 'preview' ].includes( name ) ) return;
		const title = step.querySelector( 'h2' )?.textContent.trim() || name;
		addSection( title, name, ( body ) => {
			const list = makeList();
			appendRows( step, list );
			if ( list.children.length ) body.appendChild( list );
		} );
	} );

	// If every section bailed (threw, or found nothing to render) the
	// container would otherwise be left empty and the Preview step appears
	// blank. Restore the placeholder so the user always sees something
	// rather than a void.
	if ( ! preview.hasChildNodes() ) {
		if ( placeholderClone ) {
			preview.appendChild( placeholderClone );
		} else {
			const p = document.createElement( 'p' );
			p.className = 'listora-submission__field-placeholder';
			p.textContent = i18n.previewPlaceholder || 'Preview will appear here after filling in the form.';
			preview.appendChild( p );
		}
	}
}

/**
 * The listing as a directory card: same classes the listing-card block
 * renders, so the preview is the real card and not an approximation of it.
 * render.php enqueues the card block's stylesheet.
 *
 * @param {HTMLElement} formEl The form root.
 * @param {Object}      i18n   Localised strings.
 * @return {HTMLElement} The card element.
 */
function buildPreviewCard( formEl, i18n ) {
	const article = document.createElement( 'article' );
	article.className = 'listora-card listora-card--standard listora-submission__preview-listing';

	const typeRadio = formEl.querySelector( 'input[name="listing_type"]:checked' );
	const typeSlug = typeRadio ? typeRadio.value : ( formEl.querySelector( 'input[name="listing_type"]' )?.value || '' );
	if ( typeSlug ) article.classList.add( 'listora-type--' + typeSlug );

	const media = document.createElement( 'div' );
	media.className = 'listora-card__media';
	const hasFeatured = !! formEl.querySelector( 'input[name="featured_image"]' )?.value?.trim();
	const zoneImg = hasFeatured ? formEl.querySelector( '[data-wp-context*="featured_image"] img' ) : null;
	if ( zoneImg && zoneImg.src ) {
		const img = document.createElement( 'img' );
		img.className = 'listora-card__image';
		img.src = zoneImg.src;
		img.alt = '';
		media.appendChild( img );
	} else {
		media.classList.add( 'listora-card__media--empty' );
		const svgNs = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( svgNs, 'svg' );
		svg.setAttribute( 'width', '40' );
		svg.setAttribute( 'height', '40' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '1.5' );
		svg.setAttribute( 'aria-hidden', 'true' );
		const rect = document.createElementNS( svgNs, 'rect' );
		rect.setAttribute( 'width', '18' ); rect.setAttribute( 'height', '18' );
		rect.setAttribute( 'x', '3' ); rect.setAttribute( 'y', '3' );
		rect.setAttribute( 'rx', '2' );
		const circle = document.createElementNS( svgNs, 'circle' );
		circle.setAttribute( 'cx', '9' ); circle.setAttribute( 'cy', '9' ); circle.setAttribute( 'r', '2' );
		const path = document.createElementNS( svgNs, 'path' );
		path.setAttribute( 'd', 'm21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21' );
		svg.appendChild( rect );
		svg.appendChild( circle );
		svg.appendChild( path );
		media.appendChild( svg );
	}
	article.appendChild( media );

	const body = document.createElement( 'div' );
	body.className = 'listora-card__body';

	const typeName = typeRadio?.closest( '.listora-submission__type-card' )?.querySelector( '.listora-submission__type-name' )?.textContent.trim() || '';
	if ( typeName ) {
		const badge = document.createElement( 'span' );
		badge.className = 'listora-badge listora-badge--type listora-card__type';
		badge.textContent = typeName;
		body.appendChild( badge );
	}

	const h3 = document.createElement( 'h3' );
	h3.className = 'listora-card__title';
	const titleText = document.createElement( 'span' );
	titleText.textContent = formEl.querySelector( '[name="title"]' )?.value?.trim() || i18n.untitled || 'Untitled';
	h3.appendChild( titleText );
	body.appendChild( h3 );

	const addressField = formEl.querySelector(
		'input[name$="[address]"], input[name$="[formatted_address]"], input[name$="[city]"]'
	);
	const address = addressField && ! addressField.disabled ? addressField.value.trim() : '';
	if ( address ) {
		const loc = document.createElement( 'address' );
		loc.className = 'listora-card__location';
		const svgNs = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( svgNs, 'svg' );
		svg.setAttribute( 'width', '14' );
		svg.setAttribute( 'height', '14' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '2' );
		svg.setAttribute( 'aria-hidden', 'true' );
		const pin = document.createElementNS( svgNs, 'path' );
		pin.setAttribute( 'd', 'M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z' );
		const dot = document.createElementNS( svgNs, 'circle' );
		dot.setAttribute( 'cx', '12' ); dot.setAttribute( 'cy', '10' ); dot.setAttribute( 'r', '3' );
		svg.appendChild( pin );
		svg.appendChild( dot );
		loc.appendChild( svg );
		loc.appendChild( document.createTextNode( ' ' + address ) );
		body.appendChild( loc );
	}

	const categoryEl = formEl.querySelector( '[name="category"] option:checked' );
	// dataset.name: the picker labels a parent "All of …" in the narrowed list.
	const category = categoryEl && categoryEl.value ? ( categoryEl.dataset.name || categoryEl.textContent.trim() ) : '';
	if ( category ) {
		const meta = document.createElement( 'div' );
		meta.className = 'listora-card__meta';
		const item = document.createElement( 'span' );
		item.className = 'listora-card__meta-item';
		item.textContent = category;
		meta.appendChild( item );
		body.appendChild( meta );
	}

	article.appendChild( body );
	return article;
}

/**
 * "Edit" on a preview section returns the member to that step.
 * In the single-form layout every step is already on
 * screen, so it scrolls there instead.
 */
document.addEventListener( 'click', ( event ) => {
	const btn = event.target.closest && event.target.closest( '[data-listora-preview-edit]' );
	if ( ! btn ) return;
	event.preventDefault();
	const form = btn.closest( '.listora-submission' );
	if ( ! form ) return;
	const idx = parseInt( btn.dataset.listoraPreviewEdit, 10 );
	const steps = form.querySelectorAll( '.listora-submission__step' );
	if ( ! steps[ idx ] ) return;
	if ( Array.from( steps ).some( ( s ) => s.hidden ) ) {
		showStepAt( form, idx );
	} else {
		steps[ idx ].scrollIntoView( { behavior: 'smooth', block: 'start' } );
	}
	const first = steps[ idx ].querySelector( 'input:not([type="hidden"]):not([type="radio"]):not([disabled]), select, textarea' );
	if ( first ) first.focus( { preventScroll: true } );
} );

/**
 * Aggregate business_hours[day][open|close|closed|is_24h] inputs into a
 * single readable schedule and append to the preview list. Mirrors the
 * frontend listing detail's wb_listora_render_hours() PHP helper so the
 * preview matches what the user will see published.
 *
 * @param {HTMLElement} formEl Form root.
 * @param {HTMLDListElement} list Preview <dl> being built.
 */
function appendBusinessHoursPreview( formEl, list ) {
	// Match both legacy `business_hours[...]` and the actual rendered
	// name `meta_business_hours[...]` — submission-field-renderer
	// prefixes meta-field keys with `meta_`, so the bare prefix never
	// hit anything and the helper silently no-op'd.
	const inputs = formEl.querySelectorAll(
		'[name^="business_hours["], [name^="meta_business_hours["]'
	);
	if ( ! inputs.length ) return;

	// Flatpickr wraps each time input (initBusinessHoursPickers) and keeps
	// the chosen time on its own instance/altInput until the picker closes
	// or the field blurs. When the user advances to Preview while a picker
	// still has an unflushed pick, `input.value` is empty and the section
	// gets dropped. Force-flush each picker's selected
	// value back to its underlying input before we read, and fall back to
	// the visible flatpickr text input value if the instance hasn't synced.
	const readHoursValue = ( input ) => {
		const fp = input._flatpickr;
		if ( fp ) {
			// setDate( currentValue, false ) re-serializes selectedDates into
			// the underlying input via the configured dateFormat without
			// firing onChange — this is flatpickr's own flush path.
			if ( Array.isArray( fp.selectedDates ) && fp.selectedDates.length ) {
				try {
					fp.setDate( fp.selectedDates, false );
				} catch ( _e ) {
					// Defensive — never let a flush error bail the preview.
				}
			}
			if ( input.value && input.value.trim() ) {
				return input.value.trim();
			}
			// Last resort: read the visible alternate/text input flatpickr renders.
			const visible = fp.altInput || fp.input;
			if ( visible && visible.value && visible.value.trim() ) {
				return visible.value.trim();
			}
		}
		return ( input.value || '' ).trim();
	};

	const byDay = {};
	inputs.forEach( ( input ) => {
		// Every listing type renders its OWN business_hours block reusing the
		// same `meta_business_hours[<day>][...]` names; only the picked type's
		// block is active, the rest are hidden + disabled. Iterating all of
		// them let a later inactive block's empty value overwrite the active
		// block's real pick in `byDay`, so `hasAny` came out false and the
		// whole section was dropped. Skip disabled inputs
		// and inputs inside hidden type-blocks so only the active type's
		// hours feed the preview.
		if ( input.disabled ) return;
		const typeBlock = input.closest( '.listora-submission__type-fields' );
		if ( typeBlock && typeBlock.hasAttribute( 'hidden' ) ) return;

		/*
		 * Two name shapes reach here:
		 *   business_hours[1][closed]            day-level state
		 *   business_hours[1][ranges][0][open]   one of the day's ranges
		 *
		 * The `ranges` segment is optional in the pattern. Without it this
		 * matched only the state checkboxes once the builder gained multiple
		 * ranges, so the preview showed every day as "–" — telling the member
		 * their listing had no hours on the last screen before they publish.
		 */
		const m = input.name.match(
			/^(?:meta_)?business_hours\[(\d+)\]\[(?:ranges\]\[(\d+)\]\[)?([a-z_0-9]+)\]$/
		);
		if ( ! m ) return;
		const day = parseInt( m[ 1 ], 10 );
		const slot = undefined === m[ 2 ] ? null : parseInt( m[ 2 ], 10 );
		const key = m[ 3 ];
		const isCheckbox = input.type === 'checkbox';
		const value = isCheckbox ? input.checked : readHoursValue( input );
		if ( ! byDay[ day ] ) byDay[ day ] = { ranges: [] };

		if ( null === slot ) {
			byDay[ day ][ key ] = value;
			return;
		}

		if ( ! byDay[ day ].ranges[ slot ] ) byDay[ day ].ranges[ slot ] = {};
		byDay[ day ].ranges[ slot ][ key ] = value;
	} );

	// One day's ranges as the published page renders them: each `open – close`,
	// joined with a comma, blanks dropped. Mirrors wb_listora_render_hours().
	const rangeText = ( data ) =>
		( data.ranges || [] )
			.filter( ( r ) => r && r.open && String( r.open ).trim() )
			.map( ( r ) => String( r.open ).trim() + ' – ' + ( String( r.close || '' ).trim() || '–' ) )
			.join( ', ' );

	// Skip if every day is blank — user hasn't filled this section yet.
	const hasAny = Object.values( byDay ).some(
		( d ) => rangeText( d ) || d.closed || d.is_24h
	);
	if ( ! hasAny ) return;

	const dayLabels = [
		'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday',
	];

	const dt = document.createElement( 'dt' );
	dt.textContent = ( window.listoraI18n && window.listoraI18n.businessHours ) || 'Business Hours';

	const dd = document.createElement( 'dd' );
	const table = document.createElement( 'table' );
	table.className = 'listora-submission__preview-hours';

	for ( let d = 0; d <= 6; d++ ) {
		const data = byDay[ d ] || {};
		const tr = document.createElement( 'tr' );

		const labelCell = document.createElement( 'th' );
		labelCell.scope = 'row';
		labelCell.textContent = dayLabels[ d ];
		tr.appendChild( labelCell );

		const valueCell = document.createElement( 'td' );
		const times = rangeText( data );
		if ( data.closed ) {
			valueCell.textContent = ( window.listoraI18n && window.listoraI18n.closed ) || 'Closed';
		} else if ( data.is_24h ) {
			valueCell.textContent = ( window.listoraI18n && window.listoraI18n.open24h ) || 'Open 24 Hours';
		} else if ( times ) {
			valueCell.textContent = times;
		} else {
			valueCell.textContent = '–';
		}
		tr.appendChild( valueCell );

		table.appendChild( tr );
	}

	dd.appendChild( table );
	list.appendChild( dt );
	list.appendChild( dd );
}

/**
 * Find the human-readable label for a form field (its visible <label>).
 */
function resolvePreviewLabel( field ) {
	if ( field.id ) {
		const lbl = document.querySelector( `label[for="${ CSS.escape( field.id ) }"]` );
		if ( lbl ) {
			return lbl.textContent.replace( /\*$/, '' ).trim();
		}
	}
	const wrapper = field.closest( '.listora-submission__field, .listora-submission__group' );
	if ( wrapper ) {
		const lbl = wrapper.querySelector( '.listora-submission__label, label' );
		if ( lbl ) {
			return lbl.textContent.replace( /\*$/, '' ).trim();
		}
	}
	return field.name;
}

/**
 * The visible text of a single checkbox/radio -- the option's own label,
 * not the group heading its wrapper carries.
 *
 * Handles both markup shapes the submission form emits: an explicit
 * `label[for]`, and the wrapping `<label><input> <span>Name</span></label>`
 * that the features grid and custom checkbox groups use.
 *
 * @param {HTMLElement} field Checkbox or radio input.
 * @return {string} Option text, or '' when the control has no label of its own.
 */
function resolveControlOwnText( field ) {
	let lbl = null;

	if ( field.id ) {
		lbl = document.querySelector( `label[for="${ CSS.escape( field.id ) }"]` );
	}

	if ( ! lbl && field.closest ) {
		lbl = field.closest( 'label' );
	}

	return lbl ? lbl.textContent.replace( /\s+/g, ' ' ).trim() : '';
}

/**
 * Read a user-readable value for a form field, accounting for selects,
 * checkboxes, and multi-value inputs.
 */
function resolvePreviewValue( field ) {
	if ( field.tagName === 'SELECT' ) {
		const opt = field.options[ field.selectedIndex ];
		return opt && opt.value ? opt.textContent.trim() : '';
	}
	if ( field.type === 'checkbox' ) {
		if ( ! field.checked ) {
			return '';
		}

		/*
		 * A checkbox in an ARRAY field answers "which one", so the option's
		 * own visible text is the value and the shared group heading is the
		 * label -- "Features & Amenities: WiFi". Its `value` is the term id,
		 * so returning that printed "Features & Amenities: 193" and the
		 * member previewed numbers instead of the features they picked.
		 * Custom checkbox-group fields have the same shape
		 * and the same problem.
		 *
		 * A STANDALONE checkbox answers yes/no. Its label already names the
		 * thing, so borrowing that text here would render "Closed: Closed" --
		 * those keep the existing tick.
		 */
		if ( field.name.endsWith( '[]' ) ) {
			const own = resolveControlOwnText( field );
			if ( own ) {
				return own;
			}
		}

		// A ticked yes/no box reads "Yes", not its posted value ("1").
		return ( window.listoraI18n && window.listoraI18n.yes ) || 'Yes';
	}
	if ( field.type === 'radio' ) {
		return field.checked ? ( field.value || '' ) : '';
	}
	const v = ( field.value || '' ).trim();
	return v.length > 200 ? v.substring( 0, 200 ) + '…' : v;
}

/**
 * Render featured image + gallery thumbnails into the Preview step.
 *
 * The Media step persists the user's selection in two hidden inputs:
 *   - <input type="hidden" name="featured_image" value="{ID}">
 *   - <input type="hidden" name="gallery" value="{ID1,ID2,...}">
 *
 * The selection UX shows a preview <img> inside the upload zone (featured
 * image) and clones thumbs into #listora-gallery-thumbs (gallery), so we
 * already have rendered <img> elements with usable URLs in the DOM. This
 * helper finds them and clones their src into a Preview-card-friendly
 * layout — no extra REST round-trip, no new attachment metadata bag.
 *
 * Called from buildPreview() right after the Description blurb so the
 * Preview step actually mirrors what the published listing detail page
 * will look like.
 *
 * @param {HTMLElement} formEl  The .listora-submission__form root.
 * @param {HTMLElement} preview The #listora-preview-content container.
 */
function appendMediaPreview( formEl, preview ) {
	const wrap = document.createElement( 'div' );
	wrap.classList.add( 'listora-submission__preview-media' );

	// Featured image — the upload zone for the `featured_image` target
	// renders an <img class="listora-submission__media-preview"> after a pick.
	const fiInput = formEl.querySelector( 'input[name="featured_image"]' );
	const fiId    = fiInput?.value?.trim() || '';
	if ( fiId ) {
		const fiZoneImg = formEl.querySelector(
			'[data-wp-context*="featured_image"] img'
		);
		const fiUrl = fiZoneImg?.src || '';
		if ( fiUrl ) {
			const fig = document.createElement( 'figure' );
			fig.classList.add( 'listora-submission__preview-featured' );
			const img = document.createElement( 'img' );
			img.src = fiUrl;
			img.alt = '';
			fig.appendChild( img );
			wrap.appendChild( fig );
		}
	}

	// Gallery — the user's picked images live as <img> children of
	// #listora-gallery-thumbs. Clone each into a flex row so the Preview
	// shows the same set the user just curated.
	const gInput = formEl.querySelector( 'input[name="gallery"]' );
	const gIds   = ( gInput?.value || '' ).split( ',' ).map( ( s ) => s.trim() ).filter( Boolean );
	if ( gIds.length ) {
		const galleryThumbs = document.querySelectorAll(
			'#listora-gallery-thumbs .listora-submission__gallery-thumb img'
		);
		if ( galleryThumbs.length ) {
			const row = document.createElement( 'div' );
			row.classList.add( 'listora-submission__preview-gallery' );
			galleryThumbs.forEach( ( srcImg ) => {
				const img = document.createElement( 'img' );
				img.src = srcImg.src;
				img.alt = '';
				row.appendChild( img );
			} );
			wrap.appendChild( row );
		}
	}

	if ( wrap.children.length > 0 ) {
		preview.appendChild( wrap );
	}
}

/**
 * Build a small "remove" (X) button used on featured-image previews and
 * gallery thumbs. Built with createElement / createElementNS so we never
 * touch innerHTML with localized strings.
 */
function buildRemoveButton( datasetKey, datasetValue, ariaLabel ) {
	const btn = document.createElement( 'button' );
	btn.type = 'button';
	btn.className = 'listora-submission__media-remove';
	btn.dataset[ datasetKey ] = datasetValue;
	btn.setAttribute( 'aria-label', ariaLabel );

	const svgNs = 'http://www.w3.org/2000/svg';
	const svg = document.createElementNS( svgNs, 'svg' );
	svg.setAttribute( 'width', '14' );
	svg.setAttribute( 'height', '14' );
	svg.setAttribute( 'viewBox', '0 0 24 24' );
	svg.setAttribute( 'fill', 'none' );
	svg.setAttribute( 'stroke', 'currentColor' );
	svg.setAttribute( 'stroke-width', '2.5' );
	svg.setAttribute( 'aria-hidden', 'true' );

	[ [ '18', '6', '6', '18' ], [ '6', '6', '18', '18' ] ].forEach(
		( [ x1, y1, x2, y2 ] ) => {
			const line = document.createElementNS( svgNs, 'line' );
			line.setAttribute( 'x1', x1 );
			line.setAttribute( 'y1', y1 );
			line.setAttribute( 'x2', x2 );
			line.setAttribute( 'y2', y2 );
			svg.appendChild( line );
		}
	);

	btn.appendChild( svg );
	return btn;
}

/**
 * Add a gallery thumbnail using safe DOM methods. Each thumb carries its
 * attachment ID + a remove control so users can drop a
 * picked image without re-opening the media library.
 */
function addGalleryThumb( attachment ) {
	const thumbs = document.querySelector( '#listora-gallery-thumbs' );
	if ( ! thumbs ) return;

	const url = attachment.sizes?.thumbnail?.url || attachment.url;
	const div = document.createElement( 'div' );
	div.classList.add( 'listora-submission__gallery-thumb' );
	div.dataset.attachmentId = String( attachment.id );

	const img = document.createElement( 'img' );
	img.src = url;
	img.alt = '';
	div.appendChild( img );

	const i18n = ( typeof window !== 'undefined' && window.listoraI18n ) || {};
	div.appendChild(
		buildRemoveButton(
			'listoraRemoveGallery',
			String( attachment.id ),
			i18n.removeGalleryImage || 'Remove gallery image'
		)
	);

	// Reorder controls, the same markup step-media.php renders for saved photos.
	const reorder = document.createElement( 'span' );
	reorder.className = 'listora-submission__gallery-reorder';
	[ [ '-1', i18n.movePhotoEarlier || 'Move photo earlier', 'm15 18-6-6 6-6' ], [ '1', i18n.movePhotoLater || 'Move photo later', 'm9 18 6-6-6-6' ] ].forEach( ( [ dir, label, d ] ) => {
		const btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'listora-submission__gallery-move';
		btn.dataset.listoraGalleryMove = dir;
		btn.setAttribute( 'aria-label', label );
		const svgNs = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( svgNs, 'svg' );
		svg.setAttribute( 'width', '12' );
		svg.setAttribute( 'height', '12' );
		svg.setAttribute( 'viewBox', '0 0 24 24' );
		svg.setAttribute( 'fill', 'none' );
		svg.setAttribute( 'stroke', 'currentColor' );
		svg.setAttribute( 'stroke-width', '2.5' );
		svg.setAttribute( 'aria-hidden', 'true' );
		const path = document.createElementNS( svgNs, 'path' );
		path.setAttribute( 'd', d );
		svg.appendChild( path );
		btn.appendChild( svg );
		reorder.appendChild( btn );
	} );
	div.appendChild( reorder );

	thumbs.appendChild( div );
}

/**
 * Restore the empty upload-zone state after a featured-image remove.
 * Built via safe DOM methods — no innerHTML.
 */
function restoreUploadZone( zone ) {
	zone.textContent = '';

	const svgNs = 'http://www.w3.org/2000/svg';
	const svg = document.createElementNS( svgNs, 'svg' );
	svg.setAttribute( 'width', '32' );
	svg.setAttribute( 'height', '32' );
	svg.setAttribute( 'viewBox', '0 0 24 24' );
	svg.setAttribute( 'fill', 'none' );
	svg.setAttribute( 'stroke', 'currentColor' );
	svg.setAttribute( 'stroke-width', '1.5' );
	svg.setAttribute( 'aria-hidden', 'true' );

	const rect = document.createElementNS( svgNs, 'rect' );
	rect.setAttribute( 'width', '18' );
	rect.setAttribute( 'height', '18' );
	rect.setAttribute( 'x', '3' );
	rect.setAttribute( 'y', '3' );
	rect.setAttribute( 'rx', '2' );
	rect.setAttribute( 'ry', '2' );
	svg.appendChild( rect );

	const circle = document.createElementNS( svgNs, 'circle' );
	circle.setAttribute( 'cx', '9' );
	circle.setAttribute( 'cy', '9' );
	circle.setAttribute( 'r', '2' );
	svg.appendChild( circle );

	const path = document.createElementNS( svgNs, 'path' );
	path.setAttribute( 'd', 'm21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21' );
	svg.appendChild( path );

	zone.appendChild( svg );

	const i18n = ( typeof window !== 'undefined' && window.listoraI18n ) || {};
	const promptSpan = document.createElement( 'span' );
	promptSpan.textContent = i18n.uploadPrompt || 'Click to upload or drag & drop';
	zone.appendChild( promptSpan );

	const hintSpan = document.createElement( 'span' );
	hintSpan.className = 'listora-submission__upload-hint';
	hintSpan.textContent = i18n.uploadHint || 'JPG, PNG or WebP';
	zone.appendChild( hintSpan );
}

/**
 * Delegated click handler for media remove controls.
 *
 * Handles two surfaces:
 *   [data-listora-remove-gallery="{id}"] — strips the thumb DOM AND the
 *     ID from the comma-separated gallery hidden input.
 *   [data-listora-remove-media="featured_image"] — clears the hidden input
 *     AND restores the upload-zone empty state.
 *
 * stopPropagation() prevents the upload-zone click handler from re-opening
 * the media library when the user clicks the embedded remove button.
 */
document.addEventListener( 'click', function ( event ) {
	const btn = event.target.closest(
		'[data-listora-remove-gallery], [data-listora-remove-media]'
	);
	if ( ! btn ) return;

	event.preventDefault();
	event.stopPropagation();

	const removeId = btn.dataset.listoraRemoveGallery;
	if ( removeId ) {
		const thumb = btn.closest( '.listora-submission__gallery-thumb' );
		if ( thumb ) thumb.remove();

		const input = document.querySelector( 'input[name="gallery"]' );
		if ( input ) {
			input.value = input.value
				.split( ',' )
				.map( ( s ) => s.trim() )
				.filter( ( id ) => id && id !== removeId )
				.join( ',' );
		}
		return;
	}

	const target = btn.dataset.listoraRemoveMedia;
	if ( target ) {
		const input = document.querySelector( `input[name="${ target }"]` );
		if ( input ) input.value = '';

		const zone = document.querySelector(
			`[data-wp-context*="${ target }"]`
		);
		if ( zone ) restoreUploadZone( zone );
		toggleMediaActions( target, false );
	}
} );



/**
 * Evaluate conditional fields within a form.
 *
 * Reads `data-listora-condition` attributes from field wrappers and
 * shows/hides them based on the current values of trigger fields.
 *
 * Condition format: { "field": "meta_key", "operator": "equals", "value": "rent" }
 *
 * @param {HTMLElement} form The form element.
 */
function evaluateConditionals( form ) {
	const conditionalFields = form.querySelectorAll( '[data-listora-condition]' );

	conditionalFields.forEach( ( wrapper ) => {
		try {
			const condition = JSON.parse( wrapper.dataset.listoraCondition );
			if ( ! condition || ! condition.field ) return;

			if ( '_category' === condition.field ) {
				applyCondition( wrapper, evaluateCondition( selectedCategoryIds( form ), condition.operator || 'contains', String( condition.value || '' ) ) );
				return;
			}

			// Find the trigger field by name (meta_ prefix).
			// Field names may contain brackets (e.g. business_hours[1][open]),
			// so escape before composing the attribute selector — without
			// CSS.escape, querySelector throws SyntaxError on those names.
			const triggerName = 'meta_' + condition.field;
			let triggerInput = null;
			let groupInputs = [];
			try {
				triggerInput = form.querySelector( `[name="${ CSS.escape( triggerName ) }"]` );
				// A multiple-choice field posts as meta_key[]: its answer is the list of ticked boxes.
				groupInputs = Array.from( form.querySelectorAll( `[name="${ CSS.escape( triggerName + '[]' ) }"]` ) );
			} catch ( _err ) {
				return;
			}
			if ( ! triggerInput && ! groupInputs.length ) return;

			// Get the current value of the trigger field.
			let currentValue = '';
			if ( ! triggerInput ) {
				currentValue = groupInputs.filter( ( i ) => i.checked || i.selected ).map( ( i ) => i.value );
			} else if ( triggerInput.type === 'checkbox' ) {
				currentValue = triggerInput.checked ? '1' : '';
			} else if ( triggerInput.type === 'radio' ) {
				let checked = null;
				try {
					checked = form.querySelector(
						`[name="${ CSS.escape( triggerName ) }"]:checked`
					);
				} catch ( _err ) {
					checked = null;
				}
				currentValue = checked ? checked.value : '';
			} else {
				currentValue = triggerInput.value;
			}

			applyCondition( wrapper, evaluateCondition( currentValue, condition.operator || 'equals', condition.value || '' ) );
		} catch {
			// Invalid JSON — skip this field.
		}
	} );
}

/**
 * The chosen category and every parent above it, so a subcategory counts as its parent.
 * The select lists parents before children with data-depth, so parents are found by walking up.
 *
 * @param {HTMLElement} form The form element.
 * @return {string[]} Category ids.
 */
function selectedCategoryIds( form ) {
	const select = form.querySelector( '[name="category"]' );
	if ( ! select || select.selectedIndex < 0 || ! select.value ) {
		return [];
	}
	const ids = [ select.value ];
	let depth = Number( select.options[ select.selectedIndex ].dataset.depth ) || 0;
	for ( let i = select.selectedIndex - 1; i >= 0 && depth > 0; i-- ) {
		const d = Number( select.options[ i ].dataset.depth ) || 0;
		if ( d < depth && select.options[ i ].value ) {
			ids.push( select.options[ i ].value );
			depth = d;
		}
	}
	return ids;
}

/**
 * Show or hide one conditional field, keeping native required only on what is shown.
 *
 * @param {HTMLElement} wrapper    Field wrapper.
 * @param {boolean}     shouldShow Whether the condition holds.
 */
function applyCondition( wrapper, shouldShow ) {
	if ( shouldShow ) {
		wrapper.classList.remove( 'listora-submission__field--conditional-hidden' );
		// Restore required attribute on inputs that originally had it.
		wrapper.querySelectorAll( '[data-listora-required-original]' ).forEach( ( inp ) => {
			inp.setAttribute( 'required', 'required' );
		} );
	} else {
		wrapper.classList.add( 'listora-submission__field--conditional-hidden' );
		// Strip native required from hidden fields so the browser's
		// own form validation does not block submission on inputs the
		// user cannot see. Mark them so we can restore on un-hide.
		wrapper.querySelectorAll( '[required]' ).forEach( ( inp ) => {
			inp.dataset.listoraRequiredOriginal = '1';
			inp.removeAttribute( 'required' );
		} );
	}
}

/**
 * Evaluate a single condition.
 *
 * @param {string} actual   Current field value.
 * @param {string} operator Condition operator.
 * @param {string} target   Expected value.
 * @return {boolean}
 */
function evaluateCondition( actual, operator, target ) {
	switch ( operator ) {
		case 'equals':
			return actual === target;
		case 'not_equals':
			return actual !== target;
		case 'contains':
			return actual.includes( target );
		case 'not_contains':
			return ! actual.includes( target );
		case 'not_empty':
			return actual !== '' && actual !== null && actual !== undefined && ! ( Array.isArray( actual ) && ! actual.length );
		case 'empty':
			return actual === '' || actual === null || actual === undefined || ( Array.isArray( actual ) && ! actual.length );
		case 'greater_than':
			return parseFloat( actual ) > parseFloat( target );
		case 'less_than':
			return parseFloat( actual ) < parseFloat( target );
		default:
			return true;
	}
}

/**
 * Clear values of hidden conditional fields before form submission.
 *
 * This ensures that fields hidden by conditions do not send stale data
 * to the server.
 *
 * @param {HTMLElement} formEl The form element.
 */
function clearHiddenConditionalFields( formEl ) {
	const hiddenFields = formEl.querySelectorAll( '.listora-submission__field--conditional-hidden' );

	hiddenFields.forEach( ( wrapper ) => {
		const inputs = wrapper.querySelectorAll( 'input, select, textarea' );
		inputs.forEach( ( input ) => {
			if ( input.type === 'checkbox' || input.type === 'radio' ) {
				input.checked = false;
			} else {
				input.value = '';
			}
		} );
	} );
}

/**
 * Initialize conditional field watchers.
 *
 * Sets up change/input event listeners on all fields that are referenced by
 * conditional fields, so that visibility is re-evaluated in real time.
 */
function initConditionalFieldWatchers() {
	document.querySelectorAll( '.listora-submission__form' ).forEach( ( form ) => {
		// One listener on the form, not one per trigger field: a type's fields are mounted from a
		// template after the member picks the type, so a listener bound to the fields at load
		// would never see them and a hidden field would stay shown.
		if ( ! form.dataset.listoraCondWatch ) {
			form.dataset.listoraCondWatch = '1';
			form.addEventListener( 'change', () => evaluateConditionals( form ) );
			form.addEventListener( 'input', () => evaluateConditionals( form ) );
		}

		evaluateConditionals( form );
	} );
}


// Initialize conditional field watchers when the DOM is ready.
if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initConditionalFieldWatchers );
	document.addEventListener( 'DOMContentLoaded', initFeaturedDropZone );
} else {
	initConditionalFieldWatchers();
	// This module is deferred, so readyState is usually already past
	// 'loading' by the time it runs — the else branch is the common path,
	// not the fallback.
	initFeaturedDropZone();
}

/**
 * Warn before an accidental tab close / navigation loses wizard progress.
 *
 * Kept as a backstop alongside the real fix below
 * (initAutoSaveWatcher + initDraftResumeNotice): a warning the visitor can
 * still dismiss, or a close the browser doesn't warn on at all (some mobile
 * browsers, some close paths), must not be the only thing standing between
 * a filled-in wizard and losing everything.
 */
function initUnsavedChangesGuard() {
	window.addEventListener( 'beforeunload', ( event ) => {
		const form = document.querySelector( '.listora-submission__form' );
		if ( ! form || form.dataset.listoraSubmitted === '1' ) return;

		const wizard = form.closest( '.listora-submission' );
		if ( wizard?.dataset.listoraNoDraft === '1' ) {
			if ( wizard.dataset.listoraUnsaved === '1' ) {
				event.preventDefault();
				event.returnValue = '';
			}
			return;
		}

		const steps = wizard ? wizard.querySelectorAll( '.listora-submission__step' ) : null;
		if ( steps && steps.length ) {
			const currentIdx = Array.from( steps ).findIndex( ( step ) => ! step.hidden );
			// Still on the first step: nothing meaningful can have been lost yet.
			if ( currentIdx <= 0 ) return;
		}

		const hasInput = Array.from( form.elements ).some( ( field ) => {
			if ( ! field.name || field.disabled || 'listora_hp_field' === field.name ) return false;
			if ( 'checkbox' === field.type || 'radio' === field.type ) return field.checked;
			return '' !== String( field.value || '' ).trim();
		} );
		if ( ! hasInput ) return;

		event.preventDefault();
		event.returnValue = '';
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initUnsavedChangesGuard );
} else {
	initUnsavedChangesGuard();
}

/**
 * Autosave a draft as the visitor fills in the wizard.
 *
 * One delegated listener per wizard root, same dedup-flag pattern as
 * initCreditBannerWatchers() below — a field change/input anywhere in the
 * form (re-)schedules scheduleAutoSave()'s 30-second debounce.
 */
function initAutoSaveWatcher() {
	document.querySelectorAll( '.listora-submission' ).forEach( ( wizard ) => {
		if ( wizard.dataset.listoraAutosaveWatcher === '1' ) return;
		wizard.dataset.listoraAutosaveWatcher = '1';

		const formEl = wizard.querySelector( '.listora-submission__form' );
		if ( ! formEl ) return;

		const onFieldActivity = ( event ) => {
			if ( ! event.target || 'listora_hp_field' === event.target.name ) return;
			scheduleAutoSave( formEl );
		};
		wizard.addEventListener( 'input', onFieldActivity );
		wizard.addEventListener( 'change', onFieldActivity );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initAutoSaveWatcher );
} else {
	initAutoSaveWatcher();
}

/**
 * Offer to resume a draft the visitor never finished.
 *
 * Only on a genuinely fresh wizard visit: not already editing/resuming
 * something (the hidden listing_id field only renders in edit mode - see
 * adoptDraftListingId()), and only while the remembered draft hasn't been
 * superseded by finishing a different one in another tab.
 */
function initDraftResumeNotice() {
	document.querySelectorAll( '.listora-submission' ).forEach( ( wizard ) => {
		const formEl = wizard.querySelector( '.listora-submission__form' );
		if ( ! formEl || formEl.querySelector( '[name="listing_id"]' ) ) return;

		const draftId = getRememberedDraft();
		if ( ! draftId ) return;

		const notice = document.createElement( 'div' );
		notice.className = 'listora-submission__draft-resume';
		notice.setAttribute( 'role', 'status' );

		const message = document.createElement( 'p' );
		message.textContent = t(
			'jsResumeDraftMessage',
			'You have an unfinished listing draft. Resume it, or start a new one?'
		);
		notice.appendChild( message );

		const actions = document.createElement( 'div' );
		actions.className = 'listora-submission__draft-resume-actions';
		notice.appendChild( actions );

		const resumeBtn = document.createElement( 'button' );
		resumeBtn.type = 'button';
		resumeBtn.className = 'listora-btn listora-btn--primary listora-btn--sm';
		resumeBtn.textContent = t( 'jsResumeDraft', 'Resume draft' );
		resumeBtn.addEventListener( 'click', () => {
			const url = new URL( window.location.href );
			url.searchParams.set( 'edit', String( draftId ) );
			window.location.href = url.toString();
		} );
		actions.appendChild( resumeBtn );

		const discardBtn = document.createElement( 'button' );
		discardBtn.type = 'button';
		discardBtn.className = 'listora-btn listora-btn--text listora-btn--sm';
		discardBtn.textContent = t( 'jsStartNewInstead', 'Start new instead' );
		discardBtn.addEventListener( 'click', () => {
			forgetDraft();
			notice.remove();
		} );
		actions.appendChild( discardBtn );

		wizard.insertBefore( notice, wizard.firstChild );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initDraftResumeNotice );
} else {
	initDraftResumeNotice();
}

/**
 * Live-update the credit banner whenever the user picks a different plan.
 *
 * Plan radios are rendered by Pro via `wb_listora_submission_plan_step` and
 * may appear anywhere inside the submission form. A single delegated listener
 * keeps this resilient to Pro's exact markup.
 */
function initCreditBannerWatchers() {
	document.querySelectorAll( '.listora-submission' ).forEach( ( form ) => {
		if ( form.dataset.listoraCreditWatcher === '1' ) return;
		form.dataset.listoraCreditWatcher = '1';

		form.addEventListener( 'change', ( event ) => {
			const target = event.target;
			if ( target && target.name === 'plan_id' ) {
				updateCreditBanner( form );
				applyPlanFields( form, target );
			}
		} );

		const picked = form.querySelector( 'input[name="plan_id"]:checked' );
		if ( picked ) {
			applyPlanFields( form, picked );
		}

		// A plan's price changed without a new selection (Pro's coupon). The
		// single-form layout shows the banner all along, so it must follow.
		form.addEventListener( 'listora:plan-cost-change', () => updateCreditBanner( form ) );
	} );
}

/**
 * Hide the fields the picked plan does not show on the listing.
 *
 * The plan radio carries `data-plan-fields` (the field keys it shows) only when
 * the plan limits them; without it every field shows. A hidden field is not
 * required, like a field a condition hides; the server applies the same rule.
 *
 * @param {HTMLElement}      form  Submission form.
 * @param {HTMLInputElement} radio Picked plan radio.
 */
function applyPlanFields( form, radio ) {
	const raw = radio.dataset.planFields;
	const allowed = raw ? JSON.parse( raw ) : null;
	form.querySelectorAll( '[data-listora-field-key]' ).forEach( ( wrapper ) => {
		const locked = Array.isArray( allowed ) && ! allowed.includes( wrapper.dataset.listoraFieldKey );
		wrapper.classList.toggle( 'listora-submission__field--plan-locked', locked );
		wrapper.querySelectorAll( locked ? '[required]' : '[data-listora-plan-required]' ).forEach( ( input ) => {
			if ( locked ) {
				input.dataset.listoraPlanRequired = '1';
				input.removeAttribute( 'required' );
			} else {
				delete input.dataset.listoraPlanRequired;
				input.setAttribute( 'required', 'required' );
			}
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initCreditBannerWatchers );
} else {
	initCreditBannerWatchers();
}

/**
 * Narrow the Features & Amenities grid to the chosen listing type.
 *
 * The grid is rendered server-side before a type is picked — with more than one
 * submission-enabled type the form deliberately starts typeless so the Type
 * step can show — so it necessarily contains every feature on the site. An
 * owner who restricted a type to five features still saw all of them, and the
 * admin copy promising "only those on this type's submission form" was simply
 * untrue.
 *
 * A type absent from the map is unrestricted. Hidden features are also
 * UNCHECKED, so a member who ticked something under one type and then switched
 * cannot submit a feature the new type disallows — the server enforces the same
 * rule, but leaving a checked box hidden in the DOM would be a confusing way to
 * find that out.
 *
 * @param {HTMLElement} form The submission form.
 */
function applyFeatureAllowlist( form ) {
	const grid = form.querySelector( '[data-listora-feature-allowlist]' );
	if ( ! grid ) return;

	let map;
	try {
		map = JSON.parse( grid.dataset.listoraFeatureAllowlist || '{}' );
	} catch {
		return;
	}

	const chosen =
		form.querySelector( 'input[name="listing_type"]:checked' )?.value ||
		form.querySelector( 'input[type="hidden"][name="listing_type"]' )?.value ||
		'';

	const allowed = chosen && Array.isArray( map[ chosen ] ) ? map[ chosen ] : null;

	grid.querySelectorAll( '[data-feature-id]' ).forEach( ( label ) => {
		const id = parseInt( label.dataset.featureId, 10 );
		const show = ! allowed || allowed.includes( id );

		label.hidden = ! show;

		if ( ! show ) {
			const box = label.querySelector( 'input[type="checkbox"]' );
			if ( box ) box.checked = false;
		}
	} );

	// A type whose whole allowlist is empty of renderable features would leave
	// an empty labelled group behind; hide the field rather than show a heading
	// with nothing under it.
	const field = grid.closest( '.listora-submission__field' );
	if ( field ) {
		const anyVisible = [ ...grid.querySelectorAll( '[data-feature-id]' ) ].some(
			( l ) => ! l.hidden
		);
		field.hidden = ! anyVisible;
	}
}

/**
 * Keep the features grid in step with the chosen type.
 */
function initFeatureAllowlistWatchers() {
	document.querySelectorAll( '.listora-submission' ).forEach( ( form ) => {
		if ( form.dataset.listoraFeatureWatcher === '1' ) return;
		form.dataset.listoraFeatureWatcher = '1';

		applyFeatureAllowlist( form );

		form.addEventListener( 'change', ( event ) => {
			if ( event.target && 'listing_type' === event.target.name ) {
				applyFeatureAllowlist( form );
			}
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initFeatureAllowlistWatchers );
} else {
	initFeatureAllowlistWatchers();
}

/**
 * Save the wizard before sending a member off to buy credits, and bring them
 * back to the step they left.
 *
 * The buy-credits CTA on Pro's plan card is an ordinary link, and the wizard
 * keeps its state nowhere but the DOM — no draft until something saves one, no
 * localStorage. So the member who filled in a whole listing, reached the plan
 * step, found they were short of credits and followed the link lost every
 * field they had typed. They then had to re-enter the listing from scratch to
 * spend the credits they had just bought, which is the worst possible moment
 * to make someone start over.
 *
 * Leaving the page is not avoidable — a real gateway redirects off-site — so
 * the fix is to make the trip survivable rather than to prevent it.
 *
 * Both buy-credits CTAs inside the wizard carry `data-listora-credit-buy` —
 * Free's preview-step banner already used it, and Pro's plan card now marks its
 * link the same way. Reusing the one attribute is deliberate: marking only the
 * card would have left the banner still discarding the member's work, which is
 * the same "one surface bypassing the fix" split this is meant to close.
 *
 * The behaviour lives in Free because Free owns the wizard and the draft.
 */
function initBuyCreditsHandoff() {
	document.querySelectorAll( '.listora-submission' ).forEach( ( form ) => {
		if ( form.dataset.listoraBuyHandoff === '1' ) return;
		form.dataset.listoraBuyHandoff = '1';

		form.addEventListener( 'click', async ( event ) => {
			const link = event.target.closest( '[data-listora-credit-buy]' );
			if ( ! link ) return;

			const formEl = form.querySelector( '.listora-submission__form' );
			const destination = link.getAttribute( 'href' );
			if ( ! formEl || ! destination ) return;

			event.preventDefault();

			const original = link.textContent;
			link.textContent = t( 'jsSaving', 'Saving...' );

			let listingId = 0;
			let saveFailed = false;
			try {
				listingId = await persistDraft( formEl );
			} catch {
				saveFailed = true;
			}

			link.textContent = original;

			// A save that failed must not be papered over. Navigating anyway
			// would throw the listing away exactly as before the fix, and
			// silently — the member would return from checkout to an empty
			// form having been told nothing. Refusing to navigate at all would
			// trap them instead, so say what happened and let a second click
			// go through knowingly.
			if ( saveFailed && link.dataset.listoraSaveWarned !== '1' ) {
				link.dataset.listoraSaveWarned = '1';

				const errorDiv = form.querySelector(
					'.listora-submission__error'
				);
				if ( errorDiv ) {
					errorDiv.textContent = t(
						'jsDraftSaveFailedBeforeBuy',
						'We could not save your listing just now. Click Buy Credits again to continue anyway — your details on this page will be lost.'
					);
					errorDiv.hidden = false;
					errorDiv.scrollIntoView( {
						behavior: 'smooth',
						block: 'center',
					} );
				}
				return;
			}

			const step = link.closest( '.listora-submission__step' )?.dataset
				?.step;

			// Where checkout should send them back to.
			const back = new URL( window.location.href );
			back.searchParams.delete( 'listora_step' );
			if ( listingId ) {
				back.searchParams.set( 'edit', String( listingId ) );
			}
			if ( step ) {
				back.searchParams.set( 'listora_step', step );
			}

			const target = new URL( destination, window.location.origin );
			if ( listingId ) {
				target.searchParams.set( 'listora_return', back.toString() );
			}

			window.location.assign( target.toString() );
		} );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initBuyCreditsHandoff );
} else {
	initBuyCreditsHandoff();
}

/**
 * Resume the wizard on the step named by `?listora_step=`.
 *
 * The other half of the handoff above: without it a member returning from
 * checkout lands on step one of their own restored listing and has to click
 * through every step to reach the plan they went to pay for.
 *
 * Unknown or absent step names are ignored, so a stale or hand-edited link
 * degrades to normal behaviour rather than an empty wizard.
 */
function initStepResume() {
	const wanted = new URLSearchParams( window.location.search ).get(
		'listora_step'
	);
	if ( ! wanted ) return;

	document.querySelectorAll( '.listora-submission' ).forEach( ( form ) => {
		const steps = Array.from(
			form.querySelectorAll( '.listora-submission__step' )
		);
		const idx = steps.findIndex( ( step ) => step.dataset.step === wanted );
		if ( idx < 0 ) return;

		// Returning to an existing listing renders single-form layout, where
		// every step is stacked and visible at once — hiding all but one there
		// would break the page. The member still needs taking to the place they
		// left, so scroll instead of switching. Handling only the wizard case
		// silently did nothing on the exact path this feature exists for, since
		// coming back from checkout is always an edit.
		if ( form.classList.contains( 'listora-submission--single-form' ) ) {
			steps[ idx ].scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} );
			return;
		}

		showStepAt( form, idx );
	} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initStepResume );
} else {
	initStepResume();
}

/**
 * Initialize map pickers on any details step that is already visible on load.
 *
 * In wizard mode `initMapPickers()` runs when the user navigates forward onto
 * the `details` step (see `nextSubmissionStep`). In single-form layout mode
 * (the dashboard inline add form, `layoutMode="single-form"`) every step is
 * rendered visible at once and no step navigation ever fires, so the map would
 * otherwise never initialize. Init each `details` step that is currently
 * visible (`offsetParent !== null`); steps hidden in wizard mode have
 * `offsetParent === null` and are skipped. The double-init guard inside
 * `initMapPickers()` keeps this safe alongside the wizard call path.
 */
function initVisibleMapPickers() {
	document
		.querySelectorAll( '.listora-submission__step[data-step="details"]' )
		.forEach( ( step ) => {
			if ( step.offsetParent !== null ) {
				initMapPickers( step );
			}
		} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initVisibleMapPickers );
} else {
	initVisibleMapPickers();
}

/**
 * Set navigation button state for every submission form on load.
 *
 * Single-form needs the inverse of the markup defaults (Continue hidden,
 * Submit shown), and the wizard's first step can be the Type step, where Save
 * Draft must not show. Both come from `updateNavButtons`, so
 * the load state and every later step change share one rule.
 */
function initSingleFormNav() {
	document
		.querySelectorAll( '.listora-submission' )
		.forEach( ( form ) => {
			const steps = form.querySelectorAll( '.listora-submission__step' );
			updateNavButtons( form, 0, steps.length );
		} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initSingleFormNav );
} else {
	initSingleFormNav();
}

/**
 * Populate + live-update the "Preview Your Listing" panel in single-form layout.
 *
 * In wizard mode `buildPreview()` is driven by the Back/Continue step-navigation
 * (the only callers, at lines ~75 / ~133). Single-form layout (the dashboard
 * inline add/edit, `layoutMode="single-form"`) hides that navigation, so the
 * preview was never built and the owner just saw the placeholder
 * ("Preview will appear here after filling in the form.").
 *
 * This mirrors initSingleFormNav / initVisibleMapPickers: build once on load so
 * edit mode shows the listing's current values immediately, then keep the panel
 * in sync as the owner types (debounced so we rebuild after they pause, not on
 * every keystroke). Non-technical owners get the live, reassuring preview the
 * wizard already provides.
 */
function initSingleFormPreview() {
	document
		.querySelectorAll( '.listora-submission--single-form' )
		.forEach( ( form ) => {
			if ( ! form.querySelector( '#listora-preview-content' ) ) {
				return;
			}
			// Initial paint (covers edit mode with pre-filled values).
			buildPreview( form );

			// Live updates, debounced so a fast typist doesn't trigger a
			// rebuild per character.
			let previewTimer = null;
			const schedulePreview = () => {
				if ( previewTimer ) {
					clearTimeout( previewTimer );
				}
				previewTimer = setTimeout( () => buildPreview( form ), 250 );
			};
			form.addEventListener( 'input', schedulePreview );
			form.addEventListener( 'change', schedulePreview );
		} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', initSingleFormPreview );
} else {
	initSingleFormPreview();
}

/**
 * Render the duplicate-review step inside the submission block.
 *
 * Builds (or reuses) a `.listora-submission__duplicate-review` panel with one
 * card per duplicate (capped at 5, with "+ N more" overflow), a confirm
 * checkbox, an explanation textarea, and Cancel / Submit Anyway buttons.
 *
 * @param {HTMLElement} form       The `.listora-submission` block root.
 * @param {Array}       duplicates Array of `{ id, title, url, similarity, distance? }`.
 */
function showDuplicateReviewStep( form, duplicates ) {
	const formEl = form.querySelector( '.listora-submission__form' );
	if ( ! formEl ) return;

	let panel = form.querySelector( '.listora-submission__duplicate-review' );
	if ( ! panel ) {
		panel = document.createElement( 'div' );
		panel.className = 'listora-submission__duplicate-review';
		form.appendChild( panel );
	}

	// Edge case: 0 duplicates returned. Fall back to the generic error path
	// instead of showing an empty review step.
	if ( ! Array.isArray( duplicates ) || duplicates.length === 0 ) {
		panel.hidden = true;
		const errorDiv = form.querySelector( '.listora-submission__error' );
		if ( errorDiv ) {
			errorDiv.hidden = false;
			const p = errorDiv.querySelector( 'p' );
			if ( p ) p.textContent = t( 'duplicateNoDetails', 'This title looks like a listing that already exists. Change the title and try again.' );
		}
		return;
	}

	const visible = duplicates.slice( 0, 5 );
	const overflow = Math.max( 0, duplicates.length - visible.length );

	// Reset panel children safely without innerHTML.
	while ( panel.firstChild ) {
		panel.removeChild( panel.firstChild );
	}

	const heading = document.createElement( 'h2' );
	heading.className = 'listora-submission__duplicate-review-heading';
	heading.textContent = t( 'jsDuplicateTitle', 'We found similar listings — is yours different?' );
	panel.appendChild( heading );

	const intro = document.createElement( 'p' );
	intro.className = 'listora-submission__duplicate-review-intro';
	intro.textContent = t( 'duplicateIntro', 'These existing listings look similar to what you entered. Please review them before submitting.' );
	panel.appendChild( intro );

	const list = document.createElement( 'ul' );
	list.className = 'listora-submission__duplicate-list';
	visible.forEach( ( dup ) => {
		list.appendChild( buildDuplicateCard( dup ) );
	} );
	panel.appendChild( list );

	if ( overflow > 0 ) {
		const more = document.createElement( 'p' );
		more.className = 'listora-submission__duplicate-more';
		more.textContent = tn( 'similarMore', '+ %s more similar listing not shown.', '+ %s more similar listings not shown.', overflow, overflow );
		panel.appendChild( more );
	}

	const notice = document.createElement( 'p' );
	notice.className = 'listora-submission__duplicate-review-notice';
	notice.textContent = t( 'jsDuplicateNotice', 'If your listing is different from all listings above, you can submit it. We\'ll keep both.' );
	panel.appendChild( notice );

	// Confirm checkbox.
	const confirmField = document.createElement( 'div' );
	confirmField.className = 'listora-submission__field listora-submission__field--checkbox';
	const confirmLabel = document.createElement( 'label' );
	confirmLabel.className = 'listora-submission__checkbox-label';
	const confirmInput = document.createElement( 'input' );
	confirmInput.type = 'checkbox';
	confirmInput.name = 'listora_dup_confirm';
	confirmInput.required = true;
	const confirmText = document.createElement( 'span' );
	confirmText.textContent = ' ' + t( 'jsDuplicateConfirm', 'I confirm this is a different listing, not a duplicate of the above' );
	confirmLabel.appendChild( confirmInput );
	confirmLabel.appendChild( confirmText );
	confirmField.appendChild( confirmLabel );
	panel.appendChild( confirmField );

	// Explanation textarea.
	const explainField = document.createElement( 'div' );
	explainField.className = 'listora-submission__field';
	const explainLabel = document.createElement( 'label' );
	explainLabel.className = 'listora-submission__label';
	explainLabel.textContent = t( 'jsExplainDifferent', 'Briefly explain how it\'s different' );
	const explainHint = document.createElement( 'span' );
	explainHint.className = 'listora-submission__field-hint';
	explainHint.textContent = ' ' + t( 'jsDuplicateHint', '(helps our review team - at least 20 characters)' );
	explainLabel.appendChild( explainHint );
	const explainInput = document.createElement( 'textarea' );
	explainInput.name = 'listora_dup_explanation';
	explainInput.rows = 4;
	explainInput.required = true;
	explainInput.minLength = 20;
	explainInput.className = 'listora-input';
	explainInput.placeholder = t( 'jsDuplicateExample', 'e.g. Same name, but a separate location.' );
	explainField.appendChild( explainLabel );
	explainField.appendChild( explainInput );
	panel.appendChild( explainField );

	// Inline error placeholder.
	const inlineError = document.createElement( 'div' );
	inlineError.className = 'listora-submission__duplicate-review-error';
	inlineError.setAttribute( 'role', 'alert' );
	inlineError.hidden = true;
	panel.appendChild( inlineError );

	// Action buttons.
	const actions = document.createElement( 'div' );
	actions.className = 'listora-submission__duplicate-review-actions';

	const cancelBtn = document.createElement( 'button' );
	cancelBtn.type = 'button';
	cancelBtn.className = 'listora-btn listora-btn--secondary';
	cancelBtn.textContent = t( 'jsDuplicateCancel', 'Cancel — change my listing' );
	cancelBtn.addEventListener( 'click', () => {
		cancelDuplicateReviewImpl( form );
	} );

	const submitBtn = document.createElement( 'button' );
	submitBtn.type = 'button';
	submitBtn.className = 'listora-btn listora-btn--primary';
	submitBtn.textContent = t( 'jsSubmitAnyway', 'Submit anyway' );
	submitBtn.addEventListener( 'click', () => {
		submitAnywayImpl( form );
	} );

	actions.appendChild( cancelBtn );
	actions.appendChild( submitBtn );
	panel.appendChild( actions );

	// Hide the form + nav while showing the review.
	formEl.hidden = true;
	const nav = form.querySelector( '.listora-submission__nav' );
	if ( nav ) nav.hidden = true;
	const errorDiv = form.querySelector( '.listora-submission__error' );
	if ( errorDiv ) errorDiv.hidden = true;

	panel.hidden = false;
	// Make the panel an accessible region with a focusable target so focus
	// can move into it without trapping mouse users.
	panel.setAttribute( 'role', 'region' );
	panel.setAttribute( 'aria-label', t( 'jsDuplicateLabel', 'Duplicate listing review' ) );
	if ( ! panel.hasAttribute( 'tabindex' ) ) panel.setAttribute( 'tabindex', '-1' );
	panel.scrollIntoView( { behavior: 'smooth', block: 'start' } );
	// Defer focus until after scroll so the heading is in view.
	setTimeout( () => panel.focus( { preventScroll: true } ), 200 );

	// ESC key cancels the review. Tracked on the panel so we can detach.
	if ( ! panel._dupEscHandler ) {
		panel._dupEscHandler = ( ev ) => {
			if ( ev.key === 'Escape' && ! panel.hidden ) {
				ev.preventDefault();
				cancelDuplicateReviewImpl( form );
			}
		};
		document.addEventListener( 'keydown', panel._dupEscHandler );
	}
}

/**
 * Build a single duplicate card list item.
 *
 * @param {Object} dup Duplicate descriptor with id/title/url/similarity[/distance].
 * @return {HTMLElement} The `<li>` card.
 */
function buildDuplicateCard( dup ) {
	const li = document.createElement( 'li' );
	li.className = 'listora-submission__duplicate-card';

	const similarity = Math.round( Number( dup.similarity ) || 0 );
	let badgeClass = 'listora-submission__duplicate-badge';
	if ( similarity >= 90 ) {
		badgeClass += ' listora-submission__duplicate-badge--high';
	} else if ( similarity >= 75 ) {
		badgeClass += ' listora-submission__duplicate-badge--medium';
	} else {
		badgeClass += ' listora-submission__duplicate-badge--low';
	}

	const body = document.createElement( 'div' );
	body.className = 'listora-submission__duplicate-card-body';

	const title = document.createElement( 'a' );
	title.className = 'listora-submission__duplicate-title';
	title.href = dup.url || '#';
	title.target = '_blank';
	title.rel = 'noopener noreferrer';
	title.textContent = dup.title || t( 'jsUntitledListing', 'Untitled listing' );
	body.appendChild( title );

	const meta = document.createElement( 'div' );
	meta.className = 'listora-submission__duplicate-meta';

	const badge = document.createElement( 'span' );
	badge.className = badgeClass;
	badge.textContent = similarity + '% match';
	meta.appendChild( badge );

	if ( typeof dup.distance === 'number' && ! Number.isNaN( dup.distance ) ) {
		const distEl = document.createElement( 'span' );
		distEl.className = 'listora-submission__duplicate-distance';
		distEl.textContent = '· ' + dup.distance + 'm away';
		meta.appendChild( distEl );
	}

	body.appendChild( meta );
	li.appendChild( body );

	const viewBtn = document.createElement( 'a' );
	viewBtn.className = 'listora-btn listora-btn--text listora-submission__duplicate-view';
	viewBtn.href = dup.url || '#';
	viewBtn.target = '_blank';
	viewBtn.rel = 'noopener noreferrer';
	viewBtn.textContent = t( 'jsView', 'View' );
	li.appendChild( viewBtn );

	return li;
}

/**
 * Hide the duplicate review panel.
 *
 * @param {HTMLElement} form The `.listora-submission` block root.
 */
function hideDuplicateReviewStep( form ) {
	const panel = form.querySelector( '.listora-submission__duplicate-review' );
	if ( panel ) {
		panel.hidden = true;
		if ( panel._dupEscHandler ) {
			document.removeEventListener( 'keydown', panel._dupEscHandler );
			panel._dupEscHandler = null;
		}
	}
	const nav = form.querySelector( '.listora-submission__nav' );
	if ( nav ) nav.hidden = false;
}

/**
 * Cancel duplicate review — return to step 1.
 *
 * Standalone implementation invoked from the dynamically-built Cancel button.
 *
 * @param {HTMLElement} form The `.listora-submission` block root.
 */
function cancelDuplicateReviewImpl( form ) {
	hideDuplicateReviewStep( form );

	const confirmedInput = form.querySelector( '[name="confirmed_not_duplicate"]' );
	if ( confirmedInput ) confirmedInput.value = '';
	const explanationInput = form.querySelector( '[name="duplicate_explanation"]' );
	if ( explanationInput ) explanationInput.value = '';

	const formEl = form.querySelector( '.listora-submission__form' );
	if ( ! formEl ) return;
	formEl.hidden = false;

	const steps = form.querySelectorAll( '.listora-submission__step' );
	const indicators = form.querySelectorAll( '.listora-submission__step-indicator' );
	const lines = form.querySelectorAll( '.listora-submission__step-line' );

	steps.forEach( ( step, idx ) => {
		step.hidden = idx !== 0;
	} );
	indicators.forEach( ( ind, idx ) => {
		ind.classList.remove( 'is-completed' );
		ind.classList.toggle( 'is-current', idx === 0 );
		if ( idx === 0 ) {
			ind.setAttribute( 'aria-current', 'step' );
		} else {
			ind.removeAttribute( 'aria-current' );
		}
	} );
	const progressbarReset = form.querySelector( '.listora-submission__progress' );
	if ( progressbarReset ) {
		progressbarReset.setAttribute( 'aria-valuenow', '1' );
	}
	lines.forEach( ( line ) => line.classList.remove( 'is-completed' ) );

	updateNavButtons( form, 0, steps.length );
	form.scrollIntoView( { behavior: 'smooth', block: 'start' } );
}

/**
 * Submit anyway — validate confirm + explanation, inject hidden fields, resubmit.
 *
 * @param {HTMLElement} form The `.listora-submission` block root.
 */
function submitAnywayImpl( form ) {
	const reviewStep = form.querySelector( '.listora-submission__duplicate-review' );
	if ( ! reviewStep ) return;

	const confirmCheckbox = reviewStep.querySelector( '[name="listora_dup_confirm"]' );
	const explanationField = reviewStep.querySelector( '[name="listora_dup_explanation"]' );
	const errorEl = reviewStep.querySelector( '.listora-submission__duplicate-review-error' );

	let valid = true;
	const messages = [];

	reviewStep.querySelectorAll( '.listora-submission__field--error' ).forEach( ( f ) => {
		f.classList.remove( 'listora-submission__field--error' );
	} );

	if ( ! confirmCheckbox || ! confirmCheckbox.checked ) {
		valid = false;
		messages.push( t( 'duplicateConfirm', 'Please confirm this is not a duplicate.' ) );
		if ( confirmCheckbox ) {
			confirmCheckbox.closest( '.listora-submission__field' )?.classList.add( 'listora-submission__field--error' );
		}
	}

	const explanation = explanationField ? explanationField.value.trim() : '';
	if ( ! explanation || explanation.length < 20 ) {
		valid = false;
		messages.push( t( 'duplicateExplain', 'Please explain how your listing is different (at least 20 characters).' ) );
		if ( explanationField ) {
			explanationField.closest( '.listora-submission__field' )?.classList.add( 'listora-submission__field--error' );
		}
	}

	if ( ! valid ) {
		if ( errorEl ) {
			errorEl.hidden = false;
			errorEl.textContent = messages.join( ' ' );
		}
		return;
	}
	if ( errorEl ) errorEl.hidden = true;

	const formEl = form.querySelector( '.listora-submission__form' );
	if ( ! formEl ) return;

	let confirmedInput = formEl.querySelector( '[name="confirmed_not_duplicate"]' );
	if ( ! confirmedInput ) {
		confirmedInput = document.createElement( 'input' );
		confirmedInput.type = 'hidden';
		confirmedInput.name = 'confirmed_not_duplicate';
		formEl.appendChild( confirmedInput );
	}
	confirmedInput.value = '1';

	let explanationInput = formEl.querySelector( '[name="duplicate_explanation"]' );
	if ( ! explanationInput ) {
		explanationInput = document.createElement( 'input' );
		explanationInput.type = 'hidden';
		explanationInput.name = 'duplicate_explanation';
		formEl.appendChild( explanationInput );
	}
	explanationInput.value = explanation;

	hideDuplicateReviewStep( form );
	formEl.hidden = false;

	if ( typeof formEl.requestSubmit === 'function' ) {
		formEl.requestSubmit();
	} else {
		formEl.dispatchEvent( new Event( 'submit', { cancelable: true, bubbles: true } ) );
	}
}

/**
 * Render the "Check your email" verification card after a 202 response from
 * the guest-submission flow.
 *
 * Replaces (or hides) the existing success div with a card that explains the
 * next step, exposes a rate-limited "Resend email" button, and a "Wrong email"
 * link that returns the user to step 1 of the wizard.
 *
 * @param {HTMLElement} form     The .listora-submission block root.
 * @param {Object}      response Server payload — { listing_id, email, message }.
 */
function showVerifyEmailCard( form, response ) {
	let card = form.querySelector( '.listora-submission__verify-email' );
	if ( ! card ) {
		card = document.createElement( 'div' );
		card.className = 'listora-submission__verify-email';
		form.appendChild( card );
	}

	while ( card.firstChild ) card.removeChild( card.firstChild );

	const icon = document.createElement( 'div' );
	icon.className = 'listora-submission__verify-icon';
	icon.setAttribute( 'aria-hidden', 'true' );
	icon.textContent = '✓';
	card.appendChild( icon );

	const heading = document.createElement( 'h2' );
	heading.className = 'listora-submission__verify-heading';
	heading.textContent = t( 'jsVerifyTitle', 'Almost there — verify your email' );
	card.appendChild( heading );

	const body = document.createElement( 'p' );
	body.className = 'listora-submission__verify-body';
	const email = ( response && response.email ) ? response.email : 'your inbox';
	body.textContent = tf( 'jsVerifySentTo', 'We sent a verification link to %s. Click the link in the email to publish your listing.', email );
	card.appendChild( body );

	const note = document.createElement( 'p' );
	note.className = 'listora-submission__verify-note';
	note.textContent = t( 'jsVerifyNote', "Didn't get the email? Check your spam folder or click below to resend." );
	card.appendChild( note );

	const actions = document.createElement( 'div' );
	actions.className = 'listora-submission__verify-actions';

	const resendBtn = document.createElement( 'button' );
	resendBtn.type = 'button';
	resendBtn.className = 'listora-btn listora-btn--primary';
	resendBtn.textContent = t( 'jsResendEmail', 'Resend email' );
	resendBtn.addEventListener( 'click', () => handleResend( resendBtn, response, statusEl ) );
	actions.appendChild( resendBtn );

	const editLink = document.createElement( 'a' );
	editLink.href = '#';
	editLink.className = 'listora-submission__verify-edit';
	editLink.textContent = t( 'jsWrongEmail', 'Wrong email? Edit submission' );
	editLink.addEventListener( 'click', ( ev ) => {
		ev.preventDefault();
		window.location.reload();
	} );
	actions.appendChild( editLink );

	card.appendChild( actions );

	const statusEl = document.createElement( 'p' );
	statusEl.className = 'listora-submission__verify-status';
	statusEl.setAttribute( 'role', 'status' );
	statusEl.hidden = true;
	card.appendChild( statusEl );

	card.hidden = false;
	card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
}

/**
 * Handle the "Resend email" click — disabled for 60 seconds after each click.
 *
 * @param {HTMLButtonElement} btn      Resend button.
 * @param {Object}            response Server payload.
 * @param {HTMLElement}       statusEl Status message paragraph.
 */
function handleResend( btn, response, statusEl ) {
	if ( ! response || ! response.listing_id ) return;

	btn.disabled = true;
	const originalLabel = btn.textContent;
	btn.textContent = t( 'jsSending', 'Sending...' );
	if ( statusEl ) {
		statusEl.hidden = true;
	}

	abortableApiFetch( {
		path: '/listora/v1/submission/resend-verification',
		method: 'POST',
		data: {
			listing_id: response.listing_id,
			email: response.email || '',
		},
	} ).then( ( result ) => {
		if ( result && result.sent ) {
			if ( statusEl ) {
				statusEl.hidden = false;
				statusEl.textContent = t( 'jsResendSent', 'A fresh verification email is on its way.' );
			}
			btn.textContent = '✓ Sent';
			startResendCooldown( btn, originalLabel, 60 );
		} else if ( result && result.error === 'rate_limited' ) {
			const retry = result.retry_after || 60;
			if ( statusEl ) {
				statusEl.hidden = false;
				statusEl.textContent = tn( 'jsResendWait', 'Please wait %d second before requesting another email.', 'Please wait %d seconds before requesting another email.', retry, retry );
			}
			btn.textContent = originalLabel;
			startResendCooldown( btn, originalLabel, retry );
		} else {
			if ( statusEl ) {
				statusEl.hidden = false;
				statusEl.textContent = t( 'jsResendFailed', 'Could not send the email. Please try again later.' );
			}
			btn.disabled = false;
			btn.textContent = originalLabel;
		}
	} ).catch( ( err ) => {
		const code = err && err.code;
		const data = err && err.data;
		if ( isAbortError( err ) ) {
			if ( statusEl ) {
				statusEl.hidden = false;
				statusEl.textContent = NETWORK_SLOW_MESSAGE;
			}
			btn.disabled = false;
			btn.textContent = originalLabel;
		} else if ( code === 'rest_invalid_param' || ( data && data.error === 'rate_limited' ) ) {
			const retry = ( data && data.retry_after ) || 60;
			if ( statusEl ) {
				statusEl.hidden = false;
				statusEl.textContent = tn( 'jsResendWait', 'Please wait %d second before requesting another email.', 'Please wait %d seconds before requesting another email.', retry, retry );
			}
			startResendCooldown( btn, originalLabel, retry );
		} else {
			if ( statusEl ) {
				statusEl.hidden = false;
				statusEl.textContent = ( err && err.message ) || 'Could not send the email. Please try again later.';
			}
			btn.disabled = false;
			btn.textContent = originalLabel;
		}
	} );
}

/**
 * Cooldown timer for the resend button.
 *
 * @param {HTMLButtonElement} btn      Button.
 * @param {string}            label    Original label.
 * @param {number}            seconds  Cooldown length in seconds.
 */
function startResendCooldown( btn, label, seconds ) {
	let remaining = Math.max( 1, parseInt( seconds, 10 ) || 60 );
	btn.disabled = true;
	const tick = () => {
		btn.textContent = label + ' (' + remaining + 's)';
		remaining -= 1;
		if ( remaining < 0 ) {
			btn.disabled = false;
			btn.textContent = label;
			return;
		}
		setTimeout( tick, 1000 );
	};
	tick();
}

