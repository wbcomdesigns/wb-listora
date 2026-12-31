<?php
/**
 * User Dashboard — My Listings tab content.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/user-dashboard/tab-listings.php
 *
 * @package WBListora
 *
 * @var int    $user_id       Current user ID.
 * @var string $default_tab   Default active tab slug.
 * @var array  $user_listings Array of WP_Post objects for user listings.
 * @var array  $status_map    Status label/class map.
 * @var array  $listing_views Per-listing view counts keyed by listing ID.
 * @var array  $view_data     Full view data array.
 */

defined( 'ABSPATH' ) || exit;

$view_data = $view_data ?? get_defined_vars();

// Defensive default — a theme override or an older caller may not pass
// listing_views. Keeps the per-row view-count read a safe array lookup.
$listing_views = isset( $listing_views ) && is_array( $listing_views ) ? $listing_views : array();

$listora_renewal_enabled = (bool) wb_listora_feature_enabled( 'renewal' );
$listora_renewal_window  = (int) wb_listora_get_setting( 'renewal_window_days', 7 );

// Server-side renewal filter state (blocks/user-dashboard/render.php). Older
// callers and theme overrides may not pass these; default to unfiltered.
$listings_filter    = isset( $listings_filter ) ? (string) $listings_filter : 'all';
$listings_total_all = isset( $listings_total_all ) ? (int) $listings_total_all : count( $user_listings );

// ─── Inline ADD / EDIT mode detection ───
// /dashboard/?tab=listings&action=add        → render submission block inline (new)
// /dashboard/?tab=listings&action=edit&id=X  → render submission block inline (edit X)
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameter, sanitized, no state change
$dash_action  = isset( $_GET['action'] ) ? sanitize_key( (string) $_GET['action'] ) : '';
$dash_edit_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
// phpcs:enable WordPress.Security.NonceVerification.Recommended
$inline_form_mode = '';
if ( 'add' === $dash_action ) {
	$inline_form_mode = 'add';
} elseif ( 'edit' === $dash_action && $dash_edit_id > 0 ) {
	$inline_form_mode = 'edit';
}

