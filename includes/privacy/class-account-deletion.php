<?php
/**
 * "Delete my account" (Account Deletion Standard).
 *
 * The member asks (POST /account/delete) and confirms from core's email; the
 * account is paused for the wait, then one Action Scheduler job deletes what
 * they posted a page per run, the account, and completes the request. Any
 * other deletion queues the same job under the owner's policy. Payments are
 * kept without the billing name and email (erasure map).
 *
 * @package WBListora\Privacy
 * @since   2.3.1
 */

namespace WBListora\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * The member's own account deletion, and the paged erase job every deletion uses.
 */
class Account_Deletion {

	/** Job that deletes or erases one member's Listora data, a page per run. Args: user id, blog id. */
	public const ERASE_HOOK = 'wb_listora_erase_user';

	/** Marks an erasure request the member filed with "Delete my account". */
	public const APP_DELETE_FLAG = 'wb_listora_delete_account';

	/** Per-site user option: UTC time the paused account starts being deleted. */
	public const PAUSE_OPTION = 'wb_listora_delete_after';

	/** Request data key holding the member's user id: requests are matched by id, never by an email that can change. */
	public const REQUEST_USER_KEY = 'wb_listora_user_id';

	/** Request data key set when the member took over a request the site owner filed: its status before, for Cancel. */
	private const ADOPTED_KEY = 'wb_listora_adopted_from';

	/** Option prefix of one member's job state. */
	private const JOB_PREFIX = 'wb_listora_erase_';

	/** Tries per page before the job stops and logs; a failed page runs again after 5, 10, then 20 minutes. */
	private const STEP_TRIES = 3;

	/** Seconds before the first retry of a page; doubles per try. */
	private const RETRY_AFTER = 300;

	/** Pages before a job that keeps finding work stops and logs (as purge_now()). */
	private const MAX_PAGES = 100000;

	/** Listing statuses the pause hides: pending too, so nothing is approved during the wait (a draft is private). */
	private const PAUSE_STATUSES = array( 'publish', 'listora_expired', 'pending' );

	/**
	 * Paused member ids on this site, memoised per request.
	 *
	 * @var int[]|null
	 */
	private static ?array $paused_memo = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// Any account removed, by anyone: queue the job that clears what Listora stored for that user id. `delete_user`
		// fires while the row still exists; multisite removals fire the other two instead.
		add_action( 'delete_user', array( __CLASS__, 'queue_user_erase' ) );
		add_action( 'remove_user_from_blog', array( __CLASS__, 'queue_user_erase' ) );
		add_action( 'wpmu_delete_user', array( __CLASS__, 'queue_user_erase' ) );
		add_action( self::ERASE_HOOK, array( __CLASS__, 'run_erase_job' ), 10, 2 );
		add_action( 'wb_listora_daily_cleanup', array( __CLASS__, 'requeue_lost_jobs' ) );

