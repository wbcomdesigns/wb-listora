<?php
/**
 * REST Dashboard Controller — user dashboard data endpoints.
 *
 * @package WBListora\REST
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

use WBListora\Core\Cache;
use WBListora\Core\Dashboard_Data;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Provides dashboard data — user's listings, reviews, stats, profile.
 */
class Dashboard_Controller extends WP_REST_Controller {

	protected $namespace = WB_LISTORA_REST_NAMESPACE;
	protected $rest_base = 'dashboard';

	/**
	 * Notification events a member can switch off, keyed to their label.
	 *
	 * The one list: the Profile tab renders it and update_profile() saves it.
	 * Admin-only emails (listing / claim submitted) are not member toggles.
	 *
	 * @since 1.9.0
	 *
	 * @return array<string, string> Event key => label.
	 */
	public static function member_notification_events(): array {
		$events = array(
			'listing_approved'      => __( 'Listing approved and published', 'wb-listora' ),
			'listing_rejected'      => __( 'Listing rejected', 'wb-listora' ),
			'listing_expired'       => __( 'Listing expired', 'wb-listora' ),
			'listing_expiring_soon' => __( 'Listing expiration reminders', 'wb-listora' ),
			'review_received'       => __( 'New review on my listing', 'wb-listora' ),
			'review_reply'          => __( 'Owner replied to my review', 'wb-listora' ),
			'review_reminder'       => __( 'Reminders to reply to reviews', 'wb-listora' ),
			'weekly_summary'        => __( 'Weekly summary of how my listings did', 'wb-listora' ),
			'review_helpful'        => __( 'My review reaches a helpful-vote milestone', 'wb-listora' ),
			'draft_reminder'        => __( 'Reminders to finish my draft listings', 'wb-listora' ),
			'claim_approved'        => __( 'My claim was approved', 'wb-listora' ),
			'claim_rejected'        => __( 'My claim was rejected', 'wb-listora' ),
		);

		/**
		 * Filter the emails a member can switch off on their Profile tab.
		 *
		 * Each key is stored as `_listora_notify_{key}` user meta and read by
		 * the sender before it mails. Pro adds its credit, plan and Needs
		 * events here.
		 *
		 * @since 1.9.0
		 *
		 * @param array<string,string> $events Event key => member-facing label.
		 */
		$filtered = apply_filters( 'wb_listora_member_notification_events', $events );

		return is_array( $filtered ) ? $filtered : $events;
	}

