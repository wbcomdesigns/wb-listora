<?php
/**
 * WordPress Abilities for every listing, member and owner outcome.
 *
 * Each ability is one REST route. Running it dispatches the route and its
 * permission is the route's own permission callback, so validation, ownership
 * and side effects have one home. Pro adds its rows through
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
	 * The ability rows: name => [ method, route, description, label, readonly, destructive, idempotent, open_world ].
	 *
	 * The four flags say what running it does, whatever the method: readonly changes nothing,
	 * destructive overwrites, removes or spends without an undo, idempotent has no more effect
	 * when run twice, open_world reaches people or services outside this site.
	 *
	 * @return array<string, array{0:string,1:string,2:string,3:string,4:bool,5:bool,6:bool,7:bool}|array{0:string,1:string,2:string,3?:string}>
	 */
	public static function definitions(): array {
		$rows = array(
			// Discovery.
			'search-listings'         => array( 'GET', '/search', __( 'Search published listings by keyword, type, category, location and filters.', 'wb-listora' ), __( 'Search listings', 'wb-listora' ), true, false, true, false ),
			'list-listings'           => array( 'GET', '/listings', __( 'List listings. Asking for pending or other unpublished statuses needs the matching permission.', 'wb-listora' ), __( 'List listings', 'wb-listora' ), true, false, true, false ),
			'get-listing'             => array( 'GET', '/listings/{id}/detail', __( 'Get one listing with its details.', 'wb-listora' ), __( 'Get listing', 'wb-listora' ), true, false, true, false ),
			'get-related-listings'    => array( 'GET', '/listings/{id}/related', __( 'Get listings related to one listing.', 'wb-listora' ), __( 'Get related listings', 'wb-listora' ), true, false, true, false ),
			'list-listing-types'      => array( 'GET', '/listing-types', __( 'List the listing types.', 'wb-listora' ), __( 'List listing types', 'wb-listora' ), true, false, true, false ),
			'get-listing-type-fields' => array( 'GET', '/listing-types/{slug}/fields', __( 'Get the fields of a listing type.', 'wb-listora' ), __( 'Get listing type fields', 'wb-listora' ), true, false, true, false ),
			'list-type-categories'    => array( 'GET', '/listing-types/{slug}/categories', __( 'List the categories of a listing type.', 'wb-listora' ), __( 'List type categories', 'wb-listora' ), true, false, true, false ),
			'list-reviews'            => array( 'GET', '/listings/{listing_id}/reviews', __( 'List the reviews of a listing. Review text is written by members.', 'wb-listora' ), __( 'List reviews', 'wb-listora' ), true, false, true, false ),
			'list-services'           => array( 'GET', '/listings/{listing_id}/services', __( 'List the services of a listing.', 'wb-listora' ), __( 'List services', 'wb-listora' ), true, false, true, false ),

			// Member.
			'submit-listing'          => array( 'POST', '/submit', __( 'Submit a new listing as the current user.', 'wb-listora' ), __( 'Submit listing', 'wb-listora' ), false, false, false, false ),
			'update-listing'          => array( 'PUT', '/submit/{id}', __( 'Update a listing the current user may edit.', 'wb-listora' ), __( 'Update listing', 'wb-listora' ), false, true, true, false ),
			'check-duplicate-listing' => array( 'POST', '/submit/check-duplicate', __( 'Check whether a listing already exists before submitting.', 'wb-listora' ), __( 'Check duplicate listing', 'wb-listora' ), true, false, true, false ),
			'claim-listing'           => array( 'POST', '/claims', __( 'Claim ownership of a listing.', 'wb-listora' ), __( 'Claim listing', 'wb-listora' ), false, false, false, false ),
			'create-review'           => array( 'POST', '/listings/{listing_id}/reviews', __( 'Post a review on a listing.', 'wb-listora' ), __( 'Create review', 'wb-listora' ), false, false, false, false ),
			'update-review'           => array( 'PUT', '/reviews/{id}', __( 'Edit a review; moderators can also approve or reject it.', 'wb-listora' ), __( 'Update review', 'wb-listora' ), false, true, true, false ),
			'delete-review'           => array( 'DELETE', '/reviews/{id}', __( 'Delete a review.', 'wb-listora' ), __( 'Delete review', 'wb-listora' ), false, true, true, false ),
			'vote-review-helpful'     => array( 'POST', '/reviews/{id}/helpful', __( 'Mark a review as helpful.', 'wb-listora' ), __( 'Vote review helpful', 'wb-listora' ), false, false, false, false ),
			'report-review'           => array( 'POST', '/reviews/{id}/report', __( 'Report a review to the site owner.', 'wb-listora' ), __( 'Report review', 'wb-listora' ), false, false, false, false ),
			'report-listing'          => array( 'POST', '/listings/{id}/report', __( 'Report a listing to the site owner.', 'wb-listora' ), __( 'Report listing', 'wb-listora' ), false, false, false, false ),
			'list-favorites'          => array( 'GET', '/favorites', __( 'List the current user\'s saved listings.', 'wb-listora' ), __( 'List favorites', 'wb-listora' ), true, false, true, false ),
			'add-favorite'            => array( 'POST', '/favorites', __( 'Save a listing.', 'wb-listora' ), __( 'Add favorite', 'wb-listora' ), false, false, true, false ),
			'remove-favorite'         => array( 'DELETE', '/favorites/{listing_id}', __( 'Remove a saved listing.', 'wb-listora' ), __( 'Remove favorite', 'wb-listora' ), false, false, true, false ),
			'contact-listing-owner'   => array( 'POST', '/listings/{id}/contact-form', __( 'Send a message to a listing owner. Sends an email.', 'wb-listora' ), __( 'Contact listing owner', 'wb-listora' ), false, false, false, true ),
			'get-my-stats'            => array( 'GET', '/dashboard/stats', __( 'Get the current user\'s directory figures.', 'wb-listora' ), __( 'Get my stats', 'wb-listora' ), true, false, true, false ),
			'list-my-listings'        => array( 'GET', '/dashboard/listings', __( 'List the current user\'s listings.', 'wb-listora' ), __( 'List my listings', 'wb-listora' ), true, false, true, false ),
			'list-my-reviews'         => array( 'GET', '/dashboard/reviews', __( 'List reviews on and by the current user.', 'wb-listora' ), __( 'List my reviews', 'wb-listora' ), true, false, true, false ),
			'list-my-claims'          => array( 'GET', '/dashboard/claims', __( 'List the current user\'s claims.', 'wb-listora' ), __( 'List my claims', 'wb-listora' ), true, false, true, false ),
			'get-my-profile'          => array( 'GET', '/dashboard/profile', __( 'Get the current user\'s directory profile.', 'wb-listora' ), __( 'Get my profile', 'wb-listora' ), true, false, true, false ),
			'update-my-profile'       => array( 'PUT', '/dashboard/profile', __( 'Update the current user\'s directory profile.', 'wb-listora' ), __( 'Update my profile', 'wb-listora' ), false, true, true, false ),
			'list-my-notifications'   => array( 'GET', '/dashboard/notifications', __( 'List the current user\'s notifications.', 'wb-listora' ), __( 'List my notifications', 'wb-listora' ), true, false, true, false ),
			'mark-notifications-read' => array( 'PUT', '/dashboard/notifications/read', __( 'Mark notifications as read.', 'wb-listora' ), __( 'Mark notifications read', 'wb-listora' ), false, false, true, false ),
			'list-blocked-members'    => array( 'GET', '/me/blocks', __( 'List members the current user blocked.', 'wb-listora' ), __( 'List blocked members', 'wb-listora' ), true, false, true, false ),
			'block-member'            => array( 'POST', '/me/blocks', __( 'Block a member.', 'wb-listora' ), __( 'Block member', 'wb-listora' ), false, false, true, false ),
			'unblock-member'          => array( 'DELETE', '/me/blocks/{user_id}', __( 'Unblock a member.', 'wb-listora' ), __( 'Unblock member', 'wb-listora' ), false, false, true, false ),

			// Listing owner.
			'deactivate-listing'      => array( 'POST', '/listings/{id}/deactivate', __( 'Take a listing offline.', 'wb-listora' ), __( 'Deactivate listing', 'wb-listora' ), false, false, true, false ),
			'reactivate-listing'      => array( 'POST', '/listings/{id}/reactivate', __( 'Put a deactivated listing back online.', 'wb-listora' ), __( 'Reactivate listing', 'wb-listora' ), false, false, true, false ),
			'get-renewal-quote'       => array( 'GET', '/listings/{id}/renewal-quote', __( 'Get what renewing a listing costs.', 'wb-listora' ), __( 'Get renewal quote', 'wb-listora' ), true, false, true, false ),
			'renew-listing'           => array( 'POST', '/listings/{id}/renew', __( 'Renew a listing. Can spend credits.', 'wb-listora' ), __( 'Renew listing', 'wb-listora' ), false, true, false, false ),
			'feature-listing'         => array( 'POST', '/listings/{id}/feature', __( 'Feature a listing. Can spend credits.', 'wb-listora' ), __( 'Feature listing', 'wb-listora' ), false, true, false, false ),
			'delete-listing'          => array( 'DELETE', '/listings/{id}', __( 'Delete a listing.', 'wb-listora' ), __( 'Delete listing', 'wb-listora' ), false, true, true, false ),
			'reply-to-review'         => array( 'POST', '/reviews/{id}/reply', __( 'Reply to a review of your listing.', 'wb-listora' ), __( 'Reply to review', 'wb-listora' ), false, false, false, false ),
			'create-service'          => array( 'POST', '/listings/{listing_id}/services', __( 'Add a service to a listing.', 'wb-listora' ), __( 'Create service', 'wb-listora' ), false, false, false, false ),
			'update-service'          => array( 'PUT', '/services/{id}', __( 'Update a service.', 'wb-listora' ), __( 'Update service', 'wb-listora' ), false, true, true, false ),
			'delete-service'          => array( 'DELETE', '/services/{id}', __( 'Delete a service.', 'wb-listora' ), __( 'Delete service', 'wb-listora' ), false, true, true, false ),
			'reorder-services'        => array( 'POST', '/listings/{listing_id}/services/reorder', __( 'Change the order of a listing\'s services.', 'wb-listora' ), __( 'Reorder services', 'wb-listora' ), false, false, true, false ),
			'list-leads'              => array( 'GET', '/leads', __( 'List enquiries received. Message text is written by visitors.', 'wb-listora' ), __( 'List leads', 'wb-listora' ), true, false, true, false ),
			'get-lead'                => array( 'GET', '/leads/{id}', __( 'Get one enquiry.', 'wb-listora' ), __( 'Get lead', 'wb-listora' ), true, false, true, false ),
			'reply-to-lead'           => array( 'POST', '/leads/{id}/reply', __( 'Reply to an enquiry. Sends an email.', 'wb-listora' ), __( 'Reply to lead', 'wb-listora' ), false, false, false, true ),
			'delete-lead'             => array( 'DELETE', '/leads/{id}', __( 'Delete an enquiry.', 'wb-listora' ), __( 'Delete lead', 'wb-listora' ), false, true, true, false ),
			'submit-listing-to-space' => array( 'POST', '/listings/{id}/spaces', __( 'Offer a listing to a community space.', 'wb-listora' ), __( 'Submit listing to space', 'wb-listora' ), false, false, false, false ),
			'list-space-listings'     => array( 'GET', '/spaces/{space_id}/listings', __( 'List the listings shown in a space.', 'wb-listora' ), __( 'List space listings', 'wb-listora' ), true, false, true, false ),
			'list-space-pending'      => array( 'GET', '/spaces/{space_id}/listings/pending', __( 'List listings waiting for a space\'s approval.', 'wb-listora' ), __( 'List space pending', 'wb-listora' ), true, false, true, false ),
			'approve-space-listing'   => array( 'POST', '/spaces/{space_id}/listings/{id}/approve', __( 'Approve a listing for a space.', 'wb-listora' ), __( 'Approve space listing', 'wb-listora' ), false, false, true, false ),
			'remove-space-listing'    => array( 'DELETE', '/spaces/{space_id}/listings/{id}', __( 'Remove a listing from a space.', 'wb-listora' ), __( 'Remove space listing', 'wb-listora' ), false, false, true, false ),

			// Site owner.
			'list-review-queue'       => array( 'GET', '/reviews', __( 'List reviews across the site by status, reported, rating or reply. Review and report text is written by members.', 'wb-listora' ), __( 'List review queue', 'wb-listora' ), true, false, true, false ),
			'list-listing-reports'    => array( 'GET', '/listings/reports', __( 'List reported listings and what was reported. Report text is written by members.', 'wb-listora' ), __( 'List listing reports', 'wb-listora' ), true, false, true, false ),
			'clear-listing-reports'   => array( 'DELETE', '/listings/{id}/reports', __( 'Clear the reports on a listing.', 'wb-listora' ), __( 'Clear listing reports', 'wb-listora' ), false, true, true, false ),
			'list-suspended-members'  => array( 'GET', '/members/suspended', __( 'List suspended members.', 'wb-listora' ), __( 'List suspended members', 'wb-listora' ), true, false, true, false ),
			'suspend-member'          => array( 'POST', '/members/{user_id}/suspension', __( 'Suspend a member so they cannot post or edit.', 'wb-listora' ), __( 'Suspend member', 'wb-listora' ), false, true, false, false ),
			'reinstate-member'        => array( 'DELETE', '/members/{user_id}/suspension', __( 'Lift a member\'s suspension.', 'wb-listora' ), __( 'Reinstate member', 'wb-listora' ), false, false, true, false ),
			'moderate-listings'       => array( 'POST', '/listings/bulk-moderate', __( 'Approve, reject, feature or trash listings by id.', 'wb-listora' ), __( 'Moderate listings', 'wb-listora' ), false, true, false, false ),
			'list-claims'             => array( 'GET', '/claims', __( 'List ownership claims.', 'wb-listora' ), __( 'List claims', 'wb-listora' ), true, false, true, false ),
			'decide-claim'            => array( 'PUT', '/claims/{id}', __( 'Approve or reject a claim. Can transfer the listing and send email.', 'wb-listora' ), __( 'Decide claim', 'wb-listora' ), false, true, true, false ),
			'delete-claim'            => array( 'DELETE', '/claims/{id}', __( 'Delete a claim.', 'wb-listora' ), __( 'Delete claim', 'wb-listora' ), false, true, true, false ),
			'create-listing-type'     => array( 'POST', '/listing-types', __( 'Create a listing type.', 'wb-listora' ), __( 'Create listing type', 'wb-listora' ), false, false, false, false ),
			'update-listing-type'     => array( 'PUT', '/listing-types/{slug}', __( 'Update a listing type and its fields.', 'wb-listora' ), __( 'Update listing type', 'wb-listora' ), false, true, true, false ),
			'delete-listing-type'     => array( 'DELETE', '/listing-types/{slug}', __( 'Delete a listing type.', 'wb-listora' ), __( 'Delete listing type', 'wb-listora' ), false, true, true, false ),
			'get-settings'            => array( 'GET', '/settings', __( 'Read the directory settings.', 'wb-listora' ), __( 'Get settings', 'wb-listora' ), true, false, true, false ),
			'update-settings'         => array( 'PUT', '/settings', __( 'Change directory settings.', 'wb-listora' ), __( 'Update settings', 'wb-listora' ), false, true, true, false ),
			'get-notification-log'    => array( 'GET', '/settings/notifications/log', __( 'See which emails were sent or failed.', 'wb-listora' ), __( 'Get notification log', 'wb-listora' ), true, false, true, false ),
			'preview-notification'    => array( 'GET', '/settings/notifications/preview', __( 'Preview a notification email.', 'wb-listora' ), __( 'Preview notification', 'wb-listora' ), true, false, true, false ),
			'send-test-notification'  => array( 'POST', '/settings/notifications/test', __( 'Send a test notification email.', 'wb-listora' ), __( 'Send test notification', 'wb-listora' ), false, false, false, true ),
		);

		/**
		 * Filters the Listora ability rows. Pro adds its own here.
		 *
		 * @since 2.1.3
		 *
		 * @param array $rows name => [ method, route (under listora/v1), description, label, readonly, destructive, idempotent, open_world ].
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

			wp_register_ability(
				'listora/' . $name,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => self::CATEGORY,
					'input_schema'        => self::input_schema( $route, $handler ),
					'execute_callback'    => static function ( $input = array() ) use ( $method, $route ) {
						return self::run( $method, $route, (array) $input );
					},
					'permission_callback' => static function ( $input = array() ) use ( $method, $route ) {
						return self::can( $method, $route, (array) $input );
					},
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => self::is_mcp_public( $name, $readonly ) ),
						'annotations'  => array(
							'readonly'    => $readonly,
							'destructive' => $destructive,
							'idempotent'  => $idempotent,
							'open_world'  => $open_world,
						),
					),
				)
			);
		}
	}

	/**
	 * Whether an MCP connector is offered this ability: reading and moderation.
	 *
	 * Member writes and anything that moves money stay off, and so do reads that
	 * return keys, addresses of outgoing hooks, tax details or visitor IPs.
	 *
	 * @param string $name Ability name without the namespace.
	 * @param bool   $read Whether it changes nothing.
	 * @return bool
	 */
	private static function is_mcp_public( string $name, bool $read ): bool {
		$private    = array( 'get-settings', 'get-notification-log', 'get-billing-details', 'list-webhooks', 'list-webhook-deliveries', 'get-audit-log', 'get-receipt', 'get-coupon-usage', 'list-moderators', 'list-leads', 'get-lead' ); // The last four return people's emails.
		$moderation = array( 'moderate-listings', 'decide-claim', 'update-review', 'delete-review', 'clear-listing-reports', 'suspend-member', 'reinstate-member' );
		$public     = $read ? ! in_array( $name, $private, true ) : in_array( $name, $moderation, true );

		/**
		 * Filters whether an MCP connector is offered a Listora ability. The
		 * ability's own permission check applies either way.
		 *
		 * @since 2.1.3
		 *
		 * @param bool   $public Default: reads without sensitive data, and moderation.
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
	 * Input schema from the route's declared arguments plus its path parameters.
	 *
	 * @param string               $route   Route template.
	 * @param array<string, mixed> $handler REST handler.
	 * @return array<string, mixed>
	 */
	private static function input_schema( string $route, array $handler ): array {
		$properties = array();
		$required   = array();
		$keep       = array_flip( array( 'type', 'description', 'enum', 'default', 'items', 'properties', 'format', 'minimum', 'maximum', 'minLength', 'maxLength' ) );

		foreach ( (array) ( $handler['args'] ?? array() ) as $key => $arg ) {
			$property = array_intersect_key( (array) $arg, $keep );
			if ( empty( $property['type'] ) ) {
				$property['type'] = array( 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' );
			}
			$properties[ $key ] = $property;
			if ( ! empty( $arg['required'] ) ) {
				$required[] = (string) $key;
			}
		}

		preg_match_all( '/\{(\w+)\}/', $route, $path );
		foreach ( $path[1] as $key ) {
			$properties[ $key ] = array( 'type' => 'slug' === $key ? 'string' : 'integer' );
			$required[]         = $key;
		}

		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			// Some routes read fields they cannot declare (per-type listing fields).
			'additionalProperties' => true,
		);
		if ( $required ) {
			$schema['required'] = array_values( array_unique( $required ) );
		} else {
			$schema['default'] = array();
		}
		return $schema;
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
		return ! is_wp_error( $allowed ) && $allowed;
	}

	/**
	 * Dispatch the route and return its data. A paged list comes back with its totals.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route template.
	 * @param array<string, mixed> $input  Ability input.
	 * @return mixed|\WP_Error
	 */
	public static function run( string $method, string $route, array $input ) {
		$response = rest_do_request( self::request( $method, $route, $input ) );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data    = rest_get_server()->response_to_data( $response, false );
		$headers = $response->get_headers();
		if ( isset( $headers['X-WP-Total'] ) && is_array( $data ) && wp_is_numeric_array( $data ) ) {
			return array(
				'items'       => $data,
				'total'       => (int) $headers['X-WP-Total'],
				'total_pages' => (int) ( $headers['X-WP-TotalPages'] ?? 1 ),
			);
		}
		return $data;
	}
}
