<?php
/**
 * Listing Fields meta box — surfaces every type-defined field group in
 * wp-admin so site admins/editors can edit listings without leaving the
 * dashboard.
 *
 * One meta box per renderable field group on the post's type. Each reuses
 * `wb_listora_render_submission_field()` to render inputs; the save handler
 * sanitizes via each field's `get_sanitize_callback()` and persists through
 * `Meta_Handler::set_value()`.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

use WBListora\Core\Listing_Type_Registry;
use WBListora\Core\Meta_Handler;

defined( 'ABSPATH' ) || exit;

/**
 * Renders + saves type-driven field meta boxes on listora_listing edit screens.
 */
class Listing_Fields_Metabox {

	/**
	 * Nonce name used by the meta-box form.
	 */
	const NONCE_NAME = '_wb_listora_listing_fields_nonce';

	/**
	 * Nonce action used by the meta-box form.
	 */
	const NONCE_ACTION = 'wb_listora_listing_fields_metabox';

	/**
	 * Form key for the Features & Amenities checkbox grid.
	 */
	const FEATURES_FIELD = 'listora_features';

	/**
	 * POST key listing the field groups this screen actually rendered.
	 */
	const GROUPS_FIELD = 'listora_field_groups_rendered';

	/**
	 * Register WordPress hooks.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_listora_listing', array( __CLASS__, 'register_metaboxes' ) );
		// Before WordPress saves the listing itself: publishing is refused when a required field is empty
		// (Status_Manager), so the fields sent with it have to be stored by then.
		add_action( 'admin_action_editpost', array( __CLASS__, 'save_posted' ), 15 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'incomplete_notice' ) );
	}

	/**
	 * What a draft or pending listing still needs before it can be published, or ''.
	 *
	 * @since 2.3.0
	 *
	 * @param \WP_Post|null $post Listing on the edit screen.
	 * @return string
	 */
	public static function incomplete_text( $post ): string {
		if ( ! $post instanceof \WP_Post || 'listora_listing' !== $post->post_type || ! in_array( $post->post_status, array( 'draft', 'pending' ), true ) ) {
			return '';
		}
		return \WBListora\Workflow\Status_Manager::incomplete_message( (int) $post->ID );
	}

