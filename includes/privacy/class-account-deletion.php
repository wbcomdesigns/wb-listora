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

	/** Option prefix of one member's job state. */
	private const JOB_PREFIX = 'wb_listora_erase_';

	/** Tries per page before the job stops and logs; a failed page runs again after 5, 10, then 20 minutes. */
	private const STEP_TRIES = 3;

	/** Seconds before the first retry of a page; doubles per try. */
	private const RETRY_AFTER = 300;

	/**
	 * Paused member ids on this site, memoised per request.
	 *
	 * @var int[]|null
	 */
	private static ?array $paused_memo = null;

	/**
	 * The Action Scheduler action running now (0 outside a run), so a stuck job logs on it.
	 *
	 * @var int
	 */
	private static int $action_id = 0;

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
		add_action( 'action_scheduler_before_execute', array( __CLASS__, 'track_action' ) );
		add_action( 'action_scheduler_after_execute', array( __CLASS__, 'untrack_action' ) );
		add_action( 'action_scheduler_failed_execution', array( __CLASS__, 'untrack_action' ) );

		// The member confirms from the core email, after core marked the request confirmed (priority 10).
		add_action( 'user_request_action_confirmed', array( __CLASS__, 'start_wait' ), 20 );
		add_action( 'profile_update', array( __CLASS__, 'drop_pending_on_email_change' ), 10, 2 );
		add_filter( 'user_request_action_email_content', array( __CLASS__, 'request_email_note' ), 10, 2 );
		add_filter( 'user_request_action_confirmed_message', array( __CLASS__, 'confirmed_message' ), 10, 2 );
	}

	/**
	 * File (or reuse) the WordPress erasure request for a member deleting their own account, and email the link.
	 *
	 * @param \WP_User $user The member; the caller has checked who they are.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool}|\WP_Error
	 */
	public static function request_account_deletion( \WP_User $user ) {
		$request_id = self::open_request_id( $user );
		$open       = $request_id ? wp_get_user_request( $request_id ) : null;
		if ( $open && 'request-pending' === $open->status && strtolower( (string) $open->email ) !== strtolower( (string) $user->user_email ) ) {
			// An unconfirmed request for an address the member no longer uses: its link went there. File a new one.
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
			$update = array( 'ID' => $request_id );
			if ( ! $was_own ) {
				$data[ self::APP_DELETE_FLAG ]  = true;
				$data[ self::REQUEST_USER_KEY ] = (int) $user->ID;
				$update['post_content']         = (string) wp_json_encode( $data );
			}
			if ( 'request-confirmed' === get_post_status( $request_id ) ) {
				// Confirmed for another purpose (an owner-run erasure): not consent to this. Ask again.
				$update['post_status'] = 'request-pending';
			}
			if ( count( $update ) > 1 ) {
				wp_update_post( $update );
			}
		}

		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return self::deletion_status( (int) $user->ID );
	}

	/**
	 * Where a member's own deletion stands.
	 *
	 * @param int $user_id The member.
	 * @return array{status:string,request_id:int,delete_after:int,can_cancel:bool} status: none, pending (email not
	 *     confirmed), scheduled (paused until delete_after, UTC) or deleting (started; no way back).
	 */
	public static function deletion_status( int $user_id ): array {
		$user       = get_userdata( $user_id );
		$stored     = (int) ( ( (array) get_option( self::erase_key( $user_id ), array() ) )['request'] ?? 0 );
		$request_id = $stored && self::member_to_delete( $stored, $user_id ) ? $stored : ( $user ? self::open_request_id( $user, true ) : 0 );
		$after      = self::delete_after( $user_id );
		$status     = 'none';
		if ( $after ) {
			$status = time() < $after ? 'scheduled' : 'deleting';
		} elseif ( $request_id && 'request-pending' === get_post_status( $request_id ) ) {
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
		$state = self::deletion_status( $user_id );
		if ( ! $state['can_cancel'] ) {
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
		if ( $state['request_id'] ) {
			wp_delete_post( $state['request_id'], true );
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
		if ( ! $user || self::delete_after( (int) $user->ID ) ) {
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
		update_user_option( $user_id, self::PAUSE_OPTION, $after );
		self::$paused_memo = null;
		self::hide_content( $user_id );

		update_option(
			self::erase_key( $user_id ),
			array(
				'request' => $request_id,
				'delete'  => true,
				'page'    => 1,
				'tries'   => 0,
			),
			false
		);
		if ( ! self::queue_at( $after, $user_id ) ) {
			self::log_unfinished( $user_id, 'the delete job could not be queued' );
		}

		wp_mail(
			(string) $user->user_email,
			sprintf(
				/* translators: 1: site name, 2: date. */
				__( '[%1$s] Your account will be deleted on %2$s', 'wb-listora' ),
				wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
				self::date( $after )
			),
			self::wait_notice( $after )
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
		return __( 'Your account is waiting to be deleted, so it can\'t post or change anything. Choose Cancel deletion under Manage account in the app to use it again.', 'wb-listora' );
	}

	/**
	 * Take the member's listings (and the extra post types Pro adds) out of the directory and drop their reviews from
	 * every rating, until Cancel or the delete. Reuses deactivation's reversible hide.
	 *
	 * @param int $user_id The member.
	 * @return void
	 */
	private static function hide_content( int $user_id ): void {
		Account_Manager::hide_listings( $user_id, self::content_post_types() );
		self::recompute_reviewed( $user_id );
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
		// A member who had also deactivated their account keeps that: reactivating restores the listings.
		if ( ! wb_listora_is_account_deactivated( $user_id ) ) {
			Account_Manager::restore_listings( $user_id, self::content_post_types() );
		}
		self::recompute_reviewed( $user_id );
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
		$kept = __( 'Payment records are kept for accounting, without your name or email. Messages you sent to listing owners stay with them, from a deleted account.', 'wb-listora' );
		if ( $after ) {
			/* translators: %s: date. */
			return sprintf( __( 'Your account will be deleted on %s, with everything you posted: your listings, reviews and their star ratings, photos, saved listings, claims and reports.', 'wb-listora' ), self::date( $after ) )
				. ' ' . $kept . ' '
				. __( 'Until then it is paused: you can\'t post, and others can\'t see your listings, reviews or profile. Changed your mind? Open the app and choose Cancel deletion under Manage account before that date.', 'wb-listora' );
		}
		$days = max( 1, (int) round( (int) apply_filters( 'wb_listora_account_delete_wait', WEEK_IN_SECONDS, 0 ) / DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- documented in start_wait().
		/* translators: %d: number of days. */
		return sprintf( _n( 'After you confirm, your account is paused and deleted %d day later, with everything you posted: your listings, reviews and their star ratings, photos, saved listings, claims and reports.', 'After you confirm, your account is paused and deleted %d days later, with everything you posted: your listings, reviews and their star ratings, photos, saved listings, claims and reports.', $days, 'wb-listora' ), $days )
			. ' ' . $kept . ' '
			. __( 'You can cancel any time before then under Manage account in the app.', 'wb-listora' );
	}

	/**
	 * A date in the site's time zone, through the one formatter.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	private static function date( int $timestamp ): string {
		return wb_listora_date_label( $timestamp );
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
		// Request data is JSON in post_content; user_request posts are few, and the exact id is checked below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no API finds a request by its data.
		$own   = $uid ? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'user_request' AND post_name = 'remove_personal_data' AND post_status IN ('request-pending','request-confirmed') AND post_content LIKE %s ORDER BY ID DESC LIMIT 10", '%' . $wpdb->esc_like( '"' . self::REQUEST_USER_KEY . '":' . $uid ) . '%' ) ) : array();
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
	 * When a member's email changes, drop their unconfirmed "Delete my account" requests: the link went to the old
	 * address. A confirmed one stays (matched by user id).
	 *
	 * @param int      $user_id  The member.
	 * @param \WP_User $old_data The user before the change.
	 * @return void
	 */
	public static function drop_pending_on_email_change( $user_id, $old_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old_data instanceof \WP_User || strtolower( (string) $old_data->user_email ) === strtolower( (string) $user->user_email ) ) {
			return;
		}
		$old             = clone $user;
		$old->user_email = $old_data->user_email;
		for ( $i = 0; $i < 10; $i++ ) {
			$request_id = self::open_request_id( $old, true );
			if ( ! $request_id || 'request-pending' !== get_post_status( $request_id ) ) {
				return;
			}
			wp_delete_post( $request_id, true );
		}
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
	private static function member_to_delete( int $request_id, int $expect_user = 0, bool $same_email = false ): ?\WP_User {
		$request = wp_get_user_request( $request_id );
		if ( ! $request || 'remove_personal_data' !== $request->action_name || 'request-confirmed' !== $request->status || empty( $request->request_data[ self::APP_DELETE_FLAG ] ) ) {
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
		$message = "Deleting the data of user {$user_id} stopped: {$why}. Finish it in Tools > Erase Personal Data, then delete the user in Users.";
		// Shown in Tools > Scheduled Actions without WP_DEBUG; outside a run, the plugin log only.
		if ( self::$action_id && class_exists( '\ActionScheduler_Logger' ) ) {
			\ActionScheduler_Logger::instance()->log( self::$action_id, $message );
		}
		wb_listora_log( $message );
	}

	/**
	 * Remembers the action Action Scheduler is about to run.
	 *
	 * @param int|string $action_id Action id.
	 * @return void
	 */
	public static function track_action( $action_id ): void {
		self::$action_id = (int) $action_id;
	}

	/**
	 * Forgets it once the run ends.
	 *
	 * @return void
	 */
	public static function untrack_action(): void {
		self::$action_id = 0;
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
	 * @param int $uid The member.
	 * @return bool
	 */
	private static function has_data( int $uid ): bool {
		global $wpdb;
		$checks = array(
			array( 'reviews', 'user_id', '' ),
			array( 'favorites', 'user_id', '' ),
			array( 'claims', 'user_id', '' ),
			array( 'leads', 'sender_id', '' ),
		);
		// Map tables this job deletes or anonymises: a row still to delete, or one not anonymised yet.
		foreach ( wb_listora_get_erasure_map() as $key => $entry ) {
			$plan = (array) ( $entry['on_account_deletion'] ?? array() );
			if ( 'account_eraser' !== ( $plan['handled_by'] ?? '' ) || ! in_array( $plan['strategy'] ?? '', array( 'delete', 'anonymize' ), true ) ) {
				continue;
			}
			$extra = '';
			if ( 'anonymize' === $plan['strategy'] ) {
				$same = array();
				foreach ( (array) ( $plan['columns'] ?? array() ) as $c => $value ) {
					if ( preg_match( '/^[A-Za-z0-9_]+$/', (string) $c ) ) {
						$same[] = $wpdb->prepare( "{$c} <=> " . ( is_int( $value ) ? '%d' : '%s' ), $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- validated identifier.
					}
				}
				if ( ! $same ) {
					continue;
				}
				$extra = ' AND NOT ( ' . implode( ' AND ', $same ) . ' )';
			}
			$checks[] = array( (string) ( $entry['table'] ?? $key ), (string) ( ( (array) ( $entry['user_columns'] ?? array( 'user_id' ) ) )[0] ?? 'user_id' ), $extra );
		}
		foreach ( $checks as [ $short, $col, $extra ] ) {
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $short . $col ) ) {
				continue;
			}
			$table = self::table( $short );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table probe.
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated identifiers.
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE {$col} = %d{$extra} LIMIT 1", $uid ) ) ) {
				return true;
			}
		}
		if ( Privacy_Eraser::has_reports( $uid ) ) {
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
		$state = is_array( $state ) ? $state : array();
		// Keep the request and the delete choice of a deletion already waiting, but count pages and failures afresh.
		$state = array_merge(
			array(
				'request' => 0,
				'delete'  => false,
			),
			$state,
			array(
				'page'  => 1,
				'tries' => 0,
			)
		);
		if ( empty( $state['request'] ) && ! self::has_data( $user_id ) ) {
			return;
		}
		update_option( $key, $state, false );
		if ( ! self::queue_at( time(), $user_id ) ) {
			self::purge_now( $user_id, (bool) $state['delete'] );
		}
	}

	/**
	 * One page of a member's job; queues the next page when it ends, so a member never has more than one job waiting.
	 * Before the page it queues a retry of itself (5, 10, then 20 minutes out) that a finished page cancels. After three
	 * tries the job stops and logs. For a member's own deletion the job first checks the account is still paused and the
	 * wait is over; its last page deletes the account and completes the request.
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
		$request_id = (int) $state['request'];

		if ( $request_id && get_userdata( $user_id ) ) {
			$after = self::delete_after( $user_id );
			if ( ! $after ) {
				delete_option( $key ); // Cancelled.
				return;
			}
			if ( ! self::member_to_delete( $request_id, $user_id ) ) {
				// Withdrawn, completed elsewhere, or no longer this member's own request: nothing is deleted, and the
				// account must not stay paused with no job to end it.
				delete_option( $key );
				self::unpause( $user_id );
				wb_listora_log( "The account deletion of user {$user_id} was dropped: request {$request_id} is no longer their confirmed Delete my account request. The account is unpaused and nothing was deleted." );
				return;
			}
			if ( time() < $after ) {
				self::queue_at( $after, $user_id );
				return;
			}
		}

		if ( (int) $state['tries'] >= self::STEP_TRIES ) {
			self::log_unfinished( $user_id, sprintf( 'page %d failed %d times', (int) $state['page'], (int) $state['tries'] ) );
			return;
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
		$work  = self::erase_pass( $user_id, (int) $state['page'], (bool) $state['delete'], $batch );

		self::cancel_job( $user_id ); // This page finished: drop its retry.
		if ( $work > 0 ) {
			$state          = (array) get_option( $key, array() ) + $state;
			$state['page']  = (int) $state['page'] + 1;
			$state['tries'] = 0;
			update_option( $key, $state, false );

			/**
			 * Seconds between two pages of the delete job, so it shares the scheduler with the rest of the site.
			 *
			 * @since 2.3.1
			 *
			 * @param int $gap Seconds. Default 5.
			 */
			self::queue_at( time() + max( 0, (int) apply_filters( 'wb_listora_account_delete_gap', 5 ) ), $user_id );
			return;
		}

		self::finish_erase( $user_id );
		if ( $request_id ) {
			self::finish_self_delete( $request_id, $user_id );
		}
	}

	/**
	 * One bounded slice of a member's erase.
	 *
	 * @param int  $uid      The member.
	 * @param int  $page     1-based page.
	 * @param bool $deleting The member's own deletion: delete reviews and posts instead of the owner's policy.
	 * @param int  $batch    Row cap per table.
	 * @return int Rows touched; 0 means drained.
	 */
	private static function erase_pass( int $uid, int $page, bool $deleting, int $batch ): int {
		global $wpdb;
		$work = Privacy_Eraser::erase_user_page( $uid, $batch, $deleting, 1 === $page );
		// The erasure map's account-deletion plan, a page per table: payments keep the row and lose the billing name and
		// email; Pro's tables are declared there too.
		$work += (int) array_sum( Account_Manager::run_erasure_map( $uid, 'on_account_deletion', $batch ) );
		// Messages the member sent stay in the owner's inbox, from "Deleted account".
		$work += \WBListora\Core\Leads::anonymize_sender( $uid, $batch );

		if ( $deleting ) {
			$work += self::remove_posts( $uid, max( 1, (int) ceil( $batch / 10 ) ) );
		}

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
		return (int) apply_filters( 'wb_listora_erase_user_pass', $work, $uid, $batch, $page, $deleting );
	}

	/**
	 * A page of the member's listings (and the post types Pro adds) for their own deletion: deleted with their reviews,
	 * photos and media by default, or trashed or handed to another user when the site says so.
	 *
	 * @param int $uid   The member.
	 * @param int $limit Posts this page; each takes its reviews and media with it (Listing_Data_Eraser).
	 * @return int Posts handled.
	 */
	private static function remove_posts( int $uid, int $limit ): int {
		/**
		 * Filters what happens to a member's listings when they delete their own account.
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
		foreach ( self::authored_post_ids( $uid, $limit, 'trash' === $strategy ) as $post_id ) {
			if ( 'reassign' === $strategy ) {
				$ok = ! is_wp_error(
					wp_update_post(
						array(
							'ID'          => $post_id,
							'post_author' => $to,
						),
						true
					)
				);
			} elseif ( 'trash' === $strategy ) {
				$ok = (bool) wp_trash_post( $post_id );
			} else {
				$ok = (bool) wp_delete_post( $post_id, true );
			}
			$done += $ok ? 1 : 0;
		}
		return $done;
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
	 * @param int  $user_id  The departing user.
	 * @param bool $deleting The member's own deletion.
	 * @return void
	 */
	private static function purge_now( int $user_id, bool $deleting ): void {
		/** This filter is documented in run_erase_step(). */
		$batch = max( 1, (int) apply_filters( 'wb_listora_account_delete_batch', 100 ) );
		for ( $page = 1; $page <= 100000; $page++ ) {
			if ( 0 === self::erase_pass( $user_id, $page, $deleting, $batch ) ) {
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
	 * administrator) and complete the request.
	 *
	 * @param int $request_id The user_request post.
	 * @param int $user_id    The member.
	 * @return void
	 */
	private static function finish_self_delete( int $request_id, int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( $user ) {
			if ( user_can( $user, 'manage_options' ) ) {
				self::log_unfinished( $user_id, 'an administrator is never deleted this way' );
				return;
			}
			$email = (string) $user->user_email;

			/** This action is documented in includes/privacy/class-account-manager.php (2.3.0 and earlier). */
			do_action( 'wb_listora_before_account_deleted', $user_id, $email );
			self::run_extra_erasers( $email );
			self::unpause( $user_id );
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			// Site content outside Listora (a staff member's posts, pages, products) goes to the first admin.
			$admin = get_users(
				array(
					'role'    => 'administrator',
					'number'  => 1,
					'orderby' => 'ID',
					'fields'  => 'ID',
				)
			);
			if ( ! $admin ) {
				self::log_unfinished( $user_id, 'no administrator to hand the site content to' );
				return;
			}
			// Single site: the account goes. Multisite: the member leaves this site only.
			if ( ! wp_delete_user( $user_id, (int) $admin[0] ) ) {
				self::log_unfinished( $user_id, 'WordPress did not delete the account' );
				return;
			}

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
	}
}
