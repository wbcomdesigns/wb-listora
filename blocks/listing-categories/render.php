<?php
/**
 * Listing Categories block — browse-by-category grid.
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit;

wp_enqueue_style( 'listora-base' );

$unique_id    = sanitize_html_class( (string) ( $attributes['uniqueId'] ?? '' ) );
$listing_type = $attributes['listingType'] ?? '';
$columns      = min( 12, max( 1, (int) ( $attributes['columns'] ?? 4 ) ) ); // Floor-guard: REST/saved content can carry 0, which breaks the grid track count.
$show_count   = $attributes['showCount'] ?? true;
$show_icon    = $attributes['showIcon'] ?? true;
$limit        = $attributes['limit'] ?? 12;
$hide_empty   = $attributes['hideEmpty'] ?? true;

/**
 * Filter: whether the categories block hides categories with no listings.
 *
 * Defaults to true since 1.9.1: an empty category was a tile that led to an
 * empty page. A block whose Hide Empty toggle is switched off keeps them.
 *
 * @since 1.9.1
 *
 * @param bool  $hide_empty Resolved Hide Empty setting.
 * @param array $attributes Block attributes.
 */
$hide_empty = (bool) apply_filters( 'wb_listora_categories_hide_empty', (bool) $hide_empty, $attributes );

// Every category, busiest first. The first `limit` render as the grid; the
// rest sit behind "View all", grouped by listing type.
$term_args = array(
	'taxonomy'   => 'listora_listing_cat',
	'hide_empty' => $hide_empty,
	'orderby'    => 'count',
	'order'      => 'DESC',
);

$registry = \WBListora\Core\Listing_Type_Registry::instance();

if ( $listing_type ) {
	$type = $registry->get( $listing_type );
	if ( $type ) {
		// Allowing a parent category allows its children too.
		$allowed = wb_listora_expand_category_ids_with_descendants( $type->get_allowed_categories() );
		if ( ! empty( $allowed ) ) {
			$term_args['include'] = $allowed;
		}
	}
}

$categories = get_terms( $term_args );

// Which type a category belongs to: the first type that lists it, else the
// type whose listings use it most. Tiles fall back to the type's icon and
// colour when the category has none, and the expanded list groups by it.
$listora_cat_type = array();
foreach ( $registry->get_active() as $listora_type ) {
	foreach ( wb_listora_expand_category_ids_with_descendants( $listora_type->get_allowed_categories() ) as $listora_cat_id ) {
		if ( ! isset( $listora_cat_type[ (int) $listora_cat_id ] ) ) {
			$listora_cat_type[ (int) $listora_cat_id ] = $listora_type;
		}
	}
}
// Listings filed under a sub-category count for its parents too.
$listora_cat_usage = array();
foreach ( wb_listora_term_type_usage( 'listora_listing_cat' ) as $listora_cat_id => $listora_type_counts ) {
	foreach ( array_merge( array( $listora_cat_id ), get_ancestors( $listora_cat_id, 'listora_listing_cat', 'taxonomy' ) ) as $listora_owner_id ) {
		foreach ( $listora_type_counts as $listora_type_slug => $listora_n ) {
			$listora_cat_usage[ (int) $listora_owner_id ][ $listora_type_slug ] = ( $listora_cat_usage[ (int) $listora_owner_id ][ $listora_type_slug ] ?? 0 ) + $listora_n;
		}
	}
}
foreach ( $listora_cat_usage as $listora_cat_id => $listora_type_counts ) {
	if ( isset( $listora_cat_type[ $listora_cat_id ] ) ) {
		continue;
	}
	arsort( $listora_type_counts );
	$listora_top_type = $registry->get( (string) key( $listora_type_counts ) );
	if ( $listora_top_type ) {
		$listora_cat_type[ $listora_cat_id ] = $listora_top_type;
	}
}

