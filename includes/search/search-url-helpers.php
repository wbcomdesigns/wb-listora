<?php
/**
 * Search filters carried in the URL - one parser for every surface.
 *
 * The Search block navigates to the current URL with listora_* query args so
 * each block can render the filtered view server-side. Any surface that
 * renders a filtered set of listings MUST build its args here and resolve them
 * through Search_Engine; a second parser or a second query against
 * search_index lets the grid and map disagree on the same page.
 *
 * @package WB_Listora
 * @since   1.5.0
 */

defined( 'ABSPATH' ) || exit;

/*
 * Every directory filter travels in the page URL as `listora_{name}`. Bare
 * names (`category`, `type`, `page`, `location`) collide with WordPress query
 * vars and other plugins (`?page=2` is redirected by core), so they are still
 * READ for old links but never written. REST routes keep their own names.
 */

if ( ! function_exists( 'wb_listora_url_arg' ) ) {
	/**
	 * Read one directory filter from the page URL.
	 *
	 * `listora_{name}` wins; the pre-1.9.0 bare `{name}` is the fallback.
	 *
	 * @since 1.9.0
	 *
	 * @param string $name Filter name without the prefix, e.g. `category`.
	 * @return string|array<string, mixed> Unslashed, unsanitised value ('' when absent); an
	 *                                     array only for array params such as `bounds`.
	 */
	function wb_listora_url_arg( $name ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only filtering; every caller sanitises.
		foreach ( array( 'listora_' . $name, $name ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$value = wp_unslash( $_GET[ $key ] );
				return is_array( $value ) ? $value : (string) $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		return '';
	}
}

if ( ! function_exists( 'wb_listora_url_args' ) ) {
	/**
	 * Turn search args into page-URL query args: `listora_`-prefixed, empties dropped.
	 *
	 * For links that land on a filtered directory (saved-search links, alert
	 * emails, noscript pagination). Pass to add_query_arg().
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $args Search args keyed by engine name (`category`, `type`, ...).
	 * @return array<string, mixed>
	 */
	function wb_listora_url_args( array $args ) {
		$out = array();
		foreach ( $args as $key => $value ) {
			if ( '' === $value || null === $value || array() === $value || 0 === $value ) {
				continue;
			}
			$out[ 'listora_' . preg_replace( '/^listora_/', '', (string) $key ) ] = $value;
		}

		return $out;
	}
}

/**
 * Whether a latitude or longitude was given. Zero is a place: the equator and the
 * Greenwich meridian run through Quito, London, Madrid and Accra, so empty() is wrong here.
 *
 * @param mixed $value Latitude or longitude, as received.
 * @return bool
 */
function wb_listora_has_coordinate( $value ): bool {
	return is_numeric( $value );
}

/**
 * Whether a latitude and longitude pair is a real place.
 *
 * Both must be given. Exactly 0,0 is not a place: it is what older imports
 * stored for a listing with an address and no coordinates. A single 0 is real
 * (see wb_listora_has_coordinate()). The SQL twin is Geo_Query::has_place_sql().
 *
 * @since 2.1.1
 *
 * @param mixed $lat Latitude, as stored or received.
 * @param mixed $lng Longitude, as stored or received.
 * @return bool
 */
function wb_listora_has_place( $lat, $lng ): bool {
	return wb_listora_has_coordinate( $lat )
		&& wb_listora_has_coordinate( $lng )
		&& ( 0.0 !== (float) $lat || 0.0 !== (float) $lng );
}

/**
 * Whether search args narrow the results at all.
 *
 * A search with only paging, sort or tracking parameters (utm_source)
 * matches every listing: saving it, or mailing alerts for it, is noise.
 *
 * @since 2.0.0
 *
 * @param array<string, mixed> $args Search_Engine args.
 * @return bool
 */
function wb_listora_search_has_filter( array $args ): bool {
	foreach ( \WBListora\Search\Search_Engine::FILTER_KEYS as $key ) {
		if ( ! empty( $args[ $key ] ) ) {
			return true;
		}
	}
	return false;
}


/**
 * The author a search may be narrowed to: the page address and REST share this rule.
 *
 * @since 2.2.0
 *
 * @param mixed $author Author ID, as received.
 * @return int 0 when it is not a number or the site switched the filter off.
 */
function wb_listora_resolve_author_filter( $author ): int {
	$author_id = is_numeric( $author ) ? max( 0, (int) $author ) : 0;
	if ( ! $author_id ) {
		return 0;
	}

	/**
	 * Whether the public `author` search filter is honoured.
	 *
	 * Return false to have it ignored, on the directory page and in REST, for
	 * sites that read it as member enumeration.
	 *
	 * @since 1.5.0
	 *
	 * @param bool $enabled   Whether to honour the filter.
	 * @param int  $author_id The requested author.
	 */
	return apply_filters( 'wb_listora_search_author_filter_enabled', true, $author_id ) ? $author_id : 0;
}

/**
 * "By <name>" for the author filter.
 *
 * An unknown ID, a member without a published listing and one without a
 * public name read the same, so walking the IDs names nobody who is not
 * already public in the directory.
 *
 * @since 2.2.0
 *
 * @param int $author_id Author ID.
 * @return string
 */
function wb_listora_author_filter_label( int $author_id ): string {
	$name = wb_listora_feature_enabled( 'owner_name' ) && count_user_posts( $author_id, 'listora_listing', true ) > 0
		? wb_listora_user_public_name( get_userdata( $author_id ) )
		: '';

	return '' === $name
		? __( 'By one member', 'wb-listora' )
		/* translators: %s: listing author's public name. */
		: sprintf( __( 'By %s', 'wb-listora' ), $name );
}

/**
 * Whether one member's listings are offered as a view of their own (the
 * directory link, the app's "Listed by" button).
 *
 * Not for a member who does not exist, an account deactivated or paused for
 * deletion, or when the viewer and the member have blocked each other. Their
 * listings stay in the directory: listings are businesses, only the member
 * view is held back. Not when the site switched the author filter off.
 *
 * @since 2.3.1
 *
 * @param int $user_id Member ID.
 * @param int $viewer  Viewer, the current user by default.
 * @return bool
 */
function wb_listora_author_listings_open( int $user_id, int $viewer = 0 ): bool {
	$viewer = $viewer ? $viewer : get_current_user_id();

	return get_userdata( $user_id )
		&& wb_listora_resolve_author_filter( $user_id )
		&& ! wb_listora_is_account_deactivated( $user_id )
		&& ! \WBListora\Privacy\Account_Deletion::is_paused( $user_id )
		&& ! ( $viewer && \WBListora\Core\Member_Blocks::is_blocked_pair( $viewer, $user_id ) );
}

/**
 * The directory, narrowed to one member's listings.
 *
 * @since 2.2.0
 *
 * @param int $user_id Member ID.
 * @return string '' when there is no directory page, or {@see wb_listora_author_listings_open()} says no.
 */
function wb_listora_get_author_listings_url( int $user_id ): string {
	if ( '' === wb_listora_get_page_url( 'directory' ) || ! wb_listora_author_listings_open( $user_id ) ) {
		return '';
	}

	return add_query_arg( wb_listora_url_args( array( 'author' => $user_id ) ), wb_listora_get_directory_url() );
}

/**
 * A search as a person would describe it: "pizza · Restaurant · Brooklyn".
 *
 * Keyword and filters only, with IDs and slugs turned into names; paging,
 * sort, alert settings and tracking parameters are left out. Search
 * analytics count searches and saved searches under this line.
 *
 * @since 2.0.0
 *
 * @param array<string, mixed> $args Search_Engine args.
 * @return string '' when the args filter nothing.
 */
function wb_listora_search_summary( array $args ): string {
	$names = static function ( $value, string $taxonomy ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : explode( ',', (string) $value ) as $item ) {
			$item = trim( (string) $item );
			if ( '' === $item || '0' === $item ) {
				continue;
			}
			$term  = is_numeric( $item ) ? get_term( (int) $item, $taxonomy ) : get_term_by( 'slug', $item, $taxonomy );
			$out[] = $term instanceof \WP_Term ? $term->name : $item;
		}
		return $out;
	};

	$parts = array( trim( (string) ( $args['keyword'] ?? '' ) ) );
	$parts = array_merge(
		$parts,
		$names( $args['type'] ?? '', 'listora_listing_type' ),
		$names( $args['category'] ?? '', 'listora_listing_cat' ),
		$names( $args['location'] ?? '', 'listora_listing_location' ),
		$names( $args['features'] ?? '', 'listora_listing_feature' ),
		$names( $args['tags'] ?? '', 'listora_listing_tag' )
	);
	if ( ! empty( $args['author'] ) ) {
		$parts[] = wb_listora_author_filter_label( (int) $args['author'] );
	}
	if ( ! empty( $args['min_rating'] ) ) {
		/* translators: %d: minimum star rating. */
		$parts[] = sprintf( _n( '%d+ star', '%d+ stars', (int) $args['min_rating'], 'wb-listora' ), (int) $args['min_rating'] );
	}
	$flags = array(
		'open_now'      => __( 'Open now', 'wb-listora' ),
		'featured_only' => __( 'Featured', 'wb-listora' ),
		'verified_only' => __( 'Verified', 'wb-listora' ),
	);
	foreach ( $flags as $key => $label ) {
		if ( ! empty( $args[ $key ] ) ) {
			$parts[] = $label;
		}
	}
	if ( wb_listora_has_coordinate( $args['lat'] ?? null ) || ! empty( $args['bounds'] ) ) {
		$parts[] = __( 'Near a location', 'wb-listora' );
	}
	$dates = array(
		'today'         => __( 'Today', 'wb-listora' ),
		'weekend'       => __( 'This weekend', 'wb-listora' ),
		'happening_now' => __( 'Happening now', 'wb-listora' ),
	);
	if ( isset( $dates[ (string) ( $args['date_filter'] ?? '' ) ] ) ) {
		$parts[] = $dates[ (string) $args['date_filter'] ];
	}
	if ( ! empty( $args['date_from'] ) || ! empty( $args['date_to'] ) ) {
		$parts[] = trim( (string) ( $args['date_from'] ?? '' ) . ' – ' . (string) ( $args['date_to'] ?? '' ), ' –' );
	}
	foreach ( (array) ( $args['field_filters'] ?? array() ) as $field => $value ) {
		$value = is_array( $value ) ? trim( implode( ' – ', array_filter( array_map( 'strval', $value ), static fn ( string $v ): bool => '' !== $v ) ) ) : (string) $value;
		if ( '' !== $value ) {
			$parts[] = $field . ': ' . $value;
		}
	}

	return implode( ' · ', array_values( array_filter( $parts, static fn ( $v ): bool => '' !== (string) $v ) ) );
}


if ( ! function_exists( 'wb_listora_search_args_from_query' ) ) {
	/**
	 * Normalise a stored query-string map to search-engine arg names.
	 *
	 * Strips the `listora_` prefix; when both `listora_x` and a bare `x` are
	 * present, the prefixed one wins. Saved searches store engine names, so
	 * rows saved before 1.9.0 and after it share one shape.
	 *
	 * @since 1.9.0
	 *
	 * @param array<string, mixed> $query Query-string pairs, e.g. a copy of the page URL's params.
	 * @return array<string, mixed>
	 */
	function wb_listora_search_args_from_query( array $query ) {
		$out = array();
		foreach ( $query as $key => $value ) {
			if ( 0 !== strpos( (string) $key, 'listora_' ) ) {
				$out[ (string) $key ] = $value;
			}
		}
		foreach ( $query as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'listora_' ) ) {
				$out[ substr( (string) $key, 8 ) ] = $value;
			}
		}

		return $out;
	}
}

