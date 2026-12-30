# REST API

WB Listora exposes **81 REST routes** under the `listora/v1` namespace, and Pro adds **74** more (155 together). Every one is listed in the [complete endpoint index](#complete-endpoint-index) at the foot of this page. Every customer-facing surface (frontend listing UI, submission wizard, user dashboard, search, reviews, claims, favorites) is REST-driven; AJAX is reserved for admin-only operations (per the plugin's REST-first architecture rule).

**Base URL:** `<your-site>/wp-json/listora/v1/`

**Auth model:**

- **Public** - `GET` reads (listings, search, single listing). No authentication required.
- **Auth** - requires a valid user session (cookies + nonce) OR a [WordPress Application Password](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/).
- **Owner** - only the listing's author (or a user with the listing's edit capability) can modify.
- **Admin** - requires `manage_options` or `manage_listora_settings`.

**Nonce header** for browser clients: `X-WP-Nonce: <wp_create_nonce("wp_rest")>`. Apps using Application Passwords don't need this.

**Response envelope (lists):**

```json
{
"listings": [ /* array of resource objects */ ],
"total": 247,
"pages": 21,
"has_more": true,
"cursor": null,
"next_cursor": 1234
}
```

To walk every listing in `/listings`, start with `cursor=0` and send each `next_cursor` back as `cursor`. Do not switch from `page` to `cursor` halfway: pages are sorted by date, the cursor by ID.

**Error contract:**

```json
{
"code": "listora_invalid_field",
"message": "Field 'price' is required",
"data": { "status": 400 }
}
```

**Short balance and replays:** a priced action the member cannot afford answers `insufficient_credits` with HTTP 402, whichever feature charged it. Replaying a payment event returns 200 with a duplicate flag. The older `listora_rest_unauthorized` code is now `listora_unauthorized`, and `free_background_pipeline_missing` is now `listora_migration_not_started`.

**Permission-denial codes:** since 1.1.0, denied requests return structured codes instead of the generic `rest_forbidden` - `listora_unauthorized` with HTTP **401** when the caller is not authenticated, and `listora_forbidden` with HTTP **403** when an authenticated caller lacks the required capability or ownership. This applies to the Settings + notification-log endpoints (Free) and the Analytics + Photo Reviews endpoints (Pro); ownership failures correctly return 403.

*Generated from `audit/manifest.json`. Re-run `/wp-plugin-onboard --refresh` after non-trivial commits to regenerate.*

## Answers that did not change (since 2.2.0)

App config, listing types, search, listing detail and favorites send an `ETag` header. Send it back as `If-None-Match`; when nothing changed the answer is `304` with no body.

## Listings (12)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET` | `/listora/v1/dashboard/listings` | `logged_in_permissions` | `Dashboard_Controller::get_listings` | User's listings (cursor pagination). Optional `listing_type=<slug>` narrows the list to one listing type; a slug that is not a type on the site returns an empty list, never the unfiltered one. `/dashboard/stats` is deliberately NOT scoped - it reports the member across every type. |
| `GET` | `/listora/v1/listings` | Public | `Listings_Controller::get_items` | List published listings (cursor pagination) |
| `POST` | `/listora/v1/listings/bulk` | Public | `Listings_Controller::get_bulk` | Fetch up to 50 listings by ID (offline cache) |
| `DELETE` | `/listora/v1/listings/{id}` | `delete_listing_permissions` | `Listings_Controller::delete_listing` | Owner soft-delete |
| `POST` | `/listora/v1/listings/{id}/deactivate` | `deactivate_listing_permissions` | `Listings_Controller::deactivate_listing` | Owner hides their listing from the directory (sets listor… |
| `GET` | `/listora/v1/listings/{id}/detail` | Public | `Listings_Controller::get_listing` | Single listing detail (card or full). Carries `owner: { name, url }` - the public "Listed by" name. The key is ABSENT, not null, when the Show Who Listed It feature is off. List and card payloads omit it deliberately, to avoid a user lookup per row. `fields` lists the listing page's rows as text ready to show: `key`, `label`, `value`, `type`, `url` (links, phones, emails, files, videos; else empty) and `group` (the tab's label). `actions` lists what a visitor can do, main action first: `key`, `label`, `url`, `kind` (`external`, `phone` or `email`), and `in_person` on `tickets` and `enroll`. `meta` stays raw. A rejected listing, which only its owner and moderators can read, has `rejection_reason` (empty when none was given). |
| `POST` | `/listora/v1/listings/{id}/feature` | `feature_listing_permissions` | `Listings_Controller::feature_listing` | Upgrade listing to Featured |
| `GET` | `/listora/v1/listings/{id}/related` | Public | `Listings_Controller::get_related` | Related listings |
| `POST` | `/listora/v1/listings/{id}/renew` | `renew_listing_permissions` | `Listings_Controller::renew_listing` | Renew expired listing |
| `GET` | `/listora/v1/listings/{id}/renewal-quote` | `renew_listing_permissions` | `Listings_Controller::get_renewal_quote` | Renewal pricing/status |
| `GET, POST` | `/listora/v1/listings/{listing_id}/services` | `__return_true / create_service_permissions` | `Services_Controller::get_listing_services / create_service` | Listing services list/create |
| `POST` | `/listora/v1/listings/{listing_id}/services/reorder` | `create_service_permissions` | `Services_Controller::reorder_services` | Reorder services |

## Listings - Lifecycle (1)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `POST` | `/listora/v1/listings/{id}/reactivate` | `reactivate_listing_permissions` | `Listings_Controller::reactivate_listing` | Owner restores a deactivated listing back to its prior pu… |

## Listings - Moderation (1)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `POST` | `/listora/v1/listings/bulk-moderate` | Owner | `WBListora\REST\Listings_Controller::bulk_moderate` | Bulk moderation - approve/reject/feature/unfeature/trash … |

