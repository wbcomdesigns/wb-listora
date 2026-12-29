<?php
/**
 * Email Templates editor — Settings → Notifications.
 *
 * Lets a site owner override the subject + body of EVERY notification event
 * without editing template files. Overrides persist to ONE non-autoloaded
 * option, `wb_listora_email_templates`, read back through the existing
 * `wb_listora_email_subject_{event}` / `wb_listora_email_content_{event}`
 * filters. A textarea editor, placeholder legend and per-event reset, not
 * a rich builder; body is kses-sanitized; preview uses
 * Notifications::send_test().
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders + persists the per-event email subject/body overrides.
 */
class Email_Templates_Page {

	/**
	 * Non-autoloaded option holding all per-event overrides.
	 *
	 * Stored as array<string $event, array{subject?:string, body?:string}>.
	 * Only events the owner actually customized appear here — an absent event
	 * means "use the plugin default" (the filter returns the value untouched).
	 *
	 * @var string
	 */
	const OPTION_KEY = 'wb_listora_email_templates';

	/**
	 * Nonce action/field used by the editor form + the reset control.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'wb_listora_email_templates';

	/**
	 * Settings page slug this editor renders under.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'listora-settings';

	/**
	 * Wire up the editor.
	 *
	 * Registration is split so the read-back filters work on EVERY request
	 * (including frontend/REST sends, where `admin_init` never fires) while the
	 * admin-only UI pieces stay behind their natural hooks.
	 *
	 * @return void
	 */
	public static function init() {
		// Idempotent: init() is called from the always-loaded Plugin boot
		// (so the read-back filters exist on REST + cron sends - the
		// double-verify proved admin-edited templates were silently ignored
		// outside wp-admin) AND from Settings_Page in admin context. Guard so
		// the filters never register twice.
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		// Read-back filters — must register for all contexts, not just admin,
		// because notification emails fire on frontend REST + cron requests.
		// Defer to `init`: register_filters() reads get_event_map(), whose
		// labels call __() — running it at plugins_loaded (this boot path)
		// would translate before the textdomain loads and trip WP 6.7's
		// `_load_textdomain_just_in_time` notice. Emails only ever fire on
		// actions that run after `init`, so coverage is unchanged. If `init`
		// already passed (late call from the admin Settings page), register now.
		if ( did_action( 'init' ) ) {
			self::register_filters();
		} else {
			add_action( 'init', array( __CLASS__, 'register_filters' ) );
		}

		// Admin UI: Settings > Notifications renders each event's editor in its
		// row (render_editor()), inside that tab's options.php form, so the tab
		// has one Save. save() picks the fields up on admin_init during that POST.
		add_action( 'admin_init', array( __CLASS__, 'save' ) );

		// Editor assets — scoped to the settings page only.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Attach the per-event subject + content read-back filters.
	 *
	 * Each event gets its own closure on the EXISTING dynamic filters so the
	 * saved override (if any) replaces the default. Placeholders in the saved
	 * value are substituted from the live `$vars`, so `{listing_title}` etc.
	 * render correctly without the owner touching code.
	 *
	 * @return void
	 */
	public static function register_filters() {
		foreach ( array_keys( self::get_event_map() ) as $event ) {
			add_filter(
				"wb_listora_email_subject_{$event}",
				static function ( $subject, $vars ) use ( $event ) {
					return self::apply_override( $event, 'subject', (string) $subject, (array) $vars );
				},
				10,
				2
			);

			add_filter(
				"wb_listora_email_content_{$event}",
				static function ( $body, $vars ) use ( $event ) {
					return self::apply_override( $event, 'body', (string) $body, (array) $vars );
				},
				10,
				2
			);
		}
	}

	/**
	 * Replace the default subject/body with the saved override for one event.
	 *
	 * @param string               $event     Event key.
	 * @param string               $field     'subject' or 'body'.
	 * @param string               $fallback  Default value (post-render).
	 * @param array<string, mixed> $vars      Live template variables.
	 * @return string
	 */
	private static function apply_override( $event, $field, $fallback, array $vars ) {
		$override = self::get_override( $event, $field );

		if ( '' === $override ) {
			return $fallback;
		}

		// Preserve the test-send "[TEST]" prefix the Notifications class adds to
		// subjects so test mail stays clearly marked even when overridden.
		if ( 'subject' === $field && ! empty( $vars['is_test'] ) && 0 !== strpos( $override, '[TEST] ' ) ) {
			$override = '[TEST] ' . $override;
		}

		if ( 'subject' === $field ) {
			return self::substitute_placeholders( $override, $vars );
		}

		// A full HTML document saved before bodies were wrapped stays as it was.
		if ( false !== stripos( $override, '<html' ) ) {
			return self::substitute_placeholders( $override, $vars );
		}

		return self::wrap_body( $event, $override, $vars );
	}

	/**
	 * Put a saved body inside the shared header and footer, like the default mail.
	 *
	 * The owner's text keeps the branding, the "sent by" line and, on marketing
	 * mail, the preferences link. Values from members are escaped here because
	 * they land inside HTML.
	 *
	 * @param string               $event Event key.
	 * @param string               $text  Saved body.
	 * @param array<string, mixed> $vars  Live template variables.
	 * @return string
	 */
	private static function wrap_body( $event, $text, array $vars ) {
		$safe = array();
		foreach ( $vars as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$safe[ $key ] = '_url' === substr( (string) $key, -4 ) ? esc_url( (string) $value ) : esc_html( (string) $value );
			}
		}
		$inner = wpautop( wp_kses_post( self::substitute_placeholders( $text, $safe ) ) );

		$map  = self::get_event_map();
		$args = array_merge(
			array(
				'colors'          => \WBListora\Workflow\Notifications::get_palette(),
				'variant'         => 'info',
				'logo_url'        => '',
				'site_name'       => get_bloginfo( 'name' ),
				'site_url'        => home_url( '/' ),
				'is_marketing'    => false,
				'unsubscribe_url' => '',
				'footer_text'     => '',
			),
			$vars,
			array( 'header_title' => $map[ $event ]['label'] ?? '' )
		);

		ob_start();
		wb_listora_get_template( 'emails/parts/header.php', $args );
		echo '<tr><td style="padding:2rem;font-size:0.95rem;line-height:1.6;color:' . esc_attr( $args['colors']['text_muted'] ) . ';">' . $inner . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $inner passed wp_kses_post with escaped values.
		wb_listora_get_template( 'emails/parts/footer.php', $args );
		return (string) ob_get_clean();
	}

