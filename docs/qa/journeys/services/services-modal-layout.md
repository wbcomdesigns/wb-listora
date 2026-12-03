---
journey: services-modal-layout
group: services
actor: customer
mode: browser
plugin: wb-listora
priority: normal
roles: [subscriber]
covers: [BC-10555970778]
prerequisites:
  - "Site reachable at $SITE_URL; a listing owner with a listing whose type offers services; two service categories; two services, one in a category"
estimated_runtime_minutes: 4
last_verified: 2026-12-01
verified_against: free 2.1.3 branch
viewports: [1440]
themes: [one unknown default theme]
site_profile: required
fails_on: []
---

# The Services modal shows one action at a time and one field style

## Why
While the Add Service form was open the header still offered "+ Add Service" 3 px from the close button, Categories was a bordered fieldset unlike every other field, Cancel looked like plain text, and the list showed only title, price and duration.

## Steps
1. My Dashboard > My Listings > Services. Assert the list rows show title, a description summary, category badges, the price as the listing page words it ("From $12", "$25"), and duration.
2. Click Add Service. Assert the header button is gone while the form is open, and the title and the close button are at least 16 px apart.
3. Assert Categories has the label above and the choices in a wrapped row with no border or padding, and Cancel is the secondary button.
4. Cancel. Assert Add Service returns. Edit a service: the header button stays hidden while the form is open.
5. Open the listing page. Assert its service prices read the same as step 1.

## Pass / fail
Pass on steps 1 to 5.