/**
 * The request param a filterable field travels under.
 *
 * A field keyed like a directory argument (`type`, `category`, `page`, ...) shares
 * its name: on the page URL `listora_type` is the listing type, so a filterable
 * field keyed `type` read the type slug as its own value and the type tab
 * returned nothing. Those fields travel as `field_<key>`; every other field keeps
 * its key, so existing links and app requests are unchanged.
 *
 * @since 2.1.4
 *
 * @param string $field_key Field key.
 * @return string Param name, without the `listora_` page prefix.
 */
function wb_listora_field_filter_param( $field_key ) {
	$reserved = array_merge(
		\WBListora\Search\Search_Engine::FILTER_KEYS,
		array( 'page', 'per_page', 'sort', 'radius', 'featured', 'facets' )
	);

	return in_array( (string) $field_key, $reserved, true ) ? 'field_' . $field_key : (string) $field_key;
}

/**
 * Field filters as request params, for links that land on a filtered directory.
 *
 * @since 2.1.4
 *
 * @param array<string, mixed> $field_filters Field key => value, as wb_listora_field_filters() returns.
 * @return array<string, mixed> Param => value; ranges become `<param>_min` / `<param>_max`.
 */
function wb_listora_field_filter_params( array $field_filters ) {
	$out = array();
	foreach ( $field_filters as $field_key => $value ) {
		$param = wb_listora_field_filter_param( (string) $field_key );
		if ( is_array( $value ) && ( isset( $value['min'] ) || isset( $value['max'] ) ) ) {
			$out[ $param . '_min' ] = (string) ( $value['min'] ?? '' );
			$out[ $param . '_max' ] = (string) ( $value['max'] ?? '' );
		} else {
			$out[ $param ] = is_array( $value ) ? implode( ',', $value ) : $value;
		}
	}

	return $out;
}

