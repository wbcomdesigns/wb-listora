---
journey: admin-screens-one-look
group: theme-presentation
actor: admin
mode: browser
plugin: wb-listora
priority: normal
roles: [admin]
covers: [BC-10558240161, BC-10558240288, BC-10558240419, BC-10556182763, BC-10556152917, BC-10546161139]
prerequisites:
  - "Site reachable at $SITE_URL; Free and Pro active; monetization on; an administrator"
estimated_runtime_minutes: 8
last_verified: 2026-12-01
verified_against: free 2.1.3 branch
viewports: [1440]
themes: [one unknown default theme]
site_profile: required
fails_on: []
---

# Every Listora admin screen has one accent, one control size and the Listora header

## Why
Listora buttons were the old WordPress blue while WordPress buttons were the site's admin colour, buttons were 32, 34, 36 or 40 px, seven screens (Listings, five taxonomies, Pricing Plans) had no Listora header, stacked Analytics cards touched, and the WordPress Dashboard widget was unstyled.

## Steps
1. Load each menu screen and each Settings tab at 1440. Measure: every primary button background equals the computed `--wp-admin-theme-color`; buttons are 34 px tall with the token radius; text fields and selects are 40 px with the token radius.
2. Switch the admin colour scheme in the profile and repeat on three screens: the accent follows.
3. Assert every one of the 22 menu screens shows `.listora-page-header`, and that Listings, Pricing Plans and the five taxonomy screens keep Quick Edit, bulk actions and sorting.
4. Analytics Overview and Search: the gaps between stacked cards are 20 px.
5. WordPress Dashboard: the Listora Overview widget shows four tiles and a link, not run-together text.

## Pass / fail
Pass on steps 1 to 5.
