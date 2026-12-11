---
journey: captcha-survives-save-draft
group: submission
actor: customer
mode: browser
plugin: wb-listora
priority: high
roles: [subscriber]
covers: [BC-10591002273]
prerequisites:
  - "Site reachable at $SITE_URL"
  - "Settings > CAPTCHA: Cloudflare Turnstile with test site key 1x00000000000000000000AA and test secret 1x0000000000000000000000000000000AA"
estimated_runtime_minutes: 6
last_verified: 2026-12-11
verified_against: free 2.1.4 branch
viewports: [1280, 390]
themes: [reign]
site_profile: required
fails_on: []
---

# Save Draft never spends the CAPTCHA; Submit after drafts passes

## Why
Turnstile and reCAPTCHA v2 tokens are single-use. Every Save Draft used to verify the token, so the next save or the final Submit resent a spent token and was refused "CAPTCHA verification failed" while the widget still read Success. A member who left after the refused save lost the draft.

## Steps
1. Autologin as the member. Open Add Listing, fill step 1, press Save Draft. Assert "Draft saved", no error box.
2. Change the title, press Save Draft again without reloading. Assert it saves.
3. Finish the wizard and press Submit Listing without reloading. Assert success.
4. New listing: leave a required field empty and Submit. Assert the field error, then watch the widget re-solve (token field filled again). Fill the field and Submit. Assert success.
5. On a listing page, submit a review with no title (refused), then a valid one. Assert the second is accepted.

## Pass / fail
Pass when no step shows "CAPTCHA verification failed". Fail on that message at any step.
