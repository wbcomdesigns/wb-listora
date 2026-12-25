<?php
/**
 * Taxonomy Fields — adds icon, image, and color fields to taxonomy term forms.
 *
 * @package WBListora\Admin
 */

namespace WBListora\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Custom fields for listing category and feature taxonomies.
 */
class Taxonomy_Fields {

	/**
	 * Nonce action name.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'listora_term_meta';

	/**
	 * Nonce field name.
	 *
	 * @var string
	 */
	const NONCE_NAME = '_listora_term_meta_nonce';

	/**
	 * Neutral swatch a colour input shows when the category has no colour of
	 * its own (a colour input cannot be empty). Never saved.
	 */
	const UNSET_SWATCH = '#94a3b8';

	/**
	 * Register hooks for taxonomy form fields, saving, columns, and assets.
	 */
	public function __construct() {
		// Category form fields.
		add_action( 'listora_listing_cat_add_form_fields', array( $this, 'category_add_fields' ) );
		add_action( 'listora_listing_cat_edit_form_fields', array( $this, 'category_edit_fields' ), 10, 1 );
		add_action( 'created_listora_listing_cat', array( $this, 'save_category_fields' ), 10, 1 );
		add_action( 'edited_listora_listing_cat', array( $this, 'save_category_fields' ), 10, 1 );

		// Feature form fields.
		add_action( 'listora_listing_feature_add_form_fields', array( $this, 'feature_add_fields' ) );
		add_action( 'listora_listing_feature_edit_form_fields', array( $this, 'feature_edit_fields' ), 10, 1 );
		add_action( 'created_listora_listing_feature', array( $this, 'save_feature_fields' ), 10, 1 );
		add_action( 'edited_listora_listing_feature', array( $this, 'save_feature_fields' ), 10, 1 );

		// Category custom columns.
		add_filter( 'manage_edit-listora_listing_cat_columns', array( $this, 'category_columns' ) );
		add_filter( 'manage_listora_listing_cat_custom_column', array( $this, 'category_column_content' ), 10, 3 );

		// Feature custom columns.
		add_filter( 'manage_edit-listora_listing_feature_columns', array( $this, 'feature_columns' ) );
		add_filter( 'manage_listora_listing_feature_custom_column', array( $this, 'feature_column_content' ), 10, 3 );

		// Which listing types use each category / feature, and a views row to
		// narrow the list to one type. Read from the types' own allow-lists;
		// nothing new is stored on the terms.
		foreach ( array( 'listora_listing_cat', 'listora_listing_feature' ) as $taxonomy ) {
			add_filter( "views_edit-{$taxonomy}", array( $this, 'type_views' ) );
		}
		add_filter( 'get_terms_args', array( $this, 'scope_to_type' ), 10, 2 );
		add_filter( 'default_hidden_columns', array( $this, 'default_hidden_columns' ), 10, 2 );

		// Enqueue assets on taxonomy screens.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Listing types that allow each term: term ID => type names.
	 *
	 * @param string $taxonomy listora_listing_cat or listora_listing_feature.
	 * @return array<int, string[]>
	 */
	private static function types_by_term( $taxonomy ) {
		static $maps = array();
		if ( isset( $maps[ $taxonomy ] ) ) {
			return $maps[ $taxonomy ];
		}
		$maps[ $taxonomy ] = array();
		foreach ( self::types() as $type ) {
			foreach ( self::allowed( $type, $taxonomy ) as $term_id ) {
				$maps[ $taxonomy ][ (int) $term_id ][] = $type->get_name();
			}
		}
		return $maps[ $taxonomy ];
	}

	/**
	 * Every listing type.
	 *
	 * @return \WBListora\Core\Listing_Type[]
	 */
	private static function types() {
		$registry = \WBListora\Core\Listing_Type_Registry::instance();
		$registry->init();
		return $registry->get_all();
	}

	/**
	 * A type's allowed term IDs in one taxonomy.
	 *
	 * @param \WBListora\Core\Listing_Type $type     Listing type.
	 * @param string                        $taxonomy Taxonomy.
	 * @return int[]
	 */
	private static function allowed( $type, $taxonomy ) {
		// Allowing a parent category allows its children too.
		$ids = 'listora_listing_cat' === $taxonomy ? wb_listora_expand_category_ids_with_descendants( $type->get_allowed_categories() ) : $type->get_allowed_features();
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The listing type the list is narrowed to, if any.
	 *
	 * @return string Type slug, or ''.
	 */
	private static function current_type() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		return isset( $_GET['listora_type'] ) ? sanitize_key( wp_unslash( $_GET['listora_type'] ) ) : '';
	}

	/**
	 * Views row: All types, then one link per listing type with its count.
	 *
	 * @param array<mixed> $views Existing views.
	 * @return array<mixed>
	 */
	public function type_views( $views ) {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return $views;
		}
		$taxonomy = $screen->taxonomy;
		$existing = array_flip(
			array_map(
				'intval',
				(array) get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
						'fields'     => 'ids',
					)
				)
			)
		);
		$base     = remove_query_arg( array( 'listora_type', 'paged' ) );
		$current  = self::current_type();

		$views['listora_all'] = '<a href="' . esc_url( $base ) . '"' . ( '' === $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html__( 'All types', 'wb-listora' ) . '</a>';
		foreach ( self::types() as $type ) {
			// Count only terms that still exist; a deleted term can linger in
			// a type's allow-list.
			$count = count( array_intersect_key( array_flip( self::allowed( $type, $taxonomy ) ), $existing ) );
			$slug  = $type->get_slug();

			$views[ 'listora_type_' . $slug ] = '<a href="' . esc_url( add_query_arg( 'listora_type', $slug, $base ) ) . '"' . ( $slug === $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $type->get_name() ) . ' <span class="count">(' . esc_html( number_format_i18n( $count ) ) . ')</span></a>';
		}
		return $views;
	}

	/**
	 * Narrow the term list to the chosen listing type's terms.
	 *
	 * @param array<mixed>    $args       get_terms() args.
	 * @param string[] $taxonomies Taxonomies queried.
	 * @return array<mixed>
	 */
	public function scope_to_type( $args, $taxonomies ) {
		$slug = self::current_type();
		if ( '' === $slug || ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
			return $args;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'edit-tags' !== $screen->base || array( $screen->taxonomy ) !== array_values( (array) $taxonomies ) || ( ! empty( $args['fields'] ) && 'all' !== $args['fields'] && 'count' !== $args['fields'] ) ) {
			return $args;
		}
		foreach ( self::types() as $type ) {
			if ( $type->get_slug() === $slug ) {
				$ids             = self::allowed( $type, $screen->taxonomy );
				$args['include'] = $ids ? $ids : array( 0 );
				// Children would otherwise be shown only under a parent that
				// may not belong to this type.
				$args['parent'] = '';
				break;
			}
		}
		return $args;
	}

	/**
	 * Hide the rarely used columns by default, so Name gets the width.
	 * Screen Options brings them back.
	 *
	 * @param string[]   $hidden Hidden column keys.
	 * @param \WP_Screen $screen Screen.
	 * @return string[]
	 */
	public function default_hidden_columns( $hidden, $screen ) {
		if ( 'edit-listora_listing_cat' === $screen->id ) {
			return array_merge( (array) $hidden, array( 'description', 'slug', 'listora_image' ) );
		}
		if ( 'edit-listora_listing_feature' === $screen->id ) {
			return array_merge( (array) $hidden, array( 'description', 'slug' ) );
		}
		return $hidden;
	}

	/**
	 * The Types column: which listing types use this term.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term ID.
	 * @return string Escaped HTML.
	 */
	private static function types_cell( $taxonomy, $term_id ) {
		$names = self::types_by_term( $taxonomy )[ (int) $term_id ] ?? array();
		return $names ? esc_html( implode( ', ', $names ) ) : '<span class="listora-muted">' . esc_html__( 'None', 'wb-listora' ) . '</span>';
	}

	/**
	 * Check if the current screen is a Listora taxonomy screen.
	 *
	 * @return bool
	 */
	private function is_taxonomy_screen() {
		$screen = get_current_screen();

		if ( ! $screen ) {
			return false;
		}

		return in_array( $screen->taxonomy, array( 'listora_listing_cat', 'listora_listing_feature' ), true );
	}

	/**
	 * Enqueue media uploader and taxonomy field scripts on taxonomy screens.
	 */
	public function enqueue_assets() {
		if ( ! $this->is_taxonomy_screen() ) {
			return;
		}

		wp_enqueue_media();

		wp_enqueue_script(
			'lucide',
			WB_LISTORA_PLUGIN_URL . 'assets/js/vendor/lucide.min.js',
			array(),
			'0.460.0',
			true
		);

		wp_enqueue_script(
			'listora-taxonomy-fields',
			WB_LISTORA_PLUGIN_URL . 'assets/js/admin/taxonomy-fields.js',
			array( 'jquery', 'wp-media-utils', 'lucide', wb_listora_enqueue_plural_script() ),
			WB_LISTORA_VERSION,
			true
		);

		/*
		 * The picker offers exactly what the frontend renderer can draw.
		 *
		 * It used to enumerate the whole Lucide set from `window.lucide.icons`
		 * — 1,700+ names — while `Lucide_Icons::render()` knew 42, so most
		 * pickable icons rendered as an empty string on the frontend with no
		 * error and no fallback. Publishing the renderer's own list removes the
		 * possibility of choosing an icon that will not draw.
		 */
		wp_localize_script(
			'listora-taxonomy-fields',
			'listoraIconChoices',
			function_exists( 'wb_listora_get_icon_choices' ) ? wb_listora_get_icon_choices() : array()
		);
		wp_localize_script(
			'listora-taxonomy-fields',
			'listoraTaxonomyFieldsI18n',
			array(
				/* translators: %s: number of icons not shown yet */
				'showMore' => wb_listora_js_plural( _n_noop( 'Show more (%s remaining)', 'Show more (%s remaining)', 'wb-listora' ) ),
			)
		);

		wp_add_inline_style( 'wp-admin', $this->get_icon_picker_css() );
	}

	/**
	 * Return CSS for the icon picker component.
	 *
	 * @return string
	 */
	private function get_icon_picker_css() {
		return '
.listora-icon-picker { position: relative; }
.listora-icon-picker__selected {
	display: flex;
	align-items: center;
	gap: 8px;
}
.listora-icon-picker__preview {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	width: 40px;
	height: 40px;
	border: 1px solid #ddd;
	border-radius: 6px;
	background: #f9f9f9;
}
.listora-icon-picker__preview svg {
	width: 24px;
	height: 24px;
	stroke-width: 1.75;
}
.listora-icon-picker__preview:empty {
	display: none;
}
.listora-icon-picker__dropdown {
	margin-top: 8px;
	padding: 12px;
	border: 1px solid #ddd;
	border-radius: 8px;
	background: #fff;
	max-height: 320px;
	overflow-y: auto;
	box-shadow: 0 4px 12px rgba(0,0,0,0.08);
}
.listora-icon-picker__search {
	width: 100%;
	margin-bottom: 8px;
	padding: 8px 12px;
}
.listora-icon-picker__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
	gap: 4px;
}
.listora-icon-picker__item {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 4px;
	padding: 8px 4px;
	border: 1px solid transparent;
	border-radius: 6px;
	cursor: pointer;
	font-size: 10px;
	color: #666;
	text-align: center;
	background: none;
	line-height: 1.2;
}
.listora-icon-picker__item:hover {
	background: #f0f0f0;
	border-color: #ddd;
}
.listora-icon-picker__item.is-selected {
	background: #e8f0fe;
	border-color: #2271b1;
	color: #2271b1;
}
.listora-icon-picker__item svg {
	width: 22px;
	height: 22px;
	stroke-width: 1.75;
}
.listora-icon-picker__item-name {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
	max-width: 100%;
}
.listora-icon-picker__more {
	grid-column: 1 / -1;
	padding: 8px;
	text-align: center;
	background: none;
	border: 1px dashed #ddd;
	border-radius: 6px;
	cursor: pointer;
	color: #2271b1;
	font-size: 12px;
}
.listora-icon-picker__more:hover {
	background: #f0f6fc;
	border-color: #2271b1;
}
@media screen and (max-width: 640px) {
	.listora-icon-picker__grid {
		grid-template-columns: repeat(auto-fill, minmax(60px, 1fr));
	}
	.listora-icon-picker__dropdown {
		max-height: 260px;
	}
}
';
	}

	/**
	 * Render category fields on the "Add New" term form.
	 */
	public function category_add_fields() {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		self::viewed_type_field();
		?>
		<div class="form-field">
			<label><?php esc_html_e( 'Icon', 'wb-listora' ); ?></label>
			<div class="listora-icon-picker" data-listora-icon-picker>
				<div class="listora-icon-picker__selected">
					<span class="listora-icon-picker__preview"></span>
					<button type="button" class="button listora-icon-picker__toggle wp-element-button"><?php esc_html_e( 'Select Icon', 'wb-listora' ); ?></button>
					<button type="button" class="button listora-icon-picker__clear wp-element-button is-hidden"><?php esc_html_e( 'Clear', 'wb-listora' ); ?></button>
				</div>
				<input type="hidden" name="listora_icon" id="listora-icon" value="" />
				<div class="listora-icon-picker__dropdown is-hidden">
					<input type="text" class="listora-icon-picker__search" placeholder="<?php esc_attr_e( 'Search icons...', 'wb-listora' ); ?>" />
					<div class="listora-icon-picker__grid"></div>
				</div>
			</div>
			<p class="description"><?php esc_html_e( 'Choose a Lucide icon for this category.', 'wb-listora' ); ?></p>
		</div>

		<div class="form-field">
			<label for="listora-image"><?php esc_html_e( 'Image', 'wb-listora' ); ?></label>
			<input type="hidden" name="listora_image" id="listora-image" value="" />
			<div id="listora-image-preview"></div>
			<button type="button" class="button listora-upload-image wp-element-button"><?php esc_html_e( 'Select Image', 'wb-listora' ); ?></button>
			<button type="button" class="button listora-remove-image wp-element-button is-hidden"><?php esc_html_e( 'Remove Image', 'wb-listora' ); ?></button>
			<p class="description"><?php esc_html_e( 'Shown on this category\'s tile in Browse Categories.', 'wb-listora' ); ?></p>
		</div>

		<div class="form-field">
			<label for="listora-color"><?php esc_html_e( 'Color', 'wb-listora' ); ?></label>
			<?php self::render_color_input( '' ); ?>
		</div>
		<?php
	}

	/**
	 * The category colour control: a picker plus Clear, like the icon picker.
	 *
	 * A colour input cannot be empty, so it carries no name; the hidden input
	 * holds the stored value (empty means "take the listing type's colour"), and
	 * taxonomy-fields.js copies a chosen colour into it.
	 *
	 * @param string $color Stored hex colour, or '' when none is set.
	 * @return void
	 */
	private static function render_color_input( string $color ): void {
		?>
		<input type="hidden" name="listora_color" id="listora-color-value" value="<?php echo esc_attr( $color ); ?>" />
		<input type="color" id="listora-color" class="listora-color-input<?php echo $color ? '' : ' is-unset'; ?>" value="<?php echo esc_attr( $color ? $color : self::UNSET_SWATCH ); ?>" data-unset="<?php echo esc_attr( self::UNSET_SWATCH ); ?>" aria-describedby="listora-color-status" />
		<span id="listora-color-status" class="listora-color-status<?php echo $color ? ' is-hidden' : ''; ?>"><?php esc_html_e( 'Not set: uses the listing type\'s colour', 'wb-listora' ); ?></span>
		<button type="button" class="button listora-clear-color wp-element-button<?php echo $color ? '' : ' is-hidden'; ?>"><?php esc_html_e( 'Use the type\'s colour', 'wb-listora' ); ?></button>
		<p class="description"><?php esc_html_e( 'Accent colour for this category. Leave it unset to take the listing type\'s colour.', 'wb-listora' ); ?></p>
		<?php
	}

	/**
	 * Render category fields on the "Edit" term form.
	 *
	 * @param \WP_Term $term The term being edited.
	 */
	public function category_edit_fields( $term ) {
		$icon     = get_term_meta( $term->term_id, '_listora_icon', true );
		$image_id = (int) get_term_meta( $term->term_id, '_listora_image', true );
		$color    = get_term_meta( $term->term_id, '_listora_color', true );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<tr class="form-field">
			<th scope="row"><label><?php esc_html_e( 'Icon', 'wb-listora' ); ?></label></th>
			<td>
				<div class="listora-icon-picker" data-listora-icon-picker>
					<div class="listora-icon-picker__selected">
						<span class="listora-icon-picker__preview"></span>
						<button type="button" class="button listora-icon-picker__toggle wp-element-button"><?php esc_html_e( 'Select Icon', 'wb-listora' ); ?></button>
						<button type="button" class="button listora-icon-picker__clear wp-element-button<?php echo $icon ? '' : ' is-hidden'; ?>"><?php esc_html_e( 'Clear', 'wb-listora' ); ?></button>
					</div>
					<input type="hidden" name="listora_icon" id="listora-icon" value="<?php echo esc_attr( $icon ); ?>" />
					<div class="listora-icon-picker__dropdown is-hidden">
						<input type="text" class="listora-icon-picker__search" placeholder="<?php esc_attr_e( 'Search icons...', 'wb-listora' ); ?>" />
						<div class="listora-icon-picker__grid"></div>
					</div>
				</div>
				<p class="description"><?php esc_html_e( 'Choose a Lucide icon for this category.', 'wb-listora' ); ?></p>
			</td>
		</tr>

		<tr class="form-field">
			<th scope="row"><label for="listora-image"><?php esc_html_e( 'Image', 'wb-listora' ); ?></label></th>
			<td>
				<input type="hidden" name="listora_image" id="listora-image" value="<?php echo esc_attr( $image_id ); ?>" />
				<div id="listora-image-preview">
					<?php if ( $image_id ) : ?>
						<?php echo wp_get_attachment_image( $image_id, 'thumbnail' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() returns pre-escaped HTML. ?>
					<?php endif; ?>
				</div>
				<button type="button" class="button listora-upload-image wp-element-button"><?php esc_html_e( 'Select Image', 'wb-listora' ); ?></button>
				<button type="button" class="button listora-remove-image wp-element-button<?php echo $image_id ? '' : ' is-hidden'; ?>"><?php esc_html_e( 'Remove Image', 'wb-listora' ); ?></button>
				<p class="description"><?php esc_html_e( 'Shown on this category\'s tile in Browse Categories.', 'wb-listora' ); ?></p>
			</td>
		</tr>

		<tr class="form-field">
			<th scope="row"><label for="listora-color"><?php esc_html_e( 'Color', 'wb-listora' ); ?></label></th>
			<td>
				<?php self::render_color_input( (string) $color ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save category term meta fields.
	 *
	 * @param int $term_id The term ID.
	 */
	public function save_category_fields( $term_id ) {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}

		self::save_posted_look( (int) $term_id );
		self::add_to_viewed_type( (int) $term_id, 'listora_listing_cat' );
	}

	/**
	 * A category or feature added while the list shows one listing type belongs to that type.
	 *
	 * @param int    $term_id  New term.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	private static function add_to_viewed_type( int $term_id, string $taxonomy ): void {
		if ( empty( $_POST['listora_add_to_type'] ) || ! doing_action( 'created_' . $taxonomy ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- both callers verify it.
			return;
		}
		$slug = sanitize_key( wp_unslash( $_POST['listora_add_to_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- both callers verify it.
		$type = \WBListora\Core\Listing_Type_Registry::instance()->get( $slug );
		$row  = get_term_by( 'slug', $slug, 'listora_listing_type' );
		if ( ! $type || ! $row || in_array( $term_id, self::allowed( $type, $taxonomy ), true ) ) {
			return; // A child of an allowed parent already belongs to the type.
		}
		$is_cat = 'listora_listing_cat' === $taxonomy;
		$stored = $is_cat ? $type->get_allowed_categories() : $type->get_allowed_features();
		if ( ! $is_cat && ! $stored ) {
			return; // No list of features means the type offers them all.
		}
		update_term_meta( $row->term_id, $is_cat ? '_listora_allowed_categories' : '_listora_allowed_features', array_values( array_unique( array_map( 'intval', array_merge( $stored, array( $term_id ) ) ) ) ) );
		\WBListora\Core\Listing_Type_Registry::instance()->flush();
	}

	/**
	 * On the Add form of one type's list: say, and send, which type the new row goes to.
	 *
	 * @return void
	 */
	private static function viewed_type_field(): void {
		$type = \WBListora\Core\Listing_Type_Registry::instance()->get( self::current_type() );
		if ( ! $type ) {
			return;
		}
		echo '<input type="hidden" name="listora_add_to_type" value="' . esc_attr( $type->get_slug() ) . '" />';
		/* translators: %s: listing type name. */
		echo '<p class="description">' . esc_html( sprintf( __( 'It is added to %s, the listing type you are viewing.', 'wb-listora' ), $type->get_name() ) ) . '</p>';
	}

	/**
	 * Save the icon, picture and colour the form sent.
	 *
	 * @param int $term_id Term.
	 * @return void
	 */
	private static function save_posted_look( int $term_id ): void {
		$look = array();
		foreach ( array( 'icon', 'image', 'color' ) as $part ) {
			if ( isset( $_POST[ 'listora_' . $part ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- both callers verify it.
				$look[ $part ] = sanitize_text_field( wp_unslash( $_POST[ 'listora_' . $part ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- both callers verify it.
			}
		}
		self::save_look( $term_id, $look );
	}

	/**
	 * Save how a category or feature looks. The screen and the API share it.
	 *
	 * @since 2.3.0
	 *
	 * @param int                  $term_id Term.
	 * @param array<string, mixed> $look    icon (name), image (attachment ID), color (hex). Only what is given changes; empty clears it.
	 * @return void
	 */
	public static function save_look( int $term_id, array $look ): void {
		if ( isset( $look['icon'] ) ) {
			update_term_meta( $term_id, '_listora_icon', sanitize_text_field( (string) $look['icon'] ) );
		}
		$clean = array();
		if ( isset( $look['image'] ) ) {
			$clean['_listora_image'] = absint( $look['image'] );
		}
		if ( isset( $look['color'] ) ) {
			$clean['_listora_color'] = sanitize_hex_color( (string) $look['color'] );
		}
		foreach ( $clean as $key => $value ) {
			if ( $value ) {
				update_term_meta( $term_id, $key, $value );
			} else {
				delete_term_meta( $term_id, $key );
			}
		}
	}

	/**
	 * Render feature fields on the "Add New" term form.
	 */
	public function feature_add_fields() {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		self::viewed_type_field();
		?>
		<div class="form-field">
			<label><?php esc_html_e( 'Icon', 'wb-listora' ); ?></label>
			<div class="listora-icon-picker" data-listora-icon-picker>
				<div class="listora-icon-picker__selected">
					<span class="listora-icon-picker__preview"></span>
					<button type="button" class="button listora-icon-picker__toggle wp-element-button"><?php esc_html_e( 'Select Icon', 'wb-listora' ); ?></button>
					<button type="button" class="button listora-icon-picker__clear wp-element-button is-hidden"><?php esc_html_e( 'Clear', 'wb-listora' ); ?></button>
				</div>
				<input type="hidden" name="listora_icon" id="listora-icon" value="" />
				<div class="listora-icon-picker__dropdown is-hidden">
					<input type="text" class="listora-icon-picker__search" placeholder="<?php esc_attr_e( 'Search icons...', 'wb-listora' ); ?>" />
					<div class="listora-icon-picker__grid"></div>
				</div>
			</div>
			<p class="description"><?php esc_html_e( 'Choose a Lucide icon for this feature.', 'wb-listora' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render feature fields on the "Edit" term form.
	 *
	 * @param \WP_Term $term The term being edited.
	 */
	public function feature_edit_fields( $term ) {
		$icon = get_term_meta( $term->term_id, '_listora_icon', true );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
		?>
		<tr class="form-field">
			<th scope="row"><label><?php esc_html_e( 'Icon', 'wb-listora' ); ?></label></th>
			<td>
				<div class="listora-icon-picker" data-listora-icon-picker>
					<div class="listora-icon-picker__selected">
						<span class="listora-icon-picker__preview"></span>
						<button type="button" class="button listora-icon-picker__toggle wp-element-button"><?php esc_html_e( 'Select Icon', 'wb-listora' ); ?></button>
						<button type="button" class="button listora-icon-picker__clear wp-element-button<?php echo $icon ? '' : ' is-hidden'; ?>"><?php esc_html_e( 'Clear', 'wb-listora' ); ?></button>
					</div>
					<input type="hidden" name="listora_icon" id="listora-icon" value="<?php echo esc_attr( $icon ); ?>" />
					<div class="listora-icon-picker__dropdown is-hidden">
						<input type="text" class="listora-icon-picker__search" placeholder="<?php esc_attr_e( 'Search icons...', 'wb-listora' ); ?>" />
						<div class="listora-icon-picker__grid"></div>
					</div>
				</div>
				<p class="description"><?php esc_html_e( 'Choose a Lucide icon for this feature.', 'wb-listora' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save feature term meta fields.
	 *
	 * @param int $term_id The term ID.
	 */
	public function save_feature_fields( $term_id ) {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}

		self::save_posted_look( (int) $term_id );
		self::add_to_viewed_type( (int) $term_id, 'listora_listing_feature' );
	}

	/**
	 * Add custom columns to the category term list table.
	 *
	 * @param array $columns Existing columns.
	 *
	 * @return array
	 */
	public function category_columns( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			if ( 'name' === $key ) {
				$new_columns['listora_icon'] = esc_html__( 'Icon', 'wb-listora' );
			}

			$new_columns[ $key ] = $label;

			if ( 'name' === $key ) {
				$new_columns['listora_types'] = esc_html__( 'Listing types', 'wb-listora' );
				$new_columns['listora_image'] = esc_html__( 'Image', 'wb-listora' );
				$new_columns['listora_color'] = esc_html__( 'Color', 'wb-listora' );
			}
		}

		return $new_columns;
	}

	/**
	 * Render custom column content for category terms.
	 *
	 * @param string $content     Column content.
	 * @param string $column_name Column name.
	 * @param int    $term_id     Term ID.
	 *
	 * @return string
	 */
	public function category_column_content( $content, $column_name, $term_id ) {
		switch ( $column_name ) {
			case 'listora_types':
				$content = self::types_cell( 'listora_listing_cat', (int) $term_id );
				break;

			case 'listora_icon':
				$icon = get_term_meta( $term_id, '_listora_icon', true );
				if ( $icon ) {
					$content = '<i data-lucide="' . esc_attr( $icon ) . '"></i>';
				} else {
					$content = '&mdash;';
				}
				break;

			case 'listora_image':
				$image_id = (int) get_term_meta( $term_id, '_listora_image', true );
				if ( $image_id ) {
					$content = wp_get_attachment_image( $image_id, array( 32, 32 ), false, array( 'style' => 'border-radius:4px;' ) );
				} else {
					$content = '&mdash;';
				}
				break;

			case 'listora_color':
				$color = get_term_meta( $term_id, '_listora_color', true );
				if ( $color ) {
					$content = '<span class="listora-tax-color-swatch" style="--listora-color:' . esc_attr( $color ) . ';" title="' . esc_attr( $color ) . '"></span>';
				} else {
					$content = '&mdash;';
				}
				break;
		}

		return $content;
	}

	/**
	 * Add custom columns to the feature term list table.
	 *
	 * @param array $columns Existing columns.
	 *
	 * @return array
	 */
	public function feature_columns( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $label ) {
			if ( 'name' === $key ) {
				$new_columns['listora_icon'] = esc_html__( 'Icon', 'wb-listora' );
			}

			$new_columns[ $key ] = $label;

			if ( 'name' === $key ) {
				$new_columns['listora_types'] = esc_html__( 'Listing types', 'wb-listora' );
			}
		}

		return $new_columns;
	}

	/**
	 * Render custom column content for feature terms.
	 *
	 * @param string $content     Column content.
	 * @param string $column_name Column name.
	 * @param int    $term_id     Term ID.
	 *
	 * @return string
	 */
	public function feature_column_content( $content, $column_name, $term_id ) {
		if ( 'listora_types' === $column_name ) {
			return self::types_cell( 'listora_listing_feature', (int) $term_id );
		}
		if ( 'listora_icon' === $column_name ) {
			$icon = get_term_meta( $term_id, '_listora_icon', true );
			if ( $icon ) {
				$content = '<i data-lucide="' . esc_attr( $icon ) . '"></i>';
			} else {
				$content = '&mdash;';
			}
		}

		return $content;
	}
}
