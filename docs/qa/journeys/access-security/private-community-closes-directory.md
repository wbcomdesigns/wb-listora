---
journey: private-community-closes-directory
group: access-security
actor: guest
mode: api
plugin: wb-listora
priority: critical
roles: [guest, other, admin]
covers: [content-wall, private-community, login-redirect-back, refused-member-403, bc-10628778116]
prerequisites:
  - "BuddyNext active; its Private Community switch off at the start (option `buddynext_private_community`)"
  - "A published listing ({listing}) and a page with a Listora block (`/listings/`)"
estimated_runtime_minutes: 5
last_verified: 2026-12-22
verified_against: 2.2.0 branch
viewports: [n/a]
themes: [n/a]
site_profile: required
fails_on: 02771954
---

# A private community closes every door to the directory

## Why
BuddyNext closes its own pages and its partners' when an owner turns the community private. Listora offered no answer, so every listing stayed open to anyone. One question (`wb_listora_content_walled()`) now decides for every surface.

## Setup
- Note the switch's value, turn it on, and put it back at the end, also when a step fails.

## Steps

### 1. API as a guest
- **Action**: `GET` `/listora/v1/search`, `/listora/v1/listings/{listing}/detail`, `/listora/v1/listing-types`, `/wp/v2/listings`.
- **Expect**: 401 `listora_login_required` for each, `Cache-Control: no-store`.

### 2. What stays open
- **Action**: `GET /listora/v1/settings/app-config`, `GET /listora/v1/unsubscribe`.
- **Expect**: 200, and the route's own 400 for the missing token. Never `listora_login_required`.

### 3. Pages as a guest
- **Action**: open the listing, `/listings/`, and a type, category and location page.
- **Expect**: 302 to the login page with `redirect_to` set to the page asked for. After signing in, that page opens.

### 4. Copies elsewhere
- **Action**: the listing's `/embed/`, `/?post_type=listora_listing&feed=rss2`, `/wp-sitemap-posts-listora_listing-1.xml`, `/wp-json/wp/v2/search?search=<title>`.
- **Expect**: 401, 401, 404, no results. No listing title in any body.

### 5. Members
- **Action**: the same API calls as `{other}`; then with `buddynext_private_community_can_access` returning false.
- **Expect**: 200; then 403 `listora_login_required` and, on a page, a 403 that says why. Never the login form.

### 6. Switch off
- **Expect**: every address in steps 1, 3 and 4 answers as before.