## Moderation queues and members (5)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET` | `/listora/v1/reviews` | `moderate_listora_reviews` | `Moderation_Controller::get_review_queue` | Review queue: `status`, `reported`, `rating`, `reply`, `listing_type`, `search`, paged |
| `GET` | `/listora/v1/listings/reports` | `edit_others_listora_listings` | `Moderation_Controller::get_listing_reports` | Reported listings and their reports; `listing_id`, paged |
| `DELETE` | `/listora/v1/listings/{id}/reports` | the same + `edit_post` | `Moderation_Controller::clear_listing_reports` | Clear a listing's reports |
| `GET` | `/listora/v1/members/suspended` | Users screen moderators | `Moderation_Controller::get_suspended` | Suspended members, paged |
| `POST`, `DELETE` | `/listora/v1/members/{user_id}/suspension` | the same; not yourself or a moderator | `Moderation_Controller::suspend` / `reinstate` | Suspend (`reason`) or reinstate |

## Listings - Contact and leads (3)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `POST` | `/listora/v1/listings/(?P<id>[\d]+)/contact-form` | Public with the per-listing nonce, or an authenticated app | `WBListora\Contact_Form::handle_submit` | The listing contact form (name, email, optional phone, message). Saves a lead and emails the owner. A guest in an app sends the `contact_token` from `/listings/{id}/detail` as `_wpnonce` (since 2.2.0). 3 per sender per hour, 20 per listing per day. |
| `GET` | `/listora/v1/leads` | Logged in | `WBListora\REST\Leads_Controller::get_items` | Leads the caller's listings received (all leads for `manage_listora_settings`). Filters `listing_id`, `search`, `after`, `before`; `page`, `per_page`; `X-WP-Total` headers. |
| `GET, DELETE` | `/listora/v1/leads/{id}` | The listing owner or a site manager | `WBListora\REST\Leads_Controller::get_item / delete_item` | Read or delete one lead; 404 for anyone else. |
| `POST` | `/listora/v1/leads/{id}/reply` | The listing owner or a site manager | `WBListora\REST\Leads_Controller` | Email a reply to the person who wrote (`reply`); Reply-To is the owner. |

## Reviews (5)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET` | `/listora/v1/dashboard/reviews` | `logged_in_permissions` | `Dashboard_Controller::get_reviews` | User's reviews received/written |
| `GET` | `/listora/v1/dashboard/responses` | `dashboard_needs_permissions_check` | `Need_Responses_Controller::get_dashboard_responses` (Pro) | The vendor's own quotes on needs, newest first (`page`, `per_page`) |
| `PUT, DELETE` | `/listora/v1/reviews/{id}` | `update_review_permissions / delete_review_permissions` | `Reviews_Controller::update_review / delete_review` | Update/delete review |
| `POST` | `/listora/v1/reviews/{id}/helpful` | `logged_in_permissions` | `Reviews_Controller::vote_helpful` | Helpful vote |
| `POST` | `/listora/v1/reviews/{id}/reply` | `owner_reply_permissions` | `Reviews_Controller::owner_reply` | Listing owner reply. Approved reviews only - 403 `listora_review_not_approved` otherwise |
| `POST` | `/listora/v1/reviews/{id}/report` | `logged_in_permissions` | `Reviews_Controller::report_review` | Report inappropriate review |

## Reviews (per-listing) (1)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET, POST` | `/listora/v1/listings/{listing_id}/reviews` | Auth | `Reviews_Controller::get_listing_reviews / create_review` | List reviews / submit new review. `hidden_total` counts reviews in the rating that a block hides from this member. A title is required, up to 500 characters. The text holds up to 5,000 characters (filter `wb_listora_review_max_length`). The list sends `viewer_review`: the signed-in member's own review here as `{ id, status }` (`approved`, `pending` or `rejected`), or `null` when they have none. With one, a new review is refused with 409. Each review sends `author_exists`: `false` when the author's account was deleted or erased, so there is nobody to block. It also sends `user_voted`: `true` when the signed-in member already marked that review helpful, `false` for a guest |

## Search (2)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET` | `/listora/v1/search` | Public | `Search_Controller::search` | Filtered/geo/fulltext/facet search. Each listing carries `card_fields`, the website card's rows as text ready to show: `key`, `label`, `value`, `aria_label` (spoken text for a range, else empty). `/listings`, `/listings/{id}/related` and `/favorites` carry the same key. Related and favourites also carry `price`, the listing's price as its card shows it, empty when there is none or it is hidden. They also carry `hours`, `timezone`, `is_verified`, `is_favorited` and, with Pro, `badges`, the same as in `/search`. `price_asc` puts listings without a price last |
| `GET` | `/listora/v1/search/suggest` | Public | `Search_Controller::suggest` | Autocomplete suggestions. A category or location is offered only when it, or one below it, holds a published listing |

## Submission (3)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `POST` | `/listora/v1/media` | `submit_listora_listing`, `upload_files` or owns a listing | `Media_Controller::upload` | Upload one listing photo (multipart field `file`; JPEG, PNG, WebP or GIF). Returns the `/wp/v2/media` attachment shape with status 201. Since 2.1.2. |
| `POST` | `/listora/v1/submission/resend-verification` | Public | `Submission_Controller::resend_verification_endpoint` | Resend email verification. _Deprecated in 1.3.0 with guest submission; submission now requires a logged-in account, so this endpoint is no longer used._ |
| `GET` | `/listora/v1/submission/verify` | Public | `Submission_Controller::verify_endpoint` | REST mirror of email verify URL. _Deprecated in 1.3.0 with guest submission; submission now requires a logged-in account, so this endpoint is no longer used._ |

## Claims (3)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET, POST` | `/listora/v1/claims` | `admin_permissions / logged_in_permissions` | `Claims_Controller::get_claims / submit_claim` | List all claims (admin) / submit claim |
| `PUT, DELETE` | `/listora/v1/claims/{id}` | `admin_permissions` | `Claims_Controller::update_claim / delete_claim` | Approve/reject claim / delete a claim request |
| `GET` | `/listora/v1/dashboard/responses` | `dashboard_needs_permissions_check` |
| `GET` | `/listora/v1/dashboard/claims` | `logged_in_permissions` | `Dashboard_Controller::get_my_claims` | User's claim requests |

