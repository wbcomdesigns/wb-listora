---
journey: delete-account
group: dashboard-account
actor: customer
mode: api
plugin: wb-listora
priority: critical
roles: [owner-account (throwaway), other, guest]
covers: [account-deletion, account-deletion-standard, apple-5.1.1v, erasure-map, gdpr-art-17, payments-retention, leads-erasure, paused-account, cancel-deletion]
prerequisites:
  - "Site reachable at $SITE_URL"
  - "WP-CLI against THIS site (`--path=$WP_PATH`; a bare `wp` can hit the wrong database)"
  - "curl available for REST calls"
  - "Free 2.3.1+ active (POST /listora/v1/account/delete registered)"
  - "A dev mu-plugin in the SITE (never the repo) shortening the wait: add_filter( 'wb_listora_account_delete_wait', fn() => 60 );"
  - "Pro active for the coupon_usage / need_responses / audit_log assertions (skip those rows in Free-only mode)"
estimated_runtime_minutes: 8
last_verified: 2026-12-28
verified_against: free 2.3.1 dev / pro 2.3.1 dev
viewports: []
themes: []
site_profile: required
supersedes: []
fails_on:
  - free 2.3.0 (deleted at once in one request, reviews kept their star ratings, no wait and no Cancel)
---

# Delete my account: confirm, a paused week with Cancel, then everything the member posted goes in steps

