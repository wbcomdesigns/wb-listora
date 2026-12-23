<?php
/**
 * WordPress Abilities for every listing, member and owner outcome.
 *
 * Each ability is one REST route. Only administrators may run one, and the
 * route's own permission check still applies after that. Running it dispatches
 * the route, so validation, ownership and side effects have one home. Pro adds its rows through
 * `wb_listora_abilities`; a row whose route is not registered (feature off) is
 * skipped.
 *
 * @package WBListora\Core
 * @since 2.1.3
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Listora's abilities.
 */
class Abilities {

	const CATEGORY = 'listora';

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register' ) );
	}

	/**
	 * The one category every Listora ability sits in.
	 */
	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Listora', 'wb-listora' ),
				'description' => __( 'Directory listings, reviews, claims, leads and the owner\'s moderation.', 'wb-listora' ),
			)
		);
	}

	/**
	 * The ability rows: name => [ method, route, description, label, readonly, destructive, idempotent, open_world, output ].
	 *
	 * The four flags say what running it does, whatever the method: readonly changes nothing,
	 * destructive overwrites, removes or spends without an undo, idempotent has no more effect
	 * when run twice, open_world reaches people or services outside this site.
	 *
	 * Output names what the route answers, see output_schema().
	 *
	 * @return array<string, array{0:string,1:string,2:string,3:string,4:bool,5:bool,6:bool,7:bool,8?:string}|array{0:string,1:string,2:string,3?:string}>
	 */
	public static function definitions(): array {
		$rows = array(
			// Discovery.
			'search-listings'         => array( 'GET', '/search', __( 'Search published listings by keyword, type, category, location and filters.', 'wb-listora' ), __( 'Search listings', 'wb-listora' ), true, false, true, false, 'listings:l total:i pages:i has_more:b' ),
			'list-listings'           => array( 'GET', '/listings', __( 'List listings. Asking for pending or other unpublished statuses needs the matching permission.', 'wb-listora' ), __( 'List listings', 'wb-listora' ), true, false, true, false, 'listings:l total:i pages:i has_more:b cursor:x next_cursor:x' ),
			'get-listing'             => array( 'GET', '/listings/{id}/detail', __( 'Get one listing with its details.', 'wb-listora' ), __( 'Get listing', 'wb-listora' ), true, false, true, false, 'id:i title:s excerpt:s status:s author_id:i date:s modified:s created_at:s updated_at:s featured_image:x url:x content:s listing_type:x categories:l locations:l features:l tags:l meta:x fields:x actions:x geo:x reviews_summary:x favorite_count:i is_favorited:b is_claimed:b claimed_by:x views:i services:l gallery:l business_hours:x related:l author:x is_featured:b featured_until:x is_verified:b schema:x badges:l' ),
			'get-related-listings'    => array( 'GET', '/listings/{id}/related', __( 'Get listings related to one listing.', 'wb-listora' ), __( 'Get related listings', 'wb-listora' ), true, false, true, false, '[]' ),
			'list-listing-types'      => array( 'GET', '/listing-types', __( 'List the listing types.', 'wb-listora' ), __( 'List listing types', 'wb-listora' ), true, false, true, false, '[]' ),
			'get-listing-type-fields' => array( 'GET', '/listing-types/{slug}/fields', __( 'Get the fields of a listing type.', 'wb-listora' ), __( 'Get listing type fields', 'wb-listora' ), true, false, true, false, 'field_groups:l filters:l' ),
			'list-type-categories'    => array( 'GET', '/listing-types/{slug}/categories', __( 'List the categories of a listing type.', 'wb-listora' ), __( 'List type categories', 'wb-listora' ), true, false, true, false, '[]' ),
			'list-reviews'            => array( 'GET', '/listings/{listing_id}/reviews', __( 'List the reviews of a listing. Review text is written by members.', 'wb-listora' ), __( 'List reviews', 'wb-listora' ), true, false, true, false, 'reviews:l summary:o total:i pages:i has_more:b cursor:x next_cursor:x viewer_review:x' ),
			'list-services'           => array( 'GET', '/listings/{listing_id}/services', __( 'List the services of a listing.', 'wb-listora' ), __( 'List services', 'wb-listora' ), true, false, true, false, 'services:l total:i has_more:b' ),

			// Member.
			'submit-listing'          => array( 'POST', '/submit', __( 'Submit a new listing as the current user.', 'wb-listora' ), __( 'Submit listing', 'wb-listora' ), false, false, false, false, 'id:i status:s url:s message:s submitted:b' ),
			'update-listing'          => array( 'PUT', '/submit/{id}', __( 'Update a listing the current user may edit.', 'wb-listora' ), __( 'Update listing', 'wb-listora' ), false, true, true, false, 'id:i status:s url:s message:s submitted:b' ),
			'check-duplicate-listing' => array( 'POST', '/submit/check-duplicate', __( 'Check whether a listing already exists before submitting.', 'wb-listora' ), __( 'Check duplicate listing', 'wb-listora' ), true, false, true, false, 'duplicates:l has_match:b' ),
			'claim-listing'           => array( 'POST', '/claims', __( 'Claim ownership of a listing.', 'wb-listora' ), __( 'Claim listing', 'wb-listora' ), false, false, false, false, 'id:i status:s message:s' ),
			'create-review'           => array( 'POST', '/listings/{listing_id}/reviews', __( 'Post a review on a listing.', 'wb-listora' ), __( 'Create review', 'wb-listora' ), false, false, false, false, 'id:i status:s message:s' ),
			'update-review'           => array( 'PUT', '/reviews/{id}', __( 'Edit a review; moderators can also approve or reject it.', 'wb-listora' ), __( 'Update review', 'wb-listora' ), false, true, true, false, 'updated:b' ),
			'delete-review'           => array( 'DELETE', '/reviews/{id}', __( 'Delete a review.', 'wb-listora' ), __( 'Delete review', 'wb-listora' ), false, true, true, false, 'deleted:b' ),
			'vote-review-helpful'     => array( 'POST', '/reviews/{id}/helpful', __( 'Mark a review as helpful.', 'wb-listora' ), __( 'Vote review helpful', 'wb-listora' ), false, false, false, false, 'helpful_count:i' ),
			'report-review'           => array( 'POST', '/reviews/{id}/report', __( 'Report a review to the site owner.', 'wb-listora' ), __( 'Report review', 'wb-listora' ), false, false, false, false, 'reported:b' ),
			'report-listing'          => array( 'POST', '/listings/{id}/report', __( 'Report a listing to the site owner.', 'wb-listora' ), __( 'Report listing', 'wb-listora' ), false, false, false, false, 'reported:b' ),
			'list-favorites'          => array( 'GET', '/favorites', __( 'List the current user\'s saved listings.', 'wb-listora' ), __( 'List favorites', 'wb-listora' ), true, false, true, false, 'favorites:l total:i pages:i has_more:b' ),
			'add-favorite'            => array( 'POST', '/favorites', __( 'Save a listing.', 'wb-listora' ), __( 'Add favorite', 'wb-listora' ), false, false, true, false, 'favorited:b message:s' ),
			'remove-favorite'         => array( 'DELETE', '/favorites/{listing_id}', __( 'Remove a saved listing.', 'wb-listora' ), __( 'Remove favorite', 'wb-listora' ), false, false, true, false, 'favorited:b' ),
			'contact-listing-owner'   => array( 'POST', '/listings/{id}/contact-form', __( 'Send a message to a listing owner. Sends an email.', 'wb-listora' ), __( 'Contact listing owner', 'wb-listora' ), false, false, false, true, 'sent:b message:s' ),
			'get-my-stats'            => array( 'GET', '/dashboard/stats', __( 'Get the current user\'s directory figures.', 'wb-listora' ), __( 'Get my stats', 'wb-listora' ), true, false, true, false, 'listings:o reviews:i reviews_written:i reviews_received:i favorites:i claims:o' ),
			'list-my-listings'        => array( 'GET', '/dashboard/listings', __( 'List the current user\'s listings.', 'wb-listora' ), __( 'List my listings', 'wb-listora' ), true, false, true, false, 'listings:l total:i pages:i has_more:b cursor:x next_cursor:x' ),
			'list-my-reviews'         => array( 'GET', '/dashboard/reviews', __( 'List reviews on and by the current user.', 'wb-listora' ), __( 'List my reviews', 'wb-listora' ), true, false, true, false, 'written:l received:l written_total:i received_total:i written_pages:i received_pages:i written_has_more:b received_has_more:b page:i per_page:i' ),
			'list-my-claims'          => array( 'GET', '/dashboard/claims', __( 'List the current user\'s claims.', 'wb-listora' ), __( 'List my claims', 'wb-listora' ), true, false, true, false, 'claims:l total:i pages:i has_more:b page:i per_page:i' ),
			'get-my-profile'          => array( 'GET', '/dashboard/profile', __( 'Get the current user\'s directory profile.', 'wb-listora' ), __( 'Get my profile', 'wb-listora' ), true, false, true, false, 'id:i display_name:s email:s first_name:s last_name:s phone:s website:s social_links:x avatar_url:x bio:s notification_preferences:o notification_events:l listing_count:i review_count:i favorite_count:i member_since:s' ),
			'update-my-profile'       => array( 'PUT', '/dashboard/profile', __( 'Update the current user\'s directory profile. The email address is changed on the website.', 'wb-listora' ), __( 'Update my profile', 'wb-listora' ), false, true, true, false, 'updated:b' ),
			'list-my-notifications'   => array( 'GET', '/dashboard/notifications', __( 'List the current user\'s notifications.', 'wb-listora' ), __( 'List my notifications', 'wb-listora' ), true, false, true, false, 'notifications:l unread_count:i total:i pages:i has_more:b' ),
			'mark-notifications-read' => array( 'PUT', '/dashboard/notifications/read', __( 'Mark notifications as read.', 'wb-listora' ), __( 'Mark notifications read', 'wb-listora' ), false, false, true, false, 'success:b message:s' ),
			'list-blocked-members'    => array( 'GET', '/me/blocks', __( 'List members the current user blocked.', 'wb-listora' ), __( 'List blocked members', 'wb-listora' ), true, false, true, false, 'items:l total:i' ),
			'block-member'            => array( 'POST', '/me/blocks', __( 'Block a member.', 'wb-listora' ), __( 'Block member', 'wb-listora' ), false, false, true, false, 'blocked:b user_id:i message:s' ),
			'unblock-member'          => array( 'DELETE', '/me/blocks/{user_id}', __( 'Unblock a member.', 'wb-listora' ), __( 'Unblock member', 'wb-listora' ), false, false, true, false, 'blocked:b user_id:i' ),

			// Listing owner.
			'deactivate-listing'      => array( 'POST', '/listings/{id}/deactivate', __( 'Take a listing offline.', 'wb-listora' ), __( 'Deactivate listing', 'wb-listora' ), false, false, true, false, 'deactivated:b already_deactivated:b message:s' ),
			'reactivate-listing'      => array( 'POST', '/listings/{id}/reactivate', __( 'Put a deactivated listing back online.', 'wb-listora' ), __( 'Reactivate listing', 'wb-listora' ), false, false, true, false, 'reactivated:b already_active:b message:s' ),
			'get-renewal-quote'       => array( 'GET', '/listings/{id}/renewal-quote', __( 'Get what renewing a listing costs.', 'wb-listora' ), __( 'Get renewal quote', 'wb-listora' ), true, false, true, false, 'plan_id:i plan_name:s cost:n currency:s duration_days:i days_until_expiry:i? is_expired:b can_renew_now:b renewal_window_days:i reason:s reason_code:s balance:n? expiry:s?' ),
			'renew-listing'           => array( 'POST', '/listings/{id}/renew', __( 'Renew a listing. Can spend credits.', 'wb-listora' ), __( 'Renew listing', 'wb-listora' ), false, true, false, false, 'renewed:b new_expiry:s new_expiry_human:s credits_deducted:n balance:n? renewal_count:i status:s message:s' ),
			'feature-listing'         => array( 'POST', '/listings/{id}/feature', __( 'Feature a listing. Can spend credits.', 'wb-listora' ), __( 'Feature listing', 'wb-listora' ), false, true, false, false, 'featured:b permanent:b featured_until:i days:i message:s' ),
			'delete-listing'          => array( 'DELETE', '/listings/{id}', __( 'Delete a listing.', 'wb-listora' ), __( 'Delete listing', 'wb-listora' ), false, true, true, false, 'deleted:b message:s' ),
			'reply-to-review'         => array( 'POST', '/reviews/{id}/reply', __( 'Reply to a review of your listing. Emails the reviewer.', 'wb-listora' ), __( 'Reply to review', 'wb-listora' ), false, false, false, true, 'replied:b' ),
			'create-service'          => array( 'POST', '/listings/{listing_id}/services', __( 'Add a service to a listing.', 'wb-listora' ), __( 'Create service', 'wb-listora' ), false, false, false, false, 'id:i listing_id:i title:s description:s? price:n? price_type:s? duration_minutes:i? image_id:i? image_url:x sort_order:i status:s categories:l created_at:s? updated_at:s?' ),
			'update-service'          => array( 'PUT', '/services/{id}', __( 'Update a service.', 'wb-listora' ), __( 'Update service', 'wb-listora' ), false, true, true, false, 'id:i listing_id:i title:s description:s? price:n? price_type:s? duration_minutes:i? image_id:i? image_url:x sort_order:i status:s categories:l created_at:s? updated_at:s?' ),
			'delete-service'          => array( 'DELETE', '/services/{id}', __( 'Delete a service.', 'wb-listora' ), __( 'Delete service', 'wb-listora' ), false, true, true, false, 'deleted:b id:i' ),
			'reorder-services'        => array( 'POST', '/listings/{listing_id}/services/reorder', __( 'Change the order of a listing\'s services.', 'wb-listora' ), __( 'Reorder services', 'wb-listora' ), false, false, true, false, 'reordered:b' ),
			'list-leads'              => array( 'GET', '/leads', __( 'List enquiries received. Message text is written by visitors.', 'wb-listora' ), __( 'List leads', 'wb-listora' ), true, false, true, false, 'items:l total:i total_pages:i' ),
			'get-lead'                => array( 'GET', '/leads/{id}', __( 'Get one enquiry.', 'wb-listora' ), __( 'Get lead', 'wb-listora' ), true, false, true, false, '*' ),
			'reply-to-lead'           => array( 'POST', '/leads/{id}/reply', __( 'Reply to an enquiry. Sends an email.', 'wb-listora' ), __( 'Reply to lead', 'wb-listora' ), false, false, false, true, '*' ),
			'delete-lead'             => array( 'DELETE', '/leads/{id}', __( 'Delete an enquiry.', 'wb-listora' ), __( 'Delete lead', 'wb-listora' ), false, true, true, false, 'deleted:b previous:x' ),
			'submit-listing-to-space' => array( 'POST', '/listings/{id}/spaces', __( 'Offer a listing to a community space.', 'wb-listora' ), __( 'Submit listing to space', 'wb-listora' ), false, false, false, false, 'status:s' ),
			'list-space-listings'     => array( 'GET', '/spaces/{space_id}/listings', __( 'List the listings shown in a space.', 'wb-listora' ), __( 'List space listings', 'wb-listora' ), true, false, true, false, 'items:l total:i total_pages:i' ),
			'list-space-pending'      => array( 'GET', '/spaces/{space_id}/listings/pending', __( 'List listings waiting for a space\'s approval.', 'wb-listora' ), __( 'List space pending', 'wb-listora' ), true, false, true, false, 'items:l total:i total_pages:i' ),
			'approve-space-listing'   => array( 'POST', '/spaces/{space_id}/listings/{id}/approve', __( 'Approve a listing for a space.', 'wb-listora' ), __( 'Approve space listing', 'wb-listora' ), false, false, true, false, 'status:s' ),
			'remove-space-listing'    => array( 'DELETE', '/spaces/{space_id}/listings/{id}', __( 'Remove a listing from a space.', 'wb-listora' ), __( 'Remove space listing', 'wb-listora' ), false, false, true, false, 'removed:b context:s' ),

			// Site owner.
			'list-review-queue'       => array( 'GET', '/reviews', __( 'List reviews across the site by status, reported, rating or reply. Review and report text is written by members.', 'wb-listora' ), __( 'List review queue', 'wb-listora' ), true, false, true, false, 'items:l total:i total_pages:i' ),
			'list-listing-reports'    => array( 'GET', '/listings/reports', __( 'List reported listings and what was reported. Report text is written by members.', 'wb-listora' ), __( 'List listing reports', 'wb-listora' ), true, false, true, false, 'items:l total:i total_pages:i' ),
			'clear-listing-reports'   => array( 'DELETE', '/listings/{id}/reports', __( 'Clear the reports on a listing.', 'wb-listora' ), __( 'Clear listing reports', 'wb-listora' ), false, true, true, false, 'listing_id:i cleared:x' ),
			'list-suspended-members'  => array( 'GET', '/members/suspended', __( 'List suspended members.', 'wb-listora' ), __( 'List suspended members', 'wb-listora' ), true, false, true, false, 'items:l total:i total_pages:i' ),
			'suspend-member'          => array( 'POST', '/members/{user_id}/suspension', __( 'Suspend a member so they cannot post or edit.', 'wb-listora' ), __( 'Suspend member', 'wb-listora' ), false, true, false, false, 'user_id:i suspended:b' ),
			'reinstate-member'        => array( 'DELETE', '/members/{user_id}/suspension', __( 'Lift a member\'s suspension.', 'wb-listora' ), __( 'Reinstate member', 'wb-listora' ), false, false, true, false, 'user_id:i suspended:b' ),
			'moderate-listings'       => array( 'POST', '/listings/bulk-moderate', __( 'Approve, reject, feature or trash listings by id. Emails their owners.', 'wb-listora' ), __( 'Moderate listings', 'wb-listora' ), false, true, false, true, 'action:s requested:i succeeded:l failed:x' ),
			'list-claims'             => array( 'GET', '/claims', __( 'List ownership claims.', 'wb-listora' ), __( 'List claims', 'wb-listora' ), true, false, true, false, 'claims:l total:i pages:i has_more:b' ),
			'decide-claim'            => array( 'PUT', '/claims/{id}', __( 'Approve or reject a claim. Can transfer the listing and send email.', 'wb-listora' ), __( 'Decide claim', 'wb-listora' ), false, true, true, true, 'id:i status:s message:s' ),
			'delete-claim'            => array( 'DELETE', '/claims/{id}', __( 'Delete a claim.', 'wb-listora' ), __( 'Delete claim', 'wb-listora' ), false, true, true, false, 'deleted:b' ),
			'create-listing-type'     => array( 'POST', '/listing-types', __( 'Create a listing type.', 'wb-listora' ), __( 'Create listing type', 'wb-listora' ), false, false, false, false, 'slug:s name:s status:s schema_type:s? icon:s? color:s? map_enabled:b review_enabled:b reviews:s services_enabled:b field_count:i is_builtin:b is_default:b listing_count:i submission_enabled:b moderation:s expiration_days:i field_groups:l' ),
			'update-listing-type'     => array( 'PUT', '/listing-types/{slug}', __( 'Update a listing type and its fields.', 'wb-listora' ), __( 'Update listing type', 'wb-listora' ), false, true, true, false, 'slug:s name:s status:s schema_type:s? icon:s? color:s? map_enabled:b review_enabled:b reviews:s services_enabled:b field_count:i is_builtin:b is_default:b listing_count:i submission_enabled:b moderation:s expiration_days:i field_groups:l' ),
			'delete-listing-type'     => array( 'DELETE', '/listing-types/{slug}', __( 'Delete a listing type.', 'wb-listora' ), __( 'Delete listing type', 'wb-listora' ), false, true, true, false, 'deleted:b listings_count:i moved:i message:s' ),
			'get-settings'            => array( 'GET', '/manage/settings', __( 'Read the settings: what each one does, its value and what it can be. Keys and secrets are masked.', 'wb-listora' ), __( 'Get settings', 'wb-listora' ), true, false, true, false, 'settings:l sections:l total:i' ),
			'update-settings'         => array( 'PUT', '/manage/settings', __( 'Change settings by id. All are saved or none. Answers with the old and new values; dry_run only shows them. Rows with needs_confirm are saved only with confirm: true, after the site owner agreed.', 'wb-listora' ), __( 'Update settings', 'wb-listora' ), false, false, true, false, 'dry_run:b changed:o' ),
			'get-setup-state'         => array( 'GET', '/manage/setup', __( 'See which setup steps are done, which are not and where to do them. can_fix lists what run-setup would add.', 'wb-listora' ), __( 'Get setup state', 'wb-listora' ), true, false, true, false, 'complete:b steps:l can_fix:l' ),
			'run-setup'               => array( 'POST', '/manage/setup', __( 'Add missing pages, role permissions and standard settings. Never changes what the owner chose or deleted. dry_run only lists it.', 'wb-listora' ), __( 'Run setup', 'wb-listora' ), false, false, true, false, 'dry_run:b changed:l complete:b steps:l can_fix:l' ),
			'describe'                => array( 'GET', '/manage/describe', __( 'What this plugin is, what visitors can do with it, its settings sections and the demo content it can add.', 'wb-listora' ), __( 'Describe Listora', 'wb-listora' ), true, false, true, false, 'name:s summary:s version:s pro:o does:l demo_kinds:l settings_sections:l needs:l setup_complete:b' ),
			'get-demo-state'          => array( 'GET', '/manage/demo', __( 'See whether the site has demo content, and how much.', 'wb-listora' ), __( 'Get demo state', 'wb-listora' ), true, false, true, false, 'present:b counts:o build_id:s?' ),
			'seed-demo'               => array( 'POST', '/manage/demo', __( 'Add sample listings with photos and reviews, a few per call. Call again with next_step until it is null. Sends no mail. dry_run only shows the plan.', 'wb-listora' ), __( 'Add demo content', 'wb-listora' ), false, false, true, false, 'created:o counts:o next_step:s? notes:l' ),
			'remove-demo'             => array( 'DELETE', '/manage/demo', __( 'Remove the demo content for good. Listings the owner made stay.', 'wb-listora' ), __( 'Remove demo content', 'wb-listora' ), false, true, true, false, 'removed:o present:b counts:o build_id:s?' ),
			'get-notification-log'    => array( 'GET', '/settings/notifications/log', __( 'See which emails were sent or failed.', 'wb-listora' ), __( 'Get notification log', 'wb-listora' ), true, false, true, false, 'enabled:b retention_days:i entries:l total:i page:i per_page:i pages:i' ),
			'preview-notification'    => array( 'GET', '/settings/notifications/preview', __( 'Preview a notification email.', 'wb-listora' ), __( 'Preview notification', 'wb-listora' ), true, false, true, false, 'subject:s body:s' ),
			'send-test-notification'  => array( 'POST', '/settings/notifications/test', __( 'Send a test notification email.', 'wb-listora' ), __( 'Send test notification', 'wb-listora' ), false, false, false, true, 'sent:b error:s subject:s recipient:s' ),
		);

		/**
		 * Filters the Listora ability rows. Pro adds its own here.
		 *
		 * @since 2.1.3
		 *
		 * @param array $rows name => [ method, route (under listora/v1), description, label, readonly, destructive, idempotent, open_world, output ].
		 *                    The shape before 2.2.1, [ method, route, description, 'read' or 'destroy' ], still works.
		 */
		return (array) apply_filters( 'wb_listora_abilities', $rows );
	}

	/**
	 * Register every row whose route exists on this site.
	 */
	public function register(): void {
		foreach ( self::definitions() as $name => $row ) {
			list( $method, $route, $description ) = $row;
			$handler                              = self::handler( $method, $route );
			if ( ! $handler ) {
				continue;
			}

			if ( ! isset( $row[7] ) ) { // A row in the shape before 2.2.1.
				$flag = $row[3] ?? '';
				$read = 'GET' === $method || 'read' === $flag;
				$row  = array( $method, $route, $description, ucfirst( str_replace( '-', ' ', $name ) ), $read, 'DELETE' === $method || 'destroy' === $flag, $read || 'PUT' === $method || 'DELETE' === $method, false );
			}
			list( , , , $label, $readonly, $destructive, $idempotent, $open_world ) = $row;

			$output = (string) ( $row[8] ?? '' );
			$public = self::is_public( $name, $open_world );

			$args = array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => self::input_schema( $name, $route, $handler, $destructive ),
				'execute_callback'    => static function ( $input = array() ) use ( $method, $route, $output ) {
					return self::run( $method, $route, (array) $input, str_starts_with( $output, '[]' ) );
				},
				'permission_callback' => static function ( $input = array() ) use ( $method, $route ) {
					// One place for every row: AI access is for administrators.
					return current_user_can( 'manage_options' ) && self::can( $method, $route, (array) $input );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'public'       => $public,
					'mcp'          => array( 'public' => $public ),
					'annotations'  => array(
						'readonly'    => $readonly,
						'destructive' => $destructive,
						'idempotent'  => $idempotent,
						'open_world'  => $open_world,
					),
				),
			);
			if ( '' !== $output ) {
				$args['output_schema'] = self::output_schema( $output );
			}
			wp_register_ability( 'listora/' . $name, $args );
		}
	}

	/**
	 * Whether AI tools (an MCP connector, an AI chat) are offered this ability.
	 *
	 * All are, except those that answer with a secret, a private link, tax details or members'
	 * email addresses, hold messages from visitors or logs, or reach people outside the site: text a visitor wrote could steer an
	 * assistant that can also send mail.
	 *
	 * @param string $name       Ability name without the namespace.
	 * @param bool   $open_world Whether it reaches beyond the site.
	 * @return bool
	 */
	private static function is_public( string $name, bool $open_world ): bool {
		// A new webhook answers with its signing secret; the others answer with a receipt link that opens without a login.
		$private = array( 'create-webhook', 'get-my-credits', 'get-receipt', 'purchase-plan', 'list-leads', 'get-lead', 'delete-lead', 'list-claims', 'get-audit-log', 'get-notification-log', 'list-webhook-deliveries', 'list-webhooks', 'get-billing-details', 'update-billing-details', 'get-coupon-usage', 'list-moderators', 'list-need-responses', 'list-my-needs' );
		$public  = ! $open_world && ! in_array( $name, $private, true );

		/**
		 * Filters whether AI tools are offered a Listora ability. Only
		 * administrators can run one either way.
		 *
		 * @since 2.1.3
		 *
		 * @param bool   $public Default true, except secrets, private links, tax details, members' emails, messages, logs and outgoing mail.
		 * @param string $name   Ability name without the namespace.
		 */
		return (bool) apply_filters( 'wb_listora_ability_mcp_public', $public, $name );
	}

	/**
	 * The registered REST handler behind a route template.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Template under listora/v1, with {name} path parameters.
	 * @return array<string, mixed>|null
	 */
	private static function handler( string $method, string $route ): ?array {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			foreach ( rest_get_server()->get_routes( 'listora/v1' ) as $pattern => $handlers ) {
				$template = preg_replace( '/\(\?P<(\w+)>(?:[^()]|\([^()]*\))*\)/', '{$1}', $pattern );
				foreach ( $handlers as $handler ) {
					foreach ( array_keys( $handler['methods'] ) as $verb ) {
						$map[ $verb . ' ' . $template ] = $handler;
					}
				}
			}
		}
		return $map[ $method . ' /listora/v1' . $route ] ?? null;
	}

	/**
	 * Input schema: the route's declared arguments, its path parameters and what it reads without
	 * declaring. Anything else is refused.
	 *
	 * @param string               $name        Ability name without the namespace.
	 * @param string               $route       Route template.
	 * @param array<string, mixed> $handler     REST handler.
	 * @param bool                 $destructive Whether it must be confirmed.
	 * @return array<string, mixed>
	 */
	private static function input_schema( string $name, string $route, array $handler, bool $destructive ): array {
		$properties = array();
		$required   = array();
		$keep       = array_flip( array( 'type', 'description', 'enum', 'default', 'items', 'properties', 'format', 'minimum', 'maximum', 'minLength', 'maxLength' ) );
		$ids        = array(
			'type'  => 'array',
			'items' => array( 'type' => 'integer' ),
		);
		// Form plumbing: browser tokens and spam traps mean nothing here.
		$args = array_diff_key( (array) ( $handler['args'] ?? array() ), array_flip( array( '_wpnonce', 'listora_nonce', 'listora_hp_field', 'hp', 'listora_captcha_token', 'listora_captcha_provider' ) ) );

		foreach ( $args as $key => $arg ) {
			$property = array_intersect_key( (array) $arg, $keep );
			if ( empty( $property['type'] ) ) {
				$property += in_array( $key, array( 'features', 'categories' ), true ) ? $ids : array( 'type' => 'integer' );
			}
			$properties[ $key ] = $property;
			if ( ! empty( $arg['required'] ) ) {
				$required[] = (string) $key;
			}
		}

		if ( 'submit-listing' === $name ) {
			// Only read by the spam and duplicate checks, never saved: the listing's own are meta_website and meta_address.
			unset( $properties['website'], $properties['lat'], $properties['lng'] );
		}
		if ( 'claim-listing' === $name ) {
			unset( $properties['role'] ); // The route does not save it.
		}
		if ( isset( $properties['status'] ) && in_array( $name, array( 'submit-listing', 'update-listing' ), true ) ) {
			$properties['status']['description'] = 'submit-listing' === $name
				? __( 'Send "draft" to save it unpublished. Otherwise it is published, or waits for approval if the site asks for that.', 'wb-listora' )
				: __( 'A draft stays a draft until you send "publish". Does not take a live listing offline: use deactivate-listing.', 'wb-listora' );
		}
		if ( 'update-my-profile' === $name ) {
			unset( $properties['email'] ); // Changing it needs the account password, which must never go through an AI tool.
		}
		$properties += self::undeclared( $name, $ids );

		preg_match_all( '/\{(\w+)\}/', $route, $path );
		foreach ( $path[1] as $key ) {
			$properties[ $key ] = array( 'type' => 'slug' === $key ? 'string' : 'integer' );
			$required[]         = $key;
		}

		$texts = self::input_texts();
		$area  = explode( '/', $route )[1];
		foreach ( $properties as $key => $property ) {
			if ( empty( $property['description'] ) ) {
				$text = $texts[ $name . '.' . $key ] ?? $texts[ $area . '/' . $key ] ?? $texts[ $key ] ?? '';
				if ( '' !== $text ) {
					$properties[ $key ]['description'] = $text;
				}
			}
		}

		if ( $destructive ) {
			$properties['confirm'] = array(
				'type'        => 'boolean',
				'enum'        => array( true ),
				'description' => __( 'Must be true. This removes, overwrites or spends something, so ask the site owner first.', 'wb-listora' ),
			);
			$required[]            = 'confirm';
		}

		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = array_values( array_unique( $required ) );
		} else {
			$schema['default'] = array();
		}
		return $schema;
	}

	/**
	 * What each input means, where its route does not say.
	 *
	 * @return array<string, string>
	 */
	private static function input_texts(): array {
		static $texts = null;
		if ( null === $texts ) {
			/**
			 * Filters the descriptions of ability inputs. Pro adds its own here.
			 *
			 * @since 2.2.2
			 *
			 * @param array<string, string> $texts "ability.input", "first part of the route/input" or "input" => description.
			 */
			$texts = (array) apply_filters( 'wb_listora_ability_input_texts', require __DIR__ . '/ability-inputs.php' );
		}
		return $texts;
	}

	/**
	 * Profile address per social platform, as an input.
	 *
	 * @param string $description What it is.
	 * @return array<string, mixed>
	 */
	private static function social_links_schema( string $description ): array {
		return array(
			'type'                 => 'object',
			'properties'           => array_fill_keys( array_keys( Field::social_link_platforms() ), array( 'type' => 'string' ) ),
			'additionalProperties' => false,
			'description'          => $description,
		);
	}

	/**
	 * What a route reads but does not declare.
	 *
	 * @param string               $name Ability name without the namespace.
	 * @param array<string, mixed> $ids  Schema of a list of IDs.
	 * @return array<string, array<string, mixed>>
	 */
	private static function undeclared( string $name, array $ids ): array {
		switch ( $name ) {
			case 'submit-listing':
			case 'update-listing':
				$properties = array( 'gallery' => $ids + array( 'description' => __( 'Media IDs of the gallery pictures.', 'wb-listora' ) ) );
				foreach ( Listing_Type_Registry::instance()->get_all() as $type ) {
					foreach ( $type->get_all_fields() as $field ) {
						$key    = 'meta_' . $field->get_key();
						$schema = 'social_links' === $field->get_type()
							? self::social_links_schema( '' )
							: $field->get_rest_schema();
						if ( isset( $properties[ $key ] ) ) {
							// Two types may use one key for different kinds of value.
							if ( ( $properties[ $key ]['type'] ?? '' ) !== ( $schema['type'] ?? '' ) ) {
								$properties[ $key ]['type'] = array_values( array_unique( array_merge( (array) $properties[ $key ]['type'], (array) $schema['type'] ) ) );
							}
							unset( $properties[ $key ]['enum'] );
							$properties[ $key ]['description'] .= ', ' . $type->get_name();
							continue;
						}
						$properties[ $key ] = array( 'description' => $field->get_label() . ': ' . $type->get_name() ) + $schema;
					}
				}
				return $properties;

			case 'update-my-profile':
				return array(
					'social_links' => self::social_links_schema( __( 'Profile address per platform. Replaces all saved links, so send the ones to keep too.', 'wb-listora' ) ),
				);
		}
		return array();
	}

	/**
	 * Output schema from the short form in a row: "id:i title:s price:n?".
	 *
	 * Types: s string, i integer, n number, b boolean, l list, o object, x any; "?" may be null.
	 * "[]" is a bare list, answered as { items, total }. "*" is an object whose keys depend on the site.
	 *
	 * @param string $output Short form.
	 * @return array<string, mixed>
	 */
	private static function output_schema( string $output ): array {
		if ( '*' === $output ) {
			return array( 'type' => 'object' );
		}
		if ( '[]' === $output ) {
			$output = 'items:l total:i total_pages:i';
		}
		$types      = array(
			's' => 'string',
			'i' => 'integer',
			'n' => 'number',
			'b' => 'boolean',
			'l' => 'array',
			'o' => 'object',
		);
		$properties = array();
		foreach ( explode( ' ', $output ) as $part ) {
			list( $key, $type ) = explode( ':', $part );
			$code               = $type[0];
			if ( 'x' === $code ) {
				$properties[ $key ] = array( 'type' => array( 'object', 'array', 'string', 'number', 'boolean', 'null' ) );
			} else {
				$properties[ $key ] = array( 'type' => str_ends_with( $type, '?' ) ? array( $types[ $code ], 'null' ) : $types[ $code ] );
			}
		}
		return array(
			'type'       => 'object',
			'properties' => $properties,
		);
	}

	/**
	 * Build the REST request an ability call stands for.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route template.
	 * @param array<string, mixed> $input  Ability input.
	 * @return \WP_REST_Request
	 */
	private static function request( string $method, string $route, array $input ): \WP_REST_Request {
		if ( ! str_starts_with( $route, '/manage/' ) ) {
			unset( $input['confirm'] ); // Only these routes ask for it themselves.
		}
		if ( 'PUT /submit/{id}' === $method . ' ' . $route && ! isset( $input['status'] ) && 'draft' === get_post_status( (int) ( $input['id'] ?? 0 ) ) ) {
			$input['status'] = 'draft'; // The submit form publishes a draft by saving it; a change of its title must not.
		}
		$url_params = array();
		$path       = preg_replace_callback(
			'/\{(\w+)\}/',
			static function ( $m ) use ( &$input, &$url_params ) {
				$value               = (string) ( $input[ $m[1] ] ?? '' );
				$url_params[ $m[1] ] = $value;
				unset( $input[ $m[1] ] );
				return rawurlencode( $value );
			},
			$route
		);

		$request = new \WP_REST_Request( $method, '/listora/v1' . $path );
		$request->set_url_params( $url_params );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $input );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( (object) $input ) );
		}
		return $request;
	}

	/**
	 * The route's own permission check.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route template.
	 * @param array<string, mixed> $input  Ability input.
	 * @return bool
	 */
	public static function can( string $method, string $route, array $input ) {
		$handler = self::handler( $method, $route );
		if ( ! $handler ) {
			return false;
		}
		if ( empty( $handler['permission_callback'] ) ) {
			return true;
		}
		// A boolean: core logs a WP_Error from a permission callback as developer misuse.
		$allowed = call_user_func( $handler['permission_callback'], self::request( $method, $route, $input ) );
		if ( is_wp_error( $allowed ) ) {
			// Let "not found" through: run() asks the route again, which refuses with that 404 where this could only say 403.
			return 404 === ( $allowed->get_error_data()['status'] ?? 0 );
		}
		return (bool) $allowed;
	}

	/**
	 * Dispatch the route and return its data. A paged list comes back with its totals.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route template.
	 * @param array<string, mixed> $input  Ability input.
	 * @param bool                 $is_list Whether the route answers a bare list.
	 * @return mixed|\WP_Error
	 */
	public static function run( string $method, string $route, array $input, bool $is_list = false ) {
		$response = rest_do_request( self::request( $method, $route, $input ) );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data    = rest_get_server()->response_to_data( $response, false );
		$headers = $response->get_headers();
		if ( $is_list || ( isset( $headers['X-WP-Total'] ) && is_array( $data ) && wp_is_numeric_array( $data ) ) ) {
			return array(
				'items'       => array_values( (array) $data ),
				'total'       => (int) ( $headers['X-WP-Total'] ?? count( (array) $data ) ),
				'total_pages' => (int) ( $headers['X-WP-TotalPages'] ?? 1 ),
			);
		}
		return $data;
	}
}
