# Search Settings

There is no **Search** tab in **Listora > Settings**. The options that shape search live in four other places. This page lists each one.

![Settings General - admin UI screenshot (1.0.5)](../images/settings-general.webp)

## Listings per page

1. Go to **Listora > Settings > General**.
2. In **Basics**, set **Listings per page**. It can be 1 to 100. The default is 20.
3. Click **Save Changes**.

This is the page size for archive, search and grid views. A **Listing Grid** block can override it with its own **Per Page** value. Leave that empty to follow this setting.

## Distance unit

1. Go to **Listora > Settings > General**.
2. In **Basics**, choose **Kilometers (km)** or **Miles (mi)** under **Distance unit**.
3. Click **Save Changes**.

It sets the unit for the distance shown on listing cards and in search results.

## Default sort

Default sort is set on the block, not in Settings.

1. Open the page with the **Listing Search** block in the block editor and select the block.
2. In the sidebar, open **Search Settings**.
3. Choose **Default Sort**: **Featured** (the default), **Newest**, **Rating**, **Distance** or **Relevance**.
4. Update the page.

Visitors can still change the order with the sort list above the grid. See [Search and Filters](../features/search-and-filters.md).

## Near me radius

Go to **Listora > Settings > General** and set **Near me radius**, from 1 to 500. The default is 5. It uses the distance unit chosen on the same screen.

This is how far a **Near me** search looks at first. Visitors can change it next to the search bar.

## Search index

WB Listora keeps a separate search table so searches stay fast. It updates when a listing is created, edited or deleted. To rebuild it by hand:

1. Go to **Listora > Settings > Advanced**.
2. In **Maintenance**, click **Rebuild Search Index**.

You can also run `wp listora reindex`. Do this after a bulk import or after bulk edits. See [Advanced Settings](advanced-settings.md).

## Search cache

**Search results TTL** is on **Listora > Settings > Advanced**, under **Cache**. It sets how many minutes search results are kept, from 0 to 120. Set it to 0 to turn the cache off.

## What you cannot set

There is no switch for search suggestions. They show as visitors type.

## Related

- [Search and Filters](../features/search-and-filters.md)
- [General Settings](general-settings.md)
- [Advanced Settings](advanced-settings.md)
- [Setup Wizard](../getting-started/setup-wizard.md)
