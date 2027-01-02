# Changelog

All notable changes to WB Listora will be documented in this file.

## [2.3.4] - January 2027

- Fix      - On a map popup, the Featured label sits on its own line above the title when the listing has no photo.
- Fix      - A paused listing in My Listings shows the credits it will really cost, with its coupon taken off.
- Fix      - Import: dropdown, radio and multi-select columns are read by the choice's name, such as "High chair, Gluten free choices". A choice the field does not have is named in the import result.
- Fix      - An imported choice stays when the listing is saved again, also for listings imported with an earlier version.
- Fix      - With Reviews off, the directory has no Minimum Rating filter and no Highest Rated or Most Reviewed sorting.
- Fix      - With Saved listings off, the cards under Related Listings have no heart button.
- Fix      - Add Listing no longer asks for a Video URL when the listing type has no Video field.
- Dev      - New filter `wb_listora_paused_plan_cost` ( cost, listing ID, plan ID ) for the price shown on a paused listing.
- Compat   - Released together with WB Listora Pro 2.3.4. Install both updates together.

## [2.3.3] - December 2026

- Improve  - App sign-in says when the mobile app needs WB Listora Pro or an active Pro license, in Settings > Advanced and in the app's sign-in answer.
- Fix      - A listing type stays active after a demo import, even when the setup wizard finishes while the import is still running.
- Fix      - A finished demo import shows the number of listings it imported instead of the size of the demo pack.
- Fix      - Rejecting a listing asks for the reason in an accessible dialog with a labelled field, keyboard support and Escape to cancel, instead of the browser prompt.
- Fix      - A member waiting for their account to be deleted can no longer bring listings back by deactivating and reactivating; Cancel deletion is the way back.
- Fix      - An account deletion can be cancelled until the deleting really starts, also when the site's scheduled tasks run late.
- Fix      - Two helpful votes sent at the same moment by one member count once.
- Fix      - Details in a review report are limited to 1,000 characters and claim proof to 5,000.
- Dev      - Map providers get `addressSearch`, `fillAddressParts` and `useOsm` on the Add Listing picker: the shared address box with its list of matches, and a switch to the OpenStreetMap map when the service refuses the site.
- Compat   - Released together with WB Listora Pro 2.3.3. Install both updates together.

## [2.3.2] - December 2026

- Fix      - App sign-in with a password sends administrators, editors and members with two-factor sign-in (BuddyNext, Two Factor, Wordfence Login Security, WP 2FA) to the website, closes when the app is off or Pro is not licensed, and refuses logins WordPress would rewrite so they cannot dodge the lockout.
- Fix      - App sign-in with a password answers an empty login or password like a wrong password, refuses suspended members, and still applies the per-address limit when the address is unknown.
- Fix      - The app is told whether password sign-in will be answered (it no longer shows a form that always fails), and a two-factor plugin we cannot ask counts as yes.
- Fix      - App sign-in with a password counts only wrong tries against a shared network (30 in 15 minutes) and against a login (5), so members signing in on shared Wi-Fi are no longer locked out.
- Fix      - App sign-in with a password no longer lets a login cookie stand in for the password, and sends members of more two-factor plugins (Solid Security, All-In-One Security, Shield, miniOrange, Loginizer, Wordfence and WP 2FA role requirements) to the website.
- Security - An app key can no longer be turned into a website login, which would skip the second sign-in step.
- Compat   - Released together with WB Listora Pro 2.3.2. Install both updates together.

## [2.3.1] - 2026-12-29

The mobile app shows your logo without extra setup.

