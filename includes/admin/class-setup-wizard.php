<?php
/**
 * Setup Wizard — guides site owner through initial configuration.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

use WBListora\Core\Map_Provider_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * 6-step setup wizard: Type → Location → Maps → Pages → Demo → Done.
 */
class Setup_Wizard {

	/**
	 * Mapping from dashicon class to Lucide icon name.
	 *
	 * @var array<string, string>
	 */
	private const ICON_MAP = array(
		'dashicons-building'           => 'building-2',
		'dashicons-food'               => 'utensils',
		'dashicons-admin-home'         => 'home',
		'dashicons-store'              => 'bed',
		'dashicons-calendar-alt'       => 'calendar',
		'dashicons-businessman'        => 'briefcase',
		'dashicons-heart'              => 'heart-pulse',
		'dashicons-welcome-learn-more' => 'graduation-cap',
		'dashicons-location'           => 'map-pin',
		'dashicons-tag'                => 'tag',
		'dashicons-location-alt'       => 'map-pin',
		'dashicons-rss'                => 'rss',
		'dashicons-car'                => 'car',
		'dashicons-universal-access'   => 'accessibility',
		'dashicons-pets'               => 'paw-print',
		'dashicons-cloud'              => 'cloud',
		'dashicons-palmtree'           => 'palm-tree',
		'dashicons-admin-site'         => 'globe',
		'dashicons-arrow-up-alt'       => 'arrow-up',
		'dashicons-clock'              => 'clock',
		'dashicons-format-audio'       => 'music',
		'dashicons-money-alt'          => 'banknote',
	);

	/**
	 * Constructor — kept lightweight so it can be safely instantiated during
	 * page render. POST submissions are processed earlier on `admin_init`
	 * (see {@see self::init()}); doing it here would attempt a redirect after
	 * WordPress has already emitted the admin header.
	 */
	public function __construct() {}

