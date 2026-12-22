# Surfaces — behaviour rows

One row per behaviour. A verdict covers every surface in the row.

| Behaviour | Surfaces | file:line | grep that re-verifies |
|---|---|---|---|
| Need response count (display) | /needs/ grid; single need header; REST `GET /listora/v1/needs/{id}` `prepare_need()`; matcher/expire email; My Needs tab | Pro `blocks/needs-grid/render.php:133-143`; `class-need-single-template.php:372`; `class-needs-controller.php` `prepare_need()`; `templates/dashboard/tab-needs.php:58` | `get_counts_for_needs` / `_listora_need_response_count` |
| Need response count (gates) | Post a Need edit banner; My Needs Delete handler; REST PATCH after-quotes; REST DELETE close-vs-trash; admin Needs Quotes column | Pro `templates/blocks/post-need/post-need.php:58`; `class-reverse-listings.php:171` and `:995`; `class-needs-controller.php:767` and `:840` | `META_PREFIX . 'response_count'` / `_listora_need_response_count` |
| Hidden address ("Show on listing page" off, or a plan without Address) | Listing page; REST `/listings/{id}/detail`, `/search`, `/search/map-clusters`; map block; near me, distance sort, location box, keyword search; SEO pages; JSON, GeoJSON and CSV import; Needs matching; nearby duplicate check | `includes/core/class-meta-handler.php` `visible_address()` (the rule); `includes/search/class-search-indexer.php`; `includes/rest/class-listings-controller.php`; Pro `includes/features/class-seo-pages.php` `get_listing_address_line()`, `class-pricing-plans.php` `reindex_if_addresses_hidden()` | `visible_address` / `_listora_address` / `listora_geo` |
