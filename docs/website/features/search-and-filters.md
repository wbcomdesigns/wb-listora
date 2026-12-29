# Search and Filters

> **Availability:** Free + Pro. Keyword search, faceted filters, Near-Me geolocation, and "Search this area" are Free. Pro adds [Advanced Search](advanced-search.md) (custom field filters, saved alerts) and [Infinite Scroll](infinite-scroll.md) on results.

## What it does

WB Listora's search system lets visitors find listings by keyword, type, category, location, and distance. It updates results reactively without reloading the page and supports geo-radius queries so users can find listings near them.

![Search And Filters - screenshot from the modernized 1.0.5 site](../images/search-and-filters.webp)

## Why you'd use it

- Visitors find what they need without scrolling through hundreds of listings.
- Location-based search with "Near Me" geolocation reduces friction on mobile.
- Faceted filters (category, feature, price, rating) let users narrow results in any combination.
- Results stay fast at scale - WB Listora uses a dedicated search index table, not generic WordPress queries.

![Directory landing page - search block + filter sidebar + listing grid on the live model site](../images/directory.webp)

## How to use it

### For site owners (admin steps)

1. Go to **Listora → Settings → General**. In **Basics**, set **Listings per page** (default 20) and **Distance unit** (**Kilometers (km)** or **Miles (mi)**). There is no Search tab. See [Search Settings](../settings/search-settings.md).
2. Add the **Listing Search** block to your directory page. See [Creating Your Directory Page](../getting-started/creating-directory-page.md).
3. Select the **Listing Search** block. Under **Search Settings** in the sidebar, choose **Default Sort** (**Featured**, **Newest**, **Rating**, **Distance** or **Relevance**). You can also switch **Layout** to **Stacked** for a taller, full-width look suited to homepage hero sections.

### For end users (visitor/user-facing)

**Keyword search:** Type any word into the search bar. Autocomplete shows matching listing names. Results search titles, descriptions, custom field values, and service names.

**Location search:** Type an address into the location field, or click **Near Me** to use your device's GPS. Results are filtered by distance from that point.

**Search this area:** Move the map and click **Search this area** to see only the listings in view. The area stays while visitors pick a type or category, sort or change page. A new location, **Near Me** or **Clear All Filters** replaces it.

**Type chips:** The row of chips under the search bar is the type picker. Click **All** or a type (Restaurant, Hotel, and so on) to show only that type. When there are more chips than fit, the row scrolls and arrows appear at its ends. Only types that have published listings get a chip, and a type set to **Draft** is never shown.

**Advanced filters:** Click the filters button to expand the panel. Available filters depend on your listing types:

| Filter | Description |
|--------|-------------|
| Category | Filter by listing category (e.g., Italian, French) |
| Features | Filter by amenity checkboxes (WiFi, Parking, etc.) |
| Price range | Minimum and maximum price slider |
| Rating | Minimum star rating |
| Geo-radius | Distance slider (requires a location to be entered) |
| Date range | Start and end date (for Event listing types only) |

**Links you can share:** The address of a search carries its filters, using names that start with `listora_`, for example `?listora_keyword=pizza&listora_type=restaurant&listora_category=italian&listora_location=boston` and `listora_page=2`. These names no longer clash with a theme or another plugin that uses plain words like `category` or `type` in its own addresses, so a filtered link no longer ends on a "page not found". Older links that use the plain names keep working wherever no other plugin claims those names. Developers can read and build these with `wb_listora_url_arg()` and `wb_listora_url_args()`. REST parameters are unchanged.

**One member's listings:** `?listora_author=12` shows only the listings of the member with that ID. A "By <name>" chip above the results removes the filter and keeps the others. The chip uses the member's public name; when **Owner Name** is off, the member has no published listing, or never chose a public name, it says "By one member". Developers get the address from `wb_listora_get_author_listings_url( $user_id )`, which returns an empty string when there is no directory page or no such member. To switch the filter off on the page and in REST, return false from `wb_listora_search_author_filter_enabled`.

**Type field filters in the address:** once a listing type is chosen (with `listora_type`, or a type pinned on the block), the filterable fields of that type ride the address as `listora_<field key>`, for example `listora_cuisine=italian`. A range field takes `listora_<field key>_min` and `listora_<field key>_max`, and several values are separated by commas. The directory applies them the same way the search API does, so a shared link opens already narrowed. A field that shows only for some categories (**Show this field only when** the Category matches) appears in the panel, and filters, only while such a category is chosen.

**Active filter pills:** Applied filters appear as removable pills below the search bar. Click the × on any pill to remove that filter.

**Sort options:** Use the sort dropdown in the grid toolbar to change order:

- **Featured** (the default)
- **Newest**
- **Highest Rated**
- **Price: Low to High**
- **Price: High to Low**
- **Most Reviewed**
- **A to Z**
- **Nearest** (appears when the results have distances, for example after a location search)

## Tips

- Add the **Listing Map** block alongside the grid to let users see results geographically while filtering - the map updates with the same filters.
- To keep results at the top of the page, select the map block and switch on **Start with the map closed**. Visitors open it with **Show map** beside **Filters**.
- The geo-radius filter only activates once the user enters a location or clicks Near Me. Without a location, the radius slider is hidden.
- For event directories, the date filter is specific to the **Event** listing type. Configure date fields in **Listora → Listing Types → Event**.
- Saved Searches (Pro) let logged-in users save any filter combination and receive email alerts when new matching listings are published. See [Saved Searches](saved-searches.md).
- Re-indexing: if you bulk-import listings and search results don't reflect them, go to **Listora → Settings → Advanced** and click **Rebuild Search Index** under **Maintenance**.

## Common issues

| Symptom | Fix |
|---------|-----|
| Keyword search returns no results | Rebuild the search index: **Listora → Settings → Advanced → Rebuild Search Index** |
| "Near Me" button does nothing | The user's browser must allow location access; HTTPS is required |
| Distance filter not appearing | A location must be entered in the location field first |
| Date filter missing | Confirm the listing type has date fields configured in **Listora → Listing Types** |

## Search by Plus Code

A full Plus Code (Open Location Code, for example `87G7GQ54+J2`) typed into the keyword box is treated as a place: the search lists the listings within one distance unit (1 km or 1 mi, from **Distance unit**) of it instead of matching the text. A code that points somewhere with no listings returns no results. Short codes that need a town ("9G8F+6W Zurich") are not accepted and are searched as plain text.

Each listing's **Location** card shows its own Plus Code, and the listing REST detail carries it as `geo.plus_code`.

## Related features

- [Blocks Overview](blocks-overview.md)
- [Listing Types](../getting-started/listing-types.md)
- [Creating Your Directory Page](../getting-started/creating-directory-page.md)