## Favorites (2)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET, POST` | `/listora/v1/favorites` | `logged_in_permissions` | `Favorites_Controller::get_favorites / add_favorite` | List/add favorites |
| `DELETE` | `/listora/v1/favorites/{listing_id}` | `logged_in_permissions` | `Favorites_Controller::remove_favorite` | Remove favorite |

## Services (1)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET, PUT, DELETE` | `/listora/v1/services/{id}` | `scoped` | `Services_Controller::get_service / update_service / delete_service` | CRUD single service |

## User Dashboard (4)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET` | `/listora/v1/dashboard/notifications` | `logged_in_permissions` | `Dashboard_Controller::get_notifications` | In-app notifications, in pages (`page`, `per_page` up to 50, since 2.2.0). A `listing_rejected` row has `rejection_reason` |
| `PUT` | `/listora/v1/dashboard/notifications/read` | `logged_in_permissions` | `Dashboard_Controller::mark_notifications_read` | Mark notifications read |
| `GET, PUT` | `/listora/v1/dashboard/profile` | `logged_in_permissions` | `Dashboard_Controller::get_profile / update_profile` | Dashboard profile (name, bio). `notification_events` lists the `key` and `name` of each email the member can switch off; a kind the site turned off is left out (since 2.2.0). `deactivated` says whether the member deactivated their account (since 2.3.0) |
| `GET` | `/listora/v1/dashboard/stats` | `logged_in_permissions` | `Dashboard_Controller::get_stats` | User dashboard stats (60s transient) |

## Listing Types (4)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET, POST` | `/listora/v1/listing-types` | `__return_true / create_item_permissions_check` | `Listing_Types_Controller::get_items / create_item` | List/create listing types |
| `GET, PUT, DELETE` | `/listora/v1/listing-types/{slug}` | `scoped` | `Listing_Types_Controller::get_item / update_item / delete_item` | CRUD single listing type |
| `GET` | `/listora/v1/listing-types/{slug}/categories` | Public | `Listing_Types_Controller::get_categories` | Categories scoped to a listing type |
| `GET` | `/listora/v1/listing-types/{slug}/fields` | Public | `Listing_Types_Controller::get_fields` | Type fields schema |

## Settings (9)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET, PUT, DELETE` | `/listora/v1/settings` | Admin | `Settings_Controller::get_all_settings / update_settings / reset_settings` | Plugin settings CRUD. PUT saves nothing and answers 400 when a key is not a setting (`listora_unknown_setting`) or a value is not one of a setting's choices (`listora_invalid_setting`). |
| `GET` | `/listora/v1/settings/app-config` | Public | `Settings_Controller::get_app_config` | Public bootstrap config (app/frontend). `report_reasons.listing` and `report_reasons.review` list the reasons the two report routes accept, `branding.app_name` is the site title as plain text (since 2.2.0), `branding.site_icon_url` is the Site Icon (512 px); `logo_light_url` is the owner's own logo from Pro White Label when set, else the theme's Custom Logo; `logo_dark_url` is empty with the owner's own logo, else the active theme's dark-mode logo; each is empty when unset (since 2.3.1; another theme supplies its dark logo through `wb_listora_app_dark_logo_url`), `auth.password` is false when the site switched off sign-in with a WordPress password, and `limits` gives the longest `review_title`, `review_content`, `display_name` and `bio` in characters (both since 2.3.1) |
| `GET` | `/listora/v1/settings/export` | Admin | `Settings_Controller::export_settings` | Export settings JSON |
| `POST` | `/listora/v1/settings/import` | Admin | `Settings_Controller::import_settings` | Import settings JSON |
| `GET` | `/listora/v1/settings/maps` | Public | `Settings_Controller::get_map_settings` | Public map config |
| `GET, DELETE` | `/listora/v1/settings/notifications/log` | Admin | `Settings_Controller::get_notification_log / clear_notification_log` | View/clear notification log |
| `GET` | `/listora/v1/settings/notifications/log/export` | Admin | `Settings_Controller::export_notification_log` | Download notification log as CSV/JSON for archiving |
| `POST` | `/listora/v1/settings/notifications/log/retention` | Admin | `Settings_Controller::set_notification_retention` | Set notification log retention policy (days) |
| `GET` | `/listora/v1/settings/notifications/preview` | Admin | `Settings_Controller::preview_notification` | One email as it would be sent, with sample values (`event_key`); nothing is mailed or logged |
| `POST` | `/listora/v1/settings/notifications/test` | Admin | `Settings_Controller::send_test_notification` | Send test notification email |

## Miscellaneous (8)

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `GET` | `/listora/v1/export/csv` | Admin | `Import_Export_Controller::export_csv` | Export listings CSV |
| `POST` | `/listora/v1/import/csv` | Admin | `Import_Export_Controller::import_csv` | Import CSV |
| `POST` | `/listora/v1/import/geojson` | Admin | `Import_Export_Controller::import_geojson` | Import GeoJSON with geo |
| `POST` | `/listora/v1/import/json` | Admin | `Import_Export_Controller::import_json` | Import JSON |
| `POST` | `/listora/v1/media` | `upload_permissions` | `Media_Controller` | Upload one image (`file`). For members who may add a listing or already own one. The place the photo was taken is removed (since 2.2.0) |
| `POST` | `/listora/v1/submit` | `submit_listing_permissions` | `Submission_Controller::submit_listing` | Frontend listing submission |
| `POST` | `/listora/v1/submit/check-duplicate` | `logged_in_permissions` | `Submission_Controller::check_duplicate_endpoint` | Pre-submit duplicate check |
| `PUT` | `/listora/v1/submit/{id}` | Owner | `Submission_Controller::edit_listing` | Owner edit listing |

## Spaces (BuddyNext showcase) (5)

A member submits a listing they own to a BuddyNext space; the space team approves it before it
appears in that space's Businesses tab. These routes are the partner-facing API: BuddyNext owns
spaces and space roles, so Listora never resolves a `space_id` itself and asks two filters instead
(see the hooks reference). Both default to `false`, so with no BuddyNext installed every route here
is closed.