	/**
	 * Read a single saved override field for an event.
	 *
	 * @param string $event Event key.
	 * @param string $field 'subject' or 'body'.
	 * @return string Override value, or '' when none is saved.
	 */
	public static function get_override( $event, $field ) {
		$all = self::get_overrides();

		if ( empty( $all[ $event ][ $field ] ) ) {
			return '';
		}

		return (string) $all[ $event ][ $field ];
	}

	/**
	 * The parts of one email's own text that are worth keeping; an empty part follows the default.
	 *
	 * @param array<string, mixed> $raw Subject and body as sent, unslashed.
	 * @return array{subject?:string, body?:string}
	 */
	private static function clean( array $raw ): array {
		$entry   = array();
		$subject = sanitize_text_field( (string) ( $raw['subject'] ?? '' ) );
		$body    = wp_kses_post( (string) ( $raw['body'] ?? '' ) );
		if ( '' !== $subject ) {
			$entry['subject'] = $subject;
		}
		if ( '' !== trim( $body ) ) {
			$entry['body'] = $body;
		}
		return $entry;
	}

	/**
	 * Change the text of one email. The other emails keep theirs.
	 *
	 * @since 2.3.0
	 *
	 * @param string               $event   Event key from get_event_map().
	 * @param array<string, mixed> $changes Subject, body or both, unslashed. An empty one goes back to the default.
	 * @return void
	 */
	public static function set_override( string $event, array $changes ): void {
		$all   = self::get_overrides();
		$entry = self::clean( array_merge( $all[ $event ] ?? array(), $changes ) );
		unset( $all[ $event ] );
		if ( $entry ) {
			$all[ $event ] = $entry;
		}
		update_option( self::OPTION_KEY, $all, false );
	}

