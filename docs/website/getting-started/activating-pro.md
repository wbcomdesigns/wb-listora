# Installing WB Listora Pro

> **Pro feature** - This page covers the installation of WB Listora Pro, the premium add-on.

## What it does

WB Listora Pro is a premium add-on for WB Listora (Free). It adds Google Maps, a credit-based payment system, analytics, multi-criteria reviews, verification badges, and more. This guide covers installing Pro and verifying it is active.

![Activating Pro - screenshot from the modernized 1.0.5 site](../images/activating-pro.webp)

## Requirements

- WB Listora (Free) 1.9.0 or higher, installed and activated. Pro shows a notice if Free is older.
- WordPress 6.9 or higher.
- PHP 8.1 or higher.
- A valid WB Listora Pro license key (from [wbcomdesigns.com](https://wbcomdesigns.com/downloads/listora-pro/)).

## How to install

### For site owners (admin steps)

1. Log in to [your wbcomdesigns.com account](https://wbcomdesigns.com/my-account/?tab=downloads) and download the latest `wb-listora-pro.zip`.
2. In your WordPress admin, go to **Plugins → Add New → Upload Plugin**.
3. Choose the ZIP file and click **Install Now**.
4. Click **Activate Plugin**.
5. Pro activates and sends you to the **Pro Setup** wizard. If you leave it, a **Welcome to Listora Pro** notice offers **Start Setup** or **Dismiss**.

### Pro Setup wizard

The wizard has these steps. Each one has a **Skip This Step** button.

1. **License**: enter your key and click **Activate & Continue**.
2. **Credit Packs** and **Default Plan**: these two steps appear only when the **Monetization** feature is on. It is off on a fresh install.
3. **Google Maps**: paste a Google Maps API key and click **Save Key & Continue**, or skip to keep using OpenStreetMap.
4. **Done**: a summary of what you set, with **Finish & Go to Dashboard** and **Visit Settings**.

### Verify activation

1. Go to **Listora → Settings → License**.
2. Enter your license key and click **Activate License**.
3. A green **"License activated"** notice confirms success.
4. Under **Plugins**, confirm both **WB Listora** and **WB Listora Pro** are listed as active.
5. Go to **Listora → Settings**. Pro adds the **Visibility** tab, plus **SEO** and **White Label** when those features are on. The **License** tab is the one from step 1.

## Tips

- Do not delete WB Listora (Free) after installing Pro - Pro is an add-on, not a replacement.
- On a test site (a `.local`, `.test` or `.localhost` address) that cannot reach our store, the key is saved in "local mode" so you can keep working. A key the store refuses is refused there too.
- If you manage multiple sites, each site requires a separate license activation. Deactivate on one site before activating on another if your license has a site limit.
- Auto-updates: once your license is active, Pro updates appear in **Dashboard → Updates** alongside your other plugins.

## Common issues

| Symptom | Fix |
|---------|-----|
| Pro menu items not appearing | Ensure WB Listora (Free) is active - Pro requires it |
| Pro shows a notice and stays off after an update | Pro 2.3.4 needs WB Listora 2.3.4 or later. Update WB Listora (Free) and Pro together; Pro turns on again once Free is current. |
| "Invalid license key" error | Double-check the key from your account at wbcomdesigns.com; copy-paste rather than typing |
| ZIP upload fails | Check `upload_max_filesize` in your PHP settings; increase to at least 32MB |
| Pro settings tabs missing | Deactivate and reactivate WB Listora Pro. **SEO** and **White Label** show only while their feature is switched on under **Settings → Features**. |

## Related

- [License Management](pro-license.md)
- [Credits and Plans](../features/credits-and-plans.md)