| Method | Route | Auth | Handler | Purpose |
|---|---|---|---|---|
| `POST` | `/listora/v1/listings/{id}/spaces` | Listing owner | `Space_Listings_Controller::submit` | Submit a listing you own to a space. Lands as `pending`; from the space team (`wb_listora_user_can_moderate_space`) it is added `approved` and fires `wb_listora_listing_approved_in_space` |
| `GET` | `/listora/v1/spaces/{space_id}/listings` | `wb_listora_user_can_view_space` | `Space_Listings_Controller::showcase` | Approved listings for the space. Paginated: `page`, `per_page` (capped at 48), returns `X-WP-Total` / `X-WP-TotalPages` |
| `GET` | `/listora/v1/spaces/{space_id}/listings/pending` | `wb_listora_user_can_moderate_space` | `Space_Listings_Controller::pending` | Moderation queue, newest first  Paginated: `page`, `per_page` (default 20, max 100), with `X-WP-Total` and `X-WP-TotalPages`. |
| `POST` | `/listora/v1/spaces/{space_id}/listings/{id}/approve` | `wb_listora_user_can_moderate_space` | `Space_Listings_Controller::approve` | Approve a pending submission |
| `DELETE` | `/listora/v1/spaces/{space_id}/listings/{id}` | Space team **or** the listing owner | `Space_Listings_Controller::remove` | Reject a submission, take an approved listing down, or withdraw your own |

**Known limits, so an integrator is not surprised:**

- `…/listings/pending` **is paginated** since 1.8.0 - `page` and `per_page` (default 20, max 100),
  with `X-WP-Total` and `X-WP-TotalPages`, the same headers the reviews and favourites routes send.
  Rows are ordered `created_at DESC, listing_id DESC`; the id tiebreaker matters, because several
  submissions in one second would otherwise sort arbitrarily and shuffle between pages.
- There is **no count endpoint**. `Space_Listings_Model::pending_count()` exists but is not exposed,
  so a queue badge currently has to fetch the whole queue to show a number.
- A member may hold at most **5 pending submissions per space** by default; the 6th returns `403`
  with code `listora_too_many_pending`. Tune with `wb_listora_space_pending_submission_limit`.
- `DELETE` fires the same action whether the team rejected the submission or the member withdrew it.
- **PHP reads for an integration on the same site** (2.1.1+, not REST):
  `Space_Listings_Model::for_member( $space_id, $user_id, $per_page, $offset )` returns one member's
  links in a space (`rows` of `listing_id` + `status`, and `total`), by **listing author**, so a
  listing a curator added still counts for its author; published listings only, newest first.
  `Space_Listings_Model::statuses_for( $space_id, $listing_ids )` returns `listing_id => status` for
  up to 500 listings in one query (unlinked ids are absent).

---

---

## Authentication examples

### Cookie + nonce (logged-in browser session)

WordPress core localizes the REST nonce automatically. Read it from `wp.apiFetch` (when using `@wordpress/api-fetch`) or the page's localized `wpApiSettings.nonce`:

```js
// In a block's view.js (uses the apiFetch helper):
import apiFetch from '@wordpress/api-fetch';
const data = await apiFetch( { path: '/listora/v1/listings?per_page=12' } );

// Plain fetch with manual nonce:
const res = await fetch( '/wp-json/listora/v1/favorites', {
method: 'POST',
credentials: 'include',
headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.wpApiSettings.nonce },
body: JSON.stringify( { listing_id: 42 } )
} );
```

### Application Password (apps / scripts)

```bash
# Generate an Application Password under wp-admin → Users → Your Profile → Application Passwords
curl -u "username:xxxx xxxx xxxx xxxx xxxx xxxx" \
-H "Content-Type: application/json" \
-d '{"title":"My Listing","type":"restaurant"}' \
https://yoursite.com/wp-json/listora/v1/submit
```

## Pro endpoints

When **wb-listora-pro** is active, every route below registers under the same `listora/v1` namespace and respects the same auth + nonce + rate-limit rules as Free. Permission per route is annotated as `public` (anyone), `auth` (logged-in only), `cap:foo` (requires that capability), or `pro-toggle` (feature toggle must be on at Settings → Features, where Pro toggles register since 1.1.0).

### Needs (Reverse Listings)

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/needs` | public | Public needs feed (with filters: type, location, status) |
| GET | `/needs/{id}` | public | Single need detail |
| POST | `/needs` | auth | Submit a new need |
| PUT | `/needs/{id}` | auth + owner | Edit a need |
| DELETE | `/needs/{id}` | auth + owner | Delete a need |
| GET | `/needs/matching/{listing_id}` | auth + listing owner | Needs matching a listing's type / location |
| GET | `/dashboard/needs` | auth | "My Needs" + "My Responses" dashboard data |

### Credits & Plans

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/credits/plans` | public | Available pricing plans + entitlements |
| GET | `/credits/credit-packs` | public | Credit packs available for purchase |
| POST | `/credits/purchase-plan` | auth | Purchase / activate a plan (Hold-and-Commit flow) |
| POST | `/credits/admin-add` | `cap:manage_listora_settings` | Manually grant credits to a user |
| GET, POST | `/settings/billing` | `cap:manage_listora_settings` | Receipt business details and checkout settings (billing details asked, tax rate and label, receipt prefix); send `business` and/or `checkout` objects, omitted parts are kept |

### Coupons

| Method | Route | Permission | Purpose |
|---|---|---|---|
| POST | `/coupons/validate` | public | Validate a coupon code (returns discount + eligibility) |
| POST | `/coupons/generate-code` | `cap:manage_listora_settings` | Auto-generate a unique coupon code |

### Badges & Verification

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/listings/{listing_id}/badges` | public | Badges assigned to a listing |
| POST | `/listings/{listing_id}/badges/{badge_id}` | `cap:manage_listora_settings` | Assign a badge |
| DELETE | `/listings/{listing_id}/badges/{badge_id}` | `cap:manage_listora_settings` | Remove a badge |

### Outgoing Webhooks

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/webhooks` | `cap:manage_listora_settings` | List configured outgoing webhooks |
| POST | `/webhooks` | `cap:manage_listora_settings` | Create a webhook |
| GET | `/webhooks/{id}` | `cap:manage_listora_settings` | Get webhook config |
| PUT | `/webhooks/{id}` | `cap:manage_listora_settings` | Update webhook |
| DELETE | `/webhooks/{id}` | `cap:manage_listora_settings` | Delete webhook |
| POST | `/webhooks/{id}/test` | `cap:manage_listora_settings` | Fire a test payload |
| GET | `/webhooks/{id}/log` | `cap:manage_listora_settings` | Recent delivery log |
| POST | `/webhooks/payment` | public + HMAC | Inbound payment webhook receiver (Stripe + PayPal direct + WooCommerce / WooSubscriptions / MemberPress / PMPro / WooMemberships bridges) |

