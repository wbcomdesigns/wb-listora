<?php
/**
 * Pro Promotion — upsell surfaces for the Free plugin.
 *
 * Every Pro upsell shares one Pro-active gate (`wb_listora_is_pro_active()`)
 * and one UTM-tagged upgrade URL: the "Upgrade to Pro" page, the modal from
 * `.listora-pro-badge` chips, frontend CTAs (dashboard Reviews tab footer,
 * listing detail OSM map, Submissions settings banner) and a dashboard
 * widget. All hide when Pro is active; dismissals last 3 days (cookie).
 * Override per surface with `wb_listora_pro_cta_should_show( $surface )`.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

use WBListora\Integrations\Product_Pages;

defined( 'ABSPATH' ) || exit;

/**
 * Pro promotion / upsell surface coordinator.
 */
class Pro_Promotion {

	/**
	 * Submenu slug for the upgrade page.
	 */
	const PAGE_SLUG = 'listora-upgrade';

	/**
	 * Cookie prefix used for dismissable CTAs.
	 */
	const COOKIE_PREFIX = 'wb_listora_promo_';

	/**
	 * UTM-tagged upgrade URL builder.
	 *
	 * @param string $medium   utm_medium value (e.g. "upgrade-page", "modal").
	 * @param string $campaign utm_campaign value.
	 * @param string $anchor   Optional URL fragment.
	 * @return string
	 */
	public static function upgrade_url( $medium = 'upgrade-page', $campaign = 'free-to-pro', $anchor = '' ) {
		$base = 'https://wbcomdesigns.com/downloads/listora/';
		$args = array(
			'utm_source'   => 'plugin',
			'utm_medium'   => sanitize_key( $medium ),
			'utm_campaign' => sanitize_key( $campaign ),
		);

		$url = add_query_arg( $args, $base );
		if ( $anchor ) {
			$url .= '#' . ltrim( $anchor, '#' );
		}

		/** This filter is documented in includes/class-template-helpers.php */
		return (string) apply_filters( 'wb_listora_upgrade_url', $url );
	}

	/**
	 * Internal admin URL for the upgrade page.
	 *
	 * @param string $anchor Optional anchor.
	 * @return string
	 */
	public static function upgrade_page_url( $anchor = '' ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		if ( $anchor ) {
			$url .= '#' . ltrim( $anchor, '#' );
		}
		return $url;
	}

	/**
	 * Constructor — registers all hooks. Bails early when Pro is active so we
	 * never even register upsell surfaces in that case (cleanest possible
	 * "no nagging" guarantee).
	 */
	public function __construct() {
		if ( wb_listora_is_pro_active() ) {
			return;
		}

		// Admin: submenu, page render, dashboard widget.
		add_action( 'admin_menu', array( $this, 'register_submenu' ), 50 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ), 20 );

		// AJAX: license validation + dismissal tracking.
		add_action( 'wp_ajax_wb_listora_dismiss_promo', array( $this, 'ajax_dismiss_promo' ) );

		// Settings page: inline banner on Submissions tab + modal mount.
		add_action( 'wb_listora_settings_tab_content', array( $this, 'render_submissions_banner' ), 5 );
		add_action( 'admin_footer', array( $this, 'render_admin_modal_root' ) );