do_action( 'wb_listora_before_dashboard_listings', $view_data );
?>
<div role="tabpanel" id="dash-panel-listings" aria-labelledby="dash-tab-listings" class="listora-dashboard__panel"
	<?php echo 'listings' !== $default_tab ? 'hidden' : ''; ?>>

	<?php if ( $inline_form_mode ) : ?>
		<?php // ─── Inline Add / Edit form — render listora/listing-submission block inline ─── ?>
	<div class="listora-dashboard__inline-form">
		<div class="listora-dashboard__inline-form-head">
			<h3 class="listora-dashboard__section-title">
				<?php
				echo 'add' === $inline_form_mode
					? esc_html__( 'Add New Listing', 'wb-listora' )
					: esc_html__( 'Edit Listing', 'wb-listora' );
				?>
			</h3>
			<a href="<?php echo esc_url( wb_listora_get_dashboard_url( 'listings' ) ); ?>" class="listora-btn listora-btn--secondary listora-btn--sm">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
				<?php esc_html_e( 'Back to listings', 'wb-listora' ); ?>
			</a>
		</div>
		<?php
		// Render the submission block inline. layoutMode='single-form' is
		// auto-applied in edit mode by render.php; pass it explicitly here
		// for add mode too so the experience is consistent in-dashboard
		// (wizard kept ONLY on the standalone /submit-listing/ page for
		// external visitor / SEO landing journey).
		// do_blocks() returns trusted, fully-rendered block HTML from a
		// hardcoded block-markup string (no user input); safe to output.
		echo do_blocks( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted block render output from hardcoded markup.
			'<!-- wp:listora/listing-submission { "layoutMode":"single-form" } /-->'
		);
		?>
	</div>
	<?php else : ?>

		<?php if ( 0 === $listings_total_all ) : ?>
			<?php
			// A switched-off feature must not advertise itself on ANY dashboard
			// surface. The header button was gated and this one was not, so an owner
			// who closed submissions still had their members invited to add a listing
			// from the empty state — and the form then explained the feature was
			// closed, which is a worse experience than never having been asked.
			$listora_can_submit = wb_listora_can_offer_submission();
			?>
			<?php
			$listora_empty = array(
				'icon'  => 'plus',
				'title' => __( 'No listings yet', 'wb-listora' ),
			);
			if ( $listora_can_submit ) {
				$listora_empty['description'] = __( 'Create your first listing and start getting discovered.', 'wb-listora' );
				$listora_empty['cta']         = array(
					'label' => __( 'Add Your First Listing', 'wb-listora' ),
					'url'   => wb_listora_get_dashboard_add_url(),
				);
			} elseif ( ! wb_listora_feature_enabled( 'submission' ) ) {
				$listora_empty['description'] = __( 'New listings are closed at the moment. Anything you add later will appear here.', 'wb-listora' );
			} else {
				$listora_empty['description'] = __( 'Your account cannot add listings on this site. Listings you are given will appear here.', 'wb-listora' );
			}
			wb_listora_render_empty_state( $listora_empty );
			?>
	<?php else : ?>
		<?php
		/*
		* Search, status and (with renewals on) expiry: one GET form the server
		* applies to the whole list, page by page. Works without script; the
		* view module submits it on change.
		*/
		$listings_search = isset( $listings_search ) ? (string) $listings_search : '';
		$listings_status = isset( $listings_status ) ? (string) $listings_status : '';
		?>
	<form class="listora-dashboard__filters" method="get" action="<?php echo esc_url( wb_listora_get_dashboard_url() ); ?>" role="search" data-listora-listing-filters>
		<?php wb_listora_url_query_fields( wb_listora_get_dashboard_url() ); ?>
		<input type="hidden" name="tab" value="listings" />
		<label for="listora-listings-search" class="listora-sr-only"><?php esc_html_e( 'Search my listings', 'wb-listora' ); ?></label>
		<input type="search" id="listora-listings-search" name="listings_search" class="listora-input listora-dashboard__filter-search"
			value="<?php echo esc_attr( $listings_search ); ?>" placeholder="<?php esc_attr_e( 'Search my listings', 'wb-listora' ); ?>" />
		<label for="listora-listings-status" class="listora-sr-only"><?php esc_html_e( 'Status', 'wb-listora' ); ?></label>
		<select id="listora-listings-status" name="listings_status" class="listora-input listora-dashboard__filter-select" data-listora-listing-filter>
			<option value=""><?php esc_html_e( 'All statuses', 'wb-listora' ); ?></option>
			<?php
			$listora_hide_payment = ! wb_listora_should_show_member_credits() && 'listora_payment' !== $listings_status;
			foreach ( wb_listora_member_listing_statuses() as $listora_status_key ) :
				// Awaiting Credits is a filter choice only where members can buy credits; the status itself stays counted and queried.
				if ( $listora_hide_payment && 'listora_payment' === $listora_status_key ) {
					continue;
				}
				?>
			<option value="<?php echo esc_attr( $listora_status_key ); ?>" <?php selected( $listings_status, $listora_status_key ); ?>><?php echo esc_html( $status_map[ $listora_status_key ]['label'] ?? $listora_status_key ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php if ( $listora_renewal_enabled ) : ?>
		<label for="listora-renewal-filter" class="listora-sr-only"><?php esc_html_e( 'Expiry', 'wb-listora' ); ?></label>
		<select id="listora-renewal-filter" name="listings_filter" class="listora-input listora-dashboard__filter-select" data-listora-listing-filter>
			<option value="all" <?php selected( $listings_filter, 'all' ); ?>><?php esc_html_e( 'Any expiry', 'wb-listora' ); ?></option>
			<option value="active" <?php selected( $listings_filter, 'active' ); ?>><?php esc_html_e( 'Active', 'wb-listora' ); ?></option>
			<option value="expiring" <?php selected( $listings_filter, 'expiring' ); ?>><?php esc_html_e( 'Expiring soon', 'wb-listora' ); ?></option>
			<option value="expired" <?php selected( $listings_filter, 'expired' ); ?>><?php esc_html_e( 'Expired', 'wb-listora' ); ?></option>
		</select>
		<?php endif; ?>
		<button type="submit" class="listora-btn listora-btn--secondary listora-btn--sm"><?php esc_html_e( 'Apply', 'wb-listora' ); ?></button>
		<?php if ( '' !== $listings_search || '' !== $listings_status || 'all' !== $listings_filter ) : ?>
		<a href="<?php echo esc_url( wb_listora_get_dashboard_url( 'listings' ) ); ?>" class="listora-btn listora-btn--text listora-btn--sm"><?php esc_html_e( 'Clear', 'wb-listora' ); ?></a>
		<?php endif; ?>
	</form>
	<div class="listora-dashboard__listing-list">
		<?php
		foreach ( $user_listings as $row_index => $listing ) :
			$status_info = $status_map[ $listing->post_status ] ?? array(
				'label' => $listing->post_status,
				'class' => 'listora-dashboard__status--draft',
			);
			$thumb_url   = get_the_post_thumbnail_url( $listing->ID, 'thumbnail' );
			$type        = \WBListora\Core\Listing_Type_Registry::instance()->get_for_post( $listing->ID );

			// Compute renewal eligibility for this row.
			$listora_exp_ts      = \WBListora\Workflow\Status_Manager::expiry_timestamp( $listing->ID );
			$listora_days_left   = $listora_exp_ts > 0 ? (int) ceil( ( $listora_exp_ts - time() ) / DAY_IN_SECONDS ) : 0;
			$listora_is_expired  = ( 'listora_expired' === $listing->post_status );
			$listora_is_expiring = ( ! $listora_is_expired && 'publish' === $listing->post_status && $listora_exp_ts > 0 && $listora_days_left <= $listora_renewal_window && $listora_days_left >= 0 );
			// 'active' means PUBLISHED and not expiring. Draft / pending /
			// rejected / deactivated / awaiting-credits rows get 'inactive' so
			// the Active filter never shows them; they still appear under
			// "All listings".
			if ( $listora_is_expired ) {
				$listora_filter_state = 'expired';
			} elseif ( $listora_is_expiring ) {
				$listora_filter_state = 'expiring';
			} elseif ( 'publish' === $listing->post_status ) {
				$listora_filter_state = 'active';
			} else {
				$listora_filter_state = 'inactive';
			}
			$listora_can_renew = $listora_renewal_enabled && ( $listora_is_expired || $listora_is_expiring ) && \WBListora\Workflow\Status_Manager::renewable( $listing->ID );
			?>
		<div class="listora-dashboard__listing-row" data-listora-listing-id="<?php echo (int) $listing->ID; ?>" data-listora-state="<?php echo esc_attr( $listora_filter_state ); ?>" style="--row-index: <?php echo (int) $row_index; ?>">
			<div class="listora-dashboard__listing-thumb">
				<?php if ( $thumb_url ) : ?>
				<img src="<?php echo esc_url( $thumb_url ); ?>" alt="<?php echo esc_attr( $listing->post_title ); ?>" loading="lazy" />
				<?php else : ?>
				<div class="listora-dashboard__listing-thumb-placeholder">
					<?php if ( $type ) : ?>
						<?php echo \WBListora\Core\Lucide_Icons::render( $type->get_icon(), 32 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render returns a fixed SVG from a whitelist. ?>
					<?php endif; ?>
				</div>
				<?php endif; ?>
			</div>
			<div class="listora-dashboard__listing-info">
				<h3 class="listora-dashboard__listing-title">
					<a href="<?php echo esc_url( get_permalink( $listing->ID ) ); ?>"><?php echo esc_html( $listing->post_title ); ?></a>
				</h3>
				<?php
				$listora_is_featured    = \WBListora\Core\Featured::is_featured( $listing->ID );
				$listora_featured_until = \WBListora\Core\Featured::get_featured_until( $listing->ID );
				// A type with services switched off shows neither the count nor
				// the Manage button.
				$dash_svc_on    = \WBListora\Core\Services::enabled_for_listing( $listing->ID );
				$dash_svc_count = $dash_svc_on ? \WBListora\Core\Services::get_service_count( $listing->ID ) : 0;
				?>
				<div class="listora-dashboard__listing-meta">
					<?php // Status pill — always rendered. ?>
					<span class="listora-dashboard__status <?php echo esc_attr( $status_info['class'] ); ?>">
						<?php echo esc_html( $status_info['label'] ); ?>
					</span>

					<?php
					// Type as a neutral badge (was plain text — inconsistent with the
					// surrounding pills). The neutral variant pairs with the status pill
					// without competing visually.
					?>
					<?php if ( $type ) : ?>
					<span class="listora-dashboard__type-tag">
						<?php echo esc_html( $type->get_name() ); ?>
					</span>
					<?php endif; ?>

					<?php
					// Expiration as muted text — secondary information, no pill needed
					// unless expiring soon (which gets its own warning pill below).
					?>
					<?php if ( $listora_can_renew || ( $listora_exp_ts > 0 && 'publish' === $listing->post_status ) ) : ?>
						<?php // Hidden while the listing is expired or about to be: renewing shows it with the new date. ?>
					<span class="listora-dashboard__listing-expires"<?php echo $listora_exp_ts > 0 && 'publish' === $listing->post_status && ! $listora_is_expiring ? '' : ' hidden'; ?>>
						<?php
						printf(
							/* translators: %s: expiration date */
							esc_html__( 'Expires %s', 'wb-listora' ),
							esc_html( wb_listora_date_label( (int) $listora_exp_ts, '' ) )
						);
						?>
					</span>
					<?php endif; ?>

					<?php if ( $listora_is_expiring ) : ?>
					<span class="listora-dashboard__status listora-dashboard__status--expiring">
						<?php echo \WBListora\Core\Lucide_Icons::render( 'clock', 12 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
						<?php
						if ( 0 === $listora_days_left ) {
							esc_html_e( 'Expires today', 'wb-listora' );
						} elseif ( 1 === $listora_days_left ) {
							esc_html_e( 'Expires tomorrow', 'wb-listora' );
						} else {
							printf(
								/* translators: %d: days remaining */
								esc_html( _n( 'Expires in %d day', 'Expires in %d days', $listora_days_left, 'wb-listora' ) ),
								(int) $listora_days_left
							);
						}
						?>
					</span>
					<?php endif; ?>

					<?php if ( $listora_is_featured ) : ?>
					<span class="listora-dashboard__featured-tag">
						<?php echo \WBListora\Core\Lucide_Icons::render( 'star', 12 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
						<?php
						if ( 0 === $listora_featured_until ) {
							esc_html_e( 'Featured', 'wb-listora' );
						} else {
							printf(
								/* translators: %s: date the listing stays featured until. */
								esc_html__( 'Featured until %s', 'wb-listora' ),
								esc_html( wb_listora_date_label( (int) $listora_featured_until, '' ) )
							);
						}
						?>
					</span>
					<?php endif; ?>

					<?php
					// Services count as a subtle "N services" tag — was a heavyweight
					// filled button competing with the status pill. The actual "Manage
					// Services" action now lives in the row's actions cluster (right
					// edge) where every other row-level action sits.
					?>
					<?php if ( $dash_svc_count > 0 ) : ?>
					<span class="listora-dashboard__services-count">
						<?php echo \WBListora\Core\Lucide_Icons::render( 'wrench', 12 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
						<?php
						/* translators: %d: number of services on this listing. */
						printf( esc_html( _n( '%d service', '%d services', $dash_svc_count, 'wb-listora' ) ), (int) $dash_svc_count );
						?>
					</span>
					<?php endif; ?>

					<?php
					// View count (analytics-lite) — a subtle "N views" tag in the
					// same muted style as the services count. Prefetched in
					// render.php via one batched query, so this is a free array
					// read per row. Rendered for every published listing —
					// INCLUDING zero — so "0 views" reads as a real, encouraging
					// metric ("share it to get seen") rather than vanishing and
					// making owners think view-tracking is broken. Pre-publish
					// statuses (pending / draft / pending_verification) can't
					// accrue front-end views yet, so the tag is suppressed there
					// to avoid a meaningless "0 views" on a listing that isn't
					// live; the `--empty` modifier mutes the zero state.
					$listora_view_count    = isset( $listing_views[ $listing->ID ] ) ? (int) $listing_views[ $listing->ID ] : 0;
					$listora_views_visible = in_array( $listing->post_status, array( 'publish', 'listora_expired', 'listora_deactivated' ), true );
					if ( $listora_views_visible ) :
						?>
					<span class="listora-dashboard__view-count<?php echo 0 === $listora_view_count ? ' listora-dashboard__view-count--empty' : ''; ?>">
						<?php echo \WBListora\Core\Lucide_Icons::render( 'eye', 12 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
						<?php
						printf(
							/* translators: %s: number of views. */
							esc_html( _n( '%s view', '%s views', $listora_view_count, 'wb-listora' ) ),
							esc_html( number_format_i18n( $listora_view_count ) )
						);
						?>
					</span>
					<?php endif; ?>

					<?php
					/**
					 * Fires at the end of a My Listings row's meta line, for add-ons that tag a listing (plan, renewal).
					 *
					 * @since 2.1.2
					 *
					 * @param \WP_Post $listing The listing in this row.
					 */
					do_action( 'wb_listora_dashboard_listing_meta', $listing );
					?>
				</div>
				<?php $listora_reject_reason = \WBListora\Workflow\Status_Manager::rejection_reason( $listing ); ?>
				<?php if ( '' !== $listora_reject_reason ) : ?>
				<div class="listora-dashboard__listing-reason">
					<?php
					/* translators: %s: why the listing was rejected. */
					printf( esc_html__( 'Reason: %s', 'wb-listora' ), esc_html( $listora_reject_reason ) );
					?>
				</div>
				<?php endif; ?>
				<?php $listora_reject_note = \WBListora\Workflow\Status_Manager::rejection_note( (int) $listing->ID ); ?>
				<?php if ( '' !== $listora_reject_note ) : ?>
				<div class="listora-dashboard__listing-reason"><?php echo esc_html( $listora_reject_note ); ?></div>
				<?php endif; ?>
				<?php if ( 'pending_verification' === $listing->post_status ) : ?>
				<div class="listora-dashboard__verify-note" data-listing-id="<?php echo (int) $listing->ID; ?>">
					<p class="listora-dashboard__verify-message">
						<?php esc_html_e( 'Click the link in your email to publish this listing.', 'wb-listora' ); ?>
					</p>
					<button type="button"
						class="listora-btn listora-btn--secondary listora-dashboard__verify-resend"
						data-listing-id="<?php echo (int) $listing->ID; ?>">
						<?php esc_html_e( 'Resend verification email', 'wb-listora' ); ?>
					</button>
					<span class="listora-dashboard__verify-status" hidden></span>
				</div>
				<?php endif; ?>
				<?php
				// ─── Awaiting-credits recovery row ───
				// Surfaces when Pro's plan activation could not deduct credits
				// (insufficient balance) — the listing is paused in
				// `listora_payment` until the vendor tops up. Credits are the
				// ONLY currency, so the CTA always points at Buy Credits and
				// the listing auto-resumes once the balance reaches the
				// required cost (wired via `wb_listora_pro_credits_added` in
				// Pricing_Plans::auto_resume_pending_listings).
				if ( 'listora_payment' === $listing->post_status ) :
					$pending_failure = get_post_meta( $listing->ID, '_listora_pending_plan_failure', true );

					// TWO meta keys can hold the plan. `_listora_pending_plan_id`
					// is set when submission could not afford it;
					// `_listora_plan_id` is what an activated listing carries.
					// Reading only the first meant a listing paused with the
					// second showed NO plan and NO cost - just a balance and a
					// promise that it would "activate automatically", which for
					// that listing was never going to happen.
					$pending_plan_id = (int) get_post_meta( $listing->ID, '_listora_pending_plan_id', true );
					if ( $pending_plan_id <= 0 ) {
						$pending_plan_id = (int) get_post_meta( $listing->ID, '_listora_plan_id', true );
					}

					$pending_plan_name = '';
					$pending_plan_cost = 0;
					$plan_missing      = $pending_plan_id > 0;

					if ( $pending_plan_id > 0 ) {
						$pending_plan_post = get_post( $pending_plan_id );
						if ( $pending_plan_post && 'listora_plan' === $pending_plan_post->post_type && 'publish' === $pending_plan_post->post_status ) {
							$plan_missing      = false;
							$pending_plan_name = $pending_plan_post->post_title;
							// Canonical plan-cost meta after the duplicate
							// _listora_plan_credit_cost was retired in Pro 1.5.0.
							/**
							 * Filter what a paused listing costs to activate (a coupon it was submitted with, for example).
							 *
							 * @since 2.3.4
							 *
							 * @param int|float $cost       Credits, the plan's price.
							 * @param int       $listing_id Paused listing.
							 * @param int       $plan_id    Plan it waits on.
							 */
							$pending_plan_cost = (float) apply_filters( 'wb_listora_paused_plan_cost', (int) get_post_meta( $pending_plan_id, '_listora_plan_credits', true ), (int) $listing->ID, $pending_plan_id );
						}
					}

					// Not (int): credits are money-backed and a 12.5 balance is not 12.
					$current_balance = isset( $credit_balance ) ? (float) $credit_balance : 0.0;
					$credits_short   = max( 0, $pending_plan_cost - $current_balance );

					// Can the member finish this themselves right now?
					$can_activate_now = ! $plan_missing && $pending_plan_cost > 0 && $credits_short <= 0;
					?>
				<div class="listora-dashboard__paused-note" data-listing-id="<?php echo (int) $listing->ID; ?>">
					<div class="listora-dashboard__paused-head">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="10" y1="9" x2="10" y2="15"/><line x1="14" y1="9" x2="14" y2="15"/></svg>
						<strong class="listora-dashboard__paused-title">
							<?php esc_html_e( 'Paused - credits needed to activate', 'wb-listora' ); ?>
						</strong>
					</div>
					<?php if ( $pending_plan_name && $pending_plan_cost > 0 ) : ?>
					<p class="listora-dashboard__paused-message">
						<?php
						printf(
							/* translators: 1: plan name, 2: plan cost in credits */
							esc_html( _n( 'Plan: %1$s - costs %2$s credit to activate.', 'Plan: %1$s - costs %2$s credits to activate.', wb_listora_plural_n( $pending_plan_cost ), 'wb-listora' ) ),
							'<strong>' . esc_html( $pending_plan_name ) . '</strong>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value is escaped with esc_html(), only the strong tag is literal.
							'<strong>' . esc_html( wb_listora_format_credits( $pending_plan_cost ) ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- value is escaped with esc_html(), only the strong tag is literal.
						);
						?>
					</p>
					<?php endif; ?>
					<div class="listora-dashboard__paused-credits">
						<span class="listora-dashboard__paused-credits-row">
							<span class="listora-dashboard__paused-credits-label"><?php esc_html_e( 'Your balance:', 'wb-listora' ); ?></span>
							<span class="listora-dashboard__paused-credits-value"><?php echo esc_html( wb_listora_format_credits( $current_balance ) ); ?></span>
						</span>
						<?php if ( $credits_short > 0 ) : ?>
						<span class="listora-dashboard__paused-credits-row listora-dashboard__paused-credits-row--short">
							<span class="listora-dashboard__paused-credits-label"><?php esc_html_e( 'Short by:', 'wb-listora' ); ?></span>
							<span class="listora-dashboard__paused-credits-value"><?php echo esc_html( wb_listora_format_credits( $credits_short ) ); ?></span>
						</span>
						<?php endif; ?>
					</div>
					<?php if ( $plan_missing ) : ?>
					<p class="listora-dashboard__paused-explainer listora-dashboard__paused-explainer--blocked">
						<?php esc_html_e( 'The plan this listing was created with is no longer available, so it cannot activate on its own. Please contact the site owner - buying credits will not resolve this.', 'wb-listora' ); ?>
					</p>
					<?php elseif ( $can_activate_now ) : ?>
					<p class="listora-dashboard__paused-explainer">
						<?php esc_html_e( 'You already have enough credits for this plan. Activate it now - no further payment is needed.', 'wb-listora' ); ?>
					</p>
					<button
						type="button"
						class="listora-btn listora-btn--primary listora-btn--sm listora-dashboard__paused-cta"
						data-wp-on--click="actions.activatePausedListing"
					>
						<?php esc_html_e( 'Activate now', 'wb-listora' ); ?>
					</button>
					<?php else : ?>
					<p class="listora-dashboard__paused-explainer">
						<?php esc_html_e( 'Top up credits and this listing activates automatically - no further action needed. There is no separate payment for plans; credits are the only currency.', 'wb-listora' ); ?>
					</p>
					<?php endif; ?>
					<?php if ( ! empty( $show_credits ) && ! $plan_missing && ! $can_activate_now ) : ?>
					<a href="<?php echo esc_url( wb_listora_get_dashboard_url( 'credits' ) ); ?>" class="listora-btn listora-btn--secondary listora-btn--sm listora-dashboard__paused-cta">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
						<?php
						echo esc_html(
							$credits_short > 0
								/* translators: %s: credits needed */
								? sprintf( _n( 'Buy %s credit to resume', 'Buy %s credits to resume', wb_listora_plural_n( $credits_short ), 'wb-listora' ), wb_listora_format_credits( $credits_short ) )
								: __( 'Buy credits', 'wb-listora' )
						);
						?>
					</a>
					<?php endif; ?>
					<?php if ( is_array( $pending_failure ) && ! empty( $pending_failure['message'] ) ) : ?>
					<details class="listora-dashboard__paused-details">
						<summary><?php esc_html_e( 'Why was this paused?', 'wb-listora' ); ?></summary>
						<p class="listora-dashboard__paused-details-body">
							<?php echo esc_html( (string) $pending_failure['message'] ); ?>
						</p>
					</details>
					<?php endif; ?>
				</div>
				<?php endif; ?>
			</div>
			<div class="listora-dashboard__listing-actions">
				<?php if ( $listora_can_renew ) : ?>
				<button type="button"
					class="listora-btn listora-btn--primary listora-btn--sm listora-dashboard__renew-btn"
					data-listora-renew-listing="<?php echo (int) $listing->ID; ?>"
					data-listing-title="<?php echo esc_attr( $listing->post_title ); ?>">
					<?php echo \WBListora\Core\Lucide_Icons::render( 'refresh-cw', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
					<?php esc_html_e( 'Renew Now', 'wb-listora' ); ?>
				</button>
				<?php endif; ?>
				<?php
				// Manage Services — opens the inline services CRUD panel for
				// this listing. Lives in the row actions cluster so it matches
				// the visual weight of Edit / View / More icons. The services
				// count itself surfaces in the meta cluster above.
				?>
				<?php // Every row action says what it does; a wrench alone does not. ?>
				<?php if ( $dash_svc_on ) : ?>
				<button type="button"
					class="listora-btn listora-btn--ghost listora-btn--sm listora-dashboard__row-action listora-dashboard__services-toggle"
					data-wp-on--click="actions.toggleDashServices"
					<?php echo wp_interactivity_data_wp_context( array( 'servicesListingId' => $listing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>>
					<?php echo \WBListora\Core\Lucide_Icons::render( 'wrench', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
					<?php esc_html_e( 'Services', 'wb-listora' ); ?>
				</button>
				<?php endif; ?>
				<a href="<?php echo esc_url( wb_listora_get_dashboard_edit_url( $listing->ID ) ); ?>" class="listora-btn listora-btn--secondary listora-btn--sm listora-dashboard__row-action">
					<?php echo \WBListora\Core\Lucide_Icons::render( 'pencil-line', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
					<?php esc_html_e( 'Edit', 'wb-listora' ); ?>
				</a>
				<?php
				// Only render the View link when the listing is publicly viewable:
				// non-public statuses 404 on the front-end permalink. The Edit icon
				// stays, so owners can fix a deactivated listing before reactivating.
				$listora_listing_is_viewable = in_array( $listing->post_status, array( 'publish' ), true );
				?>
				<?php if ( $listora_listing_is_viewable || $listora_can_renew ) : ?>
				<a href="<?php echo esc_url( get_permalink( $listing->ID ) ); ?>" class="listora-btn listora-btn--ghost listora-btn--sm listora-dashboard__row-action" data-listora-view-link<?php echo $listora_listing_is_viewable ? '' : ' hidden'; ?>>
					<?php echo \WBListora\Core\Lucide_Icons::render( 'eye', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
					<?php esc_html_e( 'View', 'wb-listora' ); ?>
				</a>
				<?php endif; ?>
				<div class="listora-dashboard__menu-wrap" data-wp-interactive="listora/directory">
					<button type="button" class="listora-btn listora-btn--ghost listora-btn--sm listora-dashboard__row-action" data-wp-on--click="actions.toggleListingMenu" aria-haspopup="menu">
						<?php echo \WBListora\Core\Lucide_Icons::render( 'more-vertical', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Lucide_Icons::render emits a controlled SVG literal. ?>
						<?php esc_html_e( 'More', 'wb-listora' ); ?>
					</button>
					<div class="listora-dashboard__menu-dropdown" hidden>
						<?php if ( $listora_can_renew ) : ?>
						<button type="button" class="listora-dashboard__menu-item" data-listora-renew-listing="<?php echo (int) $listing->ID; ?>" data-listing-title="<?php echo esc_attr( $listing->post_title ); ?>">
							<?php esc_html_e( 'Renew', 'wb-listora' ); ?>
						</button>
						<?php endif; ?>
						<?php if ( 'listora_deactivated' === $listing->post_status ) : ?>
						<button class="listora-dashboard__menu-item"
							data-wp-on--click="actions.reactivateListing"
							<?php echo wp_interactivity_data_wp_context( array( 'listingId' => $listing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>>
							<?php esc_html_e( 'Reactivate', 'wb-listora' ); ?>
						</button>
						<?php elseif ( 'publish' === $listing->post_status ) : ?>
						<button class="listora-dashboard__menu-item listora-dashboard__menu-item--danger"
							data-wp-on--click="actions.deactivateListing"
							<?php echo wp_interactivity_data_wp_context( array( 'listingId' => $listing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>>
							<?php esc_html_e( 'Deactivate', 'wb-listora' ); ?>
						</button>
						<?php endif; ?>
						<button class="listora-dashboard__menu-item listora-dashboard__menu-item--danger"
							data-wp-on--click="actions.deleteListing"
							<?php echo wp_interactivity_data_wp_context( array( 'listingId' => $listing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>>
							<?php esc_html_e( 'Delete', 'wb-listora' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>
		<?php endforeach; ?>

		<?php
		/*
		 * Empty state for the renewal filter. The filter runs in the query
		 * (render.php), so an empty result means none of the member's listings,
		 * on any page, are in that state.
		 */
		if ( empty( $user_listings ) ) :
			wb_listora_render_empty_state(
				array(
					'icon'        => 'search',
					'title'       => __( 'Nothing matches this filter', 'wb-listora' ),
					'description' => __( 'None of your listings are in this state right now. Choose another filter to see the rest.', 'wb-listora' ),
					'class'       => 'listora-dashboard__filter-empty',
					'attrs'       => 'role="status" data-listora-filter-empty',
				)
			);
			?>
		<?php endif; ?>

		<?php
		// Services management per listing, presented as a MODAL OVERLAY. These
		// panels render in a sibling foreach after all listing rows, so revealing
		// them in place would land far below the clicked row. Dialog semantics,
		// backdrop and close button mirror the renew modal; toggleDashServices /
		// closeDashServices in src/interactivity/store.js own open/close/Esc/focus.
		?>
		<?php
		foreach ( $user_listings as $svc_listing ) :
			if ( ! \WBListora\Core\Services::enabled_for_listing( $svc_listing->ID ) ) {
				continue;
			}
			$svc_panel_id = 'services-panel-' . $svc_listing->ID;
			?>
		<div class="listora-dashboard__services-panel" id="<?php echo esc_attr( $svc_panel_id ); ?>" data-listing-id="<?php echo (int) $svc_listing->ID; ?>" hidden role="dialog" aria-modal="true" aria-labelledby="<?php echo esc_attr( $svc_panel_id ); ?>-title">
			<div class="listora-dashboard__services-backdrop" data-wp-on--click="actions.closeDashServices"></div>
			<div class="listora-dashboard__services-dialog">
			<button type="button" class="listora-dashboard__services-close" data-wp-on--click="actions.closeDashServices" aria-label="<?php esc_attr_e( 'Close', 'wb-listora' ); ?>">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
			</button>
			<div class="listora-dashboard__services-header">
				<h4 id="<?php echo esc_attr( $svc_panel_id ); ?>-title">
					<?php
					printf(
						/* translators: %s: listing title */
						esc_html__( 'Services for "%s"', 'wb-listora' ),
						esc_html( $svc_listing->post_title )
					);
					?>
				</h4>
				<button type="button" class="listora-btn listora-btn--secondary listora-btn--sm listora-dashboard__add-service-btn"
					data-wp-on--click="actions.toggleServiceForm"
					<?php echo wp_interactivity_data_wp_context( array( 'serviceListingId' => $svc_listing->ID ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>>
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
					<?php esc_html_e( 'Add Service', 'wb-listora' ); ?>
				</button>
			</div>

			<?php // Add Service Form. ?>
			<div class="listora-dashboard__service-form" data-listing-id="<?php echo (int) $svc_listing->ID; ?>" hidden>
				<div class="listora-dashboard__service-form-grid">
					<?php
					// Frontend service photo: REST already accepts image_id on
					// create/update, so this is presentation only. The file is
					// uploaded via POST /listora/v1/media (view.js uploadFileViaRest) and
					// the attachment ID carried in a hidden input for saveService().
					?>
					<div class="listora-submission__field listora-submission__field--full">
						<label for="listora-service-photo-<?php echo (int) $svc_listing->ID; ?>" class="listora-submission__label"><?php esc_html_e( 'Photo', 'wb-listora' ); ?></label>
						<div class="listora-dashboard__service-photo" data-wp-on--click="actions.serviceChoosePhoto">
							<img data-listora-service-photo-preview hidden src="<?php echo esc_attr( wb_listora_blank_image_src() ); ?>" alt="" class="listora-dashboard__service-photo-preview" />
							<span data-listora-service-photo-empty class="listora-dashboard__service-photo-empty"><?php esc_html_e( 'Choose photo', 'wb-listora' ); ?></span>
						</div>
						<input type="file" id="listora-service-photo-<?php echo (int) $svc_listing->ID; ?>" name="service_photo_file" accept="image/*" data-wp-on--change="actions.serviceSelectPhoto" hidden />
						<input type="hidden" name="service_image_id" value="" />
						<button type="button" class="listora-btn listora-btn--text listora-btn--sm" data-listora-service-photo-remove hidden data-wp-on--click="actions.serviceRemovePhoto">
							<?php esc_html_e( 'Remove photo', 'wb-listora' ); ?>
						</button>
					</div>
					<div class="listora-submission__field">
						<label for="listora-service-title-<?php echo (int) $svc_listing->ID; ?>" class="listora-submission__label"><?php esc_html_e( 'Service Name', 'wb-listora' ); ?> <span class="required">*</span></label>
						<input type="text" id="listora-service-title-<?php echo (int) $svc_listing->ID; ?>" name="service_title" class="listora-input" required placeholder="<?php esc_attr_e( 'e.g., Teeth Cleaning', 'wb-listora' ); ?>" />
					</div>
					<div class="listora-submission__field listora-submission__field--full">
						<label for="listora-service-desc-<?php echo (int) $svc_listing->ID; ?>" class="listora-submission__label"><?php esc_html_e( 'Description', 'wb-listora' ); ?></label>
						<textarea id="listora-service-desc-<?php echo (int) $svc_listing->ID; ?>" name="service_description" class="listora-input listora-submission__textarea" rows="3" placeholder="<?php esc_attr_e( 'Describe this service...', 'wb-listora' ); ?>"></textarea>
					</div>
					<div class="listora-submission__field">
						<label for="listora-service-price-<?php echo (int) $svc_listing->ID; ?>" class="listora-submission__label"><?php esc_html_e( 'Price', 'wb-listora' ); ?></label>
						<input type="number" id="listora-service-price-<?php echo (int) $svc_listing->ID; ?>" name="service_price" class="listora-input" step="0.01" min="0" placeholder="0.00" />
					</div>
					<div class="listora-submission__field">
						<label for="listora-service-pricetype-<?php echo (int) $svc_listing->ID; ?>" class="listora-submission__label"><?php esc_html_e( 'Price Type', 'wb-listora' ); ?></label>
						<select id="listora-service-pricetype-<?php echo (int) $svc_listing->ID; ?>" name="service_price_type" class="listora-input">
							<option value="fixed"><?php esc_html_e( 'Fixed', 'wb-listora' ); ?></option>
							<option value="starting_from"><?php esc_html_e( 'Starting From', 'wb-listora' ); ?></option>
							<option value="hourly"><?php esc_html_e( 'Hourly', 'wb-listora' ); ?></option>
							<option value="free"><?php esc_html_e( 'Free', 'wb-listora' ); ?></option>
							<option value="contact"><?php esc_html_e( 'Contact for Price', 'wb-listora' ); ?></option>
						</select>
					</div>
					<div class="listora-submission__field">
						<label for="listora-service-duration-<?php echo (int) $svc_listing->ID; ?>" class="listora-submission__label"><?php esc_html_e( 'Duration (minutes)', 'wb-listora' ); ?></label>
						<input type="number" id="listora-service-duration-<?php echo (int) $svc_listing->ID; ?>" name="service_duration" class="listora-input" min="0" placeholder="30" />
					</div>
					<div class="listora-submission__field listora-submission__field--full">
						<?php
						// Checkboxes, as in wp-admin: a service can carry several
						// categories, every choice is visible, and nothing needs Ctrl/Cmd.
						$svc_cats = get_terms(
							array(
								'taxonomy'   => 'listora_service_cat',
								'hide_empty' => false,
							)
						);
						?>
						<fieldset class="listora-dashboard__service-cats">
							<legend class="listora-submission__label"><?php esc_html_e( 'Categories', 'wb-listora' ); ?></legend>
							<?php if ( is_wp_error( $svc_cats ) || ! $svc_cats ) : ?>
								<p class="description"><?php esc_html_e( 'No service categories yet.', 'wb-listora' ); ?></p>
							<?php else : ?>
								<?php foreach ( $svc_cats as $svc_cat ) : ?>
								<label class="listora-submission__checkbox-label">
									<input type="checkbox" name="service_category[]" value="<?php echo (int) $svc_cat->term_id; ?>" />
									<?php echo esc_html( $svc_cat->name ); ?>
								</label>
								<?php endforeach; ?>
							<?php endif; ?>
						</fieldset>
					</div>
				</div>
				<div class="listora-dashboard__service-form-actions">
					<button type="button" class="listora-btn listora-btn--primary listora-btn--sm" data-wp-on--click="actions.saveService">
						<?php esc_html_e( 'Save Service', 'wb-listora' ); ?>
					</button>
					<button type="button" class="listora-btn listora-btn--secondary listora-btn--sm" data-wp-on--click="actions.toggleServiceForm">
						<?php esc_html_e( 'Cancel', 'wb-listora' ); ?>
					</button>
				</div>
			</div>

			<?php
			$dash_services = \WBListora\Core\Services::get_services( $svc_listing->ID );
			if ( ! empty( $dash_services ) ) :
				// One query for every service's categories, grouped by service.
				$dash_svc_terms = array();
				foreach ( (array) wp_get_object_terms( wp_list_pluck( $dash_services, 'id' ), 'listora_service_cat', array( 'fields' => 'all_with_object_id' ) ) as $dash_svc_term ) {
					$dash_svc_terms[ (int) $dash_svc_term->object_id ][] = $dash_svc_term->name;
				}
				?>
			<div class="listora-dashboard__services-list">
				<?php foreach ( $dash_services as $dash_svc ) : ?>
				<div class="listora-dashboard__service-row" data-service-id="<?php echo (int) $dash_svc['id']; ?>">
					<span class="listora-dashboard__service-drag" aria-hidden="true">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="5" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="9" cy="19" r="1"/><circle cx="15" cy="5" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="15" cy="19" r="1"/></svg>
					</span>
					<?php
					$dash_svc_img = '';
					if ( ! empty( $dash_svc['image_id'] ) ) {
						$dash_svc_img = wp_get_attachment_image_url( (int) $dash_svc['image_id'], 'thumbnail' );
					}
					?>
					<?php if ( $dash_svc_img ) : ?>
					<img src="<?php echo esc_url( $dash_svc_img ); ?>" alt="<?php echo esc_attr( $dash_svc['title'] ); ?>" class="listora-dashboard__service-thumb" width="40" height="40" loading="lazy" />
					<?php endif; ?>
					<div class="listora-dashboard__service-text">
						<span class="listora-dashboard__service-title"><?php echo esc_html( $dash_svc['title'] ); ?></span>
						<?php if ( ! empty( $dash_svc['description'] ) ) : ?>
						<span class="listora-dashboard__service-desc"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( (string) $dash_svc['description'] ), 14 ) ); ?></span>
						<?php endif; ?>
						<?php if ( ! empty( $dash_svc_terms[ (int) $dash_svc['id'] ] ) ) : ?>
						<span class="listora-dashboard__service-cat-list">
							<?php foreach ( $dash_svc_terms[ (int) $dash_svc['id'] ] as $dash_svc_cat_name ) : ?>
							<span class="listora-badge listora-badge--default"><?php echo esc_html( $dash_svc_cat_name ); ?></span>
							<?php endforeach; ?>
						</span>
						<?php endif; ?>
					</div>
					<?php $dash_svc_price = wb_listora_service_price_label( $dash_svc ); ?>
					<?php if ( '' !== $dash_svc_price ) : ?>
					<span class="listora-dashboard__service-price"><?php echo esc_html( $dash_svc_price ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $dash_svc['duration_minutes'] ) ) : ?>
					<span class="listora-dashboard__service-duration">
						<?php
						$dh = floor( (int) $dash_svc['duration_minutes'] / 60 );
						$dm = (int) $dash_svc['duration_minutes'] % 60;
						if ( $dh > 0 && $dm > 0 ) {
							/* translators: 1: hours, 2: minutes */
							printf( esc_html__( '%1$dh %2$dm', 'wb-listora' ), (int) $dh, (int) $dm );
						} elseif ( $dh > 0 ) {
							/* translators: %d: hours */
							printf( esc_html__( '%dh', 'wb-listora' ), (int) $dh );
						} else {
							/* translators: %d: minutes */
							printf( esc_html__( '%dm', 'wb-listora' ), (int) $dm );
						}
						?>
					</span>
					<?php endif; ?>
					<div class="listora-dashboard__service-actions">
						<button type="button" class="listora-btn listora-btn--icon" data-wp-on--click="actions.editService"
							<?php echo wp_interactivity_data_wp_context( array( 'serviceId' => (int) $dash_svc['id'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
							aria-label="<?php esc_attr_e( 'Edit', 'wb-listora' ); ?>">
							<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M17 3a2.85 2.85 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg>
						</button>
						<button type="button" class="listora-btn listora-btn--icon listora-dashboard__menu-item--danger" data-wp-on--click="actions.deleteService"
							<?php echo wp_interactivity_data_wp_context( array( 'serviceId' => (int) $dash_svc['id'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
							aria-label="<?php esc_attr_e( 'Delete', 'wb-listora' ); ?>">
							<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/></svg>
						</button>
					</div>
				</div>
				<?php endforeach; ?>
			</div>
			<?php else : ?>
				<?php
				wb_listora_render_empty_state(
					array(
						'icon'        => 'clipboard',
						'title'       => __( 'No services yet', 'wb-listora' ),
						'description' => __( 'Click "Add Service" to add the first one.', 'wb-listora' ),
						'class'       => 'listora-dashboard__services-empty',
					)
				);
				?>
			<?php endif; ?>
			</div><?php // .listora-dashboard__services-dialog ?>
		</div>
		<?php endforeach; ?>

	</div>
	<?php endif; ?>

	<?php endif; /* inline_form_mode */ ?>

	<?php // Renewal confirm modal (shared, hidden by default). ?>
	<div class="listora-dashboard__renew-modal" data-listora-renew-modal hidden role="dialog" aria-modal="true" aria-labelledby="listora-renew-modal-title">
		<div class="listora-dashboard__renew-modal-backdrop" data-listora-renew-close></div>
		<div class="listora-dashboard__renew-modal-panel">
			<button type="button" class="listora-dashboard__renew-modal-close" data-listora-renew-close aria-label="<?php esc_attr_e( 'Close', 'wb-listora' ); ?>">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<line x1="18" y1="6" x2="6" y2="18"></line>
					<line x1="6" y1="6" x2="18" y2="18"></line>
				</svg>
			</button>
			<h3 id="listora-renew-modal-title" class="listora-dashboard__renew-modal-title">
				<?php esc_html_e( 'Renew listing', 'wb-listora' ); ?>
			</h3>
			<div class="listora-dashboard__renew-modal-body">
				<p class="listora-dashboard__renew-modal-listing"></p>
				<dl class="listora-dashboard__renew-modal-grid">
					<dt><?php esc_html_e( 'Plan', 'wb-listora' ); ?></dt>
					<dd data-listora-renew-plan>—</dd>
					<dt><?php esc_html_e( 'Cost', 'wb-listora' ); ?></dt>
					<dd data-listora-renew-cost>—</dd>
					<dt><?php esc_html_e( 'Duration', 'wb-listora' ); ?></dt>
					<dd data-listora-renew-duration>—</dd>
					<?php // Shown only when the renewal costs credits; a free renewal has no balance to compare. ?>
					<dt data-listora-renew-balance-label hidden><?php esc_html_e( 'Your balance', 'wb-listora' ); ?></dt>
					<dd data-listora-renew-balance hidden>—</dd>
				</dl>
				<p class="listora-dashboard__renew-modal-error" data-listora-renew-error aria-live="assertive" aria-atomic="true" hidden></p>
			</div>
			<div class="listora-dashboard__renew-modal-actions">
				<button type="button" class="listora-btn listora-btn--secondary" data-listora-renew-close>
					<?php esc_html_e( 'Cancel', 'wb-listora' ); ?>
				</button>
				<a href="#" class="listora-btn listora-btn--secondary" data-listora-renew-buy hidden>
					<?php esc_html_e( 'Buy more credits', 'wb-listora' ); ?>
				</a>
				<button type="button" class="listora-btn listora-btn--primary" data-listora-renew-confirm>
					<?php esc_html_e( 'Confirm renewal', 'wb-listora' ); ?>
				</button>
			</div>
		</div>
	</div>

	<?php
	// Pager. Nothing renders below 2 pages, so a member with a handful of
	// listings sees no controls at all — but one with 50 can now reach all 50
	// instead of the first 20 the stat tile was already counting (LST-F-06).
	// Only under the list itself: the add / edit form and its "Listing Submitted!"
	// screen share this panel and have no rows to page.
	if ( ! $inline_form_mode && $listings_total_all > 0 && function_exists( 'wb_listora_render_pagination' ) ) {
		wb_listora_render_pagination(
			array(
				'tab'         => 'listings',
				'page_arg'    => 'listings_page',
				'page'        => isset( $listings_page ) ? (int) $listings_page : 1,
				'total_pages' => isset( $listings_total_pages ) ? (int) $listings_total_pages : 0,
				'label'       => __( 'Listings pagination', 'wb-listora' ),
				'total'       => isset( $listings_total ) ? (int) $listings_total : 0,
				// Keep the filters across pages.
				'args'        => array_filter(
					array(
						'listings_filter' => 'all' !== $listings_filter ? $listings_filter : '',
						'listings_status' => $listings_status,
						'listings_search' => $listings_search,
					)
				),
			)
		);
	}
	?>

	<div class="listora-dashboard__toast-stack" data-listora-toast-stack aria-live="polite" aria-atomic="true"></div>
</div>
<?php
do_action( 'wb_listora_after_dashboard_listings', $view_data );
