---
journey: save-draft-announces-once
group: submission
actor: customer
mode: browser
plugin: wb-listora
priority: high
roles: [subscriber]
covers: [BC-10551512338]
prerequisites:
  - "Site reachable at $SITE_URL; a member with one free listing plan or no Pro"
  - "A temporary mu-plugin that counts `wb_listora_listing_submitted` into an option (delete it after the walk)"
estimated_runtime_minutes: 5
last_verified: 2026-11-30
verified_against: free 2.1.3 branch
viewports: [1440]
themes: [one unknown default theme]
site_profile: required
fails_on: []
---

# Saving a draft does not announce the listing; submitting announces it once

## Why
`wb_listora_listing_submitted` sends the new-listing email, assigns a moderator, writes the audit entry and awards points. A member who pressed Save Draft and then Submit triggered all of it twice.

## Steps
1. Autologin as the member. Open the Add Listing wizard, fill step 1 to 3, press Save Draft. Assert the counter option is still `0`.
2. Reopen the draft from My Listings, finish the wizard, press Submit Listing. Assert the counter is exactly `1`, one "New listing submitted" mail, one audit row.
3. Run the same wizard without Save Draft in one sitting. Assert the counter increased by exactly `1`.

## Pass / fail
Pass when each listing announces once whatever path it took. Fail when Save Draft moves the counter.
