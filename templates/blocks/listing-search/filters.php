<?php
/**
 * Listing Search — Expandable filters panel template.
 *
 * Renders the "Filters" toggle button and the expandable panel containing
 * universal filters, type-specific filters, date filters, and the "Clear All" action.
 *
 * This template can be overridden by copying it to:
 *   yourtheme/wb-listora/blocks/listing-search/filters.php
 *
 * @package WBListora
 *
 * @var string $unique_id         Block unique ID.
 * @var string $listing_type      Pre-selected listing type slug (empty for all).
 * @var bool   $show_keyword      Whether to show the keyword field.
 * @var bool   $show_location     Whether to show the location field.
 * @var bool   $show_type         Whether to show the type filter.
 * @var bool   $show_more         Whether to show the "More Filters" toggle.
 * @var bool   $show_near_me      Whether to show the "Near Me" button.
 * @var string $layout            Search layout ('horizontal' or 'vertical').
 * @var string $placeholder       Keyword input placeholder text.
 * @var string $default_sort      Default sort option.
 * @var array  $types             Array of Listing_Type objects.
 * @var string $active_type_slug  Active listing type slug.
 * @var array  $type_filters      Filter config for the active type.
 * @var string $wrapper_attrs     Rendered block wrapper attributes string.
 * @var array  $view_data         Full view data array (all variables).
 */

defined( 'ABSPATH' ) || exit;

// One prefix per rendered block, so two search blocks on a page never share an id.
$id_prefix = isset( $id_prefix ) ? (string) $id_prefix : 'listora-';
?>
<?php // ─── More Filters Toggle ─── ?>
<div class="listora-search__filters-toggle">
	<button
		type="button"
		class="listora-btn listora-btn--secondary listora-search__toggle-btn"
		data-wp-on--click="actions.toggleFiltersPanel"
		aria-expanded="false"
		data-wp-bind--aria-expanded="state.showFiltersPanel"
		aria-controls="<?php echo esc_attr( $id_prefix . 'filters-panel' ); ?>"
	>
		<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
			<line x1="4" x2="4" y1="21" y2="14"></line><line x1="4" x2="4" y1="10" y2="3"></line>
			<line x1="12" x2="12" y1="21" y2="12"></line><line x1="12" x2="12" y1="8" y2="3"></line>
			<line x1="20" x2="20" y1="21" y2="16"></line><line x1="20" x2="20" y1="12" y2="3"></line>
			<line x1="1" x2="7" y1="14" y2="14"></line><line x1="9" x2="15" y1="8" y2="8"></line>
			<line x1="17" x2="23" y1="16" y2="16"></line>
		</svg>
		<span><?php esc_html_e( 'Filters', 'wb-listora' ); ?></span>
		<span class="listora-search__filter-count is-hidden" data-wp-text="state.activeFilterCount" data-wp-class--is-hidden="!state.activeFilterCount"></span>
	</button>
</div>

<?php // ─── Expandable Filters Panel ─── ?>
<div
	id="<?php echo esc_attr( $id_prefix . 'filters-panel' ); ?>"
	class="listora-search__filters-panel"
	role="group"
	aria-label="<?php esc_attr_e( 'Search filters', 'wb-listora' ); ?>"
	hidden
	data-wp-bind--hidden="!state.showFiltersPanel"
	data-wp-class--is-hidden="!state.showFiltersPanel"