	/**
	 * Wire the early POST handler.
	 *
	 * Must run on `admin_init` priority 1 so the final-step redirect
	 * (`wp_safe_redirect( admin.php?page=listora )`) fires before WP outputs
	 * the admin header; otherwise "headers already sent" leaves a blank screen.
	 */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'handle_post_submission' ), 1 );
		add_action( 'admin_notices', array( __CLASS__, 'render_demo_import_notice' ) );
		add_action( 'in_admin_header', array( __CLASS__, 'quiet_wizard_notices' ), 1000 );
	}

	/**
	 * Keep the wizard free of other notices.
	 *
	 * A first-time owner opened the wizard under a stack of notices, one of them
	 * saying setup was already done. Runs on in_admin_header, after every plugin
	 * has hooked its notices and before WordPress prints them. Only the
	 * wizard's own demo-import notice is put back.
	 */
	public static function quiet_wizard_notices(): void {
		if ( ! isset( $_GET['page'] ) || 'listora-setup' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page slug check only, no state change.
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		add_action( 'admin_notices', array( __CLASS__, 'render_demo_import_notice' ) );
	}

	/**
	 * Surface non-fatal demo-import errors as a dismissible admin notice.
	 *
	 * The demo step guards each pack against Throwables so partial failures
	 * don't WSOD. Failed pack names + the thrown messages are stashed in a
	 * per-user transient and rendered here on the next admin page load.
	 */
	public static function render_demo_import_notice(): void {
		$transient_key = 'wb_listora_demo_import_errors_' . get_current_user_id();
		$errors        = get_transient( $transient_key );

		if ( empty( $errors ) || ! is_array( $errors ) ) {
			return;
		}

		delete_transient( $transient_key );

		echo '<div class="notice listora-notice notice-warning is-dismissible"><p><strong>' . esc_html__( 'Listora demo import: some content could not be created.', 'wb-listora' ) . '</strong></p><ul style="margin-left:1.5em;list-style:disc;">';
		foreach ( $errors as $error ) {
			echo '<li><code>' . esc_html( (string) $error ) . '</code></li>';
		}
		echo '</ul><p>' . esc_html__( 'You can re-run the importer from the Setup Wizard or seed demo data manually from Settings → Advanced.', 'wb-listora' ) . '</p></div>';
	}

	/**
	 * Process a wizard step POST early in the admin lifecycle.
	 *
	 * Bound to `admin_init` priority 1 by {@see self::init()}. Validates
	 * page guard, capability, and nonce, then dispatches to the per-step
	 * processor on a fresh instance.
	 */
	public static function handle_post_submission(): void {
		// Page guard — only act on the wizard's own POSTs.
		if ( ! isset( $_GET['page'] ) || 'listora-setup' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page slug check only, the POST nonce is verified below.
			return;
		}

		// Skip setup: close the run so the wizard does not stay open for a day,
		// accepting step POSTs against a site the owner walked away from.
		if ( isset( $_GET['listora_wizard_skip'] ) && current_user_can( 'manage_listora_settings' ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line.
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['listora_wizard_skip'] ) ), 'listora_wizard_skip' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by wp_verify_nonce() on this line.
			self::close_session();
			wp_safe_redirect( admin_url( 'admin.php?page=listora' ) );
			exit;
		}

		if ( ! isset( $_POST['listora_wizard_step'] ) ) {
			return;
		}

		// Capability + nonce. Setup wizard writes plugin settings — require
		// the capability that gates all other settings writes. Nonce alone
		// only proves the form came from our origin, not that the user is
		// authorised.
		if ( ! current_user_can( 'manage_listora_settings' ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['listora_wizard_nonce'] ?? '' ) ), 'listora_wizard' ) ) {
			return;
		}

		$step = sanitize_text_field( wp_unslash( $_POST['listora_wizard_step'] ) );

		// A completed site only accepts wizard writes inside an open session, so a
		// replayed step POST or a stale "Go to Dashboard" cannot re-run
		// finalize_setup() and rewrite the owner's map and page settings.
		if ( \WBListora\Admin\Admin::is_setup_complete() && ! self::is_session_open() ) {
			if ( 'done' === $step ) {
				// The done screen already finalized and closed the session;
				// this button is only navigation now.
				set_transient( 'wb_listora_just_completed_setup_' . get_current_user_id(), time(), 60 );
				wp_safe_redirect( admin_url( 'admin.php?page=listora&listora-welcome=1' ) );
				exit;
			}
			return;
		}

		( new self() )->process_step( $step );
	}

	/**
	 * Per-user key set by the demo step's nonce-checked submit, which alone may open the done screen.
	 *
	 * @return string
	 */
	private static function finish_key(): string {
		return 'wb_listora_wizard_finish_' . get_current_user_id();
	}

	/**
	 * Per-user key for the open wizard session.
	 *
	 * @return string
	 */
	private static function session_key(): string {
		return 'wb_listora_wizard_session_' . get_current_user_id();
	}

	/**
	 * The link that deliberately starts the wizard again on a finished site.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public static function rerun_url(): string {
		return add_query_arg(
			array(
				'page'  => 'listora-setup',
				'step'  => 'type',
				'rerun' => 1,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Whether the current user is partway through a wizard run.
	 *
	 * A session exists because "is setup complete?" cannot answer "may this
	 * wizard run continue?": the seeded-site check flips setup to complete as
	 * soon as the pages step and a demo import have run, which is mid-wizard.
	 * The session is opened by starting a run (first run, or the deliberate
	 * `rerun=1` link) and closed when the done step finalizes, so every step
	 * of a run keeps working and nothing afterwards can replay it.
	 *
	 * @since 1.8.0
	 *
	 * @return bool
	 */
	public static function is_session_open(): bool {
		return (bool) get_transient( self::session_key() );
	}

	/**
	 * Open (or extend) the current user's wizard session.
	 *
	 * @return void
	 */
	private static function open_session(): void {
		set_transient( self::session_key(), 1, DAY_IN_SECONDS );
	}

	/**
	 * Close the current user's wizard session.
	 *
	 * @return void
	 */
	private static function close_session(): void {
		delete_transient( self::session_key() );
	}

	/**
	 * Process a wizard step submission.
	 *
	 * @param string $step Current step ID.
	 */
	public function process_step( $step ) {
		$data = get_option( 'wb_listora_setup_data', array() );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in __construct() before calling process_step().
		switch ( $step ) {
			case 'type':
				$types = isset( $_POST['listing_types'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['listing_types'] ) ) : array();
				// A directory with zero active types is broken (nothing to submit or
				// browse), so an empty submission keeps whatever was already selected.
				if ( $types ) {
					$data['selected_types'] = $types;
				} elseif ( empty( $data['selected_types'] ) && ! wb_listora_is_setup_complete() ) {
					$data['selected_types'] = array( 'business' );
				}
				break;

			case 'location':
				$place             = isset( $_POST['place'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['place'] ) ) : array();
				$data['country']   = $place['country'] ?? '';
				$data['city']      = $place['city'] ?? '';
				$data['latitude']  = sanitize_text_field( wp_unslash( $_POST['latitude'] ?? '' ) );
				$data['longitude'] = sanitize_text_field( wp_unslash( $_POST['longitude'] ?? '' ) );
				$data['is_global'] = ! empty( $_POST['is_global'] );

				// A named place with no usable position would leave the map on New York: ask again.
				if ( ! $data['is_global'] && '' !== ( $place['address'] ?? '' ) . $data['country'] . $data['city'] . $data['latitude'] . $data['longitude']
					&& ! self::is_position( $data['latitude'], $data['longitude'] ) ) {
					update_option( 'wb_listora_setup_data', $data, false );
					wp_safe_redirect( admin_url( 'admin.php?page=listora-setup&step=location&position=missing' ) );
					exit;
				}
				break;

			case 'maps':
				$provider             = sanitize_text_field( wp_unslash( $_POST['map_provider'] ?? 'osm' ) );
				$data['map_provider'] = Map_Provider_Registry::get( $provider ) ? $provider : 'osm';
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wb_listora_sanitize_tile_url() sanitizes.
				$data['map_tile_url']         = wb_listora_sanitize_tile_url( wp_unslash( $_POST['map_tile_url'] ?? '' ) );
				$data['map_tile_attribution'] = wp_kses_post( wp_unslash( $_POST['map_tile_attribution'] ?? '' ) );
				break;

			case 'pages':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_post_submission().
				$data['showcase_pages'] = isset( $_POST['showcase_pages'] )
					? array_map( 'sanitize_key', wp_unslash( (array) $_POST['showcase_pages'] ) )
					: array();

				// Create pages.
				$this->create_pages( $data );
				$data['pages_created'] = true;
				break;

			case 'demo':
				$data['import_demo'] = ! empty( $_POST['import_demo'] );
				$data['demo_pack']   = sanitize_text_field( wp_unslash( $_POST['demo_pack'] ?? 'general' ) );
				if ( $data['import_demo'] ) {
					// Queue the import on Action Scheduler (synchronous fallback
					// for tiny packs is handled inside Background_Import). The
					// returned run_id is stashed so the next render can poll the
					// progress endpoint and show a live progress bar.
					$run_id = $this->import_demo_content( $data );
					if ( $run_id ) {
						$data['demo_run_id'] = $run_id;
					}
				} else {
					unset( $data['demo_run_id'] );
				}
				// The only way to the done screen: it finalizes setup.
				set_transient( self::finish_key(), 1, 5 * MINUTE_IN_SECONDS );
				break;

			case 'done':
				// Save settings and mark complete.
				self::finalize_setup( $data );
				delete_option( 'wb_listora_setup_data' );
				self::close_session();
				set_transient( 'wb_listora_just_completed_setup_' . get_current_user_id(), time(), 60 );
				wp_safe_redirect( admin_url( 'admin.php?page=listora&listora-welcome=1' ) );
				exit;
		}

		// phpcs:enable WordPress.Security.NonceVerification.Missing
		update_option( 'wb_listora_setup_data', $data, false );
	}

	/**
	 * Whether two values are a latitude and longitude a map can open on.
	 *
	 * @param mixed $lat Latitude.
	 * @param mixed $lng Longitude.
	 * @return bool
	 */
	private static function is_position( $lat, $lng ): bool {
		return is_numeric( $lat ) && is_numeric( $lng ) && abs( (float) $lat ) <= 90 && abs( (float) $lng ) <= 180;
	}

	/**
	 * Enqueue wizard-specific assets.
	 */
	private function enqueue_assets() {
		wp_enqueue_style(
			'listora-setup-wizard',
			WB_LISTORA_PLUGIN_URL . 'assets/css/admin/setup-wizard.css',
			array( 'listora-admin' ),
			WB_LISTORA_VERSION
		);
	}

	/**
	 * Convert a dashicon class to a Lucide icon name, or pass through a
	 * value that is already a Lucide name.
	 *
	 * @param string $icon Dashicon CSS class (e.g. 'dashicons-building') or
	 *                     an already-Lucide name (e.g. 'building-2').
	 * @return string Lucide icon name.
	 */
	private function get_lucide_icon( string $icon ): string {
		// Legacy stored values are dashicon classes ('dashicons-building') and
		// need translating. A listing type's default icon (class-listing-type-
		// defaults.php) is already a Lucide name ('building-2') and passes through
		// unchanged.
		if ( isset( self::ICON_MAP[ $icon ] ) ) {
			return self::ICON_MAP[ $icon ];
		}
		return $icon ? $icon : 'map-pin';
	}

	/**
	 * Landing shown when setup is already complete and no re-run was asked for.
	 *
	 * Deliberately not a redirect: an admin who followed a Run Wizard link
	 * meant to get somewhere, and bouncing them to the dashboard with no
	 * explanation reads as a broken link. This says setup is done, and offers
	 * the two things they could actually have wanted.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	private function render_already_complete_notice() {
		$rerun_url = self::rerun_url();
		?>
		<div class="wrap listora-wizard wb-listora-admin">
			<?php /* translators: %s: product name */ ?>
			<h1><?php echo esc_html( sprintf( __( '%s Setup', 'wb-listora' ), wb_listora_brand_name() ) ); ?></h1>
			<div class="listora-wizard__card">
				<h2><?php esc_html_e( 'Setup is already complete', 'wb-listora' ); ?></h2>
				<p>
					<?php esc_html_e( 'Your directory is set up. Running the wizard again will take you back through directory type, location, maps and pages, and can import demo content a second time.', 'wb-listora' ); ?>
				</p>
				<p class="listora-wizard__actions">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=listora' ) ); ?>" class="listora-btn listora-btn--primary wp-element-button">
						<?php esc_html_e( 'Go to Listora', 'wb-listora' ); ?>
					</a>
					<a href="<?php echo esc_url( $rerun_url ); ?>" class="listora-btn wp-element-button">
						<?php esc_html_e( 'Run the wizard again', 'wb-listora' ); ?>
					</a>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the wizard.
	 */
	public function render() {
		$this->enqueue_assets();

		$data  = get_option( 'wb_listora_setup_data', array() );
		$step  = sanitize_text_field( wp_unslash( $_GET['step'] ?? 'type' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only step selector, no state change.
		$types = \WBListora\Core\Listing_Type_Registry::instance()->get_all();

		$steps = array(
			'type'     => __( 'Directory Type', 'wb-listora' ),
			'location' => __( 'Location', 'wb-listora' ),
			'maps'     => __( 'Map Provider', 'wb-listora' ),
			'pages'    => __( 'Pages', 'wb-listora' ),
			'demo'     => __( 'Demo Content', 'wb-listora' ),
			'done'     => __( 'Done!', 'wb-listora' ),
		);

		$step_keys = array_keys( $steps );

		// An unrecognized step (a stale bookmark, a hand-edited URL) starts at the
		// first step, and so does the done step unless the nonce-checked demo step
		// has just been submitted: reaching done finalizes setup, so a plain GET
		// (a bookmark, a crafted link) with leftover data must not.
		if ( ! in_array( $step, $step_keys, true ) || ( 'done' === $step && ( empty( $data ) || ! get_transient( self::finish_key() ) ) ) ) {
			$step = 'type';
		}

		// Setup already done? Ask before starting over: walking through again
		// overwrites type selections, map config and page settings, and can
		// re-trigger a demo import. `rerun=1` is the deliberate way in.
		//
		// The run is tracked as a per-user session, not a `rerun` URL flag: the
		// seeded-site check flips setup to complete partway through a first run,
		// and the step form and Back link would drop a URL flag. The done step is
		// not exempt: outside a session it must not re-finalize stale data.
		$is_rerun = ! empty( $_GET['rerun'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opens a view session only; every write is nonce-checked in handle_post_submission().

		if ( $is_rerun || ! \WBListora\Admin\Admin::is_setup_complete() ) {
			self::open_session();
		}

		if ( ! self::is_session_open() ) {
			$this->render_already_complete_notice();
			return;
		}

		$current_idx = array_search( $step, $step_keys, true );
		$next_step   = $step_keys[ $current_idx + 1 ] ?? 'done';
		$prev_step   = $current_idx > 0 ? $step_keys[ $current_idx - 1 ] : '';

		?>
		<div class="wrap listora-wizard wb-listora-admin">
			<?php /* translators: %s: product name */ ?>
			<h1><?php echo esc_html( sprintf( __( '%s Setup', 'wb-listora' ), wb_listora_brand_name() ) ); ?></h1>

			<?php // Progress bar. ?>
			<div class="listora-wizard__progress">
				<?php
				foreach ( $steps as $s_key => $s_label ) :
					$s_idx = array_search( $s_key, $step_keys, true );
					$class = '';
					if ( $s_idx < $current_idx ) {
						$class = 'is-completed';
					} elseif ( $s_idx === $current_idx ) {
						$class = 'is-current';
					}
					?>
				<div class="listora-wizard__progress-step <?php echo esc_attr( $class ); ?>" title="<?php echo esc_attr( $s_label ); ?>"<?php echo 'is-current' === $class ? ' aria-current="step"' : ''; ?>><span class="screen-reader-text"><?php echo esc_html( $s_label ); ?></span></div>
				<?php endforeach; ?>
			</div>

			<div class="listora-wizard__card">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=listora-setup&step=' . $next_step ) ); ?>">
					<?php wp_nonce_field( 'listora_wizard', 'listora_wizard_nonce' ); ?>
					<input type="hidden" name="listora_wizard_step" value="<?php echo esc_attr( $step ); ?>" />

					<?php
					switch ( $step ) :
						case 'type':
							$this->render_step_type( $types, $data );
							break;
						case 'location':
							$this->render_step_location( $data );
							break;
						case 'maps':
							$this->render_step_maps( $data );
							break;
						case 'pages':
							$this->render_step_pages( $data );
							break;
						case 'demo':
							$this->render_step_demo( $data );
							break;
						case 'done':
							$this->render_step_done( $data );
							break;
					endswitch;
					?>

					<?php if ( 'done' !== $step ) : ?>
					<div class="listora-wizard__nav">
						<?php if ( $prev_step ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=listora-setup&step=' . $prev_step ) ); ?>" class="listora-btn wp-element-button">
							<?php esc_html_e( '← Back', 'wb-listora' ); ?>
						</a>
						<?php else : ?>
						<span></span>
						<?php endif; ?>

						<button type="submit" class="listora-btn wp-element-button listora-btn--primary">
							<?php echo esc_html( 'demo' === $step ? __( 'Finish Setup →', 'wb-listora' ) : __( 'Continue →', 'wb-listora' ) ); ?>
						</button>
					</div>
					<?php endif; ?>
				</form>
			</div>

			<?php // Nothing left to skip once setup is finished. ?>
			<?php if ( 'done' !== $step ) : ?>
			<p class="listora-wizard__skip">
				<a href="<?php echo esc_url( add_query_arg( 'listora_wizard_skip', wp_create_nonce( 'listora_wizard_skip' ), admin_url( 'admin.php?page=listora-setup' ) ) ); ?>">
					<?php esc_html_e( 'Skip setup', 'wb-listora' ); ?>
				</a>
			</p>
			<?php endif; ?>
		</div>
		<?php
	}

	// ─── Step Renderers ───

	/**
	 * Render the type selection step.
	 *
	 * @param array $types Available listing types.
	 * @param array $data  Saved wizard data.
	 */
	private function render_step_type( $types, $data ) {
		$selected = $data['selected_types'] ?? array();
		// A re-run starts from what is live now; an empty form would hide every type.
		if ( ! isset( $data['selected_types'] ) && wb_listora_is_setup_complete() ) {
			foreach ( $types as $type ) {
				if ( $type->is_active() ) {
					$selected[] = $type->get_slug();
				}
			}
		}
		?>
		<h2><?php esc_html_e( 'What type of directory are you building?', 'wb-listora' ); ?></h2>
		<p><?php esc_html_e( 'Select one or more listing types. You can add more later.', 'wb-listora' ); ?></p>

		<div class="listora-wizard__type-grid">
			<?php foreach ( $types as $type ) : ?>
			<label class="listora-wizard__type-card">
				<input type="checkbox" name="listing_types[]" value="<?php echo esc_attr( $type->get_slug() ); ?>"
					<?php checked( in_array( $type->get_slug(), $selected, true ) ); ?> />
				<div class="listora-wizard__type-inner">
					<span class="listora-wizard__type-icon"><i data-lucide="<?php echo esc_attr( $this->get_lucide_icon( $type->get_icon() ) ); ?>"></i></span>
					<span class="listora-wizard__type-name"><?php echo esc_html( $type->get_name() ); ?></span>
				</div>
			</label>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Render the location step.
	 *
	 * @param array $data Saved wizard data.
	 */
	private function render_step_location( $data ) {
		// The same picker as Settings > Maps: a found place fills the fields below.
		Listing_Fields_Metabox::enqueue_map_picker_assets();
		// A newly typed place drops the old position, so going on without picking a match asks for it.
		wp_add_inline_script( 'listora-admin-map-picker', "document.getElementById( 'wizard-place' )?.addEventListener( 'input', ( e ) => { if ( e.isTrusted ) [ 'wizard-lat', 'wizard-lng' ].forEach( ( id ) => { const f = document.getElementById( id ); f.value = e.target.value.trim() ? '' : f.defaultValue; } ); } );" );
		$tiles  = wb_listora_get_map_tiles( 'osm' );
		$tile   = Map_Settings_Tab::default_tile(); // The source is chosen one step later.
		$center = Map_Settings_Tab::chosen_center();
		?>
		<h2><?php esc_html_e( 'Where is your directory based?', 'wb-listora' ); ?></h2>
		<p><?php esc_html_e( 'Maps open here. Find your city, or drag the pin.', 'wb-listora' ); ?></p>

		<?php if ( isset( $_GET['position'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows a message only. ?>
		<div class="notice listora-notice notice-error inline" role="alert"><p><?php esc_html_e( 'Pick the place on the map, or tick "global directory" below.', 'wb-listora' ); ?></p></div>
		<?php endif; ?>

		<div class="listora-submission__map-field" data-lat-input="wizard-lat" data-lng-input="wizard-lng">
			<div class="listora-wizard__field">
				<label for="wizard-place"><?php esc_html_e( 'Find a place', 'wb-listora' ); ?></label>
				<input type="text" id="wizard-place" name="place[address]" placeholder="<?php esc_attr_e( 'City, address or landmark', 'wb-listora' ); ?>" autocomplete="off" />
			</div>
			<div
				class="listora-submission__map-picker listora-wizard__map"
				data-provider="osm"
				data-default-lat="20"
				data-default-lng="0"
				data-default-zoom="1"
				data-tile-url="<?php echo esc_attr( (string) ( $tiles['url'] ?: $tile['url'] ) ); ?>"
				data-tile-attribution="<?php echo esc_attr( wp_strip_all_tags( (string) ( $tiles['url'] ? $tiles['attribution'] : $tile['attr'] ) ) ); ?>"
				role="application"
				aria-label="<?php esc_attr_e( 'Map: drag the pin or click to set where maps start', 'wb-listora' ); ?>"
			></div>

			<div class="listora-wizard__field">
				<label for="wizard-country"><?php esc_html_e( 'Country', 'wb-listora' ); ?></label>
				<input type="text" id="wizard-country" name="place[country]" value="<?php echo esc_attr( $data['country'] ?? (string) wb_listora_get_setting( 'default_country', '' ) ); ?>" />
			</div>

			<div class="listora-wizard__field">
				<label for="wizard-city"><?php esc_html_e( 'City', 'wb-listora' ); ?></label>
				<input type="text" id="wizard-city" name="place[city]" value="<?php echo esc_attr( $data['city'] ?? (string) wb_listora_get_setting( 'default_city', '' ) ); ?>" />
			</div>
		</div>

		<div class="listora-wizard__field listora-wizard__field--coords">
			<div>
				<label for="wizard-lat"><?php esc_html_e( 'Latitude', 'wb-listora' ); ?></label>
				<input type="text" id="wizard-lat" name="latitude" value="<?php echo esc_attr( $data['latitude'] ?? $center['lat'] ?? '' ); ?>" />
			</div>
			<div>
				<label for="wizard-lng"><?php esc_html_e( 'Longitude', 'wb-listora' ); ?></label>
				<input type="text" id="wizard-lng" name="longitude" value="<?php echo esc_attr( $data['longitude'] ?? $center['lng'] ?? '' ); ?>" />
			</div>
		</div>

		<label class="listora-wizard__global-label">
			<input type="checkbox" name="is_global" value="1" <?php checked( $data['is_global'] ?? false ); ?> />
			<?php esc_html_e( 'This is a global directory (no default location)', 'wb-listora' ); ?>
		</label>
		<?php
	}

	/**
	 * Render the maps step.
	 *
	 * @param array $data Saved wizard data.
	 */
	private function render_step_maps( $data ) {
		$provider    = $data['map_provider'] ?? (string) wb_listora_get_setting( 'map_provider', 'osm' );
		$tile_url    = (string) ( $data['map_tile_url'] ?? wb_listora_get_setting( 'map_tile_url', '' ) );
		$attribution = (string) ( $data['map_tile_attribution'] ?? wb_listora_get_setting( 'map_tile_attribution', '' ) );
		if ( '' === trim( $tile_url ) ) {
			// A cleared field is refilled so the step never opens on a map with no source.
			$default     = Map_Settings_Tab::default_tile();
			$tile_url    = $default['url'];
			$attribution = $default['attr'];
		}
		?>
		<h2><?php esc_html_e( 'Choose your map provider', 'wb-listora' ); ?></h2>

		<div class="listora-wizard__map-options">
			<label class="listora-wizard__option-card">
				<input type="radio" name="map_provider" value="osm" <?php checked( 'osm', $provider ); ?> />
				<div>
					<strong><?php esc_html_e( 'OpenStreetMap (Leaflet)', 'wb-listora' ); ?></strong><br/>
					<span class="listora-wizard__option-card__desc"><?php esc_html_e( 'Free and ready to use, no key needed.', 'wb-listora' ); ?></span>
				</div>
			</label>

			<?php
			// Every provider Pro (or another plugin) registered gets a card; without
			// Pro a locked Google card shows what Pro adds.
			$listora_wizard_providers = array_filter(
				Map_Provider_Registry::all(),
				static function ( $listora_p ) {
					return 'osm' !== $listora_p->slug();
				}
			);
			foreach ( $listora_wizard_providers as $listora_p ) :
				?>
			<label class="listora-wizard__option-card">
				<input type="radio" name="map_provider" value="<?php echo esc_attr( $listora_p->slug() ); ?>" <?php checked( $listora_p->slug(), $provider ); ?> />
				<div>
					<strong><?php echo esc_html( $listora_p->label() ); ?></strong><br/>
					<span class="listora-wizard__option-card__desc"><?php esc_html_e( 'Needs a key from the provider. Add it under Settings, Maps after setup.', 'wb-listora' ); ?></span>
				</div>
			</label>
			<?php endforeach; ?>

			<?php if ( ! Map_Provider_Registry::get( 'google' ) ) : ?>
			<label class="listora-wizard__option-card listora-wizard__option-card--disabled">
				<input type="radio" name="map_provider" value="google" disabled />
				<div>
					<strong><?php esc_html_e( 'Google Maps', 'wb-listora' ); ?></strong>
					<span class="listora-pro-badge" data-pro-feature="google-maps">Pro</span>
					<br/>
					<span class="listora-wizard__option-card__desc"><?php esc_html_e( 'Requires an API key and billing. Available with Pro plugin.', 'wb-listora' ); ?></span>
				</div>
			</label>
			<?php endif; ?>
		</div>

		<div class="listora-wizard__field">
			<?php Map_Settings_Tab::render_tile_presets( 'wb_listora_wizard_map_tile_url', 'wb_listora_wizard_map_tile_attribution', (string) $tile_url ); ?>
			<p class="description"><?php esc_html_e( 'You can change this any time in Settings > Maps.', 'wb-listora' ); ?></p>
			<div data-listora-tile-fields <?php echo Map_Settings_Tab::default_tile()['url'] === $tile_url ? 'hidden' : ''; ?>>
			<label for="wb_listora_wizard_map_tile_url">
				<strong><?php esc_html_e( 'Map tile server', 'wb-listora' ); ?></strong>
			</label>
			<input
				type="text"
				inputmode="url"
				id="wb_listora_wizard_map_tile_url"
				class="regular-text code"
				name="map_tile_url"
				value="<?php echo esc_attr( $tile_url ); ?>"
				placeholder="https://tiles.example.com/{z}/{x}/{y}.png"
			/>

			<label for="wb_listora_wizard_map_tile_attribution">
				<?php esc_html_e( 'Tile attribution', 'wb-listora' ); ?>
			</label>
			<input
				type="text"
				id="wb_listora_wizard_map_tile_attribution"
				class="regular-text"
				name="map_tile_attribution"
				value="<?php echo esc_attr( $attribution ); ?>"
			/>
			<p class="description">
				<?php esc_html_e( 'The credit line your tile provider requires. Most providers state the exact wording in their terms.', 'wb-listora' ); ?>
			</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the pages step.
	 *
	 * The 3 essential pages (Directory, Add Listing, My Dashboard) are created
	 * by `Activator::ensure_essential_pages()`, at activation or on the next
	 * request when activation ran after `init`. This step confirms what exists
	 * rather than claiming it, and its copy follows what is listed. Type-specific
	 * pages are created on the next step submission via `create_pages()`.
	 *
	 * @param array $data Saved wizard data.
	 */
	private function render_step_pages( $data ) {
		$selected_types = $data['selected_types'] ?? array( 'business' );

		$essential = array(
			array(
				'option' => 'wb_listora_directory_page_id',
				'label'  => __( 'Directory Home', 'wb-listora' ),
				'slug'   => 'listings',
			),
			array(
				'option' => 'wb_listora_submission_page_id',
				'label'  => __( 'Add Listing', 'wb-listora' ),
				'slug'   => 'add-listing',
			),
			array(
				'option' => 'wb_listora_dashboard_page_id',
				'label'  => __( 'My Dashboard', 'wb-listora' ),
				'slug'   => 'my-dashboard',
			),
		);

		// Say what is true right now, not what should have happened earlier.
		$existing_count = 0;
		foreach ( $essential as $essential_page ) {
			$essential_id = (int) get_option( $essential_page['option'], 0 );
			if ( $essential_id > 0 && 'page' === get_post_type( $essential_id ) ) {
				++$existing_count;
			}
		}
		$all_exist = count( $essential ) === $existing_count;

		// The showcase pages are offered, not created behind the owner's back.
		// Anything already present (including a page the owner built around the
		// block, which `ensure()` adopts) is shown as present rather than offered.
		$showcase = array(
			'categories' => __( 'Browse Categories', 'wb-listora' ),
			'featured'   => __( 'Featured Listings', 'wb-listora' ),
			'calendar'   => __( 'Events Calendar', 'wb-listora' ),
		);
		?>
		<h2>
			<?php
			echo esc_html(
				$all_exist
					? __( 'These pages are ready', 'wb-listora' )
					: __( 'Your directory pages', 'wb-listora' )
			);
			?>
		</h2>
		<p>
			<?php
			echo esc_html(
				$all_exist
					? __( 'Each one comes with the right blocks already in place - open them in the block editor any time to change the copy and layout.', 'wb-listora' )
					: __( 'Anything missing below is created when you continue. Each page comes with the right blocks already in place - open them in the block editor any time to change the copy and layout.', 'wb-listora' )
			);
			?>
		</p>

		<ul class="listora-wizard__pages-list">
			<?php foreach ( $essential as $page ) : ?>
				<?php
				$page_id   = (int) get_option( $page['option'], 0 );
				$page_post = $page_id > 0 ? get_post( $page_id ) : null;
				$exists    = $page_post && 'page' === $page_post->post_type;
				$slug      = $exists ? $page_post->post_name : $page['slug'];
				$edit_url  = $exists ? get_edit_post_link( $page_id ) : '';
				$view_url  = $exists ? get_permalink( $page_id ) : '';
				?>
				<li>
					<span>
						<?php
						echo '<span class="listora-wizard-check" aria-hidden="true">✓</span>';
						echo esc_html( $page['label'] );
						?>
					</span>
					<code>/<?php echo esc_html( $slug ); ?></code>
					<?php if ( $exists ) : ?>
						<span style="margin-left:0.5rem;">
							<?php if ( $edit_url ) : ?>
								<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'wb-listora' ); ?></a>
							<?php endif; ?>
							<?php if ( $view_url ) : ?>
								&nbsp;·&nbsp;<a href="<?php echo esc_url( $view_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'wb-listora' ); ?></a>
							<?php endif; ?>
						</span>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
			<?php
			foreach ( $selected_types as $slug ) :
				$type = \WBListora\Core\Listing_Type_Registry::instance()->get( $slug );
				if ( ! $type ) {
					continue;
				}
				?>
			<li>
				<?php $type_page = get_page_by_path( $slug ); // The check create_pages() makes. ?>
				<span>
					<?php echo $type_page ? '<span class="listora-wizard-check" aria-hidden="true">✓</span>' : ''; ?>
					<?php echo esc_html( $type->get_name() ); ?>
				</span>
				<code>/<?php echo esc_html( $slug ); ?></code>
				<?php if ( $type_page ) : ?>
					<span style="margin-inline-start:0.5rem;">
						<a href="<?php echo esc_url( (string) get_edit_post_link( $type_page->ID ) ); ?>"><?php esc_html_e( 'Edit', 'wb-listora' ); ?></a>
						&nbsp;·&nbsp;<a href="<?php echo esc_url( (string) get_permalink( $type_page->ID ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'wb-listora' ); ?></a>
					</span>
				<?php else : ?>
					<small style="margin-inline-start:0.5rem;color:#64748b;"><?php esc_html_e( '(will be created when you continue)', 'wb-listora' ); ?></small>
				<?php endif; ?>
			</li>
			<?php endforeach; ?>
		</ul>

		<h3><?php esc_html_e( 'Optional pages', 'wb-listora' ); ?></h3>
		<p><?php esc_html_e( 'Three more pages you can add. Tick the ones you want, and they are created when you continue.', 'wb-listora' ); ?></p>
		<ul class="listora-wizard__pages-list">
			<?php foreach ( $showcase as $showcase_key => $showcase_label ) : ?>
				<?php $showcase_id = \WBListora\Core\Page_Registry::get_id( $showcase_key ); ?>
				<li>
					<?php if ( $showcase_id > 0 ) : ?>
						<strong><?php echo esc_html( $showcase_label ); ?></strong>
						<span class="description"><?php esc_html_e( 'already on your site', 'wb-listora' ); ?></span>
					<?php else : ?>
						<label>
							<input type="checkbox" name="showcase_pages[]" value="<?php echo esc_attr( $showcase_key ); ?>" />
							<?php echo esc_html( $showcase_label ); ?>
						</label>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The demo pack a fresh owner most expects: the one for the first listing
	 * type they chose, so Restaurant gets restaurant listings, not a general set.
	 *
	 * @param string[] $selected_types Listing type slugs chosen in step 1.
	 * @return string A pack slug from wb_listora_get_demo_packs().
	 */
	private function default_demo_pack( array $selected_types ): string {
		$packs = wb_listora_get_demo_packs();
		foreach ( $selected_types as $slug ) {
			$pack = 'job' === $slug ? 'job-board' : $slug; // The only type slug that differs from its pack name.
			if ( in_array( $pack, $packs, true ) ) {
				return $pack;
			}
		}
		return 'general';
	}

	/**
	 * Render the demo content step.
	 *
	 * @param array $data Saved wizard data.
	 */
	private function render_step_demo( $data ) {
		$selected_pack = $data['demo_pack'] ?? $this->default_demo_pack( $data['selected_types'] ?? array() );
		// A re-run must not add sample listings to a live directory unless asked.
		$import = ! wb_listora_is_setup_complete();
		?>
		<h2><?php esc_html_e( 'Want some sample listings?', 'wb-listora' ); ?></h2>
		<p><?php esc_html_e( 'Choose a demo content pack to see how your directory looks with real content. Each pack includes sample listings with reviews and categories.', 'wb-listora' ); ?></p>

		<div class="listora-demo-packs">
			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="restaurant" <?php checked( 'restaurant', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="utensils"></i>
					<strong><?php esc_html_e( 'Restaurant Directory', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '20 restaurants with reviews, hours, and cuisines', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="job-board" <?php checked( 'job-board', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="briefcase"></i>
					<strong><?php esc_html_e( 'Job Board', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '20 job listings with salaries and skills', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="real-estate" <?php checked( 'real-estate', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="home"></i>
					<strong><?php esc_html_e( 'Real Estate', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '20 properties for sale and rent in NYC', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="hotel" <?php checked( 'hotel', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="bed"></i>
					<strong><?php esc_html_e( 'Hotel Directory', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '20 hotels from budget to luxury', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="general" <?php checked( 'general', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="layout-grid"></i>
					<strong><?php esc_html_e( 'General Directory', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '20 mixed listings: businesses, restaurants, hotels and homes', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="classified" <?php checked( 'classified', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="tag"></i>
					<strong><?php esc_html_e( 'Classifieds', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '8 used items and services for hire', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="education" <?php checked( 'education', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="graduation-cap"></i>
					<strong><?php esc_html_e( 'Education', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '6 schools, courses, and bootcamps', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="healthcare" <?php checked( 'healthcare', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="heart-pulse"></i>
					<strong><?php esc_html_e( 'Healthcare', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '6 clinics and doctors, ready for Google search results', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="place" <?php checked( 'place', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="map-pin"></i>
					<strong><?php esc_html_e( 'Places & Attractions', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '8 parks, museums, and tourist attractions', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack">
				<input type="radio" name="demo_pack" value="event" <?php checked( 'event', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="calendar"></i>
					<strong><?php esc_html_e( 'Events', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '8 upcoming concerts, conferences and workshops, dated from the day you import', 'wb-listora' ); ?></span>
				</div>
			</label>

			<label class="listora-demo-pack listora-demo-pack--all">
				<input type="radio" name="demo_pack" value="all" <?php checked( 'all', $selected_pack ); ?> />
				<div class="listora-demo-pack__card">
					<i data-lucide="layers"></i>
					<strong><?php esc_html_e( 'All packs', 'wb-listora' ); ?></strong>
					<span><?php esc_html_e( '100+ listings across all 10 listing types, with photos, reviews and services.', 'wb-listora' ); ?></span>
				</div>
			</label>
		</div>

		<div class="listora-wizard__import-options">
			<label class="listora-wizard__option-card">
				<input type="radio" name="import_demo" value="1" <?php checked( $import ); ?> />
				<div>
					<strong><?php esc_html_e( 'Import selected pack (recommended)', 'wb-listora' ); ?></strong>
				</div>
			</label>
			<label class="listora-wizard__option-card">
				<input type="radio" name="import_demo" value="0" <?php checked( ! $import ); ?> />
				<div>
					<span class="listora-wizard__option-card__desc"><?php esc_html_e( 'Skip demo content - I will add my own listings', 'wb-listora' ); ?></span>
				</div>
			</label>
		</div>
		<?php
	}

	/**
	 * Render the done step.
	 *
	 * @param array $data Saved wizard data.
	 */
	private function render_step_done( $data ) {
		// Finalize the moment the "Your directory is ready!" screen is reached:
		// the link CTAs on it (View Directory / Add Listing / Configure Settings)
		// bypass any form submit, and reaching this step means every real step is
		// done. Guarded to avoid a needless flush_rewrite_rules() on re-render.
		//
		// render() only reaches here inside an open session, so this finalizes a
		// first run AND a deliberate re-run. The session and step data are then
		// retired together, so a reload or replayed POST has nothing to apply.
		self::finalize_setup( $data );
		delete_option( 'wb_listora_setup_data' );
		delete_transient( self::finish_key() );
		self::close_session();

		$run_id   = isset( $data['demo_run_id'] ) ? \WBListora\ImportExport\Background_Import::sanitize_run_id( (string) $data['demo_run_id'] ) : '';
		$progress = '' !== $run_id ? \WBListora\ImportExport\Background_Import::get_progress( $run_id ) : null;
		?>
		<div class="listora-wizard__success">
			<svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
				<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>
			</svg>
			<?php
			// Say what is actually true: the copy follows the import, reassuring
			// while it runs and finished when nothing is left. "Importing" is the
			// run's real status, not the presence of a run id (the id outlives the
			// run). import-progress.js swaps to the ready wording when a live run
			// finishes. A failed import is not "ready".
			$importing      = is_array( $progress ) && empty( $progress['done'] );
			$import_failed  = is_array( $progress ) && 'failed' === $progress['status'];
			$ready_heading  = __( 'Your directory is ready!', 'wb-listora' );
			$failed_heading = __( 'Setup is saved, but the demo import did not finish', 'wb-listora' );
			$ready_subhead  = __( 'Everything is set up. Here\'s what you can do next:', 'wb-listora' );
			$failed_subhead = __( 'Some demo content could not be created. Your settings are saved - run the wizard again to retry the import, or add your own listings.', 'wb-listora' );
			?>
			<h2 data-listora-done-heading
				data-ready-text="<?php echo esc_attr( $ready_heading ); ?>"
				data-failed-text="<?php echo esc_attr( $failed_heading ); ?>">
				<?php
				if ( $importing ) {
					esc_html_e( 'Almost there - your demo content is importing', 'wb-listora' );
				} else {
					echo esc_html( $import_failed ? $failed_heading : $ready_heading );
				}
				?>
			</h2>
			<p data-listora-done-subhead
				data-ready-text="<?php echo esc_attr( $ready_subhead ); ?>"
				data-failed-text="<?php echo esc_attr( $failed_subhead ); ?>">
				<?php
				if ( $importing ) {
					esc_html_e( 'Setup is saved. Your listings are being created in the background - you can start exploring now and they will appear as they land.', 'wb-listora' );
				} else {
					echo esc_html( $import_failed ? $failed_subhead : $ready_subhead );
				}
				?>
			</p>

			<?php if ( is_array( $progress ) ) : ?>
				<?php $this->render_import_progress( $run_id ); ?>
			<?php endif; ?>

			<div class="listora-wizard__actions">
				<a href="<?php echo esc_url( wb_listora_get_directory_url() ); ?>" class="listora-btn wp-element-button listora-btn--primary" target="_blank">
					<?php esc_html_e( 'View Your Directory →', 'wb-listora' ); ?>
				</a>
				<a href="<?php echo esc_url( wb_listora_get_submit_url() ); ?>" class="listora-btn wp-element-button" target="_blank">
					<?php esc_html_e( 'Add Your First Listing', 'wb-listora' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=listora-settings' ) ); ?>" class="listora-btn wp-element-button">
					<?php esc_html_e( 'Configure Settings', 'wb-listora' ); ?>
				</a>
			</div>
		</div>

		<?php
		// Last step: offer to put the new pages in the theme's menu. Nothing changes without the click.
		$listora_unlinked = current_user_can( 'edit_theme_options' ) && ! get_user_meta( get_current_user_id(), Menu_Prompt::META_DISMISSED, true )
			? Menu_Prompt::unlinked_pages()
			: array();
		if ( $listora_unlinked ) :
			?>
			<div class="listora-card listora-wizard__menu-offer">
				<div class="listora-card__body">
					<?php Menu_Prompt::render_offer( $listora_unlinked, 'dashboard' ); ?>
				</div>
			</div>
		<?php endif; ?>

		<?php // render() already wraps every step in the wizard form (nonce, step=done); a form here would be dropped by the browser. ?>
		<div class="listora-wizard-done-form">
			<button type="submit" class="listora-btn wp-element-button"><?php esc_html_e( 'Go to Dashboard', 'wb-listora' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Render the background-import progress region and wire its polling script.
	 *
	 * The region is a token-styled card with an ARIA progressbar. A small
	 * vanilla-JS poller (enqueued, never inline) reads the REST progress
	 * endpoint and updates the bar until the run reports done/failed.
	 *
	 * @param string $run_id Background-import run identifier.
	 * @return void
	 */
	private function render_import_progress( $run_id ) {
		wp_enqueue_style(
			'listora-import-progress',
			WB_LISTORA_PLUGIN_URL . 'assets/css/admin/import-progress.css',
			array( 'listora-admin' ),
			WB_LISTORA_VERSION
		);
		wp_enqueue_script(
			'listora-import-progress',
			WB_LISTORA_PLUGIN_URL . 'build/admin/import-progress.js',
			array( 'wp-api-fetch', 'wp-i18n' ),
			WB_LISTORA_VERSION,
			true
		);
		// Wire this script's wp.i18n calls to our text domain; a wp-i18n
		// dependency alone does not load any translations.
		wp_set_script_translations(
			'listora-import-progress',
			'wb-listora',
			WB_LISTORA_PLUGIN_DIR . 'languages'
		);
		wp_localize_script(
			'listora-import-progress',
			'listoraImportProgress',
			array(
				'runId'    => $run_id,
				'endpoint' => '/' . WB_LISTORA_REST_NAMESPACE . '/import/progress/' . $run_id,
				'nonce'    => wp_create_nonce( 'wp_rest' ),
			)
		);
		?>
		<div class="listora-import-progress" data-run-id="<?php echo esc_attr( $run_id ); ?>">
			<p class="listora-import-progress__label">
				<i data-lucide="download-cloud" aria-hidden="true"></i>
				<span class="listora-import-progress__text"><?php esc_html_e( 'Importing demo content in the background…', 'wb-listora' ); ?></span>
			</p>
			<div
				class="listora-import-progress__track"
				role="progressbar"
				aria-valuemin="0"
				aria-valuemax="100"
				aria-valuenow="0"
				aria-label="<?php esc_attr_e( 'Demo import progress', 'wb-listora' ); ?>"
			>
				<div class="listora-import-progress__bar" style="width:0%"></div>
			</div>
			<p class="listora-import-progress__stats" aria-live="polite" hidden>
				<span class="listora-import-progress__count">0</span>
				<?php esc_html_e( 'items imported', 'wb-listora' ); ?>
			</p>
		</div>
		<?php
	}

	// ─── Actions ───

	/**
	 * Create directory pages with pre-configured blocks.
	 *
	 * The 3 essential pages (Directory, Add Listing, My Dashboard) are now
	 * created on activation via Activator::ensure_essential_pages() so a user
	 * who skips the wizard still gets them. We re-run that method here as a
	 * safety net in case settings were ever cleared, then create any
	 * type-specific pages picked in the wizard.
	 *
	 * @param array $data Wizard configuration data.
	 */
	private function create_pages( $data ) {
		// Belt-and-suspenders: idempotent re-run of the activation creator.
		\WBListora\Activator::ensure_essential_pages();

		// Showcase pages the owner ticked. `ensure()` adopts a page that
		// already carries the block and creates once per key, so this cannot
		// duplicate and cannot resurrect a page they deleted.
		foreach ( (array) ( $data['showcase_pages'] ?? array() ) as $showcase_key ) {
			if ( in_array( $showcase_key, array( 'categories', 'featured', 'calendar' ), true ) ) {
				wb_listora_ensure_page( $showcase_key );
			}
		}

		$selected_types = $data['selected_types'] ?? array( 'business' );

		// Type-specific landing pages — only ones the wizard owns.
		foreach ( $selected_types as $slug ) {
			$type = \WBListora\Core\Listing_Type_Registry::instance()->get( $slug );
			if ( ! $type ) {
				continue;
			}

			$existing = get_page_by_path( $slug );
			if ( $existing ) {
				continue;
			}

			wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_title'   => $type->get_name(),
					'post_name'    => $slug,
					'post_content' => '<!-- wp:listora/listing-search {"listingType":"' . esc_attr( $slug ) . "\"} /-->\n\n<!-- wp:listora/listing-grid {\"listingType\":\"" . esc_attr( $slug ) . '","columns":3} /-->',
					'post_status'  => 'publish',
					'post_author'  => get_current_user_id(),
				)
			);
		}
	}

	/**
	 * Queue demo content import from a selected pack over Action Scheduler.
	 *
	 * Supports the special pack value "all" which runs every available pack in
	 * sequence. Each pack is queued as a separate Action Scheduler unit (group
	 * `wb-listora`) by {@see \WBListora\ImportExport\Background_Import}, with a
	 * final index-rebuild job. Tiny single packs fall back to a synchronous
	 * run inside Background_Import, so the wizard always returns promptly. A
	 * pack that throws records an error on the run instead of white-screening.
	 *
	 * @param array $data Wizard configuration data.
	 * @return string The background-import run_id (poll the progress endpoint),
	 *                or '' if the import could not be queued.
	 */
	private function import_demo_content( $data ) {
		if ( ! class_exists( '\WBListora\ImportExport\Background_Import' ) ) {
			return '';
		}

		$allowed_packs = wb_listora_get_demo_packs();
		$pack          = sanitize_text_field( $data['demo_pack'] ?? 'general' );

		$packs_to_run = ( 'all' === $pack )
			? $allowed_packs
			: array( in_array( $pack, $allowed_packs, true ) ? $pack : 'general' );

		return \WBListora\ImportExport\Background_Import::queue_demo( $packs_to_run );
	}

	/**
	 * Whether any demo listing belongs to a listing type.
	 *
	 * @param int $term_id Listing type term ID.
	 * @return bool
	 */
	private static function has_demo_listings( int $term_id ): bool {
		return (bool) get_posts(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				'meta_key'    => '_listora_demo_content', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- setup only, one row.
				'tax_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- setup only, one row.
					array(
						'taxonomy' => 'listora_listing_type',
						'terms'    => $term_id,
					),
				),
			)
		);
	}

	/**
	 * Finalize setup — save settings and mark complete.
	 *
	 * Writes both the legacy `wb_listora_settings.setup_complete` flag (read
	 * by older code paths) and the new top-level `wb_listora_setup_complete`
	 * option (the single source of truth for plug-and-play menu hiding,
	 * activation-redirect skipping, and Health Check status).
	 *
	 * @param array $data Wizard configuration data.
	 */
	public static function finalize_setup( $data ) {
		$settings = get_option( 'wb_listora_settings', array() );

		// Only a run that reached the location step has these; blank stays blank.
		if ( isset( $data['country'] ) ) {
			$settings['default_country'] = (string) $data['country'];
			$settings['default_city']    = (string) ( $data['city'] ?? '' );
		}

		if ( empty( $data['is_global'] ) && self::is_position( $data['latitude'] ?? '', $data['longitude'] ?? '' ) ) {
			$settings['map_default_lat'] = (float) $data['latitude'];
			$settings['map_default_lng'] = (float) $data['longitude'];
		}

		// Only a run that reached the maps step picks a provider. A done screen
		// opened with no step data (e.g. `rerun=1&step=done` typed or
		// bookmarked) otherwise reset an owner's Google Maps back to OSM.
		if ( isset( $data['map_provider'] ) ) {
			$settings['map_provider'] = $data['map_provider'];
		} elseif ( ! isset( $settings['map_provider'] ) ) {
			$settings['map_provider'] = 'osm';
		}

		/*
		 * Only write a tile source the maps step submitted. That step prefills
		 * OpenStreetMap with a small-site note (the OSM Tile Usage Policy rules
		 * out heavy traffic), so the owner confirms it; a cleared field stays
		 * blank and the map says so.
		 */
		if ( '' !== trim( (string) ( $data['map_tile_url'] ?? '' ) ) ) {
			$settings['map_tile_url']         = $data['map_tile_url'];
			$settings['map_tile_attribution'] = (string) ( $data['map_tile_attribution'] ?? '' );
		}

		$settings['setup_complete'] = true;

		/*
		 * Persist the notification defaults the plugin already behaves by.
		 * Notifications::should_send() treats an unset event key as enabled, so
		 * this changes no behaviour, but the dashboard checklist needs the
		 * `notifications` key to exist. Only written when the owner has never
		 * touched the tab, so a re-run cannot re-enable an event they turned off.
		 */
		if ( ! isset( $settings['notifications'] ) ) {
			$settings['notifications'] = array(
				'listing_submitted'     => 1,
				'listing_pending_admin' => 1,
				'listing_approved'      => 1,
				'listing_reported'      => 1,
				'lead_received'         => 1,
				'listing_rejected'      => 1,
				'listing_expired'       => 1,
				'listing_expiring_soon' => 1,
				'listing_renewed'       => 1,
				'draft_reminder'        => 1,
				'review_received'       => 1,
				'review_pending'        => 1,
				'review_reply'          => 1,
				'review_helpful'        => 1,
				'review_reminder'       => 1,
				'claim_submitted'       => 1,
				'claim_approved'        => 1,
				'claim_rejected'        => 1,
			);
		}

		update_option( 'wb_listora_settings', $settings );

		// Apply the types chosen on the 'type' step: selected types become
		// active, everything else goes to draft. Only runs when the wizard
		// reached the type step, so a `step=done` re-run with no fresh data
		// cannot wipe an owner's later type changes.
		if ( ! empty( $data['selected_types'] ) ) {
			$selected = (array) $data['selected_types'];
			foreach ( \WBListora\Core\Listing_Type_Registry::instance()->get_all() as $type ) {
				$term = get_term_by( 'slug', $type->get_slug(), 'listora_listing_type' );
				if ( ! $term || is_wp_error( $term ) ) {
					continue;
				}
				$active = in_array( $type->get_slug(), $selected, true );
				update_term_meta( $term->term_id, '_listora_status', $active ? 'active' : 'draft' );
				// A demo pack imported during this run keeps its types visible. Look after the write: the import may
				// still be running in another request, and Demo_Seeder::ensure_type() runs again after each listing is saved, so
				// whichever finishes last sees the other and the type ends up active.
				if ( ! $active && ! empty( $data['import_demo'] ) && self::has_demo_listings( $term->term_id ) ) {
					update_term_meta( $term->term_id, '_listora_status', 'active' );
				}
			}
		}

		// New top-level option — the contract everything else (menu visibility,
		// activation redirect, health check) reads. Stored as the literal
		// string "1" to match the option-update style WP-CLI uses.
		update_option( 'wb_listora_setup_complete', '1' );

		flush_rewrite_rules();
	}
}
