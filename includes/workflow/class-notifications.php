<?php
/**
 * Notifications — email notifications for listing lifecycle events.
 *
 * @package WBListora\Workflow
 */

namespace WBListora\Workflow;

defined( 'ABSPATH' ) || exit;

/**
 * Handles email notification events for all listing lifecycle actions.
 */
class Notifications {

	/**
	 * Option that held the email log before 1.9.0. The log now lives in the
	 * email_log table (Email_Log); the 1.9.0 migration imports and deletes
	 * this option.
	 *
	 * @var string
	 */
	const LOG_OPTION_KEY = 'wb_listora_notification_log';

	/**
	 * Option key holding the retention policy (days). 0 = lifetime.
	 *
	 * Why default 7 days: email logs are diagnostic noise after a week —
	 * an admin investigating a delivery issue typically catches it within
	 * a day or two of the user report. Beyond that the rows are dead
	 * weight in wp_options. Site owners with compliance/audit needs can
	 * raise to 15 / 30 or set 0 (lifetime) on the Email Log page.
	 *
	 * @var string
	 */
	const RETENTION_OPTION_KEY = 'wb_listora_notification_log_retention_days';

	/**
	 * Default retention window if the option is unset.
	 *
	 * @var int
	 */
	const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * Allowed retention windows surfaced in the Email Log dropdown.
	 *
	 * @return array<int, string> Days => label.
	 */
	public static function retention_choices(): array {
		// 90 days by default: long enough to answer
		// "did they get the email?" about last month, short enough that full
		// bodies do not pile up for years. 15 stays for sites that chose it.
		return array(
			7   => __( '7 days', 'wb-listora' ),
			15  => __( '15 days', 'wb-listora' ),
			30  => __( '30 days', 'wb-listora' ),
			90  => __( '90 days (default)', 'wb-listora' ),
			365 => __( '1 year', 'wb-listora' ),
			0   => __( 'Forever', 'wb-listora' ),
		);
	}

	/**
	 * Resolve the active retention window in days. Sanitizes to one of the
	 * choices above; falls back to the default for invalid stored values.
	 *
	 * @return int 0 (lifetime) or one of 7/15/30.
	 */
	public static function get_retention_days(): int {
		$raw = (int) get_option( self::RETENTION_OPTION_KEY, self::DEFAULT_RETENTION_DAYS );
		return array_key_exists( $raw, self::retention_choices() ) ? $raw : self::DEFAULT_RETENTION_DAYS;
	}

	/**
	 * Hook name fired by Action Scheduler / WP-Cron for the daily prune.
	 *
	 * @var string
	 */
	const PRUNE_HOOK = 'wb_listora_prune_email_log';

	/**
	 * Helpful-vote counts that mail the review author. The vote endpoint fires
	 * wb_listora_review_helpful_milestone only at these counts.
	 */
	const HELPFUL_MILESTONES = array( 1, 5, 10, 25, 50, 100 );

	/**
	 * Constructor — hook into all notification events.
	 */
	public function __construct() {
		// Daily retention-prune cron listener. Hook lives here (not in
		// activator) so a temporary deactivation + reactivation doesn't lose
		// the listener — class is constructed on every request.
		add_action( self::PRUNE_HOOK, array( __CLASS__, 'prune_log' ) );

		// Register the public one-click unsubscribe REST route. Hooked on the
		// `wb_listora_rest_api_init` extension point (fired after core routes
		// in Plugin::register_rest_routes) so the email opt-out endpoint is
		// owned here alongside the email pipeline that emits its links —
		// rather than coupling the Plugin bootstrap to the unsubscribe feature.
		add_action(
			'wb_listora_rest_api_init',
			static function (): void {
				( new \WBListora\REST\Unsubscribe_Controller() )->register_routes();
			}
		);

		// Schedule the daily prune (idempotent).
		// Notifications is constructed at init@15 (via Plugin::init_workflow).
		// Registering at default priority 10 means the slot has already passed
		// this request, AND on subsequent requests the constructor re-registers
		// before init@10 fires — but Action Scheduler's data store isn't ready
		// at init@10 (init@1 is its earliest reliable point). Defer to
		// `action_scheduler_init` so we register after AS is ready; if AS is
		// unavailable (Free without bundled AS) fall back to init@20 so we
		// still beat WP-Cron's own scheduling pass.

		// Register the retention option so it persists via WP Settings API.
		add_action(
			'admin_init',
			static function (): void {
				register_setting(
					'wb_listora_settings_group',
					self::RETENTION_OPTION_KEY,
					array(
						'type'              => 'integer',
						'sanitize_callback' => static function ( $value ): int {
							$value = (int) $value;
							return array_key_exists( $value, self::retention_choices() ) ? $value : self::DEFAULT_RETENTION_DAYS;
						},
						'default'           => self::DEFAULT_RETENTION_DAYS,
					)
				);
			}
		);

		// Listing submitted. 4 args (post_id, status, request, context).
		// Context is empty for user-driven submissions and carries
		// `['source' => 'migration', ...]` for bulk-importer fires —
		// we gate on that in the handler to avoid emailing vendors for
		// every legacy listing imported from a competitor plugin.
		add_action( 'wb_listora_listing_submitted', array( $this, 'listing_submitted' ), 10, 4 );

		// Listing status changes — ride the canonical
		// `wb_listora_listing_status_changed` hook fired by Search_Indexer
		// from `transition_post_status`. The previous setup hooked invented
		// names (`wb_listora_listing_publish`, `wb_listora_listing_listora_rejected`,
		// `wb_listora_listing_listora_expired`) that nothing fired —
		// approval/rejection/expiration emails were silently broken.
		add_action( 'wb_listora_listing_status_changed', array( $this, 'on_listing_status_changed' ), 10, 3 );

		// Expiration warnings.
		add_action( 'wb_listora_listing_expiring', array( $this, 'listing_expiring_soon' ), 10, 2 );

		// Listing renewed.
		add_action( 'wb_listora_listing_renewed', array( $this, 'listing_renewed' ), 10, 1 );

		// Listing pending admin review.
		add_action( 'wb_listora_listing_pending_admin', array( $this, 'listing_pending_admin' ), 10, 1 );
		add_action( 'wb_listora_listing_reported', array( $this, 'listing_reported' ), 10, 3 );
		add_action( 'wb_listora_member_reported', array( $this, 'member_reported' ), 10, 3 );
		add_action( 'wb_listora_after_contact_form_submit', array( $this, 'lead_received' ), 10, 2 );
		add_filter( 'wb_listora_send_lead_reply', array( $this, 'lead_reply' ), 10, 4 );
		add_action( 'wb_listora_weekly_summary_due', array( $this, 'weekly_summary' ), 10, 2 );

		// Reviews. Submission only notifies immediately when auto-approve made
		// the review live on the spot; a pending one waits for the moderation
		// approval hook.
		add_action( 'wb_listora_review_submitted', array( $this, 'review_received' ), 10, 3 );
		add_action( 'wb_listora_review_status_changed', array( $this, 'review_approved_notify' ), 10, 3 );
		add_action( 'wb_listora_review_submitted', array( $this, 'review_pending' ), 10, 2 );
		add_action( 'wb_listora_review_status_changed', array( $this, 'review_status_pending' ), 10, 3 );
		add_action( 'wb_listora_review_reply', array( $this, 'review_reply' ), 10, 1 );

		// Review helpful milestone.
		add_action( 'wb_listora_review_helpful_milestone', array( $this, 'review_helpful_milestone' ), 10, 2 );

		// Claims.
		add_action( 'wb_listora_claim_submitted', array( $this, 'claim_submitted' ), 10, 3 );
		add_action( 'wb_listora_claim_approved', array( $this, 'claim_approved' ), 10, 3 );
		add_action( 'wb_listora_claim_rejected', array( $this, 'claim_rejected' ), 10, 2 );

		// Draft reminder.
		add_action( 'wb_listora_draft_reminder', array( $this, 'draft_reminder' ), 10, 1 );

		// Review reminder — nudge the owner to reply to reviews still awaiting
		// a response. Fired per listing by Expiration_Cron's bounded sweep.
		add_action( 'wb_listora_review_reminder', array( $this, 'review_reminder' ), 10, 2 );

		// Email verification — sent to guest submitter when verification is required.
		add_action( 'wb_listora_listing_verify_email', array( $this, 'listing_verify_email' ), 10, 2 );
	}

	/**
	 * Listing verify email — send the token-gated verification link to a guest.
	 *
	 * Bypasses the per-user notification preference because verification is a
	 * mandatory step in the publishing flow. Still respects the admin global
	 * toggle for the event so a site that runs an entirely different
	 * verification scheme can disable it.
	 *
	 * @param int    $post_id Listing ID.
	 * @param string $token   Plaintext verification token.
	 */
	public function listing_verify_email( $post_id, $token ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		// Verification email bypasses the per-user pref (it's a transactional
		// blocker, not marketing) but still honours the admin global toggle.
		if ( ! wb_listora_notification_enabled( 'listing_verify_email' ) ) {
			return;
		}

		$expiry_hours = (int) wb_listora_get_setting( 'verification_link_expiry_hours', 24 );

		$this->send(
			$author->user_email,
			'listing_verify_email',
			array(
				'listing_title' => $post->post_title,
				'author_name'   => $author->display_name,
				'verify_url'    => Email_Verification::get_verify_url( $post_id, $token ),
				'expiry_hours'  => max( 1, min( 168, $expiry_hours ) ),
			)
		);
	}

	// ─── Listing Events ───