/**
 * The listing type of a directory that has listings of one type only.
 *
 * Such a directory has no type tabs, so nothing names the type in the address or a request.
 *
 * @since 2.3.0
 *
 * @return string Type slug, or '' when listings of several types, or none, are published.
 */
function wb_listora_only_listing_type(): string {
	$slugs = get_terms(
		array(
			'taxonomy'   => 'listora_listing_type',
			'hide_empty' => true,
			'fields'     => 'slugs',
		)
	);
	$types = is_array( $slugs ) ? array_intersect_key( \WBListora\Core\Listing_Type_Registry::instance()->get_active(), array_flip( $slugs ) ) : array();

	return 1 === count( $types ) ? (string) array_key_first( $types ) : '';
}

/**
 * A searched category (id, slug or name) as a field condition reads it: its id and every parent above it.
 *
 * @since 2.3.1
 *
 * @param int|string $category Category id, slug or name; empty for all categories.
 * @return string[]
 */
function wb_listora_search_category_ids( $category ): array {
	return \WBListora\Core\Field::category_condition_values( array( \WBListora\Search\Search_Engine::resolve_term_id( $category, 'listora_listing_cat' ) ) );
}

/**
 * Per-type field filters from a set of request params.
 *
 * Any param named after a filterable field of the type (see wb_listora_field_filter_param()) becomes a filter;
 * `<key>_min` / `<key>_max` make a range and a comma list a multi-value. Used by the REST search route and the page URL.
 *
 * @since 2.1.1
 *
 * @param string               $type   Listing type slug; '' means the directory's only type, or no filters when it has several.
 * @param array<string, mixed> $params Raw params. On a page URL the keys carry the `listora_` prefix;
 *                                     the bare key is read too.
 * @param int|string|null      $category Category searched in, '' for all. A field that is not shown for it does not
 *                                     filter. null reads every field.
 * @return array<string, mixed> Field key => value | list | {min, max}.
 */
