# Blocks Overview

> **Availability:** Free + Pro. 11 layout-owning blocks ship in Free (Search, Grid, Card, Map, Detail, Reviews, Submission, Categories, Featured, Calendar, User Dashboard). Pro adds 5 more: Comparison, Needs Grid, Post a Need, Moderator Queue, Credit Purchase.

## What it does

WB Listora provides 11 WordPress blocks built with the Interactivity API. They work in the block editor like any native WordPress block. Combine them on any page to build your directory layout - no coding required.

![Blocks Overview - screenshot from the modernized 1.0.5 site](../images/blocks-overview.webp)

## Why you'd use it

- Every block is reactive: search results update without page reloads.
- Block settings are configured visually in the editor sidebar - no shortcodes.
- All blocks work with any block theme and include responsive controls for desktop, tablet, and mobile.
- Per-instance styling (spacing, shadow, border radius, colors) means each block on each page can look different.

## The 11 blocks

### Listing Search

Renders a command-palette-style search bar. Visitors type a keyword and see autocomplete suggestions immediately. Includes a location field with a **"Near Me"** geolocation button, type chips that scroll with arrows, and an advanced filters panel (category, feature amenities, price range, rating).

**Block settings:** Layout (Horizontal / Stacked), show/hide type chips, show/hide advanced filters.

### Listing Grid

Displays listing cards in a responsive grid. Visitors can switch between **Grid view** (1-6 columns) and **List view** (horizontal cards). A toolbar shows the result count, a view toggle, and a sort dropdown. Pagination uses numbered pages with prev/next links. Skeleton placeholders show during loading.

When nothing matches, the grid says so. It invites visitors to **Add a listing** only while listing submission is on and they are allowed to submit. A grid limited to one listing type says that type has no listings yet.

**Block settings:** Columns (1-6), items per page, default view (grid or list), pre-filter by listing type. The default sort is set on the **Listing Search** block.

### Listing Detail

Used automatically on single listing pages - you don't need to add this block manually. Shows the hero gallery with thumbnails and a **View all photos** viewer, tabbed content (Details, Reviews, Contact), a sidebar with contact info, a **Location** card, business hours and social links, and a related listings section. The **Location** card shows a map with one marker, the address and a **Get directions** button. It appears when the block shows maps and the listing's type has **Map enabled**. At 900px wide or less the sidebar moves below the content. Outputs Schema.org JSON-LD for rich snippets.

![A listing page with Contact owner, Directions, Save, Share and the More menu open](../images/listing-actions.webp)

Since 1.2.0, listings with a business hours field display an **Open now** or **Closed** status badge next to the hours on the detail page. The badge is timezone-aware and handles overnight shifts (e.g., a venue open from 10 PM to 2 AM).

**Actions at the top of the listing page:** **Contact owner** is the main button, shown when the contact form is available to the visitor. Next to it are **Directions** (when the listing has a map position), **Save** and **Share**. **More** holds the occasional ones: **Claim**, **Report** and, with Pro comparison on, **Add to Compare**. Each appears only when it applies, so an owner is not offered Claim or Report on their own listing. On phones, a listing also gets a bar with **Save** and the first two things a visitor can do: the listing type's own action (**Book**, **Get tickets**, **Apply**, **Book appointment** or **Enroll**, when its link is filled in), then **Call**, then **Website**. **Apply** goes away when the job is filled or its deadline has passed, and **Get tickets** when the event is over.

### Listing Reviews

Displays the review summary (average rating, distribution chart), the review list, and the submission form. Includes helpful vote buttons, review reporting, and owner reply. Multi-criteria ratings (Pro) appear on the same block.

### Listing Map

An interactive map with marker clustering. Free uses OpenStreetMap with the tile source you pick in **Settings > Maps**. Pro upgrades this to Google Maps with custom styles. When more listings match than the **Max markers** limit, the map says how many it is showing, for example **Showing 500 of 812 on the map, zoom in to see more**. The **Search on drag** option re-runs the query as the user pans the map.

**Block settings:** Map height, default zoom level, clustering on/off, and **Start with the map closed**. With that on, the page opens without the map and visitors open it with a **Show map** button beside **Filters** (**Hide map** closes it again).

### Listing Submission

The multi-step frontend form for submitting a new listing. Logged-in users select a type, fill in basic info, answer type-specific fields, choose categories, then preview and submit. Includes a pre-submit duplicate check to prevent identical listings.

### User Dashboard

The full user dashboard panel (see [User Dashboard](user-dashboard.md)). Place this block on any page to give logged-in users their management interface.

### Listing Categories

Categories as compact rows with icon, listing count and listing type, busiest first. When there are more categories than the block's **Limit**, a **View all N categories** button opens the full list grouped by listing type. Displays an empty state if no categories exist.

**Block settings:** Listing type, columns, limit, show/hide counts and icons, hide empty categories.

### Listing Featured

A row of featured listings with previous and next arrows and dots when there is more than one page. Useful on homepage sections or category landing pages.

**Block settings:** Listing type, count, columns, sort (Featured, Newest, Rating), title.

### Listing Calendar

A monthly calendar for listings of type **Event**. Shows multi-day and recurring events on the days they cover, links each event to its listing, and adds a month agenda on phones. See [Calendar & Events](calendar-events.md).

### Listing Card

A standalone single-listing card for custom layouts. Use this block when you want to manually highlight a specific listing anywhere on your site - a sidebar, a landing page section, or a blog post. Cards show a **Your listing** tag to the member who owns the listing.

## Layout and visibility

- **Width:** a Listora block follows the content width of the Group it sits in. Return true from the `wb_listora_blocks_ignore_group_width` filter to keep full width.
- **Hide on Desktop, Tablet or Mobile:** every Listora block has these toggles in its Visibility panel. Mobile is under 768px, tablet is 768px to 1024px, desktop is over 1024px.

## Tips

- Combine **Listing Search** + **Listing Grid** + **Listing Map** in a two-column layout for a split search-and-map experience.
- Set both **Listing Search** and **Listing Grid** to **Wide** alignment for a full-width directory page.
- Use **Listing Featured** on your homepage to promote top listings without affecting the main search results.
- Each block has a **Device Visibility** setting - hide the map on mobile to save screen space.
- The **Listing Grid** block's **Listing Type** setting lets you create a page that shows only restaurants, only hotels, etc., without building a custom query.

## Common issues

| Symptom | Fix |
|---------|-----|
| Block not appearing in editor | Verify WB Listora is active under **Plugins** |
| Search results don't update reactively | The page must load the Interactivity API - check that WordPress 6.4+ is installed |
| Map shows no markers | Ensure listings have an address saved; geocoding runs on save |
| Calendar shows no events | Confirm at least one listing is assigned the **Event** type with a future date |

## Related features

- [Search and Filters](search-and-filters.md)
- [Creating Your Directory Page](../getting-started/creating-directory-page.md)
- [Listing Types](../getting-started/listing-types.md)