>
	<?php // ── Universal Filters (always visible) ── ?>
	<div class="listora-search__filter-group">
		<span class="listora-search__filter-label" id="<?php echo esc_attr( $id_prefix . 'filter-category-label' ); ?>">
			<?php esc_html_e( 'Category', 'wb-listora' ); ?>
		</span>
		<select
			class="listora-input listora-select listora-search__filter-select"
			aria-labelledby="<?php echo esc_attr( $id_prefix . 'filter-category-label' ); ?>"
			data-wp-on--change="actions.setFilterSelect"
			<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => 'category' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
		>
			<option value=""<?php selected( $url_category ?? '', '' ); ?>><?php esc_html_e( 'All Categories', 'wb-listora' ); ?></option>
			<?php
			$filter_cats = wb_listora_get_terms_for_listing_type(
				'listora_listing_cat',
				$listing_type ?: ( $url_type ?? '' ),
				array(
					'hide_empty' => true,
				)
			);
			foreach ( $filter_cats as $fcat ) :
				?>
				<option value="<?php echo esc_attr( $fcat->slug ); ?>" data-listora-category-ids="<?php echo esc_attr( implode( ',', \WBListora\Core\Field::category_condition_values( array( $fcat->term_id ) ) ) ); ?>"<?php selected( $url_category ?? '', $fcat->slug ); ?>><?php echo esc_html( $fcat->name ); ?></option>
				<?php
			endforeach;
			?>
		</select>
	</div>

	<?php if ( wb_listora_feature_enabled( 'reviews' ) ) : ?>
	<div class="listora-search__filter-group">
		<span class="listora-search__filter-label" id="<?php echo esc_attr( $id_prefix . 'filter-rating-label' ); ?>">
			<?php esc_html_e( 'Minimum Rating', 'wb-listora' ); ?>
		</span>
		<select
			class="listora-input listora-select listora-search__filter-select"
			aria-labelledby="<?php echo esc_attr( $id_prefix . 'filter-rating-label' ); ?>"
			data-wp-on--change="actions.setFilterSelect"
			<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => 'min_rating' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
		>
			<?php $url_min = (int) ( $url_min_rating ?? 0 ); ?>
			<option value=""<?php selected( $url_min, 0 ); ?>><?php esc_html_e( 'Any', 'wb-listora' ); ?></option>
			<option value="4"<?php selected( $url_min, 4 ); ?>><?php /* translators: %s: star symbols. */ printf( esc_html__( '%s & up', 'wb-listora' ), '&#9733;&#9733;&#9733;&#9733;' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal star entities. ?></option>
			<option value="3"<?php selected( $url_min, 3 ); ?>><?php /* translators: %s: star symbols. */ printf( esc_html__( '%s & up', 'wb-listora' ), '&#9733;&#9733;&#9733;' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal star entities. ?></option>
			<option value="2"<?php selected( $url_min, 2 ); ?>><?php /* translators: %s: star symbols. */ printf( esc_html__( '%s & up', 'wb-listora' ), '&#9733;&#9733;' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal star entities. ?></option>
		</select>
	</div>
	<?php endif; ?>

	<?php
	/*
	 * Which features each type permits, so the list can narrow when a visitor
	 * changes type without a page load.
	 *
	 * The checkboxes are rendered server-side for the type in the URL and were
	 * correct at first paint and never again — the type select is a client-side
	 * action, so changing it left a visitor filtering by amenities the chosen
	 * type does not have.
	 *
	 * Same map the submission form uses, from the same helper. A type with no
	 * entry is unrestricted and shows everything, which is what an empty
	 * allowlist means everywhere else.
	 */
	$listora_feature_allowlist = wb_listora_get_feature_filter_map();

	// Every feature in use, most-used first; the first few show, the rest sit behind "Show all".
	$filter_features = wb_listora_get_terms_for_listing_type(
		'listora_listing_feature',
		$listing_type ?: ( $url_type ?? '' ),
		array(
			'hide_empty' => true,
			'orderby'    => 'count',
			'order'      => 'DESC',
		)
	);
	/**
	 * Filter: how many feature checkboxes show before "Show all features".
	 *
	 * @since 1.9.1
	 *
	 * @param int $visible Number shown up front.
	 */
	// A chosen type offers only the features it uses (or its "selected only" list).
	$listora_filter_type = (string) ( $listing_type ?: ( $url_type ?? '' ) );
	if ( '' !== $listora_filter_type && isset( $listora_feature_allowlist[ $listora_filter_type ] ) ) {
		$listora_type_feature_ids = array_map( 'intval', $listora_feature_allowlist[ $listora_filter_type ] );
		$filter_features          = array_values(
			array_filter(
				$filter_features,
				static function ( $term ) use ( $listora_type_feature_ids ) {
					return in_array( (int) $term->term_id, $listora_type_feature_ids, true );
				}
			)
		);
	}
	?>
	<div class="listora-search__filter-group"<?php echo $filter_features ? '' : ' hidden'; ?> data-listora-feature-allowlist="<?php echo esc_attr( (string) wp_json_encode( $listora_feature_allowlist ) ); ?>">
		<span class="listora-search__filter-label"><?php esc_html_e( 'Features', 'wb-listora' ); ?></span>
		<div class="listora-search__filter-checkboxes">
			<?php
			$listora_features_visible = max( 1, (int) apply_filters( 'wb_listora_search_features_visible', 8 ) );
			$listora_feature_chunks   = array( array_slice( $filter_features, 0, $listora_features_visible ), array_slice( $filter_features, $listora_features_visible ) );
			foreach ( $listora_feature_chunks as $listora_chunk_index => $listora_chunk ) :
				if ( ! $listora_chunk ) {
					continue;
				}
				if ( 1 === $listora_chunk_index ) :
					?>
					<details class="listora-search__filter-more"<?php echo array_intersect( wp_list_pluck( $listora_chunk, 'slug' ), array_keys( (array) $url_features ) ) ? ' open' : ''; ?>>
						<summary>
							<span class="listora-search__filter-more-show">
								<?php
								/* translators: %s: number of features in the full list. */
								echo esc_html( sprintf( __( 'Show all features (%s)', 'wb-listora' ), number_format_i18n( count( $filter_features ) ) ) );
								?>
							</span>
							<span class="listora-search__filter-more-less"><?php esc_html_e( 'Show fewer', 'wb-listora' ); ?></span>
						</summary>
					<?php
				endif;
				foreach ( $listora_chunk as $feat ) :
					$feat_checked = ! empty( $url_features[ $feat->slug ] );
					?>
					<label class="listora-search__filter-checkbox" data-listora-feature-id="<?php echo esc_attr( (string) $feat->term_id ); ?>">
						<input type="checkbox"
							data-wp-on--change="actions.toggleFeatureFilter"
							<?php echo wp_interactivity_data_wp_context( array( 'featureSlug' => $feat->slug ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
							<?php checked( $feat_checked ); ?>
						/>
						<?php echo esc_html( $feat->name ); ?>
					</label>
					<?php
				endforeach;
				if ( 1 === $listora_chunk_index ) :
					?>
					</details>
					<?php
				endif;
			endforeach;
			?>
		</div>
	</div>

	<?php
	// One group per listing type, server-rendered; only the selected type's group shows, and
	// selectType() switches groups. Ids carry the type slug: two types can share a field key.
	$listora_type_groups = isset( $type_filters_all ) ? (array) $type_filters_all : array( (string) $active_type_slug => (array) $type_filters );
	$listora_group_type  = isset( $selected_type ) ? (string) $selected_type : (string) $active_type_slug;
	$listora_base_prefix = $id_prefix;
	foreach ( $listora_type_groups as $listora_group_slug => $listora_group_filters ) :
		$listora_group_slug = (string) $listora_group_slug;
		$id_prefix          = $listora_base_prefix . sanitize_html_class( $listora_group_slug ) . '-';
		?>
		<div class="listora-search__type-filters" data-listora-type-filters="<?php echo esc_attr( $listora_group_slug ); ?>"<?php echo $listora_group_slug === $listora_group_type ? '' : ' hidden'; ?>>
		<?php
		foreach ( $listora_group_filters as $filter ) :
			$filter_key     = $filter['key'];
			$filter_label   = $filter['label'];
			$filter_type    = $filter['type'];
			$filter_options = $filter['options'];
			$filter_value   = $filter['value'] ?? '';
			$filter_values  = array_map( 'strval', (array) $filter_value );
			// A type without a control below, or a choice without choices, would be a heading with nothing under it.
			$has_control = in_array( $filter_type, array( 'select', 'radio', 'multiselect' ), true )
				? ! empty( $filter_options )
				: in_array( $filter_type, array( 'checkbox', 'business_hours', 'number', 'price' ), true );
			if ( ! $has_control ) {
				continue;
			}
			$filter_condition = $filter['category_condition'] ?? null;
			?>
			<div class="listora-search__filter-group"
				<?php if ( $filter_condition ) : ?>
				data-listora-category-condition="<?php echo esc_attr( (string) wp_json_encode( $filter_condition ) ); ?>" data-listora-filter-key="<?php echo esc_attr( 'business_hours' === $filter_type ? 'open_now' : $filter_key ); ?>"
				<?php endif; ?>
				<?php echo empty( $filter['hidden'] ) ? '' : 'hidden'; ?>
			>
				<span class="listora-search__filter-label" id="<?php echo esc_attr( $id_prefix . 'filter-' . $filter_key . '-label' ); ?>">
					<?php echo esc_html( $filter_label ); ?>
				</span>

				<?php if ( 'select' === $filter_type || 'radio' === $filter_type ) : ?>
				<select
					class="listora-input listora-select listora-search__filter-select"
					aria-labelledby="<?php echo esc_attr( $id_prefix . 'filter-' . $filter_key . '-label' ); ?>"
					data-wp-on--change="actions.setFilterSelect"
					<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => $filter_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
				>
					<option value=""><?php esc_html_e( 'All', 'wb-listora' ); ?></option>
					<?php foreach ( $filter_options as $opt ) : ?>
					<option value="<?php echo esc_attr( $opt['value'] ); ?>"<?php selected( in_array( (string) $opt['value'], $filter_values, true ) ); ?>>
						<?php echo esc_html( $opt['label'] ); ?>
					</option>
					<?php endforeach; ?>
				</select>

				<?php elseif ( 'multiselect' === $filter_type ) : ?>
				<div class="listora-search__filter-checkboxes" role="group" aria-labelledby="<?php echo esc_attr( $id_prefix . 'filter-' . $filter_key . '-label' ); ?>">
					<?php foreach ( $filter_options as $opt ) : ?>
					<label class="listora-search__filter-checkbox">
						<input
							type="checkbox"
							value="<?php echo esc_attr( $opt['value'] ); ?>"
							<?php checked( in_array( (string) $opt['value'], $filter_values, true ) ); ?>
							data-wp-on--change="actions.setFilterCheckbox"
							<?php
							echo wp_interactivity_data_wp_context( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute.
								array(
									'filterKey'   => $filter_key,
									'filterValue' => $opt['value'],
								)
							);
							?>
						/>
						<span><?php echo esc_html( $opt['label'] ); ?></span>
					</label>
					<?php endforeach; ?>
				</div>

				<?php elseif ( 'checkbox' === $filter_type ) : ?>
				<label class="listora-search__filter-toggle">
					<input
						type="checkbox"
						<?php checked( '' !== $filter_value && array() !== $filter_value ); ?>
						data-wp-on--change="actions.setFilterToggle"
						<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => $filter_key ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
					/>
					<span><?php echo esc_html( $filter_label ); ?></span>
				</label>

				<?php elseif ( 'business_hours' === $filter_type ) : ?>
				<label class="listora-search__filter-toggle">
					<input
						type="checkbox"
						<?php checked( ! empty( $url_open_now ) ); ?>
						data-wp-on--change="actions.setFilterToggle"
						<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => 'open_now' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
					/>
					<span><?php esc_html_e( 'Open Now', 'wb-listora' ); ?></span>
				</label>

				<?php elseif ( in_array( $filter_type, array( 'number', 'price' ), true ) ) : ?>
				<div class="listora-search__filter-range">
					<input
						type="number"
						class="listora-input listora-search__range-input"
						placeholder="<?php esc_attr_e( 'Min', 'wb-listora' ); ?>"
						value="<?php echo esc_attr( is_array( $filter_value ) ? (string) ( $filter_value['min'] ?? '' ) : '' ); ?>"
						aria-label="<?php echo esc_attr( sprintf( /* translators: %s: filter label */ __( 'Minimum %s', 'wb-listora' ), $filter_label ) ); ?>"
						data-wp-on--change="actions.setFilterSelect"
						<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => $filter_key . '_min' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
					/>
					<span class="listora-search__range-separator">–</span>
					<input
						type="number"
						class="listora-input listora-search__range-input"
						placeholder="<?php esc_attr_e( 'Max', 'wb-listora' ); ?>"
						value="<?php echo esc_attr( is_array( $filter_value ) ? (string) ( $filter_value['max'] ?? '' ) : '' ); ?>"
						aria-label="<?php echo esc_attr( sprintf( /* translators: %s: filter label */ __( 'Maximum %s', 'wb-listora' ), $filter_label ) ); ?>"
						data-wp-on--change="actions.setFilterSelect"
						<?php echo wp_interactivity_data_wp_context( array( 'filterKey' => $filter_key . '_max' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
					/>
				</div>

				<?php endif; ?>
			</div>
			<?php
		endforeach;
		?>
		</div>
		<?php
	endforeach;
	$id_prefix = $listora_base_prefix;
	?>

	<?php // ─── Date Filters (shown when type is "event") ─── ?>
	<div
		class="listora-search__filter-group listora-search__filter-group--date"
		data-wp-class--is-hidden="!state.isEventType"
	>
		<span class="listora-search__filter-label" id="<?php echo esc_attr( $id_prefix . 'filter-date-label' ); ?>">
			<?php esc_html_e( 'Date', 'wb-listora' ); ?>
		</span>
		<div class="listora-search__date-filters" role="group" aria-labelledby="<?php echo esc_attr( $id_prefix . 'filter-date-label' ); ?>">
			<div class="listora-search__date-presets">
				<button
					type="button"
					class="listora-btn listora-btn--sm listora-search__date-btn"
					data-wp-class--is-active="state.isDateFilterToday"
					data-wp-on--click="actions.setDateFilter"
					<?php echo wp_interactivity_data_wp_context( array( 'dateFilterValue' => 'today' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
				>
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
						<rect width="18" height="18" x="3" y="4" rx="2" ry="2"></rect><line x1="16" x2="16" y1="2" y2="6"></line><line x1="8" x2="8" y1="2" y2="6"></line><line x1="3" x2="21" y1="10" y2="10"></line>
					</svg>
					<?php esc_html_e( 'Today', 'wb-listora' ); ?>
				</button>
				<button
					type="button"
					class="listora-btn listora-btn--sm listora-search__date-btn"
					data-wp-class--is-active="state.isDateFilterWeekend"
					data-wp-on--click="actions.setDateFilter"
					<?php echo wp_interactivity_data_wp_context( array( 'dateFilterValue' => 'weekend' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
				>
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
						<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"></path>
					</svg>
					<?php esc_html_e( 'This Weekend', 'wb-listora' ); ?>
				</button>
				<button
					type="button"
					class="listora-btn listora-btn--sm listora-search__date-btn"
					data-wp-class--is-active="state.isDateFilterHappeningNow"
					data-wp-on--click="actions.setDateFilter"
					<?php echo wp_interactivity_data_wp_context( array( 'dateFilterValue' => 'happening_now' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core builds an escaped attribute. ?>
				>
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
						<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>
					</svg>
					<?php esc_html_e( 'Happening Now', 'wb-listora' ); ?>
				</button>
			</div>
			<div class="listora-search__date-range">
				<input
					type="date"
					class="listora-input listora-search__date-input"
					aria-label="<?php esc_attr_e( 'From date', 'wb-listora' ); ?>"
					data-wp-bind--value="state.dateFrom"
					data-wp-on--change="actions.setDateFrom"
				/>
				<span class="listora-search__range-separator">&ndash;</span>
				<input
					type="date"
					class="listora-input listora-search__date-input"
					aria-label="<?php esc_attr_e( 'To date', 'wb-listora' ); ?>"
					data-wp-bind--value="state.dateTo"
					data-wp-on--change="actions.setDateTo"
				/>
			</div>
		</div>
	</div>

	<div class="listora-search__filter-actions">
		<button
			type="button"
			class="listora-btn listora-btn--text listora-search__clear-all is-hidden"
			data-wp-on--click="actions.clearAllFilters"
			data-wp-class--is-hidden="!state.hasActiveFilters"
		>
			<?php esc_html_e( 'Clear All Filters', 'wb-listora' ); ?>
		</button>
		<button
			type="button"
			class="listora-btn listora-btn--primary listora-search__apply-filters"
			data-wp-on--click="actions.applyFilters"
		>
			<?php esc_html_e( 'Apply Filters', 'wb-listora' ); ?>
		</button>
	</div>
</div>
