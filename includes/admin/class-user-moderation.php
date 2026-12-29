<?php
/**
 * Suspend / reinstate a member, from the WordPress Users screens owners
 * already use rather than a new Listora page.
 *
 *   - Users LIST: a status column and one-click, nonce-protected Suspend /
 *     Reinstate row actions (the fast path).
 *   - User PROFILE: a checkbox plus a reason, saved with the profile.
 *
 * Gated on `moderate_listora_reviews` (the "you handle abuse here" cap), so
 * a moderator need not escalate to the owner.
 *
 * @package WBListora\Admin
 * @since   1.5.0
 */

namespace WBListora\Admin;

use WBListora\Core\Capabilities;
use WBListora\Core\Member_Reports;
use WBListora\Core\Member_Suspension;

defined( 'ABSPATH' ) || exit;

/**
 * Member suspension controls on the WordPress Users screens.
 */
class User_Moderation {

	/**
	 * Query arg carrying the action.
	 */
	const ACTION_ARG = 'listora_member_action';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_column' ), 10, 3 );
		add_filter( 'user_row_actions', array( $this, 'add_row_actions' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'handle_row_action' ) );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_filter( 'views_users', array( $this, 'add_reported_view' ) );
		add_action( 'pre_get_users', array( $this, 'filter_reported' ) );

