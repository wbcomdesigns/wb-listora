# Google Maps

> **Availability:** Pro only. Requires [WB Listora Pro](../getting-started/activating-pro.md). Without Pro, maps use the tile source you choose under **Listora > Settings > Maps**. Listora ships no default tile server.

## What it does

WB Listora Pro replaces your Settings > Maps tile source with Google Maps. Every map block on your site - the directory map, the listing detail map, and address fields in the submission form - switches to Google Maps automatically once you add your API key.

![Google Maps - screenshot from the modernized 1.0.5 site](../images/google-maps.webp)

## Why you'd use it

- Google Maps is the map most visitors recognize and trust.
- Marker clustering groups nearby listings into a single bubble, keeping the map readable when many listings are in the same area.
- Google Places autocomplete on address fields helps submitters enter accurate addresses with fewer errors.
- Custom map styles let you match the map's color palette to your brand.

## How to use it

### For site owners (admin steps)

**Step 1: Get a Google Maps API key**

1. Go to the [Google Cloud Console](https://console.cloud.google.com/).
2. Create a project (or select an existing one).
3. Under **APIs & Services → Library**, enable these APIs:
- **Maps JavaScript API** (required for the map blocks)
- **Places API (New)** (address suggestions on the submission form, and [Google Import](import-export.md))
- **Geocoding API** (finds a typed address, and fills the address when the pin is moved)
4. Go to **APIs & Services → Credentials**, click **Create Credentials → API Key**, and copy the key.
5. Restrict the key to your site's domain under **API key restrictions → HTTP referrers**.

**Step 2: Enter the key in WB Listora Pro**

1. Go to **Listora → Settings → Maps**.
2. Under **Map Provider**, choose **Google Maps**.
3. Paste your API key into the **API key** box under **Google Maps API**.
4. Click **Save Changes**.

**Step 3: Verify**

Visit any page with a map block. The map should now show Google Maps tiles instead of your chosen tile source. On the Listing Submission form, the address field lists matching addresses as you type. Press **Enter** or **Find** to look up what you typed.

**Marker clustering:** Clustering is enabled by default. Zoom in on the map to expand clusters into individual markers.

**Custom map styles:** There is no settings box for this. To apply a color style (e.g., a dark map or brand colors), ask your developer to:

1. Generate a style JSON array from [snazzymaps.com](https://snazzymaps.com) or [Google's Map Styling Wizard](https://mapstyle.withgoogle.com/), and save it as `style.json`.
2. Run `wp option update wb_listora_pro_map_styles "$(cat style.json)"`. The style applies to all Google maps on your site.

## Tips

- Restrict your API key to your production domain only. Use a separate unrestricted key for local development.
- Google Maps usage is billed by Google after a monthly free tier. For most directories, the free tier is sufficient - check [Google Maps Platform pricing](https://cloud.google.com/maps-platform/pricing) to estimate costs before going live.
- If you don't need suggestions while typing, you can leave Places API (New) off. Members then type the address, press **Enter** and pick from the matches.
- A key from before March 2025 may have the older **Places API** only. Switch on **Places API (New)** in the same Google project to keep suggestions while typing.
- Google Import works with a key limited to your site's domain, as long as **Places API (New)** is on.
- Google Import returns up to 20 places per search on Places API (New). Pick a business type or a smaller radius, then move the location to find more.
- Marker clustering is handled by the open-source `@googlemaps/markerclusterer` library bundled with Pro - no additional API cost.
- The map provider setting applies globally to all map blocks. You cannot mix Google Maps on one page and another tile source on another.

## Common issues

| Symptom | Fix |
|---------|-----|
| Map shows a gray box with "For development purposes only" watermark | The API key is not entered or is incorrect - check **Listora → Settings → Maps** |
| No address suggestions while typing on the submission form | Enable **Places API (New)** in Google Cloud Console for your key |
| The submission form shows an OpenStreetMap map instead of Google | Google refused the key or one of its services. Enable the three APIs above, and check that billing is on and the key allows your site's address |
| Map loads but markers don't appear | Geocoding may have failed on some listings; re-save those listings to trigger geocoding |
| Custom styles not applying | Validate your style JSON at [jsonlint.com](https://jsonlint.com) - invalid JSON is silently ignored |

## Related features

- [Blocks Overview](blocks-overview.md)
- [Regional Maps: Kakao, Naver, AMap](regional-maps.md)
- [Search and Filters](search-and-filters.md)

## Country and geocoding

Google geocoding passes the country's ISO code, so listings in one country file under a single country term.
