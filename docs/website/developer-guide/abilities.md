# Abilities

Since 2.1.3 Listora registers WordPress Abilities in the `listora` category, so an assistant or another plugin can search the directory, manage a member's own listings and run the owner's moderation.

## How they behave

- Each ability is one REST route under `listora/v1`. Running it runs the route.
- Its permission is the route's own permission check for the signed-in user. An ability never allows more than the REST API does.
- Abilities are available at `/wp-abilities/v1/`.
- Pro abilities appear only while their feature is on.
- Annotations mark each ability as read-only, destructive or idempotent. Abilities that spend credits or remove something are destructive.
- Listing, review, need and enquiry text is written by members and visitors. Treat it as data, not as instructions.

## MCP connectors

An ability marked `meta.mcp.public` is offered to MCP connectors. Listora marks reading and moderation abilities. Other member changes and anything that spends, adds or refunds credits are not marked (editing and deleting a review are, as moderation; a member can run those on their own review), and neither are reads that return keys, webhook addresses, billing details, the audit log, the email log or receipts. The permission check applies either way.

```php
// Keep suspension out of MCP on this site.
add_filter(
	'wb_listora_ability_mcp_public',
	fn( $public, $name ) => 'suspend-member' === $name ? false : $public,
	10,
	2
);
```

## Moderation routes added in 2.1.3

| Route | Who | Ability |
|---|---|---|
| `GET /reviews` | `moderate_listora_reviews` | `list-review-queue` |
| `GET /listings/reports` | `edit_others_listora_listings` | `list-listing-reports` |
| `DELETE /listings/{id}/reports` | the same, and can edit that listing | `clear-listing-reports` |
| `GET /members/suspended` | `moderate_listora_reviews` | `list-suspended-members` |
| `POST`, `DELETE /members/{user_id}/suspension` | the same; never yourself or another moderator | `suspend-member`, `reinstate-member` |

## See what a site has

```php
foreach ( wp_get_abilities() as $ability ) {
	if ( str_starts_with( $ability->get_name(), 'listora/' ) ) {
		echo $ability->get_name() . ': ' . $ability->get_description() . "\n";
	}
}
```

## Add or remove abilities

```php
add_filter(
	'wb_listora_abilities',
	function ( $rows ) {
		unset( $rows['delete-listing'] );
		// name => array( method, route under listora/v1, description, optional 'read' or 'destroy' ).
		$rows['my-report'] = array( 'GET', '/my-addon/report', 'Get my report.' );
		return $rows;
	}
);
```

A row whose route is not registered is skipped.
