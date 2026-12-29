/**
 * Fields that show only when another field has a certain answer.
 * Shared by the Add Listing form and the listing editor in wp-admin.
 */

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
export function evaluateConditionals( form ) {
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
export function clearHiddenConditionalFields( formEl ) {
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
