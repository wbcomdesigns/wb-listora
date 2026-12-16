# Programmatic SEO Pages

> **Availability:** Pro only. Requires [WB Listora Pro](../getting-started/activating-pro.md).
Auto-generate hundreds of long-tail SEO landing pages like `/restaurants-in-mumbai/` or `/hotels-in-london/` from your existing listings - fully indexed by Google, with proper meta tags, Schema.org markup, and a sitemap entry. Each page is a real WordPress URL backed by a filtered listing grid, not a JavaScript-only view.

![SEO Pages - auto-generated city/type landing page on the modernized 1.0.5 UI](../images/seo-pages-landing.webp)

## What it is

Most directory sites lose the entire "long-tail search" segment - people who Google *"plumbers in Manchester"* land on a competitor's dedicated city page, not a generic search-result URL. Programmatic SEO Pages closes that gap.

When enabled, WB Listora Pro:

- **Registers rewrite rules** that turn a URL pattern such as `/{type}-in-{location}/` into real WordPress routes that resolve server-side. Only your listing-type slugs match, so an ordinary post such as `/things-to-do-in-leeds/` is left alone.
- **Renders a filtered listing grid inside your active theme** - each page loads through the theme's header, footer, and layout, so generated pages match the rest of your site.
- **Prints the page title, meta description and canonical link** for each type and location combination. When Yoast SEO or Rank Math is active, they print the head tags and receive Listora's title and description through their own filters. Listora then adds only what the SEO plugin left out (description, canonical link, Open Graph and schema), so nothing is printed twice. Open Graph marks each page as `website`, not `article`.
- **Marks thin pages `noindex, follow`** - a page with fewer listings than the minimum you set stays out of search results, whether WordPress, Yoast SEO or Rank Math prints the robots tag.
- **Outputs JSON-LD structured data** (`ItemList` + `BreadcrumbList`) so Google understands the page as a directory listing, not a generic article.
- **Registers a sitemap provider** through `wp_register_sitemap_provider()` so search engines discover every page that meets the minimum.

Why this matters: directory plugins that don't ship this leave thousands of long-tail searches on the table. With it on, the same 500 listings produce hundreds of indexed landing pages.

## How you use it

### As a site owner - enable + configure

1. **Turn the feature on:** WordPress admin → **Listora → Settings → Features** → toggle **Programmatic SEO Pages**. (It is off by default.)
2. **Enable the pages:** Settings → **SEO** tab → tick **Enable programmatic pages**. (Also off by default.)
3. **Choose the URL pattern** on the same tab:
- `/{type}-in-{location}/` → `/hotels-in-london/`
- `/{type}/{location}/` → `/hotels/london/`
- `/find/{type}/{location}/` → `/find/hotels/london/`
4. **Set page-title + meta-description templates** with the placeholders `{type}`, `{location}`, `{count}`, `{site_name}`. Example:
- Title: `Best {type} in {location} ({count} listed) - {site_name}`
- Description: `Browse {count} {type} in {location}. Read reviews, get directions, contact owners directly.`
5. **Save settings.** The rewrite rules refresh on the next page load, and again whenever you add, rename or delete a listing type. There is no need to re-save Permalinks.

### As a marketer - verify discoverability

- Visit one of the generated URLs in an incognito window - confirm the page renders the right listings + title.
- View page source - confirm the `<title>`, `<meta name="description">`, canonical link and JSON-LD `ItemList` are present, and that a page below the minimum carries `noindex, follow`.
- Check `https://yoursite.com/wp-sitemap.xml` (or your SEO plugin's sitemap) - pages that meet the minimum appear automatically.
- Submit the sitemap to Google Search Console; pages typically begin getting impressions within 1-2 weeks.

## Settings & options

| Setting | Location | Default | Notes |
|---|---|---|---|
| Feature toggle | Settings → Features → Programmatic SEO Pages | Off | Required for the rest to take effect. |
| Enable programmatic pages | Settings → SEO | Off | Turning it off removes the pages from rewrites and the sitemap. |
| URL pattern | Settings → SEO → URL Pattern | `/{type}-in-{location}/` | Rules refresh automatically after saving. |
| Minimum listings | Settings → SEO | 3 | Pages with fewer listings are `noindex, follow` and left out of the sitemap. |
| Title template | Settings → SEO → Title Template | `{type} in {location} \| {site_name}` | Supports `{type}`, `{location}`, `{count}`, `{site_name}`. |
| Description template | Settings → SEO → Description Template | (placeholder) | Same placeholders. |
| Sitemap | Settings → SEO | On | Registers with WP core sitemaps; Yoast and Rank Math read it. |

Hook filters available for developers:

- `wb_listora_pro_seo_page_use_theme_template` - return `false` to render the page as a standalone document instead of inside the theme.
- `wb_listora_pro_seo_theme_provides_title` - tell Listora whether your theme already prints the page heading.

## Related

- [Search & Filters](search-and-filters.md) - the same query engine powers SEO Pages results.
- [Listing Types](../getting-started/listing-types.md) - the `{type}` placeholder uses your registered listing types.
- [Developer Reference: Hooks](../developer-guide/hooks-reference.md) - for SEO-page filter hook signatures.
