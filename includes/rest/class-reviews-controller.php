<?php
/**
 * REST Reviews Controller.
 *
 * @package WBListora\REST
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

/**
 * Handles review CRUD, helpful votes, owner replies, and reporting.
 */
class Reviews_Controller extends WP_REST_Controller {

	protected $namespace = WB_LISTORA_REST_NAMESPACE;
	protected $rest_base = 'reviews';

	/**
	 * Register routes.
	 */
	public function register_routes() {
		// GET /listings/{id}/reviews
		register_rest_route(
			$this->namespace,
			'/listings/(?P<listing_id>[\d]+)/reviews',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_listing_reviews' ),
					'permission_callback' => array( $this, 'read_reviews_permissions' ),
					'args'                => array(
						'listing_id' => array(
							'type'     => 'integer',
							'required' => true,
						),
						'page'       => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page'   => array(
							'type'    => 'integer',
							'default' => 10,
							'minimum' => 1,
							'maximum' => 50,
						),
						'sort'       => array(
							'type'    => 'string',
							'default' => 'newest',
							'enum'    => array( 'newest', 'oldest', 'highest', 'lowest', 'helpful' ),
						),
						// OPTIONAL cursor pagination — pass the last-seen review
						// ID. Switches the listing's review query from O(N)
						// OFFSET to O(1) keyset pagination. Only available when
						// `sort` is omitted or `newest` (the default), since
						// other sorts use a non-monotonic key. See
						// scale-and-cache.md §2.2.
						'cursor'     => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'Cursor pagination - last-seen review ID (only valid with sort=newest).', 'wb-listora' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_review' ),
					'permission_callback' => array( $this, 'create_review_permissions' ),
					'args'                => array(
						'listing_id'       => array(
							'type'     => 'integer',
							'required' => true,
						),
						'overall_rating'   => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
							'maximum'  => 5,
						),
						'created_at'       => array(
							'description' => 'When the review was written (UTC, Y-m-d H:i:s). Honoured only for users who can moderate reviews, for importers and demo content; never in the future.',
							'type'        => 'string',
						),
						'title'            => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'wb_listora_clean_line',
						),
						'content'          => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'wb_listora_clean_text',
						),
						'criteria_ratings' => array(
							'type'        => 'object',
							'required'    => false,
							'description' => __( 'Per-criterion star ratings keyed by criterion slug (values 1-5).', 'wb-listora' ),
						),
					),
				),
			)
		);

		// PUT/DELETE /reviews/{id}
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_review' ),
					'permission_callback' => array( $this, 'update_review_permissions' ),
					'args'                => array(
						'id'             => array(
							'type'     => 'integer',
							'required' => true,
						),
						'overall_rating' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 5,
						),
						'title'          => array(
							'type'              => 'string',
							'sanitize_callback' => 'wb_listora_clean_line',
						),
						'content'        => array(
							'type'              => 'string',
							'sanitize_callback' => 'wb_listora_clean_text',
						),
						// Moderator-only status change. Anything outside this enum
						// is rejected by the REST framework with 400. Authors can
						// continue to PATCH content/rating; only callers with the
						// `moderate_listora_reviews` cap may set `status`.
						'status'         => array(
							'type'              => 'string',
							'enum'              => array( 'pending', 'approved', 'rejected' ),
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_review' ),
					'permission_callback' => array( $this, 'delete_review_permissions' ),
				),
			)
		);

		// POST /reviews/{id}/helpful
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/helpful',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'vote_helpful' ),
					'permission_callback' => array( $this, 'review_interaction_permissions' ),
				),
			)
		);

		// POST /reviews/{id}/reply
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/reply',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'owner_reply' ),
					'permission_callback' => array( $this, 'owner_reply_permissions' ),
					'args'                => array(
						'content' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'wb_listora_clean_text',
						),
					),
				),
			)
		);

		// POST /reviews/{id}/report
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/report',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'report_review' ),
					'permission_callback' => array( $this, 'review_interaction_permissions' ),
					'args'                => array(
						'reason'  => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => array_keys( $this->report_reasons() ),
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_key',
						),
						'details' => array(
							'type'              => 'string',
							'default'           => '',
							'maxLength'         => 1000,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'wb_listora_clean_text',
						),
					),
				),
			)
		);
	}

	/**
	 * Get reviews for a listing.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_listing_reviews( $request ) {
		$listing_id = (int) $request->get_param( 'listing_id' );

		// 404 for a nonexistent listing so callers can distinguish "no such
		// listing" from "listing with zero reviews" (mirrors get_listing_services).
		$listing_post = get_post( $listing_id );
		if ( ! $listing_post || 'listora_listing' !== $listing_post->post_type || ! wb_listora_listing_is_interactable( $listing_post ) ) {
			return new WP_Error(
				'listora_invalid_listing',
				__( 'Listing not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		global $wpdb;
		$prefix           = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$page             = $request->get_param( 'page' );
		$per_page         = $request->get_param( 'per_page' );
		$sort             = $request->get_param( 'sort' );
		$has_cursor_param = null !== $request->get_param( 'cursor' ) && '' !== $request->get_param( 'cursor' );
		$cursor           = $has_cursor_param ? max( 0, (int) $request->get_param( 'cursor' ) ) : null;

		$sort_map = array(
			'oldest'  => 'r.created_at ASC',
			'highest' => 'r.overall_rating DESC, r.created_at DESC',
			'lowest'  => 'r.overall_rating ASC, r.created_at DESC',
			'helpful' => 'r.helpful_count DESC, r.created_at DESC',
		);
		$order_by = isset( $sort_map[ $sort ] ) ? $sort_map[ $sort ] : 'r.created_at DESC';

		// Cursor pagination is only valid when the order is monotonically
		// decreasing by ID (i.e. default `newest`). Other sort modes have a
		// non-monotonic key so the cursor would skip rows. Silently fall
		// back to OFFSET in those cases — clients can keep sending cursor
		// without breakage.
		$cursor_active = ( null !== $cursor ) && ( 'newest' === $sort || empty( $sort ) );
		$offset        = ( $page - 1 ) * $per_page;

		/*
		 * Member blocking (App Store Guideline 1.2).
		 *
		 * This is the path the MOBILE APP reads, so it is the one that has to
		 * hold — the server-rendered blocks go through Listing_Data::get_reviews()
		 * and are filtered there. Two read paths for the same table means two
		 * places to filter; browser verification is what caught the second.
		 *
		 * Applied to the COUNT as well as the rows: a total that includes hidden
		 * reviews makes the client page into empty results and show a count it
		 * can never reach.
		 */
		$hidden     = function_exists( 'wb_listora_hidden_review_authors' )
			? wb_listora_hidden_review_authors()
			: array();
		$block_sql  = '';
		$block_args = array();

		if ( $hidden ) {
			$block_sql  = ' AND r.user_id NOT IN ( ' . implode( ', ', array_fill( 0, count( $hidden ), '%d' ) ) . ' )';
			$block_args = $hidden;
		}

		// Get total count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only the site table prefix and fixed SQL fragments are interpolated, values bound by prepare()
				"SELECT COUNT(*) FROM {$prefix}reviews r WHERE r.listing_id = %d AND r.status = 'approved'{$block_sql}",
				array_merge( array( $listing_id ), $block_args )
			)
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $prefix is safe table prefix, $order_by is from whitelist $sort_map.
		if ( $cursor_active ) {
			$cursor_id = $cursor > 0 ? (int) $cursor : PHP_INT_MAX;
			$rows      = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.* FROM {$prefix}reviews r
				WHERE r.listing_id = %d AND r.status = 'approved' AND r.id < %d{$block_sql}
				ORDER BY r.id DESC LIMIT %d",
					array_merge( array( $listing_id, $cursor_id ), $block_args, array( $per_page ) )
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.* FROM {$prefix}reviews r
				WHERE r.listing_id = %d AND r.status = 'approved'{$block_sql}
				ORDER BY {$order_by}, r.id DESC LIMIT %d OFFSET %d",
					array_merge( array( $listing_id ), $block_args, array( $per_page, $offset ) )
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// The same public figures the listing page, cards and schema show.
		$summary = \WBListora\Core\Listing_Data::get_review_distribution( $listing_id );

		// One read for every author on the page: name, picture and profile link then find them in the cache.
		wb_listora_prime_members( array_column( $rows, 'user_id' ) );

		// Format reviews. `false` (not `null`) is passed for a row whose author
		// isn't in the batch map — `null` means "not provided, go resolve it
		// yourself" to format_review_row(), and using it here for "batch
		// checked, no match" would trigger a per-row get_userdata() call for
		// every former-member review, reintroducing the N+1 this batch fetch
		// exists to avoid.
		$photos  = \WBListora\Core\Reviews_Model::photos( $rows );
		$voted   = \WBListora\Core\Listing_Data::voted_review_ids( array_column( $rows, 'id' ) );
		$reviews = array_map(
			function ( $row ) use ( $request, $photos, $voted ) {
				$user = wp_cache_get( (int) $row['user_id'], 'users' ) ? get_userdata( (int) $row['user_id'] ) : false;
				return array(
					'photos'     => $photos[ (int) $row['id'] ] ?? array(),
					// The viewer marked it helpful. List only: a webhook has no viewer.
					'user_voted' => isset( $voted[ (int) $row['id'] ] ),
				) + self::format_review_row( $row, $request, $user );
			},
			$rows
		);

		// In cursor mode `has_more` is "did we return a full page". In
		// offset mode it's the standard ($offset + count) < $total formula.
		if ( $cursor_active ) {
			$has_more    = count( $rows ) >= $per_page;
			$next_cursor = ! empty( $rows ) ? (int) end( $rows )['id'] : null;
		} else {
			$has_more    = ( $offset + count( $rows ) ) < $total;
			$next_cursor = ( ! empty( $rows ) && $has_more ) ? (int) end( $rows )['id'] : null;
		}

		$response = new WP_REST_Response(
			array(
				'reviews'       => $reviews,
				'summary'       => array(
					'average'      => $summary['avg'],
					'total'        => $summary['total'],
					'distribution' => $summary['dist'],
				),
				'total'         => $total,
				// Reviews the figures count but this viewer does not get, because of a block between them and the author.
				'hidden_total'  => $hidden ? max( 0, (int) $summary['total'] - $total ) : 0,
				'pages'         => (int) ceil( $total / $per_page ),
				'has_more'      => $has_more,
				// Cursor surfaced on every response so clients can switch
				// modes without a separate first-page call.
				'cursor'        => $cursor_active ? $cursor : null,
				'next_cursor'   => $next_cursor,
				// The viewer's own review in any status: with one, the site refuses another.
				'viewer_review' => \WBListora\Core\Listing_Data::get_user_review( $listing_id, get_current_user_id() ),
			),
			200
		);

		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * Format a single `reviews` table row into the REST review shape.
	 *
	 * Shared by {@see self::get_listing_reviews()} and Automation\Payload::review().
	 * `user_id` is always the stored column; only avatar and profile URL fall back.
	 *
	 * @param array<string, mixed>  $row     Raw `reviews` table row (ARRAY_A).
	 * @param WP_REST_Request|null  $request Originating request, when available.
	 * @param \WP_User|false|null   $user    Pre-fetched author (avoids N+1): a
	 *                                       `WP_User`, `false` (known missing,
	 *                                       do not re-query), or `null`
	 *                                       (resolve internally).
	 * @return array<string, mixed>
	 */
	public static function format_review_row( array $row, $request = null, $user = null ) {
		$row_user_id = (int) ( $row['user_id'] ?? 0 );

		if ( null === $user ) {
			$user = $row_user_id > 0 ? get_userdata( $row_user_id ) : false;
		}

		$resolved_user_id = $user ? (int) $user->ID : 0;
		$user_profile_url = $resolved_user_id ? (string) apply_filters( 'wb_listora_member_profile_url', '', $resolved_user_id, 'review_user' ) : '';
		$review_data      = array(
			'id'               => (int) $row['id'],
			'listing_id'       => (int) $row['listing_id'],
			'user_id'          => $row_user_id,
			// False for a deleted or erased account: it cannot be blocked. An empty picture does not say so.
			'author_exists'    => (bool) $user,
			'user_name'        => wb_listora_decode_text( wb_listora_review_author_name( $row_user_id ) ),
			'user_avatar'      => $user ? get_avatar_url( $row_user_id, array( 'size' => 48 ) ) : '',
			'user_profile_url' => $user_profile_url,
			'overall_rating'   => (int) $row['overall_rating'],
			'title'            => wb_listora_decode_text( $row['title'] ),
			'content'          => wb_listora_decode_text( $row['content'] ),
			'helpful_count'    => (int) $row['helpful_count'],
			'owner_reply'      => $row['owner_reply'] ? wb_listora_decode_text( $row['owner_reply'] ) : null,
			'owner_reply_at'   => $row['owner_reply_at'] ?: null,
			'created_at'       => $row['created_at'],
		);

		/**
		 * Filters a single review in the REST response list.
		 *
		 * `$request` is `null` when the automation payload builder fires this
		 * ({@see \WBListora\Automation\Payload::review()}): check
		 * `$request instanceof WP_REST_Request` before using it.
		 *
		 * @param array                $review_data Review data.
		 * @param int                  $review_id   Review ID.
		 * @param WP_REST_Request|null $request     REST request, or null when
		 *                                          fired outside a REST request.
		 * @param array                $row         The stored review, so a listener need not read it
		 *                                          again. Missing after a create or an update.
		 */
		return apply_filters( 'wb_listora_rest_prepare_review', $review_data, (int) $row['id'], $request, $row );
	}

	/**
	 * Create a review.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_review( $request ) {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;

		// Rate limit before captcha so abusive callers can't burn captcha quota.
		$rate_check = \WBListora\Rate_Limiter::check( 'review_create' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		// CAPTCHA verification.
		$captcha_token    = sanitize_text_field( $request->get_param( 'listora_captcha_token' ) ?? '' );
		$captcha_provider = sanitize_text_field( $request->get_param( 'listora_captcha_provider' ) ?? '' );

		$captcha_result = \WBListora\Captcha::verify( $captcha_token, $captcha_provider );
		if ( is_wp_error( $captcha_result ) ) {
			return $captcha_result;
		}

		$spam = \WBListora\Anti_Spam::check_member_text( 'review', (string) $request->get_param( 'title' ), (string) $request->get_param( 'content' ) );
		if ( is_wp_error( $spam ) ) {
			return $spam;
		}

		$listing_id = $request->get_param( 'listing_id' );
		$user_id    = get_current_user_id();

		// Check listing exists and is visible to this member — an unpublished
		// listing that isn't theirs is treated as not found.
		$post = get_post( $listing_id );
		if ( ! $post || 'listora_listing' !== $post->post_type || ! wb_listora_listing_is_interactable( $post, $user_id ) ) {
			return new WP_Error( 'listora_invalid_listing', __( 'Listing not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}

		// Can't review own listing.
		if ( (int) $post->post_author === $user_id ) {
			return new WP_Error( 'listora_own_listing', __( 'You cannot review your own listing.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		// Review sub-settings (Settings > Reviews). auto_approve defaults OFF, so a
		// fresh install holds reviews for moderation.
		$review_settings = wb_listora_get_setting( 'reviews', array() );
		if ( ! is_array( $review_settings ) ) {
			$review_settings = array();
		}
		$auto_approve = ! empty( $review_settings['auto_approve'] );

		// One review per member per listing: the table has a unique key on both, so
		// check first and answer with a clear message instead of a failed insert.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT id FROM {$prefix}reviews WHERE listing_id = %d AND user_id = %d",
				$listing_id,
				$user_id
			)
		);

		if ( $existing ) {
			return new WP_Error( 'listora_already_reviewed', __( 'You have already reviewed this listing.', 'wb-listora' ), array( 'status' => 409 ) );
		}

		$content = (string) $request->get_param( 'content' );
		$valid   = $this->validate_review_title( (string) $request->get_param( 'title' ) );
		$valid   = is_wp_error( $valid ) ? $valid : $this->validate_review_content( $content );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		/**
		 * Filters whether to allow creating a review. Return WP_Error to abort.
		 *
		 * @param bool|WP_Error   $check      True to proceed, WP_Error to abort.
		 * @param int             $listing_id Listing ID.
		 * @param WP_REST_Request $request    REST request.
		 */
		$check = apply_filters( 'wb_listora_before_create_review', true, $listing_id, $request );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		// Auto-approve or pending. Reads the dedicated reviews.auto_approve
		// sub-setting — NOT the listing-submission `moderation` radio, which is
		// a separate concern (that key gated listing publication, not reviews).
		$status = $auto_approve ? 'approved' : 'pending';

		// Per-criterion stars, kept to the criteria this listing's type has and
		// to 1-5. Free renders the pickers, so Free stores them: only Pro's
		// multi-criteria feature did, and without it every rating was dropped.
		$criteria_ratings = array();
		$criteria_terms   = get_the_terms( $listing_id, 'listora_listing_type' );
		$criteria_type    = ( $criteria_terms && ! is_wp_error( $criteria_terms ) ) ? $criteria_terms[0]->slug : '';
		$criteria_input   = $request->get_param( 'criteria_ratings' );
		if ( is_array( $criteria_input ) ) {
			foreach ( wb_listora_get_review_criteria( $criteria_type ) as $criterion ) {
				$criterion_key = sanitize_key( $criterion['key'] ?? '' );
				$criterion_val = absint( $criteria_input[ $criterion_key ] ?? 0 );
				if ( $criterion_key && $criterion_val >= 1 && $criterion_val <= 5 ) {
					$criteria_ratings[ $criterion_key ] = $criterion_val;
				}
			}
		}

		// A moderator (importer, demo content) may date a review. Anyone else, and any date that does not
		// parse or lies in the future, gets the current time.
		$created_at = current_time( 'mysql', true );
		$requested  = (string) $request->get_param( 'created_at' );
		if ( '' !== $requested && wb_listora_user_can_moderate_listings( $user_id ) ) {
			$when = date_create_immutable( $requested, new \DateTimeZone( 'UTC' ) );
			if ( $when && $when->getTimestamp() <= time() ) {
				$created_at = $when->format( 'Y-m-d H:i:s' );
			}
		}

		/**
		 * Filters the row inserted for a new review.
		 *
		 * @since 2.1.1
		 *
		 * @param array           $row     Column => value.
		 * @param WP_REST_Request $request The create request.
		 */
		$row = apply_filters(
			'wb_listora_review_insert_data',
			array(
				'listing_id'       => $listing_id,
				'user_id'          => $user_id,
				'overall_rating'   => (int) $request->get_param( 'overall_rating' ),
				'criteria_ratings' => $criteria_ratings ? wp_json_encode( $criteria_ratings ) : null,
				'title'            => $request->get_param( 'title' ),
				'content'          => $content,
				'status'           => $status,
				'ip_address'       => wb_listora_client_ip(),
				'created_at'       => $created_at,
				'updated_at'       => $created_at,
			),
			$request
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom plugin table, no WP API
		$result = $wpdb->insert(
			"{$prefix}reviews", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
			$row
		);
		if ( false === $result ) {
			return new WP_Error( 'listora_review_failed', __( 'Failed to submit review.', 'wb-listora' ), array( 'status' => 500 ) );
		}

		$review_id = $wpdb->insert_id;

		// Invalidate dashboard caches.
		\WBListora\Core\Cache::bump_dashboard();

		// Update search index rating.
		$this->update_listing_rating( $listing_id );

		// $criteria_ratings (validated above) and review_photos go to listeners.

		$review_photos_raw = $request->get_param( 'review_photos' );
		$review_photos     = array();
		if ( is_array( $review_photos_raw ) ) {
			$review_photos = array_map( 'absint', $review_photos_raw );
		} elseif ( is_string( $review_photos_raw ) && '' !== $review_photos_raw ) {
			$review_photos = array_map( 'absint', explode( ',', $review_photos_raw ) );
		}
		$review_photos = array_values( array_filter( $review_photos ) );

		/**
		 * Fires after a review is submitted.
		 *
		 * Pro extensions receive criteria_ratings as the 4th parameter -- an associative
		 * array of criterion slug => integer rating (1-5) collected from the REST body.
		 * The 5th parameter carries photo attachment IDs so REST clients (native
		 * apps) can attach media without going through $_POST.
		 *
		 * @param int             $review_id        Review ID.
		 * @param int             $listing_id       Listing ID.
		 * @param int             $user_id          User ID.
		 * @param array           $criteria_ratings Per-criterion ratings, may be empty.
		 * @param int[]           $review_photos    Attachment IDs to attach to the review.
		 * @param WP_REST_Request $request          The originating REST request.
		 */
		do_action( 'wb_listora_review_submitted', $review_id, $listing_id, $user_id, $criteria_ratings, $review_photos, $request );

		/**
		 * Fires after a review is created.
		 *
		 * @param int             $review_id  Review ID.
		 * @param int             $listing_id Listing ID.
		 * @param WP_REST_Request $request    REST request.
		 */
		do_action( 'wb_listora_after_create_review', $review_id, $listing_id, $request );

		$response_data = array(
			'id'      => $review_id,
			'status'  => $status,
			'message' => 'approved' === $status
				? __( 'Review published!', 'wb-listora' )
				: __( 'Review submitted and pending approval.', 'wb-listora' ),
		);

		/**
		 * Filters the review creation REST response data.
		 *
		 * @param array           $response_data Response data.
		 * @param int             $review_id     Review ID.
		 * @param WP_REST_Request $request       REST request.
		 */
		$response_data = apply_filters( 'wb_listora_rest_prepare_review', $response_data, $review_id, $request );

		return new WP_REST_Response( $response_data, 201 );
	}

	/**
	 * Update a review.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_review( $request ) {
		global $wpdb;
		$prefix    = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$review_id = $request->get_param( 'id' );

		/**
		 * Filters whether to allow updating a review. Return WP_Error to abort.
		 *
		 * @param bool|WP_Error   $check     True to proceed, WP_Error to abort.
		 * @param int             $review_id Review ID.
		 * @param WP_REST_Request $request   REST request.
		 */
		$check = apply_filters( 'wb_listora_before_update_review', true, $review_id, $request );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$stored = (array) $wpdb->get_row(
			$wpdb->prepare(
				"SELECT overall_rating, title, content, status FROM {$prefix}reviews WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$review_id
			),
			ARRAY_A
		);

		// Apps send every field on save, so only a value that differs from the stored one is an edit.
		$changed = array();
		foreach ( array( 'overall_rating', 'title', 'content' ) as $field ) {
			$changed[ $field ] = $request->has_param( $field ) && (string) $request->get_param( $field ) !== (string) ( $stored[ $field ] ?? '' );
		}

		// An edit is new text: the same spam check as a new review.
		if ( $changed['title'] || $changed['content'] ) {
			$spam = \WBListora\Anti_Spam::check_member_text( 'review', (string) $request->get_param( 'title' ), (string) $request->get_param( 'content' ) );
			if ( is_wp_error( $spam ) ) {
				return $spam;
			}
		}

		$data = array();

		if ( $changed['overall_rating'] ) {
			$data['overall_rating'] = (int) $request->get_param( 'overall_rating' );
		}
		if ( $changed['title'] ) {
			$data['title'] = (string) $request->get_param( 'title' );
			$valid         = $this->validate_review_title( $data['title'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		if ( $changed['content'] ) {
			$data['content'] = (string) $request->get_param( 'content' );
			$valid           = $this->validate_review_content( $data['content'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}

		// Moderator-only status transitions (P-10). The route accepts the field
		// from any caller, but only `moderate_listora_reviews` may actually
		// change it — keeps the cap check close to the side-effect rather than
		// in the broader permission_callback (which legitimately lets review
		// authors patch their own content/rating).
		$status_changed = false;
		if ( $request->has_param( 'status' ) ) {
			if ( ! current_user_can( 'moderate_listora_reviews' ) ) {
				return new WP_Error(
					'listora_forbidden_status',
					__( 'You do not have permission to change review status.', 'wb-listora' ),
					array( 'status' => 403 )
				);
			}
			$status = sanitize_key( $request->get_param( 'status' ) );
			if ( $status !== ( $stored['status'] ?? '' ) ) {
				$data['status'] = $status;
				$status_changed = true;
			}
		} elseif ( in_array( true, $changed, true ) && ! current_user_can( 'moderate_listora_reviews' ) ) {
			/*
			 * A non-moderator's content/rating edit sends an approved review
			 * back to pending, unless the site's Reviews settings auto-approve
			 * or an owner opts out via this filter.
			 */
			$review_settings       = wb_listora_get_setting( 'reviews', array() );
			$auto_approve          = is_array( $review_settings ) && ! empty( $review_settings['auto_approve'] );
			$requires_remoderation = (bool) apply_filters( 'wb_listora_review_edit_requires_moderation', ! $auto_approve, $review_id, $request );

			if ( $requires_remoderation && 'approved' === ( $stored['status'] ?? '' ) ) {
				$data['status'] = 'pending';
				$status_changed = true;
			}
		}

		// updated_at is the date of the owner's notice, so a save without a change must leave it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		if ( $data && false === $wpdb->update( "{$prefix}reviews", $data + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $review_id ) ) ) {
			return new WP_Error( 'listora_review_failed', __( 'Your changes could not be saved. Please try again.', 'wb-listora' ), array( 'status' => 500 ) );
		}

		// Update rating in search index.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT listing_id FROM {$prefix}reviews WHERE id = %d",
				$review_id
			)
		);

		if ( $review ) {
			$this->update_listing_rating( $review->listing_id );
		}

		// Status-specific extension hook (P-10). Fires only when a moderator
		// transitioned the review's status, so Pro/extensions can email the
		// review author or audit the action without needing to diff every
		// `wb_listora_after_update_review` payload.
		if ( $status_changed ) {
			/**
			 * Fires after a moderator transitions a review's status.
			 *
			 * @param int    $review_id Review ID.
			 * @param string $status    New status (`pending`, `approved`, `rejected`).
			 * @param int    $listing_id Listing ID this review belongs to (0 if unresolved).
			 */
			do_action(
				'wb_listora_review_status_changed',
				(int) $review_id,
				(string) ( $data['status'] ?? '' ),
				(int) ( $review->listing_id ?? 0 )
			);
		}

		/**
		 * Fires after a review is updated.
		 *
		 * @param int             $review_id Review ID.
		 * @param WP_REST_Request $request   REST request.
		 */
		do_action( 'wb_listora_after_update_review', $review_id, $request );

		$response_data = array( 'updated' => true );
		if ( isset( $data['status'] ) && 'pending' === $data['status'] && ! $request->has_param( 'status' ) ) {
			$response_data['status']  = 'pending';
			$response_data['message'] = __( 'Your changes were saved. This review is awaiting approval again before it shows publicly.', 'wb-listora' );
		}

		/**
		 * Filters the review update REST response data.
		 *
		 * @param array           $response_data Response data.
		 * @param int             $review_id     Review ID.
		 * @param WP_REST_Request $request       REST request.
		 */
		$response_data = apply_filters( 'wb_listora_rest_prepare_review', $response_data, $review_id, $request );

		return new WP_REST_Response( $response_data, 200 );
	}

	/**
	 * Delete a review.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_review( $request ) {
		global $wpdb;
		$prefix    = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$review_id = $request->get_param( 'id' );

		/**
		 * Filters whether to allow deleting a review. Return WP_Error to abort.
		 *
		 * @param bool|WP_Error   $check     True to proceed, WP_Error to abort.
		 * @param int             $review_id Review ID.
		 * @param WP_REST_Request $request   REST request.
		 */
		$check = apply_filters( 'wb_listora_before_delete_review', true, $review_id, $request );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT listing_id, user_id, photos FROM {$prefix}reviews WHERE id = %d",
				$review_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$deleted = $wpdb->delete( "{$prefix}reviews", array( 'id' => $review_id ) );
		if ( false === $deleted ) {
			// The row is still there: keep its photos, votes and rating as they were.
			return new WP_Error( 'listora_review_not_deleted', __( 'The review could not be deleted. Please try again.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		if ( $review ) {
			\WBListora\Core\Listing_Data_Eraser::delete_review_photos( $review->photos, (int) $review->user_id );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$wpdb->delete( "{$prefix}review_votes", array( 'review_id' => $review_id ) );

		delete_option( \WBListora\Core\Reviews_Model::REPORTS_OPTION_PREFIX . $review_id );
		if ( $review ) {
			\WBListora\Core\Cache::bump_dashboard();
			$this->update_listing_rating( $review->listing_id );
		}

		/**
		 * Fires after a review is deleted.
		 *
		 * @param int             $review_id  Review ID.
		 * @param int|null        $listing_id Listing ID (null if review was not found).
		 * @param WP_REST_Request $request    REST request.
		 */
		do_action( 'wb_listora_after_delete_review', $review_id, $review ? (int) $review->listing_id : null, $request );

		return new WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * Vote a review as helpful.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function vote_helpful( $request ) {
		global $wpdb;
		$prefix    = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$review_id = $request->get_param( 'id' );
		$user_id   = get_current_user_id();

		$rate_check = \WBListora\Rate_Limiter::check( 'review_vote' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		// Check not already voted.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT COUNT(*) FROM {$prefix}review_votes WHERE user_id = %d AND review_id = %d",
				$user_id,
				$review_id
			)
		);

		if ( $existing ) {
			return new WP_Error( 'listora_already_voted', __( 'You have already voted on this review.', 'wb-listora' ), array( 'status' => 409 ) );
		}

		// Can't vote on own review.
		if ( $this->review_author( (int) $review_id ) === $user_id ) {
			return new WP_Error( 'listora_own_review', __( 'You cannot vote on your own review.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		// Insert vote. The (user, review) key decides when two requests arrive together: only the row that went in counts.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$inserted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"INSERT IGNORE INTO {$prefix}review_votes ( user_id, review_id, created_at ) VALUES ( %d, %d, %s )",
				$user_id,
				$review_id,
				current_time( 'mysql', true )
			)
		);
		if ( ! $inserted ) {
			return new WP_Error( 'listora_already_voted', __( 'You have already voted on this review.', 'wb-listora' ), array( 'status' => 409 ) );
		}

		// Update helpful count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"UPDATE {$prefix}reviews SET helpful_count = helpful_count + 1 WHERE id = %d",
				$review_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$new_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT helpful_count FROM {$prefix}reviews WHERE id = %d",
				$review_id
			)
		);

		// Check for helpful vote milestone and trigger notification.
		if ( in_array( $new_count, \WBListora\Workflow\Notifications::HELPFUL_MILESTONES, true ) ) {
			/**
			 * Fires when a review reaches a helpful-vote milestone.
			 *
			 * @param int $review_id     Review ID.
			 * @param int $helpful_count Current helpful vote count (matches a milestone).
			 */
			do_action( 'wb_listora_review_helpful_milestone', $review_id, $new_count );
		}

		return new WP_REST_Response( array( 'helpful_count' => $new_count ), 200 );
	}

	/**
	 * Owner reply to a review.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function owner_reply( $request ) {
		global $wpdb;
		$prefix    = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$review_id = $request->get_param( 'id' );

		$rate_check = \WBListora\Rate_Limiter::check( 'review_reply' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		if ( '' === trim( (string) $request->get_param( 'content' ) ) ) {
			return new WP_Error( 'listora_reply_empty', __( 'Please write a reply.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		$spam = \WBListora\Anti_Spam::check_member_text( 'review_reply', '', (string) $request->get_param( 'content' ) );
		if ( is_wp_error( $spam ) ) {
			return $spam;
		}

		$valid = $this->validate_length( (string) $request->get_param( 'content' ) );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$saved = $wpdb->update(
			"{$prefix}reviews",
			array(
				'owner_reply'    => $request->get_param( 'content' ),
				'owner_reply_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $review_id )
		);
		if ( false === $saved ) {
			return new WP_Error( 'listora_reply_failed', __( 'Your reply could not be saved. Please try again.', 'wb-listora' ), array( 'status' => 500 ) );
		}

		do_action( 'wb_listora_review_reply', $review_id );

		return new WP_REST_Response( array( 'replied' => true ), 200 );
	}

	/**
	 * The reasons a review can be reported for. Listings have their own list.
	 *
	 * @return array<string,string> Reason key => label.
	 */
	private function report_reasons(): array {
		// One owner for this enum — Free's helper, which the report form reads too.
		return wb_listora_get_review_report_reasons();
	}

	/**
	 * Report a review.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public function report_review( $request ) {
		global $wpdb;
		$prefix    = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$review_id = $request->get_param( 'id' );
		$user_id   = get_current_user_id();

		$rate_check = \WBListora\Rate_Limiter::check( 'review_report' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		if ( $this->review_author( (int) $review_id ) === $user_id ) {
			return new WP_Error( 'listora_own_review', __( 'You cannot report your own review.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		// Get existing reports. A corrupted option (scalar, or scalar items)
		// must neither fatal the offset read nor the append below — same
		// guard the listing-report path already carries.
		$reports = get_option( \WBListora\Core\Reviews_Model::REPORTS_OPTION_PREFIX . $review_id, array() );
		$reports = is_array( $reports ) ? array_values( array_filter( $reports, 'is_array' ) ) : array();

		// Check not already reported by this user.
		foreach ( $reports as $report ) {
			if ( (int) ( $report['user_id'] ?? 0 ) === $user_id ) {
				return new WP_Error( 'listora_already_reported', __( 'You have already reported this review.', 'wb-listora' ), array( 'status' => 409 ) );
			}
		}

		$reports[] = array(
			'user_id' => $user_id,
			'reason'  => $request->get_param( 'reason' ),
			'details' => $request->get_param( 'details' ),
			'date'    => current_time( 'mysql', true ),
		);

		// Store in options (simple -- not high volume). Disable autoload to prevent options bloat.
		update_option( \WBListora\Core\Reviews_Model::REPORTS_OPTION_PREFIX . $review_id, $reports, false );

		return new WP_REST_Response( array( 'reported' => true ), 200 );
	}

	/**
	 * The review title rule, the same on create and edit: required, and short
	 * enough for its column, which refuses a longer one.
	 *
	 * @since 2.3.1
	 *
	 * @param string $title Review title, already sanitized.
	 * @return true|WP_Error
	 */
	private function validate_review_title( string $title ) {
		if ( '' === trim( $title ) ) {
			return new WP_Error( 'listora_review_title_required', __( 'Please give your review a title.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		if ( mb_strlen( $title ) > wb_listora_text_limits()['review_title'] ) {
			return new WP_Error( 'listora_review_title_too_long', __( 'The review title is too long. Use 500 characters or fewer.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Who wrote a review.
	 *
	 * @since 2.3.1
	 *
	 * @param int $review_id Review ID.
	 * @return int User ID, 0 when unknown.
	 */
	private function review_author( int $review_id ): int {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$prefix}reviews WHERE id = %d", $review_id ) );
	}

	/**
	 * The review text rule, the same on create and edit: Settings > Reviews >
	 * Minimum length, counted in characters. 0 allows rating-only reviews. The
	 * maximum is wb_listora_review_max_length().
	 *
	 * @param string $content Review text, already sanitized.
	 * @return true|WP_Error
	 */
	private function validate_review_content( string $content ) {
		$review_settings = wb_listora_get_setting( 'reviews', array() );
		$min_length      = is_array( $review_settings ) && isset( $review_settings['min_length'] ) ? absint( $review_settings['min_length'] ) : 20;
		if ( $min_length > 0 && mb_strlen( trim( $content ) ) < $min_length ) {
			return new WP_Error(
				'listora_review_too_short',
				sprintf(
					/* translators: %d: minimum number of characters required for a review. */
					_n( 'Review must be at least %d character.', 'Review must be at least %d characters.', $min_length, 'wb-listora' ),
					$min_length
				),
				array( 'status' => 400 )
			);
		}
		return $this->validate_length( $content );
	}

	/**
	 * The longest review or owner's reply.
	 *
	 * @since 2.3.1
	 *
	 * @param string $content Text, already sanitized.
	 * @return true|WP_Error
	 */
	private function validate_length( string $content ) {
		$max = wb_listora_review_max_length();
		if ( mb_strlen( $content ) <= $max ) {
			return true;
		}
		return new WP_Error(
			'listora_review_too_long',
			sprintf(
				/* translators: %s: maximum number of characters. */
				__( 'This text is too long. Use %s characters or fewer.', 'wb-listora' ),
				number_format_i18n( $max )
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Update listing average rating in search_index.
	 *
	 * Delegates to the reusable, idempotent recompute entry point
	 * `\WBListora\Core\Listing_Data::recompute_rating_aggregate()` so the same
	 * recompute logic is callable from non-REST contexts (e.g. the privacy
	 * eraser). Observable behavior is unchanged — this is a thin alias.
	 *
	 * @param int $listing_id Listing ID.
	 */
	private function update_listing_rating( $listing_id ) {
		\WBListora\Core\Listing_Data::recompute_rating_aggregate( $listing_id );
	}

	// --- Permission Callbacks ---

	/**
	 * Check read (GET list) reviews permission.
	 *
	 * Reviews switched off (site-wide, or for the listing's type) hide the
	 * public review list too: 403 listora_reviews_disabled, like
	 * create_review_permissions().
	 *
	 * @param WP_REST_Request|null $request Request; carries listing_id on per-listing routes.
	 * @return bool|\WP_Error
	 */
	public function read_reviews_permissions( ?WP_REST_Request $request = null ) {
		if ( ! wb_listora_listing_reviews_enabled( $request ? (int) $request->get_param( 'listing_id' ) : 0 ) ) {
			return new \WP_Error(
				'listora_reviews_disabled',
				__( 'Reviews are currently disabled on this site.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Check create review permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function create_review_permissions( $request ) {
		// The Reviews feature (and the listing type's own switch) gates the
		// REST endpoint too, not just the frontend form.
		if ( ! wb_listora_listing_reviews_enabled( (int) $request->get_param( 'listing_id' ) ) ) {
			return new \WP_Error(
				'listora_reviews_disabled',
				__( 'Reviews are currently disabled on this site.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		$member = wb_listora_require_logged_in();
		if ( is_wp_error( $member ) ) {
			return $member;
		}
		return true;
	}

	/**
	 * Check update review permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function update_review_permissions( $request ) {
		$open = wb_listora_review_gate( (int) $request->get_param( 'id' ) );
		if ( is_wp_error( $open ) ) {
			return $open;
		}

		return $this->own_or_moderate_review( $request );
	}

	/**
	 * The author or a moderator may change this review.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	private function own_or_moderate_review( $request ) {
		$member = wb_listora_require_logged_in();
		if ( is_wp_error( $member ) ) {
			return $member;
		}

		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT user_id FROM {$prefix}reviews WHERE id = %d",
				$request->get_param( 'id' )
			)
		);

		if ( ! $review ) {
			return new \WP_Error(
				'listora_not_found',
				__( 'Review not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		if ( (int) $review->user_id !== get_current_user_id() && ! current_user_can( 'moderate_listora_reviews' ) ) {
			return new \WP_Error(
				'listora_forbidden',
				__( 'You do not have permission to perform this action.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Check delete review permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function delete_review_permissions( $request ) {
		// No reviews gate: members can remove what they wrote even after reviews are switched off.
		return $this->own_or_moderate_review( $request );
	}

	/**
	 * Helpful votes and reports: logged in, reviews open, and the review published.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function review_interaction_permissions( $request ) {
		$member = wb_listora_require_logged_in();
		if ( is_wp_error( $member ) ) {
			return $member;
		}
		return wb_listora_review_gate( (int) $request->get_param( 'id' ), true );
	}

	/**
	 * Check owner reply permissions.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function owner_reply_permissions( $request ) {
		// Owner replies respect Settings ▸ Reviews ▸ Enable replies, the reviews
		// switch for the review's listing, and go only beside a published review.
		$open = wb_listora_review_gate( (int) $request->get_param( 'id' ), true );
		if ( is_wp_error( $open ) ) {
			return $open;
		}
		if ( ! wb_listora_review_replies_enabled() ) {
			return new \WP_Error(
				'listora_replies_disabled',
				__( 'Owner replies are currently disabled on this site.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		$member = wb_listora_require_logged_in();
		if ( is_wp_error( $member ) ) {
			return $member;
		}

		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix
				"SELECT listing_id FROM {$prefix}reviews WHERE id = %d",
				$request->get_param( 'id' )
			)
		);

		if ( ! $review ) {
			return new \WP_Error(
				'listora_not_found',
				__( 'Review not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		if ( ! wb_listora_user_can_reply_to_review( (int) $review->listing_id ) ) {
			return new \WP_Error(
				'listora_forbidden',
				__( 'You do not have permission to perform this action.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		return true;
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
