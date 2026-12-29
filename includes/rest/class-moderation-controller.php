<?php
/**
 * REST doors for the moderation jobs that had only an admin screen: the
 * site-wide review queue, listing reports and member suspension.
 *
 * Each uses the capability and the model its screen uses.
 *
 * @package WBListora\REST
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

use WBListora\Admin\Report_Metabox;
use WBListora\Admin\User_Moderation;
use WBListora\Core\Member_Reports;
use WBListora\Core\Member_Suspension;
use WBListora\Core\Reviews_Model;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Moderation routes.
 *
 * @since 2.1.3
 */
class Moderation_Controller extends WP_REST_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = WB_LISTORA_REST_NAMESPACE;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$paging = array(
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
		);

		register_rest_route(
			$this->namespace,
			'/reviews',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_review_queue' ),
				'permission_callback' => array( $this, 'review_permissions' ),
				'args'                => $paging + array(
					'status'       => array(
						'type' => 'string',
						'enum' => array( 'pending', 'approved', 'rejected' ),
					),
					'reported'     => array( 'type' => 'boolean' ),
					'rating'       => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 5,
					),
					'reply'        => array(
						'type' => 'string',
						'enum' => array( 'yes', 'no' ),
					),
					'listing_type' => array( 'type' => 'string' ),
					'search'       => array( 'type' => 'string' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/listings/reports',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_listing_reports' ),
				'permission_callback' => array( $this, 'listing_report_permissions' ),
				'args'                => $paging + array(
					'listing_id' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/listings/(?P<id>[\d]+)/reports',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'clear_listing_reports' ),
				'permission_callback' => array( $this, 'clear_report_permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/members/reports',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_member_reports' ),
				'permission_callback' => array( $this, 'member_permissions' ),
				'args'                => $paging,
			)
		);

		register_rest_route(
			$this->namespace,
			'/members/(?P<user_id>[\d]+)/report',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'report_member' ),
				'permission_callback' => array( $this, 'report_member_permissions' ),
				'args'                => array(
					'reason'  => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array_keys( Member_Reports::reasons() ),
					),
					'details' => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => 1000,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'wb_listora_clean_text',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/members/(?P<user_id>[\d]+)/reports',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'clear_member_reports' ),
				'permission_callback' => array( $this, 'clear_member_permissions' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/members/suspended',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_suspended' ),
				'permission_callback' => array( $this, 'member_permissions' ),
				'args'                => $paging,
			)
		);

		register_rest_route(
			$this->namespace,
			'/members/(?P<user_id>[\d]+)/suspension',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'suspend' ),
					'permission_callback' => array( $this, 'target_permissions' ),
					'args'                => array(
						'reason' => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'wb_listora_clean_text',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'reinstate' ),
					'permission_callback' => array( $this, 'target_permissions' ),
				),
			)
		);
	}

	/**
	 * Same capability as the Reviews screen.
	 *
	 * @return bool
	 */
	public function review_permissions() {
		return current_user_can( 'moderate_listora_reviews' );
	}

	/**
	 * Staff who work other people's listings see their reports.
	 *
	 * @return bool
	 */
	public function listing_report_permissions() {
		return current_user_can( 'edit_others_listora_listings' );
	}

	/**
	 * Clearing needs edit rights on that listing, as the metabox does.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public function clear_report_permissions( $request ) {
		return $this->listing_report_permissions() && current_user_can( 'edit_post', (int) $request['id'] );
	}

	/**
	 * Whoever may suspend from the Users screen.
	 *
	 * @return bool
	 */
	public function member_permissions() {
		return User_Moderation::can_moderate();
	}

	/**
	 * Moderator, and a target the Users screen would allow.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function target_permissions( $request ) {
		if ( ! User_Moderation::can_moderate() ) {
			return false;
		}
		$user_id = (int) $request['user_id'];
		if ( ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'listora_not_found', __( 'Member not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		return User_Moderation::can_target( $user_id );
	}

	/**
	 * Moderator, and a member whose reports they may clear.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function clear_member_permissions( $request ) {
		$allowed = $this->target_permissions( $request );
		return false === $allowed ? User_Moderation::can_clear_reports( (int) $request['user_id'] ) : $allowed;
	}

	/**
	 * One page of the review queue.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_review_queue( $request ) {
		$per_page = (int) $request['per_page'];
		$result   = Reviews_Model::query(
			array(
				'status'       => (string) $request['status'],
				'reported'     => (bool) $request['reported'],
				'rating'       => (int) $request['rating'],
				'reply'        => (string) $request['reply'],
				'listing_type' => sanitize_key( (string) $request['listing_type'] ),
				'search'       => sanitize_text_field( (string) $request['search'] ),
				'limit'        => $per_page,
				'offset'       => ( (int) $request['page'] - 1 ) * $per_page,
			)
		);

		wb_listora_prime_members( wp_list_pluck( $result['rows'], 'user_id' ) );
		wp_prime_option_caches(
			array_map(
				static fn ( $row ) => Reviews_Model::REPORTS_OPTION_PREFIX . (int) $row['id'],
				$result['rows']
			)
		);

		$items = array();
		foreach ( $result['rows'] as $row ) {
			$items[] = Reviews_Controller::format_review_row( $row, $request ) + array(
				'status'        => (string) $row['status'],
				'listing_title' => wb_listora_decode_text( $row['listing_title'] ),
				'reports'       => self::plain_reports( Reviews_Model::reports( (int) $row['id'] ) ),
			);
		}

		return $this->paged( $items, (int) $result['total'], $per_page );
	}

	/**
	 * Reports with their text as the member typed it.
	 *
	 * @param array<mixed> $reports Saved reports.
	 * @return array<int, mixed>
	 */
	private static function plain_reports( array $reports ): array {
		foreach ( $reports as &$report ) {
			if ( isset( $report['details'] ) ) {
				$report['details'] = wb_listora_decode_text( $report['details'] );
			}
		}
		return array_values( $reports );
	}

	/**
	 * Reported listings with their reports.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_listing_reports( $request ) {
		$per_page = (int) $request['per_page'];
		$ids      = Report_Metabox::reported_ids();
		if ( $request['listing_id'] ) {
			$ids = array_values( array_intersect( $ids, array( (int) $request['listing_id'] ) ) );
		}
		$page = array_slice( $ids, ( (int) $request['page'] - 1 ) * $per_page, $per_page );
		_prime_post_caches( $page, false, false );
		wp_prime_option_caches( array_map( array( Report_Metabox::class, 'option_name' ), $page ) );

		$items = array();
		foreach ( $page as $id ) {
			$items[] = array(
				'listing_id' => $id,
				'title'      => wb_listora_decode_text( get_the_title( $id ) ),
				'status'     => (string) get_post_status( $id ),
				'reports'    => self::plain_reports( Report_Metabox::get_reports( $id ) ),
			);
		}

		return $this->paged( $items, count( $ids ), $per_page );
	}

	/**
	 * Clear a listing's reports.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function clear_listing_reports( $request ) {
		$id      = (int) $request['id'];
		$cleared = count( Report_Metabox::get_reports( $id ) );
		if ( $cleared ) {
			Report_Metabox::clear( $id );
		}
		return new WP_REST_Response(
			array(
				'listing_id' => $id,
				'cleared'    => $cleared,
			)
		);
	}

	/**
	 * Who may report a member: a signed-in member, never about themselves, while the site has it on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function report_member_permissions( $request ) {
		if ( ! wb_listora_feature_enabled( 'report_members' ) ) {
			return new \WP_Error( 'listora_reports_disabled', __( 'Member reports are not enabled.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		$member = wb_listora_require_logged_in();
		if ( is_wp_error( $member ) ) {
			return $member;
		}

		if ( ! get_userdata( (int) $request['user_id'] ) ) {
			return new \WP_Error( 'listora_not_found', __( 'Member not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}

		if ( (int) $request['user_id'] === get_current_user_id() ) {
			return new \WP_Error( 'listora_forbidden', __( 'You cannot report yourself.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Report a member.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function report_member( $request ) {
		$rate_check = \WBListora\Rate_Limiter::check( 'member_report' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$stored = Member_Reports::add( (int) $request['user_id'], get_current_user_id(), (string) $request['reason'], (string) $request['details'] );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		return new WP_REST_Response( array( 'reported' => true ), 200 );
	}

	/**
	 * Reported members with their reports, one page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_member_reports( $request ) {
		$per_page = (int) $request['per_page'];
		$query    = Member_Reports::query( (int) $request['page'], $per_page, current_user_can( 'manage_options' ) ? 0 : get_current_user_id() );

		$items = array();
		foreach ( $query->get_results() as $user ) {
			$items[] = array(
				'user_id'      => (int) $user->ID,
				'display_name' => $user->display_name,
				'reports'      => self::plain_reports( Member_Reports::get( (int) $user->ID ) ),
			);
		}

		return $this->paged( $items, (int) $query->get_total(), $per_page );
	}

	/**
	 * Clear a member's reports.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function clear_member_reports( $request ) {
		$id      = (int) $request['user_id'];
		$cleared = count( Member_Reports::get( $id ) );
		Member_Reports::clear( $id );

		return new WP_REST_Response(
			array(
				'user_id' => $id,
				'cleared' => $cleared,
			)
		);
	}

	/**
	 * Suspended members, one page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_suspended( $request ) {
		$per_page = (int) $request['per_page'];
		$query    = new \WP_User_Query(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed meta_key, paged.
				'meta_key' => Member_Suspension::META_SUSPENDED,
				'number'   => $per_page,
				'paged'    => (int) $request['page'],
				'orderby'  => 'ID',
			)
		);

		$items = array();
		foreach ( $query->get_results() as $user ) {
			$items[] = array(
				'user_id'      => (int) $user->ID,
				'display_name' => $user->display_name,
				'reason'       => (string) get_user_meta( $user->ID, Member_Suspension::META_REASON, true ),
				'since'        => (string) get_user_meta( $user->ID, Member_Suspension::META_SINCE, true ),
			);
		}

		return $this->paged( $items, (int) $query->get_total(), $per_page );
	}

	/**
	 * Suspend a member.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function suspend( $request ) {
		$user_id = (int) $request['user_id'];
		Member_Suspension::suspend( $user_id, (string) $request['reason'] );
		return $this->suspension_state( $user_id );
	}

	/**
	 * Reinstate a member.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function reinstate( $request ) {
		$user_id = (int) $request['user_id'];
		Member_Suspension::unsuspend( $user_id );
		return $this->suspension_state( $user_id );
	}

	/**
	 * Where a member stands after a change.
	 *
	 * @param int $user_id Member.
	 * @return WP_REST_Response
	 */
	private function suspension_state( int $user_id ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'user_id'   => $user_id,
				'suspended' => Member_Suspension::is_suspended( $user_id ),
			)
		);
	}

	/**
	 * A list response with its totals.
	 *
	 * @param array<int, mixed> $items    Rows.
	 * @param int               $total    All matches.
	 * @param int               $per_page Page size.
	 * @return WP_REST_Response
	 */
	private function paged( array $items, int $total, int $per_page ): WP_REST_Response {
		$response = new WP_REST_Response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );
		return $response;
	}
}