	/**
	 * Listing submitted — notify admin.
	 *
	 * @param int                   $post_id Listing post ID.
	 * @param string                $status  Resulting post status.
	 * @param \WP_REST_Request|null $request Submission request (may be synthetic).
	 * @param array<string, mixed>  $context Optional context (1.1.0+). When
	 *                                      `'migration' === ($context['source'] ?? '')`,
	 *                                      this handler short-circuits so bulk-
	 *                                      importer fires don't email the admin
	 *                                      for every legacy listing imported
	 *                                      from a competitor plugin.
	 */
	public function listing_submitted( $post_id, $status, $request, $context = array() ) {
		// Skip per-listing admin email when the fire originated from a
		// bulk migrator. Vendors who opted into the daily digest still
		// receive a digest entry — that's the Notification_Digest feature,
		// not this immediate-fire path.
		if ( is_array( $context ) && isset( $context['source'] ) && 'migration' === $context['source'] ) {
			return;
		}

		// A saved draft (the wizard autosaves one on every step) is not awaiting review.
		if ( 'draft' === $status ) {
			return;
		}

		$post  = get_post( $post_id );
		$admin = get_option( 'admin_email' );

		if ( ! $this->should_send( 'listing_submitted', 0, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$this->send(
			$admin,
			'listing_submitted',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => get_permalink( $post_id ),
				'author_name'   => get_the_author_meta( 'display_name', $post->post_author ),
				'status'        => $status,
				'admin_url'     => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
			)
		);
	}

	/**
	 * Canonical listing-status-change dispatcher.
	 *
	 * Fired once per actual transition by Search_Indexer::on_status_change.
	 * Branches by `$new_status` to the per-event handler. The 1-arg
	 * `wb_listora_listing_expired` hook (expiration cron) is NOT routed here.
	 *
	 * @param int    $post_id    Listing post ID.
	 * @param string $new_status New post status.
	 * @param string $old        Previous post status.
	 */
	public function on_listing_status_changed( $post_id, $new_status, $old ) {
		switch ( $new_status ) {
			case 'publish':
				$this->listing_approved( $post_id, $old );
				break;
			case 'listora_rejected':
				$this->listing_rejected( $post_id, $old );
				break;
			case 'listora_expired':
				$this->listing_expired( $post_id, $old );
				break;
		}
	}

	/**
	 * Listing approved — notify author.
	 */
	public function listing_approved( $post_id, $old_status ) {
		// `listora_payment` is included so a listing that was paused awaiting
		// credits and then activates (payment status -> publish) still sends
		// the approval email.
		if ( ! in_array( $old_status, array( 'pending', 'listora_rejected', 'listora_expired', 'draft', 'listora_payment' ), true ) ) {
			return;
		}

		$post   = get_post( $post_id );
		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		if ( ! $this->should_send( 'listing_approved', $author->ID, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$this->send(
			$author->user_email,
			'listing_approved',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => get_permalink( $post_id ),
				'author_name'   => $author->display_name,
				// Canonical Listora dashboard (e.g. /my-listings/), not a raw
				// /dashboard/ slug that may be a different plugin's page or 404.
				// Matches the claim/expired emails in this class.
				'dashboard_url' => wb_listora_get_dashboard_url( 'listings' ),
				// A draft, a paid listing or a renewed one went live without anybody approving it.
				'was_reviewed'  => in_array( $old_status, array( 'pending', 'listora_rejected' ), true ),
			)
		);
	}

	/**
	 * Listing rejected — notify author.
	 */
	public function listing_rejected( $post_id, $old_status ) {
		$post   = get_post( $post_id );
		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		if ( ! $this->should_send( 'listing_rejected', $author->ID, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$reason = get_post_meta( $post_id, '_listora_rejection_reason', true );

		$this->send(
			$author->user_email,
			'listing_rejected',
			array(
				'listing_title'    => $post->post_title,
				'author_name'      => $author->display_name,
				'rejection_reason' => $reason ?: __( 'No reason provided.', 'wb-listora' ),
				'rejection_note'   => Status_Manager::rejection_note( (int) $post_id ),
				'edit_url'         => add_query_arg( 'edit', (int) $post_id, wb_listora_get_submit_url() ),
			)
		);
	}

	/**
	 * The dashboard link that opens the renew dialog; empty when the listing
	 * cannot be renewed (an event or a job ends on its own date), so the
	 * emails drop their Renew button instead of sending the owner to a refusal.
	 *
	 * @param int $post_id Listing ID.
	 * @return string
	 */
	private function renew_url( $post_id ) {
		if ( ! wb_listora_feature_enabled( 'renewal' ) || ! Status_Manager::renewable( $post_id ) ) {
			return '';
		}
		return add_query_arg(
			array(
				'listora-tab' => 'listings',
				'renew'       => $post_id,
			),
			wb_listora_get_dashboard_url( 'listings' )
		);
	}

	/**
	 * Listing expired — notify author.
	 */
	public function listing_expired( $post_id, $old_status ) {
		$post   = get_post( $post_id );
		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		if ( ! $this->should_send( 'listing_expired', $author->ID, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$this->send(
			$author->user_email,
			'listing_expired',
			array(
				'listing_title' => $post->post_title,
				'author_name'   => $author->display_name,
				'renew_url'     => $this->renew_url( (int) $post_id ),
				'listing_id'    => (int) $post_id,
			)
		);
	}

	/**
	 * Listing expiring soon — notify author.
	 *
	 * @param int $post_id Listing ID.
	 * @param int $days    Days until expiration.
	 */
	public function listing_expiring_soon( $post_id, $days ) {
		$post   = get_post( $post_id );
		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		if ( ! $this->should_send(
			'listing_expiring_soon',
			$author->ID,
			array(
				'post_id' => $post_id,
				'days'    => $days,
			)
		) ) {
			return;
		}

		$expiry = get_post_meta( $post_id, '_listora_expiration_date', true );

		$this->send(
			$author->user_email,
			'listing_expiring_soon',
			array(
				'listing_title' => $post->post_title,
				'author_name'   => $author->display_name,
				'days'          => $days,
				'expiry_date'   => wb_listora_date_label( (string) $expiry, '', null, (int) $author->ID ),
				'renew_url'     => $this->renew_url( (int) $post_id ),
				'listing_id'    => (int) $post_id,
			)
		);
	}

	// ─── Review Events ───

	/**
	 * New review received — notify listing author.
	 *
	 * Fires on submission (`wb_listora_review_submitted`), but only sends once
	 * the review is visible: immediately when auto-approved, otherwise via
	 * {@see self::review_approved_notify()} on approval. The
	 * `wb_listora_notify_owner_on_pending_review` filter sends regardless.
	 */
	public function review_received( $review_id, $listing_id, $reviewer_id ) {
		$post = get_post( $listing_id );
		if ( ! $post ) {
			return;
		}

		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$prefix}reviews WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$review_id
			),
			ARRAY_A
		);

		if ( ! $review ) {
			return;
		}

		if ( 'approved' !== $review['status']
			&& ! apply_filters( 'wb_listora_notify_owner_on_pending_review', false, $review_id, $listing_id )
		) {
			return;
		}

		$author   = get_user_by( 'id', $post->post_author );
		$reviewer = get_user_by( 'id', $reviewer_id );
		if ( ! $author || ! $reviewer || wb_listora_members_blocked( $author->ID, $reviewer->ID ) ) {
			return;
		}

		if ( ! $this->should_send(
			'review_received',
			$author->ID,
			array(
				'review_id'  => $review_id,
				'listing_id' => $listing_id,
			)
		) ) {
			return;
		}

		$this->send(
			$author->user_email,
			'review_received',
			array(
				'listing_title'  => $post->post_title,
				'listing_url'    => get_permalink( $listing_id ) . '#reviews',
				'author_name'    => $author->display_name,
				'reviewer_name'  => wb_listora_review_author_name( (int) $reviewer->ID ),
				'review_rating'  => str_repeat( '★', (int) $review['overall_rating'] ),
				'review_title'   => $review['title'],
				'review_content' => wp_trim_words( $review['content'], 30 ),
			)
		);
	}

	/**
	 * A review waits for approval: tell the site admin. The listing owner hears of it once it is approved.
	 *
	 * @since 2.3.1
	 *
	 * @param int $review_id  Review ID.
	 * @param int $listing_id Listing ID.
	 */
	public function review_pending( $review_id, $listing_id ): void {
		$post = get_post( $listing_id );
		if ( ! $post || current_user_can( 'moderate_listora_reviews' ) ) {
			return; // A moderator's own review or change is no news to them.
		}

		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$prefix}reviews WHERE id = %d AND status = 'pending'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$review_id
			),
			ARRAY_A
		);

		if ( ! $review || ! $this->should_send(
			'review_pending',
			0,
			array(
				'review_id'  => $review_id,
				'listing_id' => $listing_id,
			)
		) ) {
			return;
		}

		$this->send(
			get_option( 'admin_email' ),
			'review_pending',
			array(
				'listing_title'  => $post->post_title,
				'listing_url'    => get_permalink( $listing_id ),
				'reviewer_name'  => wb_listora_review_author_name( (int) $review['user_id'] ),
				'review_rating'  => str_repeat( '★', (int) $review['overall_rating'] ),
				'review_title'   => $review['title'],
				'review_content' => wp_trim_words( $review['content'], 30 ),
				'admin_url'      => admin_url( 'admin.php?page=listora-reviews&status=pending' ),
			)
		);
	}

	/**
	 * A member edited an approved review, so it waits for approval again.
	 *
	 * @since 2.3.1
	 *
	 * @param int    $review_id  Review ID.
	 * @param string $status     New status.
	 * @param int    $listing_id Listing ID.
	 */
	public function review_status_pending( $review_id, $status, $listing_id ): void {
		if ( 'pending' === $status ) {
			$this->review_pending( $review_id, $listing_id );
		}
	}