		// Bulk actions: a spam wave arrives as a dozen accounts at once, and
		// clicking one row at a time is how a moderation tool loses to the
		// problem it exists for.
		add_filter( 'bulk_actions-users', array( $this, 'add_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-users', array( $this, 'handle_bulk_action' ), 10, 3 );

		// Profile screen: the reason field.
		add_action( 'edit_user_profile', array( $this, 'render_profile_field' ) );
		add_action( 'show_user_profile', array( $this, 'render_profile_field' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_profile_field' ) );
		add_action( 'personal_options_update', array( $this, 'save_profile_field' ) );
	}

	/**
	 * Whether the current user may suspend members.
	 *
	 * @return bool
	 */
	public static function can_moderate(): bool {
		/**
		 * Filters who may suspend or reinstate a member.
		 *
		 * @since 1.5.0
		 *
		 * @param bool $can Whether the current user may moderate members.
		 */
		return (bool) apply_filters(
			'wb_listora_can_moderate_members',
			current_user_can( Capabilities::CAP_MODERATE_REVIEWS )
		);
	}

	/**
	 * Whether this member may be suspended by the current user: never yourself,
	 * never a fellow moderator, and on a network never someone of another site only.
	 *
	 * @since 2.1.3
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function can_target( int $user_id ): bool {
		return get_current_user_id() !== $user_id
			&& ( is_user_member_of_blog( $user_id ) || is_super_admin() )
			&& ! user_can( $user_id, Capabilities::CAP_MODERATE_REVIEWS );
	}

	/**
	 * Whether the current user may clear the reports about this member: who may suspend them, and for a fellow
	 * moderator who may edit their account. Never your own.
	 *
	 * @since 2.3.1
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function can_clear_reports( int $user_id ): bool {
		return self::can_moderate()
			&& ( self::can_target( $user_id ) || ( get_current_user_id() !== $user_id && current_user_can( 'edit_user', $user_id ) ) );
	}

	/**
	 * Reported (N) link above the Users list.
	 *
	 * @param array<string,string> $views Existing views.
	 * @return array<string,string>
	 */
	public function add_reported_view( $views ) {
		if ( ! self::can_moderate() ) {
			return $views;
		}

		$query = Member_Reports::query( 1, 1 );
		$total = (int) $query->get_total();
		if ( $total < 1 && ! $this->wants_reported() ) {
			return $views;
		}

		if ( $this->wants_reported() && isset( $views['all'] ) ) {
			$views['all'] = str_replace( array( ' class="current"', ' aria-current="page"' ), '', $views['all'] ); // Core marks All when no role is chosen.
		}
		$views['listora_reported'] = sprintf(
			'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
			esc_url( add_query_arg( 'listora_reported', '1', admin_url( 'users.php' ) ) ),
			$this->wants_reported() ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Reported', 'wb-listora' ),
			esc_html( number_format_i18n( $total ) )
		);

		return $views;
	}

	/**
	 * Limit the Users list to reported members when that link is open.
	 *
	 * @param \WP_User_Query $query Query.
	 * @return void
	 */
	public function filter_reported( $query ): void {
		if ( ! is_admin() || ! $this->wants_reported() || ! self::can_moderate() ) {
			return;
		}

		$query->set( 'meta_key', Member_Reports::meta_key() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed meta_key.
		$query->set( 'meta_compare', 'EXISTS' );
	}

	/**
	 * Whether the Reported link is the open view on the Users screen.
	 *
	 * @return bool
	 */
	private function wants_reported(): bool {
		global $pagenow;

		return 'users.php' === $pagenow && ! empty( $_GET['listora_reported'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only list filter.
	}

	/**
	 * Add the status column.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public function add_column( $columns ) {
		if ( ! self::can_moderate() ) {
			return $columns;
		}

		$columns['listora_member_status'] = __( 'Listora', 'wb-listora' );

		return $columns;
	}

	/**
	 * Render the status cell.
	 *
	 * Only says something when there IS something to say. A column that prints
	 * "Active" on every row is noise on a 2,000-member site; the useful signal
	 * is the handful that are not.
	 *
	 * @param string $output      Current output.
	 * @param string $column_name Column being rendered.
	 * @param int    $user_id     User for this row.
	 * @return string
	 */
	public function render_column( $output, $column_name, $user_id ) {
		if ( 'listora_member_status' !== $column_name ) {
			return $output;
		}

		$user_id = (int) $user_id;
		$flagged = count( Member_Reports::get( $user_id ) );
		$note    = $flagged
			? '<br /><span class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of reports. */
					_n( '%d report', '%d reports', $flagged, 'wb-listora' ),
					$flagged
				)
			) . '</span>'
			: '';

		if ( Member_Suspension::is_suspended( $user_id ) ) {
			$since  = (string) get_user_meta( $user_id, Member_Suspension::META_SINCE, true );
			$reason = (string) get_user_meta( $user_id, Member_Suspension::META_REASON, true );

			$label = '<span class="listora-member-status listora-member-status--suspended">'
				. esc_html__( 'Suspended', 'wb-listora' ) . '</span>';

			if ( $since ) {
				$label .= '<br /><span class="description">' . esc_html(
					sprintf(
						/* translators: %s: human-readable time difference, e.g. "3 days". */
						__( '%s ago', 'wb-listora' ),
						human_time_diff( (int) strtotime( $since ) )
					)
				) . '</span>';
			}

			if ( $reason ) {
				$label .= '<br /><span class="description">' . esc_html( wp_trim_words( $reason, 12 ) ) . '</span>';
			}

			return $label . $note;
		}

		if ( function_exists( 'wb_listora_is_account_deactivated' ) && wb_listora_is_account_deactivated( $user_id ) ) {
			// Worth distinguishing: this one the MEMBER chose, so an owner
			// should not read it as a moderation decision they forgot making.
			return '<span class="listora-member-status listora-member-status--deactivated">'
				. esc_html__( 'Deactivated by member', 'wb-listora' ) . '</span>' . $note;
		}

		return $flagged ? '<span class="listora-member-status">' . esc_html__( 'Reported', 'wb-listora' ) . '</span>' . $note : '&mdash;';
	}

	/**
	 * Add Suspend / Reinstate row actions.
	 *
	 * @param array<string,string> $actions Existing row actions.
	 * @param \WP_User             $user    User for this row.
	 * @return array<string,string>
	 */
	public function add_row_actions( $actions, $user ) {
		if ( ! self::can_moderate() || ! $user instanceof \WP_User ) {
			return $actions;
		}

		// Never offer it against yourself, or against someone who can moderate
		// — suspending a fellow moderator is not a row-action-sized decision.
		if ( ! self::can_target( (int) $user->ID ) ) {
			return $actions;
		}

		$suspended = Member_Suspension::is_suspended( (int) $user->ID );
		$action    = $suspended ? 'unsuspend' : 'suspend';

		$url = wp_nonce_url(
			add_query_arg(
				array(
					self::ACTION_ARG => $action,
					'user'           => (int) $user->ID,
				),
				admin_url( 'users.php' )
			),
			'listora_member_' . $action . '_' . (int) $user->ID
		);

		$actions[ 'listora_' . $action ] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			$suspended ? esc_html__( 'Reinstate', 'wb-listora' ) : esc_html__( 'Suspend', 'wb-listora' )
		);

		return $actions;
	}

	/**
	 * Handle the row action.
	 *
	 * @return void
	 */
	public function handle_row_action(): void {
		if ( ! isset( $_GET[ self::ACTION_ARG ], $_GET['user'] ) ) {
			return;
		}

		$action  = sanitize_key( wp_unslash( $_GET[ self::ACTION_ARG ] ) );
		$user_id = absint( wp_unslash( $_GET['user'] ) );

		if ( ! in_array( $action, array( 'suspend', 'unsuspend' ), true ) || $user_id <= 0 ) {
			return;
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'listora_member_' . $action . '_' . $user_id ) ) {
			return;
		}

		if ( ! self::can_moderate() ) {
			return;
		}

		// Same two guards as the row action, re-checked server-side: the URL
		// can be typed, and a nonce only proves intent, not permission.
		if ( ! self::can_target( $user_id ) ) {
			return;
		}

		if ( 'suspend' === $action ) {
			Member_Suspension::suspend( $user_id );
		} else {
			Member_Suspension::unsuspend( $user_id );
		}

		wp_safe_redirect(
			add_query_arg(
				array( 'listora_member_done' => $action ),
				admin_url( 'users.php' )
			)
		);
		exit;
	}

	/**
	 * Offer Suspend / Reinstate as bulk actions.
	 *
	 * @param array<string,string> $actions Existing bulk actions.
	 * @return array<string,string>
	 */
	public function add_bulk_actions( $actions ) {
		if ( ! self::can_moderate() ) {
			return $actions;
		}

		$actions['listora_suspend']   = __( 'Suspend (Listora)', 'wb-listora' );
		$actions['listora_unsuspend'] = __( 'Reinstate (Listora)', 'wb-listora' );

		return $actions;
	}

	/**
	 * Apply a bulk suspend / reinstate.
	 *
	 * Skips yourself and anyone who can moderate, silently and per-user rather
	 * than refusing the whole batch: an owner who selected 30 accounts and
	 * happened to include a colleague should not have the other 29 fail. The
	 * notice reports how many were actually changed, so the skip is visible
	 * rather than a silent partial success.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $doaction    Chosen bulk action.
	 * @param int[]  $user_ids    Selected user IDs.
	 * @return string
	 */
	public function handle_bulk_action( $redirect_to, $doaction, $user_ids ) {
		if ( ! in_array( $doaction, array( 'listora_suspend', 'listora_unsuspend' ), true ) ) {
			return $redirect_to;
		}

		if ( ! self::can_moderate() ) {
			return $redirect_to;
		}

		$suspend = 'listora_suspend' === $doaction;
		$changed = 0;
		$skipped = 0;

		foreach ( (array) $user_ids as $user_id ) {
			$user_id = (int) $user_id;

			if ( ! self::can_target( $user_id ) ) {
				++$skipped;
				continue;
			}

			$done = $suspend
				? Member_Suspension::suspend( $user_id )
				: Member_Suspension::unsuspend( $user_id );

			if ( $done ) {
				++$changed;
			}
		}

		return add_query_arg(
			array(
				'listora_bulk_done'    => $suspend ? 'suspend' : 'unsuspend',
				'listora_bulk_changed' => $changed,
				'listora_bulk_skipped' => $skipped,
			),
			$redirect_to
		);
	}

	/**
	 * Confirm what happened, and say what it did NOT do.
	 *
	 * The second half matters more than the first: an owner who suspends
	 * someone reasonably wonders whether their reviews just vanished. Saying so
	 * up front prevents a support ticket and a panicked reinstate.
	 *
	 * @return void
	 */
	public function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of the result of an already-verified action.
		if ( isset( $_GET['listora_bulk_done'] ) ) {
			$bulk    = sanitize_key( wp_unslash( $_GET['listora_bulk_done'] ) );
			$changed = isset( $_GET['listora_bulk_changed'] ) ? absint( wp_unslash( $_GET['listora_bulk_changed'] ) ) : 0;
			$skipped = isset( $_GET['listora_bulk_skipped'] ) ? absint( wp_unslash( $_GET['listora_bulk_skipped'] ) ) : 0;

			if ( 'suspend' === $bulk ) {
				$text = sprintf(
					/* translators: %d: number of members suspended. */
					_n( '%d member suspended. They can still sign in and browse, but cannot post or edit. Existing content is untouched.', '%d members suspended. They can still sign in and browse, but cannot post or edit. Existing content is untouched.', $changed, 'wb-listora' ),
					$changed
				);
			} else {
				$text = sprintf(
					/* translators: %d: number of members reinstated. */
					_n( '%d member reinstated.', '%d members reinstated.', $changed, 'wb-listora' ),
					$changed
				);
			}

			if ( $skipped > 0 ) {
				// Never let a partial result look total.
				$text .= ' ' . sprintf(
					/* translators: %d: number of users skipped. */
					_n( '%d was skipped (yourself, or another moderator).', '%d were skipped (yourself, or other moderators).', $skipped, 'wb-listora' ),
					$skipped
				);
			}

			printf( '<div class="notice listora-notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $text ) );

			return;
		}

		if ( ! isset( $_GET['listora_member_done'] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin notice parameter, no state change
		$done = sanitize_key( wp_unslash( $_GET['listora_member_done'] ) );

		if ( 'suspend' === $done ) {
			$message = __( 'Member suspended. They can still sign in and browse, but cannot post or edit anything. Their existing reviews and listings are untouched.', 'wb-listora' );
		} elseif ( 'unsuspend' === $done ) {
			$message = __( 'Member reinstated. They can post again.', 'wb-listora' );
		} else {
			return;
		}

		printf(
			'<div class="notice listora-notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * Render the suspension field on the user profile screen.
	 *
	 * @param \WP_User $user User being edited.
	 * @return void
	 */
	public function render_profile_field( $user ): void {
		if ( ! $user instanceof \WP_User || ! self::can_moderate() ) {
			return;
		}

		// Your own profile is not where you suspend yourself.
		if ( (int) $user->ID === get_current_user_id() ) {
			return;
		}

		// A fellow moderator cannot be suspended here; only the reports about them are shown.
		$can_suspend = self::can_target( (int) $user->ID );
		$reports     = Member_Reports::get( (int) $user->ID );
		if ( ! $can_suspend && ! $reports ) {
			return;
		}

		$suspended = Member_Suspension::is_suspended( (int) $user->ID );
		$reason    = (string) get_user_meta( $user->ID, Member_Suspension::META_REASON, true );
		?>
		<h2><?php esc_html_e( 'Listora moderation', 'wb-listora' ); ?></h2>
		<?php wp_nonce_field( 'listora_member_profile_' . (int) $user->ID, 'listora_member_profile_nonce' ); ?>
		<table class="form-table" role="presentation">
			<?php if ( $can_suspend ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Suspend member', 'wb-listora' ); ?></th>
				<td>
					<label for="listora_member_suspended">
						<input
							type="checkbox"
							name="listora_member_suspended"
							id="listora_member_suspended"
							value="1"
							<?php checked( $suspended ); ?>
						/>
						<?php esc_html_e( 'Prevent this member from posting or editing content', 'wb-listora' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'They can still sign in and browse. Existing reviews and listings stay published - remove those separately if you need to.', 'wb-listora' ); ?>
					</p>

					<p style="margin-top:1em;">
						<label for="listora_member_suspended_reason">
							<strong><?php esc_html_e( 'Reason (optional)', 'wb-listora' ); ?></strong>
						</label><br />
						<textarea
							name="listora_member_suspended_reason"
							id="listora_member_suspended_reason"
							rows="3"
							cols="50"
							class="regular-text"
						><?php echo esc_html( $reason ); ?></textarea>
					</p>
					<p class="description">
						<?php esc_html_e( 'Recorded for your own reference and shown in the Users list. It is not emailed to the member.', 'wb-listora' ); ?>
					</p>
				</td>
			</tr>
			<?php endif; ?>
			<?php if ( $reports ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Reports', 'wb-listora' ); ?></th>
				<td>
					<ul>
						<?php foreach ( $reports as $report ) : ?>
							<?php $reporter = get_userdata( (int) ( $report['user_id'] ?? 0 ) ); ?>
							<li>
								<strong><?php echo esc_html( Member_Reports::reasons()[ $report['reason'] ?? '' ] ?? (string) ( $report['reason'] ?? '' ) ); ?></strong>
								<?php echo $reporter ? esc_html( '- ' . $reporter->display_name ) : ''; ?>
								<?php echo ! empty( $report['details'] ) ? '<br />' . esc_html( wb_listora_decode_text( $report['details'] ) ) : ''; ?>
							</li>
						<?php endforeach; ?>
					</ul>
					<label for="listora_member_clear_reports">
						<input type="checkbox" name="listora_member_clear_reports" id="listora_member_clear_reports" value="1" />
						<?php esc_html_e( 'Clear these reports when I update the profile', 'wb-listora' ); ?>
					</label>
				</td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
	}

	/**
	 * Save the profile field.
	 *
	 * @param int $user_id User being saved.
	 * @return void
	 */
	public function save_profile_field( $user_id ): void {
		$user_id = (int) $user_id;

		$nonce = isset( $_POST['listora_member_profile_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['listora_member_profile_nonce'] ) )
			: '';

		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'listora_member_profile_' . $user_id ) ) {
			return;
		}

		if ( ! self::can_moderate() || $user_id === get_current_user_id() ) {
			return;
		}

		if ( ! empty( $_POST['listora_member_clear_reports'] ) && self::can_clear_reports( $user_id ) ) {
			Member_Reports::clear( $user_id );
		}

		if ( user_can( $user_id, Capabilities::CAP_MODERATE_REVIEWS ) ) {
			return;
		}

		$wants_suspended = ! empty( $_POST['listora_member_suspended'] );
		$reason          = isset( $_POST['listora_member_suspended_reason'] )
			? wb_listora_clean_text( wp_unslash( $_POST['listora_member_suspended_reason'] ) )
			: '';

		if ( $wants_suspended ) {
			Member_Suspension::suspend( $user_id, $reason );
		} elseif ( Member_Suspension::is_suspended( $user_id ) ) {
			Member_Suspension::unsuspend( $user_id );
		}
	}
}
