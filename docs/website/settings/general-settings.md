# General Settings

Open **Listora > Settings > General**. The tab holds **Basics**, **What you call listings** and **Listing Lifecycle**.

![Settings General - admin UI screenshot (1.0.5)](../images/settings-general.webp)

## Basics

| Setting | What it does |
|---|---|
| **Listings per page** | How many listings show per page in archive, search and grid views. |
| **Listing URL slug** | The address segment of a single listing, for example `/listing/{slug}/`. Changing it refreshes your permalinks. |
| **Country** | Where your directory is based, filled in by the setup wizard. Leave it blank for a worldwide directory. It does not move the map: where maps start is set under Maps. |
| **City** | Optional. The city your directory serves, if it covers one city. |
| **Currency** | The symbol shown with prices and price ranges on cards and listing pages. |
| **Currency symbol position** | Before the amount ($15) or after it (15,000₩). Applies to the currency chosen above. |
| **Distance unit** | **Kilometers (km)** or **Miles (mi)**, used for the distance on cards and in search results. |

## What you call listings

Use the word your visitors use: Businesses, Jobs, Properties, Places.

![The What you call listings fields in Settings > General](../images/settings-listing-words.webp)

| Setting | What it does |
|---|---|
| **One** | The word for one, as in "Add Listing". |
| **Many** | The word for more than one, as in "My Listings". |

The defaults are Listing and Listings. Clear both fields to go back. **Where it changes** shows sample wording with your saved words: the add button, the member dashboard, the admin menu, search and emails.

Only the words in Listora and Listora Pro change. Page addresses, saved links and stored data stay the same. On a translated site, only text still in English changes.

## Listing Lifecycle

| Setting | What it does |
|---|---|
| **Enable automatic listing expiration** | Off by default, because most directories keep listings for good. Turn it on for classifieds, job posts and other time-bound listings. Listings then unpublish after the default expiration period, and reminder emails go out before they do. |
| **Default expiration** | Days before a new listing expires, when neither its listing type nor its plan (Pro) sets a period. New listings follow this value. Leave it at 0 for listings that never expire. |
| **Renewal window** | How many days before expiry a member can start a renewal. Listings that have already expired can always be renewed. |
| **Renewal duration** | How many days a renewal adds. Set it to 0 to use the default expiration period. With both at 0 the listing never expires. A pricing plan (Pro) can set its own. |
| **Renewal cost** | Credits a renewal costs. Set it to 0 for free renewals. A pricing plan (Pro) can set its own. Shown only with Listora Pro active, since credits charge nothing without it. |

The length of a listing is taken from its plan (Pro) first, then its listing type (set in the [Listing Type editor](../features/type-editor.md)), then **Default expiration**.

## Where other settings live

- **Terms of service** and the mobile app legal links are under **Settings > Advanced**. See [Advanced Settings](advanced-settings.md).
- **Maps** have their own tab. See [Map Settings](map-settings.md).
- **Listing limits per role** are under **Settings > Credits > Limits**. See [Submission Settings](submission-settings.md).
- **Re-run setup** (the Setup Wizard) is under **Settings > Advanced > Setup wizard**.

## One Save Changes per tab

Each settings tab has one **Save Changes** button that saves everything on that tab. If you leave a tab with changes you have not saved, the browser asks you to confirm. **Reset this tab** puts only the current tab back to its defaults, after a confirmation. The tabs are grouped by task (Directory, Monetization, Communication, Advanced). On screens narrower than 1200px the groups become a tab bar across the top.

## Related

- [Installation & Activation](../getting-started/installation.md)
- [Setup Wizard](../getting-started/setup-wizard.md)
- [Submission Settings](submission-settings.md) - the form that uses the terms link
- [Map Settings](map-settings.md) - tile source, also published to connected apps