if ( is_wp_error( $categories ) || empty( $categories ) ) {
	// Canonical empty state (Part 7.6.1 / F9). The legacy
	// `.listora-categories--empty` class still applies for any theme
	// override that targets it.
	wb_listora_render_empty_state(
		array(
			'icon'               => 'folder',
			'title'              => __( 'No categories yet', 'wb-listora' ),
			'description'        => __( 'Categories will appear here once listings are organized.', 'wb-listora' ),
			'cta'                => array(
				'label' => __( 'Browse the directory', 'wb-listora' ),
				'url'   => wb_listora_get_directory_url(),
			),
			'wrapper_attributes' => get_block_wrapper_attributes(
				array( 'class' => \WBListora\Block_CSS::wrapper_classes( 'categories', sanitize_html_class( (string) ( $attributes['uniqueId'] ?? '' ) ), $attributes, 'listora-categories--empty listora-card listora-card--empty' ) )
			),
			'attrs'              => 'role="status"',
		)
	);
	return;
}

$visibility_classes = \WBListora\Block_CSS::visibility_classes( $attributes );
$block_classes      = 'listora-block' . ( $unique_id ? ' listora-block-' . $unique_id : '' ) . ( $visibility_classes ? ' ' . $visibility_classes : '' );

$wrapper_attrs = get_block_wrapper_attributes(
	array(
		'class' => 'listora-categories ' . $block_classes,
		// Trailing semicolon ensures valid CSS when the block system appends additional inline styles.
		'style' => '--listora-cat-columns: ' . (int) $columns . ';',
	)
);

// The expanded list: one group per type, in registry order, then whatever no
// type claims. Only built when there is more than the grid shows.
$listora_groups = array();
if ( count( $categories ) > $limit ) {
	$listora_grouped = array();
	$listora_other   = array();
	foreach ( $categories as $listora_cat ) {
		$listora_owner = $listora_cat_type[ (int) $listora_cat->term_id ] ?? null;
		if ( $listora_owner ) {
			$listora_grouped[ $listora_owner->get_slug() ]['label']  = $listora_owner->get_name();
			$listora_grouped[ $listora_owner->get_slug() ]['cats'][] = $listora_cat;
		} else {
			$listora_other[] = $listora_cat;
		}
	}
	foreach ( $registry->get_active() as $listora_slug => $listora_type ) {
		if ( isset( $listora_grouped[ $listora_slug ] ) ) {
			$listora_groups[] = $listora_grouped[ $listora_slug ];
		}
	}
	if ( $listora_other ) {
		$listora_groups[] = array(
			'label' => __( 'More categories', 'wb-listora' ),
			'cats'  => $listora_other,
		);
	}
}

// An unpinned block mixes every type's categories, so each tile names its
// type and the grid shows top-level terms only. A block pinned to one type
// needs neither.
$listora_unpinned = '' === (string) $listing_type;

/**
 * Filter: whether category tiles show the name of their listing type.
 *
 * @since 1.9.1
 *
 * @param bool  $show       True when the block is not pinned to a type.
 * @param array $attributes Block attributes.
 */
$show_type_label = (bool) apply_filters( 'wb_listora_categories_show_type_label', $listora_unpinned, $attributes );

$listora_top = $categories;
if ( $listora_unpinned ) {
	$listora_top_level = array_values(
		array_filter(
			$categories,
			static function ( $term ) {
				return 0 === (int) $term->parent;
			}
		)
	);
	// A site whose categories are all children keeps the old list rather than an empty grid.
	if ( $listora_top_level ) {
		$listora_top = $listora_top_level;
	}
}

// ─── Assemble $view_data for templates ───
$view_data = array(
	'wrapper_attrs'   => $wrapper_attrs,
	'categories'      => array_slice( $listora_top, 0, max( 1, (int) $limit ) ),
	'show_type_label' => $show_type_label,
	'total_count'     => count( $categories ),
	'groups'          => $listora_groups,
	'cat_types'       => $listora_cat_type,
	'show_count'      => $show_count,
	'show_icon'       => $show_icon,
	'attributes'      => $attributes,
);

// Self-reference for sub-templates.
$view_data['view_data'] = $view_data;

/** Hook: Fires before the categories grid is rendered. @since 1.1.0 */
do_action( 'wb_listora_before_categories_grid', $attributes );

echo \WBListora\Block_CSS::render( $unique_id, $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block_CSS::render builds the style tag and strips '<' from it.

wb_listora_get_template( 'blocks/listing-categories/categories.php', $view_data );

/** Hook: Fires after the categories grid wrapper is closed. @since 1.1.0 */
do_action( 'wb_listora_after_categories_grid', $attributes );
