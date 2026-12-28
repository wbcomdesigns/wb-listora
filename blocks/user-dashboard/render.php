<?php
/**
 * User Dashboard block — modern sidebar layout.
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit;

wp_enqueue_style( 'listora-base' );
// Pro upsell stylesheet intentionally NOT enqueued on the vendor
// dashboard — Pro is sold to site owners (the directory operators),
// not to vendors. Vendors can't act on an "Upgrade to Pro" CTA, so
// surfacing it on their dashboard creates noise. The site owner sees
// the same upsells inside wp-admin (Listora menu, Settings tabs,
// Dashboard widget) where the CTAs are actionable.
// listoraConfirm modal — used by the deactivateListing action.
wp_enqueue_style( 'listora-confirm' );
wp_enqueue_script( 'listora-confirm' );

// The favorites + listings panels render listora-card + listora-grid markup,
// whose base chrome lives in the listing-card + listing-grid block styles.
// Those handles only auto-enqueue when the matching block renders on the page,
// so we explicitly enqueue them here. Without this the dashboard cards lose
// border / padding / shadow / grid layout. Handle pattern is the WordPress
// default for block.json `"style": "file:..."` entries: `{namespace}-{name}-style`.
wp_enqueue_style( 'listora-listing-card-style' );
wp_enqueue_style( 'listora-listing-grid-style' );

// Login check.
if ( ! is_user_logged_in() ) {
	$wrapper_attrs = get_block_wrapper_attributes( array( 'class' => \WBListora\Block_CSS::wrapper_classes( 'dashboard', sanitize_html_class( (string) ( $attributes['uniqueId'] ?? '' ) ), $attributes, 'listora-dashboard--logged-out' ) ) );
	// Signing in returns to the same tab the link asked for.
	$listora_return = add_query_arg( rawurlencode_deep( map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ) ), (string) get_permalink() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view parameters carried back to this page.
	?>
	<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() escapes its output. ?>>
		<?php
		wb_listora_render_login_prompt(
			array(
				'title'       => __( 'My Dashboard', 'wb-listora' ),
				'description' => __( 'Log in to see your listings, reviews and saved places.', 'wb-listora' ),
				'return_url'  => $listora_return,
			)
		);
		?>
	</div>
	<?php
	return;
}

$unique_id   = sanitize_html_class( (string) ( $attributes['uniqueId'] ?? '' ) );
$user_id     = get_current_user_id();
$user        = wp_get_current_user();
$default_tab = $attributes['defaultTab'] ?? 'overview';

// Server-render the tab named by `?tab=` (when known) instead of the
// block's `defaultTab`, so a reload does not flash Listings before the
// client switches panes. The hash route remains for back-button parity;
// submitReply pushes `?tab=` so this branch fires after a reply reload.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameter, sanitized, no state change
// A tab exists when it is registered; add-ons register theirs only while their feature is on.
$known_tabs          = array_keys( wb_listora_get_dashboard_tab_labels() );
$listora_unknown_tab = '';
if ( isset( $_GET['tab'] ) ) {
	$requested_tab = sanitize_key( wp_unslash( (string) $_GET['tab'] ) );
	if ( in_array( $requested_tab, $known_tabs, true ) ) {
		$default_tab = $requested_tab;
	} elseif ( '' !== $requested_tab ) {
		// Say so, rather than silently showing Overview under a link that
		// promised something else.
		$listora_unknown_tab = $requested_tab;
		$default_tab         = 'overview';
	}
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended
$show_listings  = $attributes['showListings'] ?? true;
$show_reviews   = $attributes['showReviews'] ?? true;
$show_favorites = $attributes['showFavorites'] ?? true;
$show_profile   = $attributes['showProfile'] ?? true;
$show_claims    = $attributes['showClaims'] ?? true;

// Claims, Favorites and Reviews follow their site-wide switches too; Reviews
// uses the same setting listing-detail/tabs.php uses for the review form.
$show_claims    = $show_claims && wb_listora_dashboard_tab_available( 'claims' );
$show_favorites = $show_favorites && wb_listora_dashboard_tab_available( 'favorites' );
$show_reviews   = $show_reviews && wb_listora_dashboard_tab_available( 'reviews' );



// ─── Stats (cached 60s) ───
// The statuses a member's own listings can hold. Defined ONCE, above both the
// sidebar badge and the rows query below, because they disagreed: the badge
// summed 4 of these and the rows query used all 8, so a listing in
// `listora_payment` ("Awaiting Credits" - the paused-for-credits state this
// release is largely about) showed in the panel while the badge beside it read
// zero. Cross-cutting check 8. Add a status here and both surfaces move.
$listings_statuses = wb_listora_member_listing_statuses();

// ─── Pinned listing type ───
//
// Lets a page's dashboard manage only one type's listings (e.g. Jobs,
// Classifieds, Real Estate on separate pages); empty means every type.
// The stat tiles are scoped too, because they link to the Listings tab and
// must agree with it. Reviews, favourites and claims are not per-type.
$dashboard_type      = sanitize_title( (string) ( $attributes['listingType'] ?? '' ) );
$dashboard_type_args = wb_listora_listing_type_query_args( $dashboard_type );

$stats_data = \WBListora\Core\Dashboard_Data::stats( $user_id, $dashboard_type );

$stat_published = $stats_data['published'];
$stat_pending   = $stats_data['pending'];
$stat_expired   = $stats_data['expired'];
$stat_draft     = $stats_data['draft'];
$stat_total     = $stats_data['total'];
// Everything not live yet (in review, waiting on an email check, or held for credits), so the tile
// agrees with the sidebar total and with the next-step lines.
$stat_waiting        = $stat_pending + (int) $stats_data['verification'] + (int) $stats_data['paused'];
$review_count        = $stats_data['reviews'];
$review_total_count  = $stats_data['reviews_total'];
$favorite_count      = $stats_data['favorites'];
$claim_count         = $stats_data['claims'];
$claim_pending_count = $stats_data['claims_pending'];

// ─── Listing limit (per-role cap + credits overflow) ───
$limit_value        = \WBListora\Core\Listing_Limits::get_user_limit( $user_id );
$limit_count        = \WBListora\Core\Listing_Limits::get_user_count( $user_id );
$limit_remaining    = \WBListora\Core\Listing_Limits::get_remaining( $user_id );
$limit_unlimited    = ( -1 === $limit_value );
$limit_overflow     = \WBListora\Core\Listing_Limits::get_overflow_cost();
$limit_behavior     = \WBListora\Core\Listing_Limits::get_beyond_limit_behavior();
$limit_can_overflow = ( 'credits' === $limit_behavior ) && $limit_overflow > 0;
$limit_purchase_url = \WBListora\Core\Listing_Limits::get_purchase_url();
$limit_period       = \WBListora\Core\Listing_Limits::get_period();
$limit_period_label = \WBListora\Core\Listing_Limits::get_period_label();

// ─── User Listings ───
/*
 * Paginated, like Claims below.
 *
 * These four tabs used to take a flat `LIMIT 20` with no way forward while the
 * stat tile above them rendered the real COUNT(*) — so the numbers visibly
 * disagreed with the list underneath, and a vendor with 50 listings could only
 * manage 20 of them from the frontend (LST-F-06). The page size is filterable
 * because "20" is a layout guess, not a product decision.
 */
