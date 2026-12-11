<?php
/**
 * Listing Card block — server-rendered with Interactivity API.
 *
 * This render file can be called directly with $listing_data or via block rendering.
 *
 * Extension hooks:
 * - `wb_listora_before_listing_card` — fires before the card template renders.
 *   Args: ( int $listing_id, array $context ). $context includes layout,
 *   show_rating, show_favorite, show_type, show_features, card_index. Use to
 *   inject markup above the card (badges, sponsored labels, A/B-test wrappers).
 * - `wb_listora_after_listing_card` — fires after the card template renders.
 *   Same args. Use to inject markup below the card (CTAs, additional metadata).
 *
 * @since 1.0.0
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit;

wp_enqueue_style( 'listora-base' );
// Every card is rendered through this file - the grid, Featured, related
// listings - so the card's own stylesheet is enqueued here, once, by the
// block's registered handle. Featured never enqueued it, so its cards
// rendered unstyled and absolutely positioned badges escaped the card.
wp_enqueue_style( generate_block_asset_handle( 'listora/listing-card', 'style' ) );

$unique_id = sanitize_html_class( (string) ( $attributes['uniqueId'] ?? '' ) );

// Support both block rendering and direct function call.
$listing_id    = $attributes['listingId'] ?? 0;
$layout        = $attributes['layout'] ?? 'standard';
$show_rating   = $attributes['showRating'] ?? true;
$show_favorite = $attributes['showFavorite'] ?? true;
$show_type     = $attributes['showType'] ?? true;
$card_badge    = wb_listora_card_badge( $attributes['cardBadge'] ?? 'type' );

// Site-wide favorites-feature gate. The Favorites toggle is registered
// in wb_listora_features_registry() but had ZERO consumers — meaning
// admin could disable Favorites and the heart button would still show
// + the REST POST /favorites would still accept the save. Surfaced
// A feature toggle must gate both the backend and the frontend.
if ( $show_favorite && function_exists( 'wb_listora_feature_enabled' ) && ! wb_listora_feature_enabled( 'favorites' ) ) {
	$show_favorite = false;
}

// Same site-wide gate for the rating badge: disabling the Reviews feature
// hides it, mirroring the favorites gate above.
if ( $show_rating && ! wb_listora_feature_enabled( 'reviews' ) ) {
	$show_rating = false;
}
$show_features = $attributes['showFeatures'] ?? true;
$max_meta      = $attributes['maxMetaFields'] ?? 4;

// Allow passing listing data directly (from grid block).
$listing = $attributes['_listing_data'] ?? null;

if ( ! $listing && $listing_id > 0 ) {
	$post = get_post( $listing_id );
	if ( ! $post || 'listora_listing' !== $post->post_type ) {
		return;
	}
	$listing = wb_listora_prepare_card_data( $post->ID );
}

if ( ! $listing ) {
	return;
}

$id = $listing['id'];
// A listing whose type switches reviews off shows no rating badge either.
$show_rating = $show_rating && wb_listora_listing_reviews_enabled( (int) $id );
$title       = $listing['title'];
$link        = $listing['link'];
$excerpt     = $listing['excerpt'] ?? '';
$type        = $listing['type'] ?? null;
$meta        = $listing['meta'] ?? array();
$rating      = $listing['rating'] ?? null;
$image       = $listing['image'] ?? null;
$features    = $listing['features'] ?? array();
// Item-level guard, same as every other composite the card reads: this array
// arrives from several producers (grid, featured, favorites, Pro infinite
// scroll) and a scalar row would fatal the `['name']` read in the template.
$card_tags = array_values( array_filter( (array) ( $listing['tags'] ?? array() ), 'is_array' ) );
$location  = $listing['location'] ?? '';
$badges    = $listing['badges'] ?? array();

// `_listing_data` reaches this render from several producers (grid,
// featured, favorites tab, Pro infinite scroll, the `wb_listora_card_view_data`
// filter), so normalize the composite shapes once: a scalar rating, string
// type slug or bare feature strings must not fatal the offset reads below.
if ( ! is_array( $rating ) ) {
	$rating = array(
		'average' => is_numeric( $rating ) ? (float) $rating : 0,
		'count'   => 0,
	);
}
$type     = is_array( $type ) ? $type : null;
$features = array_values( array_filter( (array) $features, 'is_array' ) );

$type_name  = $type ? $type['name'] : '';
$type_color = $type ? $type['color'] : '#0073aa';
$type_icon  = $type ? $type['icon'] : '';

$category_name = is_array( $listing['category'] ?? null ) ? (string) ( $listing['category']['name'] ?? '' ) : '';

// Card fields configured for this type.
$card_fields = $listing['card_fields'] ?? array();

// Card index for staggered animation (from parent grid).
$card_index = $attributes['_card_index'] ?? null;

$visibility_classes = \WBListora\Block_CSS::visibility_classes( $attributes );
$block_classes      = 'listora-block' . ( $unique_id ? ' listora-block-' . $unique_id : '' ) . ( $visibility_classes ? ' ' . $visibility_classes : '' );


// Placeholder URL — bundled SVG, never breaks.
$placeholder_url = wb_listora_placeholder_url();

// Favorite count — use pre-loaded count from grid (avoids N+1 queries), fallback to direct query for standalone cards.
if ( $show_favorite ) {
	if ( isset( $attributes['_fav_count'] ) ) {
		$card_fav_count = (int) $attributes['_fav_count'];
	} else {
		$card_fav_count = \WBListora\Core\Listing_Data::get_favorite_count( $id );
	}
} else {
	$card_fav_count = 0;
}

// Interactivity context for this card. The heart's count moves with a toggle
// (state.favoriteCountDisplay), so it needs the server figure and whether this
// member was already in it; the saved IDs are already in the store state.
$listora_saved = (array) ( wp_interactivity_state( 'listora/directory' )['favorites'] ?? array() );
$context       = wp_json_encode(
	array(
		'listingId'         => $id,
		'listingTitle'      => $title,
		'listingUrl'        => $link,
		'favoriteCount'     => $card_fav_count,
		'favoritedAtRender' => in_array( $id, array_map( 'intval', $listora_saved ), true ),
	)
);

// Schema.org type.
$schema_type = $type ? $type['schema'] : 'LocalBusiness';

// ─── Assemble $view_data for templates ───
$view_data = array(
	'id'              => $id,
	'title'           => $title,
	'link'            => $link,
	'excerpt'         => $excerpt,
	'layout'          => $layout,
	'show_rating'     => $show_rating,
	'show_favorite'   => $show_favorite,
	'show_type'       => $show_type,
	'show_features'   => $show_features,
	'max_meta'        => $max_meta,
	'type'            => $type,
	'type_name'       => $type_name,
	'card_badge'      => $card_badge,
	'category_name'   => $category_name,
	'type_color'      => $type_color,
	'type_slug'       => $type ? ( $type['slug'] ?? '' ) : '',
	'type_icon'       => $type_icon,
	'meta'            => $meta,
	'image'           => $image,
	'placeholder_url' => $placeholder_url,
	'rating'          => $rating,
	'features'        => $features,
	'card_tags'       => $card_tags,
	'location'        => $location,
	'badges'          => $badges,
	'card_fields'     => $card_fields,
	'card_fav_count'  => $card_fav_count,
	'listing'         => $listing,
	'block_classes'   => $block_classes,
	'context'         => $context,
	'card_index'      => $card_index,
	'schema_type'     => $schema_type,
);

// Carry through anything `wb_listora_card_view_data` added that this whitelist
// does not name. Without this, an extension's addition (Pro's `custom_badges`,
// say) is silently dropped between the filter and the card templates, and the
// `wb_listora_after_card_image` listener receives view data that looks like it
// never passed through the filter at all.
//
// Existing keys always win — the locals above are the canonical values for this
// render, and several are attribute-derived rather than copied from $listing.
foreach ( $listing as $listing_key => $listing_value ) {
	if ( ! array_key_exists( $listing_key, $view_data ) ) {
		$view_data[ $listing_key ] = $listing_value;
	}
}

// Self-reference for sub-templates.
$view_data['view_data'] = $view_data;

echo \WBListora\Block_CSS::render( $unique_id, $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Block_CSS::render builds the style tag and strips '<' from it.

/**
 * Fires before the listing-card template renders.
 *
 * @since 1.0.0
 *
 * @param int   $id      Listing post ID.
 * @param array $context Render context (layout, visibility flags, card_index).
 */
do_action(
	'wb_listora_before_listing_card',
	$id,
	array(
		'layout'        => $layout,
		'show_rating'   => $show_rating,
		'show_favorite' => $show_favorite,
		'show_type'     => $show_type,
		'show_features' => $show_features,
		'card_index'    => $card_index,
	)
);

wb_listora_get_template( 'blocks/listing-card/card.php', $view_data );

/**
 * Fires after the listing-card template renders.
 *
 * @since 1.0.0
 *
 * @param int   $id      Listing post ID.
 * @param array $context Render context (same shape as the before hook).
 */
do_action(
	'wb_listora_after_listing_card',
	$id,
	array(
		'layout'        => $layout,
		'show_rating'   => $show_rating,
		'show_favorite' => $show_favorite,
		'show_type'     => $show_type,
		'show_features' => $show_features,
		'card_index'    => $card_index,
	)
);
