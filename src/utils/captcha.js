/**
 * CAPTCHA fields for a Listora form's REST request.
 *
 * Captcha::render_widget() prints a hidden `listora_captcha_token` and
 * `listora_captcha_provider` into a form, and the endpoint verifies them. The
 * token logic is shared here rather than living in the submission wizard, or
 * the review forms would send no token and every review would be refused while
 * CAPTCHA is on. Every form that renders the widget asks here.
 *
 * reCAPTCHA v3 is executed at submit time; Cloudflare Turnstile and the reCAPTCHA v2
 * checkbox fill the token through their page-level callbacks, installed below.
 */

/**
 * Refresh the form's CAPTCHA token and return the fields to send.
 *
 * @param {HTMLElement} formEl Form (or the element holding the widget).
 * @param {string}      action reCAPTCHA v3 action name.
 * @return {Promise<Object>} `{ listora_captcha_token, listora_captcha_provider }`,
 *                           or `{}` when the form has no CAPTCHA widget.
 */
export async function captchaFields( formEl, action ) {
	const provider = formEl?.querySelector( '[name="listora_captcha_provider"]' )?.value || '';
	const tokenInput = formEl?.querySelector( '[name="listora_captcha_token"]' );
	if ( ! provider || ! tokenInput ) {
		return {};
	}

	if ( 'recaptcha_v3' === provider && window.grecaptcha ) {
		// Captcha::enqueue_scripts() loads api.js?render=SITE_KEY; the key is
		// read back from that tag rather than printed a second time.
		const script = document.querySelector( 'script[src*="recaptcha/api.js?render="]' );
		const siteKey = script?.src.match( /render=([^&]+)/ )?.[ 1 ];
		if ( siteKey ) {
			try {
				await new Promise( ( resolve ) => window.grecaptcha.ready( resolve ) );
				tokenInput.value = await window.grecaptcha.execute( siteKey, { action } );
			} catch {
				// No token: the endpoint answers with its own "verification
				// required" message, which the form shows.
			}
		}
	}

	return {
		listora_captcha_token: tokenInput.value,
		listora_captcha_provider: provider,
	};
}

/**
 * Give the form a fresh CAPTCHA after a request has used its token.
 *
 * Turnstile and reCAPTCHA v2 tokens are single-use: the provider refuses one it
 * has already seen, while the widget still shows Success. Call this after every
 * request that sent the token and may be followed by another (a failed submit,
 * a refused review), so the next request does not resend a spent token.
 * reCAPTCHA v3 needs nothing: captchaFields() executes a new token each time.
 *
 * @param {HTMLElement} formEl Form (or the element holding the widget).
 */
export function resetCaptcha( formEl ) {
	const provider = formEl?.querySelector( '[name="listora_captcha_provider"]' )?.value || '';
	const tokenInput = formEl?.querySelector( '[name="listora_captcha_token"]' );
	if ( ! tokenInput || ( 'cloudflare_turnstile' !== provider && 'recaptcha_v2' !== provider ) ) {
		return;
	}
	tokenInput.value = '';

	try {
		if ( 'cloudflare_turnstile' === provider ) {
			const widget = formEl.querySelector( '.cf-turnstile' );
			if ( widget && window.turnstile ) {
				window.turnstile.reset( widget );
			}
		} else {
			// Implicit render numbers v2 widgets in page order.
			const widget = formEl.querySelector( '.g-recaptcha' );
			const id = Array.from( document.querySelectorAll( '.g-recaptcha' ) ).indexOf( widget );
			if ( id >= 0 && window.grecaptcha?.reset ) {
				window.grecaptcha.reset( id );
			}
		}
	} catch {
		// A widget that cannot reset leaves the token empty; the endpoint then
		// asks for verification and the member solves it again.
	}
}

/**
 * Store a solved widget's token on the forms that use that provider.
 *
 * @param {string} provider Provider value of the widget ('cloudflare_turnstile', 'recaptcha_v2').
 * @param {string} token    Response token, '' when the challenge expired.
 */
function setCaptchaToken( provider, token ) {
	document.querySelectorAll( '[name="listora_captcha_token"]' ).forEach( ( input ) => {
		const field = input.parentElement?.querySelector( '[name="listora_captcha_provider"]' );
		if ( field && provider === field.value ) {
			input.value = token;
		}
	} );
}

if ( typeof window.listoraOnRecaptchaV2Success === 'undefined' ) {
	window.listoraOnRecaptchaV2Success = ( token ) => setCaptchaToken( 'recaptcha_v2', token );
	// An expired checkbox must not submit its stale token.
	window.listoraOnRecaptchaV2Expired = () => setCaptchaToken( 'recaptcha_v2', '' );
}

if ( typeof window.listoraOnTurnstileSuccess === 'undefined' ) {
	/**
	 * Cloudflare Turnstile success callback (data-callback on the widget).
	 *
	 * @param {string} token Turnstile response token.
	 */
	window.listoraOnTurnstileSuccess = ( token ) => setCaptchaToken( 'cloudflare_turnstile', token );
}