$listings_per_page = max( 1, (int) apply_filters( 'wb_listora_dashboard_per_page', 20, 'listings', $user_id ) );
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameter, sanitized, no state change
$listings_page   = isset( $_GET['listings_page'] ) ? max( 1, absint( wp_unslash( $_GET['listings_page'] ) ) ) : 1;
$listings_filter = isset( $_GET['listings_filter'] ) ? sanitize_key( wp_unslash( $_GET['listings_filter'] ) ) : 'all';
// Search and status, applied to the query like the renewal filter so every
// page is covered, not only the twenty on screen.
$listings_search = isset( $_GET['listings_search'] ) ? sanitize_text_field( wp_unslash( $_GET['listings_search'] ) ) : '';
$listings_status = isset( $_GET['listings_status'] ) ? sanitize_key( wp_unslash( $_GET['listings_status'] ) ) : '';
// phpcs:enable WordPress.Security.NonceVerification.Recommended
if ( ! in_array( $listings_status, $listings_statuses, true ) ) {
	$listings_status = '';
}

// Renewal filter, applied to the query (not client-side to the 20 rows on
// screen) so listings on later pages are found. States match the row
// classification in tab-listings.php: expired = listora_expired; expiring =
// published with an expiry inside the renewal window; active = published
// and not expiring.
if ( ! in_array( $listings_filter, array( 'all', 'active', 'expiring', 'expired' ), true ) || ! wb_listora_feature_enabled( 'renewal' ) ) {
	$listings_filter = 'all';
}

$listings_filter_args = array();
if ( 'all' !== $listings_filter ) {
	if ( 'expired' === $listings_filter ) {
		$listings_filter_args = array( 'post_status' => array( 'listora_expired' ) );
	} else {
		// One expiring set for both filters, by ID, so a listing is never under
		// both Active and Expiring soon.
		$listings_expiring_ids = \WBListora\Core\Dashboard_Data::expiring_listing_ids( $user_id, $dashboard_type_args );

		$listings_filter_args = 'expiring' === $listings_filter
			? array(
				'post_status' => array( 'publish' ),
				'post__in'    => $listings_expiring_ids ? $listings_expiring_ids : array( 0 ),
			)
			: array(
				'post_status'  => array( 'publish' ),
				'post__not_in' => $listings_expiring_ids, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- a member's expiring listings, a handful of IDs.
			);
	}
}

// Dedicated COUNT for the total, exactly like the three tabs below.
//
// NOT WP_Query's found_posts: with `paged` past the end WordPress returns an
// empty result set and a found_posts of 0, so a clamp built on it never fires
// and `?listings_page=99999` renders the empty state as though the member had
// no listings at all. Counting first means the clamp always has a real total to
// clamp against.
// Shared with GET /dashboard/listings so the web page and the app cannot
// disagree about how many listings of this type a member has.
$listings_total = wb_listora_count_user_listings( $user_id, $listings_statuses, $dashboard_type );

// Unfiltered total, kept for "does this member have any listings at all" -
// a filter that matches nothing is not the same as an empty dashboard.
$listings_total_all = $listings_total;

// A status narrows whatever the renewal filter allowed; a search narrows by
// title and content through WP_Query's own matching.
if ( '' !== $listings_status ) {
	$listings_filter_args['post_status'] = array( $listings_status );
}
if ( '' !== $listings_search ) {
	$listings_filter_args['s'] = $listings_search;
}
$listings_is_filtered = 'all' !== $listings_filter || '' !== $listings_status || '' !== $listings_search;

if ( $listings_is_filtered ) {
	// Page-1 found_posts is exact; the clamp below then has a real total, for
	// the same reason the unfiltered path counts first.
	$listings_filter_count = new WP_Query(
		array_merge(
			array(
				'post_type'      => 'listora_listing',
				'author'         => $user_id,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			),
			$listings_filter_args,
			$dashboard_type_args
		)
	);
	$listings_total        = (int) $listings_filter_count->found_posts;
}

$listings_total_pages = (int) ceil( $listings_total / $listings_per_page );

// Clamp an out-of-range page back into the valid window so a stale or
// hand-edited `?listings_page=999` renders the last real page, not an empty
// tab. Same guard Claims uses.
if ( $listings_total_pages > 0 && $listings_page > $listings_total_pages ) {
	$listings_page = $listings_total_pages;
}

$listings_query = new WP_Query(
	array_merge(
		array(
			'post_type'      => 'listora_listing',
			// listora_payment = Pro plan activation failed (insufficient credits).
			// Vendor MUST see these so they can top up + auto-resume — without
			// listora_payment in the fetch, paused listings are invisible.
			'post_status'    => $listings_statuses,
			'author'         => $user_id,
			'posts_per_page' => $listings_per_page,
			'paged'          => $listings_page,
			'orderby'        => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'order'          => 'DESC',
			// The total came from the COUNT above; skip SQL_CALC_FOUND_ROWS.
			'no_found_rows'  => true,
		),
		$listings_filter_args,
		$dashboard_type_args
	)
);

$user_listings = $listings_query->posts;

// ─── View counts (analytics-lite) ───
// One batched SUM query for the whole page of listings — never one query per
// row (100k-scale rule). Surfaces the per-listing view count on each dashboard
// listing row. Works whether Free or Pro wrote the `view` rows.
$listing_views = array();
if ( ! empty( $user_listings ) && class_exists( '\\WBListora\\Features\\Analytics_Lite' ) ) {
	$listing_views = \WBListora\Features\Analytics_Lite::prepare_views(
		wp_list_pluck( $user_listings, 'ID' )
	);
}

// ─── User Reviews ───
// Both review lists and favourites paginate on the same model as listings above:
// a dedicated COUNT(*) for the total, LIMIT/OFFSET for the slice. The counts are
// what the stat tiles render, so tile and list can no longer disagree.
$reviews_written_per_page  = max( 1, (int) apply_filters( 'wb_listora_dashboard_per_page', 20, 'reviews_written', $user_id ) );
$reviews_received_per_page = max( 1, (int) apply_filters( 'wb_listora_dashboard_per_page', 20, 'reviews_received', $user_id ) );
$favorites_per_page        = max( 1, (int) apply_filters( 'wb_listora_dashboard_per_page', 20, 'favorites', $user_id ) );

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameter, sanitized, no state change
$reviews_written_page  = isset( $_GET['reviews_page'] ) ? max( 1, absint( wp_unslash( $_GET['reviews_page'] ) ) ) : 1;
$reviews_received_page = isset( $_GET['received_page'] ) ? max( 1, absint( wp_unslash( $_GET['received_page'] ) ) ) : 1;
$favorites_page        = isset( $_GET['favorites_page'] ) ? max( 1, absint( wp_unslash( $_GET['favorites_page'] ) ) ) : 1;
// phpcs:enable WordPress.Security.NonceVerification.Recommended

$reviews_written_total = \WBListora\Core\Dashboard_Data::count_reviews_written( $user_id );
$reviews_written_pages = (int) ceil( $reviews_written_total / $reviews_written_per_page );
if ( $reviews_written_pages > 0 && $reviews_written_page > $reviews_written_pages ) {
	$reviews_written_page = $reviews_written_pages;
}
$user_reviews = \WBListora\Core\Dashboard_Data::list_reviews_written( $user_id, $reviews_written_per_page, ( $reviews_written_page - 1 ) * $reviews_written_per_page );

