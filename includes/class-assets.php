<?php
/**
 * Asset management.
 *
 * @package WBListora
 */

namespace WBListora;

defined( 'ABSPATH' ) || exit;

/**
 * Handles script and style registration/enqueueing.
 */
class Assets {

	/**
	 * Load Leaflet, once, with the wheel rule every Listora map shares.
	 *
	 * The one place Leaflet is registered: the directory map, listing map, Add
	 * Listing picker and the wp-admin location field all call this, so they load
	 * the same files and get map-wheel.js (plain wheel scrolls the page,
	 * Ctrl/Cmd + wheel zooms).
	 *
	 * @since 2.1.4
	 *
	 * @param bool $cluster Also load the marker-cluster plugin.
	 * @return void
	 */
	public static function enqueue_leaflet( bool $cluster = false ): void {
		if ( ! wp_script_is( 'leaflet', 'registered' ) ) {
			wp_register_style( 'leaflet', WB_LISTORA_PLUGIN_URL . 'assets/vendor/leaflet.css', array(), '1.9.4' );
			wp_register_script( 'leaflet', WB_LISTORA_PLUGIN_URL . 'assets/vendor/leaflet.js', array(), '1.9.4', true );
			wp_register_script( 'listora-map-wheel', WB_LISTORA_PLUGIN_URL . 'assets/js/map-wheel.js', array( 'leaflet' ), WB_LISTORA_VERSION, true );
			wp_localize_script(
				'listora-map-wheel',
				'listoraMapWheel',
				array(
					'mac'   => __( 'Use ⌘ + scroll to zoom the map', 'wb-listora' ),
					'other' => __( 'Use Ctrl + scroll to zoom the map', 'wb-listora' ),
				)
			);
			wp_register_style( 'leaflet-markercluster', WB_LISTORA_PLUGIN_URL . 'assets/vendor/MarkerCluster.css', array( 'leaflet' ), '1.5.3' );
			wp_register_style( 'leaflet-markercluster-default', WB_LISTORA_PLUGIN_URL . 'assets/vendor/MarkerCluster.Default.css', array( 'leaflet-markercluster' ), '1.5.3' );
			wp_register_script( 'leaflet-markercluster', WB_LISTORA_PLUGIN_URL . 'assets/vendor/leaflet.markercluster.js', array( 'leaflet' ), '1.5.3', true );
		}

		wp_enqueue_style( 'leaflet' );
		wp_enqueue_script( 'leaflet' );
		wp_enqueue_script( 'listora-map-wheel' );
		if ( $cluster ) {
			wp_enqueue_style( 'leaflet-markercluster-default' );
			wp_enqueue_script( 'leaflet-markercluster' );
		}
	}

	/**
	 * Load the shared styles in the block editor's canvas.
	 *
	 * On the site each block asks for them while it renders. In the editor that render is a REST
	 * answer, so the request is lost and the preview has no colors, spacing or buttons.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function enqueue_editor_canvas() {
		if ( ! is_admin() ) {
			return;
		}
		$this->register_shared_styles();
		wp_enqueue_style( 'listora-base' );
		// WordPress queues block styles first; they must still print after the shared ones, as on the site.
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( ! str_starts_with( (string) $name, 'listora' ) ) {
				continue;
			}
			foreach ( $type->style_handles as $handle ) {
				if ( isset( wp_styles()->registered[ $handle ] ) && ! in_array( 'listora-base', wp_styles()->registered[ $handle ]->deps, true ) ) {
					wp_styles()->registered[ $handle ]->deps[] = 'listora-base';
				}
			}
		}
	}

	/**
	 * Register the shared styles: tokens, components, base and the theme bridge. Runs once per request.
	 *
	 * @return void
	 */
	private function register_shared_styles() {
		if ( wp_style_is( 'listora-base', 'registered' ) ) {
			return;
		}
		// v2 token layer — loads BEFORE listora-base so any selector
		// in shared.css or block CSS can reference the new --listora-{space,
		// text-size,fg,bg,border,radius,shadow}-* tokens.
		//
		// During the v2 refactor, this file lives alongside the legacy
		// :root block in shared.css. Phase 4 deletes the legacy block
		// from shared.css once all blocks have migrated to v2 token names.
		wp_register_style(
			'listora-variables',
			WB_LISTORA_PLUGIN_URL . 'assets/css/listora-variables.css',
			array(),
			WB_LISTORA_VERSION
		);
		$this->add_css_variable_overrides();

		// v2 primitive layer — canonical UI vocabulary (.listora-form-field,
		// .listora-btn, .listora-modal, .listora-tabs, .listora-tooltip,
		// .listora-table). Loads BETWEEN tokens and shared so the cascade
		// is tokens → primitives → shared → block-specific.
		//
		// Phase 1 ships 6 net-new primitives that don't collide with any
		// pre-existing classes. Phase 4 will move .listora-card, .listora-empty,
		// .listora-page, .listora-badge, .listora-stepper from shared.css
		// into this layer.
		wp_register_style(
			'listora-components',
			WB_LISTORA_PLUGIN_URL . 'assets/css/listora-components.css',
			array( 'listora-variables' ),
			WB_LISTORA_VERSION
		);

		// Shared CSS variables and base styles.
		// Depends on primitives (which depends on tokens) so the full v2
		// vocabulary is available to any selector that migrates inline.
		// Theme isolation: the one unlayered Listora stylesheet (see
		// assets/css/listora-isolation.css and Theme_Defenses). A dependency of
		// listora-base, so every surface that prints Listora styles gets it.
		// Registered empty in the block editor and when isolation is off: without the layers
		// its revert-layer reset would strip Listora's own styles too.
		wp_register_style(
			'listora-isolation',
			( ! is_admin() && \WBListora\Core\Theme_Defenses::isolation_enabled() ) ? WB_LISTORA_PLUGIN_URL . 'assets/css/listora-isolation.css' : false,
			array(),
			WB_LISTORA_VERSION
		);

		/**
		 * Whether Listora takes borders, corner radius, button size and page
		 * edges from the active theme.
		 *
		 * Return false to restore Listora's own look from before 2.1.3.
		 *
		 * @since 2.1.3
		 *
		 * @param bool $follow Default true.
		 */
		$follow_theme = (bool) apply_filters( 'wb_listora_follow_theme_style', true );
		wp_register_style(
			'listora-theme',
			$follow_theme ? WB_LISTORA_PLUGIN_URL . 'assets/css/listora-theme.css' : false,
			array( 'listora-components' ),
			WB_LISTORA_VERSION
		);

		wp_register_style(
			'listora-base',
			WB_LISTORA_PLUGIN_URL . 'assets/css/listora-base.css',
			array( 'listora-components', 'listora-theme', 'listora-isolation' ),
			WB_LISTORA_VERSION
		);

		// Per-listing-type color classes. The type color is admin-configurable
		// per type (finite set), so instead of an inline `style` attribute on
		// every type badge/card we generate one `.listora-type--{slug}` class
		// per type and attach it to the base stylesheet via wp_add_inline_style
		// (the sanctioned dynamic-CSS path — no inline style attributes).
		$type_color_css = $this->build_type_color_css();
		if ( '' !== $type_color_css ) {
			// Inside the listora layer like the stylesheet it belongs to, or
			// the isolation rule would revert it.
			wp_add_inline_style( 'listora-base', '@layer listora{' . $type_color_css . '}' );
		}

		// Theme integration bridge — when the active theme ships its own
		// design tokens, this re-binds Listora's semantic tokens
		// (--listora-primary, --listora-bg-*, --listora-fg-*, --listora-border-*,
		// --listora-button-*) to the theme's tokens. The directory then
		// inherits the customer's theme palette (light + dark, customizer
		// overrides) instead of Listora's defaults.
		//
		// Each supported theme has a bridge at assets/css/themes/{slug}.css.
		// To add a new theme: drop a file there and add the slug to the
		// $bridges map below. Geometry tokens (spacing, radius, shadow)
		// intentionally stay on Listora's values so the directory keeps
		// its own visual rhythm.
		$active_theme = get_template();
		$child_theme  = get_stylesheet();
		$bridges      = array(
			// slug => mapped-from-slug ('' means use $active_theme as the file slug)
			'buddyx'      => 'buddyx',     // BuddyX free bridge.
			'buddyx-pro'  => 'buddyx-pro', // Dedicated BuddyX Pro 5.1.0 bridge.
			'reign-theme' => 'reign',      // Reign bridge (light + dark-scheme).
			'reign'       => 'reign',      // Reign, installed under its short folder name.
		);

		/**
		 * Filters the theme-bridge slug map.
		 *
		 * Lets sites point a custom child theme at an existing bridge
		 * file, or register an entirely new bridge for a forked theme.
		 *
		 * @param array<string, string> $bridges Map of theme slug → bridge CSS file slug.
		 */
		$bridges = (array) apply_filters( 'wb_listora_theme_bridges', $bridges );

		$bridge_slug = $bridges[ $child_theme ] ?? ( $bridges[ $active_theme ] ?? '' );
		if ( '' !== $bridge_slug ) {
			$bridge_path = WB_LISTORA_PLUGIN_DIR . 'assets/css/themes/' . $bridge_slug . '.css';
			if ( file_exists( $bridge_path ) ) {
				// Bridge loads AFTER tokens so the token overrides win the
				// cascade. Enqueued eagerly because every Listora surface
				// (admin + frontend) reads these tokens.
				wp_register_style(
					'listora-theme-bridge',
					WB_LISTORA_PLUGIN_URL . 'assets/css/themes/' . $bridge_slug . '.css',
					array( 'listora-variables' ),
					WB_LISTORA_VERSION
				);
				wp_enqueue_style( 'listora-theme-bridge' );
			}
		}
	}