	/**
	 * A moderator transitioned a review's status — send the owner's
	 * "new review" email now if that transition made it 'approved'.
	 * Complements {@see self::review_received()}, which already handles the
	 * auto-approve-at-submission case.
	 *
	 * @param int    $review_id  Review ID.
	 * @param string $status     New status.
	 * @param int    $listing_id Listing ID.
	 */
	public function review_approved_notify( $review_id, $status, $listing_id ): void {
		if ( 'approved' !== $status ) {
			return;
		}

		global $wpdb;
		$prefix      = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$reviewer_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM {$prefix}reviews WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$review_id
			)
		);

		if ( $reviewer_id ) {
			$this->review_received( $review_id, $listing_id, $reviewer_id );
		}
	}

	/**
	 * Owner replied to review — notify reviewer.
	 *
	 * @param int $review_id Review ID.
	 */
	public function review_reply( $review_id ) {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$prefix}reviews WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$review_id
			),
			ARRAY_A
		);

		if ( ! $review ) {
			return;
		}

		$reviewer = get_user_by( 'id', $review['user_id'] );
		$post     = get_post( $review['listing_id'] );
		if ( ! $reviewer || ! $post ) {
			return;
		}

		if ( ! $this->should_send( 'review_reply', $reviewer->ID, array( 'review_id' => $review_id ) ) ) {
			return;
		}

		$owner_name = wb_listora_get_listing_owner_name( $post->ID );

		$this->send(
			$reviewer->user_email,
			'review_reply',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => get_permalink( $review['listing_id'] ) . '#review-' . $review_id,
				'reviewer_name' => $reviewer->display_name,
				'reply_text'    => $review['owner_reply'],
				'owner_name'    => '' !== $owner_name ? $owner_name : __( 'The listing owner', 'wb-listora' ),
				'owner_reply'   => $review['owner_reply'],
			)
		);
	}

	// ─── Claim Events ───

	/**
	 * Claim submitted — notify admin.
	 */
	public function claim_submitted( $claim_id, $listing_id, $user_id ) {
		$post  = get_post( $listing_id );
		$user  = get_user_by( 'id', $user_id );
		$admin = get_option( 'admin_email' );

		if ( ! $post || ! $user ) {
			return;
		}

		// Admin-targeted notification (no per-user gate beyond admin global toggle).
		if ( ! $this->should_send(
			'claim_submitted',
			0,
			array(
				'claim_id'   => $claim_id,
				'listing_id' => $listing_id,
			)
		) ) {
			return;
		}

		$this->send(
			$admin,
			'claim_submitted',
			array(
				'listing_title'  => $post->post_title,
				'listing_url'    => get_permalink( $listing_id ),
				'claimant_name'  => $user->display_name,
				'claimant_email' => $user->user_email,
				'admin_url'      => admin_url( 'admin.php?page=listora-claims' ),
			)
		);
	}

	/**
	 * Claim approved — notify claimant.
	 */
	public function claim_approved( $claim_id, $listing_id, $user_id ) {
		$post = get_post( $listing_id );
		$user = get_user_by( 'id', $user_id );

		if ( ! $post || ! $user ) {
			return;
		}

		if ( ! $this->should_send(
			'claim_approved',
			$user->ID,
			array(
				'claim_id'   => $claim_id,
				'listing_id' => $listing_id,
			)
		) ) {
			return;
		}

		$this->send(
			$user->user_email,
			'claim_approved',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => get_permalink( $listing_id ),
				'edit_url'      => add_query_arg( 'edit', (int) $listing_id, wb_listora_get_submit_url() ),
				'author_name'   => $user->display_name,
				'dashboard_url' => wb_listora_get_dashboard_url( 'claims' ),
			)
		);
	}

	/**
	 * Claim rejected — notify claimant.
	 *
	 * @param int $claim_id   Claim ID.
	 * @param int $listing_id Listing ID.
	 */
	public function claim_rejected( $claim_id, $listing_id ) {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$claim = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$prefix}claims WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$claim_id
			),
			ARRAY_A
		);

		if ( ! $claim ) {
			return;
		}

		$user = get_user_by( 'id', $claim['user_id'] );
		$post = get_post( $listing_id );
		if ( ! $user || ! $post ) {
			return;
		}

		if ( ! $this->should_send(
			'claim_rejected',
			$user->ID,
			array(
				'claim_id'   => $claim_id,
				'listing_id' => $listing_id,
			)
		) ) {
			return;
		}

		$this->send(
			$user->user_email,
			'claim_rejected',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => get_permalink( $listing_id ),
				'author_name'   => $user->display_name,
				'admin_notes'   => $claim['admin_notes'] ?: __( 'No additional details provided.', 'wb-listora' ),
				'dashboard_url' => wb_listora_get_dashboard_url( 'claims' ),
			)
		);
	}

	// ─── Listing Renewed ───

	/**
	 * Listing renewed — notify author.
	 *
	 * @param int $post_id Listing ID.
	 */
	public function listing_renewed( $post_id ) {
		$post   = get_post( $post_id );
		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		if ( ! $this->should_send( 'listing_renewed', $author->ID, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$expiry = get_post_meta( $post_id, '_listora_expiration_date', true );

		$this->send(
			$author->user_email,
			'listing_renewed',
			array(
				'listing_title'   => $post->post_title,
				'listing_url'     => get_permalink( $post_id ),
				'author_name'     => $author->display_name,
				'new_expiry_date' => wb_listora_date_label( (string) $expiry, '', null, (int) $author->ID ),
			)
		);
	}

	// ─── Review Helpful Milestone ───

	/**
	 * Review helpful milestone — notify review author at milestones.
	 *
	 * Only sends at self::HELPFUL_MILESTONES.
	 *
	 * @param int $review_id     Review ID.
	 * @param int $helpful_count Current helpful vote count.
	 */
	public function review_helpful_milestone( $review_id, $helpful_count ) {
		if ( ! in_array( (int) $helpful_count, self::HELPFUL_MILESTONES, true ) ) {
			return;
		}

		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$review = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$prefix}reviews WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
				$review_id
			),
			ARRAY_A
		);

		if ( ! $review ) {
			return;
		}

		$reviewer = get_user_by( 'id', $review['user_id'] );
		$post     = get_post( $review['listing_id'] );
		if ( ! $reviewer || ! $post ) {
			return;
		}

		if ( ! $this->should_send(
			'review_helpful',
			$reviewer->ID,
			array(
				'review_id'     => $review_id,
				'helpful_count' => $helpful_count,
			)
		) ) {
			return;
		}

		$this->send(
			$reviewer->user_email,
			'review_helpful',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => get_permalink( $review['listing_id'] ) . '#review-' . $review_id,
				'reviewer_name' => $reviewer->display_name,
				'helpful_count' => $helpful_count,
				'milestone'     => $helpful_count,
			)
		);
	}

	// ─── Draft Reminder ───

	/**
	 * Draft reminder — nudge email for abandoned draft listings.
	 *
	 * @param int $post_id Listing ID.
	 */
	public function draft_reminder( $post_id ) {
		$post   = get_post( $post_id );
		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		if ( ! $this->should_send( 'draft_reminder', $author->ID, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$this->send(
			$author->user_email,
			'draft_reminder',
			array(
				'listing_title' => $post->post_title,
				'edit_url'      => add_query_arg( 'edit', (int) $post_id, wb_listora_get_submit_url() ),
				'user_name'     => $author->display_name,
			)
		);
	}

	// ─── Review Reminder ───

	/**
	 * Review reminder — nudge the listing owner to reply to approved reviews
	 * that are still awaiting a response.
	 *
	 * Rides the standard notification pipeline: honours the per-user
	 * `_listora_notify_review_reminder` opt-out (default-on) and the admin
	 * global toggle via {@see should_send()}, then routes through {@see send()}
	 * for the shared envelope + Email_Body_Formatter plain-text fallback.
	 *
	 * @param int $post_id       Listing post ID.
	 * @param int $pending_count Number of approved reviews awaiting a reply.
	 * @return void
	 */
	public function review_reminder( $post_id, $pending_count = 0 ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$author = get_user_by( 'id', $post->post_author );
		if ( ! $author ) {
			return;
		}

		$pending_count = max( 1, (int) $pending_count );

		if ( ! $this->should_send(
			'review_reminder',
			$author->ID,
			array(
				'post_id'       => $post_id,
				'pending_count' => $pending_count,
			)
		) ) {
			return;
		}

		$this->send(
			$author->user_email,
			'review_reminder',
			array(
				'listing_title' => $post->post_title,
				// Deep-link to the OLDEST unanswered review — tabs.php renders the
				// #oldest-unanswered anchor inside #panel-reviews and the panel's
				// :has(:target) CSS reveals it before JS hydration (SSR-visible).
				'listing_url'   => get_permalink( $post_id ) . '#oldest-unanswered',
				'author_name'   => $author->display_name,
				'pending_count' => $pending_count,
			)
		);
	}

	// ─── Listing Pending Admin ───

	/**
	 * Listing pending admin — notify admin of listing needing review.
	 *
	 * @param int $post_id Listing ID.
	 */
	public function listing_pending_admin( $post_id ) {
		$post  = get_post( $post_id );
		$admin = get_option( 'admin_email' );

		if ( ! $post ) {
			return;
		}

		// Admin-targeted notification.
		if ( ! $this->should_send( 'listing_pending_admin', 0, array( 'post_id' => $post_id ) ) ) {
			return;
		}

		$author = get_user_by( 'id', $post->post_author );

		// Determine listing type name.
		$listing_type = '';
		$type_terms   = wp_get_object_terms( $post_id, 'listora_listing_type', array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $type_terms ) && ! empty( $type_terms ) ) {
			$listing_type = $type_terms[0];
		}

		$this->send(
			$admin,
			'listing_pending_admin',
			array(
				'listing_title'    => $post->post_title,
				'admin_review_url' => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
				'author_name'      => $author ? $author->display_name : __( 'Unknown', 'wb-listora' ),
				'listing_type'     => $listing_type,
			)
		);
	}

	/**
	 * Email the listing owner a new contact-form message.
	 *
	 * @param int                  $listing_id Listing ID.
	 * @param array<string, mixed> $lead       name, email, phone, message, lead_id.
	 * @return void
	 */
	public function lead_received( $listing_id, $lead = array() ): void {
		$post  = get_post( (int) $listing_id );
		$owner = $post ? get_userdata( (int) $post->post_author ) : false;
		if ( ! $owner || ! $this->should_send( 'lead_received', (int) $owner->ID, array( 'post_id' => (int) $listing_id ) ) ) {
			return;
		}
		$this->send(
			$owner->user_email,
			'lead_received',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => (string) get_permalink( $post ),
				'sender_name'   => (string) ( $lead['name'] ?? '' ),
				'sender_email'  => (string) ( $lead['email'] ?? '' ),
				'sender_phone'  => (string) ( $lead['phone'] ?? '' ),
				'message'       => (string) ( $lead['message'] ?? '' ),
				'dashboard_url' => add_query_arg( 'tab', 'leads', wb_listora_get_dashboard_url() ),
				'post_id'       => (int) $listing_id,
			)
		);
	}

	/**
	 * Mail an owner's (or a site manager's) reply to the person who sent a lead.
	 *
	 * The owner pressed Send, so no toggle is offered; should_send() still holds it for a paused sender.
	 * Hooked to the `wb_listora_send_lead_reply` filter that Leads::reply() asks.
	 *
	 * @param bool                 $sent       Whether an earlier listener sent it.
	 * @param array<string, mixed> $lead       Lead (Leads::get()).
	 * @param string               $reply      Reply text.
	 * @param int                  $replier_id Who pressed Send.
	 * @return bool Whether wp_mail() accepted it.
	 */
	public function lead_reply( $sent, $lead, $reply, $replier_id ) {
		if ( $sent ) {
			return true;
		}
		$post  = get_post( (int) $lead['listing_id'] );
		$owner = $post ? get_userdata( (int) $post->post_author ) : false;
		if ( ! $post || ! is_email( (string) $lead['email'] ) ) {
			return false;
		}
		// The same gates as every member email: a sender waiting out their account deletion gets nothing.
		$account   = get_user_by( 'email', (string) $lead['email'] );
		$recipient = (int) ( $lead['sender_id'] ?? 0 ) ?: ( $account ? (int) $account->ID : 0 );
		if ( ! self::should_send( 'lead_reply', $recipient, array( 'lead_id' => (int) ( $lead['id'] ?? 0 ) ) ) ) {
			return false;
		}
		// The visitor's answer goes to whoever wrote: a manager replying never hands out the owner's address.
		$writer = (int) $replier_id !== (int) $post->post_author ? get_userdata( (int) $replier_id ) : $owner;
		return $this->send(
			(string) $lead['email'],
			'lead_reply',
			array(
				'listing_title' => $post->post_title,
				'listing_url'   => (string) get_permalink( $post ),
				'sender_name'   => (string) $lead['name'],
				'message'       => (string) $lead['message'],
				'reply_text'    => (string) $reply,
				'owner_name'    => wb_listora_get_listing_owner_name( $post->ID ),
				'owner_email'   => $owner ? $owner->user_email : '',
				'answer_name'   => wb_listora_user_public_name( $writer ),
				'answer_email'  => $writer ? $writer->user_email : '',
				'replier_id'    => (int) $replier_id,
				'post_id'       => (int) $post->ID,
			)
		);
	}

	/**
	 * Weekly summary for one listing owner (built by Weekly_Summary).
	 *
	 * @param int                 $owner_id Owner.
	 * @param array<string,mixed> $summary  Weekly_Summary::summary().
	 * @return void
	 */
	public function weekly_summary( $owner_id, $summary ): void {
		$owner = get_userdata( (int) $owner_id );
		if ( ! $owner || ! $this->should_send( Weekly_Summary::EVENT, (int) $owner_id ) ) {
			return;
		}
		$this->send( $owner->user_email, Weekly_Summary::EVENT, $this->weekly_summary_vars( $owner, (array) $summary ) );
	}

	/**
	 * Template variables for the weekly summary.
	 *
	 * @param \WP_User            $owner   Owner.
	 * @param array<string,mixed> $summary Weekly_Summary::summary() plus 'weeks'.
	 * @return array<string,mixed>
	 */
	private function weekly_summary_vars( $owner, array $summary ): array {
		$ids    = (array) ( $summary['listing_ids'] ?? array() );
		$weeks  = $summary['weeks'] ?? Weekly_Summary::weeks();
		$single = 1 === count( $ids );
		$latest = $summary['waiting']['latest'] ?? null;
		return array(
			'owner_name'      => '' !== trim( (string) $owner->first_name ) ? $owner->first_name : $owner->display_name,
			'listing_title'   => $single ? get_the_title( (int) $ids[0] ) : '',
			'listing_count'   => count( $ids ),
			'period_label'    => sprintf(
				/* translators: 1: start of the range (a number or a day), 2: end of the range. */
				__( '%1$s to %2$s', 'wb-listora' ),
				/* translators: date format for the first day of the week, e.g. Nov 24. */
				wb_listora_wall_date( $weeks['this_from'] . ' 12:00', __( 'M j', 'wb-listora' ) ),
				/* translators: date format for the last day of the week, e.g. Nov 30, 2026. */
				wb_listora_wall_date( $weeks['this_to'] . ' 12:00', __( 'M j, Y', 'wb-listora' ) )
			),
			'views'           => array_map( 'intval', (array) ( $summary['views'] ?? array( 0, 0 ) ) ),
			'clicks'          => array_map( 'intval', (array) ( $summary['clicks'] ?? array( 0, 0 ) ) ),
			'leads'           => array_map( 'intval', (array) ( $summary['leads'] ?? array( 0, 0 ) ) ),
			'waiting_count'   => (int) ( $summary['waiting']['count'] ?? 0 ),
			'waiting_name'    => $latest ? (string) $latest['name'] : '',
			'waiting_message' => $latest ? wp_trim_words( (string) $latest['message'], 30 ) : '',
			'review_count'    => (int) ( $summary['reviews']['count'] ?? 0 ),
			'review_avg'      => (float) ( $summary['reviews']['avg'] ?? 0 ),
			'photos'          => $summary['photos'] ?? null,
			'dashboard_url'   => wb_listora_get_dashboard_url( $latest ? 'leads' : 'listings' ),
		);
	}

	/**
	 * Listing reported - tell the people who can actually act on it.
	 *
	 * Recipients are users who can already moderate listings. The listing's
	 * OWNER is deliberately not told: it would hand a harassment vector to
	 * anyone filing reports, and warn a genuine bad actor that staff are looking.
	 *
	 * @param int                 $listing_id Reported listing.
	 * @param array<string,mixed> $report     The report just stored.
	 * @param int                 $count      Total reports now on the listing.
	 * @return void
	 */
	public function listing_reported( $listing_id, $report = array(), $count = 1 ): void {
		$listing_id = (int) $listing_id;
		$count      = max( 1, (int) $count );
		$post       = get_post( $listing_id );

		if ( ! $post ) {
			return;
		}

		if ( ! $this->should_notify_for_report_count( $count ) ) {
			return;
		}

		if ( ! $this->should_send( 'listing_reported', 0, array( 'post_id' => $listing_id ) ) ) {
			return;
		}

		$reason = isset( $report['reason'] ) ? (string) $report['reason'] : '';

		foreach ( $this->get_listing_moderator_emails() as $recipient ) {
			$this->send(
				$recipient,
				'listing_reported',
				array(
					'listing_title'    => $post->post_title,
					'listing_url'      => (string) get_permalink( $listing_id ),
					'admin_review_url' => admin_url( 'post.php?post=' . $listing_id . '&action=edit' ),
					'report_reason'    => $reason,
					'report_count'     => $count,
				)
			);
		}
	}

	/**
	 * Member reported - tell staff, never the member and never by name.
	 *
	 * The email carries the reason and a link by id; the name is resolved on the
	 * screen it opens, so nothing in the mail log names the member after they are gone.
	 *
	 * @param int                 $user_id Reported member.
	 * @param array<string,mixed> $report  The report just stored.
	 * @param int                 $count   Reports now on the member.
	 * @return void
	 */
	public function member_reported( $user_id, $report = array(), $count = 1 ): void {
		$user_id = (int) $user_id;
		$count   = max( 1, (int) $count );

		if ( ! $this->should_notify_for_report_count( $count ) || ! $this->should_send( 'member_reported', 0, array( 'user_id' => $user_id ) ) ) {
			return;
		}

		$key     = (string) ( $report['reason'] ?? '' );
		$reasons = \WBListora\Core\Member_Reports::reasons();

		foreach ( $this->get_listing_moderator_emails() as $recipient ) {
			// The link opens the member's profile: skip staff who may not open it, and the reported person.
			// An address without an account (the site's admin email) stays.
			$staff = get_user_by( 'email', $recipient );
			if ( $staff && ! user_can( $staff, 'manage_options' ) && ( $user_id === (int) $staff->ID || ! user_can( $staff, 'edit_user', $user_id ) ) ) {
				continue;
			}
			$this->send(
				$recipient,
				'member_reported',
				array(
					'admin_review_url' => admin_url( 'user-edit.php?user_id=' . $user_id ),
					'report_reason'    => $reasons[ $key ] ?? $key,
					'report_count'     => $count,
				)
			);
		}
	}

	/**
	 * Whether THIS report is one worth an email.
	 *
	 * A listing being piled on must not send one email per report. The first
	 * report is always worth knowing about; after that it is every Nth, so the
	 * signal keeps arriving without the inbox becoming the problem.
	 *
	 * @param int $count Total reports now on the listing.
	 * @return bool
	 */
	private function should_notify_for_report_count( int $count ): bool {
		/**
		 * Filter how often repeat reports on the same listing notify staff.
		 *
		 * @since 1.8.0
		 *
		 * @param int $interval Notify on the 1st report, then every Nth.
		 */
		$interval = (int) apply_filters( 'wb_listora_listing_report_notify_interval', 5 );

		if ( $interval < 1 ) {
			$interval = 1;
		}

		return 1 === $count || 0 === $count % $interval;
	}

	/**
	 * Email addresses of the people who can act on a report.
	 *
	 * `edit_others_listora_listings` already gates the Reports metabox and is
	 * carried by the Listora Moderator role. Always includes the site admin
	 * address, so a site with no moderators still hears about reports.
	 *
	 * @return string[] Unique email addresses.
	 */
	private function get_listing_moderator_emails(): array {
		$emails = array( (string) get_option( 'admin_email' ) );

		$moderators = get_users(
			array(
				'capability' => 'edit_others_listora_listings',
				'fields'     => array( 'user_email' ),
				// Bounded: staff, not members. A site with more than 50 people
				// able to edit everyone's listings has a bigger problem than
				// this email.
				'number'     => 50,
				'orderby'    => 'ID',
			)
		);

		foreach ( $moderators as $moderator ) {
			if ( ! empty( $moderator->user_email ) ) {
				$emails[] = (string) $moderator->user_email;
			}
		}

		/**
		 * Filter who is told that a listing was reported.
		 *
		 * @since 1.8.0
		 *
		 * @param string[] $emails Recipient email addresses.
		 */
		$emails = (array) apply_filters( 'wb_listora_listing_report_recipients', $emails );

		return array_values( array_unique( array_filter( array_map( 'trim', $emails ) ) ) );
	}

	// ─── Gating Helpers ───

	/**
	 * Decide whether a notification should be sent based on admin global
	 * toggle + per-user preference. Fires `wb_listora_notification_skipped`
	 * with a reason when blocked so 3rd parties can audit.
	 *
	 * Test-mode sends (context['is_test'] === true) bypass admin/user gates
	 * so the "Send Test" button on Settings → Notifications always works.
	 *
	 * Public since 2.2.0: Pro's push notifications ask the same question as the emails.
	 *
	 * @param string              $event_key Event key (e.g. 'review_received').
	 * @param int                 $user_id   Recipient user ID, or 0 for admin-only events.
	 * @param array<string,mixed> $context   Optional context for the skipped hook.
	 * @return bool True if the notification should be sent.
	 */
	public static function should_send( $event_key, $user_id = 0, array $context = array() ) {
		// Test-mode sends bypass gates entirely so admins can verify wiring.
		if ( ! empty( $context['is_test'] ) ) {
			return true;
		}

		// Admin toggle on Settings > Notifications (on unless switched off).
		if ( ! wb_listora_notification_enabled( $event_key ) ) {
			/**
			 * Fires when a notification is skipped.
			 *
			 * @param string $event_key Event key.
			 * @param string $reason    Skip reason: 'admin_disabled', 'user_disabled' or 'filtered'.
			 * @param array  $context   Caller-provided context.
			 */
			do_action( 'wb_listora_notification_skipped', $event_key, 'admin_disabled', $context );
			return false;
		}

		// A member paused for deletion gets nothing (email or push) until Cancel; the deletion's own emails go direct.
		if ( $user_id > 0 && \WBListora\Privacy\Account_Deletion::is_paused( (int) $user_id ) ) {
			/** This hook is documented above. */
			do_action( 'wb_listora_notification_skipped', $event_key, 'paused', $context );
			return false;
		}

		// Per-user toggle (only for user-targeted events).
		if ( $user_id > 0 ) {
			$user_pref = get_user_meta( $user_id, '_listora_notify_' . $event_key, true );
			// Default to enabled when never set; only '0' explicitly disables.
			if ( '0' === $user_pref ) {
				/** This hook is documented above. */
				do_action( 'wb_listora_notification_skipped', $event_key, 'user_disabled', $context );
				return false;
			}
		}

		/**
		 * Filter: whether to send this notification. The demo import returns false while it publishes.
		 *
		 * @since 1.9.1
		 *
		 * @param bool   $send      Whether to send.
		 * @param string $event_key Event key.
		 * @param int    $user_id   Recipient user ID (0 for admin emails).
		 * @param array  $context   Caller-provided context.
		 */
		if ( ! apply_filters( 'wb_listora_should_send_notification', true, $event_key, $user_id, $context ) ) {
			/** This hook is documented above. */
			do_action( 'wb_listora_notification_skipped', $event_key, 'filtered', $context );
			return false;
		}

		return true;
	}

	// ─── Preference Helper (back-compat) ───

	/**
	 * Check whether a user wants to receive a specific notification.
	 *
	 * Reads from individual user meta keys (_listora_notify_{event}).
	 * Defaults to true (enabled) when no preference has been saved.
	 *
	 * Retained for backward compatibility — internal code now uses
	 * should_send() which also honors the admin global toggle.
	 *
	 * @param int    $user_id User ID.
	 * @param string $event   Notification event key.
	 * @return bool
	 */
	public static function user_wants_notification( $user_id, $event ) {
		$meta_value = get_user_meta( $user_id, '_listora_notify_' . $event, true );

		// No preference stored — default to enabled.
		if ( '' === $meta_value ) {
			return true;
		}

		return '1' === $meta_value;
	}

	// ─── Public API for test sends ───

	/**
	 * Public dispatcher used by the "Send Test" admin REST endpoint.
	 *
	 * Builds a synthetic context for the requested event and routes to send()
	 * directly. Bypasses admin/user gates so admins can verify wiring.
	 *
	 * @param string              $event_key Event key (one of the 14 supported events).
	 * @param string              $recipient Recipient email.
	 * @param array<string,mixed> $context   Optional override variables for the template.
	 * @return array{sent:bool,error?:string,subject?:string,recipient:string} Result info.
	 */
	public function send_test( $event_key, $recipient, array $context = array() ) {
		if ( ! is_email( $recipient ) ) {
			return array(
				'sent'      => false,
				'error'     => __( 'Invalid recipient email.', 'wb-listora' ),
				'recipient' => $recipient,
			);
		}

		// The events the Notifications screen lists (one map, no second copy).
		$map          = \WBListora\Admin\Email_Templates_Page::get_event_map();
		$known_events = array_keys( $map );

		// An email another plugin added: mail its preview, marked as a test.
		if ( isset( $map[ $event_key ] ) && 'free' !== ( $map[ $event_key ]['source'] ?? '' ) ) {
			$preview = $this->preview( $event_key );
			if ( null === $preview ) {
				return array(
					'sent'      => false,
					'error'     => __( 'This email has no sample to send.', 'wb-listora' ),
					'recipient' => $recipient,
				);
			}
			$subject = '[TEST] ' . $preview['subject'];
			$headers = array( 'Content-Type: text/html; charset=UTF-8' );
			$sent    = (bool) wp_mail( $recipient, $subject, $preview['body'], $headers );
			self::log_send(
				array(
					'event_key' => $event_key,
					'recipient' => $recipient,
					'subject'   => $subject,
					'body'      => $preview['body'],
					'headers'   => $headers,
					'success'   => $sent,
					'error'     => $sent ? '' : __( 'wp_mail() returned false.', 'wb-listora' ),
				)
			);
			return array(
				'sent'      => $sent,
				'error'     => $sent ? '' : __( 'wp_mail() returned false.', 'wb-listora' ),
				'subject'   => $subject,
				'recipient' => $recipient,
			);
		}

		if ( ! in_array( $event_key, $known_events, true ) ) {
			return array(
				'sent'      => false,
				'error'     => sprintf(
					/* translators: %s: event key */
					__( 'Unknown notification event: %s', 'wb-listora' ),
					$event_key
				),
				'recipient' => $recipient,
			);
		}

		$vars = $this->sample_vars( $recipient, $context );

		$this->send( $recipient, $event_key, $vars );

		// Inspect the most recent log entry to derive the result.
		$log    = self::get_log( 1 );
		$latest = ! empty( $log ) ? $log[0] : null;

		if ( $latest && $latest['event_key'] === $event_key && $latest['recipient'] === $recipient ) {
			return array(
				'sent'      => (bool) $latest['success'],
				'error'     => $latest['success'] ? '' : (string) $latest['error'],
				'subject'   => $latest['subject'],
				'recipient' => $recipient,
			);
		}

		return array(
			'sent'      => false,
			'error'     => __( 'Send was attempted but no log entry was recorded.', 'wb-listora' ),
			'recipient' => $recipient,
		);
	}

	/**
	 * Sample values for a test send or a preview.
	 *
	 * @param string $recipient Recipient email (shown as the claimant email).
	 * @param array<mixed>  $context   Values that override the samples.
	 * @return array<string, mixed>
	 */
	private function sample_vars( $recipient, array $context = array() ) {
		$user      = wp_get_current_user();
		$site_name = get_bloginfo( 'name' );

		return array_merge(
			array(
				'listing_title'    => __( '[Test] Sample Listing', 'wb-listora' ),
				'listing_url'      => home_url( '/' ),
				'author_name'      => $user && $user->ID ? $user->display_name : __( 'Sample User', 'wb-listora' ),
				'reviewer_name'    => __( 'Sample Reviewer', 'wb-listora' ),
				'claimant_name'    => __( 'Sample Claimant', 'wb-listora' ),
				'claimant_email'   => $recipient,
				'user_name'        => $user && $user->ID ? $user->display_name : __( 'Sample User', 'wb-listora' ),
				'admin_url'        => admin_url( 'admin.php?page=listora-settings' ),
				'admin_review_url' => admin_url( 'admin.php?page=listora-settings' ),
				'edit_url'         => admin_url( 'admin.php?page=listora-settings' ),
				'renew_url'        => wb_listora_get_dashboard_url( 'listings' ),
				'dashboard_url'    => wb_listora_get_dashboard_url( 'listings' ),
				'days'             => 7,
				'expiry_date'      => wb_listora_date_label( time(), '' ),
				'new_expiry_date'  => wb_listora_date_label( time(), '' ),
				'rejection_reason' => __( 'This is a test rejection reason.', 'wb-listora' ),
				'rejection_note'   => '',
				'admin_notes'      => __( 'This is a test admin note.', 'wb-listora' ),
				'review_rating'    => str_repeat( '★', 5 ),
				'review_title'     => __( 'Sample Review Title', 'wb-listora' ),
				'review_content'   => __( 'This is the body of a sample review used to verify formatting.', 'wb-listora' ),
				'reply_text'       => __( 'Thanks for your review. This is a sample owner reply.', 'wb-listora' ),
				'owner_reply'      => __( 'Thanks for your review. This is a sample owner reply.', 'wb-listora' ),
				'owner_name'       => __( 'Sample Owner', 'wb-listora' ),
				'helpful_count'    => 5,
				'milestone'        => 5,
				'pending_count'    => 2,
				'listing_type'     => __( 'Business', 'wb-listora' ),
				'status'           => 'pending',
				'sender_name'      => __( 'Sample Visitor', 'wb-listora' ),
				'sender_email'     => $recipient,
				'sender_phone'     => '+1 555 0100',
				'message'          => __( 'Hi, is this available next Saturday for a group of six?', 'wb-listora' ),
				'listing_count'    => 1,
				'period_label'     => __( 'Nov 24 to Nov 30, 2026', 'wb-listora' ),
				'views'            => array( 42, 30 ),
				'clicks'           => array( 9, 7 ),
				'leads'            => array( 3, 2 ),
				'waiting_count'    => 1,
				'waiting_name'     => __( 'Sample Visitor', 'wb-listora' ),
				'waiting_message'  => __( 'Hi, is this available next Saturday for a group of six?', 'wb-listora' ),
				'review_count'     => 1,
				'review_avg'       => 5.0,
				'photos'           => 3,
				'verify_url'       => home_url( '/' ),
				'expiry_hours'     => max( 1, min( 168, (int) wb_listora_get_setting( 'verification_link_expiry_hours', 24 ) ) ),
				'is_test'          => true,
			),
			$context
		);
	}

	/**
	 * One notification as it would be sent, with sample values, for the
	 * Preview on Settings > Notifications. Builds the message only: nothing
	 * is mailed or logged.
	 *
	 * @param string $event_key Event key.
	 * @return array{subject: string, body: string}|null Null for an unknown event.
	 */
	public function preview( $event_key ) {
		$map = \WBListora\Admin\Email_Templates_Page::get_event_map();
		if ( ! isset( $map[ $event_key ] ) ) {
			return null;
		}
		// An email another plugin added (Pro) is rendered by that plugin.
		if ( 'free' !== ( $map[ $event_key ]['source'] ?? '' ) ) {
			/**
			 * Preview an email added through wb_listora_notification_events.
			 *
			 * @since 1.9.0
			 *
			 * @param array{subject: string, body: string}|null $preview   Null until answered.
			 * @param string                                    $event_key Event key.
			 */
			$preview = apply_filters( 'wb_listora_notification_preview', null, $event_key );
			return is_array( $preview ) && isset( $preview['subject'], $preview['body'] ) ? array(
				'subject' => (string) $preview['subject'],
				'body'    => (string) $preview['body'],
			) : null;
		}
		$user    = wp_get_current_user();
		$to      = $user && $user->ID ? $user->user_email : (string) get_option( 'admin_email' );
		$message = $this->build_message( $to, $event_key, $this->sample_vars( $to ) );
		return array(
			'subject' => $message['subject'],
			'body'    => $message['body'],
		);
	}

	// ─── Email Sender ───

	/**
	 * Send an email notification.
	 *
	 * @param string $to    Recipient email.
	 * @param string $event Event key (used for subject/template).
	 * @param array  $vars  Template variables.
	 * @return bool Whether wp_mail() accepted it (false when a filter stopped it).
	 */
	private function send( $to, $event, array $vars = array() ) {
		/**
		 * Filter whether to send this notification.
		 *
		 * @param bool   $send  Whether to send.
		 * @param string $event Event key.
		 * @param array  $vars  Template variables.
		 * @param string $to    Recipient email address.
		 */
		if ( ! apply_filters( 'wb_listora_send_notification', true, $event, $vars, $to ) ) {
			return false;
		}

		$message = $this->build_message( $to, $event, $vars );
		$to      = $message['to'];
		$subject = $message['subject'];
		$body    = $message['body'];
		$headers = $message['headers'];

		// Plain-text fallback via wp_mail's alt body (PHPMailer's $AltBody is
		// camelCase upstream, hence the suppressions below). Held in a variable
		// and removed after wp_mail() returns: left attached, it would stay on
		// the hook for later emails in the same request, and the first email's
		// text body would ship with every subsequent one.
		$text_body   = Email_Body_Formatter::html_to_text( $body );
		$set_altbody = static function ( $mailer ) use ( $text_body ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property name is fixed by upstream library.
			if ( $mailer && empty( $mailer->AltBody ) ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property name is fixed by upstream library.
				$mailer->AltBody = $text_body;
			}
		};
		add_action( 'phpmailer_init', $set_altbody );

		// Capture wp_mail failure so we can log it. wp_mail returns bool but
		// also fires `wp_mail_failed` on PHPMailer exceptions.
		$mail_error = '';
		$capture    = static function ( $wp_error ) use ( &$mail_error ) {
			if ( is_wp_error( $wp_error ) ) {
				$mail_error = $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );

		$success = (bool) wp_mail( $to, $subject, $body, $headers );

		remove_action( 'wp_mail_failed', $capture );
		// Must come off the hook too, or this email's plain-text body is
		// inherited by the next one sent in the same request.
		remove_action( 'phpmailer_init', $set_altbody );

		// Record to the log, with the body, so the owner can read and resend
		// exactly what was sent.
		self::log_send(
			array(
				'event_key' => $event,
				'recipient' => (string) ( is_array( $to ) ? implode( ', ', $to ) : $to ),
				'subject'   => (string) $subject,
				'body'      => (string) $body,
				'headers'   => $headers,
				'success'   => $success,
				'error'     => $success ? '' : ( $mail_error ?: __( 'wp_mail() returned false.', 'wb-listora' ) ),
			)
		);

		return $success;
	}

	/**
	 * Build one notification exactly as it would be mailed: variables,
	 * template, and every subject / content / recipient / header filter.
	 * send() mails the result; preview() shows it.
	 *
	 * @param string|string[] $to    Recipient(s).
	 * @param string          $event Event key.
	 * @param array<mixed>           $vars  Template variables.
	 * @return array{to: string|string[], subject: string, body: string, headers: string[]}
	 */
	private function build_message( $to, $event, array $vars ) {
		$site_name    = get_bloginfo( 'name' );
		$is_marketing = in_array(
			$event,
			array( 'draft_reminder', 'listing_expiring_soon', 'review_helpful', 'review_reminder', Weekly_Summary::EVENT ),
			true
		);

		// Build the unsubscribe link. Marketing/nudge emails get a stateless
		// one-click opt-out link (RFC 8058) scoped to THIS event so the
		// recipient need not log in — the signed token is the credential. We
		// map the recipient email back to a user to mint the per-user token;
		// when the recipient isn't a known user (or the event isn't
		// marketing), fall back to the dashboard preferences page.
		$unsubscribe_url = wb_listora_email_preferences_url();
		if ( $is_marketing && class_exists( '\\WBListora\\REST\\Unsubscribe_Controller' ) ) {
			$recipient_email = is_array( $to ) ? ( $to[0] ?? '' ) : (string) $to;
			$recipient_user  = $recipient_email ? get_user_by( 'email', $recipient_email ) : false;
			if ( $recipient_user ) {
				$token_url = \WBListora\REST\Unsubscribe_Controller::build_url( $recipient_user->ID, $event );
				if ( '' !== $token_url ) {
					$unsubscribe_url = $token_url;
				}
			}
		}

		$vars = array_merge(
			$vars,
			array(
				'site_name'       => $site_name,
				'site_url'        => home_url( '/' ),
				'colors'          => self::get_palette(),
				'variant'         => $this->resolve_variant( $event, $vars ),
				'is_marketing'    => $is_marketing,
				'unsubscribe_url' => $unsubscribe_url,
				/**
				 * Filter the logo URL shown in email headers.
				 *
				 * Return a full URL (e.g. an uploaded PNG at ~160px wide) to render
				 * a logo above the header strip. Empty string (default) renders no logo.
				 *
				 * @param string $logo_url Logo URL. Default empty.
				 * @param string $event    Event key.
				 * @param array  $vars     Template variables.
				 */
				'logo_url'        => (string) apply_filters( 'wb_listora_email_logo_url', '', $event, $vars ),
				/**
				 * Filter the footer branding text.
				 *
				 * Return non-empty text to replace the default "This email was sent by {site_name}"
				 * line in the shared footer. Pass an empty string to keep the default.
				 *
				 * @param string $footer_text Footer text. Default empty.
				 * @param string $event       Event key.
				 * @param array  $vars        Template variables.
				 */
				'footer_text'     => (string) apply_filters( 'wb_listora_email_footer_text', '', $event, $vars ),
			)
		);

		$subject = $this->get_subject( $event, $vars );
		$body    = $this->get_body( $event, $vars );

		/**
		 * Filter email subject (global).
		 */
		$subject = apply_filters( 'wb_listora_email_subject', $subject, $event, $vars );

		/**
		 * Filter email subject (per-event). Receives the subject AFTER the
		 * global filter so per-event customization can override it cleanly.
		 *
		 * Example: add_filter( 'wb_listora_email_subject_listing_approved', ... );
		 *
		 * @param string $subject Subject line.
		 * @param array  $vars    Template variables.
		 */
		$subject = apply_filters( "wb_listora_email_subject_{$event}", $subject, $vars );

		// A subject is plain text: get_bloginfo( 'name' ) and stored titles arrive
		// HTML-escaped, so "Tom & Jerry" would read "Tom &amp; Jerry" in the inbox.
		$subject = wp_specialchars_decode( (string) $subject, ENT_QUOTES ); // decode-ok: email subject and From header are plain text.

		/**
		 * Filter email content (global).
		 */
		$body = apply_filters( 'wb_listora_email_content', $body, $event, $vars );

		/**
		 * Filter email content (per-event). Runs after the global content filter.
		 *
		 * Example: add_filter( 'wb_listora_email_content_review_received', ... );
		 *
		 * @param string $body Rendered HTML body.
		 * @param array  $vars Template variables.
		 */
		$body = apply_filters( "wb_listora_email_content_{$event}", $body, $vars );

		/**
		 * Filter email recipients.
		 */
		$to = apply_filters( 'wb_listora_notification_recipients', $to, $event, $vars );

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		/**
		 * Filter the "From:" name used on outbound notifications.
		 *
		 * @param string $from_name Default: site name.
		 * @param string $event     Event key.
		 * @param array  $vars      Template variables.
		 */
		$from_name = (string) apply_filters( 'wb_listora_email_from_name', $site_name, $event, $vars );
		/**
		 * Filter the "From:" address used on outbound notifications.
		 *
		 * @param string $from_address Default: admin_email option.
		 * @param string $event        Event key.
		 * @param array  $vars         Template variables.
		 */
		$from_address = (string) apply_filters( 'wb_listora_email_from_address', get_option( 'admin_email' ), $event, $vars );
		// A header is plain text, like the subject: decode the "&amp;" get_bloginfo() returns.
		$from_name = str_replace( array( "\r", "\n" ), '', wp_specialchars_decode( $from_name, ENT_QUOTES ) ); // decode-ok: email subject and From header are plain text.
		if ( $from_name && $from_address && is_email( $from_address ) ) {
			$headers[] = sprintf( 'From: %s <%s>', $from_name, $from_address );
		}

		// A reply to a lead comes from "{listing} via {site}"; the visitor's answer goes to its writer.
		if ( 'lead_reply' === $event ) {
			$via = str_replace(
				array( "\r", "\n" ),
				'',
				/* translators: 1: listing title, 2: site name. */
				wp_specialchars_decode( sprintf( __( '%1$s via %2$s', 'wb-listora' ), (string) ( $vars['listing_title'] ?? '' ), $site_name ), ENT_QUOTES ) // decode-ok: email subject and From header are plain text.
			);
			if ( $from_address && is_email( $from_address ) ) {
				$headers   = array_values( array_filter( $headers, static fn( $h ) => 0 !== stripos( $h, 'From:' ) ) );
				$headers[] = sprintf( 'From: %s <%s>', $via, $from_address );
			}
			if ( is_email( (string) ( $vars['answer_email'] ?? '' ) ) ) {
				$headers[] = sprintf( 'Reply-To: %s <%s>', str_replace( array( "\r", "\n" ), '', (string) ( $vars['answer_name'] ?? '' ) ), (string) $vars['answer_email'] );
			}
		}

		// The owner replies straight to the person who wrote.
		if ( 'lead_received' === $event && is_email( (string) ( $vars['sender_email'] ?? '' ) ) ) {
			$headers[] = sprintf( 'Reply-To: %s <%s>', str_replace( array( "\r", "\n" ), '', (string) $vars['sender_name'] ), (string) $vars['sender_email'] );
			/** Filter the contact-message email headers. */
			$headers = apply_filters( 'wb_listora_contact_form_email_headers', $headers, get_post( (int) ( $vars['post_id'] ?? 0 ) ) );
		}

		/**
		 * Filter email headers.
		 */
		$headers = apply_filters( 'wb_listora_email_headers', $headers, $event, $vars );

		return array(
			'to'      => $to,
			'subject' => (string) $subject,
			'body'    => (string) $body,
			'headers' => (array) $headers,
		);
	}

	/**
	 * Record one sent email in the email log.
	 *
	 * Filterable globally so a privacy-sensitive site can disable logging
	 * entirely:
	 *
	 *     add_filter( 'wb_listora_notification_log_enabled', '__return_false' );
	 *
	 * @param array<mixed> $entry event_key, recipient, subject, success, error, and
	 *                     optionally body and headers.
	 */
	public static function log_send( array $entry ) {
		/**
		 * Filter whether to write to the email log.
		 *
		 * @param bool $enabled Default true.
		 */
		if ( ! apply_filters( 'wb_listora_notification_log_enabled', true ) ) {
			return;
		}
		Email_Log::insert( $entry );
	}

	/**
	 * The email log, newest first (up to $limit rows).
	 *
	 * @param int $limit Row cap.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_log( int $limit = 1000 ): array {
		return self::rows_for_api( Email_Log::query( array( 'limit' => $limit ) )['rows'] );
	}

	/**
	 * Paginated read of the email log (newest first).
	 *
	 * @param array{page?:int,per_page?:int} $args Pagination args.
	 * @return array{entries:array<int,array<string,mixed>>,total:int,page:int,per_page:int,pages:int}
	 */
	public static function get_log_paginated( array $args = array() ): array {
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 25;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$result   = Email_Log::query(
			array(
				'limit'  => $per_page,
				'offset' => ( $page - 1 ) * $per_page,
			)
		);

		return array(
			'entries'  => self::rows_for_api( $result['rows'] ),
			'total'    => $result['total'],
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => max( 1, (int) ceil( $result['total'] / $per_page ) ),
		);
	}

	/**
	 * Table rows in the shape the REST log endpoint has always returned.
	 *
	 * @param array<int,array<string,mixed>> $rows Email_Log rows.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows_for_api( array $rows ): array {
		return array_map(
			static function ( $row ) {
				return array(
					'id'        => (int) $row['id'],
					'sent_at'   => (string) $row['sent_at'],
					'event_key' => (string) $row['event_key'],
					'recipient' => (string) $row['recipient'],
					'subject'   => (string) $row['subject'],
					'success'   => (bool) $row['success'],
					'error'     => (string) $row['error'],
				);
			},
			$rows
		);
	}

	/**
	 * Keep the email log this long from now on, and delete the older entries. The screen and the API share it.
	 *
	 * @since 2.3.0
	 *
	 * @param int $days One of retention_choices().
	 * @return int Entries deleted.
	 */
	public static function set_retention( int $days ): int {
		update_option( self::RETENTION_OPTION_KEY, $days, false );
		return self::prune_log();
	}

	/**
	 * Drop entries older than the retention window. Called daily by cron.
	 *
	 * Forever (0 days) keeps everything.
	 *
	 * @return int Entries dropped.
	 */
	public static function prune_log(): int {
		return Email_Log::prune( self::get_retention_days() );
	}

	/**
	 * Clear the rolling email log.
	 */
	public static function clear_log() {
		Email_Log::clear();
	}

	/**
	 * Central color palette for emails. Keeps all inline styles consistent
	 * and editable from one place.
	 *
	 * @return array<string,string>
	 */
	public static function get_palette(): array {
		return apply_filters(
			'wb_listora_email_palette',
			array(
				'primary'     => '#2271b1',
				'success'     => '#00a32a',
				'danger'      => '#d63638',
				'warning'     => '#dba617',
				'text'        => '#1e1e1e',
				'text_muted'  => '#3c434a',
				'text_subtle' => '#a7aaad',
				'bg'          => '#ffffff',
				'bg_alt'      => '#f0f0f1',
				'border'      => '#e0e0e0',
				'white'       => '#ffffff',
			)
		);
	}

	/**
	 * Resolve a template "variant" (success / warning / danger) for events
	 * that change appearance based on context. Keeps conditional styling
	 * out of the template files.
	 *
	 * @param string              $event Event key.
	 * @param array<string,mixed> $vars  Template variables.
	 * @return string One of: success | warning | danger | neutral.
	 */
	private function resolve_variant( string $event, array $vars ): string {
		switch ( $event ) {
			case 'listing_expiring_soon':
				return ( (int) ( $vars['days'] ?? 7 ) <= 1 ) ? 'danger' : 'warning';
			case 'listing_rejected':
			case 'claim_rejected':
				return 'danger';
			case 'listing_approved':
			case 'claim_approved':
			case 'review_helpful':
			case 'listing_renewed':
				return 'success';
			case 'listing_expired':
			case 'draft_reminder':
				return 'warning';
			case 'listing_reported':
			case 'member_reported':
				return 'danger';
			default:
				return 'neutral';
		}
	}

	/**
	 * Weekly summary subject: "Fjord Coffee Roasters this week: 42 views, 3 leads".
	 *
	 * @param array<string, mixed> $vars Template variables.
	 * @return string
	 */
	private static function weekly_subject( array $vars ): string {
		$views   = (int) ( $vars['views'][0] ?? 0 );
		$leads   = (int) ( $vars['leads'][0] ?? 0 );
		$reviews = (int) ( $vars['review_count'] ?? 0 );
		$parts   = array();
		if ( $views ) {
			/* translators: %s: number of views. */
			$parts[] = sprintf( _n( '%s view', '%s views', $views, 'wb-listora' ), number_format_i18n( $views ) );
		}
		if ( $leads ) {
			/* translators: %s: number of leads. */
			$parts[] = sprintf( _n( '%s lead', '%s leads', $leads, 'wb-listora' ), number_format_i18n( $leads ) );
		}
		if ( $reviews ) {
			/* translators: %s: number of new reviews. */
			$parts[] = sprintf( _n( '%s new review', '%s new reviews', $reviews, 'wb-listora' ), number_format_i18n( $reviews ) );
		}
		$who = '' !== (string) ( $vars['listing_title'] ?? '' ) ? (string) $vars['listing_title'] : __( 'Your listings', 'wb-listora' );
		if ( ! $parts ) {
			/* translators: %s: listing title or "Your listings". */
			return sprintf( __( '%s this week', 'wb-listora' ), $who );
		}
		/* translators: 1: listing title or "Your listings", 2: e.g. "42 views, 3 leads". */
		return sprintf( __( '%1$s this week: %2$s', 'wb-listora' ), $who, implode( ', ', $parts ) );
	}

	/**
	 * Get email subject for an event.
	 *
	 * @param string $event Event key.
	 * @param array  $vars  Template variables.
	 * @return string
	 */
	private function get_subject( $event, $vars ) {
		$title = $vars['listing_title'] ?? '';

		// In variables first: the template builder skips a plural whose count holds brackets of its own.
		$days      = (int) ( $vars['days'] ?? 7 );
		$milestone = (int) ( $vars['milestone'] ?? 0 );

		$subjects = array(
			'weekly_summary'        => self::weekly_subject( $vars ),
			/* translators: %s: listing title */
			'lead_reply'            => sprintf( __( 'Re: your message to %s', 'wb-listora' ), $title ),
			'lead_received'         => sprintf(
				/* translators: 1: sender name, 2: listing title */
				__( 'New message from %1$s about %2$s', 'wb-listora' ),
				str_replace( array( "\r", "\n" ), '', (string) ( $vars['sender_name'] ?? '' ) ),
				$title
			),
			'listing_submitted'     => 'publish' === ( $vars['status'] ?? '' )
				/* translators: %s: listing title */
				? sprintf( __( 'New listing published: %s', 'wb-listora' ), $title )
				/* translators: %s: listing title */
				: sprintf( __( 'New listing submitted: %s', 'wb-listora' ), $title ),
			'listing_approved'      => ( $vars['was_reviewed'] ?? true )
				/* translators: %s: listing title */
				? sprintf( __( 'Your listing has been approved: %s', 'wb-listora' ), $title )
				/* translators: %s: listing title */
				: sprintf( __( 'Your listing is live: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'listing_rejected'      => sprintf( __( 'Your listing needs changes: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'listing_expired'       => sprintf( __( 'Your listing has expired: %s', 'wb-listora' ), $title ),
			'listing_expiring_soon' => ( $days <= 1 )
				/* translators: %s: listing title */
				? sprintf( __( 'Your listing expires tomorrow: %s', 'wb-listora' ), $title )
				: sprintf(
					/* translators: 1: listing title, 2: number of days until expiration */
					_n( 'Your listing expires in %2$d day: %1$s', 'Your listing expires in %2$d days: %1$s', $days, 'wb-listora' ),
					$title,
					$days
				),
			/* translators: %s: listing title */
			'listing_renewed'       => sprintf( __( 'Your listing has been renewed: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'listing_pending_admin' => sprintf( __( 'New listing needs review: %s', 'wb-listora' ), $title ),
			// Two strings rather than _n(): the singular carries no number at
			// all, and a plural form whose singular drops a placeholder is
			// unusable in languages that need it.
			'listing_reported'      => ( (int) ( $vars['report_count'] ?? 1 ) > 1 )
				? sprintf(
					/* translators: 1: listing title, 2: number of reports on it */
					_n( 'Listing reported %2$d time: %1$s', 'Listing reported %2$d times: %1$s', (int) $vars['report_count'], 'wb-listora' ),
					$title,
					(int) $vars['report_count']
				)
				/* translators: %s: listing title */
				: sprintf( __( 'Listing reported: %s', 'wb-listora' ), $title ),
			'member_reported'       => __( 'A member was reported', 'wb-listora' ),
			/* translators: %s: listing title */
			'review_received'       => sprintf( __( 'New review on %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'review_pending'        => sprintf( __( 'A review waits for your approval: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'review_reply'          => sprintf( __( 'Owner replied to your review on %s', 'wb-listora' ), $title ),
			'review_helpful'        => sprintf(
				/* translators: 1: listing title, 2: milestone number */
				_n( 'Your review of %1$s reached %2$s helpful vote!', 'Your review of %1$s reached %2$s helpful votes!', $milestone, 'wb-listora' ),
				$title,
				number_format_i18n( $milestone )
			),
			/* translators: %s: listing title */
			'claim_submitted'       => sprintf( __( 'New claim request for: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'claim_approved'        => sprintf( __( 'Your claim has been approved: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'claim_rejected'        => sprintf( __( 'Your claim was not approved: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'draft_reminder'        => sprintf( __( 'Finish your listing: %s', 'wb-listora' ), $title ),
			/* translators: %s: listing title */
			'review_reminder'       => sprintf( __( 'You have reviews waiting for a reply on %s', 'wb-listora' ), $title ),
			/* translators: %s: site name */
			'listing_verify_email'  => sprintf( __( 'Verify your email to publish your listing on %s', 'wb-listora' ), $vars['site_name'] ?? '' ),
		);

		$subject = $subjects[ $event ] ?? sprintf(
			/* translators: %s: site name */
			__( 'Notification from %s', 'wb-listora' ),
			$vars['site_name']
		);

		// Test sends — clearly mark them in the subject so test mail in real
		// inboxes never gets confused with a real notification.
		if ( ! empty( $vars['is_test'] ) ) {
			$subject = '[TEST] ' . $subject;
		}

		return $subject;
	}

	/**
	 * Get email body HTML for an event.
	 *
	 * Events with dedicated templates use render_template().
	 * Remaining events fall back to wrap_email_html().
	 *
	 * @param string $event Event key.
	 * @param array  $v     Template variables.
	 * @return string
	 */
	private function get_body( $event, $v ) {
		// All events with dedicated template files.
		$templated_events = array(
			'lead_received',
			'lead_reply',
			'weekly_summary',
			'listing_reported',
			'member_reported',
			'listing_submitted',
			'listing_approved',
			'listing_rejected',
			'listing_expired',
			'listing_expiring_soon',
			'listing_renewed',
			'listing_pending_admin',
			'review_received',
			'review_pending',
			'review_reply',
			'review_helpful',
			'claim_submitted',
			'claim_approved',
			'claim_rejected',
			'draft_reminder',
			'review_reminder',
			'listing_verify_email',
		);

		if ( in_array( $event, $templated_events, true ) ) {
			$rendered = $this->render_template( $event, $v );
			if ( '' !== $rendered ) {
				return $rendered;
			}
			// The template file is missing (e.g. a theme override was deleted).
			// Log it and fall through to the generic body below so the email is
			// never sent with an empty message.
			wb_listora_log( sprintf( 'Missing email template for event "%s"; sending generic fallback body.', $event ) );
		}

		// Fallback for events without a dedicated template file (or whose
		// template could not be located). Use the event subject as the message
		// so the email always carries meaningful content.
		$name = $v['author_name'] ?? $v['reviewer_name'] ?? $v['claimant_name'] ?? $v['user_name'] ?? '';

		/* translators: %s: display name of the person the email is sent to. */
		$greeting = sprintf( __( 'Hi %s,', 'wb-listora' ), esc_html( $name ) );
		$message  = $this->get_subject( $event, $v );

		return $this->wrap_email_html( $greeting, $message, '', '', $v['site_name'] ?? '', $v['site_url'] ?? '' );
	}

	/**
	 * Render an email template file using output buffering.
	 *
	 * Template files live in templates/emails/{event-slug}.php.
	 * Themes can override by placing templates in {theme}/wb-listora/emails/.
	 * All $vars are extracted into template scope as individual variables.
	 *
	 * @param string $event Event key — maps to a template filename.
	 * @param array  $vars  Template variables to expose.
	 * @return string Rendered HTML, or empty string if template not found.
	 */
	private function render_template( $event, array $vars ) {
		// Convert event key to filename: listing_submitted -> listing-submitted.php.
		$filename      = 'emails/' . str_replace( '_', '-', $event ) . '.php';
		$template_path = wb_listora_locate_template( $filename );

		if ( ! $template_path || ! file_exists( $template_path ) ) {
			return '';
		}

		return wb_listora_get_template_html( $filename, $vars );
	}

	/**
	 * Wrap email content in a basic HTML template.
	 *
	 * Used as a fallback for events without dedicated template files.
	 *
	 * @param string $greeting  Opening greeting line.
	 * @param string $message   Main message HTML.
	 * @param string $cta_url   Call-to-action URL (optional).
	 * @param string $cta_text  Call-to-action button text (optional).
	 * @param string $site_name Site name.
	 * @param string $site_url  Site home URL.
	 * @return string
	 */
	private function wrap_email_html( $greeting, $message, $cta_url, $cta_text, $site_name, $site_url ) {
		$cta_html = '';
		if ( $cta_url && $cta_text ) {
			$cta_html = sprintf(
				'<p style="margin-top:1.5rem;"><a href="%s" style="display:inline-block;padding:12px 24px;background:#2271b1;color:#fff;text-decoration:none;border-radius:4px;font-weight:600;">%s</a></p>',
				esc_url( $cta_url ),
				esc_html( $cta_text )
			);
		}

		return sprintf(
			'<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
			<body style="margin:0;padding:0;background:#f0f0f1;">
			<table width="100%%" cellpadding="0" cellspacing="0" style="background:#f0f0f1;padding:2rem 1rem;"><tr><td align="center">
			<table width="100%%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:8px;overflow:hidden;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;color:#1e1e1e;">
				<tr><td style="padding:1.5rem 2rem;background:#1e1e1e;text-align:center;">
					<p style="margin:0;font-size:1.1rem;font-weight:600;color:#ffffff;">%1$s</p>
				</td></tr>
				<tr><td style="padding:2rem;">
					<p style="margin:0 0 1rem;font-size:1rem;">%2$s</p>
					<p style="margin:0 0 1rem;font-size:0.95rem;color:#3c434a;line-height:1.6;">%3$s</p>
					%4$s
				</td></tr>
				<tr><td style="padding:1rem 2rem;border-top:1px solid #e0e0e0;text-align:center;">
					<p style="margin:0;font-size:0.8rem;color:#a7aaad;">%5$s</p>
				</td></tr>
			</table>
			</td></tr></table>
			</body></html>',
			esc_html( $site_name ),
			$greeting,
			$message,
			$cta_html,
			sprintf(
				/* translators: 1: site name, 2: site URL */
				__( 'This email was sent by %1$s.', 'wb-listora' ),
				'<a href="' . esc_url( $site_url ) . '" style="color:#a7aaad;">' . esc_html( $site_name ) . '</a>'
			)
		);
	}
}