- New      - Members can report another member from the app; reports show on the member's profile and in the Users list.
- New      - Administrators are emailed when a member is reported, without naming anyone, and the Users list has a Reported filter.
- New      - The site admin gets an email when a review waits for approval. Switch it off under Settings > Notifications.
- New      - Delete my account waits 7 days: confirming from the email pauses the account and hides its listings (including ones waiting for approval), reviews, quotes and profile, and Cancel deletion brings everything back. A claim by a waiting member can be rejected but not approved.
- New      - The member's dashboard shows the deletion date with a Cancel deletion button, and Listora > Tools > Account deletions lists every member waiting, with Cancel.
- New      - Featured Listings block: a Title field in the editor, in the theme's own heading style, and a switch to hide See all.
- New      - AI tools can count the whole site with the `get-site-overview` ability: listings, reviews, claims and messages. Administrators only.
- New      - A property for rent can say what its price is for: per night, week, month or year.
- New      - The listing details in the REST API say whether the app may open the owner's other listings: not for an account that is deactivated or waiting to be deleted, or a member the viewer has blocked or been blocked by.
- Improve  - The mobile app shows your theme's logo until you set one for the app.
- Improve  - Listing prices and salaries show in full ($6,500) instead of shortened ($6.5K). Developers can shorten them with the `wb_listora_abbreviate_price` filter.
- Improve  - A number on a listing card says what it is, such as Bedrooms: 3.
- Improve  - A member who signed up with Google or Apple can delete their account from the app without a password.
- Improve  - A member's own account deletion removes their listings, reviews with their star ratings, photos, saved listings, claims and reports, in small background steps, then the account. Payment records stay, detached from the account and without their name or email, and messages they sent stay with the listing owner, from a deleted account, without the photos and files they sent in them. The `wb_listora_account_deletion_listing_strategy` filter can return `trash` for the old behavior. A staff member's WordPress posts, pages and products go to the first administrator. Photos they uploaded that no listing holds any more are deleted, and messages they sent while signed out lose their name, email and phone.
- Improve  - A claimed listing goes back to its previous owner, or to the first administrator, when the member who claimed it deletes their account. It stays in the directory with its reviews and what the member wrote on it.
- Improve  - The days of a listing start when it goes live. One waiting for review no longer loses days.
- Improve  - The listing limits tab says that a role left empty uses the default limit.
- Improve  - Deleting a user in wp-admin or WP-CLI clears their Listora data in background steps instead of inside the delete request. A step that fails three times is marked failed in Tools > Scheduled Actions, and an account WordPress could not delete stays paused until the retry finishes it.
- Improve  - Tools > Erase Personal Data keeps contact messages with the listing owner, from a deleted account, instead of deleting them.
- Improve  - A hotel's price on a listing card says "per night".
- Improve  - Each listing in the sample packs has services that suit it.
- Improve  - Settings > Credits > Payments starts with the ways members can pay. The webhook for a custom payment system is last, in its own section, and no longer looks like the one for Stripe or PayPal.
- Improve  - The low balance warning waits for the first purchase, and a credit pack shows the name you gave it.
- Improve  - The Listora menu shows how many listings, reviews and claims wait for a decision.
- Improve  - Getting Started tells the owner when visitors cannot create an account.
- Improve  - Members are asked to accept the Terms of Service only when a terms page is set, and Settings > Submissions links to it.
- Fix      - Setup wizard: a place you typed but did not pick on the map is asked for again instead of being dropped.
- Fix      - Setup wizard: the dot of a chosen option is centered. On a phone, the saved draft notice has no empty gap.
- Fix      - Deleting an account, or erasing personal data, also removes the emails sent to that member, or carrying their address, from the Email Log, and their name, email and address from the credit payment log. A deletion removes their helpful votes too; the totals stay.
- Fix      - Delete my account asks for the account password and pauses the account at once, on the dashboard and in the app; I don't know my password emails a confirmation link instead. Password tries and links are limited per member, the wait email links to Cancel deletion, cancelling emails the member, and an erasure request the site owner filed comes back as it was.
- Fix      - Tools > Erase Personal Data on a member waiting out their own deletion keeps their data and names the date, and the deletion still finishes then. Changing the account email drops a deletion link that was not opened yet.
- Fix      - The mobile app in a web browser can save and re-read on a site without BuddyNext; the site now allows its request headers across origins.
- Fix      - Claim is offered only on listings with no owner: not on one a member listed themselves, on the website, in the app and through the API.
- Fix      - The reason for a rejected listing shows in the owner's dashboard, on the listing and in the app, not only in the email, and an old reason is no longer repeated.
- Fix      - Dark mode: buttons, active tabs and other filled parts are a deep shade of your brand color with white text; they were pale with dark text.
- Fix      - Messages and finished steps on the Add Listing form are readable in dark mode.
- Fix      - The stars to pick in Write a Review are easy to see before you choose, and empty stars in a rating are gray, in light and dark mode.
- Fix      - In the wp-admin listing editor, a field that depends on another answer (such as an event's Repeat Until) appears when that answer is chosen; it stayed hidden.
- Fix      - The setup guide has a margin on both sides on a phone.
- Fix      - The table with listing limits per role is tidy on a phone.
- Fix      - A listing without opening hours reports its own timezone instead of the site's.
- Fix      - A member with no listings left is told when they open Add Listing, not after filling in the form.
- Fix      - After a confirmed payment, the credit history on the page shows it without a reload.
- Fix      - Moving the map pin keeps the street address you typed or saved. It fills the box only when that is empty.
- Fix      - Copy Monday to all days and Copy Monday to weekdays work in the wp-admin listing editor, as on the Add Listing form.
- Fix      - The "finish your listing" reminder is sent 48 hours after a draft was last changed. A draft made over the API or by an AI tool was marked as reminded at once.
- Fix      - The listings API gives a new draft a real `updated_at` date.
- Fix      - A review title or display name that is too long, and an empty review title, are refused with the reason. A long one was reported as saved and then lost.
- Fix      - A review and the owner's reply hold up to 5,000 characters and a member's bio up to 2,000, so one text cannot fill a page.
- Fix      - An empty owner reply is refused. It erased the reply that was there.
- Fix      - Saving a review without changing it no longer tells the listing owner about it again.
- Fix      - A review counts as new from the moment it is approved, so an owner who looked at the notifications while it waited still sees it.
- Fix      - A listing owner gets no notification or email about reviews from a member they blocked.
- Fix      - Deleting an account or erasing personal data removes reviews that still wait for approval. They stayed in the queue as blank reviews.
- Fix      - Deleting an account also removes the reports that member filed on listings and reviews, with the text they typed.
- Fix      - The Blocked Members list and the emails about a review, a reply or a message no longer show a member's login name; they use the name shown on reviews.
- Fix      - Many texts that were still in English are translated in the ten languages the plugin ships.
- Fix      - Erasing personal data covers every review of a member with more than 100 reviews.
- Fix      - A listing whose owner's account is gone no longer shows a contact form that cannot be sent.
- Fix      - When the only reviews are from a blocked member, the page no longer says "No reviews yet" under a rating.
- Fix      - Members can no longer report their own review.
- Fix      - On a phone, the map credit on a listing page goes under the theme's fixed header with the rest of the map.
- Fix      - The Getting Started progress bar fills to the percentage beside it.
- Fix      - Add pages to menu: a classic theme without a menu is told to create one under Appearance, Menus. It was sent to the site editor, which it does not have.
- Fix      - When a limit is reached, the message says how long to wait, such as "You can try again in 42 minutes".
- Fix      - Imports read opening hours, prices and social links written as text ("Daily 8am to 6pm", "$20"). A value that cannot be read, or a price such as 1.250 that can mean two things, is named in the result.
- Fix      - Credits: the same listing sent twice at the same moment is charged once, and a cancelled or refunded hold gives its credits back once.
- Fix      - Credits: a coupon works until the end of its last day in the site's timezone, and receipts show the date in the site's timezone. PayPal checkout does not ask for a shipping address.
- Fix      - A searched map area stays when a visitor picks a type or category, sorts, changes page, reloads or goes back. A new location, Near Me or Clear All Filters replaces it.
- Fix      - Search this area stays in place when pressed, the Location field shows its full outline, and the open features list says "Show fewer".
- Fix      - Google, Kakao, Naver and AMap popups and controls keep their own look on the directory map. Needs WB Listora Pro 2.3.1.
- Fix      - Search this area replaces a Near Me search instead of looking only within its radius.
- Fix      - On plain permalinks, searching the directory or filtering the dashboard stays on the page. A search also keeps other parts of the address, such as a language or campaign tag.
- Fix      - Buy Credits is readable when a member's credits are low, and the low balance warning and the menu number update after a purchase without a reload.
- Fix      - A payment message from Stripe that arrives after the buyer is back is accepted, so Stripe does not switch its messages off.
- Fix      - The listing name in the map popup and the number on a map cluster are readable in dark mode.
- Fix      - The Location field's outline is complete in every theme.
- Fix      - Right-to-left sites load the right-to-left version of each block's styles, and the listing breadcrumb shows one separator.
- Fix      - Right to left: back and forward arrows point the way the page reads, the Featured Listings arrows scroll the right way, and credit amounts and web addresses keep their own order.
- Fix      - The pin on the OpenStreetMap map points at the exact spot; it was 6 pixels beside it.
- Fix      - The Filters panel shows a field with a Category condition only for the matching categories, and a choice in a field that goes away no longer filters.
- Fix      - A rejected listing the member corrects goes back to review and the owner is told; the form shows the reason and says Submit for Review. Buy Credits on that form saves the corrections first.
- Fix      - Submitting without accepting the terms takes the member to the box, and a saved draft no longer warns about unsaved changes.
- Fix      - Setup wizard: clearer map, menu, location and demo import steps.
- Security - The rule that stops suspended and paused members posting also covers API addresses typed in capitals.
- Security - Deleting an account from the app allows five password tries per 15 minutes, and asks for a fresh email confirmation when an earlier request was confirmed for another reason.
- Security - The license library no longer stores the license holder's name and email, and removes them where an older version stored them.
- Dev      - Filter `wb_listora_rejection_note` adds a sentence under a rejection in the email, the dashboard and the edit form.
- Dev      - The listing detail API has `can_contact`, and the reviews API has `hidden_total`, for apps.
- Dev      - Filter `wb_listora_review_max_length` changes the longest review.
- Dev      - App: `auth.password` in the app-config says whether the site allows sign-in with a WordPress password.
- Dev      - App: `limits` in the app-config gives the longest review title, review text, display name and bio, so the app's fields stop where the site would refuse.
- Compat   - Released together with WB Listora Pro 2.3.1. Install both updates together.

## [2.3.0] - 2026-12-24

- New      - A CSV import that failed can be continued for one day. Only the row it stopped at is left out.
- New      - Administrators and their AI tools can set up a directory: read the setup state, run the setup, change any listed setting, and add or remove demo content.
- Improve  - The import page shows an import that is still running, or can be continued, when you come back to it.
- Improve  - A migration runs in the background, so you can close the page.
- Improve  - An import that gives up names the row it stopped at.
- Improve  - Adding demo content says when it stopped with an error, instead of ending with fewer listings.
- Improve  - AI tools export a large directory page by page without loading all of it.
- Improve  - An administrator's AI tools can do what the admin screens do, such as reading messages, replying to visitors and managing webhooks. What sends something needs confirm: true; secrets and private receipt links stay hidden.
- Improve  - More admin work for AI tools: import, export and migrate listings, change an owner, restore a listing, send a renewal reminder, resend an email, and edit email texts, categories, tags, locations and features.
- Improve  - A list asked for by an AI tool answers with 10 rows, or up to 100 when asked, and a link to the admin screen with the rest. The REST API answers as before.
- Improve  - Demo content has its photos in the plugin, so it also works on a site without internet access.
- Improve  - Every input of an ability says what it means. Filter wb_listora_ability_input_texts adds or changes a text.
- Improve  - Shortcodes in a listing's description run only when its author may post unfiltered HTML, as administrators can. Other text, titles included, shows as it was typed.
- Fix      - An import that the server stopped continues at the next row, and no listing is added twice.
- Fix      - A gallery picture that does not answer no longer holds up an import, and a picture that stops it twice is left out.
- Fix      - An export in pages no longer repeats or skips listings that have the same date.
- Fix      - A migration that was interrupted by deactivating the plugin continues when it is started again.
- Fix      - Starting a migration starts it once. Before, one click sent two requests.
- Fix      - A new site gets one Directory, Add Listing and My Dashboard page, and its default types and categories once.
- Fix      - The email about a new listing says it is published when nothing waits for review.
- Fix      - On a phone, the CSV import shows the column names of the file.
- Fix      - The API gives reviews in the dashboard and other member text as typed.
- Fix      - Removing demo content gives each listing type its own features and categories back.
- Fix      - Listora blocks look the same in the block editor as on the site.
- Fix      - A new category, tag, location or feature address saved over the API or by import works at once.
- Fix      - A listing leaves a category's search results at once when the category is taken off it or deleted.
- Fix      - A JSON or GeoJSON import no longer stops when a value has the wrong type, such as a list where a web address belongs. The value is left out.
- Fix      - Importing settings with a wrong value changes nothing and says what is wrong. Before, a wrong number could become 1. Settings this version does not know are left out and named in the answer.
- Fix      - Resetting some settings over the API answers with the settings as they are now, and with an error when none of the names is a setting.
- Fix      - A file over the server's upload limit is called too large, with the limit. Before, a large photo was called unreadable.
- Fix      - On a network of sites, only a network administrator can suspend someone who is not a member of the site.
- Fix      - A listing whose demo claim is approved belongs to the member who claimed it.
- Fix      - The API gives a draft listing its real creation date.
- Fix      - The profile ability for AI tools saves social links. Before, it removed them.
- Fix      - An AI tool that changes the title of a draft listing no longer publishes it.
- Fix      - The API answers "not found" for a listing or service target that does not exist, and gives service names as they were typed.
- Fix      - A "<" typed in a title, description, review, message or profile is kept and shown as typed.
- Fix      - JSON and GeoJSON imports save the gallery and list the pictures that could not be added.
- Fix      - Changing the listing address in Settings works at once. Listing pages no longer answer "not found" until permalinks are saved.
- Security - Uploaded import files are better protected on the server.
- Security - While the directory is closed, the page-head API of Yoast and Rank Math is closed to guests too. Update soon if yours is closed and you use either plugin.
- Dev      - New REST route GET /manage/migrations/{run_id} and ability get-migration: how far a migration is.
- Dev      - POST on /import/progress/{run_id} continues a failed background import: CSV, or JSON started with wb_listora_queue_file_import().
- Dev      - New REST routes under /manage (settings, setup, demo, describe) and the filters wb_listora_settings_registry, wb_listora_setup_fixes and wb_listora_describe.
- Dev      - New REST routes under /manage for listings, terms, email texts, pages, menus, import and migration. Administrators only.
- Dev      - Cursor pages of the /listings API follow the same filters and total as normal pages.
- Dev      - The settings API hides saved keys. Sending a hidden key back changes nothing.
- Dev      - Abilities have translatable labels and state all four flags. Those that overwrite saved data are now marked destructive, so their REST method is DELETE.
- Compat   - Released together with WB Listora Pro 2.3.0. Install both updates together.

## [2.2.0] - 2026-12-23

- New      - The bar on a phone's listing page leads with the listing's own action: Book, Get tickets, Apply, Book appointment or Enroll.
- New      - The API sends listing fields as text ready to show, and an ordered list of what a visitor can do.
- New      - Favorites, related listings and automations carry the listing's price as its card shows it.
- New      - A private BuddyNext community closes the directory too: guests sign in first, on every page, block, feed, search, sitemap and API route. Needs BuddyNext 1.3.5; with an older version listings stay public.
- New      - A reviewer sees in Notifications when the owner replies to their review.
- New      - `/dashboard/notifications` has pages: send `page`, read `total`, `pages` and `has_more`.
- New      - The directory can show one member's listings: `/listings/?listora_author=12`, with a "By <name>" chip that removes it.
- New      - With BuddyNext 1.3.5, listing, review and claim updates show in the member's BuddyNext bell, with a switch for each kind, and each one names its listing so a tap can open it.
- New      - Settings > Submissions > Require a subcategory: members must choose a subcategory when the main category has one. Off by default.
- New      - Guests in the Listora app can message a listing: `/listings/{id}/detail` gives them the same `contact_token` the listing page prints.
- New      - `/settings/app-config` sends the reasons a listing or review can be reported for, as `report_reasons`.
- New      - `/listings/{id}/reviews` sends `viewer_review`, the member's own review and its status, so an app can say it is waiting for approval.
- New      - Each review in `/listings/{id}/reviews` sends `user_voted`: whether the signed-in member already marked it helpful.
- New      - Each review in the API sends `author_exists`, so an app offers Block only for an account that is still there.
- New      - Saved and related listings in the API carry opening hours, the verified mark, badges and the saved state, as search results do.
- Improve  - While the app is on, settings and the setup checklist say when the terms, community guidelines or abuse contact are empty.
- Improve  - The setup wizard has a map: find your city and the country, city and map position fill themselves.
- Improve  - My Dashboard shows who wrote each review on your listings; `/dashboard/reviews` returns it as `user_name`.
- Improve  - In Leads, the listing has its own line and the phone number is easy to tap.
- Improve  - On a private community, a member who still has to confirm their email goes from a listing to that page, not to a message about the site owner.
- Improve  - The app map gets at most 500 marks per answer, grouped by zoom level, so it stays fast on a big directory. Every listing is still counted.
- Improve  - Search and listing lists in the API load pictures, authors, ratings and terms once per page, so a long page needs far fewer database queries.
- Improve  - Reviews and the blocked members list load their members and photos in one go, also with Jetonomy active, so a long list no longer needs more database queries.
- Improve  - Listings with a hidden address leave the map, "near me", distance sorting and street search, and the "similar listing nearby" check no longer uses their distance.
- Fix      - Featured, renewal and listing charges are taken once when two requests arrive at the same moment.
- Fix      - One broken row in a CSV or JSON import no longer brings in the rows before it again; the row is named and the import goes on.
- Fix      - Moving from Directorist, GeoDirectory or ListingPro reports opening hours it cannot read and keeps the original, and Directorist prices come along.
- Fix      - The uploaded file of an import that failed is removed from the site.
- Fix      - A signed-in member who may not add listings is told so by the API (403), instead of being asked to log in.
- Fix      - A directory whose listings share a date, as after an import, shows every listing once across the pages of My Dashboard, claims, favorites and reviews, and rebuilding the search index skips none.
- Fix      - The Listora app's sign-in page names your site by its title, not by its address.
- Fix      - A saved search for one member's listings no longer names a member whose name the site hides.
- Fix      - Sorting by price, low to high, puts listings without a price last.
- Fix      - Search suggestions no longer offer a category without listings, and offer a place whose listings are filed under the places inside it.
- Fix      - Setup no longer leaves the map on New York when only a city or country was entered, and the checklist no longer counts New York as set up.
- Fix      - Answering the browser's location question late no longer moves a place already picked on the map.
- Fix      - The API no longer returns the street or exact position of an address hidden by the listing type or plan.
- Fix      - A Position Filled switch reads "Position Filled" on cards and "Yes" on the listing page, not "1".
- Fix      - A classified listing gets a Call button from its seller's phone number.
- Fix      - MediaVerse's chat button no longer covers Save changes on the dashboard's Profile tab, or Submit on the one-page listing form.
- Fix      - A year field shows 2019, not 2,019, and a number field keeps its decimals: 2.5 bathrooms no longer reads 3.
- Fix      - On phones, MediaVerse's chat button no longer covers Save on the listing page.
- Fix      - The unread notification count no longer changes with how many rows are asked for, and editing a published listing no longer says it was approved again.
- Fix      - A review waiting for approval is announced to the listing owner when it is approved, not before, and a paid listing going live is announced like its email.
- Fix      - Notifications are marked read at the right time on sites away from UTC.
- Fix      - Changing one email choice through the API no longer switches the others off.
- Fix      - Block on a review asks first and says where to unblock; it used to block on the first tap.
- Fix      - Blocking or unblocking a member no longer saves the people another plugin hides as the member's own blocks.
- Fix      - A map view across the 180 degree line (Fiji, for example) shows the listings on both sides.
- Fix      - The app map no longer shows a false pin at 0,0 for listings without a location.
- Fix      - After sending a review that waits for approval, a member no longer reads "Be the first" beside it.
- Fix      - The status labels in My Dashboard have enough contrast in light and dark.
- Fix      - Category and tag names in the search API arrive as plain text, `Bar & Grill`.
- Fix      - The last page of `/listings` no longer says there is another one, with `offset` or with `cursor`.
- Fix      - Search filters no longer show a heading with nothing under it, such as Start Date & Time for events.
- Fix      - Phone numbers keep their order on right-to-left sites.
- Fix      - Installing Free and Pro with WP-CLI, one after the other, no longer leaves Pro switched off.
- Security - Photos members add to a listing no longer carry the place they were taken. The picture and its quality stay the same.
- Security - On a private community, a guest can no longer learn a listing's name from its number, its photos or the start of its address.
- Security - A guest can no longer get past a closed directory. Update soon if yours is closed.
- Security - While the directory is closed, listings also leave the Yoast and Rank Math sitemaps.
- Security - WordPress's own media routes no longer show photos of a review that is waiting or was refused.
- Security - A member's notifications no longer show the new title of someone else's listing that is not public.
- Dev      - Notification rows carry a stable `id`, and reviews a `review_id`. `wb_listora_notification_created` also fires for `review_reply`, carries `listing_id`, `object_type` and `url`, and writes its sentence as plain text in the member's language.
- Dev      - App config carries `time` and, when the app is off, `disabled`. Config, listing types, search, listing detail and favorites answer 304 to `If-None-Match`.
- Dev      - `/listings/{id}/reviews` and `/dashboard/reviews` send `photos`: a small and a large address and a description for each. In `/dashboard/reviews` it was the stored text of IDs before. New filter `wb_listora_review_photos`.
- Dev      - `wb_listora_get_author_listings_url( $user_id )` returns the directory address for one member's listings, or an empty string. `wb_listora_search_author_filter_enabled` now switches the filter off on the page as well as in REST.
- Dev      - New action `wb_listora_prime_listings` with the listing IDs of a page, fired before search, saved, related and grid listings are built, to load data for all of them at once.
- Dev      - `GET /dashboard/profile` sends `notification_events`: the key and name of each email a member can switch off.
- Dev      - `wb_listora_content_walled()`, with the filters `wb_listora_require_login_for_content` and `wb_listora_content_can_access`, says whether a visitor may see the directory. `wb_listora_hold_page_url` names the page where a refused member can fix it.

## [2.1.4] - 2026-12-15

- New      - Grid and card blocks can show a category badge on each card (Card badge option).
- New      - Add Listing lets members pick a parent category, then a child of it.
- Improve  - A ticked parent category allows its sub-categories everywhere.
- Improve  - Every guest-gated page shows one login prompt in the same card and width.
- Improve  - The directory and every list share one pager style.
- Improve  - Leaflet maps scroll the page; Ctrl or Cmd plus the wheel zooms them.
- Improve  - Leaflet maps always draw their tiles, whichever map provider is active.
- Improve  - The filter panel shows the filters a shared link already applies.
- Improve  - Search shows a location's name, and the credit banner says what saving costs.
- Improve  - The single listing page on phones has one tab row and one chip style.
- Improve  - Dashboard header actions follow the open tab, with no second Add button on an empty My Listings.
- Improve  - On block themes, the menu offer opens Site Editor Navigation.
- Improve  - Admin list screens have Screen Options above the title and the Add button beside the table.
- Improve  - Counted text uses each language's plural forms, and all ten bundled languages were reviewed against one glossary.
- Improve  - The listing-words settings preview shows the text members really see on translated sites.
- Fix      - Saving a draft no longer uses up the CAPTCHA, and a refused request gets a fresh one.
- Fix      - A draft cannot be published through the update API without passing the CAPTCHA.
- Fix      - Members are never charged credits, or held to the credit listing cap, while credits are hidden from them.
- Fix      - A featured listing shows its Featured badge on its own page.
- Fix      - A filterable field named like a search setting no longer empties the type tab.
- Fix      - The category picker keeps its spacing after a required-field error.
- Fix      - Every Listora dropdown shows its arrow.
- Fix      - Dark mode gives muted surfaces their own shade above the card.
- Fix      - A blank optional number field stays blank instead of saving as 0.
- Fix      - The settings API refuses a value a setting does not offer, or a key that is not a setting, naming it, instead of reporting success.
- Fix      - My Listings offers the Awaiting Credits filter only where members can buy credits.
- Fix      - Switching listing type in the search bar, or opening a link to one type, shows that type's own filters.
- Fix      - A review awaiting approval clears and locks the form, so it no longer looks unsent.
- Fix      - Pages that are hidden while their Pro feature is off are left out of the core, Yoast and Rank Math sitemaps.
- Fix      - An empty directory invites visitors to add a listing only while submissions are open.
- Fix      - A saved CAPTCHA setting that names no provider no longer blocks every form.
- Fix      - Without Pro, the credit costs, renewal cost and pay-past-the-limit settings give way to a note, since credits charge nothing there; listing limits per role stay.
- Fix      - A dashboard link to a section the member cannot open is titled Overview, like the page it shows.
- Security - A request can no longer choose a weaker CAPTCHA check, or skip it with a made-up login header.

## [2.1.3] - 2026-12-03

- New      - Pricing plans can limit photos, description length and which fields a listing shows.
- New      - Owners get a weekly summary email about their listings. On by default; quiet weeks are skipped.
- New      - Listing owners can reply to contact messages from their dashboard, and admins from wp-admin. The sender gets the reply by email and can answer the writer directly; member replies pass the anti-spam check.
- New      - The dashboard has a "Get more reviews" card with a review link, Copy and a printable QR code.
- New      - Settings let the owner choose what a listing is called, for example Business and Businesses.
- New      - Conditional fields: a field can show only for chosen categories or answers.
- New      - The directory map can start closed, with a Show map button beside Filters.
- New      - Abilities cover listing, member and owner actions, plus review, report and member moderation. Filter `wb_listora_ability_mcp_public` controls what MCP can use.
- Improve  - Listing pages have one main action; Claim, Report and Compare moved under More.
- Improve  - Phones and upright tablets get a dashboard section switcher instead of a sideways strip.
- Improve  - The dashboard Overview shows recent listings and reviews, and one next step for new members.
- Improve  - On the dashboard Profile, social links, email notifications and blocked members fold to one row each.
- Improve  - Listings with no photo show their type colour and icon.
- Improve  - Category cards are compact rows.
- Improve  - Blocks follow the theme's borders, corners, buttons and page width.
- Improve  - Any logged-in member can add listings until the owner narrows the roles.
- Improve  - Imports keep incomplete listings as drafts and say why.
- Improve  - Admin screens share one header, accent and button size.
- Improve  - A new site shows one start-up message at a time, and the review-your-pages notice is gone.
- Improve  - All ten bundled languages are fully translated.
- Fix      - Product listings publish a complete offer in structured data, with the currency.
- Fix      - Ratings no longer show for listing types with reviews turned off.
- Fix      - Importing a settings file keeps values the file leaves out, and a wrong value no longer replaces the saved choice.
- Fix      - Required fields of a listing type are enforced when a listing is saved.
- Fix      - Deleting a listing removes only its own uploads, never a file used elsewhere.
- Fix      - Signing in from an email link returns to the linked dashboard tab.
- Fix      - The menu suggestion no longer offers pages already linked by a custom link or set as the front page.
- Fix      - "Featured until" is stored and shown at the right moment on sites outside UTC; existing values are converted on update.
- Fix      - Dates follow one timezone rule across pages, emails and admin screens.
- Fix      - Saving one settings tab no longer resets credit, app sign-in or email log settings that live on other tabs.
- Fix      - Re-running setup keeps your listing types, map settings and listings unless you change them.
- Fix      - Importing a demo pack makes its listing type visible, and demo reviews no longer send reply reminders.
- Fix      - On block themes, listing and full-width pages show the theme's header, menu and footer.
- Security - Moderators and Editors can no longer delete other members' listings through the REST API. Grant `delete_others_listora_listings` to a role that should.
- Security - Member photo uploads are rate limited.
- Dev      - New helpers `wb_listora_wall_date()`, `wb_listora_public_rating()` and `wb_listora_email_preferences_url()`; filter `wb_listora_display_timezone` applies to every shown time.
- Dev      - Bundles Wbcom Credits SDK 1.13.6, which counts WooCommerce credit sales as money received.
- Compat   - Update WB Listora Pro to 2.1.3 together with this release.

## [2.1.2] - 2026-11-20

- New      - Featured Listings block can follow the page filters (keyword, category, location, type fields) with the "Follow page filters" option. Off by default.
- New      - Every ISO currency is now offered in Settings, including KRW and NZD, with a Before or After choice for the currency symbol.
- New      - Listing pages put the contact form under the tabs. Filter `wb_listora_contact_form_position` returns 'sidebar' for the old layout.
- New      - Google reCAPTCHA v2 (checkbox) is offered as a CAPTCHA provider in Settings > Submissions.
- New      - Settings > Submissions > Who can add listings lets you pick the roles that may add listings, including roles from other plugins such as WooCommerce Customer or a marketplace Vendor.
- Improve  - Guests who Save, Claim, Report or Review are sent to the site's login page and brought back. Filter `wb_listora_login_url` changes the address.
- Improve  - Listora blocks now follow the content width of the Group they sit in. Filter `wb_listora_blocks_ignore_group_width` restores full width.
- Improve  - Reviews you already reported show Reported, and a second click says so instead of reopening the form.
- Improve  - Approving a claim asks first, and rejecting one takes an optional reason that goes in the claimant's email.
- Improve  - Directory pages apply type field filters from the address (listora_cuisine and the like), matching the search API.
- Improve  - The Listing Type box marks Draft types.
- Improve  - The Listora admin menu section that holds Categories, Locations, Features and Tags is now called Taxonomies.
- Improve  - New listings reload once after the first save so the type's field groups appear.
- Improve  - One credit lock is used for every spend, shared with the credit library's own expiry and clawback.
- Improve  - Featured "See all" and Categories "View all" draw as the same secondary button.
- Improve  - Credit pack buttons on the dashboard are outline buttons with one label, Buy Credits.
- Improve  - Cards show a "Your listing" tag to the member who owns the listing.
- Improve  - The Profile form puts first and last name together and the current password beside the email it applies to.
- Improve  - Listora admin screens that share a section show the section name beside their tabs, and the active tab stands out.
- Improve  - CSV import maps the selected type's custom fields, skips columns it cannot match and sends one request.
- Improve  - The setup wizard announces its current step to screen readers.
- Improve  - Pages that override tabs.php from an older version keep the contact form inside the main column.
- Improve  - Photos members add to their listings and reviews no longer fill the admin's Media Library, and members no longer see the Media menu. Find them under Media > Library > Listing member media.
- Fix      - A listing held for credits stays held through email verification, and its "New listing submitted" email, moderator assignment and activity wait until it is paid.
- Fix      - Hide on Desktop, Tablet and Mobile work again on every Listora block.
- Fix      - Charging for Featured, renewals and need responses settles its own hold, so a second hold on the same listing can no longer lock a member's credits.
- Fix      - A price below the currency's smallest unit no longer runs a paid action for nothing, and balance checks no longer fail on rounding.
- Fix      - The email verification link no longer signs members in; it confirms the listing and asks them to sign in.
- Fix      - Application password lockout counts failures per account as well as per address.
- Fix      - Empty and logged-out states of Categories, Featured and Dashboard blocks carry the standard block classes, so visibility and spacing settings apply.
- Fix      - Moderators can set a review date when adding a review. Filter `wb_listora_review_insert_data` adjusts the row.
- Fix      - The Overview Pending tile counts every listing that is not live yet, so it agrees with My Listings and the next steps.
- Fix      - Profile shows Save Changes below Blocked Members.
- Fix      - Select options in non-Latin scripts, such as Korean, keep their value.
- Fix      - A video URL that cannot be embedded stays a link on the listing instead of disappearing.
- Fix      - Renewing an expired listing no longer settles its charge early, and Mark verified charges the listing's cost.
- Fix      - The email verification link works once.
- Fix      - The Featured block keeps its pinned listing type.
- Fix      - The Report button has an accessible name, and unsent drafts are kept per member.
- Fix      - Listora pages keep their styles on hosts that combine stylesheets, such as WordPress.com and the Page Optimize plugin.
- Fix      - Favourite counts on the dashboard and the Favourites list count only listings that are live.
- Fix      - Favourites and dashboard titles show characters such as & correctly.
- Fix      - Favourites and related listings show the city and state the same way as the directory grid.
- Fix      - The listing page map opens at the default zoom set in Settings.
- Dev      - Credit reads go through `wb_listora_credit_*()` functions; Pro and other add-ons should call these instead of the SDK.
- Dev      - `wb_listora_announce_submitted( $post_id )` fires the submitted event unless the listing is held for credits.
- Dev      - Filter `wb_listora_member_can_feature` closes the standalone Featured upgrade for members; the route now enforces it too.
- Dev      - The guest log-in dialog and its filter `wb_listora_login_modal_register_url` are removed; use `wb_listora_login_url` or core `login_url`.
- Dev      - New actions `wb_listora_listing_payment_due`, `wb_listora_claim_revoked` and `wb_listora_detail_main_end`.
- Dev      - Staff actions on a member's listing are free. Filter `wb_listora_staff_action_is_free` bills the owner instead.
- Dev      - Client IP now comes from one resolver and ignores proxy headers unless the site opts in with `wb_listora_trusted_proxy_hops`.
- Dev      - Error codes changed: `listora_rest_unauthorized` is now `listora_unauthorized`, and `free_background_pipeline_missing` is now `listora_migration_not_started`. A short balance is always `insufficient_credits`.
- Dev      - Replaying a payment event returns 200 with a duplicate flag.
- Dev      - Removed the unused Listora credit lock class. Credits SDK updated to 1.13.5.
- Dev      - The empty-state helper takes a `variant` of `secondary` for its button.
- Dev      - New action `wb_listora_dashboard_listing_meta` lets an add-on print a chip on each My Listings row.
- Dev      - `POST /listora/v1/settings` accepts `submission_roles`; saving grants or removes `submit_listora_listing` on each role, and a reset restores the default roles.
- Dev      - New `POST /listora/v1/media` takes members' listing photos; members no longer get core `upload_files`, so apps must upload there instead of `/wp/v2/media`. Filters `wb_listora_grant_upload_files_to_submitters` and `wb_listora_hide_member_media` restore the old behaviour.
- Dev      - `wb_listora_favorite_counts()`, `wb_listora_listing_location_text()`, `wb_listora_grid_card_layout()` and `wb_listora_grid_card_attributes()` give add-ons the grid's own card data.

## [2.1.1] - 2026-11-09

- New      - Maps use one list of providers, and Settings > Maps and the Setup Wizard show every provider installed on the site.
- New      - A listing's Location card shows its Plus Code, and a full Plus Code typed into search lists the listings within one distance unit of it.
- New      - Mapbox and Geoapify tile presets under Settings > Maps.
- Improve  - The Setup Wizard and fresh installs start on a working map, and the demo pack matches the listing types you chose.
- Improve  - Price range labels use a hyphen, and existing labels lose the em dash.
- Improve  - A space team's own listings join the space showcase without review.
- Fix      - Built-in listing type names, field labels, options and placeholders show in the site language on sites installed in another language; text you edited stays as typed.
- Fix      - The Plan step of Add Listing cannot be passed with no plan chosen, and the Details legend no longer repeats Media.
- Fix      - Footer widgets show again on pages with a Listora block, and the footer stays clear of the sticky Call / Save bar on phones.
- Fix      - A Listing Grid on its own shows the sort it used, not a blank sort box.
- Fix      - Opening a dashboard tab link no longer fires a click or rewrites the address.
- Fix      - Dates show in the site timezone everywhere.
- Fix      - Reviewer IP addresses are no longer sent to the dashboard or listing review lists.
- Fix      - A listing at latitude or longitude 0 now appears in nearby search, map pins, schema output and the map on its own page.
- Fix      - A listing with no location, or only half of one, no longer shows up in a search centred on longitude 0 or on 0,0, and sorts last when results are ordered by distance.
- Fix      - Settings > Credits no longer offers the Low Balance Alert and Payments tab on a site without Pro, which is what sends those emails.
- Fix      - The saved-draft banner on Add Listing disappears once you move past the first step.
- Fix      - Error and status messages from Add Listing, search, profile and reply forms now show in the site language.
- Fix      - The phone and email help text on Add Listing says these details show to everyone, which is what the listing page does.
- Fix      - Option choices added to a built-in listing type after an update keep their original text, so they translate with the rest.
- Fix      - A down licence server no longer slows every admin page; the free licence check retries at most every 12 hours.
- Fix      - A request that sends a list where one value is expected (search dates, listing type, contact form, submit and edit, badges, checkout) now gets a clear error instead of a critical error.
- Security - Update packages for Free and Pro are checked against their release signature before WordPress installs them (reporting only in this release).
- Dev      - `wb_listora_map_providers` filter and the `Map_Provider` base class add a map provider without a core edit.
- Dev      - `Reviews_Model::get( $id )` reads one review for integrations, without the reviewer IP.
- Dev      - Bundles Wbcom Credits SDK 1.13.1; credit routes refuse a list where one value is expected.

## [2.1.0] - 2026-10-26

- New      - Owners can delete a listing from the More menu in My Dashboard; it goes to the trash, where an administrator can restore it.
- New      - The listing author, administrators and review moderators can reply to a review from the listing page's Reviews tab.
- New      - Listings > Add New opens with a listing type's fields straight away, from the link, the default type or the only type.
- New      - Settings tabs say "Unsaved changes" beside Save Changes until the tab is saved.
- Improve  - A category with no colour of its own uses its listing type's colour on category tiles, in the REST API and on the Listing Calendar, and its form says "Not set".
- Improve  - "Listed by" links to the owner's BuddyPress or BuddyBoss profile, or to their author archive only when they have published posts.
- Improve  - The address search on Map Location fields picks nothing until the member chooses a match, and leaves out businesses that share a street address when the address itself matches.
- Improve  - The listing page Save button reads Saved with a filled heart once the listing is saved.
- Improve  - On phones, dashboard tabs stay on one line, List view stays a list, listing action labels stay on one line and the sticky Call / Visit / Save bar has room below it.
- Improve  - On phones, Edit Listing lines up with the dashboard tabs and the Edit Listing services rows become labelled cards instead of a sideways-scrolling table.
- Improve  - The map's Near me and Search this area buttons stay readable over any map tile, and the no-photo placeholder follows dark themes.
- Improve  - Only one of Filters and Save This Search is open at a time, and the map has the same gap below it as the search bar.
- Improve  - A Listora block at the end of a page has room above the theme footer.
- Improve  - Credit history names the listing for a featured upgrade and labels refunds, removals and hold releases as what they are.
- Improve  - The Leads drawer shows the sender's name, email, phone, listing and time with the message.
- Improve  - Each settings tab's Documentation button opens that tab's own page in the docs.
- Improve  - Admin counts match what members see, and save notices name what was saved.
- Improve  - Every label, tooltip and notice in the Listing Types editor can be translated.
- Improve  - A listing with no description or fields says so on its Overview, with an Add a description link for anyone who can edit it.
- Improve  - The One review per listing setting is removed: the reviews table already allowed only one review per member per listing.
- Improve  - With a Featured upgrade cost of 0, owners no longer get a free Feature button on their own listing; administrators still feature listings from wp-admin.
- Improve  - A map with no tile source set shows nothing to visitors; administrators see the notice with a link to Map settings.
- Improve  - The Helpful button stays marked after a reload, and the repeated "people found this helpful" line under each review is removed.
- Improve  - The contact owner form fills in a logged-in member's name and email.
- Improve  - The renewal confirmation shows the member's credit balance only when renewing costs credits.
- Fix      - Category, location, feature, tag, custom-field, event-date and Open now filters find and count every matching listing on directories larger than 5,000 listings.
- Fix      - Stripe and PayPal webhooks confirm purchases and take credits back on refunds again.
- Fix      - The log-in dialog opens for a signed-out visitor from a favourite heart on any page, not only on listing pages.
- Fix      - Business hours on the submission form load on the right days and keep every range of a split shift.
- Fix      - The business hours builder on the wp-admin Edit Listing screen adds times and sets Open 24 hours and Closed.
- Fix      - A listing saved in wp-admin with No type goes to draft with a notice instead of being published without a type.
- Fix      - The site owner is no longer emailed that a listing awaits review while the member is still filling in the form.
- Fix      - The setup wizard is marked complete only after its steps are submitted, offers Google Maps when Pro is active, and Re-run setup opens the first step.
- Fix      - A category image shows on its Browse Categories tile.
- Fix      - The Description field on the frontend edit form shows text instead of block markup for listings written in the block editor.
- Fix      - The submission summary shows the coupon-adjusted cost, and the listings pager shows only under the list.
- Fix      - The More menu in My Dashboard can be clicked on every row.
- Fix      - Pro's listing slots notice shows only on the Credits tab, and Report Review reads "Submitting" while it sends.
- Fix      - Health Check counts only published listings, and new auto-drafts no longer enter the search index.
- Fix      - A claim or review delete that fails to save stops there instead of transferring ownership or removing photos.
- Fix      - A database upgrade that could not create every table is retried instead of being marked done.
- Fix      - The Upgrade to Pro page stays light when the computer uses dark mode.
- Fix      - In List view on phones the Featured badge sits as a ribbon under the photo instead of over the heart and rating.
- Fix      - On phones the sticky Call / Visit / Save bar no longer covers the end of the theme footer.
- Fix      - Edit Listing on phones drops the extra card border so fields use the full width.
- Fix      - Demo content and setup wizard imports index every listing with its type, so type tabs and type searches find them straight away.
- Fix      - Sites that loaded demo content or ran the wizard import before this version have those listings re-indexed with their type in the background after updating.
- Fix      - A favourite that fails to save shows an error instead of quietly switching back.
- Fix      - A listing whose business hours are all blank no longer shows an empty hours card.
- Fix      - Email subjects show "&" in the site name or listing title instead of "&amp;".
- Fix      - Email From names show "&" in the site name instead of "&amp;".
- Fix      - The Credits balance card on phones no longer leaves an empty gap under the balance.
- Fix      - Star ratings on directory cards and the listing header are read out to screen readers.
- Fix      - The CSV export no longer has two Location columns, so re-importing it cannot put an address into the location.
- Fix      - The Services Details toggle tells screen readers whether the description is open.
- Fix      - The heart count on a directory card updates as soon as a member saves or unsaves a listing.
- Fix      - The filter badge counts a chosen category or location once instead of twice.
- Fix      - A favourite that fails to save says so in plain words instead of a technical message.
- Fix      - A listing page no longer shows an empty grey map box when the map has no tile source; the address and Get directions remain.
- Fix      - Card details, search bar and dashboard rows read right to left on RTL sites again.
- Fix      - wp listora demo remove refuses --pack, since it always removes every demo pack.
- Security - Listing exports stream to the browser instead of being written to a public file in uploads.
- Security - Member names, review replies and field options containing an apostrophe can no longer add HTML attributes to review and filter buttons.
- Security - Listora Moderators can manage any listing, and WooCommerce Shop Managers without the listing capability can no longer trash or renew other members' listings.
- Security - The payment webhook signing secret is masked, with Show and Copy buttons.
- Security - Review and listing reports are deleted with the review or listing, on uninstall and by the Erase Personal Data tool.
- Dev      - New helpers wb_listora_category_color(), wb_listora_field_value_label(), wb_listora_community_profile_url(), wb_listora_user_can_moderate_listings(), wb_listora_user_can_reply_to_review() and wb_listora_render_login_modal().
- Dev      - New filter wb_listora_submission_title_placeholder; wb_listora_one_review_per_listing() is deprecated, for removal not before 2.3.0.
- Dev      - The search reindex and importers no longer flush the persistent object cache, and the view counter writes no option rows.
- Dev      - Bundles Wbcom Credits SDK 1.10.3; the payments table gains a claimed_at column.
- Dev      - Clean on PHP 8.1 through 8.5.
- Compat   - Aligned with WB Listora Pro 2.1.0. Install both updates together.

## [2.0.0] - 2026-10-13

- Fix      - Competitor migrations started from WB Listora Pro run again: they queue in the background one batch at a time (`wb_listora_queue_migration_import()`).
- Fix      - Category, location, tag and feature pages show the Directory filtered to that term (title, breadcrumb, description, search, map and cards) instead of the theme's blog archive; the plain listings archive redirects to the Directory.
- Security - A submitted listing type must be a real type slug; per-type "reviews off" also blocks edits, owner replies, helpful votes and reports on that type's reviews.
- Fix      - Listing Types: Moderation and Reviews per type now take effect. Each defaults to "Use the site setting", so existing sites behave as before until a type is changed.
- Fix      - Directory search: typing shows suggestions only, and Enter or the Search button loads matching results (the grid no longer stays unfiltered while the count changes); Enter works in the Location field.
- Fix      - "Listed by" is hidden when a member never chose a public display name, instead of showing their private first and last name.
- Fix      - Review criteria with the same key no longer share one star group; a repeated key gets a -2 suffix.
- Fix      - Picking a place with no street in the address search keeps the place name and adds the country.
- Fix      - Demo services get their categories; the Services box lists categories as checkboxes.
- Fix      - Empty states and a few labels use the current design tokens, so their spacing and colours apply.
- Dev      - New filters `wb_listora_term_archive_filters` and `wb_listora_term_archive_intro`.
- Dev      - New filters `wb_listora_type_moderation` and `wb_listora_type_reviews_enabled`; listing-types REST accepts `reviews` (global|on|off) and `moderation` global|manual|auto (legacy `review_enabled` and `none` still accepted).
- Dev      - New filters `wb_listora_css_variables` and `wb_listora_owner_name_use_real_name`, and the JS hook `wbListora.formatAddress`.
- Fix      - Site CSS in Additional CSS applies to Listora blocks again (1.9.0's theme isolation blocked it); child themes wrap Listora rules in `@layer listora-overrides { ... }`.
- Fix      - Listora follows the theme's brand colour on Astra, Kadence, Blocksy, BuddyBoss and Elementor kits, and button hover darkens that colour instead of turning blue.
- Fix      - Search suggestions on the Directory page open above the listing type tabs instead of behind them.
- Fix      - The verify-email status on the dashboard and Add Listing, the low credit balance card and the map border follow dark mode.
- Dev      - New filter `wb_listora_theme_isolation` turns the isolation off (1.8 behaviour). Styling guide: docs/website/developer-guide/styling-and-theme-css.md.
- Dev      - Deprecated `WBListora\Search\Facets` (unused; read facets from a `Search_Engine::search()` result). Calls trigger `_doing_it_wrong`; removal planned for 2.0.0.
- Dev      - Deprecated settings `facet_cache_ttl` and `max_upload_size`: still in the defaults, no longer read; removal planned for 2.0.0.
- Dev      - Deprecated settings `default_type`, `enable_guest_submission`, `guest_email_verification` and `reviews.require_login`: never read (reviews and submissions always need an account); removal planned for 2.0.0.
- Dev      - `directory_slug`, `submission_slug` and `dashboard_slug` are no longer read; when no page is mapped the URL helpers use the page's registered default slug (`wb_listora_default_page_url()`), and the `wb_listora_*_url` filters still override.

## [1.9.0] - 2026-09-30

- New      - The admin menu is nine hub items (Dashboard, Listings, Listing Types, Categories, Moderation, Monetization, Analytics, Tools, Settings), each with a tab row; old links keep working and moderators see only their tabs.
- New      - One shared admin table for Claims, Reviews, Email Log and every Pro list: status views, search, filters, a member search instead of raw user IDs, sortable columns, bulk actions, a detail drawer, numbered pages, and rows that stack on small screens.
- New      - Listing types can be Draft (hidden from members) or Active, and deleting a type moves its listings to another type first.
- New      - Listing Types editor: field actions always visible, one searchable picker for categories and features, and a page a third of its former height.
- New      - Categories and Features show which listing types use each term, with a filter by type.
- New      - Email Log has its own table with the full email, Sent and Failed views, filters, search, Resend, and a retention setting (90 days by default).
- New      - Settings > Notifications lists every email, Free and Pro, as one row with an on/off switch, recipients, Edit template and Preview.
- New      - Settings > Credits is split into Pricing, Limits and Payments sub-tabs, and Listing Limits per Role lists only roles that can submit.
- New      - Settings > Maps offers one-click tile sources (OpenStreetMap, MapTiler, Stadia) and a map picker with place search for where maps start.
- New      - Settings > Integrations shows the plugins Listora is connected to right now.
- New      - Admin Dashboard leads with Needs attention (every queue), links each card to what it counts, and shows the last 30 days and a real activity feed.
- New      - Directory: the type chips are the type picker and scroll with arrows; the map fits the listing cluster and says "Showing 500 of N on the map, zoom in to see more" when the marker cap hides results.
- New      - Single listing: a Location card in the sidebar with the map, address and Get directions, and a gallery lightbox with View all photos.
- New      - Browse Categories has "View all N categories" grouped by type; the Featured carousel has prev/next arrows and moves by whole pages.
- New      - Member dashboard: linked and grouped navigation, Next steps on Overview, search, status filter and numbered pages on My Listings, a profile photo control, and grouped notification toggles.
- New      - Add Listing: tags are chips, Business Hours has "Copy Monday to all days / weekdays", the featured image has Replace and Remove, gallery photos reorder, and the preview shows the listing card and every section with Edit links.
- New      - Events calendar shows multi-day events on every day they cover, links each event to its listing, and lists a month agenda on phones.
- New      - Reviewers are told when their review is awaiting moderation.
- New      - Demo content ships curated photos per listing, category icons and colours, 30 days of views and clicks, and demo remove also removes the terms, users and analytics it added.
- Improve  - One title per admin screen, and admin buttons keep their 13px size; the member button styles no longer override them.
- Improve  - Destructive admin actions sit in a row menu behind a confirm instead of a red button on every row; one stat-card style and one Export CSV style across screens.
- Improve  - Settings nav is grouped by task with a top tab bar below 1200px, one switch per behaviour, and "Reset this tab" instead of a red Reset to Defaults.
- Improve  - Edit Listing opens with the fields drawer open and Listing Type first; All Listings fits an iPad, hides Views by default and shows Reports only while something is reported.
- Improve  - Locations use one term per country, and the 1.9.0 update merges duplicate country trees.
- Improve  - Only the chosen listing type's fields are on the Add Listing page, checkbox fields show one label, and addresses are stored as a street address instead of the geocoder's full line.
- Improve  - Listing pages stack the sidebar below the content at 900px or less, use one heading scale, and show the phone once.
- Improve  - Grid cards read Free for a price of 0, keep the favourite count in its pill, align their footers, and leave tags to the single listing.
- Improve  - Credit history reads On hold, Hold released and Spent instead of Hold, Refund and Deduction.
- Improve  - Listing Details shows free-text fields in full.
- Improve  - Demo listings use photos chosen for each listing, with no photo repeated within a listing type; demo reviews are written by demo member accounts with different names.
- Improve  - The Restaurant type offers Vietnamese, Korean, Seafood, Latin American and Cafe & Coffee cuisines.
- Improve  - The Credits tab on the member dashboard pages through the full transaction history instead of stopping at the latest 20.
- Improve  - Each settings tab has one Save Changes that saves everything on the tab, including email templates, and warns before you leave with unsaved changes.
- Fix      - Update Listing on a draft with no plan chosen did nothing; the form now says which choice is missing.
- Fix      - The Reviews tab on a listing could not be reached on an iPad; the tab bar now scrolls inside its column.
- Fix      - Related listings showed Featured twice and left an empty column.
- Fix      - The admin Dashboard's "Unique Users" and "Pending Items" counted the wrong things.
- Fix      - A claim or review already decided by another moderator is reported, not applied twice, and a page refresh never repeats an action.
- Fix      - The Events calendar showed the previous month's name for sites west of UTC.
- Fix      - The Featured block with Sort by Featured showed non-featured listings.
- Fix      - The Reply button and Write a Review follow the Reviews settings, and both review forms send the CAPTCHA token.
- Fix      - Demo content created duplicate categories, left expired demo listings behind on remove, stored empty galleries when seeded from WP-CLI, and wrote reviews under authors that never existed.
- Fix      - A listing type re-created without fields (the "business" and empty Job types) is repaired with its default setup on update and when demo content is added.
- Fix      - Healthcare Specialty showed a raw slug on cards.
- Fix      - Directory search filters no longer lead to "page not found" on sites where another plugin or the theme uses the same address words; filter links now use listora_ names such as ?listora_category=, and older links keep working.
- Fix      - The Reviews tab on the member dashboard now counts the reviews it lists, labels the ones awaiting approval or not published, and no longer lists reviews marked as spam. The website and the app show the same number.
- Fix      - Two paid actions by the same member at the same moment, such as a Featured upgrade or a renewal started in two tabs, can no longer both go through and push their credits below zero.
- Fix      - A Featured upgrade or renewal that fails no longer gives back an earlier charge on the same listing, such as its plan.
- Fix      - Refunding or cancelling a WooCommerce order for credits now removes the credits it added, including partial refunds.
- Fix      - Stripe refunds now remove the refunded credits; they could not be matched to their purchase. A second partial Stripe refund no longer removes too many.
- Fix      - A paid Stripe or PayPal credit purchase can no longer be lost when two members check out at the same moment, or when the first attempt to credit it fails.
- Fix      - After buying credits with Stripe or PayPal from the Add Listing form, the Credits page again offers the way back to the saved listing.
- Fix      - Stripe and PayPal credit packs keep their own id in the purchasable pack list; every one was reported as pack 0.
- Fix      - The member dashboard shows credit balances as 10 or 12.5 instead of 10.00, and a member with a negative balance sees how many credits they owe.
- Fix      - With credit sales switched off, the Buy Credits page says purchases are paused instead of showing a page-not-found error, and a link to the dashboard Credits tab opens Overview.
- Fix      - On the BuddyX theme, Listora buttons that are links (such as Go to your dashboard) keep their button colours; BuddyX 5.1 had turned them into underlined link text.
- Fix      - A renewal lasts your standard expiration period when Renewal duration is 0, instead of a full year; a listing never expires when that period is 0 too.
- Fix      - New listings follow Settings > Default expiration; it was only used for renewals.
- Fix      - A renewal that fails no longer counts as a renewal, keeps the old expiry date, and tells the member plainly that they weren't charged.
- Fix      - Renewed listings expire at the right time; the new date was stored in site time and expired hours late.
- Fix      - The listing submission cost is charged: members without enough credits are asked to buy credits instead of listing for free, and auto-approved listings are charged too.
- Fix      - Saving a draft no longer holds the submission cost; it is charged when the draft is submitted.
- Fix      - Deactivating a live listing no longer refunds its submission cost.
- Fix      - Two paid submissions sent at the same moment can no longer both be charged against credits for one.
- Fix      - A settings save that a section refuses now says so instead of reporting Settings saved.
- Fix      - Claiming or reporting a listing confirms once, in the dialog, instead of also popping up a second notice.
- Fix      - Long notices wrap inside their box instead of running past it.
- Fix      - Editing a listing from the frontend no longer strips images, video and formatting from its description, and the CSV, JSON and GeoJSON importers keep description HTML.
- Fix      - A listing on a paid plan is charged once; the plan was taken at publish, the listing was then parked awaiting credits and the next top-up charged the plan again.
- Fix      - Two listings submitted at the same moment no longer leave a response pointing at a listing that was never saved; the member is asked to submit again.
- Fix      - Text typed into frontend forms keeps its quotes and dashes on save.
- Fix      - Search suggestions wait for a pause in typing before asking the server.
- Fix      - Unsaving a listing on the dashboard Favorites tab removes its card and updates the count.
- Fix      - Accepting the Terms of Service on a frontend edit is remembered; owners of listings made in wp-admin or imported were asked again on every edit.
- Fix      - The Add Listing success message says the listing is live when it published at once, not that it is pending review.
- Fix      - Per-criterion review ratings are saved on every site; without Pro's multi-criteria reviews they were collected and then dropped.
- Fix      - Ticking Selected only in the Listing Types Features or Categories picker no longer makes Save fail.
- Fix      - Buying credits by Stripe or PayPal works for members with no billing details on file; the first Buy click asks for name and country once, then checkout opens.
- Fix      - Form rows built on the shared form-field styles stack label above field again; those styles had been switched off by mistake.
- Fix      - The dashboard services window no longer slides under the WordPress admin bar.
- Fix      - Block styles are served under the plugin version, so style changes reach returning visitors after an update instead of waiting on the browser cache.
- Fix      - Share on a listing no longer locks page scroll on browsers without a share sheet; it copies the link and says so.
- Fix      - On phones the theme's back-to-top button no longer covers the Save button in the listing action bar (Reign, BuddyX).
- Security - Submitting a saved draft always charges the listing submission cost; a made-up plan id no longer lets a member list for free.
- Dev      - New hooks: wb_listora_dashboard_nav_group, wb_listora_member_notification_events, wb_listora_dashboard_attention, wb_listora_dashboard_activity, wb_listora_dashboard_period_cards, wb_listora_active_integrations, wb_listora_credit_entry_types, wb_listora_event_labels, wb_listora_notification_events, wb_listora_notification_preview, wb_listora_credits_subtabs, wb_listora_settings_general_rows, wb_listora_reset_field_aliases, wb_listora_show_basic_csv_import, wb_listora_featured_backfill, wb_listora_import_location_as_place, wb_listora_layered_style_bases, wb_listora_show_credit_record and wb_listora_demo_gallery_max. See the hooks reference.
- Dev      - Admin_Table service (wb_listora_service( 'admin_table' ), contract Admin_Table_Interface) and Admin_Table::stat_cards(); Listing_Type_Registry gains get_active(), reassign_listings() and install_default(); listing type REST routes take status and reassign_to and answer 409 listora_type_has_listings.
- Dev      - New helpers wb_listora_directions_url(), wb_listora_event_label(), wb_listora_notification_enabled(), wb_listora_credit_entry_types(); GET /settings/notifications/preview; wb_listora_log_email() takes the body and headers.
- Dev      - DB 1.9.0: email_log table (the email log option is imported and deleted), location repair, hold-release ledger retype. New meta _listora_pre_claim_author, _listora_status on types, term meta _listora_country_code; admin URL params renamed claim_action and review_action.
- Dev      - Submission templates: step-details.php renders each type inside a <template> that view.js mounts; the form is novalidate; a required radio group may carry data-listora-required-message. Frontend CSS loads in @layer listora with an isolation reset.
- Dev      - Removed the wb_listora_skip_admin_header filter with the injected title bar.
- Dev      - Directory filter URLs are now listora_-prefixed (listora_keyword, listora_type, listora_category, listora_location, listora_page and every field filter). Read them with wb_listora_url_arg() and build links with wb_listora_url_args(); REST parameters are unchanged.
- Dev      - New wb_listora_with_credits_lock( $user_id, $callback ) runs a credit spend so no other spend by the same member can run at the same time. Wrap any balance check and hold in it.
- Dev      - Bundled Wbcom Credits SDK updated to 1.7.2. New wbcom_credits_checkout_enabled filter decides whether a credit checkout may start.
- Dev      - New wb_listora_format_credits() formats a credit amount as 10 or 12.5, never 10.00.
- Dev      - wb_listora_log_email() records an email in Listora > Email Log, for add-ons that send their own mail.
- Dev      - wb_listora_dashboard_tab_available() says whether a dashboard tab is switched on for the site; wb_listora_hide_unavailable_pages now also passes the page and its registry key.
- Dev      - wb_listora_listing_duration_days() returns how long a listing runs: plan, then listing type, then Default expiration.
- Dev      - wb_listora_listing_submission_cost() and the wb_listora_listing_submission_charge action; the credits SDK's listing_submission consumer holds on that action.


## [1.8.0] - 2026-09-23

The listing editor in wp-admin can finally manage photos and video, and a configured payment gateway reaches the Buy Credits page.

- Fix      - Logged-out visitors can see the "Claim" button on a listing again, and clicking it prompts them to log in. It was only shown to signed-in users, so the owners it exists for never saw it.
- Fix      - Pressing Enter in the directory search box now filters the listings. It updated the address bar but left the results untouched, so the keyword had to be submitted again with the Search button.
- New      - Video URL is now a field on every listing type, so the listing editor in wp-admin can show and change a video a member submitted. The submission form has always asked for one, but nothing in the admin could display it.
- New      - The Media box in the listing editor now has a working photo gallery - add images, remove them, and see what is already attached. It previously rendered with no gallery control at all.
- Fix      - Upload buttons in the listing editor now open the media library. Any file field, such as a Job listing's Company Logo, printed an upload area that did nothing when clicked.
- Fix      - Selecting gallery images in the listing editor now survives saving. The choice appeared to work and was silently discarded, including when only one image was chosen.
- Fix      - A toggle field, such as a Job listing's Position Filled, now renders as a checkbox instead of a text box.
- Fix      - Job listings now have a Media section. They were the only listing type without one, even though the submission form offers photos and video for every type.
- Fix      - A configured payment gateway now reaches the Buy Credits page. With Stripe enabled and keyed, every pack still showed "Checkout unavailable" and no buy button was ever drawn.
- Fix      - A business claim with a proof file attached is saved again. Attaching a file made the request run out of memory, so the claim was never recorded.
- Fix      - With Google Maps as the provider, the directory map block now draws with Google alone. Leaflet also started on the same map, which left it broken.
- Fix      - Reviews in wp-admin have a Read full review link showing the whole text and the stars given per criterion, so a review is no longer approved from a 15-word excerpt.
- Fix      - Reply is offered only on approved reviews, in wp-admin and through the REST API. A reply to a pending or rejected review answered something visitors could not see.
- Fix      - Each review on a listing now shows the stars the reviewer gave per criterion, such as Food or Service, not only the overall rating.
- Fix      - With two listing grids on one page, each "Showing X-Y of Z" now counts its own grid. Both showed the last grid's numbers and neither moved with Load More.
- Fix      - Approving, rejecting or deleting a review in Listora > Reviews now updates the listing's star rating and review count. Existing counts are corrected by Rebuild Search Index in Listora settings.
- Fix      - Bulk Apply on the Reviews and Claims screens and the Claims Filter button work again. They showed Processing... and did nothing.
- Fix      - A logged-out visitor who clicks Claim or Report now sees a log-in prompt that says so. It always read "Log in to save listings", the favorites wording.
- Fix      - Unticking a toggle such as Position Filled on the frontend edit form now saves; it came back ticked after every update.
- Fix      - Listing Types: switching Services off now saves, and the member dashboard hides the services count and Manage Services button for that type.
- Fix      - A Listora Moderator saving a listing in wp-admin no longer empties its photo gallery and file fields, and a member editing their listing no longer loses photos an admin added.
- Fix      - A listing submitted from the website now gets its Country, State and City locations, so the Locations panel in wp-admin and the location filter show it.
- Fix      - "Listed by" no longer shows an account's login name; it uses the real name, or is hidden when there is none.
- Fix      - Save Draft no longer runs into the new-listing limit; only creating a listing counts, and a draft that cannot be saved now says why.
- Fix      - Save Draft is no longer shown on the Type step of Add Listing, where there is nothing to save yet.
- Fix      - Pending listings on the dashboard no longer show an empty More menu.
- Fix      - Admin notices no longer appear twice on the Listings and Categories screens.
- Fix      - The Business Hours time picker no longer shows a second box inside the field on some themes, and matches dark themes.
- Fix      - Members behind one shared network (an office, a campus) no longer run into each other's limits; each account has its own.
- Fix      - A listing's Country, State and City now follow its address when it is changed in wp-admin or the block editor, not only on the website.
- Fix      - A member editing a service no longer loses a photo an admin added to it.
- Fix      - The Services box in the wp-admin listing editor is hidden for listing types with services switched off.
- Fix      - When the bundled Credits SDK is missing, the admin no longer also claims another plugin is loading an older copy of it; one notice explains the fix.
- Fix      - The directory search bar no longer makes the page scroll sideways on phones with themes such as Twenty Twenty-Five; the Location field now fits its column.
- Fix      - The Add Listing step bar now shows every step on phones. The first and last steps were cut off at 390px on every theme.
- Security - A space curator can no longer add a non-listing or unpublished post to a BuddyNext space showcase, and the showcase total no longer counts rows it does not show.
- Improve  - Stripe and PayPal settings are now shown on the Credits tab by default. Setting up direct credit purchases previously required hand-written PHP, so the Credits tab offered to add packs while giving you nowhere to enter the keys they need.
- Dev      - wb_listora_pro_show_gateway_settings still hides those settings for a site that wants them hidden; pass __return_false.
- Dev      - Field::show_in_admin is now honoured, on render and on save, so a field can be kept off the listing editor. The property existed and defaulted to true but was never read.
- Dev      - wb_listora_get_template() now defines $view_data in template scope, so a template can read either $view_data['key'] or the extracted variable.
- Dev      - Migration 1.8.0 backfills the Video URL field onto existing listing types, creating a media group where none exists. A type's fields are stored in term meta, so the new default alone would only have reached fresh installs.
- Dev      - wb_listora_rest_prepare_dashboard_stats now also runs on cached responses, so fields a listener adds are not lost on repeat requests. Moderating a review in wp-admin now fires the same review hooks as the REST API.
- Dev      - wb_listora_submission_steps and wb_listora_submission_plan_step now receive the ID of the listing being edited (0 for a new one).
- Dev      - wb_listora_rate_limit_ip_counts_members restores per-IP limits for signed-in members; return true.
- Dev      - Any form with data-listora-confirm-form and a data-confirm-message now asks for confirmation with the Listora modal before it submits, when the listora-confirm script is loaded.

## [1.7.0] - 2026-09-01

Every price, credit figure and map now follows the site's own settings instead of a value baked into the code, and a switched-off feature stops advertising itself.

- Fix      - The Upgrade and account links in the admin now point at pages that exist. Three of them led to 404s on the store.
- Improve  - The Submission form style setting now says that adding or editing from inside the member dashboard always uses the single page form. The setting only governs the standalone Add Listing page, and nothing said so - so it looked broken to anyone testing it from the dashboard.
- Fix      - Changing the listing type in search now narrows the Features checkboxes to the ones that type allows, instead of leaving the previous type's list on screen. Any feature that no longer applies is unticked rather than left filtering results down to nothing.
- Dev      - Added wb_listora_get_feature_allowlist_map(), used by both the submission form and the search filters.
- Fix      - Submitting a listing with a feature its listing type does not allow is now refused with a clear error, naming the field. It used to return success while quietly discarding those features, so a member could not tell that part of what they chose had been thrown away.
- Dev      - wb_listora_refuse_disallowed_features restores the previous drop-and-accept behaviour for a site that prefers it.
- Fix      - Turning off Listing Submission now hides every invitation to submit, not just the dashboard button. The empty state still offered Add Your First Listing, and the form it led to then explained submissions were closed.
- Fix      - The dashboard header no longer leaves an empty bar when there is nothing to put in it.
- Dev      - Guardrail G18 fails the build on a frontend submission CTA that does not check the feature toggle.
- Fix      - Credit pack prices now show in your currency like every other price. The credits screen could show one currency while the rest of the site showed another.
- New      - Site Health warns you when WooCommerce is set to a different currency from Listora, since a member would then see one currency and be charged in another. Listora shows one currency everywhere rather than mixing them, so this is the place it can be spotted.
- Fix      - Your currency setting is now used everywhere a price appears. Prices entered before you changed currency kept showing the old symbol, because the code stored on the row outranked your setting - so a site switched to yen still showed dollars on older listings.
- Fix      - Search engines are told the same currency your visitors see. The structured data read WooCommerce's currency instead of yours, so a site set to yen displayed one currency and reported another - and invented one entirely on sites with no WooCommerce.
- Dev      - Guardrail G16 fails the build on a hardcoded map tile URL, G17 on a price rendered with a per-row or hardcoded currency.
- Fix      - The map on a listing now uses the map tile source you set in Settings. It ignored that setting entirely and always drew OpenStreetMap tiles, so a site that had configured its own tile server saw its choice applied to the submission map picker and nowhere else.
- New      - Site Health tells you when your maps have no tile source and will therefore draw on a blank background, with a link to the setting. It stays quiet on a site whose listings have no locations, since there is nothing to draw.
- New      - Listora now tells you when a page it created is not linked from any menu, and offers to add it. A page can be published, mapped and working while no visitor can reach it, and every admin screen reported success - so the one thing missing was the one thing nobody was told about.
- Improve  - It offers only pages people navigate to. Compare Listings and Buy Credits are reached from a button on a listing or a plan, so they are never suggested for a menu.
- Improve  - It adds to the menus you already use for Listora pages, which on themes with separate logged-in and logged-out menus means both - not just the one members see. A page you have deliberately placed in only one menu is left alone.
- Dev      - Documented what contract_version promises: it versions the shape of /settings/app-config and nothing else, not the values a field returns. See docs/REST-API.md.
- Fix      - A page whose feature is switched off no longer serves visitors a blank page. It returns a proper 404 instead, and Settings > Pages marks the row Feature off with what to do about it. Turning the feature back on restores the page exactly as it was.
- Fix      - Admin notices on Listora screens are visible again. The pages had no heading for WordPress to place notices after, so they were being dropped into a hidden tab panel - present on the page, readable by nobody.
- Fix      - The Settings screen no longer draws its header twice.
- Improve  - Listora admin screens now have a proper page heading, so screen readers announce where you are.
- Dev      - Added the is_available page-registration key, wb_listora_hide_unavailable_pages, and Page_Registry::key_for_page().
- Fix      - Links to a Listora page are no longer dropped because the page was edited. Whether a link could be shown was worked out in four different places, and one of them required the page to still contain the original block - so rebuilding your Compare page with your own layout removed the Compare link from the site.
- Fix      - No Listora link now points at a draft page a visitor cannot open.
- Improve  - A Compare page built with the old [listora_compare] shortcode is recognised as your Compare page, so the plugin does not offer to create a second one beside it.
- Dev      - Added wb_listora_get_public_page_url() and the default_shortcode registration key.
- Fix      - Editing one of the plugin's pages no longer creates a duplicate. Replacing the block on the Buy Credits page with your own layout made the plugin decide the page was not its own, create a second one at buy-credits-2, and point every Buy Credits link at the empty new page while the page you wrote sat orphaned.
- Improve  - A Listora page is created once per site and never re-created behind your back, so a page you delete stays deleted.
- New      - Settings > General > Pages offers Create page on any row reading Missing, so a deleted page can be brought back without hand-building one with the right block in it.
- Dev      - Added wb_listora_ensure_page() and wb_listora_create_page() as the single page-creation path, and the wb_listora_page_created action.
- Fix      - Deleting one of the plugin's own pages no longer breaks the links that pointed at it. The page mapping kept the deleted page's identifier, so links to it rendered empty and buttons quietly fell back to whatever other address they knew. The mapping now re-attaches to a page carrying the same block, exactly as it already did when the mapping was missing altogether.
- Fix      - After paying for credits, the order confirmation now links straight back to the listing you were part-way through. The link was lost in the checkout redirect, so members finished paying and were left on a receipt whose only listing link started a new one.
- Fix      - The Add Listing block now has a Form Layout control in the editor. The setting existed and was honoured, but was never shown, so a block saved as a wizard or single form could not be changed back and a site owner who altered Settings > Submissions saw nothing happen with no way to find out why.
- Fix      - A listing type restricted to certain Features & Amenities now shows only those on the Add Listing form. Every feature on the site was offered whatever the type, so the setting had no visible effect.
- Security - Features outside a listing type's allowlist are refused when a listing is saved. Only the form limited the choice, so a direct API call could attach any feature to any type.
- Improve  - A web address on its own is no longer accepted as a listing title. It became the business name on the card, the page and the permalink, which is what automated spam posting looks like. Names that contain a domain, such as Booking.com, are unaffected.
- Fix      - Validating a Pro licence from the upgrade screen works again. It was checking a licence server on a retired domain, so every key came back as "could not be validated" - which reads as a bad key rather than a broken check. It now asks the Wbcom store, where the licence actually lives.
- Fix      - Plugin links, documentation links and the author link point at wbcomdesigns.com. Several went to a domain that no longer resolves, and a few others to store pages that had moved.
- Security - Files uploaded to prove a business claim are stored under an unguessable name, and the claimant is no longer handed a direct link to their own upload. The file kept the name it was given, so an address like /uploads/2026/08/drivers-licence-scan.png could simply be guessed.
- Security - The companion-plugin installer only downloads from the Wbcom store over HTTPS. It previously installed whatever download address the store replied with, so a spoofed or compromised reply could have installed other code.
- Security - Changing the email address on an account now needs the current password, and the new address has to confirm before anything moves. It used to change immediately, so a stolen session or an application password was enough to take the address and then reset the password.
- Security - A member without publishing rights can no longer put a listing live by asking for the expired status. It skipped moderation, the terms gate and the duplicate check, and the page was readable by anyone with the link.
- Security - Photos and files can only be attached to a listing or service by the member who uploaded them. Media IDs were accepted on trust, so any file in the library could be attached to someone else's listing and its address published.
- Security - Services switched off by their owner are no longer readable by the public. Asking for them by status, or by their own address, returned the title and price of a service the owner had deliberately hidden.
- Security - Credits are no longer granted for an order nobody has paid for. Cash on Delivery, cheque and bank-transfer orders move to processing while still unpaid, and the mapped credit pack was credited at that moment - a buyer could order, receive credits, spend them and never pay. Credits now wait until the payment is recorded, including when a shop marks a cash order completed later.
- New      - Listings on a plan that renews itself now do so from the member's credit balance instead of expiring. If the balance will not cover it the listing pauses rather than expiring, and comes back on its own the moment they top up.
- Dev      - New `wb_listora_should_expire_listing` filter lets an extension keep a listing alive at the moment the expiry sweep would retire it, and `wb_listora_renew_listing()` runs the ordinary renewal from code that has no REST request to hand.
- New      - Going to buy credits from the listing form no longer loses the listing. It is saved as a draft first, and the credits screen offers a link straight back to it, opened on the plan you were choosing.
- Fix      - Autosave and Save Draft work throughout the form. Both were rejected until the Terms of Service box on the final step was ticked, and the failure was never shown, so nothing was saved while you were still typing.
- Fix      - Every autosave now updates the same draft. Only the first one was stored; later ones were turned away as duplicates while the form still reported "Draft saved".
- Fix      - Editing a listing no longer demands the Terms of Service box be ticked again. A saved draft still requires acceptance before it goes live, and that acceptance is now recorded against the listing.
- Fix      - A draft saved before the Terms of Service step no longer records an acceptance that was never given, which had pre-ticked the box on the way to publishing.
- Improve  - The Buy Credits link on a plan you cannot afford is a full-size tap target on phones, rather than a line of text under half the usual size.
- Improve  - Service prices follow the site currency everywhere they appear, so a directory trading in yen or euro no longer shows dollar amounts on listing pages and the member dashboard.
- Improve  - Zero-decimal currencies such as JPY render without decimal places, and whole amounts drop the trailing zeros.
- Improve  - The submission map picker draws the tile source configured in Settings > Maps, matching the directory map instead of always loading OpenStreetMap.
- Improve  - A directory with no tile source configured shows an unstyled picker rather than quietly loading a third party's tiles; panning, zooming and dropping a pin still work.
- Fix      - Members who buy credits through a mapped WooCommerce, MemberPress or Paid Memberships Pro product can see their Credits tab and balance again.
- Fix      - A directory selling credits only through a mapped product no longer tells members that credits are not on sale.
- Fix      - The Credit Transactions screen shows credit counts, so a 50-credit purchase reads as 50 rather than 5000.
- Fix      - The Credits Issued and Credits Used totals report credits instead of raw ledger values.
- Fix      - The Item ID column shows a dash on top-up rows instead of a meaningless zero; the purchase reference remains in the Note column.
- Fix      - The refund dialog lays out as a centred panel with its fields stacked and aligned.
- Fix      - Total Revenue follows the site currency instead of always showing a dollar sign.
- Fix      - Turning the Listing Submission feature off hides the dashboard Add Listing button, and the Add Listing page explains that new listings are closed rather than rendering an empty screen.
- Dev      - New `wb_listora_credit_purchase_paths()` reports which credit purchase routes are live, replacing three separate answers that could disagree with each other.
- Dev      - New `wb_listora_credit_purchase_paths` filter lets an extension declare its own purchase route.
- Compat   - The bundled Wbcom Credits SDK is updated to 1.6.0, bringing gateway and adapter fixes that a forked copy had been holding back.
- Fix      - The directory's no-results empty state could still offer an Add a listing button after submissions were turned off, leading to a page that said new listings were closed. It is now hidden along with every other submission invitation.
- Fix      - Turning off new submissions no longer blocks editing an existing listing. The page used to show "New listings are closed" before checking whether you were editing, so an owner following an Edit link on their own listing saw that message instead of their listing.
- Fix      - Uploading photos in the submission form works again on WooCommerce sites. WooCommerce redirects members without publishing rights away from wp-admin, and the wizard's photo picker posted through wp-admin, so gallery and custom-image uploads had no working path for exactly the members submitting listings.
- Improve  - Photos uploaded through the submission form are now attached to the listing they belong to, so they appear under it in the Media Library instead of the Unattached pile.
- Fix      - Permanently deleting a listing now deletes its featured image and gallery photos with it, instead of leaving every uploaded file behind on disk. An image still used by another listing is left alone.
- Fix      - Uninstalling the plugin now removes listing images along with everything else, instead of leaving gallery photos behind on any listing created before 1.7.0.
- Dev      - New `wb_listora_delete_listing_media` filter turns off the image cleanup above for an owner who wants images kept; `wb_listora_listing_media_deleted` action fires with what was removed.
- Fix      - Buying credits directly with Stripe or PayPal (outside a WooCommerce, MemberPress, or Paid Memberships Pro product) now completes. Direct checkout was missing a required pricing configuration, so every attempt failed before reaching the payment gateway.
- Fix      - If the payment confirmation from the gateway is slow or does not arrive, credits now still land when you return to the site after paying, instead of never being added.
- Fix      - The credits screen no longer tells you credits have been added before they actually have. It now says payment was received while crediting is in progress, and confirms once your balance updates.
- Fix      - Settings and Credits screens no longer show misaligned field columns, labels sitting flush against the card edge, or fields spilling outside the card padding, wherever in the page a section renders.
- Fix      - Currency and product dropdowns in the admin no longer clip the bottom of their text.
- Fix      - The Save/Reset bar on long settings screens, such as Credits, now stays visible as you scroll instead of being left far up the page.
- Fix      - Admin buttons and links share one consistent style across the whole plugin section, instead of some picking up the active theme's button styling.
- Dev      - Admin RTL stylesheets are now generated at build time from their LTR source instead of hand-maintained, so they can no longer drift out of sync.
- Dev      - Deleting one of the plugin's pages now clears its page-mapping option immediately rather than leaving it pointing at a deleted page until next read. New `wb_listora_page_mapping_forgotten` action.

## [1.6.0] - 2026-08-18

Makes the interactions the interface already advertised actually work, gives automation and webhooks a published contract, and enforces Terms of Service acceptance on the submission API. Ships in lockstep with WB Listora Pro 1.6.0.

`WB_LISTORA_DB_VERSION` moves to 1.6.0 and the migration runs on activation.

### Added
- `wb_listora_onboarding_checklist` filter opens the dashboard setup checklist to extensions, with the returned items shape-guarded so a third-party entry missing a key cannot fatal the dashboard. Pro uses it to add the monetization path.
- `wb_listora_directory_is_operational()` reports whether an install is a working directory regardless of whether the setup wizard was walked. Free's onboarding notice used this judgement privately; Pro's setup banner needed the same answer and had no way to ask.
- Listing photos render as a carousel with arrows, dots and a thumbnail strip, all driven by one handler so they cannot disagree.
- The featured-image zone accepts a dragged file. Uploads go through `POST /wp/v2/media` and share the media modal's commit step, so a dropped image and a picked image land in identical state and obey the same size cap.
- Members can assign amenities from the frontend submission and dashboard edit forms; the write path preserves amenities an administrator set from wp-admin.
- Tags filter search, are returned as a facet, and render as chips linking to a filtered directory.
- A listing's video is embedded on the listing page through `wp_oembed_get()`, so every provider WordPress supports works.
- Service create, edit and delete from the member dashboard.
- A published automation trigger registry with a versioned JSON schema per event, so subscribers can discover what exists instead of reading source.
- `categories` on `POST /submit` for clients that own the complete category set.
- `wb_listora_before_related_listings` and `wb_listora_after_related_listings`, both receiving the related query so a child theme can inspect what is about to render.
- `wb_listora_decode_text()`, the single decoding rule for human-facing API strings.
- `wb_listora_sanitize_tile_url()`, the single sanitizer for a map tile template, shared by the settings screen and the settings-import endpoint.
- Per-listing-type feature allowlists. Features were global, so a site running Jobs and Classifieds on separate pages offered classified amenities on the Jobs filter and vice versa (BC 10213603029). A type now carries `_listora_allowed_features` alongside its existing category allowlist, editable in the Type Editor. Empty means no restriction, so every existing type keeps offering every feature until an owner narrows it.
- `wb_listora_get_terms_for_listing_type( $taxonomy, $type_slug, $args )`, the one place that resolves which category or feature terms a listing type offers. The search filters and the submission form both read it, so the two cannot drift (BC 10213705391).
- `\WBListora\Core\Image_Schema`, the single builder for every `featured_image` payload.
- `\WBListora\Core\Cache::ttl()`, which resolves a cache-lifetime setting and returns 0 for "disabled".

### Changed
- Terms of Service is mapped ONCE. Settings gains a page picker (choose the terms page the site already has - no page is ever created, and no ID to look up), with an external URL field for sites whose terms live elsewhere. The submission block's `Terms Page ID` control is gone and its `termsPageId` attribute is deprecated but still honoured. Previously the link was configured in two unconnected places, so mapping one left the other surface - form or mobile app - with no link, and mapping both meant doing the same job twice in two formats. New `wb_listora_get_terms_url()` resolves it for every surface.
- Health Check verifies the search index is USABLE, not merely that its table exists. An empty-but-present index is reachable in normal operation and makes search return nothing while every card stays green; a missing FULLTEXT index degrades keyword search the same silent way. Empty-with-listings fails, missing FULLTEXT and a large shortfall warn, and both offer the Rebuild Search Index control. Zero published listings with an empty index still passes.
- The admin icon picker offers exactly the icons the front-end renderer can draw. It previously enumerated the full Lucide set while the renderer knew a fraction of it, so most selectable icons rendered as nothing.
- `featured_image` is one shape on `/search`, `/detail` and `/related`. The published set is the union of what the three previously returned, so no client loses a field; a missing size is always a string and a listing with no image is always `null`.
- Every human-facing string leaves REST decoded. Whether a value arrived decoded previously depended on which line of PHP built it.
- Review criteria saved against a listing type are read by the review form, the detail tabs and the averages.

### Fixed
- A review awaiting approval keeps its confirmation. The form reported success and then reloaded 2s later; a pending review is not rendered in the list, so the reload destroyed the only signal and showed nothing in its place. Approved reviews still reload, where the list is the confirmation.
- Owner and member screens describe the same site identically. Every credits surface used to answer "can a member buy?" from different inputs: the dashboard tested for a direct payment gateway, the Buy Credits block tested whether packs resolve to a checkout URL. A pack sold as an external product satisfies the second and not the first, so the dashboard told members to contact the administrator on sites that were ready to take their money. New `wb_listora_get_monetization_status()` publishes one question (disabled / no packs / needs gateway / ready) that Pro answers; every surface reads it, and owner and member wording are separated so a member is never asked to do the owner's job.
- Brand-coloured text meets the 4.5:1 AA floor whatever accent the site uses. A brand colour is picked to stand out on a surface, not to be read as 11px text on one, and BuddyX's default #ee4036 measured 3.62:1 on white and worse on tinted washes - so secondary buttons, type badges, active tabs and counts failed on every site that never changed the theme accent. Small brand text now resolves through the new `--listora-primary-text`; backgrounds and borders keep the true brand. `--listora-fg-muted` is also no longer bridged to a theme's decorative muted colour. White text on a brand BACKGROUND is deliberately unchanged so Listora's buttons keep matching the theme's; see docs/architecture/CSS-ARCHITECTURE.md for the one-line opt-in.
- The listing header address read "247 West Broadway, Manhattan, NY 10013, Manhattan, NY" - the stored `address` is often already a formatted line containing the city and state, which were then appended again. `wb_listora_format_address_line()` now skips components already present in the street line, and appends `postal_code`, which it never considered: a site storing a bare street plus separate parts had the code stored and never rendered on any listing header.
- Every member-dashboard tab titles the page after itself. The dashboard is one page - usually called "My Listings" - so Credits, Profile, Reviews and Claims all announced themselves as My Listings in the browser tab, the history entry, the bookmark and to a screen reader. Fixed server-side via `document_title_parts`, because the tabs navigate rather than toggle; a JS-only fix passes a click-through and fails every direct load. Labels come from the new `wb_listora_get_dashboard_tab_labels()` map that the sidebar renders from, so the two cannot drift.
- Upgrading writes the previously-implicit OpenStreetMap tile source into `map_tile_url`. Removing the hardcoded fallback was right - a product should not silently lean on a third party's infrastructure at volumes their usage policy forbids - but removing it alone would have blanked every existing map on upgrade. The migration preserves the behaviour and makes it visible and editable instead; fresh installs still start blank.
- A tile URL keeps its `{z}`/`{x}`/`{y}` placeholders when saved. The settings screen sanitized the field with `esc_url_raw()`, and the comment above it asserted that this preserved the placeholders; it does not. Curly braces are not legal URL characters, so every save rewrote `https://tiles.example.com/{z}/{x}/{y}.png` to `https://tiles.example.com/z/x/y.png` and Leaflet then requested that literal path for every tile. The value looked saved, the map looked blank, and nothing reported an error. The new `wb_listora_sanitize_tile_url()` percent-encodes the braces, lets `esc_url_raw()` reject anything that is not http(s), and restores them - so a hostile scheme is still refused. `POST /settings/import` writes the same key and now shares the helper rather than keeping its own rule.
- The setup wizard collects a map tile server. It offered "OpenStreetMap (Free) - works immediately", wrote only `map_provider`, and left `map_tile_url` empty, so a fresh install finished setup and met "The map is not available" on the directory page. The step now asks for the tile URL and attribution, and says plainly why no default ships. Leaving it blank is still a valid answer and still writes nothing: a fresh install must not serve OpenStreetMap's public tiles by default, which their usage policy forbids at product scale and which the mobile app would ship as its tile source.
- A site running Google Maps renders its map again. 1.6.0 added a guard that shows "The map is not available" when no raster tile URL is set, but Google is not a raster-tile provider: it draws its own basemap and Pro's Google_Maps sets `tileUrl` to `''` on purpose. Every Pro site on Google Maps therefore lost its directory map and was told to configure a tile source Google would never request. The guard now reads the provider from the filtered map config -- which Pro sets only once Google is genuinely live -- so Google renders, and a Free site that picks Google without the add-on still gets the notice.
- The two affordances that offer to fix an unconfigured map now arrive somewhere useful. Both the block's "Open Map settings" link and the dashboard checklist's map item pointed at `tab=map`, but the registered slug is `maps`, so the settings screen silently fell back to General and the owner never saw a map setting.
- Editing a service loads the category it is filed under. The category `<select>` carries no `data-wp-bind--value`, so it is an uncontrolled element that only `editService` can populate, and it set the other five fields but not this one -- the member edited blind, with the dropdown reading "Select a category" however the service was actually filed. The stored category was never at risk: `saveService` omits `categories` when the select is empty and the route writes only the fields it was sent, so saving from that state preserved the assignment (verified against the live route). A display defect, not the data loss it looked like.
- Preview Your Listing names the features you ticked. Feature checkboxes carry the term id as their `value` and the feature name only as adjacent text, and the preview read `value`, so a member reviewing their listing saw "Features & Amenities: 193" and could not tell what they had selected. A checkbox in an ARRAY field now previews its own visible label, which covers custom checkbox-group fields too; a standalone yes/no checkbox keeps its tick, so a boolean does not render as "Closed: Closed".
- Service Categories is manageable from wp-admin. The `listora_service_cat` taxonomy was registered and the member dashboard's service form rendered a select from it, but no screen was ever registered to create the terms -- so the dropdown was permanently empty, the documentation pointed at a Listora -> Service Categories menu that did not exist, and an owner had no way to fill it without WP-CLI. Registered alongside the other content taxonomies, in the menu, the submenu-highlight map and the menu order (BC 10217677159).
- Preview Your Listing groups an array field into a single row. Each ticked feature emitted its own `<dt>`, so choosing four features repeated the "Features & Amenities" heading four times. An array field is one answer with several parts, so it now reads "Features & Amenities: WiFi, Parking" on one row. Keyed by field name, so two array fields that share a heading cannot merge into each other (BC 10217547658).
- Saving a NEW listing type, and Reset Settings, both toasted on success and then destroyed the toast by navigating away - the confirmation now travels through the redirect as a URL flag and renders server-side on arrival. Reset is destructive and irreversible, so silence there was indistinguishable from failure.
- The submission form no longer deletes the categories it cannot display. `category` now speaks for the one slot the form renders and preserves the rest.
- A listing holding a category outside its type's allowed list is editable again; the allowlist governs what may be newly picked, not whether an existing listing can be saved.
- A cache lifetime of 0 disables caching instead of writing a permanent entry, on both the search and facet caches, on read as well as write. The migration clears entries the previous behaviour wrote.
- The Rebuild Search Index button schedules a rebuild; it previously had no handler at all.
- The map picker renders, drags and writes back coordinates on the wp-admin listing editor.
- The dashboard favourite control sits over the card image and receives its own clicks.
- Claim approvals and rejections made from wp-admin fire the same action the REST path fires, so the audit log, webhooks and notifications see them.
- Category names containing an ampersand display correctly wherever they surface.
- Page creation is deferred until WordPress has a rewrite object, so a site missing a canonical page no longer white-screens on the front end after an update.

### Security
- Terms of Service acceptance is enforced on `POST /submit`. A submission with `agree_terms` absent previously returned 201 with no consent recorded anywhere. This is a breaking change for integrators posting from their own client, and for sites that set the submission block's `showTerms` to false: both opt out with `add_filter( 'wb_listora_require_terms_acceptance', '__return_false' )`. The default fails closed because it is a legal gate.

## [1.5.0] - 2026-08-12

Adds split-shift business hours and member blocking, corrects a credit unit mismatch that showed the wrong balance, closes a data-exposure gap on listing services, and makes the plugin fully translatable. Ships in lockstep with WB Listora Pro 1.5.0.

Minor rather than patch: this wave adds database indexes, and production rule 4 reserves schema changes for a minor release at minimum. WB_LISTORA_DB_VERSION moves to 1.5.0 and the migration runs on activation.

### Added
- `wb_listora_get_currency_format()` resolves symbol, position and decimal precision for a currency code, with a `wb_listora_currency_format` filter. `/settings/app-config` publishes `currency_symbol`, `currency_position` and `decimals`; without them native clients rendered prices through `Intl.NumberFormat` as "US$35.00" rather than the site's "$35.00".
- `wb_listora_get_map_tiles()` resolves raster tile URL and attribution, with a `wb_listora_map_tiles` filter. `/settings/maps` publishes `tile_url` and `tile_attribution`; the tile source was previously a literal inside the listing-map block, so native clients had none and Android rendered a blank map.
- `Search_Indexer::purge_orphans()` sweeps `search_index`, `field_index`, `geo` and `hours` for rows whose listing no longer exists.

### Fixed
- Service reads inherit the parent listing's visibility. `GET /listings/{id}/services` and `GET /services/{id}` are public by design but had no `post_status` check, so a draft, pending, rejected or awaiting-credits listing served its service titles, descriptions and prices to anonymous callers.
- Orphaned rows are purged by the daily cleanup rather than only by `wp listora cleanup`. The 1.4.1 backfill also never covered the four index tables: `Listing_Data_Eraser::purge_orphans()` deliberately skips them because `Search_Indexer` owns them, and `Search_Indexer` had no backfill. A stale `search_index` row keeps its old status, and the search engine selects candidates from that table with no join to `wp_posts`, so orphans inflated result totals and page counts.
- `wb_listora_format_currency()` honours the resolved position, and zero-decimal currencies such as JPY no longer render two decimal places.

### Performance
- `KEY idx_status_created (status, created_at)` on `reviews` and `claims`. The moderation screens filter by status and sort by date, and no composite satisfied both, so MySQL walked `idx_created` and discarded non-matching rows. Measured on 9,127 reviews: `EXPLAIN` `filtered` moves 10% to 100%, and the query at offset 1500 goes from 5.74ms to 1.59ms. Claims additionally loses `Using filesort`.
- `KEY idx_event_listing (event_type, listing_id, count)` on `analytics`. Sorting the admin listings table by Views builds a derived table over the whole analytics history; the existing key leads with `listing_id` so a `WHERE event_type=… GROUP BY listing_id` could not use it. Measured on 28,014 rows: 21.2ms to 5.5ms, and the derived table becomes a covering index scan.
- Admin Reviews batches its per-row `get_user_by()` and `get_permalink()` calls. Measured on a 50-row page: 46 queries to 4.

### Changed
- `wp listora cleanup` reports index-table orphans in its purge count; it previously counted only the data tables.

### Added (2026-08-08 to 08-12 wave)
- Business hours hold up to three ranges per day (`slot` column). `wb_listora_normalize_hours()` is the single interpretation every reader must use; `wb_listora_max_hours_slots()` caps every writer. Five readers each had their own interpretation and four were wrong, all failing silently.
- Member blocking: block from the review card, unblock from the dashboard. `wb_listora_hidden_review_authors()` resolves the viewer's block list.
- `wp listora repair-locations` and `wp listora repair-credit-ledger`, both dry-run by default. The credit repair appends a correcting adjustment, records the ledger IDs it settled so a re-run cannot double-pay, and never claws back.
- `Credits::award()` is the single money-mode-aware top-up seam; callers reaching `topup()` directly bypass the conversion.
- Bulk Edit / Quick Edit for listing type, bound to the plugin-owned `listora_type` column (`bulk_edit_custom_box` never fires for core columns).
- Filters `wb_listora_social_platforms`, `wb_listora_credit_pack_sizes`; action `wb_listora_migrated_hours_unreadable`; meta `_listora_migrated_hours_raw`.

### Fixed (2026-08-08 to 08-12 wave)
- Dashboard Favorites listed nothing for every member: `ORDER BY id` on a table whose primary key is the composite `(user_id, listing_id)` and which has no `id` column. Logged as `WordPress database error`, which is neither a fatal nor a warning.
- Credits were awarded and spent in the ledger's minor units, so a 50-credit purchase credited 0.50. The REST balance now declares `balance_units` and adds `balance_money` + `currency`; `balance` keeps its previous meaning for shipped clients.
- `format_hours_schema()` skipped entries with no `day` key, so every member-submitted listing published an empty `openingHoursSpecification`; the page rendered hours correctly throughout.
- Saving a listing in wp-admin erased its location.
- A single-type directory rendered an unusable Add Listing form.
- Admin notices carried a class excluded by the notice renderer and shipped invisible; `bin/coding-rules-check.sh` Rule 10 now fails the build on a notice without `listora-notice`.
- Review headline counted authors the viewer had blocked, so a listing showed "5 reviews" above 4. `get_rating_summary()` and `get_review_distribution()` are both block-aware.
- Sitemap toggle dropped only `listora_listing`, leaking every other Listora post type.
- Notification email plain-text part carried the previous email's listing.
- Competitor migrators passed source business hours through unmapped and reported success; unreadable values are now preserved under `_listora_migrated_hours_raw` and reported.
- `setup_complete` was read from two sources that could disagree.
- Reviews from deleted accounts render "Former member"; privacy-anonymized rows (user_id 0) render "Anonymous".

### Changed (2026-08-08 to 08-12 wave)
- Full i18n: 284 previously untranslatable strings exposed, JS layer translated via `src/utils/i18n.js`, ten locales complete. WordPress 6.5+ prefers `.l10n.php` over `.mo`, so a stale one silently shadows correct translations while every catalogue check reports 100%; `bin/coding-rules-check.sh` Rule 11 fails the build on a `.l10n.php` older than its `.po`, and `bin/build-release.sh` regenerates them at package time.
- `bin/coding-rules-check.sh` Rule 12: every `data-wp-interactive` namespace must have a registered store. A namespace with no matching `store()` call resolves to nothing, silently, with a clean console.
- `bin/build-release.sh` gains a coverage gate: it previously asked only whether the smoke walk found anything, never whether it looked, so a 10%-coverage walk would open the gate once its failures were fixed.
- Smoke runbook gains a `[CORE]` must-run set and cross-cutting checks 7-10 (no database errors, counters agree with what they count, visible means computed-visible, translated means rendered-translated). Each traces to a bug that shipped past the previous checks.

## [1.4.1] - 2026-08-04

Hardens the plugin against corrupted or unexpected stored data, and completes cleanup when a listing is permanently deleted. Ships in lockstep with WB Listora Pro 1.4.1.

### Fixed
- Select, radio and multiselect options added through the listing type editor no longer produce a fatal on the submission form. Options are normalized to a canonical `{ value, label }` shape both on read and on save, so already-corrupted sites heal without a migration.
- Permanently deleting a listing now removes its reviews, review votes, favorites, claims, services and analytics rows. Trashing keeps everything, so restore stays lossless.
- Corrupted or legacy-shaped stored data renders safely instead of fataling: dashboard statistics cache, gallery, social links, review reports, and values supplied by extensions to the calendar, categories and review-criteria hooks.

### Added
- `wb_listora_listing_data_deleted` and `wb_listora_purge_orphaned_listing_data` actions let extensions clean their own listing-scoped data alongside the core cleanup.

### Changed
- `wp listora cleanup` removes records orphaned by listings deleted on earlier versions.

## [1.4.0] - 2026-08-02

Mobile-app password sign-in, with the owner switch and brute-force defences that route requires. Ships in lockstep with WB Listora Pro 1.4.0.

Minor rather than patch: this wave adds a feature and a setting, and production rule 7 reserves patch releases for bug fixes only.

### Added
- `POST /listora/v1/auth/app-password` trades a member's WordPress password for a core Application Password, so the app can offer the password members already have instead of only the browser approval screen. `wp_authenticate()` does the authentication, so every `authenticate` filter on the site still runs.
- Settings > Advanced carries an App sign-in switch (`wb_listora_app_password_login`, default on). Turning it off stops new exchanges without signing out members who already have the app.
- Reconnecting from the same install prunes older credentials carrying that `app_id`, so a member's application-password list stops growing on every reconnect. A different `app_id` is left alone, so a phone never evicts a tablet.
- The app-config `auth` block advertises which sign-in doors this site offers, so the client never renders a path the site will refuse.
- New filters `wb_listora_app_scheme`, `wb_listora_app_connect_schemes`, `wb_listora_app_connect_bridge`, `wb_listora_app_password_login_enabled`; new action `wb_listora_app_credential_issued` (deliberately not passed the credential).
- New filter `wb_listora_dedupe_recurring_hooks` - a hook => Action Scheduler group map, so a plugin can register its own recurring jobs for the duplicate-pending sweep.

### Fixed
- Members can delete their own listings again; the permission check refused the owner and admitted only administrators.
- The cron dedupe sweep covered 4 of Free's 7 recurring jobs and none of Pro's. Its list named `wb_listora_email_log_prune`, a transposed name matching nothing, and `dedupe_pending_batch()` takes one Action Scheduler group for the whole batch, so Pro's hooks were swept against Free's group and silently found nothing.
- `$view_data` is a hand-built whitelist and dropped anything `wb_listora_card_view_data` added, so an extension's card additions never reached the templates.
- The single-form submission layout no longer emits `hidden` on its own steps, and `wb_listora_submission_plan_step` now passes `$is_single_form` so an extension's step can do the same rather than depending on a non-`!important` CSS override.
- Status colours meet contrast requirements in dark mode.
- The owner contact form and the Pro lead form share one submit path, so a listing renders one working form instead of two competing ones.

### Security
- Sign-in failures answer identically for a wrong password and a nonexistent username, so the endpoint cannot enumerate accounts.
- Failed exchanges are throttled on two independent buckets (per address and per account) before any credential is read; only wrong passwords count, so a disabled switch or a 2FA hand-off cannot lock out an honest member.
- A site running two-factor authentication is never bypassed - the exchange answers 409 and returns the member to the interactive flow.
- The account password is never stored, logged or echoed, and the response carries `Cache-Control: no-store`.

### Dev
- The server advertises its own contact and lead-form routes; clients no longer hardcode them.
- Manifest refreshed for the wave: +2 REST routes, +6 fired hooks, +1 setting.

## [1.3.0] - 2026-07-27

Product-wide money-flow and data-integrity audit. Ships in lockstep with WB Listora Pro 1.3.0.

### Changed
- Listing submission now requires an account; anonymous guest submission and its email-verification step were removed (guests could never upload media, so the flow always dead-ended). The block "Require Login" control and the inert `enable_guest_submission` flag were removed to match.

### Fixed
- Credit surfaces (submission form, dashboard) no longer render on installs with no configured purchase path; both route through the canonical `wb_listora_should_show_member_credits()` gate.
- The SDK credit `Consumer` is money-mode aware, so a per-listing credit fee is charged at full value instead of roughly 1/100th (minor-unit mismatch).
- A site-configured Buy Credits override URL is honored on every credit CTA via a shared `wb_listora_get_credit_purchase_url_override()` helper.
- `pending_verification` is now a single-sourced status with a label and valid transitions; `Status_Manager::custom_statuses()` drives registration, the transition map, and the label list.
- REST `PUT /settings` routes through `Settings_Page::sanitize()`, so array settings and blank list-limit defaults can no longer be corrupted by a headless client.
- Activation mirrors `directory_page` into settings; the dead duplicate `maybe_create_pages()` was removed.

### Dev
- Free no longer reads the Pro `wb_listora_pro_credit_packs` option (INV-12c); Pro answers the `wb_listora_has_credit_purchase_path` filter.
- Free and Pro keep a byte-identical `payments` table definition.
- Custom capabilities and their uninstall removal derive from one map; uninstall never strips WordPress core capabilities.
- SDK `Consumer` and direct gateways are money-mode aware; new `Credits::cancel_hold_by_id()` cancels a specific reservation.
- New `bin/audit-guardrails.sh` (local-CI stage 2.3): rating source, Free-Pro option boundary, payments schema, and credit-surface gating.

## [1.2.2] - 2026-06-26

### Fixed
- Bundled Credits SDK and license/update SDK sources (`libs/wbcom-credits-sdk/src`, `libs/edd-sl-sdk/src`) were stripped from the 1.2.1 package by an unanchored `src` exclude, disabling credit-based features and auto-updates on fresh installs. Distribution excludes are now root-anchored (`/src`, `/bin`, `/tests`) so bundled libraries always ship complete.
- `bin/build-release.sh` now asserts every bundled `libs/*/src` tree actually landed in the finished zip and fails the build if any is missing.

### Changed
- Missing or incomplete bundled libraries now degrade to a soft admin notice (dependent features disabled) via a single `wb_listora_require_bundled_lib()` guard, instead of risking a fatal error.

## [1.2.0] - 2026-06-10

### Added

- **Background imports** (`bcf7aeb`, `0b84d0b`): demo packs and large CSV imports run on Action Scheduler batches - resumable, idempotent (row fingerprinting), with a REST progress endpoint, live progress widget, and per-column field-mapping UI.
- **Analytics-lite view tracking** (`81e709f`): per-listing view counts on the dashboard, an admin Views column, and a REST field; supersedes itself when Pro analytics is enabled (`2114d0a`).
- **Email template editor MVP** (`cc58535`): per-event subject/body overrides under Settings > Notifications, honored on REST and cron send paths (`aefd54d`).
- **Bulk-edit listing actions** (`b74e91f`): approve/reject/feature/unfeature/assign-category via core bulk_actions, guarded by `Status_Manager::is_valid_transition`.
- **One-click unsubscribe** (`13a90e9`): RFC 8058 signed-token unsubscribe controller (`/listora/v1/unsubscribe`) wired into marketing email footers; review_reminder opt-out on profile + admin toggles.
- **WP privacy tools** (`e4ede4d`, `29c523b`, `5de3bbc`): personal-data exporter + eraser for claims, reviews, favorites; reusable rating-recompute entry point (`3cd9d74`).
- **Review-reminder event** (`bed3f7c`) and **Open now / Closed badge** on listing detail from `listora_hours`, timezone + overnight aware (`400e747`).
- **HivePress migrator** (`2f32196`) - listings, categories, images, reviews via Migration_Base.
- **Inline dashboard add/edit forms** (flow-closure wave): the submission block renders inline in My Listings via `?action=add|edit`.
- **Submission form style setting**: Settings > Submissions chooses wizard vs single page form site-wide; the block's `layoutMode` default became `default` (defers to the setting, explicit editor choices win) + `wb_listora_submission_layout_mode` filter. Side fix: the single-form CSS hid `__stepper` but the template renders `__progress` - the wizard progress bar leaked into every single-form context.
- **Field-aware validation copy**: `requiredFieldMessages` map in `listoraI18n` (filter `wb_listora_required_field_messages`) - the Media step now prompts "Add a featured photo to continue."; `requiredFieldError` is finally localized.
- **New hooks**: `wb_listora_search_resolved` (`b6dabd1`), `wb_listora_dashboard_credit_row_actions` (`fa16309`), `wb_listora_{before,after}_dashboard_favorites` (`13ddecb`), `wb_listora_show_credits` (credits surfaces become gateable - Pro's new Monetization toggle answers it).

### Changed

- **New release gates** (BC #9989784605 retro): PHPStan paths now include `blocks/` (28 latent type findings fixed - `strtotime`/`filemtime`/`get_permalink`/`wp_json_encode` false-flows), `bin/check-block-attr-guards.py` enforces the floor-guard rule as coding-rules Rule 7 (block attributes are untrusted server-side input), and `docs/qa/journeys/system/adversarial-block-attributes.md` fuzzes every registered block through the block-renderer REST as part of the smoke.
- Dashboard sidebar restyled as an elevated card panel (`142e256`); mobile tab-rail scroll affordance (`4c95242`); view counts render `0` instead of hiding (`99a5003`).
- Hours builder gives live Open-24h / Closed feedback (`0edbe56`, `1d631e0`); customer-facing `--sm` buttons meet the 40px tap-target floor (`15ecfd8`); featured images get an alt-text fallback (`fe0737c`).
- Database migrations run eagerly on plugins_loaded after an update (`ce83bb6`, BC #9970182629).

### Fixed

- **Search_Engine page/per_page=0 fatal** (BC #9989784605 family): `parse_args()` now floors `page` and `per_page` at 1 - a saved Featured block with `count: 0` or Grid with `perPage: 0` hit the page-count division at `class-search-engine.php:112` uncaught. Found by the new adversarial block-attribute matrix (480 REST calls, every block x numeric attribute x {0, -1, -999999, 0.4, 999999, "abc"}), not by a customer. Blocks also clamp `count`/`perPage` at the assignment + `"minimum": 1` in their schemas.
- **Featured block columns=0 fatal** (BC #9989784605): the block-renderer REST API and saved content bypass the editor's JS-only `min: 1`, so `columns: 0` hit the carousel dot-count division uncaught (`DivisionByZeroError` - editor preview 500, fatally truncated page for visitors). `render.php` now floors columns at 1; Grid + Categories get the same clamp (their `--*-columns: 0` collapsed the layout); all three block.json schemas declare `"minimum": 1` so attribute validation rejects 0 outright. Regression journey: `regression/featured-columns-zero-fatal.md`.
- **Background import stuck at RUNNING** (`3b439b8`, BC #9977212594): AS does not retry failed actions - chunks now self-requeue up to 3 consecutive failures then mark the run failed; FAILED is terminal (no finalize/DONE overwrite, no resurrect).
- **Featured block silent disappearance** (`14bcc37`, BC #9977213192): canonical empty state instead of a bare return.
- **Services panel far below listings** (`8026b89`, BC #9976599203): Manage Services opens as a modal dialog with Esc/backdrop/X close and focus return.
- **Active filter showed non-published listings** (`fd52cf5`, BC #9962484094): `active` now requires `publish` status.
- **Favorites tab not theme-overridable** (`13ddecb`, BC #9977212895): extracted to `templates/blocks/user-dashboard/tab-favorites.php`.
- **Docs buttons 404** (`8197d4c`, BC #9919933465): store docs are one page with `#{slug}-ls` anchors; all sections mapped, Pro sections included.
- **Submission map picker stacking** (`cd268b3`, BC #9976402618): `isolation: isolate` confines Leaflet below fixed theme headers.
- **Double clear icons in search** (`4ee2e2b`, BC #9962442616): native `::-webkit-search-cancel-button` suppressed.
- **Post-submission message alignment** (`8f0c101`, BC #9962418696): success card capped at 520px and centered; buttons stack on mobile.
- Import pipeline hardening: pending-only enqueue idempotency unblocks multi-chunk runs (`b359c1e`); CSV upload no longer aborted mid-flight (`59cfb19`).

### Removed

- Dead `src/blocks/listing-detail/view.js` + build artifacts (`b19eb28`, BC #9977213076) - the shared IAPI store loads globally via the render_block filter.

### Documentation

- Typography-attributes deferral recorded at both code sites (`293d2f8`, BC #9977214822).

## [1.1.0] - 2026-06-06

### Added

- **Pro feature toggles on the Features screen** (`332eb56`, BG-4 / #9952700845): when WB Listora Pro is active its toggles register into Free's Features screen, replacing Pro's parallel tab.
- **WP-CLI subcommands** (`43ded68`): `wp listora test-email` + `wp listora cleanup`.

### Security

- **Prepared the WP-CLI `SHOW TABLE STATUS` query** (`7984a51`, AUD-F5).

### Performance

- **Listing-grid ratings batch-prefetched** (`5b07701`, AUD-F2): kills the per-card N+1 rating query on every grid render.
- **Admin Reviews & Claims tables paginated** (`db3ab0c`, AUD-F3) and **dashboard Claims tab paginated** (`fcbf0d1`, M6-M7) on a canonical `Claims_Model` (`db8e2cd`, DUP-1).
- **Calendar recurring-events query bounded** (`8b64b5d`, AUD-F4).
- **`wb_listora_settings` option no longer autoloads** (`357fb26`, AUD-F6).
- **Composite index for per-user review pagination** (`10677e7`).

### Fixed

- **Admin script 404 on demo import** (#9941185510): the admin script was enqueued from the `src/` source path, which is stripped from release builds and returns 404. It now resolves to the packaged `build/admin/admin.js` (with its asset.php dependencies/version).
- **Documentation buttons opened a dead domain** (#9919933465): docs links pointed to a domain that no longer resolves; they now point to `store.wbcomdesigns.com/listora/docs/`, with per-tab slugs and the `wb_listora_docs_url` filter intact.
- **Search clear and near-me icons flush against field edges** (#9932168698): the visible icon circle (32px) now sits centred inside the tap target with vertical spacing; the 40px+ hit area is preserved. RTL synced.
- **Business Hours missing from submission preview** (#9928220940): every listing type renders identical `meta_business_hours[]` field names, so inactive (hidden/disabled) type blocks overwrote the active values, and the time picker had not flushed its value at preview time. The preview now skips disabled/hidden blocks and flushes the picker.
- **Listing-type tab counted as a filter** (#9932186473): selecting a type tab no longer increments the Filters badge (a type pivot is navigation, not an applied filter), and the active type tab now receives the highlight and `aria-pressed`.
- **Dashboard service and more-actions controls unresponsive** (#9932329169): the "Manage services" toggle targeted the wrong element/subtree; it now resolves the services panel by listing id, and the more-actions dropdown opens.
- **Map error when clustering disabled** (#9909608577): with clustering off the map used `L.layerGroup()` (no `getBounds()`), throwing in `fitMarkersInView`. It now uses `L.featureGroup()` plus a guard. Verified on a clustering-off page.
- **Write a Review form unstyled and misaligned** (#9927635866): the review-form styles were defined in a stylesheet not enqueued on the listing page. Full responsive styling now lives in the listing-detail block (criteria stack at <=640px, full-width submit on mobile, star select/hover states, clearer section spacing, token-based borders). RTL synced.
- **Import/Export integrity** (#9927642448): the CSV importer and migrator base now route taxonomy terms through the shared `Term_Helper` (consistent with JSON/GeoJSON, gaining entity-decode normalization); CSV import and export now support the `listora_listing_location` taxonomy so location round-trips without data loss; added a real per-column CSV field-mapping UI (also fixing a pre-existing fully-broken CSV import); docs aligned to the implemented behavior.
- **Listings-per-page setting ignored in grid server render** (#9872099543): the grid block declared a `perPage` default that always overrode the saved "Listings per page" setting on first paint. The default is removed so the site-wide setting applies; the editor control falls back to the setting when left empty.
- **Required Skills field invisible on Job listings** (#9900622602): a multiselect field with no predefined options rendered only its label. It now falls back to a comma-separated text input so the field is usable.
- **Business Hours builder congested/misaligned** (#9895239227): the hours markup emitted class names the layout CSS did not target, so the alignment styling never applied. The markup now matches the CSS contract; rows align on desktop and stack cleanly on mobile.
- **REST permission callbacks returned a bare boolean** (#9910209003): the settings endpoints (and sibling notification-log endpoints) now return the structured `listora_unauthorized` (401) / `listora_forbidden` (403) codes on denial instead of the generic `rest_forbidden`. Capability logic unchanged.
- **EDD SL SDK could WSOD the whole site when vendor missing** (`1780539` + `519ef2b`, AUD-F11): the bundled license SDK is now composer-free and mandatory, with a defensive load guard.
- **Credits SDK payment hardening** (`5c20d70`, `9ee59cc`): adapter idempotency, PayPal refund linkage, refund events carry real amount/context, and the v2 `payment_intent` column lands on existing installs.
- **Duplicate SEO output with Yoast / Rank Math** (`d412d58` M9, `9d4a956`, `8ecd82e` M10): one canonical SEO-plugin detector guards `output_schema()` against duplicate JSON-LD, and WP-core `rel_canonical` is suppressed on listing singulars.
- **`og:locale` missing from Open Graph output** (`deb68b6`, M11).
- **Breadcrumb and BreadcrumbList drift** (`b348c4e`, M12): both render from one canonical trail helper.
- **Listing-detail REST schema field ignored the Schema.org toggle** (`c0995ab`, M8).
- **`/search` REST always returned `rating.average` 0** (`5106ee4`).
- **Review report used native `prompt()`** (`ea6e027`, M4): replaced with an accessible IAPI modal; report reasons validate against a canonical vocabulary (`1d87a15`, M5).
- **Detail-page review form hardcoded a 20-char minimum** (`236dc03`): now reads `reviews.min_length`.
- **Submission success card resolved the Dashboard URL unreliably** (`f623a39`): now resolved via the Page Registry.
- **Pagination active-page text invisible under aggressive theme link rules** (`b299fd6`).
- **Dark-mode contrast on BuddyX 5.1.0** (`e83e4b8`, BG-3 / #9953255233).
- **Submission map overflow + Business Hours misalignment** (`d0ae001`, BG-2 / #9952543239).
- **Renewal modal error not announced to screen readers** (`1535f00`): `aria-live` added.
- **Customer-facing `--sm` buttons under tap-target floor** (`86dd941`, AUD-F7): raised to 36px.
- **`wb_listora_send_notification` filter missing the recipient** (`0673644`): `$to` now passed as the 4th arg.

### Changed

- **Demo import is faster and more resilient** (#9941186252): per-image download timeout reduced from 30s to 10s, gallery images capped per listing, repeated image URLs downloaded only once (in-run + media-library de-duplication), and a failed image is skipped instead of stalling the request. The import remains synchronous; a background-job rearchitecture is tracked separately.
- **Credits SDK loads defensively** (#9927933886): a build packaged without the SDK submodule source now degrades gracefully with an admin notice instead of causing a fatal on admin pages. Note: the SDK source must still be shipped in release builds for credit features to function.
- **Submission-wizard location map hardened** (#9932290292): the single fixed-delay resize was replaced with a `requestAnimationFrame` recalc plus a `ResizeObserver` gated on container height, so the map recalculates as soon as it is visible. Hardening only - the original intermittent blank-map report could not be reproduced on this build and is pending QA confirmation.
- **Submission preview hardened** (#9927816084): a single failing preview section can no longer blank the whole preview, and field-visibility detection is more robust. Hardening only - the original blank-preview report could not be reproduced on this build and is pending QA confirmation.
- **Wbcom Credits SDK re-homed** (`bf889d9`): moved from a gitignored git submodule at `vendor/wbcom-credits-sdk` to a committed composer-free copy at `libs/wbcom-credits-sdk/` with a self-registered PSR-4 autoloader. Plugin zip and fresh clone both work with zero `composer install` / `git submodule init`.
- **Off-canon CSS breakpoints consolidated** (`c8c60cc`, AUD-F8).

### Compatibility

- **Pro version lockstep**: WB Listora Pro must be at the same `x.y.z` (`1.1.0`). `bin/build-release.sh` refuses to package on drift.
- **No breaking changes** for end users. No database schema changes beyond the SDK's additive `payment_intent` column.

## [1.0.4] - 2026-05-09

### Added

- **Same-family primitive vocabulary** (Part 7.6.1 / F9): canonical `.listora-page--{single,list,dashboard,booking}` shells, `.listora-ui-card__head/body/foot` triplet, `.listora-card--empty` + `.listora-empty/__icon/__title/__desc/__actions`, semantic badge variants, numeric spacing/type tokens. All 11 Free blocks migrated to canonical shells.
- **Public Page Registry helper**: `wb_listora_register_page( $key, $config )` + `wb_listora_register_pages` action. Pro and themes consume the helper instead of the internal `Page_Registry` class (closes architecture invariant INV-3 on Pro's side).
- **`wb_listora_after_service_detail` action** fired inside services-grid foreach (`templates/blocks/listing-detail/tabs.php:300`). Pro `Services_Pro::fire_booking_hook` listener no longer orphan.
- **`wb_listora_member_profile_url` filter** at three sites (review tab, reviews block card, REST). Pro BuddyPress integration replaces empty default with `bp_core_get_user_domain( $user_id )`. Reviews REST response now carries `user_profile_url` field.
- **Action Scheduler migration** for all 6 cron jobs (P1-1.B): expire-listings, cleanup-drafts, send-expiry-reminders, rotate-featured-listings, cleanup-email-verification, cleanup-notification-log. WP-Cron drops jobs at scale; AS retries.
- **REST list prefetch** (P1-2): `Listings_Controller::get_items` now calls `update_post_caches` + `update_object_term_cache` before the prepare loop. Saves ~100 queries per request at 100K listings.
- **AbortController + 10s timeout** wrapper for 43 apiFetch sites (P1-3). Translatable "Network is slow - please try again" toast replaces permanent loading on slow networks.
- **4 new block render hooks** (P1-5): `wb_listora_before/after_listing_card`, `wb_listora_search_before/after_form`. Pro and themes can extend without forking.
- **Capabilities helper class** (P2-3): `Capabilities::can_*()` query helpers + 5 cap constants for cleaner cap checks across REST controllers.
- **Comprehensive QA pipeline**: `docs/qa/AGENT_SMOKE_RUNBOOK.md` (536-line A-G runbook covering all 13 admin pages + every customer flow + 29 Pro toggle contracts), 29 executable journeys (10 customer + 10 admin + 9 regression sentinels), `audit/qa-index.json` machine-readable discovery, `bin/build-release.sh` smoke gate.

### Fixed

- **Setup wizard headers regression** (#9867159785, round 2): POST handler moved to `admin_init` priority 1 via new `Setup_Wizard::init()` + `handle_post_submission()` static pair. "Go to Dashboard" button no longer renders a blank page when user holds `manage_listora_settings` but not `edit_listora_listings`.
- **Empty Media fieldset** (#9867347053): suppress `<fieldset>` when every field in the group is renderer-skipped. Affects 10 listing types' Details step.
- **Raw attachment ID on Overview tab** (#9867775853): skip `file`-type fields on tabs.php Overview loop. Logos render as image on their own field-group tab; Overview tab no longer prints `Company Logo: 818`.
- **Map popup featured image** (#9867372176): markers JSON now carries `image` field via `update_meta_cache` prefetch; popup template injects `imageHtml` snippet.
- **Map block fatal** (#9871222447): replaced non-existent `update_post_meta_cache()` call with `update_meta_cache( 'post', $listing_ids )`.
- **Business Hours flatpickr round 2** (#9856828615): vendored 4.6.13 + idempotent attach via `data-listora-flatpickr-attached` flag. Firefox now shows time picker (was native numeric spinner).
- **Service description toggle silent fail** (#9872013428): `toggleServiceDesc` action now scopes to the clicked card's description.
- **Filter-count badge ignored dropdowns** (#9871208081): badge calculation now sums every active filter type including dropdown facets.
- **Services Photo upload missing** (#9872014083): new Photo column in Services meta box + delegated media-library handler. `image_id` persists across reload.
- **Notification emails for status transitions** (commit `0aa62ca`): replaced typo'd hook listeners (`wb_listora_listing_publish`, `wb_listora_listing_listora_rejected`, `wb_listora_listing_listora_expired`) with single canonical listener on `wb_listora_listing_status_changed`. Approve/reject/expire emails now reach owners.
- **Map provider filter never fired** (commit `847dcc8`): `wb_listora_map_provider` filter now actually applies in `wb_listora_get_setting('map_provider')`. Pro Google_Maps listener finally takes effect when API key is configured.
- **Helpful vote button** restored on detail Reviews tab (commit `253cef9`).
- **Listing-owner reply form** restored as inline form (was opening non-existent modal - commit `e01486b`).
- **FULLTEXT index** split out of `dbDelta()` to avoid SQL syntax error on activation (commit `7606f8c`).
- **IAPI modal getter pattern** (commit `63411c8`): `data-wp-class--*` directives now bind to derived getter properties (e.g. `state.isClaimModalOpen`) instead of inline literal-comparison expressions. IAPI's reactivity tracks property reads, not equality re-evaluations.
- **Dashboard 2-column layout regression** (today): reverted `.listora-page--dashboard` shell on dashboard outer wrapper after it overrode `.listora-dashboard`'s grid.
- **Empty state hidden on 0-result archives** (today): `state.showEmptyState` getter now returns true when `state.totalResults === 0` regardless of `hasSearched`.
- **Action Scheduler init-timing notices** (smoke-prep finding): `Cron_Scheduler::has_action_scheduler()` now checks `did_action('action_scheduler_init') > 0` so AS calls before the data store is initialized fall through to WP-Cron temporarily and migrate cleanly on the next request. Eliminates `_doing_it_wrong` notice spam on every WP-CLI invocation and admin bootstrap. Same guard added to Pro's three `maybe_schedule_*` methods (Analytics, Advanced_Search, Audit_Log).

### Changed

- **Architecture invariants** (12/12 pass per `bin/architecture-checks.sh`):
  - INV-3 - no Pro→Free internal-namespace coupling (Pro now uses `wb_listora_register_page()` helper).
  - INV-12.1 - Free is sole writer of `_listora_is_claimed`. New `wb_listora_listing_claimed` action fired from `Claims_Controller::approve_claim`. Pro Verification listens.
  - INV-12.2 - Free is sole writer of `_listora_expiration_date`. New `wb_listora_listing_expiration_date` filter fired before every meta write. Pro Pricing_Plans answers via filter, not direct write.
  - INV-12.3 - New `\WBListora\Migration\Migrated_From_Tracker` class is the sole writer of `_listora_migrated_from`. Pro competitor migrators call `Tracker::set()`.
  - INV-12.4 - Free reads webhook secret via `wb_listora_webhook_secret` filter. Pro `Webhook_Receiver::get_secret` answers. Free no longer reads `wb_listora_pro_webhook_secret` directly.
- **WPCS + PHPStan baselines restored** to green. Pre-push hook runs cleanly without `SKIP_LOCAL_CI=1`.
- **REST contract**: list endpoints return `{ items, total, pages, has_more }` with `has_more = (offset + count) < total` (never `count === limit`).
- **Capability helper migration**: 5 read-only `get_option('wb_listora_settings')` sites routed through `wb_listora_get_setting()` helper for cache hits + per-key extension filters.

### Documentation

- **CLAUDE.md QA Pipeline section**: release gate checklist, self-growth contract, discovery order for new sessions.
- **Audit baselines refreshed** to 2026-05-08 (manifest schema v2.1, wppqa **0 release blockers**, cross-plugin coupling **29 pairs**).

### Compatibility

- **Pro version lockstep**: WB Listora Pro must be at the same `x.y.z` (`1.0.4`). Sites with mismatched versions get an admin notice; build-release.sh refuses to package on drift.
- **No breaking changes** for end users. Theme overrides for templates and email templates remain compatible.

## [1.0.0] - 2026-04-05

### Added
- Complete WordPress directory plugin with 11 Gutenberg blocks
- Listing Grid, Card, Detail, Search, Map, Reviews, Submission, Categories, Featured, Calendar, User Dashboard blocks
- Interactivity API for all frontend interactions (no jQuery)
- 10 custom database tables for high-performance queries at scale
- Full-text search with faceted filtering and geo-distance queries
- 22 custom field types with dynamic listing type system
- Frontend listing submission with multi-step form and guest registration
- Review system with star ratings, helpful votes, owner replies, and reporting
- Business claims with admin approval workflow
- Favorite/save listings with user dashboard management
- Business hours with day-of-week display
- Services system with CRUD, categories, and Schema.org markup
- Event support with recurring events and calendar view
- Import/Export: JSON, GeoJSON, and 4 competitor migration tools
- 14 email notification templates (submission, approval, expiry, claims, reviews)
- reCAPTCHA v3 + Cloudflare Turnstile spam protection
- Schema.org structured data (LocalBusiness, Restaurant, Hotel, Event)
- 98 action/filter hooks for Pro and third-party extensibility
- REST API with 41+ endpoints and response filters on all resources
- WP-CLI commands for index rebuilding, data seeding, and maintenance
- WPCS, PHPStan Level 5, PHPUnit, and Plugin Check CI pipeline
- 5 demo data packs (restaurants, hotels, healthcare, real estate, events)
