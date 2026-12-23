<?php
/**
 * Login wall for a private community.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the directory from visitors who may not see it.
 *
 * Off by default. A host plugin (BuddyNext's Private Community switch) or Pro's
 * Private and Coming Soon modes turn it on. The one question is
 * wb_listora_content_walled(); every surface that can show listing data asks it.
 *
 * It sits on requests only (a page, a block, a REST call, a feed), never in the
 * shared queries: expiry, reminders and alerts run as user 0.
 *
 * @since 2.2.0
 */
final class Content_Wall {

	/**
	 * Post types behind the wall.
	 */
	const POST_TYPES = array( 'listora_listing', 'listora_need' );

	/**
	 * Hook every surface.
	 *
	 * @return void
	 */
	public static function init(): void {
		// After the emailed links (0) and Pro's own screens (1), before its landing pages (5) and redirect_canonical() (10).
		add_action( 'template_redirect', array( self::class, 'guard_page' ), 2 );
		add_filter( 'redirect_canonical', array( self::class, 'guard_canonical' ) );
		// Late: this names the types to search. A wall that runs after it and only expects "everything" (Career Board's) would
		// find its own type named and close the whole search page.
		add_action( 'pre_get_posts', array( self::class, 'guard_search' ), 20 );
		add_filter( 'pre_render_block', array( self::class, 'guard_block' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( self::class, 'guard_shortcode' ), 10, 2 );
		add_filter( 'query_loop_block_query_vars', array( self::class, 'guard_query' ) );
		add_filter( 'rest_dispatch_request', array( self::class, 'guard_rest' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'rest_cache_rule' ), 10, 3 );
		add_filter( 'rest_post_search_query', array( self::class, 'guard_query' ) );
		add_filter( 'rest_term_search_query', array( self::class, 'guard_term_query' ) );
		add_filter( 'rest_attachment_query', array( self::class, 'guard_media' ) );
		add_filter( 'posts_where', array( self::class, 'without_walled_media' ), 10, 2 );
		add_filter( 'oembed_request_post_id', array( self::class, 'guard_oembed' ) );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'guard_sitemap' ) );
		add_filter( 'wp_sitemaps_taxonomies', array( self::class, 'guard_sitemap' ) );
		// Yoast and Rank Math ask the same question with the same arguments.
		add_filter( 'wpseo_sitemap_exclude_post_type', array( self::class, 'guard_seo_sitemap' ), 10, 2 );
		add_filter( 'wpseo_sitemap_exclude_taxonomy', array( self::class, 'guard_seo_sitemap' ), 10, 2 );
		add_filter( 'rank_math/sitemap/exclude_post_type', array( self::class, 'guard_seo_sitemap' ), 10, 2 );
		add_filter( 'rank_math/sitemap/exclude_taxonomy', array( self::class, 'guard_seo_sitemap' ), 10, 2 );
		// Rank Math would go on serving the copy it stored while the directory was open.
		add_filter( 'rank_math/sitemap/enable_caching', static fn( $enabled ) => $enabled && ! wb_listora_content_walled( 0 ) );
		add_filter( 'bp_activity_get_where_conditions', array( self::class, 'guard_activity' ) );
	}

	/**
	 * Why the directory is not shown, in the visitor's terms.
	 *
	 * @return string
	 */
	private static function message(): string {
		if ( ! is_user_logged_in() ) {
			$message = __( 'This directory is for members. Sign in to see it.', 'wb-listora' );
		} elseif ( '' !== self::hold_page_url() ) {
			$message = __( 'Finish setting up your account to see this directory.', 'wb-listora' );
		} else {
			$message = __( 'Your account does not have access to this directory. Contact the site owner if you think this is a mistake.', 'wb-listora' );
		}

		/**
		 * Filter what a visitor reads when the directory is not shown to them.
		 *
		 * @since 2.2.0
		 *
		 * @param string $message Message.
		 */
		return (string) apply_filters( 'wb_listora_content_wall_message', $message );
	}

	/**
	 * Where the signed-in member clears what keeps them out, such as an unconfirmed email. '' when nothing does.
	 *
	 * @return string
	 */
	private static function hold_page_url(): string {
		/**
		 * Filter the page where a member the site refused can fix it themselves.
		 *
		 * Asked only for a signed-in member who is refused. An address on another site is ignored.
		 *
		 * @since 2.2.0
		 *
		 * @param string $url Default '': the member is told to contact the site owner.
		 */
		return wp_validate_redirect( (string) apply_filters( 'wb_listora_hold_page_url', '' ), '' );
	}

	/**
	 * Listora taxonomies.
	 *
	 * @return string[]
	 */
	private static function taxonomies(): array {
		return array_filter( get_taxonomies(), static fn( $name ) => str_starts_with( $name, 'listora' ) );
	}

	/**
	 * Directory pages, archives, embeds and feeds: a guest signs in and comes
	 * back; a member the site refused is sent to fix it when they can, else told so.
	 *
	 * @return void
	 */
	public static function guard_page(): void {
		// The page first: the answer can cost a membership check, and most pages are not ours.
		if ( ! self::is_directory_page() || ! wb_listora_content_walled() ) {
			return;
		}

		nocache_headers();
		$hold = is_user_logged_in() && ! is_feed() && ! is_embed() ? self::hold_page_url() : '';
		if ( '' !== $hold ) {
			wp_safe_redirect( $hold );
			exit;
		}
		if ( is_user_logged_in() || is_feed() || is_embed() ) {
			wp_die( esc_html( self::message() ), '', array( 'response' => (int) rest_authorization_required_code() ) );
		}
		// The full address, as core's auth_redirect() builds it: home_url() would double the folder of a site in one.
		$here = set_url_scheme( 'http://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) . esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- defaulted with ??.
		wp_safe_redirect( add_query_arg( 'redirect_to', rawurlencode( $here ), wb_listora_login_url() ) );
		exit;
	}

	/**
	 * Whether this front-end request shows the directory.
	 *
	 * Generous on purpose: the failure that matters is a directory page left
	 * open. A page that mentions listings is not one; a page that renders them is.
	 *
	 * @return bool
	 */
	public static function is_directory_page(): bool {
		// The query var also catches ?post_type[]=listora_listing, which WordPress renders as the blog home.
		// WordPress answers ?p=<number> of a listing with "not found", then redirects to its address, which holds its name.
		$is_directory = ( is_singular() && self::is_walled_post( (int) get_queried_object_id() ) )
			|| self::is_walled_post( (int) max( get_query_var( 'p' ), get_query_var( 'page_id' ), get_query_var( 'attachment_id' ) ) )
			|| array_intersect( array_merge( self::POST_TYPES, array( 'any' ) ), (array) get_query_var( 'post_type' ) )
			|| is_tax( self::taxonomies() );

		if ( ! $is_directory && is_singular() ) {
			$post         = get_post();
			$is_directory = $post instanceof \WP_Post
				&& ( false !== strpos( $post->post_content, '[listora' ) || self::has_listora_block( $post->post_content ) );
		}

		/**
		 * Filter whether this front-end request shows the directory.
		 *
		 * An add-on that prints listings on its own pages answers true there.
		 *
		 * @since 2.2.0
		 *
		 * @param bool $is_directory Whether the login wall covers this page.
		 */
		return (bool) apply_filters( 'wb_listora_is_directory_page', (bool) $is_directory );
	}

	/**
	 * Whether this is a listing or need, or a file attached to one: its address starts with the listing's.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_walled_post( int $post_id ): bool {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			$post_id = (int) wp_get_post_parent_id( $post_id );
		}
		return $post_id > 0 && in_array( get_post_type( $post_id ), self::POST_TYPES, true );
	}

	/**
	 * Do not complete part of a listing's name into its address. The visitor gets the plain
	 * "not found": a login page would confirm that the name exists.
	 *
	 * @param string|false $url Where WordPress is about to redirect.
	 * @return string|false
	 */
	public static function guard_canonical( $url ) {
		if ( ! $url || ! wb_listora_content_walled() ) {
			return $url;
		}
		// With plain permalinks the address is ?listora_listing=<name>, which url_to_postid() does not read.
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return array_intersect_key( $query, array_flip( self::POST_TYPES ) ) || self::is_walled_post( url_to_postid( $url ) ) ? false : $url;
	}

	/**
	 * Whether block content renders a Listora block, also inside a synced pattern.
	 *
	 * @param string $content Block markup.
	 * @param int    $depth   Guard for patterns inside patterns.
	 * @return bool
	 */
	private static function has_listora_block( string $content, int $depth = 0 ): bool {
		if ( false !== strpos( $content, '<!-- wp:listora/' ) || false !== strpos( $content, '<!-- wp:listora-pro/' ) ) {
			return true;
		}
		if ( $depth > 3 || ! preg_match_all( '/<!-- wp:block \{"ref":(\d+)/', $content, $matches ) ) {
			return false;
		}
		foreach ( array_unique( array_map( 'intval', $matches[1] ) ) as $ref ) {
			$pattern = get_post( $ref );
			if ( $pattern && 'wp_block' === $pattern->post_type && self::has_listora_block( (string) $pattern->post_content, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Site search lists nothing from behind the wall; the rest of the results stay.
	 *
	 * @param \WP_Query $query Query.
	 * @return void
	 */
	public static function guard_search( $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_search() ) {
			return;
		}
		$types = $query->get( 'post_type' );
		if ( empty( $types ) || 'any' === $types ) {
			$types = array_values( get_post_types( array( 'exclude_from_search' => false ) ) );
		}
		$open = array_values( array_diff( (array) $types, self::POST_TYPES ) );
		// Only listings were asked for: that is a directory page, and guard_page() answers it.
		if ( ! $open || count( $open ) === count( (array) $types ) || ! wb_listora_content_walled() ) {
			return;
		}

		/**
		 * Filter whether site search hides listings from a visitor behind the wall.
		 *
		 * @since 2.2.0
		 *
		 * @param bool $hide Default true.
		 */
		if ( apply_filters( 'wb_listora_content_wall_hide_from_search', true ) ) {
			$query->set( 'post_type', $open );
		}
	}

	/**
	 * Take the post types behind the wall out of a query (REST search, the core
	 * Query Loop block).
	 *
	 * @param array<string, mixed> $args WP_Query args.
	 * @return array<string, mixed>
	 */
	public static function guard_query( $args ) {
		return self::without( $args, 'post_type', self::POST_TYPES, 'post__in' );
	}

	/**
	 * The same for a REST search of terms.
	 *
	 * @param array<string, mixed> $args WP_Term_Query args.
	 * @return array<string, mixed>
	 */
	public static function guard_term_query( $args ) {
		return self::without( $args, 'taxonomy', self::taxonomies(), 'include' );
	}

	/**
	 * Remove walled names from one query argument; with none left, find nothing.
	 *
	 * @param array<string, mixed> $args   Query args.
	 * @param string               $key    Argument that names the types.
	 * @param string[]             $walled Names behind the wall.
	 * @param string               $ids    Argument that limits the query to ids.
	 * @return array<string, mixed>
	 */
	private static function without( $args, string $key, array $walled, string $ids ) {
		$types = (array) ( $args[ $key ] ?? array() );
		$open  = array_values( array_diff( $types, $walled ) );
		if ( count( $open ) === count( $types ) || ! wb_listora_content_walled() ) {
			return $args;
		}
		$args[ $key ] = $open;
		if ( ! $open ) {
			$args[ $key ] = $types;
			$args[ $ids ] = array( 0 );
		}
		return $args;
	}

	/**
	 * A Listora block renders nothing, wherever it is placed (a page read over
	 * REST, a feed, a template).
	 *
	 * @param string|null          $html  Output so far; null renders the block.
	 * @param array<string, mixed> $block Parsed block.
	 * @return string|null
	 */
	public static function guard_block( $html, $block ) {
		$name = (string) ( $block['blockName'] ?? '' );
		$ours = str_starts_with( $name, 'listora/' ) || str_starts_with( $name, 'listora-pro/' );
		return $ours && wb_listora_content_walled() ? '' : $html;
	}

	/**
	 * Same for a classic `[listora...]` shortcode.
	 *
	 * @param false|string $output Output so far; false runs the shortcode.
	 * @param string       $tag    Shortcode tag.
	 * @return false|string
	 */
	public static function guard_shortcode( $output, $tag ) {
		return str_starts_with( (string) $tag, 'listora' ) && wb_listora_content_walled() ? '' : $output;
	}

	/**
	 * Whether a REST route is behind the wall: listora/v1, and core's routes for
	 * the Listora post types and taxonomies.
	 *
	 * @param string $route Route pattern the request matched, or the route itself.
	 * @return bool
	 */
	private static function covers( string $route ): bool {
		$prefixes = array( '/' . WB_LISTORA_REST_NAMESPACE );
		foreach ( array_merge( array_map( 'get_post_type_object', self::POST_TYPES ), array_map( 'get_taxonomy', self::taxonomies() ) ) as $type ) {
			if ( $type ) {
				$prefixes[] = '/wp/v2/' . ( $type->rest_base ? $type->rest_base : $type->name );
			}
		}
		if ( ! self::under( $route, $prefixes ) ) {
			return false;
		}

		/**
		 * Filter the REST routes that stay open behind the login wall.
		 *
		 * @since 2.2.0
		 *
		 * @param string[] $open  Route prefixes.
		 * @param string   $route Requested route.
		 */
		$open = (array) apply_filters(
			'wb_listora_content_wall_open_routes',
			array(
				// What the app needs before anyone is signed in.
				'/listora/v1/auth',
				'/listora/v1/settings/app-config',
				// A member the site refused can still deactivate or delete their account; a guest gets this route's own 401.
				'/listora/v1/me',
				// Called from outside a session (an emailed link, a payment provider); each checks its own token.
				'/listora/v1/credits/receipt/by-token',
				'/listora/v1/unsubscribe',
				'/listora/v1/submission/verify',
				'/listora/v1/submission/resend-verification',
				'/listora/v1/webhooks/payment',
			),
			$route
		);
		return ! self::under( $route, $open );
	}

	/**
	 * Whether a route is one of these prefixes or below it, in any letter case.
	 *
	 * @param string   $route    Route.
	 * @param string[] $prefixes Prefixes.
	 * @return bool
	 */
	private static function under( string $route, array $prefixes ): bool {
		$route = strtolower( '/' . trim( $route, "/ \n" ) . '/' );
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $route, strtolower( '/' . trim( (string) $prefix, '/' ) . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuse a REST request for what is behind the wall: 401 to a guest (the app
	 * offers sign-in), 403 to a member the site refused (the app ends the
	 * session on a 401).
	 *
	 * On `rest_dispatch_request` to judge the route WordPress matched: the typed
	 * one can differ by letter case or a trailing newline. Batch requests pass
	 * through here too.
	 *
	 * @param mixed            $result  Response so far.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $route   Route pattern the request matched.
	 * @return mixed
	 */
	public static function guard_rest( $result, $request, $route ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- filter signature.
		$covered = self::covers( (string) $route )
			|| ( 0 === strpos( (string) $route, '/wp/v2/media/' ) && self::is_walled_post( (int) $request['id'] ) )
			// The page head an SEO plugin gives for an address: a listing's title, description and photo. Closed for
			// every address: each plugin reads the request its own way, so no check here can tell which page it shows.
			|| in_array( $route, array( '/yoast/v1/get_head', '/rankmath/v1/getHead' ), true );
		if ( null !== $result || ! $covered || ! wb_listora_content_walled() ) {
			return $result;
		}
		return new \WP_Error( 'listora_login_required', self::message(), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * While the wall is up, no shared cache keeps an answer about what is behind it.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_cache_rule( $response, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- filter signature.
		if ( self::covers( $request->get_route() ) && wb_listora_content_walled( 0 ) ) {
			$response->header( 'Cache-Control', $response->is_error() ? 'no-store' : 'private, no-cache' );
		}
		return $response;
	}

	/**
	 * No link preview for a listing. Not 0: get_post( 0 ) is whichever post is
	 * loaded at the time.
	 *
	 * @param int $post_id Post the link points at.
	 * @return int
	 */
	public static function guard_oembed( $post_id ) {
		return self::is_walled_post( (int) $post_id ) && wb_listora_content_walled() ? -1 : $post_id;
	}

	/**
	 * The media list leaves out a listing's photos: each one's link holds the listing's name.
	 *
	 * @param array<string, mixed> $args Media query arguments.
	 * @return array<string, mixed>
	 */
	public static function guard_media( $args ) {
		if ( wb_listora_content_walled() ) {
			$args['listora_walled_media'] = true;
		}
		return $args;
	}

	/**
	 * The SQL half of guard_media(): in the query, so the page count stays right.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function without_walled_media( $where, $query ) {
		if ( ! $query->get( 'listora_walled_media' ) ) {
			return $where;
		}
		global $wpdb;
		$types = "'" . implode( "','", array_map( 'esc_sql', self::POST_TYPES ) ) . "'";
		return $where . " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} listora_parent WHERE listora_parent.ID = {$wpdb->posts}.post_parent AND listora_parent.post_type IN ( {$types} ) )";
	}

	/**
	 * No sitemap for what is behind the wall.
	 *
	 * @param array<string, object> $types Post types or taxonomies, by name.
	 * @return array<string, object>
	 */
	public static function guard_sitemap( $types ) {
		return wb_listora_content_walled()
			? array_diff_key( $types, array_flip( self::POST_TYPES ), array_flip( self::taxonomies() ) )
			: $types;
	}

	/**
	 * The same for an SEO plugin's sitemap. Judged as a guest: one file serves everybody.
	 *
	 * @param bool   $exclude Whether it is left out already.
	 * @param string $name    Post type or taxonomy.
	 * @return bool
	 */
	public static function guard_seo_sitemap( $exclude, $name ) {
		return $exclude || ( in_array( $name, array_merge( self::POST_TYPES, self::taxonomies() ), true ) && wb_listora_content_walled( 0 ) );
	}

	/**
	 * No Listora items (new listing, claim, review) in BuddyPress streams and feeds.
	 *
	 * @param array<string, string> $where SQL WHERE fragments.
	 * @return array<string, string>
	 */
	public static function guard_activity( $where ) {
		if ( wb_listora_content_walled() ) {
			$where['listora_hidden'] = "a.component != 'listora'";
		}
		return $where;
	}
}
