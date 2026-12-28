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
	 * The literal a caller must send to confirm irreversible deletion.
	 */
	const DELETE_CONFIRMATION = 'DELETE';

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

		$confirm = array(
			'required'          => true,
			'type'              => 'string',
			'description'       => __( 'Must be the literal string "DELETE" to confirm account deletion.', 'wb-listora' ),
			'validate_callback' => array( $this, 'validate_delete_confirmation' ),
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
					'args'                => array(
						'confirm'  => $confirm,
						'password' => array(
							'type'        => 'string',
							'description' => __( 'The account password. Required when the account has one.', 'wb-listora' ),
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

		// DELETE /me — the 2.3.0 app's delete call. Now files the same request (the email link is the consent), never
		// an instant delete.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_account' ),
					'permission_callback' => array( $this, 'logged_in_permissions' ),
					'allow_paused'        => true,
					'args'                => array( 'confirm' => $confirm ),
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
	 * Validate the deletion confirmation literal.
	 *
	 * Rejected at the argument layer, so a request without it never reaches the
	 * handler and cannot delete anything.
	 *
	 * @param mixed $value Submitted value.
	 * @return bool|\WP_Error
	 */
	public function validate_delete_confirmation( $value ) {
		if ( self::DELETE_CONFIRMATION !== $value ) {
			return new \WP_Error(
				'listora_confirmation_required',
				sprintf(
					/* translators: %s: the literal confirmation string the caller must send. */
					__( 'Account deletion is permanent and cannot be undone. Send confirm="%s" to proceed.', 'wb-listora' ),
					self::DELETE_CONFIRMATION
				),
				array( 'status' => 400 )
			);
		}

		return true;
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
		$response = new WP_REST_Response( $this->deletion_payload( get_current_user_id() ), 200 );
		$response->header( 'Cache-Control', 'private, no-cache' );
		return $response;
	}

	/**
	 * POST /account/delete — check the password, then file the request and email the confirmation link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function request_deletion( $request ) {
		// Counted before the password check, so the route can't be used to guess passwords.
		$limited = $this->deletion_rate_check();
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$user = wp_get_current_user();
		$pass = (string) $request->get_param( 'password' );
		// An account made through a social login may have no password; the session is the proof then.
		if ( '' !== (string) $user->user_pass && ! wp_check_password( $pass, $user->user_pass, $user->ID ) ) {
			return new \WP_Error( 'listora_wrong_password', __( 'That password is not right.', 'wb-listora' ), array( 'status' => 403 ) );
		}
		return $this->file_deletion( $request );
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
		$payload            = $this->deletion_payload( $user_id );
		$payload['message'] = __( 'Deletion cancelled. Your account is back to normal.', 'wb-listora' );
		return new WP_REST_Response( $payload, 200 );
	}

	/**
	 * DELETE /me — the 2.3.0 app's call: files the same request as POST /account/delete (no password field there).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_account( $request ) {
		$limited = $this->deletion_rate_check();
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		return $this->file_deletion( $request );
	}

	/**
	 * One attempt counter for every delete route (5 per 15 minutes per member).
	 *
	 * @return true|\WP_Error 429 when over the limit.
	 */
	private function deletion_rate_check() {
		return \WBListora\Rate_Limiter::check( 'account_delete' );
	}

	/**
	 * The shared body of both delete calls (each counted by deletion_rate_check() first): the owner's veto, then the request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	private function file_deletion( $request ) {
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

		$result = Account_Deletion::request_account_deletion( $user );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $this->deletion_payload( (int) $user->ID ), 200 );
	}

	/**
	 * What the app shows for the member's deletion: status, date, Cancel, and the words.
	 *
	 * @param int $user_id Member.
	 * @return array<string,mixed>
	 */
	private function deletion_payload( int $user_id ): array {
		$state = Account_Deletion::deletion_status( $user_id );
		$after = (int) $state['delete_after'];
		$words = array(
			'none'      => '',
			'pending'   => __( 'We sent a confirmation link to your email. Nothing is deleted until you open it.', 'wb-listora' ) . ' ' . Account_Deletion::wait_notice( 0 ),
			'scheduled' => Account_Deletion::wait_notice( $after ),
			'deleting'  => __( 'Your account and everything you posted are being deleted. This can no longer be cancelled.', 'wb-listora' ),
		);
		return array(
			'status'             => $state['status'],
			'requested'          => 'none' !== $state['status'],
			'deleted'            => false,
			'request_id'         => (int) $state['request_id'],
			'delete_after'       => $after ? gmdate( 'Y-m-d\TH:i:s\Z', $after ) : null,
			'delete_after_label' => $after ? wb_listora_date_label( $after ) : '',
			'can_cancel'         => (bool) $state['can_cancel'],
			'message'            => $words[ $state['status'] ] ?? '',
		);
	}
}
