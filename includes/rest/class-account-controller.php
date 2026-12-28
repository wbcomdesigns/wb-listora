<?php
/**
 * REST Account Controller — self-serve account deactivation and deletion.
 *
 * POST /me/deactivate (reversible, keeps all data), POST /me/reactivate, and
 * "Delete my account" (App Store Guideline 5.1.1(v)): POST /account/delete
 * (password + `confirm=DELETE`) emails a confirmation link; confirming pauses
 * the account for the wait, then Account_Deletion deletes it in steps.
 * GET /account/delete says where it stands, POST /account/delete/cancel undoes
 * it before it starts.
 *
 * Self-only by construction: handlers use `get_current_user_id()` and never
 * read a user ID from the request, so there is no IDOR surface.
 *
 * @package WBListora\REST
 * @since   1.2.3
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

use WBListora\Privacy\Account_Deletion;
use WBListora\Privacy\Account_Manager;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Account lifecycle endpoints for the currently-authenticated member.
 */
class Account_Controller extends WP_REST_Controller {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = WB_LISTORA_REST_NAMESPACE;

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'me';

	/**
	 * Register the account routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		// POST /me/deactivate — reversible, retains everything.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/deactivate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'deactivate_account' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(),
				),
			)
		);

		// POST /me/reactivate — the way back in.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/reactivate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reactivate_account' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(),
				),
			)
		);

		// GET where the member's own deletion stands; POST asks for it. `allow_paused`: a paused member still reaches these.
		register_rest_route(
			$this->namespace,
			'/account/delete',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_deletion' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'allow_paused'        => true,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'request_deletion' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'allow_paused'        => true,
					// A `confirm` from app builds that asked to type DELETE is ignored.
					'args'                => array(
						'password' => array(
							'type'        => 'string',
							'description' => __( 'The account password: the wait starts at once.', 'wb-listora' ),
						),
						'method'   => array(
							'type'        => 'string',
							'enum'        => array( 'password', 'email' ),
							'description' => __( 'email: send the confirmation link instead, for a member without a password they know.', 'wb-listora' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/account/delete/cancel',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_deletion' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'allow_paused'        => true,
				),
			)
		);

		// DELETE /me — the 2.3.0 app's delete call. Now sends the confirmation link (the email path), never an instant
		// delete.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_account' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'allow_paused'        => true,
				),
			)
		);

		/*
		 * Blocking lives under /me because it is a property of the VIEWER, not
		 * of the person being blocked: "who do I not want to see". Putting it on
		 * /members/{id}/block would read as an action against that member and
		 * invite the assumption that it does something to them. It does not —
		 * they keep posting normally.
		 */
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/blocks',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_blocks' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_block' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'user_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
							'description'       => __( 'The member to block.', 'wb-listora' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/blocks/(?P<user_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_block' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'args'                => array(
						'user_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'minimum'           => 1,
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'absint',
							'description'       => __( 'The member to unblock.', 'wb-listora' ),
						),
					),
				),
			)
		);
	}

	/**
	 * GET /me/blocks — who this member has blocked.
	 *
	 * Returns only the OUTGOING list, deliberately. A member must be able to see
	 * and undo their own decisions; telling them who has blocked THEM would turn
	 * a safety tool into a notification, which is exactly what someone escaping
	 * harassment does not need.
	 *
	 * @return \WP_REST_Response
	 */
	public function list_blocks() {
		$ids = \WBListora\Core\Member_Blocks::blocked_by( get_current_user_id() );

		if ( $ids ) {
			// One primed query for the page rather than one per row.
			wb_listora_prime_members( $ids );
		}

		$items = array();

		foreach ( $ids as $id ) {
			$user = get_user_by( 'id', $id );

			if ( ! $user ) {
				// Deleted since the block was made. Skipped rather than shown as
				// a blank row; the deleted_user hook purges these, so this is
				// only a window between deletion and that running.
				continue;
			}

			$items[] = array(
				'id'           => (int) $user->ID,
				'display_name' => wb_listora_decode_text( wb_listora_review_author_name( (int) $user->ID ) ), // As on their reviews: never the login.
				'avatar'       => get_avatar_url( $user->ID, array( 'size' => 96 ) ),
			);
		}

		return rest_ensure_response(
			array(
				'items' => $items,
				'total' => count( $items ),
			)
		);
	}

	/**
	 * POST /me/blocks — block a member.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_block( $request ) {
		$target = (int) $request->get_param( 'user_id' );
		$result = \WBListora\Core\Member_Blocks::block( get_current_user_id(), $target );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response(
			array(
				'blocked' => true,
				'user_id' => $target,
				// Said plainly so the client can show it without composing its
				// own wording, and so every surface says the same thing.
				'message' => __( 'You will no longer see this member’s reviews, and they cannot contact you.', 'wb-listora' ),
			),
			201
		);
	}

	/**
	 * DELETE /me/blocks/{user_id} — unblock a member.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_block( $request ) {
		$target = (int) $request->get_param( 'user_id' );
		$result = \WBListora\Core\Member_Blocks::unblock( get_current_user_id(), $target );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'blocked' => false,
				'user_id' => $target,
			)
		);
	}

	/**
	 * Require an authenticated member.
	 *
	 * @return bool|\WP_Error
	 */
	public function logged_in_permissions() {
		// One canonical gate (includes/class-template-helpers.php): a 401 means log in, not a permission problem.
		return wb_listora_require_logged_in();
	}

	/**
	 * POST /me/deactivate — reversible deactivation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function deactivate_account( $request ) {
		$rate_check = \WBListora\Rate_Limiter::check( 'account_deactivate' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$result = Account_Manager::deactivate( get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /me/reactivate — restore a deactivated account.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function reactivate_account( $request ) {
		$rate_check = \WBListora\Rate_Limiter::check( 'account_deactivate' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$result = Account_Manager::reactivate( get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * GET /account/delete — where the member's own deletion stands.
	 *
	 * @return WP_REST_Response
	 */
	public function get_deletion() {
		$response = new WP_REST_Response( Account_Deletion::payload( get_current_user_id() ), 200 );
		$response->header( 'Cache-Control', 'private, no-cache' );
		return $response;
	}

	/**
	 * POST /account/delete — the final confirm (Account Deletion Standard).
	 *
	 * `{ password }`: the account password starts the wait at once (`scheduled`); a wrong one is 403
	 * `listora_bad_password`. `{ method: "email" }`: the site emails the confirmation link (`pending`), for a member
	 * without a password they know. Each has its own per-member limit, counted before anything is checked (429).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function request_deletion( $request ) {
		if ( 'email' === (string) $request->get_param( 'method' ) ) {
			return $this->send_deletion_link( $request );
		}
		// Counted before the password check, so the route can't be used to guess passwords.
		$limited = \WBListora\Rate_Limiter::check( 'account_delete' );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$user = wp_get_current_user();
		if ( ! Account_Deletion::has_usable_password( $user ) ) {
			return new \WP_Error( 'listora_delete_no_password', __( 'Your account has no password you can enter here. Choose "I don\'t know my password" and we will email you a confirmation link.', 'wb-listora' ), array( 'status' => 403 ) );
		}
		if ( ! wp_check_password( (string) $request->get_param( 'password' ), $user->user_pass, $user->ID ) ) {
			return new \WP_Error( 'listora_bad_password', __( 'That password is not right. If you don\'t know it, choose "I don\'t know my password".', 'wb-listora' ), array( 'status' => 403 ) );
		}
		return $this->file_deletion( $request, true );
	}

	/**
	 * POST /account/delete/cancel — undo the member's own deletion before it starts.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function cancel_deletion() {
		$user_id = get_current_user_id();
		$result  = Account_Deletion::cancel_account_deletion( $user_id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$payload            = Account_Deletion::payload( $user_id );
		$payload['message'] = __( 'Deletion cancelled. Your account is back to normal.', 'wb-listora' );
		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * DELETE /me — the 2.3.0 app's call, which sends no password: the email path.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_account( $request ) {
		return $this->send_deletion_link( $request );
	}

	/**
	 * The email path: its own per-member limit, then the request and its confirmation link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	private function send_deletion_link( $request ) {
		$limited = \WBListora\Rate_Limiter::check( 'account_delete_link' );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		return $this->file_deletion( $request, false );
	}

	/**
	 * The shared body of every delete call (each counted by its limit first): the owner's veto, then the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param bool            $proven  The account password was checked: the wait starts now.
	 * @return WP_REST_Response|\WP_Error
	 */
	private function file_deletion( $request, bool $proven ) {
		$user = wp_get_current_user();
		if ( user_can( $user, 'manage_options' ) ) {
			return new \WP_Error( 'listora_admin_delete', __( 'Administrators delete accounts in Users, not from the app.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		/**
		 * Filters whether a member may delete their own account. Return a
		 * WP_Error to abort.
		 *
		 * The escape hatch for sites that must block self-deletion while an
		 * obligation is outstanding — an open dispute, an unsettled balance, a
		 * regulator hold. Aborting here stops the request before anything is
		 * filed or paused.
		 *
		 * @since 1.2.3
		 *
		 * @param bool|\WP_Error  $allowed True to allow, WP_Error to abort.
		 * @param int             $user_id Member requesting deletion.
		 * @param WP_REST_Request $request The REST request.
		 */
		$allowed = apply_filters( 'wb_listora_before_account_delete', true, (int) $user->ID, $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$result = Account_Deletion::request_account_deletion( $user, $proven );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( Account_Deletion::payload( (int) $user->ID ), 200 );
	}
}