## Why
Account Deletion Standard (owner, 2026-12-28). The app's Delete account sends `POST /listora/v1/account/delete` with `confirm=DELETE` and the password. WordPress emails a confirmation link; opening it pauses the account for 7 days: the member can't post, their listings, reviews (and star ratings) and profile are hidden, and Cancel deletion restores everything. After the wait one Action Scheduler job per member deletes everything they posted, 100 rows a step with a 5 second gap, then the account, then completes the request. Payments stay for the books without the billing name or email. Deleting the user in wp-admin queues the same job (owner's policy: approved reviews keep their rating without a name).

The failure mode is silent: a job that reports done while rows remain looks the same from outside, so every table is probed.

## Setup

- Resolve placeholders from docs/qa/sites/<site>.json (see README).
- Site: `$SITE_URL`
- Throwaway user (NEVER user 1, never a seeded demo user):
  ```
  wp eval '$id = wp_insert_user(array("user_login"=>"qa_del","user_email"=>"qa_del@example.test","user_pass"=>wp_generate_password(24),"role"=>"subscriber")); echo $id;'
  wp user application-password create qa_del qa-journey --porcelain
  ```
  (Application Passwords are available on http for a `local` environment type; on other sites the journey needs https.)
- Fixtures — one row in every user-keyed table. Pick `OTHER` as a published listing owned by SOMEONE ELSE.
  **`OTHER` must be a listing with no other anonymised review on it** — see the known issue in Fail diagnostics.
  ```
  wp eval '
    global $wpdb; $p = $wpdb->prefix . "listora_"; $u = get_user_by("login","qa_del")->ID;
    $mine  = wp_insert_post(array("post_type"=>"listora_listing","post_title"=>"QA Del Listing","post_status"=>"publish","post_author"=>$u));
    $other = (int) $wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type=\"listora_listing\" AND post_author != {$u} AND post_status=\"publish\" LIMIT 1");
    $wpdb->insert($p."reviews", array("listing_id"=>$other,"user_id"=>$u,"overall_rating"=>4,"title"=>"QA secret","content"=>"QA secret body","status"=>"approved","ip_address"=>"203.0.113.9"));
    $rev = (int) $wpdb->insert_id;
    $wpdb->insert($p."favorites",    array("user_id"=>$u,"listing_id"=>$other,"created_at"=>current_time("mysql",true)));
    $wpdb->insert($p."claims",       array("listing_id"=>$other,"user_id"=>$u,"status"=>"pending","proof_text"=>"QA proof","created_at"=>current_time("mysql",true),"updated_at"=>current_time("mysql",true)));
    $wpdb->insert($p."review_votes", array("user_id"=>$u,"review_id"=>$rev,"created_at"=>current_time("mysql",true)));
    update_user_meta($u,"_listora_saved_searches",array(array("name"=>"QA saved")));
    $wpdb->insert($p."need_responses",array("need_id"=>1,"listing_id"=>$other,"user_id"=>$u,"message"=>"QA msg PII","status"=>"pending","created_at"=>current_time("mysql",true)));
    $wpdb->insert($p."coupon_usage", array("coupon_id"=>1,"user_id"=>$u,"plan_id"=>1,"listing_id"=>$other,"discount"=>5.00,"created_at"=>current_time("mysql",true)));
    $wpdb->insert($p."audit_log",    array("user_id"=>$u,"action"=>"qa_probe","object_type"=>"listing","object_id"=>$other,"details"=>"qa","ip_address"=>"203.0.113.9","created_at"=>current_time("mysql",true)));
    $wpdb->insert($p."leads",        array("listing_id"=>$other,"owner_id"=>1,"sender_id"=>$u,"name"=>"QA sender","email"=>"qa_del@example.test","phone"=>"+1 555","message"=>"QA lead from member","created_at"=>current_time("mysql",true)));
    $wpdb->insert($p."payments",     array("user_id"=>$u,"listing_id"=>$mine,"gateway"=>"stripe","gateway_payment_id"=>"qa_pi","amount"=>99.00,"currency"=>"USD","status"=>"completed","payment_type"=>"one_time","invoice_number"=>"QA-INV","billing_name"=>"QA Real Name","billing_email"=>"qa_del@example.test","created_at"=>current_time("mysql",true)));
    echo "UID=$u MINE=$mine OTHER=$other REV=$rev PAY=" . $wpdb->insert_id;
  '
  ```
  Export `AUTH="qa_del:<app-password>"` and `B="$SITE_URL/wp-json/listora/v1"`.

## Steps

### 1. Unauthenticated request is rejected
- **Action**: `curl -s -o /dev/null -w "%{http_code}" -X POST "$B/account/delete" -d confirm=DELETE`
- **Expect**: `401`, code `listora_unauthorized`

### 2. Missing or wrong confirmation, wrong password
- **Action**: POST `$B/account/delete` with no `confirm`, then `confirm=delete`, then `confirm=DELETE&password=wrong`
- **Expect**: `400`, `400`, then `403` `listora_wrong_password`. `GET $B/account/delete` still says `status: none`.

### 3. Ask for real
- **Action**: `curl -s -u "$AUTH" -X POST "$B/account/delete" -d confirm=DELETE -d password=<pass>`
- **Expect**: `200`, `status: pending`, `can_cancel: true`; a `remove_personal_data` request exists for the member's email (`wp post list --post_type=user_request --post_status=request-pending`). Nothing is paused yet.

### 4. Confirm from the email
- **Action**: open the confirmation link (or `wp eval '_wp_privacy_account_request_confirmed(ID); do_action("user_request_action_confirmed", ID);'`)
- **Expect**: `GET $B/account/delete` says `scheduled` with `delete_after`; exactly ONE pending `wb_listora_erase_user` action for `[UID, blog]` in group `wb-listora` (`wp action-scheduler action list --hook=wb_listora_erase_user --status=pending`). The link's request only pauses and queues: run `wp action-scheduler run --hooks=wb_listora_erase_user` once or twice to hide the listings (a page per run), after which the one pending action is at `delete_after`.

### 4b. Old address
- **Action**: on a second throwaway, ask (step 3), change their email, then open the first link.
- **Expect**: nothing is paused, the request post is deleted, `GET $B/account/delete` says `none`; asking again emails the new address.

### 5. Paused means paused
- **Action**: as the member, `POST $B/favorites listing_id=OTHER` and `POST $B/LISTORA/v1/favorites` (upper case)
- **Expect**: both `403` `listora_account_paused`. As another member or a guest: the member's review is missing from `GET $B/listings/OTHER/reviews`, OTHER's `review_count` dropped by one, MINE is not in search; a listing of theirs waiting for approval is `listora_deactivated` (not in Moderation); their Pro quotes are missing from the need owner's list. An admin still sees the review. The member's dashboard shows "Your account is paused and will be deleted on <date>" with Cancel deletion; Listora > Tools > Account deletions lists them with the same date.

### 6. Cancel restores (any of the three doors)
- **Action**: `POST $B/account/delete/cancel`, or Cancel deletion on the dashboard notice, or Cancel deletion on Listora > Tools > Account deletions
- **Expect**: `200`, `status: none`; MINE is published again (the waiting listing is `pending` again), the review and its rating are back, no pending action, writes work. Repeat steps 3-4.

### 7. After the wait, in steps
- **Action**: wait past `delete_after` (60 s with the dev filter), then `wp action-scheduler run --hooks=wb_listora_erase_user` several times
- **Expect**: never more than one pending action for the member; then zero rows for the member in reviews, favorites, claims, review_votes (theirs), leads (`sender_id`), need_responses; MINE is gone with its media; a photo they uploaded that no listing holds (`_listora_listing_upload` / `_listora_member_media`, parent 0) is deleted, not handed to the admin; a lead they sent while signed out (sender_id 0, their email) has no name, email or phone; reports they filed are gone; OTHER's rating no longer counts their stars; the user is gone (`wp user get UID` fails); the request is `request-completed`.

### 7b. Staff content is handed over
- **Setup**: make the throwaway member an editor with one WordPress post and one page before step 6.
- **Expect**: after step 7 the post and page still exist, authored by the first administrator (lowest ID); their Listora listings are gone, not handed over.

### 8. Money records stay, anonymised
- **Expect**: the payments row still exists with `user_id = 0` (detached), `billing_name = ''`, `billing_email = ''`; SDK credit ledger rows retained; audit_log rows have `user_id = 0`, `ip_address = ''`.

### 9. wp-admin deletion clears data in steps too
- **Action**: seed a second throwaway member with the same fixtures, `wp user delete <id> --reassign=1`
- **Expect**: one pending `wb_listora_erase_user` action (nothing run inside the delete), then after `wp action-scheduler run` no favorites, claims or leads remain; their approved review stays with `user_id = 0` (owner policy).

### 9b. A failure keeps the pause
- **Action**: as step 7 with a mu-plugin that throws on `delete_user` for the throwaway, run the job.
- **Expect**: the action is marked failed or retried, the member is still paused (not live and empty), the job option `wb_listora_erase_<UID>` remains; remove the mu-plugin and the retry deletes the account.

### 10. No new PHP notices
- **Expect**: `wp-content/debug.log` has no new lines from wb-listora.

## Pass criteria
Every step's Expect holds.

## Fail diagnostics
- Pause, job, wait and steps: `includes/privacy/class-account-deletion.php`
- Write gate (`listora_account_paused`, `allow_paused` routes): `includes/core/class-member-suspension.php`
- Endpoints: `includes/rest/class-account-controller.php`
- Rating exclusion: `Listing_Data::without_paused_authors()`

## Cleanup
Delete any throwaway user left and their request posts.
