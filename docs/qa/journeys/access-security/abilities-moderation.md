---
journey: abilities-moderation
group: access-security
actor: admin
mode: cli
plugin: wb-listora
priority: high
roles: [anonymous, subscriber, listora_moderator, administrator]
covers: [abilities, moderation-rest, review-queue, listing-reports, member-suspension, mcp-exposure, card-10565224107]
prerequisites:
  - "A published {listing}; a subscriber {reporter} who does not own it; a throwaway subscriber {target}"
estimated_runtime_minutes: 8
viewports: []
themes: []
---

# An assistant can moderate end to end, and only moderate

## Why
The owner's assistant finds what needs attention and acts on it. It must never do more than the signed-in user, and an MCP connector is offered moderation writes only (review edit and delete among them, which a member can also run on their own review) and nothing that moves credits.

## Steps

Run each with `wp eval`, using `wp_get_ability( 'listora/<name>' )->execute( $input )` after `wp_set_current_user()`.

### 1. Refused without the capability
- **Action**: as guest and as {reporter}: `list-review-queue`, `list-listing-reports`, `clear-listing-reports`, `list-suspended-members`, `suspend-member`, `reinstate-member`.
- **Expect**: every call returns `ability_invalid_permissions`.

### 2. Reports
- **Action**: {reporter} runs `report-listing` on {listing}; administrator runs `list-listing-reports`, then `clear-listing-reports`.
- **Expect**: the report is listed with its reason; clear returns `cleared: 1`; the next list is empty; the Edit Listing screen shows no Reports box.

### 3. Review queue
- **Action**: administrator runs `list-review-queue` with `status: pending`, then `reported: true`.
- **Expect**: totals match Listora > Reviews; rows carry `status`, `listing_title`, `reports` and no IP address.

### 4. Members
- **Action**: administrator suspends {target}, lists suspended members, runs `add-favorite` as {target}, then reinstates. Then tries to suspend themselves and a moderator.
- **Expect**: listed with the reason; {target}'s write returns `listora_member_suspended`; reinstated; both last calls refused.

### 5. MCP exposure
- **Action**: collect the `listora/` abilities whose `meta.mcp.public` is true.
- **Expect**: the only non-read ones are `moderate-listings`, `decide-claim`, `update-review`, `delete-review`, `clear-listing-reports`, `suspend-member`, `reinstate-member`. Not offered: `get-settings`, `get-billing-details`, `list-webhooks`, `list-webhook-deliveries`, `get-audit-log`, `get-notification-log`, `get-receipt`.

## Cleanup
Delete {target}; delete `_listora_listing_reports_<id>` if step 2 stopped early.