	/**
	 * Read the full overrides map.
	 *
	 * @return array<string, array{subject?:string, body?:string}>
	 */
	public static function get_overrides() {
		$value = get_option( self::OPTION_KEY, array() );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Substitute `{placeholder}` tokens in an override string from `$vars`.
	 *
	 * Unknown tokens are left as-is so a typo is visible rather than silently
	 * blanked. Values are cast to string; nothing is escaped here because the
	 * subject is plain text and the body is already kses-sanitized on save.
	 *
	 * @param string               $template Override string with `{token}`s.
	 * @param array<string, mixed> $vars     Replacement values.
	 * @return string
	 */
	private static function substitute_placeholders( $template, array $vars ) {
		return preg_replace_callback(
			'/\{([a-z0-9_]+)\}/',
			static function ( $matches ) use ( $vars ) {
				$key = $matches[1];

				if ( ! array_key_exists( $key, $vars ) || is_array( $vars[ $key ] ) ) {
					return $matches[0];
				}

				return (string) $vars[ $key ];
			},
			$template
		);
	}

	/**
	 * The canonical notification event map.
	 *
	 * Mirrors the events Notifications fires (and the Settings → Notifications
	 * toggle groups), PLUS `review_reminder` and `listing_verify_email`. Each
	 * event carries its display label, a one-line description, and the list of
	 * placeholders that are meaningful for that event (drives the legend).
	 *
	 * @return array<string, array<string, mixed>> Event => group, label, desc, to, placeholders, source.
	 */
	public static function get_event_map() {
		// Placeholders shared by every event (header/footer + site identity).
		$common = array( 'site_name', 'site_url' );

		$map = array(
			// ── Listings ──.
			'listing_submitted'     => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Site admin', 'wb-listora' ),
				'label'        => __( 'New listing submitted', 'wb-listora' ),
				'desc'         => __( 'Sent to admin when a new listing is submitted for review, or published without one.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'author_name', 'admin_url', 'listing_type', 'status' ),
			),
			'listing_pending_admin' => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Site admin', 'wb-listora' ),
				'label'        => __( 'Listing pending admin review', 'wb-listora' ),
				'desc'         => __( 'Sent to admin when a listing enters the moderation queue.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'author_name', 'admin_review_url', 'listing_type' ),
			),
			'lead_received'         => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'New message from a visitor', 'wb-listora' ),
				'desc'         => __( 'Sent to the listing owner when someone uses the contact form. Replying reaches the sender. Every message is also saved under Leads.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'sender_name', 'sender_email', 'sender_phone', 'message', 'dashboard_url' ),
			),
			'listing_reported'      => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Admins and moderators', 'wb-listora' ),
				'label'        => __( 'Listing reported', 'wb-listora' ),
				'desc'         => __( 'Sent to administrators and moderators when a visitor reports a listing: for the first report, then for every fifth (5th, 10th and so on). Every report is still counted in the Reports column. The listing owner is deliberately not a recipient.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'admin_review_url', 'report_reason', 'report_count' ),
			),
			'member_reported'       => array(
				'group'        => __( 'Members', 'wb-listora' ),
				'to'           => __( 'Admins', 'wb-listora' ),
				'label'        => __( 'Member reported', 'wb-listora' ),
				'desc'         => __( 'Sent to administrators, and other staff who can open the member\'s profile, when a member reports another member from the app: for the first report, then for every fifth. It names no one; the link opens the reported member\'s profile.', 'wb-listora' ),
				'placeholders' => array( 'admin_review_url', 'report_reason', 'report_count' ),
			),
			'listing_approved'      => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Listing approved', 'wb-listora' ),
				'desc'         => __( 'Sent to listing owner when their listing is published.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'author_name', 'dashboard_url' ),
			),
			'listing_rejected'      => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Listing rejected', 'wb-listora' ),
				'desc'         => __( 'Sent to listing owner with admin feedback.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'author_name', 'edit_url', 'rejection_reason', 'rejection_note', 'admin_notes' ),
			),
			'listing_expired'       => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Listing expired', 'wb-listora' ),
				'desc'         => __( 'Sent to listing owner when their listing expires and is unpublished.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'author_name', 'renew_url', 'expiry_date' ),
			),
			'listing_expiring_soon' => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Expiration reminder', 'wb-listora' ),
				'desc'         => __( 'Sent 7 days and 1 day before a listing expires.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'author_name', 'renew_url', 'days', 'expiry_date' ),
			),
			'listing_renewed'       => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Listing renewed', 'wb-listora' ),
				'desc'         => __( 'Sent to listing owner when their listing is renewed.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'author_name', 'new_expiry_date' ),
			),
			'draft_reminder'        => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Draft reminder', 'wb-listora' ),
				'desc'         => __( 'Nudge email for listings still in draft 48+ hours.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'author_name', 'edit_url', 'dashboard_url', 'user_name' ),
			),

			// ── Reviews ──.
			'review_received'       => array(
				'group'        => __( 'Reviews', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'New review received', 'wb-listora' ),
				'desc'         => __( 'Sent to listing owner when they receive a new review.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'reviewer_name', 'review_rating', 'review_title', 'review_content', 'author_name' ),
			),
			'review_pending'        => array(
				'group'        => __( 'Reviews', 'wb-listora' ),
				'to'           => __( 'Site admin', 'wb-listora' ),
				'label'        => __( 'Review waiting for approval', 'wb-listora' ),
				'desc'         => __( 'Sent to admin when a new or edited review waits for approval. Not sent when reviews are approved automatically.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'reviewer_name', 'review_rating', 'review_title', 'review_content', 'admin_url' ),
			),
			'review_reply'          => array(
				'group'        => __( 'Reviews', 'wb-listora' ),
				'to'           => __( 'Reviewer', 'wb-listora' ),
				'label'        => __( 'Owner replied to review', 'wb-listora' ),
				'desc'         => __( 'Sent to the reviewer when the listing owner responds.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'reviewer_name', 'owner_name', 'reply_text' ),
			),
			'review_helpful'        => array(
				'group'        => __( 'Reviews', 'wb-listora' ),
				'to'           => __( 'Reviewer', 'wb-listora' ),
				'label'        => __( 'Helpful-vote milestone', 'wb-listora' ),
				'desc'         => __( 'Sent to the reviewer when their review reaches a helpful-vote milestone.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'reviewer_name', 'milestone', 'helpful_count' ),
			),
			'weekly_summary'        => array(
				'group'        => __( 'Listings', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Weekly summary', 'wb-listora' ),
				'desc'         => __( 'Sent on Monday morning to owners whose listings had views, clicks, leads or reviews in the last seven days: the week against the one before, and any lead still waiting for a reply. Quiet weeks send nothing. Owners can stop it from the email or their dashboard.', 'wb-listora' ),
				'placeholders' => array( 'owner_name', 'listing_title', 'listing_count', 'period_label', 'waiting_name', 'dashboard_url' ),
			),
			'review_reminder'       => array(
				'group'        => __( 'Reviews', 'wb-listora' ),
				'to'           => __( 'Listing owner', 'wb-listora' ),
				'label'        => __( 'Reply reminder', 'wb-listora' ),
				'desc'         => __( 'Sent to the owner when reviews are waiting for a reply.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'author_name', 'pending_count', 'dashboard_url' ),
			),

			// ── Claims ──.
			'claim_submitted'       => array(
				'group'        => __( 'Claims', 'wb-listora' ),
				'to'           => __( 'Site admin', 'wb-listora' ),
				'label'        => __( 'Claim submitted', 'wb-listora' ),
				'desc'         => __( 'Sent to admin when a claim is filed on a listing.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'claimant_name', 'claimant_email', 'admin_review_url', 'admin_url' ),
			),
			'claim_approved'        => array(
				'group'        => __( 'Claims', 'wb-listora' ),
				'to'           => __( 'Claimant', 'wb-listora' ),
				'label'        => __( 'Claim approved', 'wb-listora' ),
				'desc'         => __( 'Sent to the claimant when their claim is accepted.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'listing_url', 'claimant_name', 'author_name', 'dashboard_url' ),
			),
			'claim_rejected'        => array(
				'group'        => __( 'Claims', 'wb-listora' ),
				'to'           => __( 'Claimant', 'wb-listora' ),
				'label'        => __( 'Claim rejected', 'wb-listora' ),
				'desc'         => __( 'Sent to the claimant when their claim is denied.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'claimant_name', 'admin_notes', 'author_name' ),
			),

			// ── Account ──.
			'listing_verify_email'  => array(
				'group'        => __( 'Account', 'wb-listora' ),
				'to'           => __( 'Submitter', 'wb-listora' ),
				'label'        => __( 'Verify email to publish', 'wb-listora' ),
				'desc'         => __( 'Sent to a guest submitter asking them to verify their email.', 'wb-listora' ),
				'placeholders' => array( 'listing_title', 'user_name', 'verify_url', 'author_name', 'expiry_hours' ),
			),
		);

		// Append the common placeholders to every event so the legend is complete.
		foreach ( $map as $event => $cfg ) {
			$map[ $event ]['placeholders'] = array_values(
				array_unique( array_merge( $cfg['placeholders'], $common ) )
			);
			$map[ $event ]['source']       = 'free';
		}

		/**
		 * Filter the emails on Settings > Notifications. Pro adds its own;
		 * each needs group, label, desc, to, placeholders and a non-'free'
		 * source, and answers wb_listora_notification_preview for its events.
		 * The saved template reaches an added email through the
		 * wb_listora_email_subject_{event} / wb_listora_email_content_{event}
		 * filters, which its sender must apply.
		 *
		 * @since 1.9.0
		 *
		 * @param array $map Event => settings.
		 */
		return (array) apply_filters( 'wb_listora_notification_events', $map );
	}

	/**
	 * Group the event map by its `group` label, preserving event order.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function get_grouped_events() {
		$grouped = array();

		foreach ( self::get_event_map() as $event => $cfg ) {
			$grouped[ $cfg['group'] ][ $event ] = $cfg;
		}

		return $grouped;
	}

	/**
	 * Enqueue the editor stylesheet + script on the settings page only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook_suffix ) {
		// The settings page lives under the Listora menu; its hook suffix
		// contains the page slug. Bail on every other admin screen so we never
		// leak the stylesheet portfolio-wide.
		if ( false === strpos( (string) $hook_suffix, self::PAGE_SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'listora-email-templates',
			WB_LISTORA_PLUGIN_URL . 'assets/css/admin/email-templates.css',
			array( 'listora-settings' ),
			WB_LISTORA_VERSION
		);

		wp_enqueue_script(
			'listora-email-templates',
			WB_LISTORA_PLUGIN_URL . 'assets/js/admin/email-templates.js',
			array(),
			WB_LISTORA_VERSION,
			true
		);
	}

	/**
	 * The nonce the editors post with; printed once per Notifications tab.
	 *
	 * @return void
	 */
	public static function nonce_field(): void {
		wp_nonce_field( self::NONCE_ACTION, '_wb_listora_email_templates_nonce', false );
	}

	/**
	 * Whether an event has a saved template.
	 *
	 * @param string $event Event key.
	 * @return bool
	 */
	public static function is_customized( $event ) {
		return '' !== self::get_override( $event, 'subject' ) || '' !== self::get_override( $event, 'body' );
	}

	/**
	 * One event's template editor: subject, body, placeholders and reset.
	 * Rendered in the event's row on Settings > Notifications.
	 *
	 * @param string               $event Event key.
	 * @param array<string, mixed> $cfg   Event settings from get_event_map().
	 * @return void
	 */
	public static function render_editor( $event, array $cfg ): void {
		$subject_id = 'listora-email-subject-' . $event;
		$body_id    = 'listora-email-body-' . $event;
		$legend_id  = 'listora-email-legend-' . $event;
		?>
		<div class="listora-email-templates__body">
			<p class="listora-email-templates__field">
				<label class="listora-email-templates__field-label" for="<?php echo esc_attr( $subject_id ); ?>"><?php esc_html_e( 'Subject', 'wb-listora' ); ?></label>
				<input type="text" class="regular-text listora-email-templates__subject" id="<?php echo esc_attr( $subject_id ); ?>" name="email_templates[<?php echo esc_attr( $event ); ?>][subject]" value="<?php echo esc_attr( self::get_override( $event, 'subject' ) ); ?>" placeholder="<?php esc_attr_e( 'Leave blank to keep the built-in subject', 'wb-listora' ); ?>" aria-describedby="<?php echo esc_attr( $legend_id ); ?>" />
			</p>
			<p class="listora-email-templates__field">
				<label class="listora-email-templates__field-label" for="<?php echo esc_attr( $body_id ); ?>"><?php esc_html_e( 'Message', 'wb-listora' ); ?></label>
				<textarea class="large-text code listora-email-templates__textarea" id="<?php echo esc_attr( $body_id ); ?>" name="email_templates[<?php echo esc_attr( $event ); ?>][body]" rows="6" placeholder="<?php esc_attr_e( 'Leave blank to keep the built-in message', 'wb-listora' ); ?>" aria-describedby="<?php echo esc_attr( $legend_id ); ?>"><?php echo esc_textarea( self::get_override( $event, 'body' ) ); ?></textarea>
			</p>
			<div class="listora-email-templates__legend" id="<?php echo esc_attr( $legend_id ); ?>">
				<span class="listora-email-templates__legend-label"><?php esc_html_e( 'Placeholders (click to copy):', 'wb-listora' ); ?></span>
				<?php foreach ( (array) ( $cfg['placeholders'] ?? array() ) as $placeholder ) : ?>
					<code class="listora-email-templates__placeholder">{<?php echo esc_html( (string) $placeholder ); ?>}</code>
				<?php endforeach; ?>
			</div>
			<?php if ( self::is_customized( $event ) ) : ?>
				<p class="listora-email-templates__actions">
					<label class="listora-email-templates__reset">
						<input type="checkbox" name="email_templates_reset[<?php echo esc_attr( $event ); ?>]" value="1" />
						<?php esc_html_e( 'Go back to the built-in email on save', 'wb-listora' ); ?>
					</label>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Persist the editor fields to the non-autoloaded overrides option.
	 *
	 * Runs on admin_init during the Notifications tab's options.php save, so
	 * it never redirects: options.php does that, and reports the outcome.
	 *
	 * @return void
	 */
	public static function save() {
		if ( ! isset( $_POST['_wb_listora_email_templates_nonce'] ) || ! current_user_can( 'manage_listora_settings' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wb_listora_email_templates_nonce'] ) ), self::NONCE_ACTION ) ) {
			add_settings_error( 'wb_listora_email_templates', 'invalid_nonce', __( 'Email templates were not saved: the page expired. Reload and try again.', 'wb-listora' ) );
			return;
		}

		$valid_events = array_keys( self::get_event_map() );

		// Reset flags — events the owner asked to restore to default.
		$reset = array();
		if ( isset( $_POST['email_templates_reset'] ) && is_array( $_POST['email_templates_reset'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only keys are read; values are presence flags validated against the known event list below.
			$reset = array_keys( wp_unslash( $_POST['email_templates_reset'] ) );
			$reset = array_map( 'sanitize_key', $reset );
		}

		$raw = array();
		if ( isset( $_POST['email_templates'] ) && is_array( $_POST['email_templates'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is individually unslashed + sanitized in the loop below.
			$raw = wp_unslash( $_POST['email_templates'] );
		}

		$overrides = array();

		foreach ( $valid_events as $event ) {
			// Skip events flagged for reset — they fall through to defaults.
			if ( in_array( $event, $reset, true ) ) {
				continue;
			}

			$entry = self::clean( (array) ( $raw[ $event ] ?? array() ) );

			// Only store events that actually have an override — keeps the
			// option lean and "absent === default" semantics intact.
			if ( ! empty( $entry ) ) {
				$overrides[ $event ] = $entry;
			}
		}

		// Non-autoloaded (AUD-F6 pattern): read only on admin save + at send
		// time, never on every page load. `false` = do not autoload.
		update_option( self::OPTION_KEY, $overrides, false );
	}
}
