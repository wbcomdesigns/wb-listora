---
journey: select-settings-keep-listed-values
group: settings-setup
actor: admin
mode: api
plugin: wb-listora
priority: normal
roles: [admin]
covers: [BC-10558119137]
prerequisites:
  - "Site reachable at $SITE_URL; an administrator with an App Password or a REST nonce"
estimated_runtime_minutes: 3
last_verified: 2026-11-30
verified_against: free 2.1.3 branch
viewports: [1440]
themes: [one unknown default theme]
site_profile: required
fails_on: []
---

# Fixed-choice settings only ever hold a listed value

## Why
`moderation`, `distance_unit`, `map_provider` and `unverified_listings_action` went through `sanitize_text_field()` only, so any string was stored and the plugin then read it as if the screen had offered it.

## Steps
1. `POST /listora/v1/settings` with `moderation=banana`, `distance_unit=parsecs`, `map_provider=nope`, `unverified_listings_action=burn`. Assert each stored value is the default (`manual`, `km`, `osm`, `trash`).
2. POST `moderation=auto_approve`, `distance_unit=mi`, `unverified_listings_action=delete`. Assert each is stored as sent.
3. POST `distance_unit[]=km`. Assert a 4xx or the default, never a 5xx.

## Pass / fail
Pass on steps 1 to 3. Fail when an unlisted string is stored or any step answers 5xx.