function wb_listora_field_filters( $type, array $params, $category = null ) {
	$type         = '' === $type ? wb_listora_only_listing_type() : $type;
	$listing_type = '' === $type ? null : \WBListora\Core\Listing_Type_Registry::instance()->get( $type );
	if ( ! $listing_type ) {
		return array();
	}

	$read = static function ( $key ) use ( $params ) {
		foreach ( array( 'listora_' . $key, $key ) as $name ) {
			if ( isset( $params[ $name ] ) && '' !== $params[ $name ] ) {
				return $params[ $name ];
			}
		}
		return null;
	};

	$category_ids = null === $category ? null : wb_listora_search_category_ids( $category );
	$filters      = array();
	foreach ( $listing_type->get_filterable_fields() as $field ) {
		if ( null !== $category_ids && ! $field->applies_to_category( $category_ids ) ) {
			continue;
		}
		$key   = $field->get_key();
		$param = wb_listora_field_filter_param( $key );
		$value = $read( $param );
		$min   = $read( $param . '_min' );
		$max   = $read( $param . '_max' );

		if ( null !== $min || null !== $max ) {
			$filters[ $key ] = array(
				'min' => null === $min ? '' : $min,
				'max' => null === $max ? '' : $max,
			);
		} elseif ( null === $value ) {
			continue;
		} elseif ( is_array( $value ) ) {
			$filters[ $key ] = array_map( 'wb_listora_clean_line', $value );
		} elseif ( false !== strpos( (string) $value, ',' ) ) {
			$filters[ $key ] = array_map( 'trim', array_map( 'wb_listora_clean_line', explode( ',', (string) $value ) ) );
		} else {
			$filters[ $key ] = wb_listora_clean_line( $value );
		}
	}

	return $filters;
}