	/**
	 * Register routes.
	 */
	public function register_routes() {
		// GET /dashboard/stats
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/stats',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_stats' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
				),
			)
		);

		// GET /dashboard/listings
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/listings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_listings' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'status'       => array(
							'type'    => 'string',
							'default' => '',
							// Constrained deliberately. With no enum an unknown
							// value was accepted and then ignored by the query,
							// so a client filtering on a status the plugin does
							// not register got the UNFILTERED list back with no
							// hint the filter had done nothing — tapping
							// "Expired" showed a member every listing they own,
							// published ones included. An invalid value must
							// fail loudly, not silently widen the result set.
							'enum'    => array_merge(
								array( '' ),
								class_exists( '\\WBListora\\Workflow\\Status_Manager' )
									? array_keys( \WBListora\Workflow\Status_Manager::get_statuses() )
									: array()
							),
						),
						'page'         => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page'     => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
						// Narrow to one listing type, for a dashboard page that
						// belongs to one type. Unvalidated against the registry
						// on purpose: an unknown slug honestly returns nothing,
						// and types can change under a long-lived app session.
						'listing_type' => array(
							'type'    => 'string',
							'default' => '',
						),
						// OPTIONAL cursor pagination — pass the last-seen post
						// ID (or `next_cursor` from the previous response) to
						// switch from O(N) OFFSET to O(1) keyset pagination.
						// Omit `cursor` to keep the existing OFFSET behaviour.
						// See SKILL.md Part 2.3 / scale-and-cache.md §2.2.
						'cursor'       => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Cursor pagination - last-seen listing ID. When present, results are returned with id < cursor ORDER BY id DESC.', 'wb-listora' ),
						),
					),
				),
			)
		);

		// GET /dashboard/reviews
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/reviews',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_reviews' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 20,
							'minimum' => 1,
							'maximum' => 100,
						),
						// OPTIONAL cursor pagination — last-seen review ID for
						// the written list. Switches to keyset pagination on
						// the `written` query (received-list still uses
						// OFFSET, gated by total). See scale-and-cache.md §2.2.
						'cursor'   => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Cursor pagination - last-seen review ID for the written list.', 'wb-listora' ),
						),
					),
				),
			)
		);

		// GET /dashboard/claims — user's own claims with status.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/claims',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_my_claims' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 50,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// GET + PUT /dashboard/profile
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/profile',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_profile' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_profile' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'display_name' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'description'  => array(
							'type'              => 'string',
							'sanitize_callback' => 'wb_listora_clean_text',
						),
						// Text the route reads; declared so a list is refused (Request_Shape_Guard).
						'first_name'   => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'last_name'    => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'website'      => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'email'        => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'phone'        => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'notification_prefs' => array(
							'description'          => __( 'Email choices to change, event => on or off. Events left out keep their value.', 'wb-listora' ),
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'boolean' ),
						),
					),
				),
			)
		);

		// GET /dashboard/notifications
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_notifications' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 50,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// PUT /dashboard/notifications/read
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications/read',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'mark_notifications_read' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
				),
			)
		);
	}

	/**
	 * Dashboard stats summary.
	 *
	 * Uses the WP-core `wp_cache_set_last_changed( $group )` incrementor
	 * pattern. When a listing/review/favorite write fires, Cache::bump()
	 * flips the dashboard group's last-changed value and the next read
	 * builds a new cache key — orphaned keys evict via the object-cache
	 * backend's normal eviction. No transient LIKE-DELETE, no manual
	 * key tracking. See Cache::on_settings_updated() and Cache::init().
	 */
	public function get_stats( $request ) {
		$user_id = get_current_user_id();
		$stats   = Dashboard_Data::stats( $user_id );

		$data = array(
			'listings'         => array(
				'published' => $stats['published'],
				'pending'   => $stats['pending'],
				'expired'   => $stats['expired'],
				'draft'     => $stats['draft'],
			),
			// Everything the member's Reviews tab contains; the halves stay available.
			'reviews'          => $stats['reviews_total'],
			'reviews_written'  => $stats['reviews'],
			'reviews_received' => $stats['reviews_received'],
			'favorites'        => $stats['favorites'],
			'claims'           => array(
				'pending'  => $stats['claims_pending'],
				'approved' => $stats['claims_approved'],
				'rejected' => $stats['claims_rejected'],
			),
		);

		/**
		 * Filters the dashboard stats REST response data.
		 *
		 * @param array           $data    Dashboard stats data.
		 * @param int             $user_id Current user ID.
		 * @param WP_REST_Request $request REST request.
		 */
		$data = apply_filters( 'wb_listora_rest_prepare_dashboard_stats', $data, $user_id, $request );

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * User's listings.
	 *
	 * Two pagination modes:
	 *
	 * 1. OFFSET (default, back-compat): pass `page` + `per_page` and the
	 *    response includes `total`, `pages`, `has_more`.
	 * 2. CURSOR (opt-in): pass `cursor` (last-seen post ID). The response
	 *    additionally includes `cursor` (echoed input) and `next_cursor`
	 *    (the last ID in this slice — pass it back to fetch the next page
	 *    in O(1) regardless of page depth).
	 *
	 * Both modes return the standard list envelope so a client that
	 * doesn't understand cursors still renders correctly.
	 */
	public function get_listings( $request ) {
		$user_id      = get_current_user_id();
		$status       = (string) $request->get_param( 'status' );
		$listing_type = sanitize_title( (string) $request->get_param( 'listing_type' ) );
		// Same helper the block's server render uses, so the app and the web
		// page cannot disagree about what a Jobs dashboard contains.
		$type_args        = wb_listora_listing_type_query_args( $listing_type );
		$page             = (int) $request->get_param( 'page' );
		$per_page         = (int) $request->get_param( 'per_page' );
		$has_cursor_param = null !== $request->get_param( 'cursor' ) && '' !== $request->get_param( 'cursor' );
		$cursor           = $has_cursor_param ? max( 0, (int) $request->get_param( 'cursor' ) ) : null;

		// Same status list the block's server render uses, including
		// `listora_payment` (paused awaiting credits).
		$post_status = $status
			? array( $status )
			: wb_listora_member_listing_statuses();

		// `total` is the same in both modes — UI uses it to render counts.
		$total = wb_listora_count_user_listings( $user_id, $post_status, $listing_type );

		if ( null !== $cursor ) {
			// Cursor mode — keyset pagination via WHERE id < ?.
			$post_ids = $this->fetch_listing_ids_after_cursor( $user_id, $post_status, $cursor, $per_page, $listing_type );
			// No type clause here: the SELECT above already applied it, and a
			// second copy is just another thing to keep in step.
			$posts = empty( $post_ids ) ? array() : get_posts(
				array(
					'post_type'      => 'listora_listing',
					'post__in'       => $post_ids,
					'orderby'        => 'post__in',
					'posts_per_page' => count( $post_ids ),
					'post_status'    => $post_status,
				)
			);

			$listings    = array_map( array( $this, 'shape_dashboard_listing' ), $posts );
			$next_cursor = ! empty( $post_ids ) ? (int) end( $post_ids ) : null;
			// `has_more` here is "did we return a full page" — if a partial
			// page came back, there's nothing left below the cursor.
			$has_more = count( $post_ids ) >= $per_page;

			return new WP_REST_Response(
				array(
					'listings'    => $listings,
					'total'       => (int) $total,
					'cursor'      => $cursor,
					'next_cursor' => $has_more ? $next_cursor : null,
					'has_more'    => $has_more,
					// Page-mode keys kept for envelope compatibility.
					'pages'       => $per_page > 0 ? (int) ceil( $total / $per_page ) : 0,
				),
				200
			);
		}

		// OFFSET mode — unchanged behaviour for existing clients.
		$args = array_merge(
			array(
				'post_type'      => 'listora_listing',
				'author'         => $user_id,
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'order'          => 'DESC',
				'post_status'    => $post_status,
			),
			$type_args
		);

		$query    = new \WP_Query( $args );
		$listings = array_map( array( $this, 'shape_dashboard_listing' ), $query->posts );

		$offset      = ( $page - 1 ) * $per_page;
		$has_more    = ( $offset + count( $query->posts ) ) < $query->found_posts;
		$next_cursor = ! empty( $query->posts ) && $has_more ? (int) end( $query->posts )->ID : null;

		return new WP_REST_Response(
			array(
				'listings'    => $listings,
				'total'       => (int) $query->found_posts,
				'pages'       => (int) $query->max_num_pages,
				'has_more'    => $has_more,
				// Surface cursor + next_cursor in offset responses too so a
				// client can switch modes mid-session without needing a
				// separate "first page" call.
				'cursor'      => null,
				'next_cursor' => $next_cursor,
			),
			200
		);
	}

	/**
	 * Cursor-mode SELECT — fetch listing IDs strictly below the cursor,
	 * ordered by id DESC. Returns IDs only so the caller can run a single
	 * `get_posts( post__in )` and preserve cache priming + `the_post`
	 * filters from WP core.
	 *
	 * Cursor of 0 is treated as "first page" by using PHP_INT_MAX.
	 *
	 * @param int      $user_id    User ID.
	 * @param string[] $post_status Allowed post statuses.
	 * @param int      $cursor      Last-seen ID (0 = first page).
	 * @param int      $per_page    Page size.
	 * @param string   $type_slug   Listing-type slug, or '' for every type.
	 * @return int[]
	 */
	private function fetch_listing_ids_after_cursor( $user_id, array $post_status, $cursor, $per_page, $type_slug = '' ): array {
		global $wpdb;
		$cursor       = $cursor > 0 ? (int) $cursor : PHP_INT_MAX;
		$placeholders = implode( ',', array_fill( 0, count( $post_status ), '%s' ) );

		// The type has to be part of THIS query. Filtering the page after the
		// SELECT returns fewer rows than asked for, and `has_more` is computed
		// from that count - so a Jobs dashboard would report "no more" while
		// the member still had pages of jobs below the cursor.
		$type_join  = '';
		$type_where = '';
		$type_param = array();
		if ( '' !== $type_slug ) {
			$term = get_term_by( 'slug', $type_slug, 'listora_listing_type' );
			if ( ! $term instanceof \WP_Term ) {
				return array();
			}
			$type_join  = "INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID";
			$type_where = 'AND tr.term_taxonomy_id = %d';
			$type_param = array( (int) $term->term_taxonomy_id );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- direct core-table query no WP API covers, only the site table prefix and fixed SQL fragments are interpolated, values bound by prepare()
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				{$type_join}
				WHERE p.post_type = 'listora_listing'
				AND p.post_author = %d
				AND p.post_status IN ({$placeholders})
				{$type_where}
				AND p.ID < %d
				ORDER BY p.ID DESC
				LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table from the site table prefix, type_where is a fixed fragment with a %d placeholder.
				...array_merge( array( $user_id ), $post_status, $type_param, array( $cursor, $per_page ) )
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Shape a listing row for the dashboard list response.
	 *
	 * @param \WP_Post $post Post object.
	 * @return array<string, mixed>
	 */
	private function shape_dashboard_listing( $post ): array {
		$type = \WBListora\Core\Listing_Type_Registry::instance()->get_for_post( $post->ID );
		return array(
			'id'        => (int) $post->ID,
			'title'     => wb_listora_decode_text( $post->post_title ),
			'status'    => $post->post_status,
			'type'      => $type ? $type->get_name() : '',
			'url'       => get_permalink( $post->ID ),
			'edit_url'  => $this->get_submission_page_url( $post->ID ),
			'date'      => $post->post_date,
			// Empty when the listing cannot expire (expiration off, no end date).
			'expiry'    => \WBListora\Workflow\Status_Manager::expiry_timestamp( $post->ID ) ? get_post_meta( $post->ID, '_listora_expiration_date', true ) : '',
			'thumbnail' => get_the_post_thumbnail_url( $post->ID, 'thumbnail' ),
		);
	}

	/**
	 * User's own claim submissions with current status.
	 *
	 * Returns the standard list envelope `{claims, total, pages, has_more}`
	 * so app clients can rely on the same pagination shape used everywhere
	 * else in the API.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_my_claims( $request ) {
		// Customer-facing claims surface follows the claims feature toggle (the
		// dashboard tab is hidden when off; gate the REST read to match). Admin
		// claims management is intentionally NOT gated so the existing backlog
		// stays processable after the feature is disabled.
		if ( function_exists( 'wb_listora_feature_enabled' ) && ! wb_listora_feature_enabled( 'claims' ) ) {
			return new \WP_Error(
				'listora_claims_disabled',
				__( 'Claiming is not enabled.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		$user_id = get_current_user_id();

		$per_page = (int) $request->get_param( 'per_page' );
		$per_page = $per_page > 0 ? min( $per_page, 100 ) : 20;
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$offset   = ( $page - 1 ) * $per_page;

		$total  = Dashboard_Data::count_claims( $user_id );
		$claims = Dashboard_Data::list_claims( $user_id, $per_page, $offset );

		$data = array();
		foreach ( $claims as $claim ) {
			$data[] = array(
				'id'            => (int) $claim['id'],
				'listing_id'    => (int) $claim['listing_id'],
				'listing_title' => wb_listora_decode_text( $claim['listing_title'] ?? '' ),
				'listing_url'   => get_permalink( (int) $claim['listing_id'] ),
				'status'        => $claim['status'],
				'proof_text'    => wb_listora_decode_text( $claim['proof_text'] ),
				'admin_notes'   => wb_listora_decode_text( $claim['admin_notes'] ?? '' ),
				'created_at'    => $claim['created_at'],
				'updated_at'    => $claim['updated_at'],
			);
		}

		return new \WP_REST_Response(
			array(
				'claims'   => $data,
				'total'    => $total,
				'pages'    => $per_page > 0 ? (int) ceil( $total / $per_page ) : 0,
				'has_more' => ( $offset + count( $data ) ) < $total,
				'page'     => $page,
				'per_page' => $per_page,
			),
			200
		);
	}

	/**
	 * User's reviews (written + received).
	 *
	 * Pagination modes:
	 * - OFFSET (default): pass `page` + `per_page`. Both `written` and
	 *   `received` lists use the same offset (page 2 fetches the next
	 *   `per_page` of each).
	 * - CURSOR (opt-in): pass `cursor` (last-seen review ID). The `written`
	 *   query switches to `WHERE r.id < ? ORDER BY r.id DESC` keyset
	 *   pagination. The `received` list still uses OFFSET (it joins through
	 *   posts.post_author so the keyset key would be ambiguous — apps that
	 *   need a deeply-paginated received list should request it separately).
	 */
	public function get_reviews( $request ) {
		$user_id = get_current_user_id();

		$per_page         = (int) $request->get_param( 'per_page' );
		$per_page         = $per_page > 0 ? min( $per_page, 100 ) : 20;
		$page             = max( 1, (int) $request->get_param( 'page' ) );
		$offset           = ( $page - 1 ) * $per_page;
		$has_cursor_param = null !== $request->get_param( 'cursor' ) && '' !== $request->get_param( 'cursor' );
		$cursor           = $has_cursor_param ? max( 0, (int) $request->get_param( 'cursor' ) ) : null;

		// Cache via the dashboard group's last-changed incrementor — bumps
		// on review write hooks (Cache::bump_reviews) so the next read
		// re-computes. Cursor included in the base so cursor + offset
		// responses cache independently.
		$cache_disc = null === $cursor ? "p{$page}:n{$per_page}" : "c{$cursor}:n{$per_page}";
		$base_key   = "reviews:user:{$user_id}:{$cache_disc}";
		$cache_key  = Cache::key( Cache::GROUP_DASHBOARD, $base_key );
		$cached     = wp_cache_get( $cache_key, Cache::GROUP_DASHBOARD );

		if ( false !== $cached ) {
			return new WP_REST_Response( self::review_rows( $cached ), 200 );
		}

		$written        = Dashboard_Data::list_reviews_written( $user_id, $per_page, $offset, $cursor );
		$received       = Dashboard_Data::list_reviews_received( $user_id, $per_page, $offset );
		$written_total  = Dashboard_Data::count_reviews_written( $user_id );
		$received_total = Dashboard_Data::count_reviews_received( $user_id );

		$written_pages  = $per_page > 0 ? (int) ceil( $written_total / $per_page ) : 0;
		$received_pages = $per_page > 0 ? (int) ceil( $received_total / $per_page ) : 0;

		$data = array(
			'written'           => $written,
			'received'          => $received,
			'written_total'     => $written_total,
			'received_total'    => $received_total,
			'written_pages'     => $written_pages,
			'received_pages'    => $received_pages,
			'written_has_more'  => ( $offset + count( $written ) ) < $written_total,
			'received_has_more' => ( $offset + count( $received ) ) < $received_total,
			'page'              => $page,
			'per_page'          => $per_page,
		);

		wp_cache_set( $cache_key, $data, Cache::GROUP_DASHBOARD );

		return new WP_REST_Response( self::review_rows( $data ), 200 );
	}

	/**
	 * Reviews ready for the API: text as typed, and stored photo IDs swapped for the photos this member may see.
	 *
	 * Photos after the cache on purpose: blocking someone or switching review photos off counts at once.
	 *
	 * @param array<string, mixed> $data Reviews answer with raw rows.
	 * @return array<string, mixed>
	 */
	private static function review_rows( array $data ): array {
		$photos = \WBListora\Core\Reviews_Model::photos( array_merge( $data['written'], $data['received'] ) );
		foreach ( array( 'written', 'received' ) as $list ) {
			foreach ( $data[ $list ] as &$row ) {
				$row['photos'] = $photos[ (int) $row['id'] ] ?? array();
				foreach ( array( 'title', 'content', 'owner_reply', 'listing_title', 'user_name' ) as $field ) {
					if ( isset( $row[ $field ] ) ) {
						$row[ $field ] = wb_listora_decode_text( $row[ $field ] );
					}
				}
			}
			unset( $row );
		}
		return $data;
	}

	/**
	 * Get current user profile.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_profile( $request ) {
		$user_id = get_current_user_id();
		$user    = wp_get_current_user();

		// Listing count (published).
		$listing_count = (int) count_user_posts( $user_id, 'listora_listing', true );

		$review_count   = Dashboard_Data::count_reviews_written( $user_id );
		$favorite_count = Dashboard_Data::count_favorites( $user_id );

		// Notification preferences.
		$notification_prefs  = array();
		$notification_events = array();
		foreach ( self::member_notification_events() as $event => $name ) {
			$meta_value                   = get_user_meta( $user_id, '_listora_notify_' . $event, true );
			$notification_prefs[ $event ] = '' === $meta_value ? true : (bool) $meta_value;
			// The switches worth showing: a kind the site owner turned off is never sent.
			if ( wb_listora_notification_enabled( $event ) ) {
				$notification_events[] = array(
					'key'  => (string) $event,
					'name' => (string) $name,
				);
			}
		}

		$social_links = get_user_meta( $user_id, '_listora_social_links', true );
		if ( ! is_array( $social_links ) ) {
			$social_links = array();
		}

		$data = array(
			'id'                       => $user_id,
			'display_name'             => $user->display_name,
			'email'                    => $user->user_email,
			'first_name'               => $user->first_name,
			'last_name'                => $user->last_name,
			'phone'                    => (string) get_user_meta( $user_id, '_listora_phone', true ),
			'website'                  => $user->user_url,
			'social_links'             => $social_links,
			'avatar_url'               => get_avatar_url( $user_id, array( 'size' => 96 ) ),
			'bio'                      => $user->description,
			'notification_preferences' => $notification_prefs,
			'notification_events'      => $notification_events,
			'listing_count'            => $listing_count,
			'review_count'             => $review_count,
			'favorite_count'           => $favorite_count,
			'member_since'             => $user->user_registered,
			// Undone only by POST /me/reactivate, so a client must know to offer it.
			'deactivated'              => wb_listora_is_account_deactivated( $user_id ),
		);

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Update user profile.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function update_profile( $request ) {
		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );
		$data    = array( 'ID' => $user_id );

		if ( ! $user ) {
			return new \WP_Error(
				'listora_no_user',
				__( 'Account not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		if ( $request->has_param( 'display_name' ) ) {
			// Blank would make WordPress fall back to the login, which 2.0.0 never shows.
			if ( '' === trim( sanitize_text_field( (string) $request->get_param( 'display_name' ) ) ) ) {
				return new \WP_Error( 'listora_display_name_required', __( 'Please enter a display name.', 'wb-listora' ), array( 'status' => 400 ) );
			}
			if ( mb_strlen( (string) $request->get_param( 'display_name' ) ) > wb_listora_text_limits()['display_name'] ) {
				return new \WP_Error( 'listora_display_name_too_long', __( 'The display name is too long. Use 250 characters or fewer.', 'wb-listora' ), array( 'status' => 400 ) );
			}
			$data['display_name'] = $request->get_param( 'display_name' );
		}

		if ( $request->has_param( 'first_name' ) ) {
			$data['first_name'] = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		}

		if ( $request->has_param( 'last_name' ) ) {
			$data['last_name'] = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		}

		if ( $request->has_param( 'description' ) ) {
			$data['description'] = $request->get_param( 'description' );
			// A longer bio saved before 2.3.1 does not stop the member changing something else. The stored
			// one is cleaned like the sent one; wp-admin stores CR LF, browsers send LF.
			$same = normalize_whitespace( wb_listora_clean_text( $user->description ) ) === normalize_whitespace( (string) $data['description'] );
			if ( ! $same && mb_strlen( (string) $data['description'] ) > wb_listora_text_limits()['bio'] ) {
				return new \WP_Error( 'listora_bio_too_long', __( 'The bio is too long. Use 2,000 characters or fewer.', 'wb-listora' ), array( 'status' => 400 ) );
			}
		}

		if ( $request->has_param( 'website' ) ) {
			$website = trim( (string) $request->get_param( 'website' ) );
			// Empty clears the URL. Non-empty must round-trip through
			// esc_url_raw — wp_update_user already validates the scheme.
			$data['user_url'] = '' === $website ? '' : esc_url_raw( $website );
		}

		/*
		 * Email changes are staged, never written here.
		 *
		 * Moving the address on an account is how an account is taken: change
		 * the email, then use "forgot password" to take the password too. This
		 * used to write user_email straight through, so a stolen cookie or a
		 * leaked application password was enough — neither of which requires
		 * knowing the member's password.
		 *
		 * Two gates, stopping different things. The current password must be
		 * supplied, which a cookie and an application password do not carry.
		 * Then the NEW address must confirm, so a change aimed at an inbox the
		 * member cannot read expires unused, and a typo is recoverable instead
		 * of a lockout.
		 */
		$email_change_pending = false;

		if ( $request->has_param( 'email' ) ) {
			$email   = sanitize_email( (string) $request->get_param( 'email' ) );
			$current = (string) $user->user_email;

			if ( '' !== $email && ! is_email( $email ) ) {
				return new \WP_Error(
					'listora_invalid_email',
					__( 'Please enter a valid email address.', 'wb-listora' ),
					array( 'status' => 400 )
				);
			}

			// Unchanged, or cleared, is not a change — say nothing and move on.
			if ( '' !== $email && strtolower( $email ) !== strtolower( $current ) ) {
				$password = (string) $request->get_param( 'current_password' );

				if ( '' === $password ) {
					return new \WP_Error(
						'listora_password_required',
						__( 'Enter your current password to change your email address.', 'wb-listora' ),
						array( 'status' => 403 )
					);
				}
				if ( ! wp_check_password( $password, $user->user_pass, $user_id ) ) {
					return new \WP_Error(
						'listora_password_incorrect',
						__( 'That password is not correct.', 'wb-listora' ),
						array( 'status' => 403 )
					);
				}

				$staged = \WBListora\Auth\Email_Change::request( $user_id, $email );
				if ( is_wp_error( $staged ) ) {
					return $staged;
				}

				$email_change_pending = true;
			}
		}

		$result = wp_update_user( $data );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Phone — private contact field, user-meta only.
		if ( $request->has_param( 'phone' ) ) {
			$phone = sanitize_text_field( (string) $request->get_param( 'phone' ) );
			if ( '' === $phone ) {
				delete_user_meta( $user_id, '_listora_phone' );
			} else {
				update_user_meta( $user_id, '_listora_phone', $phone );
			}
		}

		// Social links — re-uses Field::sanitize_social_links so the
		// per-platform allowlist and URL validation match what listings
		// already store. Strips any platform not in the canonical list.
		if ( $request->has_param( 'social_links' ) ) {
			$raw = $request->get_param( 'social_links' );
			// Field's constructor takes a props array; the social-links
			// sanitizer doesn't read any field props (it only walks the
			// static platform allowlist) so an empty-array instance is
			// sufficient.
			$sanitizer = new \WBListora\Core\Field( array() );
			$cleaned   = $sanitizer->sanitize_social_links( $raw );
			if ( empty( $cleaned ) ) {
				delete_user_meta( $user_id, '_listora_social_links' );
			} else {
				update_user_meta( $user_id, '_listora_social_links', $cleaned );
			}
		}

		// Update notification preferences — stored as individual meta keys. Only the choices that
		// were sent: a caller that changes one must not switch the others off.
		$prefs = $request->get_param( 'notification_prefs' );
		if ( is_array( $prefs ) ) {
			foreach ( array_intersect_key( $prefs, self::member_notification_events() ) as $event => $wants ) {
				update_user_meta( $user_id, '_listora_notify_' . $event, $wants ? '1' : '0' );
			}
		}

		// Tell the client when the address has NOT moved yet, so it can say so
		// rather than showing the new address as if it were live — the member
		// would otherwise think they were done and never open the confirmation.
		$response = array( 'updated' => true );

		if ( $email_change_pending ) {
			$response['email_change_pending'] = true;
			$response['message']              = __( 'Check your new email address for a confirmation link. Your address will not change until you open it.', 'wb-listora' );
		}

		return new WP_REST_Response( $response, 200 );
	}

	/**
	 * Every event a member is told about, as one SQL source with one row per event, dates in UTC.
	 *
	 * The list and the unread count both read it, so they cannot disagree. A published listing
	 * counts from its publish date: an edit is not a new approval. A review counts from the moment
	 * it became visible (`updated_at`, set on approval), not from when it was written. Reviews and
	 * replies by a member blocked either way are left out, as in the reviews list.
	 *
	 * @param int $user_id Member.
	 * @return string Prepared SQL: type, object_id, listing_id, rating, event_at.
	 */
	private function notification_events_sql( int $user_id ): string {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$hidden = implode( ',', array_map( 'intval', wb_listora_hidden_review_authors( $user_id ) ) );
		$hidden = '' !== $hidden ? $hidden : '0';

		return (string) $wpdb->prepare(
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are the site table prefix, $hidden is a list of integers
			"SELECT 'review_received' AS type, r.id AS object_id, r.listing_id, r.overall_rating AS rating, r.updated_at AS event_at
				FROM {$prefix}reviews r JOIN {$wpdb->posts} p ON p.ID = r.listing_id
				WHERE p.post_author = %d AND r.user_id <> %d AND r.status = 'approved' AND ( r.user_id = 0 OR r.user_id NOT IN ( {$hidden} ) )
			UNION ALL
			SELECT 'review_reply', r.id, r.listing_id, 0, r.owner_reply_at
				FROM {$prefix}reviews r JOIN {$wpdb->posts} p ON p.ID = r.listing_id
				WHERE r.user_id = %d AND p.post_author <> %d AND p.post_author NOT IN ( {$hidden} ) AND r.status = 'approved' AND r.owner_reply_at IS NOT NULL AND r.owner_reply <> ''
			UNION ALL
			SELECT CASE c.status WHEN 'approved' THEN 'claim_approved' WHEN 'rejected' THEN 'claim_rejected' ELSE 'claim_submitted' END,
				c.id, c.listing_id, 0, CASE c.status WHEN 'pending' THEN c.created_at ELSE c.updated_at END
				FROM {$prefix}claims c
				WHERE c.user_id = %d AND c.status IN ( 'approved', 'rejected', 'pending' )
			UNION ALL
			SELECT CASE p.post_status WHEN 'publish' THEN 'listing_approved' WHEN 'listora_rejected' THEN 'listing_rejected' ELSE 'listing_expired' END,
				p.ID, p.ID, 0, CASE p.post_status WHEN 'publish' THEN p.post_date_gmt ELSE p.post_modified_gmt END
				FROM {$wpdb->posts} p
				WHERE p.post_author = %d AND p.post_type = 'listora_listing' AND p.post_status IN ( 'publish', 'listora_rejected', 'listora_expired' )",
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$user_id,
			$user_id,
			$user_id,
			$user_id,
			$user_id,
			$user_id
		);
	}

	/**
	 * The sentence for one notification.
	 *
	 * @param string $type   Event type.
	 * @param string $title  Listing title, '' when the listing is gone.
	 * @param int    $rating Stars, for a review.
	 * @return string
	 */
	private function notification_message( string $type, string $title, int $rating ): string {
		if ( 'review_received' === $type ) {
			return sprintf(
				/* translators: 1: star rating, 2: listing title */
				__( 'New %1$d-star review on %2$s', 'wb-listora' ),
				$rating,
				'' !== $title ? $title : __( 'your listing', 'wb-listora' )
			);
		}

		$title = '' !== $title ? $title : __( 'a listing', 'wb-listora' );
		switch ( $type ) {
			case 'review_reply':
				/* translators: %s: listing title */
				return sprintf( __( 'The owner replied to your review of "%s"', 'wb-listora' ), $title );
			case 'claim_approved':
				/* translators: %s: listing title */
				return sprintf( __( 'Your claim for "%s" was approved', 'wb-listora' ), $title );
			case 'claim_rejected':
				/* translators: %s: listing title */
				return sprintf( __( 'Your claim for "%s" was rejected', 'wb-listora' ), $title );
			case 'claim_submitted':
				/* translators: %s: listing title */
				return sprintf( __( 'Your claim for "%s" is pending review', 'wb-listora' ), $title );
			case 'listing_approved':
				/* translators: %s: listing title */
				return sprintf( __( 'Your listing "%s" was approved', 'wb-listora' ), $title );
			case 'listing_rejected':
				/* translators: %s: listing title */
				return sprintf( __( 'Your listing "%s" was rejected', 'wb-listora' ), $title );
			default:
				/* translators: %s: listing title */
				return sprintf( __( 'Your listing "%s" has expired', 'wb-listora' ), $title );
		}
	}

	/**
	 * Get notification feed for current user: reviews, owner replies, claims and listing decisions.
	 *
	 * @since 2.2.0 Takes `page`, and answers with `total`, `pages` and `has_more`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_notifications( $request ) {
		global $wpdb;
		$user_id = get_current_user_id();
		$events  = $this->notification_events_sql( $user_id );
		$read_at = (string) get_user_meta( $user_id, '_listora_notifications_read_at', true );
		$read_at = '' !== $read_at ? $read_at : '1970-01-01 00:00:00';

		$per_page = (int) $request->get_param( 'per_page' );
		$offset   = ( (int) $request->get_param( 'page' ) - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin tables, no WP API; $events is prepared above
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM ( {$events} ) e ORDER BY event_at DESC, object_id DESC, type LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
		$counts = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM( event_at > %s ) AS unread FROM ( {$events} ) e", $read_at ), ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		_prime_post_caches( array_map( 'intval', array_column( $rows, 'listing_id' ) ), false, true );

		$notifications = array();
		foreach ( $rows as $row ) {
			$listing = get_post( (int) $row['listing_id'] );
			// Another member's listing that is no longer public keeps its present title to itself.
			$title = $listing && ( (int) $listing->post_author === $user_id || is_post_publicly_viewable( $listing ) ) ? $listing->post_title : '';
			$item  = array(
				// Stable per event: the same row keeps its id between requests.
				'id'         => $row['type'] . '-' . $row['object_id'],
				'type'       => $row['type'],
				'message'    => $this->notification_message( $row['type'], wb_listora_decode_text( $title ), (int) $row['rating'] ),
				'listing_id' => (int) $row['listing_id'],
				'date'       => $row['event_at'],
				'read'       => $row['event_at'] <= $read_at,
			);
			if ( in_array( $row['type'], array( 'review_received', 'review_reply' ), true ) ) {
				$item['review_id'] = (int) $row['object_id'];
			}
			if ( 'listing_rejected' === $row['type'] && $listing ) {
				$item['rejection_reason'] = \WBListora\Workflow\Status_Manager::rejection_reason( $listing );
			}
			$notifications[] = $item;
		}

		$total = (int) ( $counts['total'] ?? 0 );

		return new WP_REST_Response(
			array(
				'notifications' => $notifications,
				'unread_count'  => (int) ( $counts['unread'] ?? 0 ),
				'total'         => $total,
				'pages'         => (int) ceil( $total / $per_page ),
				'has_more'      => ( $offset + count( $rows ) ) < $total,
			),
			200
		);
	}

	/**
	 * Mark all notifications as read by updating the last-read timestamp.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function mark_notifications_read( $request ) {
		$user_id = get_current_user_id();

		update_user_meta( $user_id, '_listora_notifications_read_at', current_time( 'mysql', true ) );

		return new WP_REST_Response(
			array(
				'success' => true,
				'message' => __( 'Notifications marked as read.', 'wb-listora' ),
			),
			200
		);
	}

	/**
	 * Get the submission page URL for editing a listing.
	 *
	 * @param int $post_id Post ID to edit.
	 * @return string
	 */
	private function get_submission_page_url( $post_id ) {
		return add_query_arg( 'edit', $post_id, wb_listora_get_submit_url() );
	}

	/**
	 * Check that the user is logged in, returning WP_Error if not.
	 *
	 * @return bool|\WP_Error
	 */
	public function logged_in_permissions() {
		// One canonical gate (includes/class-template-helpers.php): a 401 means log in, not a permission problem.
		return wb_listora_require_logged_in();
	}
}