		// The member confirms from the core email, after core marked the request confirmed (priority 10).
		// Proof of the request: the email link counts only when opened signed in as that member (priority 5, before core's 10).
		add_action( 'user_request_action_confirmed', array( __CLASS__, 'confirm_needs_member' ), 5 );
		add_action( 'user_request_action_confirmed', array( __CLASS__, 'start_wait' ), 20 );
		// Cancel from the member's account page or the owner's Account deletions screen.
		add_action( 'admin_post_wb_listora_cancel_account_deletion', array( __CLASS__, 'handle_cancel_post' ) );
		add_filter( 'user_request_action_email_content', array( __CLASS__, 'request_email_note' ), 10, 2 );
		add_filter( 'user_request_action_confirmed_message', array( __CLASS__, 'confirmed_message' ), 10, 2 );
		// Tools > Erase Personal Data pressed during the wait: our erasers keep the member's data until their date.
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'hold_erasers_in_wait' ), PHP_INT_MAX );
		add_action( 'profile_update', array( __CLASS__, 'drop_pending_on_email_change' ), 10, 2 );
	}

	/**
	 * File (or reuse) the WordPress erasure request for a member deleting their own account. With $proven (the caller
	 * checked the account password) the request is confirmed at once through core's own confirm action, which marks it
	 * confirmed, tells the site owner and starts the wait (start_wait()). Without it, core emails the confirmation link
	 * and opening it starts the wait.
	 *
	 * @param \WP_User $user   The member; the caller has checked who they are.
	 * @param bool     $proven The caller checked the account password.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool}|\WP_Error
	 */
	public static function request_account_deletion( \WP_User $user, bool $proven = false ) {
		if ( self::delete_after( (int) $user->ID ) ) {
			// The wait has started: its confirmed request stays as it is, even at an address the member has since
			// changed (it is matched by user id), or the job would find it gone and drop the deletion.
			return self::deletion_status( (int) $user->ID );
		}
		$request_id = self::open_request_id( $user );
		$open       = $request_id ? wp_get_user_request( $request_id ) : null;
		if ( $open && strtolower( (string) $open->email ) !== strtolower( (string) $user->user_email ) ) {
			// A request for an address the member no longer uses, with no wait running on it: its link went there.
			// File a new one.
			wp_delete_post( $request_id, true );
			$request_id = 0;
		}

		if ( ! $request_id ) {
			$request_id = wp_create_user_request(
				(string) $user->user_email,
				'remove_personal_data',
				array(
					self::APP_DELETE_FLAG  => true,
					self::REQUEST_USER_KEY => (int) $user->ID,
				)
			);
			if ( is_wp_error( $request_id ) ) {
				return $request_id;
			}
		} else {
			// A request the site owner filed for this member becomes the member's own. open_request_id() never returns
			// a request that names another member.
			$request = wp_get_user_request( $request_id );
			$data    = $request ? (array) $request->request_data : array();
			$was_own = ! empty( $data[ self::APP_DELETE_FLAG ] ) && (int) ( $data[ self::REQUEST_USER_KEY ] ?? 0 ) === (int) $user->ID;
			if ( $was_own && 'request-confirmed' === get_post_status( $request_id ) ) {
				// The member already confirmed this very request by email.
				self::start_wait( $request_id );
				return self::deletion_status( (int) $user->ID );
			}
			if ( ! $was_own && ! $proven && $request && 'request-confirmed' === $request->status ) {
				// Confirmed for another purpose (the site owner's erasure) proves nothing about this member, and core
				// files no second open request for the address: only the password may take it over.
				return new \WP_Error(
					'listora_delete_request_open',
					__( 'Use your password, or ask the site admin.', 'wb-listora' ),
					array( 'status' => 409 )
				);
			}
			if ( ! $was_own ) {
				if ( $request && ! isset( $data[ self::ADOPTED_KEY ] ) ) {
					// Cancel deletion gives the site owner's request back as it was (cancel_account_deletion()).
					$data[ self::ADOPTED_KEY ] = (string) $request->status;
				}
				$data[ self::APP_DELETE_FLAG ]  = true;
				$data[ self::REQUEST_USER_KEY ] = (int) $user->ID;
				wp_update_post(
					array(
						'ID'           => $request_id,
						'post_content' => (string) wp_json_encode( $data ),
					)
				);
			}
		}

		if ( $proven ) {
			do_action( 'user_request_action_confirmed', $request_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own confirm action.
			return self::deletion_status( (int) $user->ID );
		}

		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return self::deletion_status( (int) $user->ID );
	}

	/**
	 * Whether the member has a password to type. An account made through a social login may have none: it confirms
	 * by the emailed link.
	 *
	 * @param \WP_User $user The member.
	 * @return bool
	 */
	public static function has_usable_password( \WP_User $user ): bool {
		return '' !== (string) $user->user_pass;
	}

	/**
	 * Where a member's own deletion stands.
	 *
	 * @param int $user_id The member.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool} status: none, pending (email not
	 *     confirmed), scheduled (paused; past delete_after only when the site's scheduler has not run the job yet) or
	 *     deleting (started; no way back).
	 */
	public static function deletion_status( int $user_id ): array {
		$user       = get_userdata( $user_id );
		$erase      = (array) get_option( self::erase_key( $user_id ), array() );
		$stored     = (int) ( $erase['request'] ?? 0 );
		$request_id = $stored && self::member_to_delete( $stored, $user_id ) ? $stored : ( $user ? self::open_request_id( $user, true ) : 0 );
		$after      = self::delete_after( $user_id );
		$status     = 'none';
		if ( $after ) {
			$started = ! empty( $erase['deleting'] ) || (int) ( $erase['page'] ?? 1 ) > 1;
			$status  = time() >= $after && $started ? 'deleting' : 'scheduled';
		} elseif ( $request_id && 'request-pending' === get_post_status( $request_id ) && $user && strtolower( (string) ( wp_get_user_request( $request_id ) ?: null )?->email ) === strtolower( (string) $user->user_email ) ) {
			// Its link went to the member's current address; one sent to an old address is replaced on the next request.
			$status = 'pending';
		}
		return array(
			'status'       => $status,
			'request_id'   => $request_id,
			'delete_after' => $after,
			'can_cancel'   => in_array( $status, array( 'pending', 'scheduled' ), true ),
		);
	}

	/**
	 * Cancel a member's own deletion before it starts: unpause, stop the job, withdraw the request.
	 *
	 * @param int $user_id The member.
	 * @return true|\WP_Error 409 once deleting has started, or when there is nothing to cancel.
	 */
	public static function cancel_account_deletion( int $user_id ) {
		$after   = self::delete_after( $user_id );
		$overdue = $after && time() >= $after;
		if ( $overdue ) {
			// The job may start this very moment: whoever takes the lock first wins (claim_delete()).
			self::lock( $user_id );
		}
		$state = self::deletion_status( $user_id );
		if ( ! $state['can_cancel'] ) {
			self::unlock( $user_id );
			return new \WP_Error(
				'listora_delete_not_cancellable',
				'deleting' === $state['status'] ? __( 'Your account is already being deleted, so it can no longer be cancelled.', 'wb-listora' ) : __( 'There is no account deletion to cancel.', 'wb-listora' ),
				array( 'status' => 409 )
			);
		}
		self::cancel_job( $user_id );
		$erase = get_option( self::erase_key( $user_id ) );
		if ( is_array( $erase ) && ! empty( $erase['request'] ) ) {
			delete_option( self::erase_key( $user_id ) );
		}
		self::unpause( $user_id );
		if ( $overdue ) {
			self::unlock( $user_id );
			// The scheduler is late on this site: put the first page of listings back now rather than wait for it.
			self::run_erase_step( $user_id );
		}
		$request = $state['request_id'] ? wp_get_user_request( $state['request_id'] ) : null;
		if ( $request && isset( $request->request_data[ self::ADOPTED_KEY ] ) ) {
			// The site owner filed it: give it back as it was, without the member's own deletion on it.
			$data = (array) $request->request_data;
			wp_update_post(
				array(
					'ID'           => (int) $request->ID,
					'post_content' => (string) wp_json_encode( array_diff_key( $data, array_flip( array( self::APP_DELETE_FLAG, self::REQUEST_USER_KEY, self::ADOPTED_KEY ) ) ) ),
					'post_status'  => (string) $data[ self::ADOPTED_KEY ],
				)
			);
		} elseif ( $request ) {
			wp_delete_post( (int) $request->ID, true );
		}

		// One email, whoever cancelled (app, dashboard, the site owner): if it was not them, someone else is in.
		$user = get_userdata( $user_id );
		if ( $user ) {
			wp_mail(
				(string) $user->user_email,
				sprintf(
					/* translators: %s: site name. */
					__( '[%s] Your account deletion was cancelled', 'wb-listora' ),
					wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) // decode-ok: an email subject is plain text.
				),
				__( 'The deletion of your account was cancelled. Your account is back to normal and nothing was deleted.', 'wb-listora' ) . "\n\n" . sprintf(
					/* translators: %s: the lost-password page. */
					__( 'If this wasn\'t you, change your password: %s', 'wb-listora' ),
					wp_lostpassword_url()
				)
			);
		}

		/**
		 * Fires when a member cancels their own account deletion; the account is no longer paused.
		 *
		 * @since 2.3.1
		 *
		 * @param int $user_id The member.
		 */
		do_action( 'wb_listora_account_delete_cancelled', $user_id );
		return true;
	}

	/**
	 * Take the member's deletion lock and read their state past the object cache.
	 *
	 * @param int $user_id The member.
	 * @return bool False when another request holds it.
	 */
	private static function lock( int $user_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock has no WP API.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $wpdb->prefix . self::erase_key( $user_id ) ) );
		wp_cache_delete( self::erase_key( $user_id ), 'options' );
		wp_cache_delete( $user_id, 'user_meta' );
		return '0' !== $got;
	}

	/**
	 * Release the member's deletion lock.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function unlock( int $user_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock has no WP API.
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wpdb->prefix . self::erase_key( $user_id ) ) );
	}

	/**
	 * Mark a member's deletion as started, unless they cancelled it first. From here on it cannot be cancelled.
	 *
	 * @param int $user_id The member.
	 * @return bool Whether the job may delete.
	 */
	private static function claim_delete( int $user_id ): bool {
		if ( ! self::lock( $user_id ) ) {
			return false;
		}
		$key   = self::erase_key( $user_id );
		$state = get_option( $key );
		$mine  = is_array( $state ) && ! empty( $state['request'] ) && self::is_paused( $user_id );
		if ( $mine ) {
			update_option( $key, array( 'deleting' => true ) + $state, false );
		}
		self::unlock( $user_id );
		return $mine;
	}

	/**
	 * The email link starts the wait only when opened signed in as the member who asked. Signed out, or signed in as
	 * someone else, it shows "Sign in to confirm" and stops before core marks the request confirmed, so the same link
	 * still works after sign-in. The password path fires this action while signed in as the member, so it passes.
	 *
	 * @param int $request_id The user_request post.
	 * @return void
	 */
	public static function confirm_needs_member( $request_id ): void {
		$request = wp_get_user_request( (int) $request_id );
		if ( ! $request || 'request-pending' !== $request->status || 'remove_personal_data' !== $request->action_name || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( ! $user_id ) {
			$owner   = get_user_by( 'email', $request->email );
			$user_id = $owner ? (int) $owner->ID : 0;
		}
		if ( ! $user_id || get_current_user_id() === $user_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core checked the key before this action fired.
		$key  = isset( $_GET['confirm_key'] ) ? sanitize_text_field( wp_unslash( $_GET['confirm_key'] ) ) : '';
		$back = add_query_arg(
			array(
				'action'      => 'confirmaction',
				'request_id'  => (int) $request_id,
				'confirm_key' => $key,
			),
			wp_login_url()
		);
		wp_die(
			'<p>' . esc_html__( 'Sign in to the account that asked to be deleted, and this link opens again. Nothing changes until then.', 'wb-listora' ) . '</p>'
			. '<p><a class="button button-primary button-large" href="' . esc_url( wp_login_url( $back ) ) . '">' . esc_html__( 'Sign in', 'wb-listora' ) . '</a></p>',
			esc_html__( 'Sign in to confirm', 'wb-listora' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * When the member confirms a "Delete my account" request: pause the account and queue the job for the end of the
	 * wait. Any other erasure request, and any administrator, is left to the site owner.
	 *
	 * @param int $request_id The user_request post.
	 * @return void
	 */
	public static function start_wait( $request_id ): void {
		$request_id = (int) $request_id;
		// At confirmation the request's email must still be the member's own: the link went to that address.
		$user = self::member_to_delete( $request_id, 0, true );
		if ( ! $user ) {
			// Our request, but its link went to an address the member no longer uses: it confirms nothing, and goes.
			if ( self::member_to_delete( $request_id ) ) {
				wp_delete_post( $request_id, true );
			}
			return;
		}
		if ( self::delete_after( (int) $user->ID ) ) {
			return;
		}
		$user_id = (int) $user->ID;

		/**
		 * Seconds between the member confirming "Delete my account" and the start of the deleting. The account is
		 * paused and Cancel deletion restores it during this time.
		 *
		 * @since 2.3.1
		 *
		 * @param int $wait    Seconds. Default one week.
		 * @param int $user_id The member, 0 for the wording.
		 */
		$after = time() + max( 0, (int) apply_filters( 'wb_listora_account_delete_wait', WEEK_IN_SECONDS, $user_id ) );
		// Job state first, then the pause: nothing heavy runs in the request that opened the link. The job's first pages
		// hide the member's listings, then it waits for the end of the wait.
		update_option(
			self::erase_key( $user_id ),
			array(
				'request' => $request_id,
				'delete'  => true,
				'page'    => 1,
				'tries'   => 0,
				'hidden'  => false,
				'email'   => (string) $user->user_email,
			),
			false
		);
		update_user_option( $user_id, self::PAUSE_OPTION, $after );
		self::$paused_memo = null;
		if ( ! self::queue_at( time(), $user_id ) ) {
			self::log_unfinished( $user_id, 'the delete job could not be queued' );
		}

		wp_mail(
			(string) $user->user_email,
			sprintf(
				/* translators: 1: site name, 2: date. */
				__( '[%1$s] Your account will be deleted on %2$s', 'wb-listora' ),
				wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), // decode-ok: an email subject is plain text.
				wb_listora_date_label( $after )
			),
			self::wait_notice( $after ) . "\n\n" . sprintf(
				/* translators: %s: link to the member's dashboard profile. */
				__( 'To keep your account, choose Cancel deletion on your dashboard: %s', 'wb-listora' ),
				wb_listora_get_dashboard_url()
			)
		);

		/**
		 * Fires when a member's account is paused for deletion.
		 *
		 * @since 2.3.1
		 *
		 * @param int $user_id The member.
		 * @param int $after   UTC time the deleting starts.
		 */
		do_action( 'wb_listora_account_delete_paused', $user_id, $after );
	}

	/**
	 * What the app and the dashboard show for the member's deletion: status, date, Cancel, and the words.
	 *
	 * @param int $user_id Member.
	 * @return array<string,mixed>
	 */
	public static function payload( int $user_id ): array {
		$state = self::deletion_status( $user_id );
		$after = (int) $state['delete_after'];
		$words = array(
			'none'      => '',
			'pending'   => __( 'We sent a confirmation link to your email. Nothing is deleted until you open it.', 'wb-listora' ) . ' ' . self::wait_notice( 0 ),
			'scheduled' => time() < $after ? self::wait_notice( $after ) : __( 'The date for deleting your account has passed, but deleting has not started yet. To keep your account, choose Cancel deletion now.', 'wb-listora' ),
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

	/**
	 * UTC time a member's paused account starts being deleted; 0 when it is not paused.
	 *
	 * @param int $user_id The member.
	 * @return int
	 */
	public static function delete_after( int $user_id ): int {
		return $user_id > 0 ? (int) get_user_option( self::PAUSE_OPTION, $user_id ) : 0;
	}

	/**
	 * Whether a member's account is paused for deletion.
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	public static function is_paused( int $user_id ): bool {
		return self::delete_after( $user_id ) > 0;
	}

	/**
	 * Members whose reviews the viewer must not see: every paused member but the viewer; none for a site admin.
	 *
	 * @param int $viewer_id Viewer, 0 for a guest.
	 * @return int[]
	 */
	public static function hidden_author_ids( int $viewer_id ): array {
		if ( $viewer_id > 0 && user_can( $viewer_id, 'manage_options' ) ) {
			return array();
		}
		return array_values( array_diff( self::paused_ids(), array( $viewer_id ) ) );
	}

	/**
	 * Paused member ids on this site: one indexed meta_key read per request.
	 *
	 * @return int[]
	 */
	public static function paused_ids(): array {
		if ( null === self::$paused_memo ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed meta_key read, memoised per request.
			$ids               = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", $wpdb->get_blog_prefix() . self::PAUSE_OPTION ) );
			self::$paused_memo = array_map( 'intval', (array) $ids );
		}
		return self::$paused_memo;
	}

	/**
	 * What a paused member is told when they try to change anything.
	 *
	 * @return string
	 */
	public static function paused_message(): string {
		return __( 'Your account is waiting to be deleted, so it can\'t post or change anything. Choose Cancel deletion under Manage account in the app, or on your dashboard, to use it again.', 'wb-listora' );
	}

	/**
	 * Clear a member's pause and put their content back.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function unpause( int $user_id ): void {
		delete_user_option( $user_id, self::PAUSE_OPTION );
		self::$paused_memo = null;
		// The listings come back and the ratings are recomputed a page at a time in the member's one job, never in the
		// Cancel request. A hide page running now stops at its next listing once the pause is gone, and leaves this
		// state alone (run_erase_step()). A member who had also deactivated their account keeps that: reactivating
		// restores the listings.
		$state = array(
			'kind'    => 'restore',
			'restore' => ! wb_listora_is_account_deactivated( $user_id ),
			'page'    => 1,
			'tries'   => 0,
		);
		update_option( self::erase_key( $user_id ), $state, false );
		if ( ! self::queue_at( time(), $user_id ) ) {
			// No scheduler took it: put things back here rather than leave them offline.
			delete_option( self::erase_key( $user_id ) );
			if ( $state['restore'] ) {
				Account_Manager::restore_listings( $user_id, self::content_post_types() );
			}
			self::recompute_reviewed( $user_id );
		}
	}

	/**
	 * One page of putting back a cancelled deletion: the listings the pause took offline, to the status each had, then
	 * the member's reviews back into every rating. Queues the next page when it ends. The option and the job are shared
	 * with a deletion, so before each write the step re-reads the option and backs off when a new deletion (or a
	 * deactivation, which drops the restore) has taken it over.
	 *
	 * @param int                 $user_id The member.
	 * @param array<string,mixed> $state   The job state.
	 * @return void
	 */
	private static function restore_step( int $user_id, array $state ): void {
		$key = self::erase_key( $user_id );
		if ( ! self::still_restoring( $user_id ) ) {
			return;
		}
		if ( self::is_paused( $user_id ) || wb_listora_is_account_deactivated( $user_id ) ) {
			// Deleted again or deactivated since Cancel: their listings stay offline.
			delete_option( $key );
			return;
		}
		if ( (int) $state['tries'] >= self::STEP_TRIES ) {
			delete_option( $key );
			wb_listora_log( "Restoring the listings of user {$user_id} after a cancelled account deletion stopped: page {$state['page']} failed {$state['tries']} times. Their listings that are still deactivated can be republished in Listings." );
			return;
		}
		++$state['tries'];
		update_option( $key, $state, false );
		self::queue_at( time() + self::RETRY_AFTER * ( 2 ** ( (int) $state['tries'] - 1 ) ), $user_id );

		$restored = 0;
		$tried    = 0;
		if ( ! empty( $state['restore'] ) ) {
			/** This filter is documented in run_erase_step(). */
			$batch    = max( 1, (int) apply_filters( 'wb_listora_account_delete_batch', 100 ) );
			$restored = Account_Manager::restore_listings( $user_id, self::content_post_types(), $batch, $tried );
			if ( 0 === $restored && $tried > 0 ) {
				return; // Nothing on this page would go back: a failed step, its retry runs it again.
			}
		}
		if ( ! self::still_restoring( $user_id ) ) {
			return; // A new deletion took the option and the job over while this page ran.
		}
		self::cancel_job( $user_id );
		if ( $restored > 0 ) {
			$state['page']  = (int) $state['page'] + 1;
			$state['tries'] = 0;
			update_option( $key, $state, false );
			self::queue_at( time() + self::gap(), $user_id );
			return;
		}
		delete_option( $key );
		self::recompute_reviewed( $user_id );
	}

	/**
	 * Whether the member's job state is still a restore, read past the object cache: another request may have replaced
	 * it with a new deletion.
	 *
	 * @phpstan-impure
	 *
	 * ponytail: a re-read, not a lock; a deletion written between this read and the next write can still be overwritten.
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	private static function still_restoring( int $user_id ): bool {
		$key = self::erase_key( $user_id );
		wp_cache_delete( $key, 'options' );
		$state = get_option( $key );
		return is_array( $state ) && 'restore' === ( $state['kind'] ?? '' );
	}

	/**
	 * Drop a restore still running after a cancelled deletion, so it can't put listings back that are being taken
	 * offline again (deactivation).
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	public static function drop_restore( int $user_id ): void {
		if ( self::still_restoring( $user_id ) ) {
			delete_option( self::erase_key( $user_id ) );
			self::cancel_job( $user_id );
		}
	}

	/**
	 * Recompute the rating of every listing the member reviewed, so a paused member's ratings leave and come back.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function recompute_reviewed( int $user_id ): void {
		global $wpdb;
		// ponytail: one recompute per reviewed listing; a member with thousands of reviews would want a queued pass.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom plugin table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT listing_id FROM ' . self::table( 'reviews' ) . " WHERE user_id = %d AND status = 'approved'", $user_id ) );
		foreach ( array_map( 'intval', (array) $ids ) as $listing_id ) {
			wb_listora_recompute_listing_rating( $listing_id );
		}
	}

	/**
	 * Post types a member's own deletion removes, a page at a time. Pro adds its reverse listings.
	 *
	 * @return string[]
	 */
	public static function content_post_types(): array {
		/**
		 * Post types whose posts by the member are hidden during the wait and deleted with the account.
		 *
		 * @since 2.3.1
		 *
		 * @param string[] $types Default: listings.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'wb_listora_account_delete_post_types', array( 'listora_listing' ) ) ) ) );
	}

	/**
	 * The core confirmation email of a "Delete my account" request says what confirming does.
	 *
	 * @param string $content    Email text with core's placeholders.
	 * @param array<string, mixed> $email_data Core's email data; `request` is the WP_User_Request.
	 * @return string
	 */
	public static function request_email_note( $content, $email_data ): string {
		$request = $email_data['request'] ?? null;
		if ( ! $request instanceof \WP_User_Request || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return (string) $content;
		}
		return str_replace( '###CONFIRM_URL###', "###CONFIRM_URL###\n\n" . self::wait_notice( 0 ), (string) $content );
	}

	/**
	 * The page the confirmation link opens says when the account will be deleted, and how to cancel.
	 *
	 * @param string $message    Core's message (HTML).
	 * @param int    $request_id The request.
	 * @return string
	 */
	public static function confirmed_message( $message, $request_id ): string {
		$user  = self::member_to_delete( (int) $request_id );
		$after = $user ? self::delete_after( (int) $user->ID ) : 0;
		return $after ? '<p class="message">' . esc_html( self::wait_notice( $after ) ) . '</p>' : (string) $message;
	}

	/**
	 * The words for the wait, shared by the email, the confirmation page, the app and /app-config.
	 *
	 * @param int $after UTC time the deleting starts; 0 before the member confirmed.
	 * @return string
	 */
	public static function wait_notice( int $after ): string {
		$what = __( 'with everything you posted: your listings, reviews and their star ratings, photos, saved listings, claims and reports.', 'wb-listora' )
			. ' ' . __( 'Payment records are kept for accounting, without your name or email. Messages you sent to listing owners stay with them, from a deleted account, without the photos and files you sent in them.', 'wb-listora' )
			. ' ' . __( 'A listing you got by claiming it goes back to its previous owner, with the text and photos you added.', 'wb-listora' );
		/**
		 * What a member's own deletion deletes and keeps, in the notice the app, the dashboard and the emails show. An
		 * extension that keeps something of the member's (as Pro keeps replies to requests) says so here.
		 *
		 * @since 2.3.1
		 *
		 * @param string $what The sentences.
		 */
		$what = (string) apply_filters( 'wb_listora_account_delete_what', $what );
		if ( $after ) {
			/* translators: 1: date, 2: what is deleted and what is kept. */
			return sprintf( __( 'Your account will be deleted on %1$s, %2$s', 'wb-listora' ), wb_listora_date_label( $after ), $what )
				. ' ' . __( 'Until then it is paused: you can\'t post, and others can\'t see your listings, reviews or profile. Changed your mind? Choose Cancel deletion in the app under Manage account, or on your dashboard, before that date.', 'wb-listora' );
		}
		$days = max( 1, (int) round( (int) apply_filters( 'wb_listora_account_delete_wait', WEEK_IN_SECONDS, 0 ) / DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- documented in start_wait().
		/* translators: 1: number of days, 2: what is deleted and what is kept. */
		return sprintf( _n( 'After you confirm, your account is paused and deleted %1$d day later, %2$s', 'After you confirm, your account is paused and deleted %1$d days later, %2$s', $days, 'wb-listora' ), $days, $what )
			. ' ' . __( 'You can cancel any time before then in the app under Manage account, or on your dashboard.', 'wb-listora' );
	}

	/**
	 * The member's open erasure request: first one naming them by user id, then one for their current email that names
	 * nobody (filed by the site owner). A request naming another member is never returned.
	 *
	 * @param \WP_User $user         The member.
	 * @param bool     $flagged_only Only one filed with "Delete my account".
	 * @return int Request id, or 0.
	 */
	private static function open_request_id( \WP_User $user, bool $flagged_only = false ): int {
		global $wpdb;
		$uid = (int) $user->ID;
		// Request data is JSON in post_content: match this exact id (followed by `,` or `}`), so 12 never matches 120.
		$key = $wpdb->esc_like( '"' . self::REQUEST_USER_KEY . '":' . $uid );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no API finds a request by its data.
		$own   = $uid ? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'user_request' AND post_name = 'remove_personal_data' AND post_status IN ('request-pending','request-confirmed') AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID DESC", '%' . $key . '}%', '%' . $key . ',%' ) ) : array();
		$email = '' !== (string) $user->user_email ? get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $user->user_email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		) : array();
		foreach ( array_merge( (array) $own, (array) $email ) as $id ) {
			$request = wp_get_user_request( (int) $id );
			if ( ! $request || ( $flagged_only && empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) ) {
				continue;
			}
			$named = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
			if ( $named === $uid || ( ! $named && strtolower( (string) $request->email ) === strtolower( (string) $user->user_email ) ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * When a member's email changes, drop their unconfirmed "Delete my account" requests: the confirmation link went
	 * to the old address. A confirmed one stays (the wait has started; it is matched by user id).
	 *
	 * @param int   $user_id  The member.
	 * @param mixed $old_data The user before the change (a WP_User from core; checked).
	 * @return void
	 */
	public static function drop_pending_on_email_change( $user_id, $old_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old_data instanceof \WP_User || strtolower( (string) $old_data->user_email ) === strtolower( (string) $user->user_email ) ) {
			return;
		}
		for ( $i = 0; $i < 10; $i++ ) {
			$request_id = self::open_request_id( $user, true );
			$request    = $request_id ? wp_get_user_request( $request_id ) : null;
			if ( ! $request || 'request-pending' !== $request->status || strtolower( (string) $request->email ) === strtolower( (string) $user->user_email ) ) {
				return;
			}
			wp_delete_post( $request_id, true );
		}
	}

	/**
	 * Wrap the plugin's own personal-data erasers: while a member waits out their own deletion, Tools > Erase Personal
	 * Data (which would complete their request) keeps their data and says when it goes. The job deletes it then.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return mixed
	 */
	public static function hold_erasers_in_wait( $erasers ) {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		foreach ( $erasers as $id => $eraser ) {
			if ( 0 !== strpos( (string) $id, 'wb-listora' ) || ! is_array( $eraser ) || ! isset( $eraser['callback'] ) || ! is_callable( $eraser['callback'] ) ) {
				continue;
			}
			$run                        = $eraser['callback'];
			$erasers[ $id ]['callback'] = static function ( $email, $page = 1 ) use ( $run ) {
				return self::eraser_reply_in_wait( (string) $email ) ?? call_user_func( $run, $email, $page );
			};
		}
		return $erasers;
	}

	/**
	 * What an eraser answers for a member still in their wait; null when it should run.
	 *
	 * @param string $email The data subject.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}|null
	 */
	private static function eraser_reply_in_wait( string $email ): ?array {
		$after = self::waiting_until( $email );
		if ( $after <= time() ) {
			return null;
		}
		return array(
			'items_removed'  => false,
			'items_retained' => true,
			'messages'       => array(
				sprintf(
					/* translators: %s: date. */
					__( 'Kept for now: this member asked to delete their account, and everything they posted is deleted on %s.', 'wb-listora' ),
					wb_listora_date_label( $after )
				),
			),
			'done'           => true,
		);
	}

	/**
	 * When the deletion of the member behind an erasure address runs, or 0 when none waits. First the member stored on
	 * that address's own "Delete my account" requests (so an address changed since filing still finds them), then the
	 * account that has the address now.
	 *
	 * @param string $email The data subject.
	 * @return int
	 */
	private static function waiting_until( string $email ): int {
		if ( '' === $email ) {
			return 0;
		}
		$ids = array();
		foreach ( get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => $email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		) as $request_id ) {
			$request = wp_get_user_request( (int) $request_id );
			if ( $request && ! empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
				$ids[] = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
			}
		}
		$user  = get_user_by( 'email', $email );
		$ids[] = $user ? (int) $user->ID : 0;
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			$after = self::delete_after( $id );
			if ( $after ) {
				return $after;
			}
		}
		return 0;
	}

	/**
	 * The member a confirmed "Delete my account" request is about, or null when it must not finish on its own (not
	 * confirmed, filed by the site owner, no such member, or an administrator).
	 *
	 * @param int  $request_id  The user_request post.
	 * @param int  $expect_user When set, null unless the request is this member's.
	 * @param bool $same_email  At confirmation: null unless the request's email is still the member's own.
	 * @return \WP_User|null
	 */
	private static function member_to_delete( int $request_id, int $expect_user = 0, bool $same_email = false, bool $or_completed = false ): ?\WP_User {
		$request  = wp_get_user_request( $request_id );
		$statuses = $or_completed ? array( 'request-confirmed', 'request-completed' ) : array( 'request-confirmed' );
		if ( ! $request || 'remove_personal_data' !== $request->action_name || ! in_array( $request->status, $statuses, true ) || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
			return null;
		}
		$stored = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		$user   = $stored ? get_userdata( $stored ) : false;
		if ( ! $user || ( $expect_user && (int) $user->ID !== $expect_user ) ) {
			return null;
		}
		if ( $same_email && strtolower( (string) $user->user_email ) !== strtolower( (string) $request->email ) ) {
			return null;
		}
		return user_can( $user, 'manage_options' ) ? null : $user;
	}

	/**
	 * Say in the log that a member's deletion stopped, and where the owner finishes it.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 * @return void
	 */
	private static function log_unfinished( int $user_id, string $why ): void {
		wb_listora_log( self::unfinished_message( $user_id, $why ) );
	}

	/**
	 * The job gives up: log it and fail the run, so Action Scheduler marks the action failed with this message (Tools >
	 * Scheduled Actions). The state and the pause stay for the owner to finish.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function give_up( int $user_id, string $why ): never {
		self::log_unfinished( $user_id, $why );
		throw new \RuntimeException( esc_html( self::unfinished_message( $user_id, $why ) ) );
	}

	/**
	 * The words of a stopped job.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 * @return string
	 */
	private static function unfinished_message( int $user_id, string $why ): string {
		return "Deleting the data of user {$user_id} stopped: {$why}. Finish it in Tools > Erase Personal Data, then delete the user in Users.";
	}

	/**
	 * The first administrator (lowest id), who receives site content a deleted member leaves behind; 0 when none.
	 *
	 * @return int
	 */
	private static function first_admin_id(): int {
		$ids = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Option holding one member's job: page, tries, own-deletion request, delete or keep-anonymised.
	 *
	 * @param int $uid The member.
	 * @return string
	 */
	private static function erase_key( int $uid ): string {
		return self::JOB_PREFIX . $uid;
	}

	/**
	 * Full table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	private static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $name;
	}

	/**
	 * Queue (or move) the member's one job. One pending copy only: a double click or a retry can't start a second.
	 *
	 * @param int $timestamp When.
	 * @param int $user_id   The member.
	 * @return bool
	 */
	private static function queue_at( int $timestamp, int $user_id ): bool {
		self::cancel_job( $user_id );
		return \WBListora\Workflow\Cron_Scheduler::schedule_single( self::ERASE_HOOK, self::job_args( $user_id ), max( 1, $timestamp - time() ) );
	}

	/**
	 * Drop the member's pending job in either scheduler.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function cancel_job( int $user_id ): void {
		$args = self::job_args( $user_id );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ERASE_HOOK, $args, \WBListora\Workflow\Cron_Scheduler::GROUP );
		}
		wp_clear_scheduled_hook( self::ERASE_HOOK, $args );
	}

	/**
	 * Queue again every job that has a saved state but nothing scheduled: switching Listora off cancels its jobs, and a
	 * member whose deletion waits would stay paused for good. A job that gave up stays stopped.
	 *
	 * @since 2.3.1
	 *
	 * @return void
	 */
	public static function requeue_lost_jobs(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed range read a day.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::JOB_PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$user_id = (int) substr( (string) $name, strlen( self::JOB_PREFIX ) );
			$state   = get_option( $name );
			if ( $user_id < 1 || ! is_array( $state ) || ! isset( $state['page'] )
				|| (int) ( $state['tries'] ?? 0 ) >= self::STEP_TRIES || (int) $state['page'] > self::MAX_PAGES ) {
				continue;
			}
			$args = self::job_args( $user_id );
			if ( wp_next_scheduled( self::ERASE_HOOK, $args )
				|| ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( self::ERASE_HOOK, $args, \WBListora\Workflow\Cron_Scheduler::GROUP ) ) ) {
				continue;
			}
			self::queue_at( time(), $user_id );
		}
	}

	/**
	 * Arguments of a member's job.
	 *
	 * @param int $user_id The member.
	 * @return list<int>
	 */
	private static function job_args( int $user_id ): array {
		return array( $user_id, get_current_blog_id() );
	}

	/**
	 * Whether Listora holds anything for this user id, so a member with nothing to clear queues no job. Listings are
	 * not counted: an account removed in wp-admin leaves them to wp_delete_user() (deleted or given to another user).
	 *
	 * @param int    $uid   The member.
	 * @param string $email Their email, for messages sent while signed out.
	 * @return bool
	 */
	private static function has_data( int $uid, string $email ): bool {
		global $wpdb;
		foreach ( array( 'reviews', 'favorites', 'claims' ) as $short ) {
			$table = self::table( $short );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table.
			if ( Account_Manager::table_exists( $table ) && $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE user_id = %d LIMIT 1", $uid ) ) ) {
				return true;
			}
		}
		if ( Account_Manager::map_rows_remain( $uid ) || ( Account_Manager::table_exists( \WBListora\Core\Leads::table() ) && \WBListora\Core\Leads::has_sender( $uid, $email ) )
			|| ( Account_Manager::table_exists( \WBListora\Workflow\Email_Log::table() ) && \WBListora\Workflow\Email_Log::has_any() ) || Privacy_Eraser::has_reports( $uid ) ) {
			return true;
		}
		/**
		 * Whether an extension holds data for this user id, so the job is queued for it. Return true when the
		 * `wb_listora_erase_user_pass` slice would clear something.
		 *
		 * @since 2.3.1
		 *
		 * @param bool $has Default false.
		 * @param int  $uid The member.
		 */
		return (bool) apply_filters( 'wb_listora_member_has_data', false, $uid );
	}

	/**
	 * Ids of posts the member wrote in the deleted post types, any status.
	 *
	 * @param int  $uid        The member.
	 * @param int  $limit      Rows.
	 * @param bool $skip_trash Leave out posts already in the trash.
	 * @return int[]
	 */
	private static function authored_post_ids( int $uid, int $limit, bool $skip_trash = false ): array {
		$statuses = array_values( get_post_stati() );
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => self::content_post_types(),
					'author'           => $uid,
					// Every status: 'any' leaves out the hidden ones, such as the paused member's listora_deactivated.
					'post_status'      => $skip_trash ? array_values( array_diff( $statuses, array( 'trash' ) ) ) : $statuses,
					'fields'           => 'ids',
					'posts_per_page'   => $limit,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			)
		);
	}

	/**
	 * Hook target for delete_user, remove_user_from_blog and wpmu_delete_user: whoever removes the account, queue the
	 * job that clears what Listora stored for that user id. A member whose own deletion is waiting keeps that one job,
	 * brought forward to now. If no scheduler accepts the job the erase runs here.
	 *
	 * @param int $user_id The departing user.
	 * @return void
	 */
	public static function queue_user_erase( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$key   = self::erase_key( $user_id );
		$state = get_option( $key );
		$state = is_array( $state ) && 'restore' !== ( $state['kind'] ?? '' ) ? $state : array();
		// Keep the request and the delete choice of a deletion already waiting, but count pages and failures afresh.
		$user  = get_userdata( $user_id ); // Still there: these hooks fire before the row goes.
		$state = array_merge(
			array(
				'request' => 0,
				'delete'  => false,
				'email'   => $user ? (string) $user->user_email : '',
			),
			$state,
			array(
				'page'  => 1,
				'tries' => 0,
			)
		);
		// Note the member's own loose Listora uploads now: core hands every post of theirs, files too, to the
		// reassign user right after this hook, and the job finds them by these ids, not by author.
		$state['uploads'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $state['uploads'] ?? array() ) ), self::own_uploads( $user_id ) ) ) );
		if ( empty( $state['request'] ) && ! $state['uploads'] && ! self::has_data( $user_id, (string) $state['email'] ) ) {
			return;
		}
		update_option( $key, $state, false );
		if ( ! self::queue_at( time(), $user_id ) ) {
			self::purge_now( $user_id, (bool) $state['delete'], (string) $state['email'] );
		}
	}

	/**
	 * One page of a member's job; queues the next page when it ends, so a member never has more than one job waiting.
	 * Before the page it queues a retry of itself (5, 10, then 20 minutes out) that a finished page cancels. After three
	 * tries, or more than MAX_PAGES pages, the job gives up. For a member's own deletion the first pages hide their
	 * listings, then the job waits for the end of the wait; its last page deletes the account and completes the request,
	 * and only then forgets the job, so an account WordPress did not delete stays paused with its retry queued.
	 *
	 * @param int $user_id The member (the account may already be gone).
	 * @param int $blog_id Site the data is on.
	 * @return void
	 */
	public static function run_erase_job( $user_id, $blog_id = 0 ): void {
		$user_id  = (int) $user_id;
		$blog_id  = (int) $blog_id;
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			self::run_erase_step( $user_id );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The body of run_erase_job(), on the right site.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function run_erase_step( int $user_id ): void {
		$key   = self::erase_key( $user_id );
		$state = get_option( $key );
		if ( ! is_array( $state ) || ! isset( $state['page'] ) ) {
			return; // Cancelled or finished.
		}
		if ( 'restore' === ( $state['kind'] ?? '' ) ) {
			self::restore_step( $user_id, $state );
			return;
		}
		$request_id = (int) $state['request'];
		$waiting    = false;

		if ( $request_id && get_userdata( $user_id ) ) {
			$after = self::delete_after( $user_id );
			if ( ! $after ) {
				delete_option( $key ); // Cancelled.
				return;
			}
			// Completed by Tools > Erase Personal Data during the wait is still their deletion: it goes on to the end.
			if ( ! self::member_to_delete( $request_id, $user_id, false, true ) ) {
				// Withdrawn, or no longer this member's own request: nothing is deleted, and the
				// account must not stay paused with no job to end it.
				delete_option( $key );
				self::unpause( $user_id );
				wb_listora_log( "The account deletion of user {$user_id} was dropped: request {$request_id} is no longer their confirmed Delete my account request. The account is unpaused and nothing was deleted." );
				return;
			}
			$waiting = time() < $after;
			if ( $waiting && ! empty( $state['hidden'] ) ) {
				self::queue_at( $after, $user_id );
				return;
			}
			if ( ! $waiting && empty( $state['deleting'] ) ) {
				if ( ! self::claim_delete( $user_id ) ) {
					return;
				}
				$state['deleting'] = true;
			}
		}

		if ( (int) $state['tries'] >= self::STEP_TRIES ) {
			self::give_up( $user_id, sprintf( 'page %d failed %d times', (int) $state['page'], (int) $state['tries'] ) );
		}
		if ( (int) $state['page'] > self::MAX_PAGES ) {
			self::give_up( $user_id, sprintf( 'still finding rows after %d pages', self::MAX_PAGES ) );
		}
		++$state['tries'];
		update_option( $key, $state, false );
		self::queue_at( time() + self::RETRY_AFTER * ( 2 ** ( (int) $state['tries'] - 1 ) ), $user_id );

		/**
		 * Rows per table one page of the delete job clears (posts: a tenth, each takes its reviews and media with it).
		 *
		 * @since 2.3.1
		 *
		 * @param int $batch Rows. Default 100.
		 */
		$batch = max( 1, (int) apply_filters( 'wb_listora_account_delete_batch', 100 ) );

		if ( $waiting ) {
			// The pause, a page per run: hide the listings, then drop the member's reviews from every rating.
			// The pause is read fresh before each listing, so a Cancel in another request stops this page at once.
			$still  = static function () use ( $user_id ): bool {
				wp_cache_delete( $user_id, 'user_meta' );
				return self::is_paused( $user_id );
			};
			$tried  = 0;
			$hidden = Account_Manager::hide_listings( $user_id, self::content_post_types(), $batch, self::PAUSE_STATUSES, $still, $tried );
			if ( ! $still() ) {
				return; // Cancelled meanwhile: the Cancel queued the restore, which puts back what this page hid.
			}
			if ( 0 === $hidden && $tried > 0 ) {
				return; // A page that would not go offline is a failed step, not the end: its retry runs it again.
			}
			self::cancel_job( $user_id );
			$state['tries'] = 0;
			if ( 0 === $hidden ) {
				self::recompute_reviewed( $user_id );
				$state['hidden'] = true;
			}
			update_option( $key, $state, false );
			self::queue_at( $hidden ? time() + self::gap() : self::delete_after( $user_id ), $user_id );
			return;
		}

		$work = self::erase_pass( $user_id, (int) $state['page'], (bool) $state['delete'], $batch, (string) ( $state['email'] ?? '' ) );
		if ( $work < 0 ) {
			return; // A page that changed nothing failed: its retry runs it again, then the job stops and logs.
		}
		if ( 0 === $work && $request_id && ! self::finish_self_delete( $request_id, $user_id ) ) {
			return; // The retry queued above runs it again; the job and the pause stay.
		}

		self::cancel_job( $user_id ); // This page finished: drop its retry.
		if ( $work > 0 ) {
			$state          = (array) get_option( $key, array() ) + $state;
			$state['page']  = (int) $state['page'] + 1;
			$state['tries'] = 0;
			update_option( $key, $state, false );
			self::queue_at( time() + self::gap(), $user_id );
			return;
		}

		self::finish_erase( $user_id );
	}

	/**
	 * Seconds between two pages of the job.
	 *
	 * @return int
	 */
	private static function gap(): int {
		/**
		 * Seconds between two pages of the delete job, so it shares the scheduler with the rest of the site.
		 *
		 * @since 2.3.1
		 *
		 * @param int $gap Seconds. Default 5.
		 */
		return max( 0, (int) apply_filters( 'wb_listora_account_delete_gap', 5 ) );
	}

	/**
	 * One bounded slice of a member's erase.
	 *
	 * @param int  $uid      The member.
	 * @param int  $page     1-based page.
	 * @param bool $deleting The member's own deletion: delete reviews and posts instead of the owner's policy.
	 * @param int    $batch    Row cap per table.
	 * @param string $email    The member's email, for messages sent while signed out.
	 * @return int Rows touched; 0 means drained.
	 */
	private static function erase_pass( int $uid, int $page, bool $deleting, int $batch, string $email ): int {
		$work = Privacy_Eraser::erase_user_page( $uid, $batch, $deleting, 1 === $page );
		// The erasure map's account-deletion plan, a page per table: payments keep the row, detached and without the
		// billing name and email; Pro's tables are declared there too.
		$work += (int) array_sum( Account_Manager::run_erasure_map( $uid, 'on_account_deletion', $batch ) );
		// Messages the member sent, signed in or not, stay in the owner's inbox, from "Deleted account".
		$work += \WBListora\Core\Leads::anonymize_sender( $uid, $batch, $email );
		// Emails sent to them, or carrying their address, in the Email Log.
		$work += \WBListora\Workflow\Email_Log::erase_person( $email, $batch );

		$posts = $deleting ? self::remove_posts( $uid, max( 1, (int) ceil( $batch / 10 ) ) ) : 0;
		// Once the posts are gone, the uploads none of them holds any more; on every path, so a wp-admin delete
		// never leaves the member's loose uploads in the Media Library.
		$files = 0 === $posts ? self::remove_media( $uid, $batch ) : 0;
		$stuck = $posts < 0 || $files < 0;
		$work += max( 0, $posts ) + max( 0, $files );

		/**
		 * Filter the rows an extension erased for a departing member in this slice (at most `$batch` per table).
		 *
		 * @since 2.3.1
		 *
		 * @param int  $work     Rows touched so far.
		 * @param int  $uid      The member.
		 * @param int  $batch    Row cap per table.
		 * @param int  $page     1-based slice number.
		 * @param bool $deleting The member's own deletion.
		 */
		$work = (int) apply_filters( 'wb_listora_erase_user_pass', $work, $uid, $batch, $page, $deleting );
		return $stuck ? -1 : $work;
	}

	/**
	 * A page of the member's listings (and the post types Pro adds) for their own deletion: deleted with their reviews,
	 * photos and media by default, or trashed or handed to another user when the site says so.
	 *
	 * @param int $uid   The member.
	 * @param int $limit Posts this page; each takes its reviews and media with it (Listing_Data_Eraser).
	 * @return int Posts handled; -1 when a page was found and none of it could be handled.
	 */
	private static function remove_posts( int $uid, int $limit ): int {
		/**
		 * Filters what happens to a member's listings when they delete their own account. A listing they got through
		 * a claim is not theirs to take along: under `delete` and `trash` it goes back to its previous owner.
		 *
		 * - `delete`   - deleted for good with their reviews and media. Default since 2.3.1.
		 * - `trash`    - moved to the trash; WordPress empties it after its trash window. The 2.3.0 default.
		 * - `reassign` - given to the user in `wb_listora_account_deletion_reassign_user_id`. Listing text can still
		 *                carry the member's own details, so only for sites where listings are business records.
		 *
		 * @since 1.2.3
		 * @since 2.3.1 Default `delete`, applied a page at a time by the delete job.
		 *
		 * @param string $strategy One of `delete`, `trash`, `reassign`.
		 * @param int    $user_id  The member.
		 */
		$strategy = (string) apply_filters( 'wb_listora_account_deletion_listing_strategy', 'delete', $uid );
		$to       = 0;
		if ( 'reassign' === $strategy ) {
			/**
			 * Filters the user who inherits a departing member's listings under the `reassign` strategy.
			 *
			 * @since 1.2.3
			 *
			 * @param int $reassign_to User id; 0 or a missing user falls back to `trash`.
			 * @param int $user_id     The member.
			 */
			$to = (int) apply_filters( 'wb_listora_account_deletion_reassign_user_id', 0, $uid );
			if ( $to <= 0 || $to === $uid || ! get_userdata( $to ) ) {
				$strategy = 'trash';
			}
		}

		$done = 0;
		$ids  = self::authored_post_ids( $uid, $limit, 'trash' === $strategy );
		foreach ( $ids as $post_id ) {
			$back = 'reassign' === $strategy ? 0 : self::owner_before_claim( $post_id, $uid );
			if ( $back || 'reassign' === $strategy ) {
				// A listing the pause hid goes to its new owner as it was before the pause; one the member switched
				// off themselves (no marker) as a draft, never left deactivated under someone else.
				$prior = Account_Manager::prior_status( $post_id );
				$prior = '' !== $prior ? $prior : 'draft';
				$ok    = ! is_wp_error(
					wp_update_post(
						array_filter(
							array(
								'ID'          => $post_id,
								'post_author' => $back ? $back : $to,
								'post_status' => 'listora_deactivated' === get_post_status( $post_id ) ? $prior : '',
							)
						),
						true
					)
				);
				delete_post_meta( $post_id, Account_Manager::LISTING_PRIOR_STATUS_META );
				if ( $back && $ok ) {
					\WBListora\REST\Claims_Controller::reverse_approval( $post_id, $uid );
				}
			} elseif ( 'trash' === $strategy ) {
				$ok = (bool) wp_trash_post( $post_id );
			} else {
				$ok = (bool) wp_delete_post( $post_id, true );
			}
			$done += $ok ? 1 : 0;
		}
		return $ids && ! $done ? -1 : $done;
	}

	/**
	 * Who gets a claimed listing back when its claimant leaves: the member did not post it, the directory did.
	 *
	 * @param int $post_id Listing.
	 * @param int $uid     The departing member.
	 * @return int The owner before the claim, else the first administrator; 0 when it was not claimed.
	 */
	private static function owner_before_claim( int $post_id, int $uid ): int {
		if ( ! get_post_meta( $post_id, '_listora_is_claimed', true ) ) {
			return 0;
		}
		$owner = (int) get_post_meta( $post_id, \WBListora\REST\Claims_Controller::PRE_CLAIM_AUTHOR_META, true );
		return $owner > 0 && $owner !== $uid && get_userdata( $owner ) && ! self::is_paused( $owner ) ? $owner : self::first_admin_id();
	}

	/**
	 * Ids of the member's own Listora uploads no post holds: authored by them AND marked on upload (never the mark
	 * alone), unattached or attached to a post that is gone.
	 *
	 * @param int $uid   The member.
	 * @param int $limit Rows; 0 for all (the delete_user note, bounded by the member's own loose uploads).
	 * @return int[]
	 */
	private static function own_uploads( int $uid, int $limit = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no API selects orphaned uploads by marker; type_status_date and post_author indexes.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent WHERE p.post_type = 'attachment' AND p.post_author = %d AND ( p.post_parent = 0 OR parent.ID IS NULL ) AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key IN ( %s, %s ) ) ORDER BY p.ID ASC LIMIT %d", $uid, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, \WBListora\Plugin::MEMBER_MEDIA_META, $limit > 0 ? $limit : PHP_INT_MAX ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * A page of the files the member uploaded through Listora (listing, review and need photos, marked on upload) that
	 * no remaining post holds: deleted, or given to the first admin when something that stays still uses them. A file
	 * still attached to a remaining post (a trashed listing) stays with that post. The ids noted at delete_user go
	 * first (by then core may have handed them to another user); then any the member still authors.
	 *
	 * @param int $uid   The member.
	 * @param int $limit Files this page.
	 * @return int Files handled; -1 when a page was found and none of it could be handled.
	 */
	private static function remove_media( int $uid, int $limit ): int {
		$key   = self::erase_key( $uid );
		$state = get_option( $key );
		$noted = is_array( $state ) ? array_map( 'intval', (array) ( $state['uploads'] ?? array() ) ) : array();
		$ids   = $noted ? array_slice( $noted, 0, $limit ) : self::own_uploads( $uid, $limit );
		$admin = self::first_admin_id();
		$done  = 0;
		$kept  = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			// Gone already, or since attached to a post or unmarked: not this job's any more.
			if ( ! $post || 'attachment' !== $post->post_type || ( $post->post_parent && get_post( $post->post_parent ) )
				|| ( '' === (string) get_post_meta( $id, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, true ) && '' === (string) get_post_meta( $id, \WBListora\Plugin::MEMBER_MEDIA_META, true ) ) ) {
				++$done;
				continue;
			}
			if ( \WBListora\Core\Listing_Data_Eraser::attachment_used_elsewhere( $id, 0 ) ) {
				$ok = (int) $post->post_author !== $uid || ( $admin && ! is_wp_error(
					wp_update_post(
						array(
							'ID'          => $id,
							'post_author' => $admin,
						),
						true
					)
				) );
			} else {
				$ok = (bool) wp_delete_attachment( $id, true );
			}
			$done += $ok ? 1 : 0;
			if ( ! $ok ) {
				$kept[] = $id;
			}
		}
		if ( $noted ) {
			// Handled ids leave the list; a failed one stays at the front, so its page retries and then gives up.
			$state['uploads'] = array_merge( $kept, array_slice( $noted, $limit ) );
			update_option( $key, $state, false );
		}
		return $ids && ! $done ? -1 : $done;
	}

	/**
	 * Close an erase: forget the job.
	 *
	 * @param int $uid The member.
	 * @return void
	 */
	private static function finish_erase( int $uid ): void {
		delete_option( self::erase_key( $uid ) );
		\WBListora\Core\Cache::bump_dashboard();
	}

	/**
	 * The whole erase in this request, for a site where no scheduler accepts the job.
	 *
	 * @param int    $user_id  The departing user.
	 * @param bool   $deleting The member's own deletion.
	 * @param string $email    Their email.
	 * @return void
	 */
	private static function purge_now( int $user_id, bool $deleting, string $email ): void {
		/** This filter is documented in run_erase_step(). */
		$batch = max( 1, (int) apply_filters( 'wb_listora_account_delete_batch', 100 ) );
		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$work = self::erase_pass( $user_id, $page, $deleting, $batch, $email );
			if ( $work < 0 ) {
				self::log_unfinished( $user_id, sprintf( 'page %d changed nothing', $page ) );
			}
			if ( $work <= 0 ) {
				break;
			}
		}
		self::finish_erase( $user_id );
	}

	/**
	 * Other plugins' personal-data erasers a site added to `wb_listora_account_deletion_eraser_ids`, run before the
	 * account goes. Listora's own erasers are skipped: this job already cleared that data by user id.
	 *
	 * @param string $email The member's email.
	 * @return void
	 */
	private static function run_extra_erasers( string $email ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, read to find the registered erasers.
		$erasers = (array) apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$own     = array_values( array_filter( array_keys( $erasers ), static fn( $id ): bool => 0 === strpos( (string) $id, 'wb-listora' ) ) );

		/**
		 * Filters which registered personal-data erasers a member's own account deletion runs. Listora's own
		 * (`wb-listora*`) are cleared by the delete job; add another plugin's eraser id to run it too.
		 *
		 * @since 1.2.3
		 * @since 2.3.1 Only ids outside `wb-listora*` are run.
		 *
		 * @param string[] $ids   Eraser ids. Default: Listora's own.
		 * @param string   $email The member's email.
		 */
		$ids = array_diff( (array) apply_filters( 'wb_listora_account_deletion_eraser_ids', $own, $email ), $own );
		foreach ( $ids as $id ) {
			$callback = $erasers[ $id ]['callback'] ?? null;
			// A broken eraser that never says done stops at 50 pages.
			for ( $page = 1; is_callable( $callback ) && $page <= 50; $page++ ) {
				$response = call_user_func( $callback, $email, $page );
				if ( ! is_array( $response ) || ! empty( $response['done'] ) ) {
					break;
				}
			}
		}
	}

	/**
	 * The last step of a member's own deletion: their data is gone, so delete the account on this site (never an
	 * administrator), handing any other site content to the first admin, and complete the request.
	 *
	 * @param int $request_id The user_request post.
	 * @param int $user_id    The member.
	 * @return bool False when the account is still there: the caller keeps the job, its retry and the pause.
	 */
	private static function finish_self_delete( int $request_id, int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( $user ) {
			if ( user_can( $user, 'manage_options' ) ) {
				self::log_unfinished( $user_id, 'an administrator is never deleted this way' );
				return false;
			}
			$email = (string) $user->user_email;

			/** This action is documented in includes/privacy/class-account-manager.php (2.3.0 and earlier). */
			do_action( 'wb_listora_before_account_deleted', $user_id, $email );
			self::run_extra_erasers( $email );
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			// Site content outside Listora (a staff member's posts, pages, products) goes to the first admin.
			$admin = self::first_admin_id();
			if ( ! $admin ) {
				self::log_unfinished( $user_id, 'no administrator to hand the site content to' );
				return false;
			}
			// Single site: the account goes. Multisite: the member leaves this site only.
			if ( ! wp_delete_user( $user_id, $admin ) ) {
				self::log_unfinished( $user_id, 'WordPress did not delete the account' );
				return false;
			}
			delete_user_option( $user_id, self::PAUSE_OPTION ); // Multisite: the account lives on elsewhere, unpaused.
			self::$paused_memo = null;

			/**
			 * Fires after a member's own account deletion finished; the account is gone.
			 *
			 * @since 1.2.3
			 *
			 * @param int    $user_id The deleted user's ID.
			 * @param string $email   The deleted user's email.
			 */
			do_action( 'wb_listora_account_deleted', $user_id, $email );
		}
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			if ( ! function_exists( '_wp_privacy_completed_request' ) ) {
				require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
			}
			_wp_privacy_completed_request( $request_id );
		}
		return true;
	}

	/**
	 * A page of the members paused for deletion, soonest first, for the owner's Account deletions screen.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows.
	 * @return array{ids: int[], total: int}
	 */
	public static function paused_members( int $offset, int $limit ): array {
		global $wpdb;
		$key = $wpdb->get_blog_prefix() . self::PAUSE_OPTION;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed meta_key reads, one page.
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s ORDER BY CAST( meta_value AS UNSIGNED ) ASC, user_id ASC LIMIT %d OFFSET %d", $key, $limit, $offset ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s", $key ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return array(
			'ids'   => array_map( 'intval', (array) $ids ),
			'total' => $total,
		);
	}

	/**
	 * Cancel deletion from the member's account page (their own) or the owner's Account deletions screen (anyone's),
	 * then back to the page it came from.
	 *
	 * @return void
	 */
	public static function handle_cancel_post(): void {
		$user_id = isset( $_REQUEST['user_id'] ) ? absint( $_REQUEST['user_id'] ) : get_current_user_id(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked next, per member.
		check_admin_referer( 'wb_listora_cancel_account_deletion_' . $user_id );
		if ( get_current_user_id() !== $user_id && ! current_user_can( 'manage_listora_settings' ) ) {
			wp_die( esc_html__( 'You can only cancel your own account deletion.', 'wb-listora' ), 403 );
		}
		$result = self::cancel_account_deletion( $user_id );
		$back   = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'listora_deletion', is_wp_error( $result ) ? 'not_cancelled' : 'cancelled', remove_query_arg( 'listora_deletion', $back ) ) );
		exit;
	}

	/**
	 * The link that cancels a member's deletion through handle_cancel_post().
	 *
	 * @param int $user_id The member.
	 * @return string
	 */
	public static function cancel_url( int $user_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'wb_listora_cancel_account_deletion',
					'user_id' => $user_id,
				),
				admin_url( 'admin-post.php' )
			),
			'wb_listora_cancel_account_deletion_' . $user_id
		);
	}
}
