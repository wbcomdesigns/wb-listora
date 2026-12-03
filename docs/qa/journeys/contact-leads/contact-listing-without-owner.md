---
journey: contact-listing-without-owner
group: contact-leads
actor: customer
mode: api
plugin: wb-listora
priority: normal
roles: [subscriber]
covers: [BC-10558118998]
prerequisites:
  - "Site reachable at $SITE_URL; a published listing whose post_author is a user id that does not exist (set it with $wpdb->update, then clean_post_cache)"
estimated_runtime_minutes: 3
last_verified: 2026-11-30
verified_against: free 2.1.3 branch
viewports: [1440]
themes: [one unknown default theme]
site_profile: required
fails_on: []
---

# Contacting a listing with no owner account is a client error and costs nothing

## Why
A deleted author account left the listing with nobody to receive a message. The contact route answered HTTP 500 and had already used up the sender's hourly allowance and the listing's daily allowance.

## Steps
1. As a logged-in member POST `/listora/v1/listings/{id}/contact-form` with name, email and message. Assert status `409`, code `listora_no_owner`, and a message that reads as a listing state, not a server fault.
2. Send it twice. Assert both are `409` and `wb_listora_window_counter( 'wb_listora_contact_listing_{id}', DAY_IN_SECONDS )['count']` is still `0`.
3. Give the listing a real owner and send again. Assert `200` and one lead row.

## Pass / fail
Pass on steps 1 to 3. Fail on any 5xx or a moved counter.