### Moderators

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/moderators` | `cap:manage_listora_moderators` | List configured moderators |
| POST | `/moderators/{user_id}/activate` | `cap:manage_listora_moderators` | Promote a WP user to moderator |
| POST | `/moderators/{user_id}/deactivate` | `cap:manage_listora_moderators` | Demote a moderator |
| GET | `/moderators/{user_id}/queue` | moderator or above | Items assigned to this moderator |
| POST | `/moderators/reassign` | `cap:manage_listora_moderators` | Re-route queue items to a different moderator |
| GET | `/moderators/stats` | moderator or above | Throughput / SLA stats per moderator |

### Migration (Competitor)

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/migration/detect` | `cap:manage_listora_settings` | Detect installed source plugin + row counts |
| GET | `/migration/fields` | `cap:manage_listora_settings` | Source-field schema for the picked source |
| POST | `/migration/preview` | `cap:manage_listora_settings` | Dry-run preview of N rows |
| POST | `/migration/run` | `cap:manage_listora_settings` | Run the migration (batched, queueable) |

### Google Import

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/import/google/search` | `cap:manage_listora_settings` | Google Places text search |
| GET | `/import/google/details` | `cap:manage_listora_settings` | Get Place Details for a `place_id` |
| POST | `/import/google/import` | `cap:manage_listora_settings` | Import a Place as a listing |
| GET | `/import/google/test` | `cap:manage_listora_settings` | Smoke-test the API key |

### Visual / Bulk Import

| Method | Route | Permission | Purpose |
|---|---|---|---|
| POST | `/import/upload` | `cap:manage_listora_settings` | Upload a CSV / JSON file for visual mapping |
| GET | `/import/fields` | `cap:manage_listora_settings` | Auto-detected source fields |
| POST | `/import/preview` | `cap:manage_listora_settings` | Preview rows with the proposed mapping |
| POST | `/import/start` | `cap:manage_listora_settings` | Kick off the batched import |
| GET | `/import/status/{batch_id}` | `cap:manage_listora_settings` | Poll batch progress |
| POST | `/import/cancel/{batch_id}` | `cap:manage_listora_settings` | Abort a running batch |
| GET | `/import/templates` | `cap:manage_listora_settings` | Saved mapping templates |
| GET/PUT/DELETE | `/import/templates/{id}` | `cap:manage_listora_settings` | Manage a saved template |

### Compare Listings

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/compare` | public | Compare 2-4 listings side by side (returns merged data) |
| POST | `/compare/preview` | public | Preview comparison set (used by Quick Compare modal) |

### Services Discovery

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/services/search` | public | Cross-listing service search ("find SEO services near me") |
| POST | `/services/compare` | public | Compare service offerings across multiple listings |

### Audit Log

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/audit-log` | `cap:manage_listora_settings` | Recent audit entries (with filters) |
| GET | `/audit-log/export` | `cap:manage_listora_settings` | CSV export of the current view |
| GET | `/audit-log/stats` | `cap:manage_listora_settings` | Per-actor / per-event aggregates |

### Analytics

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/analytics/overview` | `cap:manage_listora_settings` | Site-wide views / clicks / submissions over time |
| GET | `/analytics/listing/{id}` | listing owner or admin | Per-listing analytics |
| POST | `/analytics/track` | public | Record a `view` (apps only; the website counts its own page loads), `phone_click`, `website_click`, `email_click`, `direction_click`, `favorite` or `share`. A guest sends the listing's `track_token` as `analytics_nonce` |

### Saved Searches

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/saved-searches` | auth | List my saved searches |
| POST | `/saved-searches` | auth | Save the current search |
| PUT | `/saved-searches/{id}` | auth + owner | Rename or update frequency |
| DELETE | `/saved-searches/{id}` | auth + owner | Delete |

### Phone notifications

For the Listora app, since 2.2.0. The app config sends `features.native_push: true` when the site has these routes.

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | `/account/delete` | auth | Where the member's own deletion stands: `status` (`none`, `pending` until the email link is opened, `scheduled` while the account is paused, `deleting` once it started), `delete_after` (UTC), `delete_after_label`, `can_cancel` and `message` |
| POST | `/account/delete` | auth | Ask to delete the account. Body: `confirm` = `DELETE` and the account `password` (not needed for an account with no password). Emails a confirmation link; opening it pauses the account for 7 days (filter `wb_listora_account_delete_wait`), then everything the member posted is deleted in small background steps and the account goes. Administrators get 403 |
| POST | `/account/delete/cancel` | auth | Cancel before the deleting starts: the account and everything in it come back. 409 once deleting has started or when there is nothing to cancel |
| DELETE | `/me` | auth | Older app versions: `confirm` = `DELETE`. Files the same request as POST `/account/delete` (the email link is the consent); nothing is deleted at once |
| POST | `/me/push-tokens` | auth | Add this phone. Body: `token`, an Expo push token such as `ExponentPushToken[xxxx]`. Answers 201. The phone moves to this member if someone else used it before. A member keeps the five newest phones |
| DELETE | `/me/push-tokens` | auth | Remove this phone, same `token`. Send it before the member signs out |

### Review photos

| Method | Route | Permission | Purpose |
|---|---|---|---|
| POST | `/reviews/{id}/photos` | the review's author | Add photos to a review, as files in `photos`. The answer has `photos`, `count` and `refused`: the `name` and `message` of each photo that was not saved. 400 when none was saved |

The app config sends `limits.review_photos` (`max`, `max_bytes`, `mime`) to members who may add photos.

### Deprecated Pro contact route