$reviews_received_total = \WBListora\Core\Dashboard_Data::count_reviews_received( $user_id );
$reviews_received_pages = (int) ceil( $reviews_received_total / $reviews_received_per_page );
if ( $reviews_received_pages > 0 && $reviews_received_page > $reviews_received_pages ) {
	$reviews_received_page = $reviews_received_pages;
}
$reviews_received = \WBListora\Core\Dashboard_Data::list_reviews_received( $user_id, $reviews_received_per_page, ( $reviews_received_page - 1 ) * $reviews_received_per_page );

// ─── User Favorites ───
$favorites_total = \WBListora\Core\Dashboard_Data::count_favorites( $user_id );
$favorites_pages = (int) ceil( $favorites_total / $favorites_per_page );
if ( $favorites_pages > 0 && $favorites_page > $favorites_pages ) {
	$favorites_page = $favorites_pages;
}
$favorite_ids = \WBListora\Core\Dashboard_Data::list_favorite_ids( $user_id, $favorites_per_page, ( $favorites_page - 1 ) * $favorites_per_page );

// ─── User Claims ───
$user_claims         = array();
$pending_claim_count = 0;
$claims_per_page     = 20;
$claims_page         = 1;
$claims_total        = 0;
$claims_total_pages  = 0;
if ( $show_claims ) {
	// Page is read from the URL the same way the active tab is (`?tab=`
	// above) — a `?claims_page=N` reload re-renders this panel server-side
	// with the matching slice, so pagination works without JS and survives
	// the back button. Matches the listing-grid `listora_page` pattern.
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view parameter, sanitized, no state change
	$claims_page = isset( $_GET['claims_page'] ) ? max( 1, absint( wp_unslash( $_GET['claims_page'] ) ) ) : 1;
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	$claims_total       = \WBListora\Core\Dashboard_Data::count_claims( $user_id );
	$claims_total_pages = (int) ceil( $claims_total / $claims_per_page );
	// A stale ?claims_page=999 shows the last real page, not an empty list.
	if ( $claims_total_pages > 0 && $claims_page > $claims_total_pages ) {
		$claims_page = $claims_total_pages;
	}
	$user_claims         = \WBListora\Core\Dashboard_Data::list_claims( $user_id, $claims_per_page, ( $claims_page - 1 ) * $claims_per_page );
	$pending_claim_count = \WBListora\Core\Dashboard_Data::count_claims( $user_id, 'pending' );
}

// ─── Credits ───
/**
 * Filter whether customer-facing credit surfaces render.
 *
 * Default is SDK availability — the Wbcom Credits SDK ships inside Free
 * (`libs/wbcom-credits-sdk`), so on a Free-only install this resolves exactly
 * as before this filter existed. Pro returns false here when its
 * `monetization` feature toggle is off, hiding the dashboard Credits tab,
 * ledger, and every Buy Credits CTA together (the same value flows into
 * nav.php, tab-credits.php, and the paused-row CTA in tab-listings.php).
 *
 * @since 1.2.0
 *
 * @param bool $show_credits Whether credit surfaces should render.
 */

// Show the Credits tab only when a real credit economy exists: the SDK ships
// inside Free, so class_exists() alone is true with no purchase path. The
// canonical member-credits gate (also used by the submission block) applies
// the wb_listora_show_credits filter. A member with a balance or history
// keeps the tab; its buy parts follow wb_listora_should_show_member_credits().
$show_credits        = wb_listora_should_show_member_credit_record( $user_id );
$credit_balance      = 0;
$credit_threshold    = 0;
$credit_packs        = array();
$credit_ledger       = array();
$credit_ledger_page  = 1;
$credit_ledger_pages = 0;
$credit_purchase_url = '';
// A Listora credit is one unit of the store currency, so balances and ledger
// rows are formatted with that currency's decimal places: 2 for USD/EUR, 0 for
// JPY. The template needs both to turn raw ledger minor units back into credits.
$credit_currency = wb_listora_credit_currency();
$credit_decimals = wb_listora_credit_decimals();

if ( $show_credits ) {
	// MAJOR units. The ledger stores integer MINOR units under money mode, so
	// get_balance() showed a member with 7.40 credits a balance of "740" and
	// never tripped the low-credit threshold below (which is in credits).
	$credit_balance   = wb_listora_credit_balance( (int) $user_id );
	$credit_threshold = (int) get_option( 'wb_listora_low_credit_threshold', 5 );
	// Paged like the other tabs.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation state.
	$credit_ledger_page  = isset( $_GET['credits_page'] ) ? max( 1, absint( wp_unslash( $_GET['credits_page'] ) ) ) : 1;
	$credit_ledger_pages = (int) ceil( wb_listora_credit_ledger_count( (int) $user_id ) / 20 );
	$credit_ledger_page  = $credit_ledger_pages > 0 ? min( $credit_ledger_page, $credit_ledger_pages ) : 1;
	$credit_ledger       = wb_listora_credit_ledger_page( (int) $user_id, $credit_ledger_page, 20 );
	// We're rendering the dashboard itself — wb_listora_get_credits_purchase_url()
	// auto-resolves to the dashboard credits tab as a fallback (legitimate for
	// listing-submission's "buy credits" CTA, etc.), but here it would be self-
	// referential. Only treat the explicit option/filter value as a real external
	// store; otherwise leave empty so the template suppresses CTAs that have
	// nowhere to go.
	$credit_purchase_url = wb_listora_get_external_credit_store_url();
	if ( '' !== $credit_purchase_url && is_numeric( $credit_purchase_url ) ) {
		$credit_purchase_url = (string) get_permalink( (int) $credit_purchase_url );
	}
	/** This filter is documented in wb-listora.php */
	$credit_purchase_url = (string) apply_filters( 'wb_listora_credits_purchase_url', $credit_purchase_url );

	// Detect whether the SDK has any payment gateway in a state that can
	// actually accept a checkout (built-in: Stripe, PayPal; consumers may
	// register more on `wbcom_credits_register_gateways`). When zero
	// gateways are available AND no external purchase URL is configured,
	// every "Buy Credits" CTA would lead to a dead end — the template
	// suppresses them in that case.
	$has_payment_gateway = array() !== wb_listora_credit_gateways();

	/**
	 * Final say on whether the dashboard surfaces credit-purchase CTAs.
	 *
	 * Defaults to the SDK probe above. Pro hooks here when the admin has
	 * toggled "Accept online credit purchases" OFF so the dashboard hides
	 * Buy Credits surfaces even if a gateway happens to be technically
	 * configured but disabled at the policy layer.
	 *
	 * @param bool $has_payment_gateway True when ≥1 SDK gateway is available.
	 * @param int  $user_id             User rendering the dashboard.
	 */
	$has_payment_gateway = (bool) apply_filters( 'wb_listora_has_payment_gateway', $has_payment_gateway, $user_id );

	// Display-ready packs from the one shared builder, so this tab and the Buy
	// Credits block always offer the same buttons for the same pack.
	$credit_packs = wb_listora_get_purchasable_credit_packs();
}

$context = (string) wp_json_encode( array( 'activeTab' => $default_tab ) );

$visibility_classes = \WBListora\Block_CSS::visibility_classes( $attributes );
$block_classes      = 'listora-block' . ( $unique_id ? ' listora-block-' . $unique_id : '' ) . ( $visibility_classes ? ' ' . $visibility_classes : '' );

