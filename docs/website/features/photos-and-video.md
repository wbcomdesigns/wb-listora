# Photos & Video

> **Availability:** Free + Pro. The gallery, the carousel, drag-and-drop upload and video embedding are all **Free**. Pro adds [Photo Reviews](photo-reviews.md), where reviewers attach their own images.

Each listing carries a featured image, a gallery, and optionally a video. Visitors browse the gallery as a carousel; members build it from the submission form or their dashboard, by choosing a file from their device or by dragging a file onto the page.

## What it is

### The carousel

A listing's photos render as a carousel with arrows, dots and a thumbnail strip. Every image is reachable without scrolling back up to the thumbnails, which is what a long gallery used to require.

All three controls - arrows, dots, thumbnails - are driven by a single handler, so they cannot disagree about which image is showing. Clicking the fourth thumbnail moves the dots to the fourth position and the arrows continue from there.

### Photo viewer

When a listing has more than one photo, **View all photos (N)** sits under the main image. It opens a full-screen viewer. Use the arrow buttons or the left and right arrow keys to move between photos, and the close button, Esc or a click outside the photo to leave. Clicking the main image opens the same viewer. The counter in the corner shows where you are, for example 3 / 8.

### Drag-and-drop upload

The featured-image box accepts a dragged file. Its label has always invited this; before 1.6.0 the drop did nothing.

A dropped file and a file chosen through the media modal take exactly the same path - both upload through WordPress's own media endpoint and share the same commit step - so they land in identical state and obey the same size limit. There is no second-class route.

### Video

Paste a video URL into a listing's video field and it renders on the listing page. Previously the URL was stored and never shown.

Embedding goes through WordPress's own oEmbed layer, so **every provider WordPress supports works** - YouTube, Vimeo, Dailymotion, TED, and the rest. There is no per-provider list in Listora to fall behind, and a URL WordPress cannot embed stays a link in the listing's details, labelled with the site's domain, instead of disappearing.

## How you use it

### As a member - add photos to a listing

From the submission form or **Dashboard > Listings > Edit**:

1. Set the featured image - click to choose a file, or drag a file onto the box. Once a photo is there, **Replace** and **Remove** appear under it.
2. Add gallery images with **Add Photos**. The cap is set by the site owner, 20 by default.
3. Put the gallery in order with the **Move photo earlier** and **Move photo later** arrows on each photo.
4. Optionally paste a video URL. The box is there only when the listing type has a Video field.

### As a site owner - set the gallery limit

**Listora > Settings > Submission > Max gallery images.** Accepts 1 to 100; the default is 20.

The limit is enforced **on the server as well as in the browser**, so it holds for submissions that come in through the API or a native app, not just for people using the form.

## Settings & options

| Setting | Where | Default |
|---|---|---|
| Max gallery images | Settings > Submission | 20 |

Video has no setting of its own. The form asks for it when the listing type has a Video field: delete that field in the [type editor](type-editor.md) and members of that type are no longer asked. What a site can embed is whatever WordPress can embed.

## Good to know

- **The size ceiling is your server's**, not Listora's. WordPress reports the effective upload limit from PHP configuration, and the form validates against it before starting an upload, so a member gets told the file is too large instead of watching a request fail.
- **The place a photo was taken is removed.** Phones write it into the file. Listora takes it out of photos members add through the form or the app, before they are stored. Photos you add yourself in the Media Library, and photos from before version 2.2.0, are not changed.
- **Members upload through Listora, not the Media Library.** The form sends photos to `POST /listora/v1/media`, open to anyone who may add a listing or already owns one. Members have no Media menu and their photos stay out of your Media Library. Find them under **Media > Library > Listing member media** (list view). See [Capabilities](../developer-guide/capabilities.md).
- **A listing with no images is a valid listing.** The carousel is absent rather than empty, and its card shows a tint in the listing type's colour with the type's icon. A placeholder image supplied by your theme is used instead when it has one.

## Related

- [Frontend Submission](frontend-submission.md) - the form these fields live on
- [Photo Reviews](photo-reviews.md) - Pro, images attached to reviews
- [User Dashboard](user-dashboard.md) - where a member edits an existing listing
- [Listing Lifecycle](listing-lifecycle.md) - what happens after submission