if ( ! function_exists( 'wb_listora_search_args_from_url' ) ) {
	/**
	 * Build Search_Engine args from the current request's URL filters.
	 *
	 * Read-only public filtering, so no nonce; every value is sanitized here
	 * and the engine re-validates.
	 *
	 * @since 1.5.0
	 *
	 * @param array<string, mixed> $overrides Values that win over the URL, e.g.
	 *                                        a `type` pinned by a block
	 *                                        attribute, or `per_page`.
	 * @return array<string, mixed> Args accepted by
	 *                              \WBListora\Search\Search_Engine::search().
	 */
	function wb_listora_search_args_from_url( array $overrides = array() ) {
		$text = static function ( $name ) {
			$value = wb_listora_url_arg( $name );
			return is_array( $value ) ? '' : wb_listora_clean_line( $value );
		};
		$key  = static function ( $name ) {
			$value = wb_listora_url_arg( $name );
			return is_array( $value ) ? '' : sanitize_key( $value );
		};

		$args = array(
			'type'          => $key( 'type' ),
			'keyword'       => $text( 'keyword' ),
			// Category and location accept a slug, a numeric term ID, or (for
			// location) free-form geo text. Pass the raw string through - the
			// engine resolves it and falls back to geo-text matching.
			'category'      => $text( 'category' ),
			'location'      => $text( 'location' ),
			'features'      => $text( 'features' ),
			// Tag chips on a listing detail page link to `?listora_tags=<slug>`;
			// read here so the server render is already filtered, without JS.
			'tags'          => $text( 'tags' ),
			'min_rating'    => wb_listora_feature_enabled( 'reviews' ) ? (int) $text( 'min_rating' ) : 0,
			'date_filter'   => $key( 'date_filter' ),
			'date_from'     => $text( 'date_from' ),
			'date_to'       => $text( 'date_to' ),
			'open_now'      => '1' === $text( 'open_now' ),
			// "See all" on the Featured block links here with listora_featured=1.
			'featured_only' => '1' === $text( 'featured' ),
			// Prefixed name only: a bare `author` is WordPress's own archive query.
			'author'        => wb_listora_resolve_author_filter( sanitize_text_field( wp_unslash( $_GET['listora_author'] ?? '' ) ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filtering.
		);

		$bounds = wb_listora_search_bounds_from_url();
		if ( $bounds ) {
			$args['bounds'] = $bounds;
		}

		$merged = array_merge( $args, wb_listora_search_geo_from_url(), $overrides );

		// Type fields (Cuisine, Price Range...) ride the URL as listora_<field_key>; without this the
		// filter panel showed the choice and the grid ignored it.
		if ( ! isset( $merged['field_filters'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filtering; the helper sanitises every value.
			$merged['field_filters'] = wb_listora_field_filters( (string) ( $merged['type'] ?? '' ), wp_unslash( $_GET ), $merged['category'] ?? '' );
		}

		return $merged;
	}
}

if ( ! function_exists( 'wb_listora_search_geo_from_url' ) ) {
	/**
	 * Parse a "Near me" centre and radius from the URL.
	 *
	 * Empty unless both coordinates are present and in range. The radius falls
	 * back to the owner's Near me radius and is clamped to the settings bounds.
	 *
	 * @since 1.9.1
	 *
	 * @return array{lat?:float,lng?:float,radius?:int}
	 */
	function wb_listora_search_geo_from_url() {
		$lat = wb_listora_url_arg( 'lat' );
		$lng = wb_listora_url_arg( 'lng' );
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || abs( (float) $lat ) > 90 || abs( (float) $lng ) > 180 ) {
			return array();
		}

		$radius = wb_listora_url_arg( 'radius' );
		$radius = is_numeric( $radius ) ? (int) $radius : (int) wb_listora_get_setting( 'near_me_radius' );

		return array(
			'lat'    => (float) $lat,
			'lng'    => (float) $lng,
			'radius' => max( 1, min( 500, $radius ) ),
		);
	}
}

if ( ! function_exists( 'wb_listora_search_bounds_from_url' ) ) {
	/**
	 * Parse the map viewport bounds from the URL.
	 *
	 * Returns an empty array unless all four corners are present - a partial
	 * box would silently constrain the query to a nonsense region.
	 *
	 * @since 1.5.0
	 *
	 * @return array{ne_lat?:float,ne_lng?:float,sw_lat?:float,sw_lng?:float}
	 */
	function wb_listora_search_bounds_from_url() {
		$raw = wb_listora_url_arg( 'bounds' ); // Every value is cast to float below.
		if ( ! is_array( $raw ) ) {
			return array();
		}

		if ( ! isset( $raw['ne_lat'], $raw['ne_lng'], $raw['sw_lat'], $raw['sw_lng'] ) ) {
			return array();
		}

		return array(
			'ne_lat' => (float) $raw['ne_lat'],
			'ne_lng' => (float) $raw['ne_lng'],
			'sw_lat' => (float) $raw['sw_lat'],
			'sw_lng' => (float) $raw['sw_lng'],
		);
	}
}

if ( ! function_exists( 'wb_listora_search_sort_from_url' ) ) {
	/**
	 * Resolve the sort key from the URL against the allowlist.
	 *
	 * Defence in depth: an unknown value falls back to the default rather than
	 * reaching the engine's ORDER BY mapping.
	 *
	 * @since 1.5.0
	 *
	 * @param string $default Fallback when absent or not allowed.
	 * @return string
	 */
	function wb_listora_search_sort_from_url( $default = 'featured' ) {
		$allowed = array( 'featured', 'newest', 'rating', 'price_asc', 'price_desc', 'most_reviewed', 'alphabetical', 'distance', 'relevance' );

		if ( ! wb_listora_feature_enabled( 'reviews' ) ) {
			$allowed = array_diff( $allowed, array( 'rating', 'most_reviewed' ) );
		}

		$sort = wb_listora_url_arg( 'sort' );
		$sort = is_array( $sort ) ? '' : sanitize_key( $sort );

		return in_array( $sort, $allowed, true ) ? $sort : $default;
	}
}