$wrapper_attrs = get_block_wrapper_attributes(
	array(
		// Note: the dashboard is NOT wrapped in `.listora-page--dashboard`
		// because its interior uses a bespoke `display: flex` sidebar+main
		// layout that conflicts with the canonical shell's `flex-direction:
		// column`. When the dashboard's inner sections migrate to the
		// canonical card primitive vocabulary, the outer shell can be added
		// then. Tracked under tech-debt for the next pass.
		'class'               => 'listora-dashboard ' . $block_classes,
		'data-wp-interactive' => 'listora/directory',
		// Wires onDashboardInit (src/blocks/user-dashboard/view.js) so the URL
		// hash (#reviews, #favorites, etc.) restores the active tab on load and
		// after submitReply's location.reload().
		'data-wp-init'        => 'callbacks.onDashboardInit',
		'data-wp-context'     => $context,
	)
);

// Status labels with pill classes.
$status_map = array(
	'publish'              => array(
		'label' => __( 'Published', 'wb-listora' ),
		'class' => 'listora-dashboard__status--publish',
	),
	'pending'              => array(
		'label' => __( 'Pending Review', 'wb-listora' ),
		'class' => 'listora-dashboard__status--pending',
	),
	'draft'                => array(
		'label' => __( 'Draft', 'wb-listora' ),
		'class' => 'listora-dashboard__status--draft',
	),
	'listora_expired'      => array(
		'label' => __( 'Expired', 'wb-listora' ),
		'class' => 'listora-dashboard__status--expired',
	),
	'listora_rejected'     => array(
		'label' => __( 'Rejected', 'wb-listora' ),
		'class' => 'listora-dashboard__status--rejected',
	),
	'listora_deactivated'  => array(
		'label' => __( 'Deactivated', 'wb-listora' ),
		'class' => 'listora-dashboard__status--deactivated',
	),
	'pending_verification' => array(
		'label' => __( 'Pending Verification', 'wb-listora' ),
		'class' => 'listora-dashboard__status--pending-verification',
	),
	'listora_payment'      => array(
		'label' => __( 'Awaiting Credits', 'wb-listora' ),
		'class' => 'listora-dashboard__status--awaiting-credits',
	),
);

// A ?tab= for a tab this member can't see (Credits while Monetization is
// off, Claims or Favorites switched off) falls back to Overview instead of
// a heading over an empty pane.
$listora_tab_shown = array(
	'listings'  => $show_listings,
	'reviews'   => $show_reviews,
	'favorites' => $show_favorites,
	'profile'   => $show_profile,
	'claims'    => $show_claims,
	'credits'   => $show_credits,
);
if ( isset( $listora_tab_shown[ $default_tab ] ) && ! $listora_tab_shown[ $default_tab ] ) {
	$default_tab = 'overview';
}
?>