| Method | Route | Permission | Purpose |
|---|---|---|---|
| POST | `/listings/{id}/contact` | public + nonce | Deprecated in 2.0.0, still answers in 2.2.0, removed in a later version: an alias of `/listings/{id}/contact-form` |

## Filters & extensibility

Every endpoint that returns a resource also fires a `wb_listora_rest_prepare_{resource}` filter so Pro / themes / third-party code can inject custom fields without forking the controller:

```php
add_filter( 'wb_listora_rest_prepare_listing', function ( $data, $post, $request ) {
$data['my_field'] = get_post_meta( $post->ID, '_my_field', true );
return $data;
}, 10, 3 );
```

See [Hooks Reference → REST Response Filters](hooks-reference.md) for the full list of `wb_listora_rest_prepare_*` filters.

## Rate limits

Public-write endpoints (`POST /submissions`, `POST /listings/{id}/reviews`, `POST /claims`, `POST /listings/{id}/contact-form`) are rate-limited per user or IP in fixed windows that start at the first request. Every `429` from Listora (Free or Pro) carries a `Retry-After` header and `data.retry_after` in seconds; refused requests do not extend the wait. Add-ons count against the same limiter with `wb_listora_rate_limit( $action )`. Since 1.1.0, when WB Listora Pro is active its **public read-only endpoints** (credit packs, pricing plans, needs feed, comparisons, service search, badges) are also throttled - a per-IP cap of 60 requests/minute that fails open. See [Rate Limiting & Abuse Controls](../features/rate-limiting.md) for the default caps + per-endpoint windows + how to tune.

## Related

- [Hooks Reference](hooks-reference.md) - every action + filter fired by the controllers above.
- [Custom Fields & Field Types](custom-fields.md) - how to define your own field types that REST will accept + serialize.
- [Extending with WB Listora Pro](extending-with-pro.md) - how Pro layers on top.
- [Outgoing Webhooks (Pro)](../features/outgoing-webhooks.md) - push REST events to external systems.

## Complete endpoint index

Generated from the running server (`rest_get_server()->get_routes()`), not from
prose, so it cannot drift from what is actually registered. The curated sections
above explain what the main endpoints are *for*; this is the exhaustive list.

**185 endpoints** on a site with Free + Pro active: 101 registered by Free,
84 by Pro. A Free-only site will not serve the Pro rows.

Regenerate with:

```bash
wp eval 'foreach ( rest_get_server()->get_routes() as $r => $h ) { if ( 0 === strpos( $r, "/listora/v1" ) ) { echo $r, "\n"; } }'
```

### Free (101)

