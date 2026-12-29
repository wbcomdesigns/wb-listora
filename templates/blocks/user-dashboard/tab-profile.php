<?php
/**
 * User Dashboard — Profile/settings tab content.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/user-dashboard/tab-profile.php
 *
 * @package WBListora
 *
 * @var int    $user_id   Current user ID.
 * @var object $user      WP_User object.
 * @var array  $view_data Full view data array.
 */

defined( 'ABSPATH' ) || exit;

$view_data = $view_data ?? get_defined_vars();

$listora_phone        = (string) get_user_meta( $user_id, '_listora_phone', true );
$listora_social_links = get_user_meta( $user_id, '_listora_social_links', true );
$listora_social_links = is_array( $listora_social_links ) ? $listora_social_links : array();
$listora_platforms    = class_exists( '\\WBListora\\Core\\Field' ) ? \WBListora\Core\Field::social_link_platforms() : array();

do_action( 'wb_listora_before_dashboard_profile', $view_data );
?>
<div role="tabpanel" id="dash-panel-profile" aria-labelledby="dash-tab-profile" class="listora-dashboard__panel" data-wp-interactive="listora/directory" hidden>
	<?php
	// The confirmation link in the "confirm your new address" email lands here.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag, nothing is changed.
	if ( isset( $_GET['listora-email-confirmed'] ) ) :
		?>
		<div class="listora-return-notice" role="status">
			<strong><?php esc_html_e( 'Email address updated.', 'wb-listora' ); ?></strong>
			<?php
			printf(
				/* translators: %s: the member's new email address */
				esc_html__( 'Your account now uses %s.', 'wb-listora' ),
				esc_html( $user->user_email )
			);
			?>
		</div>
	<?php endif; ?>
	<form class="listora-dashboard__profile-form" method="post" action="" data-wp-on--submit="actions.saveProfile">
		<?php wp_nonce_field( 'listora_update_profile', 'listora_profile_nonce' ); ?>

		<?php
		/*
		 * The photo shown beside the member's name. WordPress draws it from
		 * Gravatar, or from BuddyPress when it is active, so the control sends
		 * the member to whichever owns it rather than adding a third upload path.
		 */
		$listora_profile_url = wb_listora_community_profile_url( (int) $user_id );
		$listora_avatar_url  = '' !== $listora_profile_url
			? trailingslashit( $listora_profile_url ) . 'profile/change-avatar/'
			: 'https://gravatar.com/profile';
		$listora_avatar_via  = '' !== $listora_profile_url
			? __( 'Managed in your community profile.', 'wb-listora' )
			: __( 'Managed by Gravatar, the profile photo service WordPress uses.', 'wb-listora' );
		?>
		<div class="listora-dashboard__avatar">
			<?php echo get_avatar( $user_id, 72, '', $user->display_name, array( 'class' => 'listora-dashboard__avatar-img' ) ); ?>
			<div class="listora-dashboard__avatar-text">
				<span class="listora-dashboard__avatar-title"><?php esc_html_e( 'Profile photo', 'wb-listora' ); ?></span>
				<span class="listora-dashboard__avatar-hint"><?php echo esc_html( $listora_avatar_via ); ?></span>
				<a class="listora-btn listora-btn--secondary listora-btn--sm" href="<?php echo esc_url( $listora_avatar_url ); ?>" target="_blank" rel="noopener">
					<?php esc_html_e( 'Change photo', 'wb-listora' ); ?>
				</a>
			</div>
		</div>

		<div class="listora-dashboard__profile-grid">
			<div class="listora-submission__field">
				<label for="listora-first-name" class="listora-submission__label"><?php esc_html_e( 'First name', 'wb-listora' ); ?></label>
				<input type="text" id="listora-first-name" name="first_name" class="listora-input"
					autocomplete="given-name"
					value="<?php echo esc_attr( $user->first_name ); ?>" />
			</div>

			<div class="listora-submission__field">
				<label for="listora-last-name" class="listora-submission__label"><?php esc_html_e( 'Last name', 'wb-listora' ); ?></label>
				<input type="text" id="listora-last-name" name="last_name" class="listora-input"
					autocomplete="family-name"
					value="<?php echo esc_attr( $user->last_name ); ?>" />
			</div>

			<div class="listora-submission__field">
				<label for="listora-display-name" class="listora-submission__label"><?php esc_html_e( 'Display Name', 'wb-listora' ); ?> <span class="required">*</span></label>
				<input type="text" id="listora-display-name" name="display_name" class="listora-input" maxlength="<?php echo esc_attr( (string) wb_listora_text_limits()['display_name'] ); ?>" required
					value="<?php echo esc_attr( $user->display_name ); ?>" />
			</div>

			<div class="listora-submission__field">
				<label for="listora-email" class="listora-submission__label"><?php esc_html_e( 'Email', 'wb-listora' ); ?> <span class="required">*</span></label>
				<input type="email" id="listora-email" name="email" class="listora-input" required
					value="<?php echo esc_attr( $user->user_email ); ?>" />
			</div>

			<div class="listora-submission__field">
				<label for="listora-current-password" class="listora-submission__label"><?php esc_html_e( 'Current password', 'wb-listora' ); ?></label>
				<input type="password" id="listora-current-password" name="current_password" class="listora-input"
					autocomplete="current-password" aria-describedby="listora-current-password-help" />
				<p id="listora-current-password-help" class="listora-submission__field-desc"><?php esc_html_e( 'Only needed to change your email address.', 'wb-listora' ); ?></p>
			</div>

			<div class="listora-submission__field">
				<label for="listora-phone" class="listora-submission__label"><?php esc_html_e( 'Phone', 'wb-listora' ); ?></label>
				<input type="tel" id="listora-phone" name="phone" class="listora-input"
					autocomplete="tel"
					placeholder="<?php esc_attr_e( 'e.g. +1 415 555 0123', 'wb-listora' ); ?>"
					value="<?php echo esc_attr( $listora_phone ); ?>" />
				<p class="listora-submission__hint"><?php esc_html_e( 'Private. Not shown on your listings.', 'wb-listora' ); ?></p>
			</div>

			<div class="listora-submission__field listora-submission__field--full">
				<label for="listora-website" class="listora-submission__label"><?php esc_html_e( 'Website', 'wb-listora' ); ?></label>
				<input type="url" id="listora-website" name="website" class="listora-input"
					autocomplete="url"
					placeholder="https://"
					value="<?php echo esc_attr( $user->user_url ); ?>" />
			</div>

			<div class="listora-submission__field listora-submission__field--full">
				<label for="listora-bio" class="listora-submission__label"><?php esc_html_e( 'Bio', 'wb-listora' ); ?></label>
				<textarea id="listora-bio" name="description" class="listora-input listora-submission__textarea" rows="3" maxlength="<?php echo esc_attr( (string) wb_listora_text_limits()['bio'] ); ?>"><?php echo esc_html( $user->description ); ?></textarea>
			</div>
		</div>

		<?php if ( ! empty( $listora_platforms ) ) : ?>
			<?php
			// The occasional parts fold to one row each; their fields still submit with the form.
			/* translators: 1: filled links, 2: all links. */
			$listora_added = __( '%1$s of %2$s added', 'wb-listora' );
			$listora_set   = count( array_filter( array_intersect_key( $listora_social_links, $listora_platforms ) ) );
			?>
		<details class="listora-dashboard__profile-section listora-dashboard__fold" data-fold-count="<?php echo esc_attr( $listora_added ); ?>">
			<summary>
				<h3 class="listora-dashboard__section-title"><?php esc_html_e( 'Social Links', 'wb-listora' ); ?></h3>
				<span class="listora-dashboard__fold-state"><?php echo esc_html( sprintf( $listora_added, number_format_i18n( $listora_set ), number_format_i18n( count( $listora_platforms ) ) ) ); ?></span>
				<svg class="listora-dashboard__fold-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
			</summary>
			<p class="listora-dashboard__section-desc"><?php esc_html_e( 'Optional. Add the links you want on your public profile.', 'wb-listora' ); ?></p>
			<div class="listora-dashboard__profile-grid">
				<?php
				foreach ( $listora_platforms as $platform_slug => $platform_label ) :
					$current  = isset( $listora_social_links[ $platform_slug ] ) ? (string) $listora_social_links[ $platform_slug ] : '';
					$input_id = 'listora-social-' . sanitize_html_class( $platform_slug );
					?>
					<div class="listora-submission__field">
						<label for="<?php echo esc_attr( $input_id ); ?>" class="listora-submission__label">
							<?php echo esc_html( $platform_label ); ?>
						</label>
						<input
							type="url"
							id="<?php echo esc_attr( $input_id ); ?>"
							name="social_links[<?php echo esc_attr( $platform_slug ); ?>]"
							class="listora-input"
							placeholder="https://"
							value="<?php echo esc_attr( $current ); ?>"
						/>
					</div>
				<?php endforeach; ?>
			</div>
		</details>
		<?php endif; ?>

		<?php
		$listora_events = \WBListora\REST\Dashboard_Controller::member_notification_events();
		$listora_on     = 0;
		foreach ( array_keys( $listora_events ) as $listora_event ) {
			$listora_on += '0' === get_user_meta( $user_id, '_listora_notify_' . $listora_event, true ) ? 0 : 1;
		}
		/* translators: 1: switches on, 2: all switches. */
		$listora_on_label = __( '%1$s of %2$s on', 'wb-listora' );
		?>
		<details id="listora-notifications" class="listora-dashboard__profile-section listora-dashboard__fold" data-fold-count="<?php echo esc_attr( $listora_on_label ); ?>">
			<summary>
				<h3 class="listora-dashboard__section-title"><?php esc_html_e( 'Email Notifications', 'wb-listora' ); ?></h3>
				<span class="listora-dashboard__fold-state"><?php echo esc_html( sprintf( $listora_on_label, number_format_i18n( $listora_on ), number_format_i18n( count( $listora_events ) ) ) ); ?></span>
				<svg class="listora-dashboard__fold-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
			</summary>

			<?php
			/*
			 * Grouped by the event key's prefix, so a Pro event added through
			 * the filter lands in the right group without a second registry.
			 */
			$notification_events   = $listora_events;
			$notification_groups   = array(
				'listing'  => __( 'My listings', 'wb-listora' ),
				'draft'    => __( 'My listings', 'wb-listora' ),
				'weekly'   => __( 'My listings', 'wb-listora' ),
				'review'   => __( 'Reviews', 'wb-listora' ),
				'claim'    => __( 'Claims', 'wb-listora' ),
				'credits'  => __( 'Credits and plans', 'wb-listora' ),
				'plan'     => __( 'Credits and plans', 'wb-listora' ),
				'need'     => __( 'Needs', 'wb-listora' ),
				'response' => __( 'Needs', 'wb-listora' ),
			);
			$notification_by_group = array();
			foreach ( $notification_events as $event_key => $event_label ) {
				$event_prefix = (string) strtok( (string) $event_key, '_' );
				// A paused or resumed listing is a credits matter, not a listing one.
				if ( in_array( $event_key, array( 'listing_paused', 'listing_resumed' ), true ) ) {
					$event_prefix = 'credits';
				}
				$group_label = $notification_groups[ $event_prefix ] ?? __( 'Other', 'wb-listora' );
				$notification_by_group[ $group_label ][ $event_key ] = $event_label;
			}
			foreach ( $notification_by_group as $group_label => $group_events ) :
				?>
			<fieldset class="listora-dashboard__notification-group">
				<legend class="listora-dashboard__notification-group-title"><?php echo esc_html( $group_label ); ?></legend>
				<?php
				foreach ( $group_events as $event_key => $event_label ) :
					$meta_key = '_listora_notify_' . $event_key;
					$meta_val = get_user_meta( $user_id, $meta_key, true );
					// Default to enabled (checked) when no preference has been saved.
					$checked = '' === $meta_val || '1' === $meta_val;
					?>
				<div class="listora-dashboard__notification-toggle">
					<span class="listora-dashboard__notification-label"><?php echo esc_html( $event_label ); ?></span>
					<label class="listora-toggle">
						<input type="checkbox" name="notification_prefs[<?php echo esc_attr( $event_key ); ?>]" value="1"
							class="listora-toggle__input" <?php checked( $checked ); ?> />
						<span class="listora-toggle__track"></span>
					</label>
				</div>
				<?php endforeach; ?>
			</fieldset>
			<?php endforeach; ?>
		</details>

	<?php
	/*
	 * Blocked members, so a block made from a review card can be undone.
	 * Sits above Save Changes so the button is the last thing on the tab. Its
	 * Unblock buttons are type="button" (an immediate REST action), so they never submit the form.
	 * Rendered server-side from the same source GET /me/blocks reads.
	 */
	$listora_blocked = array();
	if ( class_exists( '\WBListora\Core\Member_Blocks' ) ) {
		$listora_blocked_ids = \WBListora\Core\Member_Blocks::blocked_by( get_current_user_id() );
		wb_listora_prime_members( $listora_blocked_ids );
		foreach ( $listora_blocked_ids as $listora_blocked_id ) {
			$listora_blocked_user = get_user_by( 'id', $listora_blocked_id );
			if ( ! $listora_blocked_user ) {
				// Deleted since the block was made; the deleted_user hook purges
				// these, so this is only the window before that runs.
				continue;
			}
			$listora_blocked[] = $listora_blocked_user;
		}
	}
	?>
	<?php // Namespace must match the store: `listora/directory`, not `listora`. ?>
	<details class="listora-dashboard__section listora-dashboard__blocked listora-dashboard__fold" data-wp-interactive="listora/directory">
		<summary>
			<h3 class="listora-dashboard__section-title"><?php esc_html_e( 'Blocked Members', 'wb-listora' ); ?></h3>
			<span class="listora-dashboard__fold-state" data-none="<?php esc_attr_e( 'None', 'wb-listora' ); ?>"><?php echo esc_html( $listora_blocked ? number_format_i18n( count( $listora_blocked ) ) : __( 'None', 'wb-listora' ) ); ?></span>
			<svg class="listora-dashboard__fold-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
		</summary>
		<p class="listora-dashboard__section-desc">
			<?php esc_html_e( 'You will not see their reviews, and they cannot contact you. Blocking works in both directions.', 'wb-listora' ); ?>
		</p>

		<?php
		// Rendered even when hidden: unblocking the last member reveals it.
		wb_listora_render_empty_state(
			array(
				'icon'        => 'shield-check',
				'title'       => __( 'No blocked members', 'wb-listora' ),
				'description' => __( 'You can block a member from any review they have written.', 'wb-listora' ),
				'attrs'       => 'data-listora-blocked-empty' . ( empty( $listora_blocked ) ? '' : ' hidden' ),
			)
		);
		?>
		<?php if ( ! empty( $listora_blocked ) ) : ?>
			<ul class="listora-dashboard__blocked-list">
				<?php
				foreach ( $listora_blocked as $listora_blocked_user ) :
					$listora_blocked_name = wb_listora_review_author_name( (int) $listora_blocked_user->ID ); // As on their reviews: never the login.
					?>
				<li class="listora-dashboard__blocked-row">
					<img
						class="listora-dashboard__blocked-avatar"
						src="<?php echo esc_url( get_avatar_url( $listora_blocked_user->ID, array( 'size' => 48 ) ) ); ?>"
						alt=""
						width="24"
						height="24"
						loading="lazy"
					/>
					<span class="listora-dashboard__blocked-name"><?php echo esc_html( $listora_blocked_name ); ?></span>
					<button
						type="button"
						class="listora-btn listora-btn--secondary listora-dashboard__unblock-btn"
						data-wp-on--click="actions.unblockMember"
						data-wp-context='
						<?php
						echo esc_attr(
							wp_json_encode(
								array(
									'unblockUserId'   => (int) $listora_blocked_user->ID,
									'unblockUserName' => $listora_blocked_name,
								)
							)
						);
						?>
						'
						aria-label="
						<?php
						/* translators: %s: member display name. */
						echo esc_attr( sprintf( __( 'Unblock %s', 'wb-listora' ), $listora_blocked_name ) );
						?>
						"
					>
						<?php esc_html_e( 'Unblock', 'wb-listora' ); ?>
					</button>
				</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</details>

		<div class="listora-dashboard__profile-actions">
			<button type="submit" name="listora_update_profile" class="listora-btn listora-btn--primary">
				<?php esc_html_e( 'Save Changes', 'wb-listora' ); ?>
			</button>
		</div>
	</form>

	<?php
	// "Delete my account" (Account Deletion Standard): the warning, then the account password or an
	// emailed link. Once requested, the date and Cancel deletion. Administrators delete accounts in Users.
	if ( ! user_can( $user, 'manage_options' ) ) :
		$listora_deletion = \WBListora\Privacy\Account_Deletion::payload( (int) $user_id );
		$listora_has_pw   = \WBListora\Privacy\Account_Deletion::has_usable_password( $user );
		?>
	<section class="listora-dashboard__section listora-dashboard__delete" aria-labelledby="listora-delete-title">
		<h3 class="listora-dashboard__section-title" id="listora-delete-title"><?php esc_html_e( 'Delete account', 'wb-listora' ); ?></h3>
		<?php if ( 'none' !== $listora_deletion['status'] ) : ?>
			<p class="listora-dashboard__section-desc" role="status"><?php echo esc_html( $listora_deletion['message'] ); ?></p>
			<?php if ( 'pending' === $listora_deletion['status'] ) : // Once paused, the dashboard header carries the date and Cancel. ?>
				<?php if ( $listora_has_pw ) : // Waiting for the link: the password starts the wait now instead. ?>
			<form class="listora-dashboard__delete-form" novalidate data-wp-on--submit="actions.confirmAccountDeletion">
				<div class="listora-submission__field">
					<label class="listora-submission__label" for="listora-delete-password"><?php esc_html_e( 'Or enter your password to confirm now', 'wb-listora' ); ?></label>
					<input class="listora-input" type="password" id="listora-delete-password" name="password" autocomplete="current-password" required>
				</div>
				<p class="listora-dashboard__delete-error" role="alert" hidden></p>
				<div class="listora-dashboard__delete-actions">
					<button type="submit" class="listora-btn listora-btn--danger"><?php esc_html_e( 'Permanently delete my account', 'wb-listora' ); ?></button>
					<a class="listora-btn listora-btn--secondary" href="<?php echo esc_url( \WBListora\Privacy\Account_Deletion::cancel_url( (int) $user_id ) ); ?>"><?php esc_html_e( 'Cancel deletion', 'wb-listora' ); ?></a>
				</div>
			</form>
				<?php else : ?>
			<a class="listora-btn listora-btn--secondary" href="<?php echo esc_url( \WBListora\Privacy\Account_Deletion::cancel_url( (int) $user_id ) ); ?>"><?php esc_html_e( 'Cancel deletion', 'wb-listora' ); ?></a>
				<?php endif; ?>
			<?php endif; ?>
		<?php else : ?>
			<p class="listora-dashboard__section-desc"><?php echo esc_html( \WBListora\Privacy\Account_Deletion::wait_notice( 0 ) ); ?></p>
			<button type="button" class="listora-btn listora-btn--danger" aria-expanded="false" aria-controls="listora-delete-form" data-wp-on--click="actions.openAccountDeletion"><?php esc_html_e( 'Delete my account', 'wb-listora' ); ?></button>
			<form class="listora-dashboard__delete-form" id="listora-delete-form" hidden novalidate data-wp-on--submit="actions.confirmAccountDeletion">
				<?php if ( $listora_has_pw ) : ?>
				<div class="listora-submission__field">
					<label class="listora-submission__label" for="listora-delete-password"><?php esc_html_e( 'Enter your password to confirm', 'wb-listora' ); ?></label>
					<input class="listora-input" type="password" id="listora-delete-password" name="password" autocomplete="current-password" required>
				</div>
				<?php else : ?>
				<p class="listora-dashboard__section-desc"><?php esc_html_e( 'Your account has no password you can enter here. We will email you a confirmation link instead.', 'wb-listora' ); ?></p>
				<?php endif; ?>
				<p class="listora-dashboard__delete-error" role="alert" hidden></p>
				<div class="listora-dashboard__delete-actions">
					<?php if ( $listora_has_pw ) : ?>
					<button type="submit" class="listora-btn listora-btn--danger"><?php esc_html_e( 'Permanently delete my account', 'wb-listora' ); ?></button>
					<?php endif; ?>
					<button type="button" class="listora-btn <?php echo $listora_has_pw ? 'listora-btn--ghost' : 'listora-btn--danger'; ?>" data-wp-on--click="actions.sendAccountDeletionLink"><?php $listora_has_pw ? esc_html_e( 'I don\'t know my password', 'wb-listora' ) : esc_html_e( 'Email me a confirmation link', 'wb-listora' ); ?></button>
				</div>
			</form>
		<?php endif; ?>
	</section>
	<?php endif; ?>
</div>
<?php
do_action( 'wb_listora_after_dashboard_profile', $view_data );