	/**
	 * Enqueue frontend assets.
	 * Block-specific assets are loaded via block.json — this handles shared assets only.
	 */
	public function enqueue_frontend() {
		$this->register_shared_styles();

		// Confirm modal — registered, enqueued by blocks that need it (listing-detail, user-dashboard).
		// Depends on listora-variables (and the theme bridge, when active) so
		// --listora-primary/--listora-danger are declared before this stylesheet
		// reads them; otherwise the buttons may fall back to hardcoded colors.
		$confirm_deps = array( 'listora-variables' );
		if ( wp_style_is( 'listora-theme-bridge', 'registered' ) ) {
			$confirm_deps[] = 'listora-theme-bridge';
		}
		wp_register_style(
			'listora-confirm',
			WB_LISTORA_PLUGIN_URL . 'assets/css/shared/confirm.css',
			$confirm_deps,
			WB_LISTORA_VERSION
		);
		wp_register_script(
			'listora-confirm',
			WB_LISTORA_PLUGIN_URL . 'assets/js/shared/confirm.js',
			array(),
			WB_LISTORA_VERSION,
			true
		);

		// Submit-lock delegation — replaces inline onclick disable-on-submit patterns.
		// Registered (not enqueued): no public-frontend block currently emits the
		// `data-listora-submit-lock` attribute, so loading it on every page was
		// 1-2 KB of dead weight on every request. Frontend blocks/templates that
		// add the attribute later should declare `listora-submit-lock` as a
		// dependency (e.g. via `wp_enqueue_block_view_script` or block.json
		// `viewScript`) and the handle will load only on those pages. Admin still
		// enqueues directly in class-admin.php where it IS used.
		wp_register_script(
			'listora-submit-lock',
			WB_LISTORA_PLUGIN_URL . 'assets/js/shared/submit-lock.js',
			array(),
			WB_LISTORA_VERSION,
			true
		);

		// Image-fallback delegated handler for `data-listora-fallback-src`, in place
		// of inline onerror= strings, which break Interactivity API hydration.
		// Enqueued on every frontend page because listing cards appear in many
		// blocks, shortcodes and templates.
		wp_enqueue_script(
			'listora-image-fallback',
			WB_LISTORA_PLUGIN_URL . 'assets/js/listora-image-fallback.js',
			array(),
			WB_LISTORA_VERSION,
			true
		);

		// Pro upgrade CTA — loaded as a dependency of shared.css so any block that
		// renders the user dashboard / submission pages gets it automatically.
		wp_register_style(
			'listora-pro-cta',
			WB_LISTORA_PLUGIN_URL . 'assets/css/shared/pro-cta.css',
			array( 'listora-base' ),
			WB_LISTORA_VERSION
		);

		// Provide initial state for the Interactivity API store.
		$this->provide_interactivity_state();

		// Ensure wp-api-fetch global is available for script modules.
		wp_enqueue_script( 'wp-api-fetch' );

		// i18n strings for JS — delivered via a lightweight classic script shim
		// because wp_localize_script does not work with script module handles.
		wp_register_script( 'listora-i18n', false, array( wb_listora_enqueue_plural_script() ), WB_LISTORA_VERSION, true );
		wp_enqueue_script( 'listora-i18n' );
		wp_localize_script(
			'listora-i18n',
			'listoraI18n',
			array(
				'noResults'                  => __( 'No listings found', 'wb-listora' ),
				// Submission wizard chips, media reorder and preview sections.
				/* translators: %s: tag name */
				'removeTag'                  => __( 'Remove tag %s', 'wb-listora' ),
				'movePhotoEarlier'           => __( 'Move photo earlier', 'wb-listora' ),
				'movePhotoLater'             => __( 'Move photo later', 'wb-listora' ),
				'edit'                       => __( 'Edit', 'wb-listora' ),
				/* translators: %s: preview section name */
				'editSection'                => __( 'Edit %s', 'wb-listora' ),
				'untitled'                   => __( 'Untitled', 'wb-listora' ),
				'previewBasic'               => __( 'Basic information', 'wb-listora' ),
				'previewMedia'               => __( 'Photos & Media', 'wb-listora' ),
				'previewPlan'                => __( 'Plan', 'wb-listora' ),
				'previewCost'                => __( 'Cost', 'wb-listora' ),
				'previewCoupon'              => __( 'Coupon', 'wb-listora' ),
				'details'                    => __( 'Details', 'wb-listora' ),
				'yes'                        => __( 'Yes', 'wb-listora' ),
				'selectOptionError'          => __( 'Please choose an option to continue.', 'wb-listora' ),
				// Counted strings: forms per plural index, picked by tn().
				/* translators: %s: number of results */
				'resultCount'                => wb_listora_js_plural( _n_noop( '%s result', '%s results', 'wb-listora' ) ),
				/* translators: 1: first result number, 2: last result number, 3: total results */
				'gridShowing'                => wb_listora_js_plural( _n_noop( 'Showing %1$s&ndash;%2$s of %3$s listing', 'Showing %1$s&ndash;%2$s of %3$s listings', 'wb-listora' ) ),
				'duplicateNoDetails'         => __( 'This title looks like a listing that already exists. Change the title and try again.', 'wb-listora' ),
				'duplicateConfirm'           => __( 'Please confirm this is not a duplicate.', 'wb-listora' ),
				'duplicateExplain'           => __( 'Please explain how your business is different (at least 20 characters).', 'wb-listora' ),
				'duplicateIntro'             => __( 'These existing listings look similar to what you entered. Please review them before submitting.', 'wb-listora' ),
				'creditNoun'                 => wb_listora_js_plural( _n_noop( 'credit', 'credits', 'wb-listora' ) ),
				/* translators: %s: number of similar listings not shown */
				'similarMore'                => wb_listora_js_plural( _n_noop( '+ %s more similar listing not shown.', '+ %s more similar listings not shown.', 'wb-listora' ) ),
				'searchError'                => __( 'Search failed. Please try again.', 'wb-listora' ),
				'geoNotSupported'            => __( 'Geolocation is not supported by your browser.', 'wb-listora' ),
				// Address search on the location picker.
				'findAddress'                => __( 'Find', 'wb-listora' ),
				'searchingAddress'           => __( 'Searching…', 'wb-listora' ),
				'noAddressMatches'           => __( 'No matching addresses. Try a different spelling, or drop the pin on the map.', 'wb-listora' ),
				'geoDenied'                  => __( 'Location access denied. Use the location search instead.', 'wb-listora' ),
				'saveFavorite'               => __( 'Save to favorites', 'wb-listora' ),
				'removeFavorite'             => __( 'Remove from favorites', 'wb-listora' ),
				'favoriteFailed'             => __( 'Could not update your favorites. Please try again.', 'wb-listora' ),
				'share'                      => __( 'Share', 'wb-listora' ),
				'claim'                      => __( 'Claim this listing', 'wb-listora' ),
				'featureSuccess'             => __( 'Listing featured.', 'wb-listora' ),
				'featureFailed'              => __( 'Unable to feature this listing.', 'wb-listora' ),
				'leadSent'                   => __( 'Message sent successfully.', 'wb-listora' ),
				'leadFailed'                 => __( 'Failed to send message. Please try again.', 'wb-listora' ),
				'leadRequired'               => __( 'Please fill in all required fields.', 'wb-listora' ),
				'leadSending'                => __( 'Sending…', 'wb-listora' ),
				'leadSend'                   => __( 'Send Message', 'wb-listora' ),
				'loginRequired'              => __( 'Please log in to continue.', 'wb-listora' ),
				'openNow'                    => __( 'Open Now', 'wb-listora' ),
				'closed'                     => __( 'Closed', 'wb-listora' ),
				// Hours-builder live state chip + step-5 preview table both
				// read this (view.js initBusinessHoursToggles +
				// appendBusinessHoursPreview).
				'open24h'                    => __( 'Open 24 Hours', 'wb-listora' ),
				'featured'                   => __( 'Featured', 'wb-listora' ),
				'viewDetails'                => __( 'View Details', 'wb-listora' ),
				'close'                      => __( 'Close', 'wb-listora' ),
				'verified'                   => __( 'Verified', 'wb-listora' ),
				'nearMe'                     => __( 'Near Me', 'wb-listora' ),
				'clearAll'                   => __( 'Clear all', 'wb-listora' ),
				'showResults'                => __( 'Show results', 'wb-listora' ),
				'moreFilters'                => __( 'More Filters', 'wb-listora' ),
				'prev'                       => __( 'Previous', 'wb-listora' ),
				'next'                       => __( 'Next', 'wb-listora' ),
				'requiredFieldError'         => __( 'This field is required.', 'wb-listora' ),
				// Per-field validation prompts for custom-required submission
				// fields (data-listora-required contexts). Generic "required"
				// copy loses casual submitters exactly where they bail — the
				// Media step — so name the action, not the rule.
				'requiredFieldMessages'      => apply_filters(
					'wb_listora_required_field_messages',
					array(
						'featured_image' => __( 'Add a featured photo to continue.', 'wb-listora' ),
						'gallery'        => __( 'Add at least one photo to continue.', 'wb-listora' ),
						'agree_terms'    => __( 'Please accept the Terms of Service to continue.', 'wb-listora' ),
					)
				),
				// Dashboard services panel. The CRUD handlers were wired to the
				// Services_Controller in 1.6.0 and their user-facing strings
				// went in as `t()` fallbacks only \u2014 a fallback is a literal in
				// the bundle, invisible to `wp i18n make-pot`, so the catalogue
				// reported complete while these five stayed English forever.
				'serviceSaveFailed'          => __( 'Could not save the service. Please try again.', 'wb-listora' ),
				'serviceLoadFailed'          => __( 'Could not load that service.', 'wb-listora' ),
				'serviceDeleteFailed'        => __( 'Could not delete the service.', 'wb-listora' ),
				'confirmDeleteService'       => __( 'Delete this service? This cannot be undone.', 'wb-listora' ),
				'confirmUnavailable'         => __( 'Could not open the confirmation dialog. Please reload the page and try again.', 'wb-listora' ),
				'submitting'                 => __( 'Submitting…', 'wb-listora' ),
				'submitClaim'                => __( 'Submit Claim', 'wb-listora' ),
				'claimSubmitted'             => __( 'Claim submitted - we\'ll email you when it\'s reviewed.', 'wb-listora' ),
				'claimFailed'                => __( 'Failed to submit claim. Please try again.', 'wb-listora' ),
				'viewMyClaims'               => __( 'View my claims', 'wb-listora' ),
				'submitReport'               => __( 'Submit Report', 'wb-listora' ),
				'reportFailed'               => __( 'Failed to submit report. Please try again.', 'wb-listora' ),
				'dashboardUrl'               => function_exists( 'wb_listora_get_dashboard_url' ) ? wb_listora_get_dashboard_url() : '',
				'linkCopied'                 => __( 'Link copied!', 'wb-listora' ),
				'reportSubmitted'            => __( 'Report submitted. Thank you.', 'wb-listora' ),
				'reported'                   => __( 'Reported', 'wb-listora' ),
				'youReported'                => __( 'You reported this review', 'wb-listora' ),
				'alreadyReported'            => __( 'You already reported this review.', 'wb-listora' ),
				// Blocking is symmetric and hides content in both directions, so
				// the confirmation says what actually happened rather than a
				// bare "Done".
				'block'                      => __( 'Block', 'wb-listora' ),
				'memberBlocked'              => __( 'Member blocked. You will no longer see their reviews or messages.', 'wb-listora' ),
				'memberBlockFailed'          => __( 'Could not block this member. Please try again.', 'wb-listora' ),
				'memberUnblocked'            => __( 'Member unblocked. Their reviews will be visible again.', 'wb-listora' ),
				'memberUnblockFailed'        => __( 'Could not unblock this member. Please try again.', 'wb-listora' ),
				/*
				 * Strings written into the DOM by view scripts.
				 *
				 * These were literals inside the JS bundles, which `wp i18n
				 * make-pot` cannot see — so they never reached a .po file and no
				 * translation pass could fix them. A German site showed "Save
				 * Draft" and "Submitting..." in English while the catalogue
				 * reported 100% complete.
				 *
				 * The ones carrying placeholders must not be built by
				 * concatenation, which is untranslatable: languages order their
				 * clauses differently, so the translator needs the whole
				 * sentence with numbered placeholders in it.
				 */
				'jsSubmitting'               => __( 'Submitting...', 'wb-listora' ),
				'jsSubmitReview'             => __( 'Submit Review', 'wb-listora' ),
				'jsReviewSubmitted'          => __( 'Review submitted!', 'wb-listora' ),
				'jsReviewPending'            => __( 'Awaiting approval', 'wb-listora' ),
				'jsReplyPlaceholder'         => __( 'Write your reply...', 'wb-listora' ),
				'jsReply'                    => __( 'Reply', 'wb-listora' ),
				'jsSending'                  => __( 'Sending...', 'wb-listora' ),
				'jsCancel'                   => __( 'Cancel', 'wb-listora' ),
				'jsSent'                     => __( 'Sent', 'wb-listora' ),
				'jsRenewing'                 => __( 'Renewing...', 'wb-listora' ),
				'jsPublished'                => __( 'Published', 'wb-listora' ),
				'jsRedirecting'              => __( 'Redirecting...', 'wb-listora' ),
				'jsSaving'                   => __( 'Saving...', 'wb-listora' ),
				'jsSaveDraft'                => __( 'Save Draft', 'wb-listora' ),
				'jsSubcategory'              => __( 'Subcategory', 'wb-listora' ),
				/* translators: %s: parent category name, e.g. Restaurants. */
				'jsCategoryAllOf'            => __( 'All of %s', 'wb-listora' ),
				'jsDraftNotSaved'            => __( 'Your draft could not be saved. Please try again.', 'wb-listora' ),
				'jsDraftSaved'               => __( 'Draft saved', 'wb-listora' ),
				'jsResumeDraftMessage'       => __( 'You have an unfinished listing draft. Resume it, or start a new one?', 'wb-listora' ),
				'jsResumeDraft'              => __( 'Resume draft', 'wb-listora' ),
				'jsStartNewInstead'          => __( 'Start new instead', 'wb-listora' ),
				'jsDraftSaveFailedBeforeBuy' => __( 'We could not save your listing just now. Click Buy Credits again to continue anyway - your details on this page will be lost.', 'wb-listora' ),
				'jsView'                     => __( 'View', 'wb-listora' ),
				'jsDuplicateTitle'           => __( 'We found similar listings - is yours different?', 'wb-listora' ),
				'jsDuplicateCancel'          => __( 'Cancel - change my listing', 'wb-listora' ),
				'jsDuplicateNotice'          => __( 'If your listing is different from all listings above, you can submit it. We\'ll keep both.', 'wb-listora' ),
				'jsDuplicateLabel'           => __( 'Duplicate listing review', 'wb-listora' ),
				'jsUntitledListing'          => __( 'Untitled listing', 'wb-listora' ),
				'jsLeadReplySent'            => __( 'Reply sent.', 'wb-listora' ),
				'jsLeadReplyFailed'          => __( 'The reply could not be sent. Try again, or reply from your own email.', 'wb-listora' ),
				'jsSubmitAnyway'             => __( 'Submit anyway', 'wb-listora' ),
				'jsExplainDifferent'         => __( 'Briefly explain how it\'s different', 'wb-listora' ),
				'jsVerifyTitle'              => __( 'Almost there - verify your email', 'wb-listora' ),
				'jsVerifyNote'               => __( 'Didn\'t get the email? Check your spam folder or click below to resend.', 'wb-listora' ),
				'jsResendEmail'              => __( 'Resend email', 'wb-listora' ),
				'jsWrongEmail'               => __( 'Wrong email? Edit submission', 'wb-listora' ),
				'jsResendSent'               => __( 'A fresh verification email is on its way.', 'wb-listora' ),
				'jsResendFailed'             => __( 'Could not send the email. Please try again later.', 'wb-listora' ),
				/* translators: %s: email address the verification link was sent to. */
				'jsVerifySentTo'             => __( 'We sent a verification link to %s. Click the link in the email to publish your listing.', 'wb-listora' ),
				/* translators: 1: credits required, 2: credits the member currently holds. */
				'jsNeedCredits'              => wb_listora_js_plural( _n_noop( 'You need %1$s credit to renew (you have %2$s).', 'You need %1$s credits to renew (you have %2$s).', 'wb-listora' ) ),
				'jsBuyCredits'               => __( 'Buy credits', 'wb-listora' ),
				'jsRenewDefaultPlan'         => __( 'Standard', 'wb-listora' ),
				'jsRenewFree'                => __( 'Free', 'wb-listora' ),
				/* translators: %s: number of credits */
				'jsRenewCredits'             => wb_listora_js_plural( _n_noop( '%s credit', '%s credits', 'wb-listora' ) ),
				/* translators: %s: number of days */
				'jsRenewDays'                => wb_listora_js_plural( _n_noop( '%s day', '%s days', 'wb-listora' ) ),
				'jsRenewLoadFailed'          => __( 'Could not load renewal pricing.', 'wb-listora' ),
				'jsRenewFailed'              => __( 'Renewal failed. Try again.', 'wb-listora' ),
				'jsRenewNoExpiry'            => __( 'No expiry', 'wb-listora' ),
				/* translators: %s: expiry date */
				'jsRenewedUntil'             => __( 'Renewed until %s', 'wb-listora' ),
				/* translators: %d: seconds the member must wait before requesting another email. */
				'jsResendWait'               => wb_listora_js_plural( _n_noop( 'Please wait %d second before requesting another email.', 'Please wait %d seconds before requesting another email.', 'wb-listora' ) ),
				// LISTING report reasons only. Reviews have their own enum in
				// wb_listora_get_review_report_reasons() (a review cannot be "permanently
				// closed" or a "duplicate listing"), which the review modal reads directly.
				'reportReasons'              => \WBListora\Admin\Report_Metabox::reasons(),
				// Owner: Deactivate listing modal (T1 — store.js deactivateListing).
				'confirmDeactivate'          => __( 'Deactivate this listing? It will be hidden from the public directory until you reactivate it.', 'wb-listora' ),
				'confirmDeactivateTitle'     => __( 'Deactivate listing?', 'wb-listora' ),
				'deactivate'                 => __( 'Deactivate', 'wb-listora' ),
				'confirmDelete'              => __( 'Delete this listing? It is removed from the directory and moved to the trash. A site admin can restore it.', 'wb-listora' ),
				'confirmDeleteTitle'         => __( 'Delete listing?', 'wb-listora' ),
				'delete'                     => __( 'Delete', 'wb-listora' ),
				'deleteSuccess'              => __( 'Listing deleted.', 'wb-listora' ),
				'deleteFailed'               => __( 'Unable to delete listing.', 'wb-listora' ),
				'deactivateSuccess'          => __( 'Listing deactivated.', 'wb-listora' ),
				'deactivateAlready'          => __( 'That listing is already deactivated.', 'wb-listora' ),
				'deactivateFailed'           => __( 'Unable to deactivate listing.', 'wb-listora' ),
				// Owner: Reactivate listing modal (Card 8 — store.js reactivateListing).
				'confirmReactivate'          => __( 'Reactivate this listing? It will reappear in the public directory.', 'wb-listora' ),
				'confirmReactivateTitle'     => __( 'Reactivate listing?', 'wb-listora' ),
				'reactivate'                 => __( 'Reactivate', 'wb-listora' ),
				'reactivateSuccess'          => __( 'Listing reactivated.', 'wb-listora' ),
				'reactivateAlready'          => __( 'That listing is already active.', 'wb-listora' ),
				'reactivateFailed'           => __( 'Unable to reactivate listing.', 'wb-listora' ),
				// The submission uploader follows the server's own limit and nothing
				// tighter: phone photos are routinely 5-12 MB and WordPress scales them
				// down itself. Checked before upload so a refused file never becomes an
				// orphan.
				'maxUploadBytes'             => (int) wp_max_upload_size(),
				'maxUploadLabel'             => ( size_format( wp_max_upload_size() ) ?: '' ),
				/* translators: 1: file name, 2: the server's upload limit, e.g. "64 MB" */
				'fileTooLarge'               => __( '%1$s is larger than the %2$s this site accepts.', 'wb-listora' ),
				/* translators: 1: current photo number, 2: photos being uploaded */
				'uploadingProgress'          => __( 'Uploading photo %1$d of %2$d…', 'wb-listora' ),
				// Submission gallery cap, enforced client-side too so picking more than
				// N images from the media library cannot bypass it.
				'maxGalleryImages'           => max( 1, (int) wb_listora_get_setting( 'max_gallery_images', 20 ) ),
				// Same rule the server applies: wb_listora_subcategory_error().
				'requireSubcategory'         => (bool) wb_listora_get_setting( 'require_subcategory', false ),
				'jsSelectSubcategory'        => __( 'Select a subcategory', 'wb-listora' ),
				/* translators: %d: maximum number of gallery images */
				'galleryLimitReached'        => wb_listora_js_plural( _n_noop( 'You can upload a maximum of %d gallery image.', 'You can upload a maximum of %d gallery images.', 'wb-listora' ) ),
				/* translators: 1: images that can still be added, 2: images selected */
				'galleryLimitWouldExceed'    => wb_listora_js_plural( _n_noop( 'You can add %1$d more image. You selected %2$d.', 'You can add %1$d more images. You selected %2$d.', 'wb-listora' ) ),
				'removeGalleryImage'         => __( 'Remove gallery image', 'wb-listora' ),
				'uploadPrompt'               => __( 'Click to upload or drag & drop', 'wb-listora' ),
				/* translators: %s: the server's upload limit, e.g. "64 MB" */
				'uploadHint'                 => sprintf( __( 'Up to %s, JPG/PNG/WebP', 'wb-listora' ), ( size_format( wp_max_upload_size() ) ?: '' ) ),
				// Helpful-vote outcome messages. Distinguishing these from a
				// generic "error" lets the UI show honest status (already
				// voted, own review, login required) instead of the same
				// scary `is-error` state for every non-success path.
				'alreadyVoted'               => __( 'You have already marked this review as helpful.', 'wb-listora' ),
				'ownReview'                  => __( 'You can\'t mark your own review as helpful.', 'wb-listora' ),
				// Messages the front-end scripts show when a request fails or input is refused.
				'selectTypeError'            => __( 'Please select a listing type to continue.', 'wb-listora' ),
				'uploadFailed'               => __( 'Upload failed. Please try again.', 'wb-listora' ),
				'uploadNotAnImage'           => __( 'That file is not an image. Use a JPG, PNG or WebP.', 'wb-listora' ),
				'featuredPreviewAlt'         => __( 'Featured image preview', 'wb-listora' ),
				'servicePhotoUploadFailed'   => __( 'Could not upload the photo.', 'wb-listora' ),
				'businessHours'              => __( 'Business Hours', 'wb-listora' ),
				'searchTimeoutError'         => __( 'Search took too long. Please try again.', 'wb-listora' ),
				'profileSaved'               => __( 'Profile saved.', 'wb-listora' ),
				'profileFailed'              => __( 'Unable to save profile.', 'wb-listora' ),
				'replyEmpty'                 => __( 'Please write a reply.', 'wb-listora' ),
				'replyFailed'                => __( 'Reply could not be saved. Please try again.', 'wb-listora' ),
				'cancel'                     => __( 'Cancel', 'wb-listora' ),
			)
		);

		// Toast utility — lightweight, no dependencies. Same API as assets/js/shared/toast.js (admin).
		wp_add_inline_script(
			'listora-i18n',
			'if(!window.listoraToast){(function(){var c;function i(){if(c)return;c=document.createElement("div");c.className="listora-block listora-toast-container";document.body.appendChild(c)}window.listoraToast=function(m,o){i();var t="info",d=4000;if(typeof o==="string")t=o;else if(o&&typeof o==="object"){t=o.type||"info";d=o.duration||4000}var e=document.createElement("div");e.className="listora-toast listora-toast--"+t;e.setAttribute("role","status");e.setAttribute("aria-live","polite");e.textContent=m;c.appendChild(e);setTimeout(function(){e.classList.add("is-visible")},10);setTimeout(function(){e.classList.remove("is-visible");setTimeout(function(){if(e.parentNode)e.parentNode.removeChild(e)},300)},d)}})()}'
		);
	}