| Method | Route | Permission |
|---|---|---|
| `POST` | `/listora/v1/auth/app-password` | Public |
| `POST, GET` | `/listora/v1/claims` | `logged_in_permissions` |
| `POST, PUT, PATCH` | `/listora/v1/claims/{id}` | `admin_permissions` |
| `GET` | `/listora/v1/dashboard/claims` | `logged_in_permissions` |
| `GET` | `/listora/v1/dashboard/listings` | `logged_in_permissions` |
| `GET` | `/listora/v1/dashboard/notifications` | `logged_in_permissions` |
| `POST, PUT, PATCH` | `/listora/v1/dashboard/notifications/read` | `logged_in_permissions` |
| `GET, POST, PUT, PATCH` | `/listora/v1/dashboard/profile` | `logged_in_permissions` |
| `GET` | `/listora/v1/dashboard/reviews` | `logged_in_permissions` |
| `GET` | `/listora/v1/dashboard/stats` | `logged_in_permissions` |
| `GET` | `/listora/v1/export/csv` | `manage_options_permissions` |
| `GET, POST` | `/listora/v1/favorites` | `logged_in_permissions` |
| `DELETE` | `/listora/v1/favorites/{listing_id}` | `logged_in_permissions` |
| `POST` | `/listora/v1/import/csv` | `manage_options_permissions` |
| `POST` | `/listora/v1/import/geojson` | `manage_options_permissions` |
| `POST` | `/listora/v1/import/json` | `manage_options_permissions` |
| `GET, POST` | `/listora/v1/import/progress/{run_id}` (POST continues a failed background import: CSV, or JSON started with `wb_listora_queue_file_import()`) | `progress_permissions` |
| `POST` | `/listora/v1/import/queue/csv` | `progress_permissions` |
| `GET` | `/listora/v1/leads` | `is_user_logged_in` |
| `GET, DELETE` | `/listora/v1/leads/{id}` | `item_permission` |
| `POST` | `/listora/v1/leads/{id}/reply` | `item_permission` |
| `GET, POST` | `/listora/v1/listing-types` | Public |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/listing-types/{slug}` | Public |
| `GET` | `/listora/v1/listing-types/{slug}/categories` | Public |
| `GET` | `/listora/v1/listing-types/{slug}/fields` | Public |
| `GET, POST` | `/listora/v1/listings` | `get_items_permissions_check` |
| `POST` | `/listora/v1/listings/bulk` | Public |
| `POST` | `/listora/v1/listings/bulk-moderate` | `bulk_moderate_permissions` |
| `GET` | `/listora/v1/listings/reports` | `listing_report_permissions` |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/listings/{id}` | `get_item_permissions_check` |
| `POST` | `/listora/v1/listings/{id}/contact-form` | `check_permission` |
| `POST` | `/listora/v1/listings/{id}/deactivate` | `deactivate_listing_permissions` |
| `GET` | `/listora/v1/listings/{id}/detail` | Public |
| `POST` | `/listora/v1/listings/{id}/feature` | `feature_listing_permissions` |
| `POST` | `/listora/v1/listings/{id}/reactivate` | `reactivate_listing_permissions` |
| `GET` | `/listora/v1/listings/{id}/related` | Public |
| `POST` | `/listora/v1/listings/{id}/renew` | `renew_listing_permissions` |
| `GET` | `/listora/v1/listings/{id}/renewal-quote` | `renew_listing_permissions` |
| `POST` | `/listora/v1/listings/{id}/report` | `report_listing_permissions` |
| `DELETE` | `/listora/v1/listings/{id}/reports` | `clear_report_permissions` |
| `POST` | `/listora/v1/listings/{id}/spaces` | `can_submit` |
| `GET, POST` | `/listora/v1/listings/{listing_id}/reviews` | `read_reviews_permissions` |
| `GET, POST` | `/listora/v1/listings/{listing_id}/services` | Public |
| `POST` | `/listora/v1/listings/{listing_id}/services/reorder` | `create_service_permissions` |
| `GET, POST, DELETE` | `/listora/v1/manage/demo` | `permission` |
| `GET` | `/listora/v1/manage/describe` | `permission` |
| `POST` | `/listora/v1/manage/email-log/{id}/resend` | closure |
| `GET` | `/listora/v1/manage/email-templates` | closure |
| `POST, PUT, PATCH, DELETE` | `/listora/v1/manage/email-templates/{event}` | closure |
| `GET` | `/listora/v1/manage/export/listings` | closure |
| `POST` | `/listora/v1/manage/import/listings` | closure |
| `POST, PUT, PATCH` | `/listora/v1/manage/listings/{id}/author` | closure |
| `POST` | `/listora/v1/manage/listings/{id}/restore` | closure |
| `POST` | `/listora/v1/manage/listings/{id}/verify-email` | closure |
| `POST` | `/listora/v1/manage/menu` | closure |
| `GET, POST` | `/listora/v1/manage/migrations` | closure |
| `GET` | `/listora/v1/manage/migrations/{run_id}` | closure |
| `POST` | `/listora/v1/manage/pages` | closure |
| `POST` | `/listora/v1/manage/reindex` | closure |
| `POST` | `/listora/v1/manage/renewal-reminders` | closure |
| `GET, POST, PUT, PATCH` | `/listora/v1/manage/settings` | `permission` |
| `GET, POST` | `/listora/v1/manage/setup` | `permission` |
| `GET, POST` | `/listora/v1/manage/terms` | closure |
| `POST, PUT, PATCH, DELETE` | `/listora/v1/manage/terms/{id}` | closure |
| `GET, POST` | `/listora/v1/account/delete` | `logged_in_permissions` |
| `POST` | `/listora/v1/account/delete/cancel` | `logged_in_permissions` |
| `DELETE` | `/listora/v1/me` | `logged_in_permissions` |
| `GET, POST` | `/listora/v1/me/blocks` | `logged_in_permissions` |
| `DELETE` | `/listora/v1/me/blocks/{user_id}` | `logged_in_permissions` |
| `POST` | `/listora/v1/me/deactivate` | `logged_in_permissions` |
| `POST` | `/listora/v1/me/reactivate` | `logged_in_permissions` |
| `POST` | `/listora/v1/media` | `upload_permissions` |
| `GET` | `/listora/v1/members/suspended` | `member_permissions` |
| `POST, DELETE` | `/listora/v1/members/{user_id}/suspension` | `target_permissions` |
| `GET` | `/listora/v1/reviews` | `review_permissions` |
| `POST, PUT, PATCH, DELETE` | `/listora/v1/reviews/{id}` | `update_review_permissions` |
| `POST` | `/listora/v1/reviews/{id}/helpful` | `logged_in_permissions` |
| `POST` | `/listora/v1/reviews/{id}/reply` | `owner_reply_permissions` |
| `POST` | `/listora/v1/reviews/{id}/report` | `logged_in_permissions` |
| `GET` | `/listora/v1/search` | Public |
| `GET` | `/listora/v1/search/map-clusters` | Public. At most 500 marks; `total` counts every listing (since 2.2.0) |
| `GET` | `/listora/v1/search/suggest` | Public |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/services/{id}` | Public |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/settings` | `manage_settings_permissions` |
| `GET` | `/listora/v1/settings/app-config` | Public |
| `GET` | `/listora/v1/settings/export` | `manage_settings_permissions` |
| `POST` | `/listora/v1/settings/import` | `manage_settings_permissions` |
| `GET` | `/listora/v1/settings/maps` | Public |
| `GET, DELETE` | `/listora/v1/settings/notifications/log` | `manage_settings_permissions` |
| `GET` | `/listora/v1/settings/notifications/log/export` | `manage_settings_permissions` |
| `POST` | `/listora/v1/settings/notifications/log/retention` | `manage_settings_permissions` |
| `GET` | `/listora/v1/settings/notifications/preview` | `manage_settings_permissions` |
| `POST` | `/listora/v1/settings/notifications/test` | `manage_settings_permissions` |
| `GET` | `/listora/v1/spaces/{space_id}/listings` | `can_view` |
| `GET` | `/listora/v1/spaces/{space_id}/listings/pending` | `can_moderate` |
| `DELETE` | `/listora/v1/spaces/{space_id}/listings/{id}` | `can_remove` |
| `POST` | `/listora/v1/spaces/{space_id}/listings/{id}/approve` | `can_moderate` |
| `POST` | `/listora/v1/submission/resend-verification` | Public |
| `GET` | `/listora/v1/submission/verify` | Public |
| `POST` | `/listora/v1/submit` | `submit_listing_permissions` |
| `POST` | `/listora/v1/submit/check-duplicate` | closure |
| `POST, PUT, PATCH` | `/listora/v1/submit/{id}` | closure |
| `GET` | `/listora/v1/unsubscribe` | Public |

### Pro (84)