<?php echo \WBListora\Block_CSS::render( $unique_id, $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block_CSS::render builds the style tag and strips '<' from it. ?>
<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() escapes its output. ?>>

	<?php
	// ─── Sidebar Navigation (overridable template) ───
	$nav_view_data              = array(
		'user'                => $user,
		'user_id'             => $user_id,
		'default_tab'         => $default_tab,
		'show_listings'       => $show_listings,
		'show_reviews'        => $show_reviews,
		'show_favorites'      => $show_favorites,
		'show_profile'        => $show_profile,
		'show_credits'        => $show_credits,
		'show_claims'         => $show_claims,
		'credit_balance'      => $credit_balance,
		'stat_total'          => $stat_total,
		'review_count'        => $review_total_count,
		'favorite_count'      => $favorite_count,
		'pending_claim_count' => $pending_claim_count,
	);
	$nav_view_data['view_data'] = $nav_view_data;
	wb_listora_get_template( 'blocks/user-dashboard/nav.php', $nav_view_data );
	?>

	<?php // ─── Main Content ─── ?>
	<div class="listora-dashboard__main">

		<?php // ─── Header ─── ?>
		<div class="listora-dashboard__header">
			<?php
			/*
			 * The heading names the SECTION, not the person: it is the heading a
			 * member looks at to know where they are. Labels come from the same map
			 * as the document title, so the browser tab, sidebar and heading agree.
			 * The greeting is a subtitle.
			 */
			$listora_dash_labels  = function_exists( 'wb_listora_get_dashboard_tab_labels' )
				? wb_listora_get_dashboard_tab_labels()
				: array();
			$listora_dash_heading = $listora_dash_labels[ $default_tab ] ?? __( 'Dashboard', 'wb-listora' );
			?>
			<div class="listora-dashboard__heading-group">
			<?php
			// A block theme prints the page title above the block; do not show the same words twice.
			$listora_page_title = wp_is_block_theme() && is_page() ? wp_specialchars_decode( get_the_title( get_queried_object_id() ), ENT_QUOTES ) : ''; // decode-ok: only compared with the heading and printed through esc_attr().
			?>
			<h1 class="listora-dashboard__title<?php echo $listora_page_title === $listora_dash_heading ? ' is-page-title' : ''; ?>" data-listora-dash-heading data-page-title="<?php echo esc_attr( $listora_page_title ); ?>">
				<?php echo esc_html( $listora_dash_heading ); ?>
			</h1>
			<p class="listora-dashboard__greeting">
				<?php
				printf(
					/* translators: %s: user display name */
					esc_html__( 'Hello, %s!', 'wb-listora' ),
					esc_html( $user->display_name )
				);
				?>
			</p>
			</div>
			<?php
			/*
			 * Buffered so the wrapper is only emitted when something is in it.
			 *
			 * It holds the Add Listing button, which disappears when the owner
			 * switches submissions off, and a hook Pro uses for "Post a Need",
			 * which disappears with Reverse Listings. Turn both off and the
			 * markup used to render an empty flex container that still took its
			 * gap and padding — a visible hole in the header with nothing in it.
			 *
			 * Whether the hook prints anything cannot be known before it runs,
			 * so the only honest test is to run it and look.
			 */
			ob_start();
			// Adding a listing is the task on these tabs only: elsewhere Add Listing is secondary (one
			// filled button per view, e.g. Credits has Buy Credits) and a phone hides the actions.
			// With no listings yet, My Listings' empty card carries its own Add button.
			$listora_task_tabs = 0 === $listings_total_all ? array( 'overview' ) : array( 'overview', 'listings' );
			$listora_on_task   = in_array( $default_tab, $listora_task_tabs, true );
			?>
				<?php
				/*
				 * A disabled feature must not advertise itself: with the `submission`
				 * toggle off the submission block renders nothing, so this CTA would
				 * lead to a blank page.
				 */
				if ( wb_listora_can_offer_submission() ) :
					?>
				<a href="<?php echo esc_url( wb_listora_get_dashboard_add_url() ); ?>" class="listora-btn <?php echo $listora_on_task ? 'listora-btn--primary' : 'listora-btn--secondary'; ?> listora-dashboard__add-listing">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
					<?php esc_html_e( 'Add Listing', 'wb-listora' ); ?>
				</a>
					<?php
				endif;
				?>
				<?php
				/**
				 * Action hook for Pro / 3rd-party plugins to inject extra
				 * primary CTAs into the vendor dashboard header. Pro's
				 * Reverse_Listings feature appends a "Post a Need" button
				 * here so buyers + vendors can find the marketplace entry
				 * point alongside Add Listing.
				 *
				 * @since 1.0.5
				 *
				 * @param int     $user_id Current user ID.
				 * @param WP_User $user    Current user.
				 */
				do_action( 'wb_listora_dashboard_header_actions', $user_id, $user );
				?>
			<?php
			$listora_header_actions = trim( (string) ob_get_clean() );

			if ( '' !== $listora_header_actions ) {
				printf(
					'<div class="listora-dashboard__header-actions%1$s" data-listora-task-tabs="%2$s">%3$s</div>',
					$listora_on_task ? '' : ' is-off-task',
					esc_attr( implode( ' ', $listora_task_tabs ) ),
					$listora_header_actions // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Buffered markup already escaped at each of its own output points.
				);
			}
			?>
		</div>

		<?php
		// Account deletion pending: the date, and Cancel (the same service as the app and the owner's screen).
		$listora_delete_after = \WBListora\Privacy\Account_Deletion::delete_after( (int) $user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag from our own redirect.
		$listora_deletion_flag = isset( $_GET['listora_deletion'] ) ? sanitize_key( wp_unslash( $_GET['listora_deletion'] ) ) : '';
		if ( $listora_delete_after > time() ) :
			?>
		<p class="listora-dashboard__notice listora-dashboard__notice--deletion" role="status">
			<?php
			printf(
				/* translators: %s: date */
				esc_html__( 'Your account is paused and will be deleted on %s, with everything you posted.', 'wb-listora' ),
				esc_html( wb_listora_date_label( $listora_delete_after ) )
			);
			?>
			<a class="listora-btn listora-btn--secondary listora-btn--sm" href="<?php echo esc_url( \WBListora\Privacy\Account_Deletion::cancel_url( (int) $user_id ) ); ?>"><?php esc_html_e( 'Cancel deletion', 'wb-listora' ); ?></a>
		</p>
		<?php elseif ( 'cancelled' === $listora_deletion_flag ) : ?>
		<p class="listora-dashboard__notice" role="status"><?php esc_html_e( 'Deletion cancelled. Your account is back to normal.', 'wb-listora' ); ?></p>
		<?php endif; ?>

		<?php if ( '' !== $listora_unknown_tab ) : ?>
		<p class="listora-dashboard__notice" role="status">
			<?php
			printf(
				/* translators: %s: the section name from the link */
				esc_html__( 'There is no "%s" section in your dashboard. Showing Overview instead.', 'wb-listora' ),
				esc_html( $listora_unknown_tab )
			);
			?>
		</p>
		<?php endif; ?>

		<?php
		// ─── Overview Panel ───
		// Default landing tab. Contains the dashboard summary (stats cards
		// + listing-limit card). When the user switches to a focused tab
		// (Listings / Reviews / etc.) this panel is hidden by the
		// `hidden` attribute and the IAPI tab-switch logic.
		?>
		<div role="tabpanel" id="dash-panel-overview" aria-labelledby="dash-tab-overview" class="listora-dashboard__panel"<?php echo 'overview' === $default_tab ? '' : ' hidden'; ?>>
		<?php
		// ─── Stats Cards (anchors → open matching tab) ───
		//
		// Anchors, not <button>s. Themes (BuddyX, Reign, Astra, GeneratePress)
		// ship aggressive `button:not(...)` rules at specificity 0,7,1 that
		// paint every custom <button> in the brand accent — turning a
		// supposed-to-be-white stat card into a brand-coloured tile with
		// invisible text. A stat-card is semantically a tile that NAVIGATES
		// to a tab, so <a href="?tab=..."> is the right element. Theme button
		// rules don't apply, Listora's own bg+fg tokens win uncontested, and
		// the URL is a progressive-enhancement fallback when IAPI hasn't
		// hydrated (right-click "Open in new tab" works too).
		$stats_base = remove_query_arg( 'tab' );

		/*
		 * Next steps first: the things a member can act on now, each a link to
		 * where the action lives. Built from counts the stats block already
		 * computed, so it costs nothing extra.
		 */
		$listora_todos       = array();
		$listora_stat_paused = (int) ( $stats_data['paused'] ?? 0 );
		$listora_stat_verify = (int) ( $stats_data['verification'] ?? 0 );
		if ( $listora_stat_paused > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of listings */ _n( '%d listing is paused and needs credits to go live', '%d listings are paused and need credits to go live', $listora_stat_paused, 'wb-listora' ), $listora_stat_paused ),
				'href' => add_query_arg(
					array(
						'tab'             => 'listings',
						'listings_status' => 'listora_payment',
					),
					$stats_base
				),
				'tab'  => 'listings',
			);
		}
		if ( $listora_stat_verify > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of listings */ _n( '%d listing is waiting for you to verify your email', '%d listings are waiting for you to verify your email', $listora_stat_verify, 'wb-listora' ), $listora_stat_verify ),
				'href' => add_query_arg(
					array(
						'tab'             => 'listings',
						'listings_status' => 'pending_verification',
					),
					$stats_base
				),
				'tab'  => 'listings',
			);
		}
		if ( $stat_pending > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of listings */ _n( '%d listing is awaiting review by the site team', '%d listings are awaiting review by the site team', $stat_pending, 'wb-listora' ), $stat_pending ),
				'href' => add_query_arg(
					array(
						'tab'             => 'listings',
						'listings_status' => 'pending',
					),
					$stats_base
				),
				'tab'  => 'listings',
			);
		}
		// Someone is waiting on the member: an enquiry or a review with no reply.
		$listora_stat_leads = \WBListora\Core\Leads_Dashboard_Tab::visible_to( $user_id )
			? \WBListora\Core\Leads::waiting( $user_id, '1970-01-01 00:00:00', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) )['count']
			: 0;
		if ( $listora_stat_leads > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of messages */ _n( '%d message is waiting for your reply', '%d messages are waiting for your reply', $listora_stat_leads, 'wb-listora' ), $listora_stat_leads ),
				'href' => add_query_arg( 'tab', 'leads', $stats_base ),
				'tab'  => 'leads',
			);
		}
		$listora_stat_unreplied = ! empty( $show_reviews ) && wb_listora_review_replies_enabled() ? \WBListora\Core\Dashboard_Data::count_reviews_unreplied( $user_id ) : 0;
		if ( $listora_stat_unreplied > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of reviews */ _n( '%d review of your listings has no reply', '%d reviews of your listings have no reply', $listora_stat_unreplied, 'wb-listora' ), $listora_stat_unreplied ),
				'href' => add_query_arg( 'tab', 'reviews', $stats_base ),
				'tab'  => 'reviews',
			);
		}
		$listora_stat_expiring = wb_listora_feature_enabled( 'renewal' ) ? count( \WBListora\Core\Dashboard_Data::expiring_listing_ids( $user_id, $dashboard_type_args ) ) : 0;
		if ( $listora_stat_expiring > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of listings */ _n( '%d listing expires soon', '%d listings expire soon', $listora_stat_expiring, 'wb-listora' ), $listora_stat_expiring ),
				'href' => add_query_arg(
					array(
						'tab'             => 'listings',
						'listings_filter' => 'expiring',
					),
					$stats_base
				),
				'tab'  => 'listings',
			);
		}
		if ( $stat_expired > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of listings */ _n( '%d listing has expired and can be renewed', '%d listings have expired and can be renewed', $stat_expired, 'wb-listora' ), $stat_expired ),
				'href' => add_query_arg(
					array(
						'tab'             => 'listings',
						'listings_status' => 'listora_expired',
					),
					$stats_base
				),
				'tab'  => 'listings',
			);
		}
		if ( ! empty( $show_claims ) && $claim_pending_count > 0 ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %d: number of claims */ _n( '%d claim is awaiting a decision', '%d claims are awaiting a decision', $claim_pending_count, 'wb-listora' ), $claim_pending_count ),
				'href' => add_query_arg( 'tab', 'claims', $stats_base ),
				'tab'  => 'claims',
			);
		}
		if ( ! empty( $show_credits ) && $credit_threshold > 0 && (float) $credit_balance < (float) $credit_threshold ) {
			$listora_todos[] = array(
				'text' => sprintf( /* translators: %s: credit balance */ __( 'Your credit balance is low (%s). Top up so listings keep running.', 'wb-listora' ), wb_listora_format_credits( $credit_balance ) ),
				'href' => add_query_arg( 'tab', 'credits', $stats_base ),
				'tab'  => 'credits',
			);
		}
		// With every tile at zero, five zeros say nothing: one panel with the next step instead.
		$listora_new_member = ! $listora_todos && 0 === (int) $listings_total_all && ! $review_total_count && ! $favorite_count && ! $claim_count
			&& 0 !== $limit_remaining && wb_listora_can_offer_submission();
		if ( $listora_new_member ) {
			wb_listora_render_empty_state(
				array(
					'icon'        => 'plus',
					'title'       => __( 'Add your first listing', 'wb-listora' ),
					'description' => __( 'Your listings, reviews and messages will show here.', 'wb-listora' ),
					'cta'         => array(
						'label' => __( 'Add Listing', 'wb-listora' ),
						'url'   => wb_listora_get_dashboard_add_url(),
					),
				)
			);
		} elseif ( ! $listora_todos ) {
			echo '<p class="listora-dashboard__caught-up">' . esc_html__( 'You are all caught up. Nothing is waiting for you.', 'wb-listora' ) . '</p>';
		}
		if ( $listora_todos ) :
			?>
		<section class="listora-dashboard__todos" aria-labelledby="listora-dashboard-todos-title">
			<h2 id="listora-dashboard-todos-title" class="listora-dashboard__section-title"><?php esc_html_e( 'Next steps', 'wb-listora' ); ?></h2>
			<ul class="listora-dashboard__todo-list">
				<?php foreach ( $listora_todos as $listora_todo ) : ?>
				<li class="listora-dashboard__todo">
					<a href="<?php echo esc_url( $listora_todo['href'] ); ?>" class="listora-dashboard__todo-link">
						<span class="listora-dashboard__todo-text"><?php echo esc_html( $listora_todo['text'] ); ?></span>
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
					</a>
				</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php endif; ?>
		<?php if ( ! $listora_new_member ) : ?>
		<div class="listora-dashboard__stats" role="group" aria-label="<?php esc_attr_e( 'Dashboard summary - click a card to open its tab', 'wb-listora' ); ?>">
			<a class="listora-dashboard__stat"
				<?php
				/*
				 * This tile must land on the FILTERED My Listings view
				 * (`listings_status`, a server-side GET filter), so it is a real
				 * navigation and deliberately has no
				 * `data-wp-on--click="actions.switchDashTab"`: that same-page tab reveal
				 * would show the tab without applying the filter.
				 */
				$listora_active_stat_href = add_query_arg(
					array(
						'tab'             => 'listings',
						'listings_status' => 'publish',
					),
					$stats_base
				);
				?>
				href="<?php echo esc_url( $listora_active_stat_href ); ?>"
				aria-label="
				<?php
					/* translators: %d: count of active listings */
					printf( esc_attr__( 'Active listings: %d. Open My Listings.', 'wb-listora' ), (int) $stat_published );
				?>
				">
				<span class="listora-dashboard__stat-icon listora-dashboard__stat-icon--active" aria-hidden="true">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m9 11 3 3L22 4"/></svg>
				</span>
				<span class="listora-dashboard__stat-content">
					<span class="listora-dashboard__stat-value"><?php echo esc_html( number_format_i18n( $stat_published ) ); ?></span>
					<span class="listora-dashboard__stat-label"><?php esc_html_e( 'Active', 'wb-listora' ); ?></span>
				</span>
			</a>
			<a class="listora-dashboard__stat"
				<?php
				// The tile spans several statuses, so it opens the whole list, where each row shows its own status.
				$listora_pending_stat_href = add_query_arg( 'tab', 'listings', $stats_base );
				?>
				href="<?php echo esc_url( $listora_pending_stat_href ); ?>"
				aria-label="
				<?php
					/* translators: %d: count of listings not live yet */
					printf( esc_attr__( 'Pending: %d. Open My Listings.', 'wb-listora' ), (int) $stat_waiting );
				?>
				">
				<span class="listora-dashboard__stat-icon listora-dashboard__stat-icon--pending" aria-hidden="true">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></svg>
				</span>
				<span class="listora-dashboard__stat-content">
					<span class="listora-dashboard__stat-value"><?php echo esc_html( number_format_i18n( $stat_waiting ) ); ?></span>
					<span class="listora-dashboard__stat-label"><?php esc_html_e( 'Pending', 'wb-listora' ); ?></span>
				</span>
			</a>
			<a class="listora-dashboard__stat"
				href="<?php echo esc_url( add_query_arg( 'tab', 'reviews', $stats_base ) ); ?>"
				data-wp-on--click="actions.switchDashTab"
				data-wp-context='{"tabId":"reviews"}'
				aria-label="
				<?php
					/* translators: %d: count of reviews */
					printf( esc_attr__( 'Reviews: %d. Open Reviews tab.', 'wb-listora' ), (int) $review_total_count );
				?>
				">
				<span class="listora-dashboard__stat-icon listora-dashboard__stat-icon--reviews" aria-hidden="true">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
				</span>
				<span class="listora-dashboard__stat-content">
					<span class="listora-dashboard__stat-value"><?php echo esc_html( (string) $review_total_count ); ?></span>
					<span class="listora-dashboard__stat-label"><?php esc_html_e( 'Reviews', 'wb-listora' ); ?></span>
				</span>
			</a>
			<a class="listora-dashboard__stat"
				href="<?php echo esc_url( add_query_arg( 'tab', 'favorites', $stats_base ) ); ?>"
				data-wp-on--click="actions.switchDashTab"
				data-wp-context='{"tabId":"favorites"}'
				aria-label="
				<?php
					/* translators: %d: count of saved listings */
					printf( esc_attr__( 'Saved listings: %d. Open Saved tab.', 'wb-listora' ), (int) $favorite_count );
				?>
				">
				<span class="listora-dashboard__stat-icon listora-dashboard__stat-icon--saved" aria-hidden="true">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg>
				</span>
				<span class="listora-dashboard__stat-content">
					<span class="listora-dashboard__stat-value"><?php echo esc_html( number_format_i18n( $favorite_count ) ); ?></span>
					<span class="listora-dashboard__stat-label"><?php esc_html_e( 'Saved', 'wb-listora' ); ?></span>
				</span>
			</a>
			<?php
			/*
			 * Claims tile. The pending count is in the label rather than the
			 * headline number: "2 claims" is the total the tab lists, while
			 * "1 awaiting review" is what is waiting on somebody.
			 */
			?>
			<a class="listora-dashboard__stat"
				href="<?php echo esc_url( add_query_arg( 'tab', 'claims', $stats_base ) ); ?>"
				data-wp-on--click="actions.switchDashTab"
				data-wp-context='{"tabId":"claims"}'
				aria-label="
				<?php
					/* translators: 1: total claims, 2: claims awaiting review */
					printf( esc_attr__( 'Claims: %1$d, %2$d awaiting review. Open Claims tab.', 'wb-listora' ), (int) $claim_count, (int) $claim_pending_count );
				?>
				">
				<span class="listora-dashboard__stat-icon listora-dashboard__stat-icon--claims" aria-hidden="true">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 12l2 2 4-4"/><path d="M21 12c0 4.97-4.03 9-9 9s-9-4.03-9-9 4.03-9 9-9c1.66 0 3.22.45 4.56 1.24"/></svg>
				</span>
				<span class="listora-dashboard__stat-content">
					<span class="listora-dashboard__stat-value"><?php echo esc_html( (string) $claim_count ); ?></span>
					<span class="listora-dashboard__stat-label">
						<?php
						if ( $claim_pending_count > 0 ) {
							printf(
								/* translators: %d: claims awaiting review */
								esc_html__( 'Claims (%d pending)', 'wb-listora' ),
								(int) $claim_pending_count
							);
						} else {
							esc_html_e( 'Claims', 'wb-listora' );
						}
						?>
					</span>
				</span>
			</a>
		</div>

			<?php // ─── Listing Limit Card ─── ?>
			<?php
			$limit_classes = 'listora-dashboard__limit';
			if ( $limit_unlimited ) {
				$limit_classes .= ' listora-dashboard__limit--unlimited';
			} elseif ( 0 === $limit_remaining ) {
				$limit_classes .= ' listora-dashboard__limit--exhausted';
			} elseif ( $limit_remaining > 0 && $limit_remaining <= 2 ) {
				$limit_classes .= ' listora-dashboard__limit--low';
			}
			?>
		<div class="<?php echo esc_attr( $limit_classes ); ?>" role="region" aria-labelledby="listora-limit-heading">
			<div class="listora-dashboard__limit-main">
				<span class="listora-dashboard__limit-icon" aria-hidden="true">
					<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
						<path d="M12 2v4"/><path d="M12 18v4"/><path d="M4.93 4.93l2.83 2.83"/><path d="M16.24 16.24l2.83 2.83"/><path d="M2 12h4"/><path d="M18 12h4"/><path d="M4.93 19.07l2.83-2.83"/><path d="M16.24 7.76l2.83-2.83"/>
					</svg>
				</span>
				<div class="listora-dashboard__limit-stats">
					<h3 id="listora-limit-heading" class="listora-dashboard__limit-title">
						<?php
						if ( 'calendar_month' === $limit_period ) {
							esc_html_e( 'Your listings this month', 'wb-listora' );
						} elseif ( 'rolling_30d' === $limit_period ) {
							esc_html_e( 'Your listings (last 30 days)', 'wb-listora' );
						} else {
							esc_html_e( 'Your Listings', 'wb-listora' );
						}
						?>
					</h3>
					<div class="listora-dashboard__limit-grid">
						<div class="listora-dashboard__limit-metric">
							<span class="listora-dashboard__limit-value"><?php echo esc_html( (string) $limit_count ); ?></span>
							<span class="listora-dashboard__limit-label">
								<?php
								if ( 'lifetime' === $limit_period ) {
									esc_html_e( 'Active + Pending', 'wb-listora' );
								} else {
									/* translators: period label such as "this month" or "in last 30 days". */
									printf( esc_html__( 'Used %s', 'wb-listora' ), esc_html( $limit_period_label ) );
								}
								?>
							</span>
						</div>
						<div class="listora-dashboard__limit-metric">
							<span class="listora-dashboard__limit-value">
								<?php echo $limit_unlimited ? esc_html__( '∞', 'wb-listora' ) : esc_html( (string) $limit_value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both branches escaped. ?>
							</span>
							<span class="listora-dashboard__limit-label"><?php esc_html_e( 'Limit', 'wb-listora' ); ?></span>
						</div>
						<div class="listora-dashboard__limit-metric">
							<span class="listora-dashboard__limit-value">
								<?php echo $limit_unlimited ? esc_html__( 'Unlimited', 'wb-listora' ) : esc_html( (string) $limit_remaining ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both branches escaped. ?>
							</span>
							<span class="listora-dashboard__limit-label"><?php esc_html_e( 'Remaining', 'wb-listora' ); ?></span>
						</div>
					</div>
				</div>
			</div>

			<?php if ( ! $limit_unlimited && 0 === $limit_remaining && $limit_can_overflow ) : ?>
				<div class="listora-dashboard__limit-cta">
					<p class="listora-dashboard__limit-message">
						<?php
						if ( 'lifetime' === $limit_period ) {
							printf(
								/* translators: %d: credits cost. */
								esc_html( _n( 'You have reached your limit. Submit another listing for %d credit.', 'You have reached your limit. Submit another listing for %d credits.', (int) $limit_overflow, 'wb-listora' ) ),
								(int) $limit_overflow
							);
						} else {
							printf(
								/* translators: 1: period label, 2: credits cost. */
								esc_html( _n( 'You have reached your limit %1$s. Submit another listing for %2$d credit.', 'You have reached your limit %1$s. Submit another listing for %2$d credits.', (int) $limit_overflow, 'wb-listora' ) ),
								esc_html( $limit_period_label ),
								(int) $limit_overflow
							);
						}
						?>
					</p>
					<?php if ( $limit_purchase_url ) : ?>
						<a href="<?php echo esc_url( $limit_purchase_url ); ?>" class="listora-btn listora-btn--secondary listora-btn--sm">
							<?php esc_html_e( 'Buy Credits', 'wb-listora' ); ?>
						</a>
					<?php endif; ?>
					<a href="<?php echo esc_url( wb_listora_get_submit_url() ); ?>" class="listora-btn listora-btn--primary listora-btn--sm">
						<?php
						printf(
							/* translators: %d: credits cost. */
							esc_html( _n( 'Submit for %d credit', 'Submit for %d credits', (int) $limit_overflow, 'wb-listora' ) ),
							(int) $limit_overflow
						);
						?>
					</a>
				</div>
			<?php elseif ( ! $limit_unlimited && 0 === $limit_remaining ) : ?>
				<div class="listora-dashboard__limit-cta">
					<p class="listora-dashboard__limit-message">
						<?php
						if ( 'lifetime' === $limit_period ) {
							esc_html_e( 'You have reached your listing limit. Contact an administrator to request more.', 'wb-listora' );
						} elseif ( 'calendar_month' === $limit_period ) {
							esc_html_e( 'You have reached your listing limit for this month. It will reset on the 1st.', 'wb-listora' );
						} else {
							esc_html_e( 'You have reached your listing limit for the last 30 days. Older listings will roll off the window soon.', 'wb-listora' );
						}
						?>
					</p>
				</div>
			<?php endif; ?>
		</div>
			<?php
			wb_listora_get_template(
				'blocks/user-dashboard/overview-recent.php',
				array(
					'recent_listings' => $listings_total_all ? get_posts(
						array_merge(
							array(
								'post_type'      => 'listora_listing',
								'post_status'    => $listings_statuses,
								'author'         => $user_id,
								'posts_per_page' => 3,
							),
							$dashboard_type_args
						)
					) : array(),
					'recent_reviews'  => $show_reviews ? \WBListora\Core\Dashboard_Data::list_reviews_received( $user_id, 3 ) : array(),
					'status_map'      => $status_map,
				)
			);
		endif;
		?>
		</div><?php // close dash-panel-overview ?>

		<?php
		// ─── My Listings Panel (overridable template) ───
		if ( $show_listings ) :
			$listings_view_data              = array(
				'user_id'              => $user_id,
				'default_tab'          => $default_tab,
				'user_listings'        => $user_listings,
				'status_map'           => $status_map,
				// Per-listing view counts (analytics-lite), prefetched in one
				// batched query above. Keyed by listing ID.
				'listing_views'        => $listing_views,
				// Credits context — needed to render the "Awaiting Credits"
				// recovery row for listora_payment listings. Credits are the
				// ONLY currency in the vendor flow; the row must talk credits,
				// never currency.
				'show_credits'         => $show_credits,
				'credit_balance'       => $credit_balance,
				'credit_decimals'      => $credit_decimals,
				// Pager state — the template renders the nav, this decides the slice.
				'listings_page'        => $listings_page,
				'listings_total'       => $listings_total,
				'listings_total_pages' => $listings_total_pages,
				// Renewal filter — applied server-side; the template needs the
				// active value and whether the member has any listings at all.
				'listings_filter'      => $listings_filter,
				'listings_search'      => $listings_search,
				'listings_status'      => $listings_status,
				'listings_total_all'   => $listings_total_all,
			);
			$listings_view_data['view_data'] = $listings_view_data;
			wb_listora_get_template( 'blocks/user-dashboard/tab-listings.php', $listings_view_data );
		endif;
		?>

		<?php
		// ─── Reviews Panel (overridable template) ───
		if ( $show_reviews ) :
			$reviews_view_data              = array(
				'user_id'                => $user_id,
				'user_reviews'           => $user_reviews,
				'reviews_received'       => $reviews_received,
				'reviews_written_page'   => $reviews_written_page,
				'reviews_written_total'  => $reviews_written_total,
				'reviews_written_pages'  => $reviews_written_pages,
				'reviews_received_page'  => $reviews_received_page,
				'reviews_received_total' => $reviews_received_total,
				'reviews_received_pages' => $reviews_received_pages,
				'review_share'           => \WBListora\Core\Review_Share::card_data( $user_id, $dashboard_type_args ),
			);
			$reviews_view_data['view_data'] = $reviews_view_data;
			wb_listora_get_template( 'blocks/user-dashboard/tab-reviews.php', $reviews_view_data );
		endif;
		?>

		<?php
		// ─── Favorites Panel (overridable template) ───
		if ( $show_favorites ) :
			$favorites_view_data              = array(
				'user_id'         => $user_id,
				'favorite_ids'    => $favorite_ids,
				'favorites_page'  => $favorites_page,
				'favorites_total' => $favorites_total,
				'favorites_pages' => $favorites_pages,
			);
			$favorites_view_data['view_data'] = $favorites_view_data;
			wb_listora_get_template( 'blocks/user-dashboard/tab-favorites.php', $favorites_view_data );
		endif;
		?>

		<?php
		// ─── Claims Panel (overridable template) ───
		if ( $show_claims ) :
			$claims_view_data              = array(
				'user_id'            => $user_id,
				'default_tab'        => $default_tab,
				'user_claims'        => $user_claims,
				'claims_page'        => $claims_page,
				'claims_total_pages' => $claims_total_pages,
				'claims_total'       => $claims_total,
			);
			$claims_view_data['view_data'] = $claims_view_data;
			wb_listora_get_template( 'blocks/user-dashboard/tab-claims.php', $claims_view_data );
		endif;
		?>

		<?php
		// ─── Credits Panel (overridable template) ───
		if ( $show_credits ) :
			// Where Stripe / PayPal send the member back: the Credits tab,
			// carrying any listora_return so the way back to a saved listing
			// survives the gateway.
			$direct_return_url = wb_listora_get_credits_return_url();

			// Surface ?wbcom_credits=success/cancel/error so the template can
			// render a banner above the pack cards. Stripe/PayPal redirect
			// here after the user completes (or cancels) checkout.
			$purchase_status  = '';
			$purchase_credits = 0;
			$purchase_gateway = '';
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only banner after a gateway redirect, which cannot carry a nonce; nothing is written.
			if ( isset( $_GET['wbcom_credits'] ) ) {
				$status_raw = sanitize_key( wp_unslash( (string) $_GET['wbcom_credits'] ) );
				if ( in_array( $status_raw, array( 'success', 'cancel', 'error' ), true ) ) {
					$purchase_status  = $status_raw;
					$purchase_credits = isset( $_GET['credits'] ) ? absint( wp_unslash( (string) $_GET['credits'] ) ) : 0;
					$purchase_gateway = isset( $_GET['gateway'] ) ? sanitize_key( wp_unslash( (string) $_GET['gateway'] ) ) : '';
				}
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			$credits_view_data              = array(
				'user_id'              => $user_id,
				'default_tab'          => $default_tab,
				'credit_balance'       => $credit_balance,
				'credit_threshold'     => $credit_threshold,
				'credit_currency'      => $credit_currency,
				'credit_decimals'      => $credit_decimals,
				'credit_packs'         => $credit_packs,
				'credit_ledger'        => $credit_ledger,
				'credit_ledger_page'   => $credit_ledger_page,
				'credit_ledger_pages'  => $credit_ledger_pages,
				'credit_purchase_url'  => $credit_purchase_url,
				'has_payment_gateway'  => $has_payment_gateway,
				// The single readiness answer. `has_payment_gateway` above is only the
				// direct-gateway half, kept for theme overrides of this template; the
				// status below decides what the member is TOLD.
				'monetization_status'  => wb_listora_get_monetization_status(),
				// Direct-gateway purchase wiring (consumed by the template + view.js).
				'direct_checkout_base' => rest_url( 'wbcom-credits/v1/wb-listora/checkout/' ),
				'direct_return_url'    => $direct_return_url,
				'direct_rest_nonce'    => wp_create_nonce( 'wp_rest' ),
				'purchase_status'      => $purchase_status,
				'purchase_credits'     => $purchase_credits,
				'purchase_gateway'     => $purchase_gateway,
			);
			$credits_view_data['view_data'] = $credits_view_data;
			wb_listora_get_template( 'blocks/user-dashboard/tab-credits.php', $credits_view_data );
		endif;
		?>

		<?php
		/**
		 * Fires after the standard dashboard panels (Listings, Reviews, Favorites).
		 *
		 * Pro hooks in here to render additional panels such as Saved Searches and Analytics.
		 * Each hooked renderer is responsible for outputting both a sidebar nav button
		 * (ideally via a separate `wb_listora_dashboard_nav_items` action) and the panel
		 * `<div role="tabpanel">` markup that follows the same conventions as core panels.
		 *
		 * @since 1.0.0
		 *
		 * @param int $user_id Current user ID.
		 */
		do_action( 'wb_listora_dashboard_sections', $user_id );
		?>

		<?php
		// Pro upsell intentionally NOT rendered on the vendor dashboard.
		// Pro is sold to site owners; vendors can't buy. The same upsell
		// content lives in wp-admin (Listora → Upgrade to Pro page,
		// Dashboard widget, Settings tab banners) where the site owner —
		// the actual buyer — encounters it. See class-pro-promotion.php
		// for the admin-only render sites.
		?>

		<?php
		// ─── Profile Panel (overridable template) ───
		if ( $show_profile ) :
			$profile_view_data              = array(
				'user_id' => $user_id,
				'user'    => $user,
			);
			$profile_view_data['view_data'] = $profile_view_data;
			wb_listora_get_template( 'blocks/user-dashboard/tab-profile.php', $profile_view_data );
		endif;
		?>

	</div>
</div>
