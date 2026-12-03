---
journey: contact-form-field-spacing
group: contact-leads
actor: customer
mode: browser
plugin: wb-listora
priority: normal
roles: [subscriber, guest]
covers: [BC-10552270472]
prerequisites:
  - "Site reachable at $SITE_URL; a published listing with its owner; the Contact feature on"
estimated_runtime_minutes: 3
last_verified: 2026-12-01
verified_against: free 2.1.3 branch
viewports: [1440]
themes: [one unknown default theme]
site_profile: required
fails_on: []
---

# The Contact owner form has room between its fields

## Why
The form used the submission wizard's field classes, which are not loaded on a listing page, so labels touched the field above and the button sat 5 px under the message box.

## Steps
1. Open a listing as a member. Scroll to Contact owner. Measure with `getBoundingClientRect`: label of field N+1 minus bottom of field N is at least 12 px, the Send message button is at least 12 px under the textarea, and the card keeps its padding under the button.
2. Send a message. Assert "Your message has been sent to the listing owner." and one lead row.
3. Repeat in the listing sidebar layout and as a guest.

## Pass / fail
Pass on steps 1 to 3. Fail when any gap is under 12 px or sending breaks.