	/**
	 * Print site-chosen values for Listora's CSS variables (filter
	 * wb_listora_css_variables), so any theme or builder maps its own tokens
	 * without a hard-coded list. Unlayered on :root, after the defaults.
	 *
	 * @since 1.9.1
	 * @return void
	 */
	private function add_css_variable_overrides(): void {
		/**
		 * Filter: values for Listora CSS variables, keyed by variable name.
		 *
		 * @since 1.9.1
		 *
		 * @param array<string, string> $vars e.g. [ '--listora-primary' => '#7b2cbf' ].
		 */
		$vars = (array) apply_filters( 'wb_listora_css_variables', array() );
		$css  = '';
		foreach ( $vars as $name => $value ) {
			$name  = (string) $name;
			$value = trim( (string) $value );
			// Only Listora variables, and values that cannot close the rule or the style tag.
			if ( 0 !== strpos( $name, '--listora-' ) || ! preg_match( '/^--listora-[a-z0-9-]+$/', $name ) || '' === $value || preg_match( '/[;{}<>]/', $value ) ) {
				continue;
			}
			$css .= $name . ':' . $value . ';';
		}
		if ( '' !== $css ) {
			wp_add_inline_style( 'listora-variables', ':root{' . $css . '}' );
		}
	}

	/**
	 * Build per-listing-type color CSS — one `.listora-type--{slug}` class per
	 * registered type, each setting the `--listora-type-color` custom property.
	 *
	 * Lets type badges/cards reference a class instead of an inline `style`
	 * attribute. Colors are admin-configurable (term meta) so this is generated
	 * dynamically; sanitize_hex_color() guards against CSS injection.
	 *
	 * @return string CSS rules, or empty string when no types/colors resolve.
	 */
	private function build_type_color_css() {
		if ( ! class_exists( '\WBListora\Core\Listing_Type_Registry' ) ) {
			return '';
		}

		$types = \WBListora\Core\Listing_Type_Registry::instance()->get_all();
		if ( empty( $types ) ) {
			return '';
		}

		$css = '';
		foreach ( $types as $type ) {
			$slug  = sanitize_html_class( $type->get_slug() );
			$color = sanitize_hex_color( $type->get_color() );
			if ( '' === $slug || ! $color ) {
				continue;
			}
			$css .= sprintf( '.listora-type--%s{--listora-type-color:%s}', $slug, $color );
		}

		return $css;
	}