	/**
	 * Say it on the classic edit screen; the block editor shows it from listing-type-required.js.
	 *
	 * @return void
	 */
	public static function incomplete_notice(): void {
		$screen = get_current_screen();
		$text   = $screen && 'post' === $screen->base ? self::incomplete_text( get_post() ) : '';
		if ( '' !== $text ) {
			echo '<div class="notice listora-notice notice-warning"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Register one meta box per renderable field group on the post's listing type.
	 *
	 * @param \WP_Post $post Current post being edited.
	 */
	public static function register_metaboxes( $post ): void {
		if ( self::features_grid_enabled() ) {
			add_meta_box(
				'wb_listora_features',
				esc_html__( 'Features & Amenities', 'wb-listora' ),
				array( __CLASS__, 'render_features_metabox' ),
				'listora_listing',
				'normal',
				'default'
			);
		}

		$type = Listing_Type_Registry::instance()->get_for_post( (int) $post->ID );
		if ( ! $type ) {
			return;
		}
		$groups = $type->get_field_groups();
		if ( empty( $groups ) ) {
			return;
		}
		foreach ( $groups as $group ) {
			$fields = $group->get_fields();
			if ( empty( $fields ) ) {
				continue;
			}
			add_meta_box(
				'wb_listora_fields_' . $group->get_key(),
				esc_html( $group->get_label() ),
				array( __CLASS__, 'render_metabox' ),
				'listora_listing',
				'normal',
				'high',
				array( 'group' => $group )
			);
		}
	}

	/**
	 * Render a single field group meta box.
	 *
	 * @param \WP_Post                          $post WP_Post object.
	 * @param array{args?: array<string, mixed>} $box  Meta-box args; `args.group` is the Field_Group.
	 */
	public static function render_metabox( $post, $box ): void {
		$group = $box['args']['group'] ?? null;
		if ( ! $group ) {
			return;
		}

		self::emit_nonce();

		$post_id      = (int) $post->ID;
		$prefill_meta = Meta_Handler::get_all_values( $post_id );

		// Submission renderer lives in includes/ — load on demand.
		if ( ! function_exists( 'wb_listora_render_submission_field' ) ) {
			require_once \WB_LISTORA_PLUGIN_DIR . 'includes/submission-field-renderer.php';
		}

		echo '<input type="hidden" name="' . esc_attr( self::GROUPS_FIELD ) . '[]" value="' . esc_attr( $group->get_key() ) . '" />';
		echo '<div class="listora-admin-fields">';
		foreach ( $group->get_fields() as $field ) {
			// A field can opt out of this screen with Field::show_in_admin (default true).
			if ( ! self::is_shown_in_admin( $field ) ) {
				continue;
			}
			$key            = $field->get_key();
			$existing_value = $prefill_meta[ $key ] ?? null;
			wb_listora_render_submission_field( $field, $existing_value, $prefill_meta );
		}
		echo '</div>';
	}

	/**
	 * Save the fields the edit form sent.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public static function save_posted(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_post() checks the nonce and the capability.
		$post_id = isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;
		if ( 'listora_listing' === get_post_type( $post_id ) ) {
			self::save_post( $post_id );
		}
	}

	/**
	 * Save handler — iterates the post type's field groups and persists
	 * the submitted values through the canonical Meta_Handler.
	 *
	 * @param int $post_id Post ID being saved.
	 */
	public static function save_post( $post_id ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		self::save_features( (int) $post_id );

		// Before any field is sanitized: a moderator may keep files they did
		// not upload.
		wb_listora_keep_listing_media( (int) $post_id );

		$type = Listing_Type_Registry::instance()->get_for_post( (int) $post_id );
		if ( ! $type ) {
			return;
		}

		// Only groups whose meta box was on screen. The nonce is shared with the
		// Features box, which renders on post-new before a type is set; saving
		// then walked the new type's groups and wrote false to every checkbox
		// and toggle nobody was shown. Same when the type changes mid-edit.
		$rendered_groups = isset( $_POST[ self::GROUPS_FIELD ] ) ? array_map( 'sanitize_key', wp_unslash( (array) $_POST[ self::GROUPS_FIELD ] ) ) : array();

		foreach ( $type->get_field_groups() as $group ) {
			if ( ! in_array( sanitize_key( $group->get_key() ), $rendered_groups, true ) ) {
				continue;
			}
			foreach ( $group->get_fields() as $field ) {
				// A field this screen does not render must not be writable from
				// it either, or show_in_admin would hide the input while still
				// accepting a forged value for it.
				if ( ! self::is_shown_in_admin( $field ) ) {
					continue;
				}
				$key        = $field->get_key();
				$post_key   = 'meta_' . $key;
				$field_type = $field->get_type();

				// map_location needs no special case here. The renderer posts it as
				// ONE nested array under `meta_{key}` (`[address]`, `[lat]`, `[lng]`,
				// `[city]`, `[state]`, `[country]`, `[postal_code]`), and
				// Field::sanitize_map_location() — the field's own sanitize callback —
				// whitelists and sanitizes those children. It therefore flows through
				// the generic path below like every other field.
				//
				// Do not read seven FLAT keys here (meta_city, meta_region, meta_postal,
				// meta_latitude, …): no renderer emits them, so six are always missing and
				// the seventh - meta_address, an array - is (string)-cast to "Array". The
				// sanitizer refuses a scalar, so the composite lands as [] and every
				// wp-admin save silently erases the listing's address, coordinates and geo
				// row.

				// Gallery + social_links use specialized renderers (array inputs);
				// fall through to the field's own sanitize callback below.
				if ( ! array_key_exists( $post_key, $_POST ) ) {
					// Checkboxes report as missing when unchecked — persist false.
					if ( in_array( $field_type, array( 'checkbox', 'toggle' ), true ) ) {
						Meta_Handler::set_value( $post_id, $key, false );
					}
					continue;
				}

				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized via the field's own sanitize callback on the next line; nonce verified at the top of save_post().
				$raw_value = wp_unslash( $_POST[ $post_key ] );
				$sanitize  = $field->get_sanitize_callback();
				$value     = is_callable( $sanitize ) ? call_user_func( $sanitize, $raw_value ) : $raw_value;
				Meta_Handler::set_value( $post_id, $key, $value );
			}
		}
	}

	/**
	 * Emit the shared nonce once, whichever Listora meta box renders first.
	 *
	 * @return void
	 */
	private static function emit_nonce(): void {
		static $nonce_emitted = false;
		if ( ! $nonce_emitted ) {
			wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
			$nonce_emitted = true;
		}
	}

	/**
	 * Whether wp-admin edits features through the curated checkbox grid.
	 *
	 * The grid gives admins the same fixed vocabulary members pick from
	 * (narrowed by the type's allowlist), instead of WordPress's tag-style box
	 * where typing a name creates a new feature. Return false to restore the
	 * core panel.
	 *
	 * @since 1.8.0
	 *
	 * @return bool
	 */
	public static function features_grid_enabled(): bool {
		/**
		 * Filters whether the listing editor uses the Features checkbox grid.
		 *
		 * @since 1.8.0
		 *
		 * @param bool $enabled True (default) for the grid; false for the core token panel.
		 */
		return (bool) apply_filters( 'wb_listora_admin_features_checkbox_grid', true );
	}

	/**
	 * Features an admin may assign to this listing.
	 *
	 * The same set the submission form offers - every feature, narrowed by the
	 * listing type's allowlist - plus any feature already on the listing, so
	 * saving never silently drops one that predates an allowlist change.
	 *
	 * @param int $post_id Listing ID.
	 * @return \WP_Term[] Keyed by term ID.
	 */
	private static function feature_choices( int $post_id ): array {
		$type      = Listing_Type_Registry::instance()->get_for_post( $post_id );
		$type_slug = $type ? (string) $type->get_slug() : '';
		$choices   = array();

		$terms = wb_listora_get_terms_for_listing_type(
			'listora_listing_feature',
			$type_slug,
			array(
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		foreach ( (array) $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$choices[ (int) $term->term_id ] = $term;
			}
		}

		$assigned = wp_get_object_terms( $post_id, 'listora_listing_feature' );
		if ( ! is_wp_error( $assigned ) ) {
			foreach ( $assigned as $term ) {
				$choices[ (int) $term->term_id ] = $term;
			}
		}

		return $choices;
	}

	/**
	 * Render the Features & Amenities checkbox grid.
	 *
	 * @param \WP_Post $post Listing being edited.
	 * @return void
	 */
	public static function render_features_metabox( $post ): void {
		self::emit_nonce();

		$choices  = self::feature_choices( (int) $post->ID );
		$assigned = wp_get_object_terms( (int) $post->ID, 'listora_listing_feature', array( 'fields' => 'ids' ) );
		$assigned = is_wp_error( $assigned ) ? array() : array_map( 'intval', $assigned );

		// Marks the grid as submitted, so unticking every box clears the terms.
		echo '<input type="hidden" name="' . esc_attr( self::FEATURES_FIELD ) . '_present" value="1" />';

		if ( empty( $choices ) ) {
			echo '<p class="listora-admin-features__empty">' . esc_html__( 'No features are available for this listing type yet.', 'wb-listora' );
			if ( current_user_can( 'manage_listora_types' ) ) {
				echo ' <a href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=listora_listing_feature&post_type=listora_listing' ) ) . '">' . esc_html__( 'Add features', 'wb-listora' ) . '</a>';
			}
			echo '</p>';
			return;
		}

		echo '<ul class="listora-admin-features" role="group" aria-label="' . esc_attr__( 'Features & Amenities', 'wb-listora' ) . '">';
		foreach ( $choices as $term_id => $term ) {
			printf(
				'<li><label class="listora-admin-features__item"><input type="checkbox" name="%1$s[]" value="%2$d" %3$s /> <span>%4$s</span></label></li>',
				esc_attr( self::FEATURES_FIELD ),
				(int) $term_id,
				checked( in_array( (int) $term_id, $assigned, true ), true, false ),
				esc_html( $term->name )
			);
		}
		echo '</ul>';
	}

	/**
	 * Persist the Features grid.
	 *
	 * Only IDs the grid could have rendered are accepted, so a forged ID - a
	 * feature outside the type's allowlist, or no feature at all - is dropped
	 * rather than assigned. Nonce and capability are checked by save_post().
	 *
	 * @param int $post_id Listing ID.
	 * @return void
	 */
	private static function save_features( int $post_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified at the top of save_post().
		if ( ! self::features_grid_enabled() || empty( $_POST[ self::FEATURES_FIELD . '_present' ] ) ) {
			return;
		}

		$posted = isset( $_POST[ self::FEATURES_FIELD ] ) ? array_map( 'absint', (array) wp_unslash( $_POST[ self::FEATURES_FIELD ] ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$ids = array_values( array_intersect( array_unique( $posted ), array_keys( self::feature_choices( $post_id ) ) ) );

		wp_set_object_terms( $post_id, $ids, 'listora_listing_feature' );
	}

	/**
	 * Whether a field should appear on (and be writable from) the edit screen.
	 *
	 * @param \WBListora\Core\Field $field Field to test.
	 * @return bool
	 */
	private static function is_shown_in_admin( $field ): bool {
		$show = $field->get( 'show_in_admin' );

		// Absent means "not opted out" — the property defaults to true.
		return null === $show ? true : (bool) $show;
	}

	/**
	 * Enqueue admin styles + the WP media frame on the listing edit screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'listora_listing' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_media();

		// The field groups are meta boxes, which the block editor tucks into a
		// collapsed drawer at the foot of the screen. Open it by default at about
		// half the screen. setDefaults() only applies until a user makes their own
		// choice, and only runs on listing screens.
		wp_add_inline_script(
			'wp-edit-post',
			'wp.domReady(function(){if(wp.data&&wp.data.dispatch("core/preferences")){wp.data.dispatch("core/preferences").setDefaults("core/edit-post",{metaBoxesMainIsOpen:true,metaBoxesMainOpenHeight:Math.max(320,Math.round(window.innerHeight*0.5))});}});'
		);

		wp_enqueue_style(
			'wb-listora-admin-fields',
			\WB_LISTORA_PLUGIN_URL . 'assets/css/admin/listing-fields-metabox.css',
			array(),
			\WB_LISTORA_VERSION
		);

		// The field renderer's media controls are Interactivity API bindings and
		// wp-admin never loads that store, so this binds wp.media to the same
		// markup.
		wp_enqueue_script(
			'wb-listora-admin-media-fields',
			\WB_LISTORA_PLUGIN_URL . 'assets/js/admin/listing-media-fields.js',
			array( 'jquery' ),
			\WB_LISTORA_VERSION,
			true
		);
		wp_localize_script(
			'wb-listora-admin-media-fields',
			'wbListoraMediaFields',
			array(
				'selectFile'    => __( 'Select image', 'wb-listora' ),
				'selectGallery' => __( 'Add photos', 'wb-listora' ),
				'useSelection'  => __( 'Use selection', 'wb-listora' ),
				'removeImage'   => __( 'Remove gallery image', 'wb-listora' ),
			)
		);

		// Features are edited in the checkbox grid; the block editor's own
		// token panel would let an admin type new features into existence.
		if ( self::features_grid_enabled() && wp_script_is( 'wp-edit-post', 'registered' ) ) {
			wp_add_inline_script(
				'wp-edit-post',
				"wp.domReady(function(){var d=wp.data.dispatch('core/editor');(d&&d.removeEditorPanel?d:wp.data.dispatch('core/edit-post')).removeEditorPanel('taxonomy-panel-listora_listing_feature');});"
			);
		}

		self::enqueue_map_picker_assets();
		self::enqueue_hours_builder_assets();
		self::enqueue_built( 'listing-conditions' );
	}

	/**
	 * Enqueue one of our built admin scripts (src/admin/).
	 *
	 * @since 2.3.1
	 *
	 * @param string $name File name without extension.
	 */
	private static function enqueue_built( string $name ): void {
		$file  = \WB_LISTORA_PLUGIN_DIR . "build/admin/{$name}.asset.php";
		$asset = file_exists( $file ) ? require $file : array(
			'dependencies' => array(),
			'version'      => \WB_LISTORA_VERSION,
		);
		wp_enqueue_script( "wb-listora-{$name}", \WB_LISTORA_PLUGIN_URL . "build/admin/{$name}.js", $asset['dependencies'], $asset['version'], true );
	}

	/**
	 * The business-hours builder for the wp-admin listing editor.
	 *
	 * A `business_hours` field prints the same builder the Add Listing wizard
	 * does (`+ Add another time`, Open 24 hours, Closed). The wizard's view
	 * module drives it on the frontend; this classic script starts the same
	 * builder here, or those controls do nothing in wp-admin.
	 *
	 * @since 2.1.0
	 *
	 * @return void
	 */
	public static function enqueue_hours_builder_assets(): void {
		$asset_file = \WB_LISTORA_PLUGIN_DIR . 'build/admin/listing-hours-builder.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array(),
				'version'      => \WB_LISTORA_VERSION,
			);

		wp_enqueue_script(
			'listora-admin-hours-builder',
			\WB_LISTORA_PLUGIN_URL . 'build/admin/listing-hours-builder.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);
	}

	/**
	 * Enqueue the location map picker for the listing editor.
	 *
	 * A `map_location` field prints the same `.listora-submission__map-picker`
	 * div the Add Listing wizard uses, which only becomes a map when Leaflet and
	 * the picker initialiser are both loaded. The submission block stylesheet
	 * (its `height: 250px` rule) is enqueued explicitly rather than relying on
	 * the block editor loading every block stylesheet.
	 *
	 * @since 1.6.0
	 *
	 * @return void
	 */
	public static function enqueue_map_picker_assets(): void {
		\WBListora\Assets::enqueue_leaflet();

		// Picker sizing lives in the submission block's stylesheet. Registered
		// by block.json; enqueue it rather than duplicating the rules here.
		if ( wp_style_is( 'listora-listing-submission-style', 'registered' ) ) {
			wp_enqueue_style( 'listora-listing-submission-style' );
		}

		$asset_file = \WB_LISTORA_PLUGIN_DIR . 'build/admin/listing-map-picker.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array(),
				'version'      => \WB_LISTORA_VERSION,
			);

		wp_enqueue_script(
			'listora-admin-map-picker',
			\WB_LISTORA_PLUGIN_URL . 'build/admin/listing-map-picker.js',
			array_merge( $asset['dependencies'], array( 'leaflet' ) ),
			$asset['version'],
			true
		);
	}
}