		// Note: Pro upsells are admin-only. Vendor-facing surfaces
		// (user dashboard, frontend map, listing detail) carry no CTAs: vendors
		// aren't our buyer, site owners are, and the vendor experience stays
		// clean. The wp-admin upsells above cover every "site owner
		// might want Pro" moment: the Listora menu submenu, the
		// settings-tab inline banner, the WP Dashboard widget.
	}

	/**
	 * Should the given CTA surface render?
	 *
	 * Bails when Pro is active. Filterable per surface ID so 3rd parties
	 * (or WPML/Polylang per-language overrides) can suppress individual CTAs
	 * without unhooking everything.
	 *
	 * @param string $surface Surface identifier.
	 * @return bool
	 */
	public static function should_show( $surface ) {
		if ( wb_listora_is_pro_active() ) {
			return false;
		}

		$cookie_key = self::COOKIE_PREFIX . sanitize_key( $surface );
		if ( isset( $_COOKIE[ $cookie_key ] ) && '1' === $_COOKIE[ $cookie_key ] ) {
			return false;
		}

		/**
		 * Filter whether a Pro CTA surface should render.
		 *
		 * @param bool   $show    Default: true (Pro inactive + not dismissed).
		 * @param string $surface Surface identifier.
		 */
		return (bool) apply_filters( 'wb_listora_pro_cta_should_show', true, $surface );
	}

	// ─────────────────────────────────────────────────────────────────────
	// Admin: submenu + page render
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Register the "Upgrade to Pro" submenu.
	 *
	 * Menu title carries an inline accent dot via HTML — WP allows this and
	 * it keeps the upsell visually distinct from operational menu items
	 * without any extra CSS file.
	 */
	public function register_submenu() {
		add_submenu_page(
			'listora',
			__( 'Free vs Pro', 'wb-listora' ),
			__( 'Free vs Pro', 'wb-listora' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_upgrade_page' )
		);
	}

	/**
	 * Enqueue assets for upgrade page + modal.
	 *
	 * @param string $hook_suffix Current admin hook.
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$is_listora_admin = ( false !== strpos( (string) $hook_suffix, 'listora' ) );
		if ( ! $is_listora_admin ) {
			return;
		}

		// Shared pro-cta CSS (modal reuses some tokens).
		wp_enqueue_style(
			'listora-pro-cta',
			WB_LISTORA_PLUGIN_URL . 'assets/css/shared/pro-cta.css',
			array(),
			WB_LISTORA_VERSION
		);

		// Promotion-specific CSS (upgrade page + modal).
		wp_enqueue_style(
			'listora-pro-promotion',
			WB_LISTORA_PLUGIN_URL . 'assets/css/admin/pro-promotion.css',
			array( 'listora-pro-cta' ),
			WB_LISTORA_VERSION
		);

		// Promotion JS (modal + license validate).
		wp_enqueue_script(
			'listora-pro-promotion',
			WB_LISTORA_PLUGIN_URL . 'assets/js/admin/pro-promotion.js',
			array(),
			WB_LISTORA_VERSION,
			true
		);

		wp_localize_script(
			'listora-pro-promotion',
			'wbListoraPromo',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'wb_listora_promo' ),
				'upgradeUrl'     => self::upgrade_url( 'modal', 'free-to-pro' ),
				'upgradePageUrl' => self::upgrade_page_url(),
				'features'       => $this->get_feature_dictionary(),
				'i18n'           => array(
					'close'        => __( 'Close', 'wb-listora' ),
					'learnMore'    => __( 'Learn more', 'wb-listora' ),
					'upgrade'      => __( 'Upgrade to Pro', 'wb-listora' ),
					'requiresPro'  => __( 'Requires Pro', 'wb-listora' ),
					'networkError' => __( 'Network error. Please try again.', 'wb-listora' ),
				),
			)
		);
	}

	/**
	 * Render the full upgrade page.
	 */
	public function render_upgrade_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		?>
		<div class="wrap wb-listora-admin listora-promo-page">
			<?php
			wb_listora_render_admin_header(
				array(
					'title'       => __( 'Free vs Pro', 'wb-listora' ),
					'icon'        => 'sparkles',
					'description' => __( 'What you have today, and what Pro adds.', 'wb-listora' ),
				)
			);
			Product_Pages::render_free_vs_pro( self::upgrade_url( 'upgrade-page', 'free-to-pro' ) );
			?>
		</div>
		<?php
	}

	// ─────────────────────────────────────────────────────────────────────
	// Comparison data + feature dictionary
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Feature dictionary used by the modal JS.
	 *
	 * Keyed by slug — must match the `data-pro-feature` attribute on badges.
	 *
	 * @return array<string,array{title:string,description:string,anchor:string}>
	 */
	private function get_feature_dictionary() {
		return array(
			'google-maps'      => array(
				'title'       => __( 'Google Maps', 'wb-listora' ),
				'description' => __( 'Switch your directory map from OpenStreetMap to Google Maps tiles, with Places autocomplete on submission, Street View previews on detail pages, and Places-powered geocoding. Free uses OSM tiles which are great for most directories - Pro is for teams that want premium imagery and the familiar Google UI.', 'wb-listora' ),
				'anchor'      => 'feature-google-maps',
			),
			'multi-criteria'   => array(
				'title'       => __( 'Multi-criteria reviews', 'wb-listora' ),
				'description' => __( 'Replace the single 1-5 star rating with per-criterion ratings tailored to each listing type - restaurant food/service/ambiance, hotel rooms/cleanliness/staff, etc. Aggregate scores, criterion breakdowns on detail pages, and search filtering by criterion average.', 'wb-listora' ),
				'anchor'      => 'feature-multi-criteria',
			),
			'photo-reviews'    => array(
				'title'       => __( 'Photo reviews', 'wb-listora' ),
				'description' => __( 'Let reviewers attach photos to their reviews. Lightbox gallery on detail pages, automatic thumbnail generation, EXIF stripping, and per-listing-type upload limits. Drives trust and conversion.', 'wb-listora' ),
				'anchor'      => 'feature-photo-reviews',
			),
			'verification'     => array(
				'title'       => __( 'Verification + Custom Badges', 'wb-listora' ),
				'description' => __( 'Verified-owner badge + admin-defined custom badges (Eco-friendly, Family-owned, Editor\'s Pick) you can apply to any listing. Badges appear on cards, detail pages, search results, and map markers.', 'wb-listora' ),
				'anchor'      => 'feature-verification',
			),
			'credits'          => array(
				'title'       => __( 'Credit system + ledger', 'wb-listora' ),
				'description' => __( 'Charge users in credits for listing submission, featured upgrades, and renewal. Built on the shared Wbcom Credits SDK - Stripe-ready, hold-and-settle ledger, refund support, and admin override tools.', 'wb-listora' ),
				'anchor'      => 'feature-credits',
			),
			'plans'            => array(
				'title'       => __( 'Pricing Plans (CPT)', 'wb-listora' ),
				'description' => __( 'Define paid plans (Bronze/Silver/Gold) with custom credit costs, listing limits, and featured-slot quotas. Plans show on the submission form; users pick a plan, the credit holds, and the listing goes live.', 'wb-listora' ),
				'anchor'      => 'feature-plans',
			),
			'coupons'          => array(
				'title'       => __( 'Coupons', 'wb-listora' ),
				'description' => __( 'Percentage and fixed-amount coupon codes that apply to plan checkout and credit-pack purchases. Per-coupon usage limits, expiration dates, and stackable rules.', 'wb-listora' ),
				'anchor'      => 'feature-coupons',
			),
			'audit-log'        => array(
				'title'       => __( 'Audit Log', 'wb-listora' ),
				'description' => __( 'Every listing/review/claim action - created, edited, deleted, status changed - written to a 90-day rolling audit log with user, IP, and before/after snapshot. Filter by entity, user, or date range.', 'wb-listora' ),
				'anchor'      => 'feature-audit-log',
			),
			'webhooks-out'     => array(
				'title'       => __( 'Outgoing Webhooks', 'wb-listora' ),
				'description' => __( 'Fire HTTP POST webhooks on 11 events - listing.created, listing.updated, review.created, claim.submitted, etc. Includes signing secret, retry queue, and a request log so you can debug deliveries.', 'wb-listora' ),
				'anchor'      => 'feature-webhooks-out',
			),
			'moderators'       => array(
				'title'       => __( 'Moderator Role + round-robin', 'wb-listora' ),
				'description' => __( 'Custom Moderator role that can approve listings/reviews/claims without full admin access. Round-robin assignment so a team of 3 moderators each get every third pending item.', 'wb-listora' ),
				'anchor'      => 'feature-moderators',
			),
			'white-label'      => array(
				'title'       => __( 'White Label', 'wb-listora' ),
				'description' => __( 'Replace "WB Listora" with your own brand name and logo across the admin UI, emails, and dashboard. Optionally hide the plugin from the plugins list for client installs.', 'wb-listora' ),
				'anchor'      => 'feature-white-label',
			),
			'visibility'       => array(
				'title'       => __( 'Visibility Modes', 'wb-listora' ),
				'description' => __( 'Put the directory into Private (logged-in users only) or Coming Soon (admins only) mode in one click - useful for staging directories and pre-launch campaigns.', 'wb-listora' ),
				'anchor'      => 'feature-visibility',
			),
			'analytics'        => array(
				'title'       => __( 'Analytics Dashboard', 'wb-listora' ),
				'description' => __( 'Track listing views, search queries, lead-form submissions, and credit revenue over time. Per-listing analytics for owners on the user dashboard.', 'wb-listora' ),
				'anchor'      => 'feature-analytics',
			),
			'reverse-listings' => array(
				'title'       => __( 'Reverse Listings (Post-a-Need)', 'wb-listora' ),
				'description' => __( 'Two-sided marketplace mode - buyers post what they need, vendors quote, the buyer accepts the best offer. Includes lead-form integration, vendor reputation, and credit-based vendor responses.', 'wb-listora' ),
				'anchor'      => 'feature-reverse-listings',
			),
			'buddypress'       => array(
				'title'       => __( 'BuddyPress / BuddyBoss integration', 'wb-listora' ),
				'description' => __( 'Native integration - listings appear in the activity stream, members get a "My Listings" profile tab, and follow/unfollow notifications fire when listings are updated. Works with both BuddyPress and BuddyBoss.', 'wb-listora' ),
				'anchor'      => 'feature-buddypress',
			),
			'quick-view'       => array(
				'title'       => __( 'Quick View Modal', 'wb-listora' ),
				'description' => __( 'A "Quick View" button on every listing card opens a modal with the gallery, key fields, and CTAs without leaving the listing-grid page. Lifts engagement significantly.', 'wb-listora' ),
				'anchor'      => 'feature-quick-view',
			),
			'compare'          => array(
				'title'       => __( 'Side-by-side comparison', 'wb-listora' ),
				'description' => __( 'Users add up to 4 listings to a comparison tray and view them side-by-side - fields, photos, ratings, and meta - on a dedicated comparison page.', 'wb-listora' ),
				'anchor'      => 'feature-compare',
			),
			'saved-searches'   => array(
				'title'       => __( 'Saved Searches + Daily Alerts', 'wb-listora' ),
				'description' => __( 'Logged-in users save any search (filters + map bounds) and opt into daily-digest emails when new matching listings are published.', 'wb-listora' ),
				'anchor'      => 'feature-saved-searches',
			),
			'pseo'             => array(
				'title'       => __( 'Programmatic SEO pages', 'wb-listora' ),
				'description' => __( 'Auto-generated landing pages for every category × location combination - "Italian restaurants in Brooklyn", "Hotels in Lisbon" - with proper schema, breadcrumbs, and canonical tags.', 'wb-listora' ),
				'anchor'      => 'feature-pseo',
			),
			'lead-form'        => array(
				'title'       => __( 'Lead form (contact owner)', 'wb-listora' ),
				'description' => __( 'Add a configurable lead form to listing detail pages so visitors can message owners directly. Per-listing routing, spam protection, and an admin inbox.', 'wb-listora' ),
				'anchor'      => 'feature-lead-form',
			),
			'digest'           => array(
				'title'       => __( 'Notification Digest', 'wb-listora' ),
				'description' => __( 'Bundle listing notifications into a daily/weekly digest email instead of one-per-event - better for owners with many listings.', 'wb-listora' ),
				'anchor'      => 'feature-digest',
			),
			'infinite-scroll'  => array(
				'title'       => __( 'Infinite Scroll', 'wb-listora' ),
				'description' => __( 'Replace the listing-grid pagination with smooth infinite scroll - listings auto-load as the user scrolls, with a back-to-top button and proper SEO fallback.', 'wb-listora' ),
				'anchor'      => 'feature-infinite-scroll',
			),
			'google-places'    => array(
				'title'       => __( 'Google Places Importer', 'wb-listora' ),
				'description' => __( 'Search Google Places by category and area, then bulk-import the results as listings - name, address, phone, hours, photos, and ratings all pre-filled.', 'wb-listora' ),
				'anchor'      => 'feature-google-places',
			),
			'csv-mapper'       => array(
				'title'       => __( 'Visual CSV Field Mapper', 'wb-listora' ),
				'description' => __( 'Drag-and-drop UI for mapping CSV columns to Listora fields - preview rows, transform values, and validate before import.', 'wb-listora' ),
				'anchor'      => 'feature-csv-mapper',
			),
			'migrators'        => array(
				'title'       => __( '4 Competitor Migrators', 'wb-listora' ),
				'description' => __( 'One-click visual migration from GeoDirectory, Business Directory Plugin, Listify, and HivePress - listings, taxonomies, reviews, and media.', 'wb-listora' ),
				'anchor'      => 'feature-migrators',
			),
		);
	}

	// ─────────────────────────────────────────────────────────────────────
	// Modal mount
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Render a hidden modal root in the admin footer.
	 *
	 * The JS clones content into this when a Pro badge is clicked.
	 */
	public function render_admin_modal_root() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'listora' ) ) {
			return;
		}
		?>
		<div id="listora-promo-modal" class="listora-promo-modal" hidden role="dialog" aria-modal="true" aria-labelledby="listora-promo-modal-title">
			<div class="listora-promo-modal__backdrop" data-promo-close></div>
			<div class="listora-promo-modal__dialog" role="document">
				<button type="button" class="listora-promo-modal__close wp-element-button" data-promo-close aria-label="<?php esc_attr_e( 'Close', 'wb-listora' ); ?>">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
				</button>
				<div class="listora-promo-modal__badge">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
					<?php esc_html_e( 'Pro', 'wb-listora' ); ?>
				</div>
				<h2 id="listora-promo-modal-title" class="listora-promo-modal__title"></h2>
				<p class="listora-promo-modal__desc"></p>
				<div class="listora-promo-modal__actions">
					<a href="#" class="listora-btn wp-element-button listora-promo-modal__learn" data-promo-learn>
						<?php esc_html_e( 'Learn more', 'wb-listora' ); ?>
					</a>
					<a href="#" class="listora-btn wp-element-button listora-btn--primary listora-promo-modal__upgrade" data-promo-upgrade target="_blank" rel="noopener">
						<?php esc_html_e( 'Upgrade to Pro', 'wb-listora' ); ?>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	// ─────────────────────────────────────────────────────────────────────
	// Frontend CTAs
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Render the Submissions-tab inline banner.
	 *
	 * @param string $tab_id Tab being rendered.
	 */
	public function render_submissions_banner( $tab_id ) {
		if ( 'submissions' !== $tab_id ) {
			return;
		}
		if ( ! self::should_show( 'settings_submissions' ) ) {
			return;
		}

		$upgrade_url = self::upgrade_url( 'settings-submissions', 'free-to-pro' );
		?>
		<div class="listora-pro-cta listora-pro-cta--banner" data-promo-surface="settings_submissions" role="complementary">
			<div class="listora-pro-cta__badge" aria-hidden="true">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
				<?php esc_html_e( 'Pro', 'wb-listora' ); ?>
			</div>
			<div class="listora-pro-cta__body">
				<h3 class="listora-pro-cta__title"><?php esc_html_e( 'Want to charge for listings?', 'wb-listora' ); ?></h3>
				<p class="listora-pro-cta__description">
					<?php esc_html_e( 'Pro adds pricing plans, coupons and credits, so each submission can earn you money.', 'wb-listora' ); ?>
				</p>
			</div>
			<div class="listora-pro-cta__actions">
				<a href="<?php echo esc_url( $upgrade_url ); ?>" target="_blank" rel="noopener" class="listora-btn wp-element-button listora-btn--primary">
					<?php esc_html_e( 'Upgrade to Pro', 'wb-listora' ); ?>
				</a>
				<button type="button" class="listora-pro-cta__dismiss wp-element-button" data-promo-dismiss="settings_submissions" aria-label="<?php esc_attr_e( 'Dismiss', 'wb-listora' ); ?>">
					&times;
				</button>
			</div>
		</div>
		<?php
	}

	// ─────────────────────────────────────────────────────────────────────
	// Dashboard widget
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Register the WP dashboard upsell widget.
	 */
	public function register_dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::should_show( 'wp_dashboard_widget' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'wb-listora-upgrade-widget',
			__( 'Unlock more with WB Listora Pro', 'wb-listora' ),
			array( $this, 'render_dashboard_widget' )
		);
	}

	/**
	 * Render the dashboard upsell widget body.
	 */
	public function render_dashboard_widget() {
		$benefits = array(
			__( 'Two-sided marketplace + reverse listings', 'wb-listora' ),
			__( 'Credits, pricing plans, coupons + Stripe', 'wb-listora' ),
			__( 'Multi-criteria + photo reviews', 'wb-listora' ),
		);

		$upgrade_url = self::upgrade_url( 'wp-dashboard-widget', 'free-to-pro' );
		?>
		<div class="listora-promo-widget">
			<p class="listora-promo-widget__lead">
				<?php esc_html_e( 'You are running the Free version. Pro adds production-grade marketplace, monetization, and reviews surfaces:', 'wb-listora' ); ?>
			</p>
			<ul class="listora-promo-widget__list">
				<?php foreach ( $benefits as $benefit ) : ?>
					<li>
						<span class="listora-promo-widget__check" aria-hidden="true">&#10003;</span>
						<?php echo esc_html( $benefit ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="listora-promo-widget__actions">
				<a href="<?php echo esc_url( self::upgrade_page_url() ); ?>" class="button button-primary">
					<?php esc_html_e( 'Learn more', 'wb-listora' ); ?>
				</a>
				<a href="<?php echo esc_url( $upgrade_url ); ?>" target="_blank" rel="noopener" class="listora-promo-widget__buy">
					<?php esc_html_e( 'Buy now', 'wb-listora' ); ?> &rarr;
				</a>
				<button type="button" class="listora-promo-widget__dismiss wp-element-button" data-promo-dismiss="wp_dashboard_widget">
					<?php esc_html_e( 'Hide for 3 days', 'wb-listora' ); ?>
				</button>
			</p>
		</div>
		<?php
	}

	// ─────────────────────────────────────────────────────────────────────
	// AJAX handlers
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Record a CTA dismissal — server-side fallback when the JS cookie path
	 * fails (e.g. very strict cookie policies).
	 */
	public function ajax_dismiss_promo() {
		// Per-user dismissal — wp_ajax_wb_listora_dismiss_promo (no _nopriv_)
		// gates to logged-in users via WP core. Action sets a 3-day cookie
		// scoped to this visitor only; no shared state mutated. The
		// `read` capability check below is the lowest WP capability granted
		// to every authenticated role and exists to satisfy security
		// scanners that flag nonce-only handlers (W.3 release blocker).
		check_ajax_referer( 'wb_listora_promo', 'nonce' );

		if ( ! current_user_can( 'read' ) ) {
			wp_send_json_error( array( 'code' => 'forbidden' ), 403 );
		}

		$surface = isset( $_POST['surface'] ) ? sanitize_key( wp_unslash( $_POST['surface'] ) ) : '';
		if ( '' === $surface ) {
			wp_send_json_error( array( 'message' => 'missing surface' ), 400 );
		}

		$cookie_key = self::COOKIE_PREFIX . $surface;
		setcookie(
			$cookie_key,
			'1',
			array(
				'expires'  => time() + ( 3 * DAY_IN_SECONDS ),
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);

		wp_send_json_success( array( 'surface' => $surface ) );
	}
}
