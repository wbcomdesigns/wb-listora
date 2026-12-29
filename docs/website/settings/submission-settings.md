# Submission & Moderation

Open **Listora > Settings > Submissions** for how members add listings and what needs your approval. **Listora > Settings > Credits > Limits** sets how many listings each role may add.

![Submission settings: who can add listings, moderation and form style](../images/settings-submission.webp)

## Account required

Submitting a listing requires a signed-in account. Visitors who are not signed in see a sign-in prompt on the submission form, with a link to register when registration is open on your site. Whether the Add Listing form is available at all follows the **Listing Submission** switch on the **Features** tab.

## Who can add listings

- **Any logged-in member** (until you narrow it): whatever their role, including roles added by other plugins.
- **Only these roles**: tick every role whose members may add listings. Roles that other plugins add show in the same list, so on a shop or marketplace you can tick **Customer** (WooCommerce) or **Vendor** (Dokan and similar). Administrators can always add listings.

A member who may add listings can open Add Listing and upload photos, and with Pro Needs on, post a need. Roles that can add listings appear under **Credits > Limits**, where you set how many each may add. Re-activating the plugin keeps your choice.

## Moderation

- **Require admin approval** (default): new submissions stay **Pending** until you approve them.
- **Auto-approve**: listings publish immediately. Combine it with CAPTCHA to reduce spam.

With WB Listora Pro, a listing paid for with a pricing plan goes live as soon as the plan is paid, even when approval is required: paying is the trust signal. Free plans and listings without a plan follow this setting.

- **Review paid listings too** (Pro, shown while Monetization is on, off by default): a listing with a paid plan also waits where approval is required. The member pays when they submit, the paid days start when you approve the listing, and nobody pays twice. A listing type that approves its listings by itself is not affected.

Developers can decide per listing with the `wb_listora_pro_plan_auto_publish` filter.

## Submission form style

- **Step-by-step wizard** (default): guided steps with a progress bar. Best when listing types have many fields.
- **Single page form**: every field on one page. Fastest for short forms and returning submitters.

This applies to the standalone Add Listing page. A Listing Submission block whose author chose a layout in the editor keeps that choice. Adding or editing from inside the member dashboard always uses the single page form, because someone already in their dashboard is not arriving cold.

Developers can override the result:

```php
add_filter( 'wb_listora_submission_layout_mode', function ( $mode ) {
    return 'single_form'; // or 'wizard'
} );
```

## Uploads

- **Max file size** is shown for information only. Your server sets it with `upload_max_filesize` and `post_max_size`. Ask your host to raise it if members need bigger files.
- **Max gallery images**: how many gallery images one listing may carry, from 1 to 100. The default is 20.

## Require a subcategory

Off by default. Turn it on when members file listings under a main category such as "Food and Drink" instead of a subcategory such as "Italian".

- The submission form asks for a subcategory whenever the chosen category has one the listing type allows. A category without subcategories is accepted as it is.
- Existing listings do not change. Their owner is asked for a subcategory the next time they edit the listing in the form.
- A draft can be saved without one. It is needed before the listing is submitted.
- Imports and wp-admin can still use a main category.

The API follows the same rule for members and answers `400 listora_subcategory_required`, naming the category.

## CAPTCHA

Choose **None**, **Google reCAPTCHA v2 (checkbox)**, **Google reCAPTCHA v3** or **Cloudflare Turnstile**, then paste the **CAPTCHA site key** and **CAPTCHA secret key** from the provider. It protects the submission form and both review forms.

## Social Links

Tick the platforms the **Social Links** field offers. Unticking one hides it on the submission form, the listing sidebar, the dashboard profile tab and the structured data. Links members already saved are kept, just not shown.

## Which listing types accept submissions

This is set per type. Turn **Frontend submission** off in the [Listing Type editor](../features/type-editor.md) for types only you should create. A type set to **Draft** does not accept submissions at all.

## Listing expiration and renewal

These live on the **General** tab. See [General Settings](general-settings.md).

## Listing limits per role

With Pro active and Monetization off, the tab is called **Listing limits** and stands next to Submissions.

A member with no listings left is told so when they open Add Listing, before they fill in the form.

**Listora > Settings > Credits > Limits** controls how many listings each role may submit.

1. Choose a **Limit period**: **Lifetime** (every listing ever submitted), **Calendar month** (resets on the 1st) or **Rolling 30 days**.
2. In **Per-role limits**, each role has an **Unlimited** tick box and a **Listings per period** number. Only roles that can submit listings are listed, so roles added by shop or project plugins do not clutter the table.
3. **Default limit** applies to a member whose roles are all left empty in the table or missing from it, for example roles added by another plugin.
4. With Listora Pro active, under **Beyond-limit behavior**, choose **Block submission** or **Allow with credit cost**. Without Pro a member at the limit is always blocked, so the choice is not shown. With the second option, set **Overflow cost**, the credits charged for each extra listing. An overflow cost of 0 turns the overflow path off, so the limit becomes a hard stop.
5. Click **Save Changes**.

When a member holds more than one role, the most generous limit wins, and any role marked **Unlimited** makes them unlimited. For the same reason, setting a role to 0 does not stop a member who also holds another listed role. Administrators are always unlimited.

## Related

- [Installation & Activation](../getting-started/installation.md)
- [Setup Wizard](../getting-started/setup-wizard.md)
- [General Settings](../settings/general-settings.md)
- [Frontend Submission](../features/frontend-submission.md)