| Method | Route | Permission |
|---|---|---|
| `GET` | `/listora/v1/analytics/listing/{id}` | `analytics_permissions` |
| `GET` | `/listora/v1/analytics/overview` | closure |
| `GET` | `/listora/v1/analytics/search` | closure |
| `POST` | `/listora/v1/analytics/track` | `check_track_permission` |
| `GET` | `/listora/v1/audit-log` | `check_audit_log_permission` |
| `GET` | `/listora/v1/audit-log/export` | `check_audit_log_permission` |
| `GET` | `/listora/v1/audit-log/stats` | closure |
| `GET, POST` | `/listora/v1/badges` | closure |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/badges/{id}` | `admin_permission` |
| `GET` | `/listora/v1/compare` | closure |
| `GET` | `/listora/v1/compare/preview` | closure |
| `GET, POST` | `/listora/v1/coupons` | `admin_permissions_check` |
| `POST` | `/listora/v1/coupons/generate-code` | `admin_permissions_check` |
| `POST` | `/listora/v1/coupons/validate` | `wb_listora_require_logged_in` |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/coupons/{id}` | `admin_permissions_check` |
| `GET` | `/listora/v1/coupons/{id}/usage` | `admin_permissions_check` |
| `GET` | `/listora/v1/credit-packs` | closure |
| `GET` | `/listora/v1/credits` | `wb_listora_require_logged_in` |
| `POST` | `/listora/v1/credits/admin-add` | closure |
| `POST` | `/listora/v1/credits/purchase-plan` | `wb_listora_require_logged_in` |
| `GET` | `/listora/v1/credits/receipt/by-token/{token}` | `check_token_receipt_permission` |
| `GET` | `/listora/v1/credits/receipt/{id}` | `wb_listora_require_logged_in` |
| `POST` | `/listora/v1/credits/refund` | closure |
| `GET` | `/listora/v1/dashboard/needs` | `dashboard_needs_permissions_check` |
| `GET` | `/listora/v1/dashboard/responses` | `dashboard_needs_permissions_check` |
| `POST` | `/listora/v1/import/cancel/{batch_id}` | `check_admin` |
| `GET` | `/listora/v1/import/fields` | `check_admin` |
| `GET` | `/listora/v1/import/google/details` | `check_admin_permission` |
| `POST` | `/listora/v1/import/google/import` | `check_admin_permission` |
| `POST` | `/listora/v1/import/google/search` | `check_admin_permission` |
| `POST` | `/listora/v1/import/google/test` | `check_admin_permission` |
| `POST` | `/listora/v1/import/preview` | `check_admin` |
| `POST` | `/listora/v1/import/start` | `check_admin` |
| `GET` | `/listora/v1/import/status/{batch_id}` | `check_admin` |
| `GET, POST` | `/listora/v1/import/templates` | `check_admin` |
| `POST, PUT, PATCH, DELETE` | `/listora/v1/import/templates/{id}` | `check_admin` |
| `POST` | `/listora/v1/import/upload` | `check_admin` |
| `POST` | `/listora/v1/listings/{id}/activate-plan` | `rest_activate_paused_listing_permissions` |
| `POST` | `/listora/v1/listings/{id}/contact` | `check_permission` |
| `POST` | `/listora/v1/listings/{listing_id}/badges` | `admin_permission` |
| `DELETE` | `/listora/v1/listings/{listing_id}/badges/{badge_id}` | `admin_permission` |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/manage/credit-packs` | closure |
| `POST` | `/listora/v1/manage/credit-packs/convert` | closure |
| `POST, DELETE` | `/listora/v1/manage/license` | closure |
| `PUT, PATCH` | `/listora/v1/manage/listings/{id}/verified` | closure |
| `POST, DELETE` | `/listora/v1/manage/moderators/{user_id}` | closure |
| `POST` | `/listora/v1/manage/needs/{id}/moderate` | closure |
| `GET, PUT, PATCH` | `/listora/v1/manage/payments` | closure |
| `GET, POST` | `/listora/v1/manage/plans` | closure |
| `PUT, PATCH` | `/listora/v1/manage/plans/{id}` | closure |
| `GET` | `/listora/v1/manage/transactions` | closure |
| `POST, DELETE` | `/listora/v1/me/push-tokens` | `check_permission` |
| `GET` | `/listora/v1/migration/detect` | `check_admin` |
| `GET` | `/listora/v1/migration/fields` | `check_admin` |
| `POST` | `/listora/v1/migration/preview` | `check_admin` |
| `POST` | `/listora/v1/migration/run` | `check_admin` |
| `GET` | `/listora/v1/migration/status/{run_id}` | `check_admin` |
| `GET` | `/listora/v1/moderators` | closure |
| `POST` | `/listora/v1/moderators/reassign` | closure |
| `GET` | `/listora/v1/moderators/stats` | closure |
| `POST` | `/listora/v1/moderators/{user_id}/activate` | closure |
| `POST` | `/listora/v1/moderators/{user_id}/deactivate` | closure |
| `GET` | `/listora/v1/moderators/{user_id}/queue` | closure |
| `GET, POST` | `/listora/v1/needs` | closure |
| `GET` | `/listora/v1/needs/matching/{listing_id}` | `matching_permissions_check` |
| `GET, POST, PUT, PATCH, DELETE` | `/listora/v1/needs/{id}` | closure |
| `POST` | `/listora/v1/needs/{id}/close` | `close_need_permissions_check` |
| `POST` | `/listora/v1/needs/{id}/respond` | `respond_permissions_check` |
| `GET` | `/listora/v1/needs/{id}/responses` | `get_responses_permissions_check` |
| `POST, PUT, PATCH` | `/listora/v1/needs/{id}/responses/{resp_id}` | `update_response_permissions_check` |
| `GET` | `/listora/v1/plans` | closure |
| `POST` | `/listora/v1/reviews/{id}/photos` | closure |
| `GET, POST` | `/listora/v1/saved-searches` | `wb_listora_require_logged_in` |
| `POST, PUT, PATCH, DELETE` | `/listora/v1/saved-searches/{id}` | `wb_listora_require_logged_in` |
| `GET` | `/listora/v1/services/compare` | closure |
| `GET` | `/listora/v1/services/search` | closure |
| `GET, POST, PUT, PATCH` | `/listora/v1/settings/billing` | `rest_permission` |
| `GET` | `/listora/v1/webhook-deliveries` | `admin_permission` |
| `POST` | `/listora/v1/webhook-deliveries/{id}/retry` | `admin_permission` |
| `GET, POST` | `/listora/v1/webhooks` | `admin_permission` |
| `POST` | `/listora/v1/webhooks/payment` | `verify_auth` |
| `GET, PUT, DELETE` | `/listora/v1/webhooks/{id}` | `admin_permission` |
| `GET` | `/listora/v1/webhooks/{id}/log` | `admin_permission` |
| `POST` | `/listora/v1/webhooks/{id}/test` | `admin_permission` |