	/**
	 * Provide server-side state to the Interactivity API store.
	 */
	private function provide_interactivity_state() {
		$user_id   = get_current_user_id();
		$favorites = array();

		// Load user favorites.
		if ( $user_id > 0 ) {
			global $wpdb;
			$prefix    = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
			$favorites = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT listing_id FROM {$prefix}favorites WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is the site table prefix plus a plugin constant.
					$user_id
				)
			);
			$favorites = array_map( 'intval', $favorites );
		}

		$near_me = wb_listora_search_geo_from_url();

		wp_interactivity_state(
			'listora/directory',
			array(
				'isLoggedIn'   => is_user_logged_in(),
				'loginUrl'     => 0 === $user_id ? wb_listora_login_url() : '',
				'userId'       => $user_id,
				'favorites'    => $favorites,
				'perPage'      => (int) wb_listora_get_setting( 'per_page', 20 ),
				'radiusUnit'   => wb_listora_get_setting( 'distance_unit', 'km' ),
				'searchRadius' => $near_me['radius'] ?? (int) wb_listora_get_setting( 'near_me_radius' ),
				'userLat'      => $near_me['lat'] ?? null,
				'userLng'      => $near_me['lng'] ?? null,
				'featuredOnly' => '1' === wb_listora_url_arg( 'featured' ),
			)
		);
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook_suffix The current admin page hook suffix.
	 */
	public function enqueue_admin( $hook_suffix ) {
		// Only load on Listora admin pages.
		if ( ! $this->is_listora_admin_page( $hook_suffix ) ) {
			return;
		}

		// Register the v2 token + primitive layer on admin too (enqueue_frontend()
		// only runs on wp_enqueue_scripts), so `listora-admin` can depend on it;
		// otherwise every CSS variable in admin.css / settings.css is empty.
		//
		// `listora-theme-bridge` is deliberately frontend-only: wp-admin always uses
		// Listora's own token palette regardless of the active theme, as core admin
		// never inherits the frontend theme.
		if ( ! wp_style_is( 'listora-variables', 'registered' ) ) {
			wp_register_style(
				'listora-variables',
				WB_LISTORA_PLUGIN_URL . 'assets/css/listora-variables.css',
				array(),
				WB_LISTORA_VERSION
			);
		}
		if ( ! wp_style_is( 'listora-components', 'registered' ) ) {
			wp_register_style(
				'listora-components',
				WB_LISTORA_PLUGIN_URL . 'assets/css/listora-components.css',
				array( 'listora-variables' ),
				WB_LISTORA_VERSION
			);
		}

		wp_enqueue_style(
			'listora-admin',
			WB_LISTORA_PLUGIN_URL . 'assets/css/admin.css',
			array( 'listora-components' ),
			WB_LISTORA_VERSION
		);

		// The primitives are sized for members (16px text, 40px tap targets) and
		// their chained selectors out-rank admin.css. In wp-admin they sit in a
		// cascade layer: admin.css, unlayered, wins every property it sets, and
		// primitives it does not restyle still apply.
		add_filter(
			'style_loader_tag',
			static function ( $tag, $handle, $href, $media ) {
				if ( 'listora-components' !== $handle ) {
					return $tag;
				}
				$url = str_replace( array( '\\', '"', '<' ), array( '\\\\', '\\"', '' ), html_entity_decode( (string) $href, ENT_QUOTES ) ); // decode-ok: a registered stylesheet URL, not member data; quotes and < are stripped before it is printed.
				return sprintf(
					// gate-ok: a linked stylesheet can only join a cascade layer through @import; this wraps an enqueued file, it adds no CSS.
					'<style id="listora-components-css" media="%1$s">@import url("%2$s") layer(listora-primitives);</style>' . "\n",
					esc_attr( $media ? $media : 'all' ),
					$url
				);
			},
			10,
			4
		);

		// jQuery UI Sortable for field ordering in listing type editor.
		if ( $this->is_type_editor_page( $hook_suffix ) ) {
			wp_enqueue_script( 'jquery-ui-sortable' );
		}

		// Built admin entry. The src/ directory is stripped from dist builds,
		// so enqueue the compiled file under build/ to avoid a 404. Use the
		// generated asset manifest for dependencies + version when present.
		$admin_asset_file = WB_LISTORA_PLUGIN_DIR . 'build/admin/admin.asset.php';
		$admin_asset      = file_exists( $admin_asset_file ) ? require $admin_asset_file : array(
			'dependencies' => array(),
			'version'      => WB_LISTORA_VERSION,
		);

		wp_enqueue_script(
			'listora-admin-js',
			WB_LISTORA_PLUGIN_URL . 'build/admin/admin.js',
			array_merge( array( 'jquery' ), $admin_asset['dependencies'] ),
			$admin_asset['version'],
			true
		);

		wp_localize_script(
			'listora-admin-js',
			'listoraAdmin',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'restUrl'   => rest_url( WB_LISTORA_REST_NAMESPACE ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'pluginUrl' => WB_LISTORA_PLUGIN_URL,
			)
		);

		// Dashboard page: stat cards, quick actions, activity feed.
		if ( $this->is_dashboard_page( $hook_suffix ) ) {
			wp_enqueue_style(
				'listora-dashboard',
				WB_LISTORA_PLUGIN_URL . 'assets/css/admin/dashboard.css',
				array( 'listora-admin' ),
				WB_LISTORA_VERSION
			);
		}

		// Settings page: sidebar layout + hash nav + Lucide icons.
		if ( $this->is_settings_page( $hook_suffix ) ) {
			wp_enqueue_style(
				'listora-settings',
				WB_LISTORA_PLUGIN_URL . 'assets/css/admin/settings.css',
				array( 'listora-admin' ),
				WB_LISTORA_VERSION
			);

			wp_enqueue_script(
				'lucide',
				WB_LISTORA_PLUGIN_URL . 'assets/js/vendor/lucide.min.js',
				array(),
				'0.460.0',
				true
			);

			wp_enqueue_script(
				'listora-settings-nav',
				WB_LISTORA_PLUGIN_URL . 'assets/js/admin/settings-nav.js',
				array( 'lucide' ),
				WB_LISTORA_VERSION,
				true
			);

			// Needed for Reset to Defaults, Import, and Export REST calls.
			wp_enqueue_script( 'wp-api-fetch' );

			// Settings page behaviors live in this file, not in inline <script> blocks
			// (no inline JS rule).
			wp_enqueue_script(
				'listora-settings-page',
				WB_LISTORA_PLUGIN_URL . 'assets/js/admin/settings-page.js',
				array( 'wp-api-fetch', 'listora-settings-nav' ),
				WB_LISTORA_VERSION,
				true
			);

			wp_localize_script(
				'listora-settings-page',
				'wbListoraSettings',
				array(
					'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
					'restNonce'      => wp_create_nonce( 'wp_rest' ),
					'migrationNonce' => wp_create_nonce( 'listora_migration' ),
					'exportCsvUrl'   => rest_url( 'listora/v1/export/csv' ),
					'i18n'           => array(
						'generatingExport'     => __( 'Generating export...', 'wb-listora' ),
						'downloadStarted'      => __( 'Download started.', 'wb-listora' ),
						'selectListingType'    => __( 'Please select a listing type.', 'wb-listora' ),
						'selectCsvFile'        => __( 'Please select a CSV file.', 'wb-listora' ),
						'importing'            => __( 'Importing...', 'wb-listora' ),
						'imported'             => __( 'Imported:', 'wb-listora' ),
						'skipped'              => __( 'Skipped:', 'wb-listora' ),
						'errors'               => __( 'Errors:', 'wb-listora' ),
						'dryRun'               => __( 'dry run', 'wb-listora' ),
						'importCsv'            => __( 'Import CSV', 'wb-listora' ),
						'importFailed'         => __( 'Import failed.', 'wb-listora' ),
						'mapColumns'           => __( 'Map columns', 'wb-listora' ),
						'mapColumnsHint'       => __( 'Match each CSV column to a listing field. Unmatched columns are skipped.', 'wb-listora' ),
						'apiFetchUnavailable'  => __( 'WordPress API helper is not loaded.', 'wb-listora' ),
						'copied'               => __( 'Copied!', 'wb-listora' ),
						'sending'              => __( 'Sending…', 'wb-listora' ),
						'sent'                 => __( 'Sent', 'wb-listora' ),
						'failed'               => __( 'Failed:', 'wb-listora' ),
						'errored'              => __( 'Error:', 'wb-listora' ),
						'logSentAt'            => __( 'Sent At (UTC)', 'wb-listora' ),
						'logEvent'             => __( 'Event', 'wb-listora' ),
						'logRecipient'         => __( 'Recipient', 'wb-listora' ),
						'logSubject'           => __( 'Subject', 'wb-listora' ),
						'logResult'            => __( 'Result', 'wb-listora' ),
						'logEmpty'             => __( 'No activity yet. Use the Send Test panel in Settings → Notifications to record an entry.', 'wb-listora' ),
						'logFailed'            => __( 'Failed to load log:', 'wb-listora' ),
						/* translators: %s: settings tab name, e.g. "General". */
						'resetTitle'           => __( 'Reset %s?', 'wb-listora' ),
						'resetMessage'         => __( 'Everything on this tab goes back to its default. Your other tabs keep their settings. This cannot be undone.', 'wb-listora' ),
						'resetConfirm'         => __( 'Reset this tab', 'wb-listora' ),
						'resetFeaturesMessage' => __( 'Every feature goes back to its default: some that you turned off will switch on, and some you turned on will switch off. Your other tabs keep their settings.', 'wb-listora' ),
						'resetFailed'          => __( 'Reset failed:', 'wb-listora' ),
						'previewFailed'        => __( 'Could not load the preview.', 'wb-listora' ),
						'exportFailed'         => __( 'Export failed:', 'wb-listora' ),
						'importingSettings'    => __( 'Importing...', 'wb-listora' ),
						'importedSettings'     => __( 'Imported successfully!', 'wb-listora' ),
						'importSettingsFailed' => __( 'Import failed:', 'wb-listora' ),
						'selectJsonFile'       => __( 'Please select a JSON file first.', 'wb-listora' ),
						'invalidJson'          => __( 'Invalid JSON file.', 'wb-listora' ),
						'replaceTitle'         => __( 'Replace current settings?', 'wb-listora' ),
						'replaceMessage'       => __( 'Settings in the file will replace your current ones. Anything the file does not include stays as it is.', 'wb-listora' ),
						'replaceConfirm'       => __( 'Replace settings', 'wb-listora' ),
						'migStarting'          => __( 'Starting...', 'wb-listora' ),
						'migMigrating'         => __( 'Migrating...', 'wb-listora' ),
						'migImported'          => __( 'Imported:', 'wb-listora' ),
						'migSkipped'           => __( 'Skipped:', 'wb-listora' ),
						'migErrors'            => __( 'Errors:', 'wb-listora' ),
						'migErrored'           => __( 'Migration completed with errors. Check the logs for details.', 'wb-listora' ),
						'migDryDone'           => __( 'Dry run complete. No data was imported. Run again without dry run to import.', 'wb-listora' ),
						'migDone'              => __( 'Migration completed successfully.', 'wb-listora' ),
						'migFailed'            => __( 'Migration failed.', 'wb-listora' ),
						'migComplete'          => __( 'Complete', 'wb-listora' ),
						'migStart'             => __( 'Start Migration', 'wb-listora' ),
						'migRequestFailed'     => __( 'Request failed.', 'wb-listora' ),
						'migNetwork'           => __( 'Network error. Please try again.', 'wb-listora' ),
					),
				)
			);
		}

		// Admin pages with shared scripts (onboarding dismiss, review reply,
		// import/export, migration). These live in this file, not in inline
		// <script> blocks.
		wp_enqueue_script(
			'listora-admin-pages',
			WB_LISTORA_PLUGIN_URL . 'assets/js/admin/admin-pages.js',
			array( 'wp-api-fetch', 'listora-confirm' ),
			WB_LISTORA_VERSION,
			true
		);

		wp_localize_script(
			'listora-admin-pages',
			'listoraAdminPages',
			array(
				'endpoints' => array(
					'exportCsv'          => rest_url( 'listora/v1/export/csv' ),
					'restNonce'          => wp_create_nonce( 'wp_rest' ),
					'migrationNonce'     => wp_create_nonce( 'listora_migration' ),
					'demoImportNonce'    => wp_create_nonce( 'listora_demo_import' ),
					'demoImportUrl'      => admin_url( 'admin-ajax.php' ),
					'demoDeleteNonce'    => wp_create_nonce( 'listora_demo_delete' ),
					'demoDeleteUrl'      => admin_url( 'admin-ajax.php' ),
					'viewListingsUrl'    => admin_url( 'edit.php?post_type=listora_listing' ),
					'actionSchedulerUrl' => admin_url( 'tools.php?page=action-scheduler' ),
				),
				'i18n'      => array(
					'replyEmpty'             => __( 'Please enter a reply.', 'wb-listora' ),
					'replySending'           => __( 'Sending...', 'wb-listora' ),
					'replySend'              => __( 'Send Reply', 'wb-listora' ),
					'replySaved'             => __( 'Reply saved.', 'wb-listora' ),
					'replyFailed'            => __( 'Failed to save reply.', 'wb-listora' ),
					'exportGenerating'       => __( 'Generating export...', 'wb-listora' ),
					'exportStarted'          => __( 'Download started.', 'wb-listora' ),
					'importNoType'           => __( 'Please select a listing type.', 'wb-listora' ),
					'importNoFile'           => __( 'Please select a CSV file.', 'wb-listora' ),
					'importImporting'        => __( 'Importing...', 'wb-listora' ),
					'importBtn'              => __( 'Import CSV', 'wb-listora' ),
					'importImported'         => __( 'Imported:', 'wb-listora' ),
					'importSkipped'          => __( 'Skipped:', 'wb-listora' ),
					'importErrors'           => __( 'Errors:', 'wb-listora' ),
					'importDryRun'           => __( 'dry run', 'wb-listora' ),
					'importFailed'           => __( 'Import failed.', 'wb-listora' ),
					'importViewListings'     => __( 'View Listings', 'wb-listora' ),
					'importViewScheduler'    => __( 'View Action Scheduler', 'wb-listora' ),
					'importRetrying'         => __( 'Import failed - retrying…', 'wb-listora' ),
					'importStillRunning'     => __( 'Import is still running in the background.', 'wb-listora' ),
					'importProgressLost'     => __( 'Lost track of the import. Refresh to check its status.', 'wb-listora' ),
					'demoImportRunning'      => __( 'Demo import queued. Importing in background…', 'wb-listora' ),
					'demoImportBtn'          => __( 'Re-run Demo Import', 'wb-listora' ),
					'demoImportBtnRunning'   => __( 'Queueing…', 'wb-listora' ),
					'demoImportConfirm'      => __( 'Demo listings already exist. Re-running will add duplicate demo content. Continue?', 'wb-listora' ),
					'demoImportFailed'       => __( 'Failed to queue demo import.', 'wb-listora' ),
					'demoDeleteConfirm'      => __( 'Permanently delete ALL demo listings and their demo images? This cannot be undone. Your own real listings are not affected.', 'wb-listora' ),
					'demoDeleteConfirmTitle' => __( 'Delete demo data?', 'wb-listora' ),
					'demoDeleteBtn'          => __( 'Delete Demo Data', 'wb-listora' ),
					'demoDeleteBtnRunning'   => __( 'Deleting…', 'wb-listora' ),
					'demoDeleteNone'         => __( 'No demo data found to delete.', 'wb-listora' ),
					'demoDeleteDone'         => __( 'Demo data deleted.', 'wb-listora' ),
					'demoDeleteFailed'       => __( 'Failed to delete demo data.', 'wb-listora' ),
					'migrationStarting'      => __( 'Starting...', 'wb-listora' ),
					'migrationMigrating'     => __( 'Migrating...', 'wb-listora' ),
					'migrationImported'      => __( 'Imported:', 'wb-listora' ),
					'migrationSkipped'       => __( 'Skipped:', 'wb-listora' ),
					'migrationErrors'        => __( 'Errors:', 'wb-listora' ),
					'migrationErroredMsg'    => __( 'Migration completed with errors. Check the logs for details.', 'wb-listora' ),
					'migrationDryrunMsg'     => __( 'Dry run complete. No data was imported. Run again without dry run to import.', 'wb-listora' ),
					'migrationDoneMsg'       => __( 'Migration completed successfully.', 'wb-listora' ),
					'migrationFailed'        => __( 'Migration failed.', 'wb-listora' ),
					'migrationComplete'      => __( 'Complete', 'wb-listora' ),
					'migrationStart'         => __( 'Start Migration', 'wb-listora' ),
					'migrationRequestFailed' => __( 'Request failed.', 'wb-listora' ),
					'migrationNetworkErr'    => __( 'Network error. Please try again.', 'wb-listora' ),
				),
			)
		);
	}

	/**
	 * Check if the current admin page is a Listora page.
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 * @return bool
	 */
	private function is_listora_admin_page( $hook_suffix ) {
		// Single source of truth — see class-template-helpers.php for the
		// detection rules. Same helper is consumed by class-admin.php's
		// asset/header injector AND by Pro's class-assets.php so the
		// three enqueue checks stay aligned by construction. If they
		// drift, Pro's CSS (which depends on Free's `listora-admin`
		// handle) silently drops the dependency and pages render
		// unstyled.
		return wb_listora_is_admin_screen();
	}

	/**
	 * Check if we're on the listing type editor page.
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 * @return bool
	 */
	private function is_type_editor_page( $hook_suffix ) {
		return 'listora_page_listora-listing-types' === $hook_suffix;
	}

	/**
	 * Check if we're on the Listora dashboard page.
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 * @return bool
	 */
	private function is_dashboard_page( $hook_suffix ) {
		return 'toplevel_page_listora' === $hook_suffix;
	}

	/**
	 * Check if we're on the Listora settings page.
	 *
	 * @param string $hook_suffix Admin page hook suffix.
	 * @return bool
	 */
	private function is_settings_page( $hook_suffix ) {
		return in_array(
			$hook_suffix,
			array(
				'listora_page_listora-settings',
				// Email Log re-uses the settings stylesheet (.listora-notification-log)
				// and the settings-page JS (notification log fetcher).
				'listora_page_listora-email-log',
			),
			true
		);
	}
}
