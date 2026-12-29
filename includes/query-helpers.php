<?php
/**
 * Request, query and listing helpers: the second half of the public helper surface in helpers.php.
 *
 * @package WBListora
 * @since   2.1.3
 */

defined( 'ABSPATH' ) || exit;

/**
 * A listing's rating as it may be shown: nothing when its type has reviews off.
 *
 * @since 2.1.3
 *
 * @param int   $listing_id Listing ID.
 * @param float $average    Stored average.
 * @param int   $count      Stored review count.
 * @return array{average: float, count: int}
 */
function wb_listora_public_rating( int $listing_id, float $average, int $count ): array {
	$on = wb_listora_listing_reviews_enabled( $listing_id );
	return array(
		'average' => $on ? round( $average, 1 ) : 0.0,
		'count'   => $on ? $count : 0,
	);
}

/**
 * Where an email sends a member to change which emails they get: the dashboard
 * profile with Email Notifications open.
 *
 * @since 2.1.3
 *
 * @return string
 */
function wb_listora_email_preferences_url(): string {
	// `section` repeats the anchor because a sign-in redirect keeps the query but drops the anchor.
	return add_query_arg(
		array(
			'tab'     => 'profile',
			'section' => 'notifications',
		),
		wb_listora_get_dashboard_url()
	) . '#listora-notifications';
}

/**
 * Whether the current user is still being asked to run Listora's setup. Other
 * start-up notices wait while this is true, so an owner reads one at a time.
 *
 * @since 2.1.3
 *
 * @return bool
 */
function wb_listora_setup_prompt_pending(): bool {
	return current_user_can( 'manage_listora_settings' )
		&& ! wb_listora_is_setup_complete()
		&& ! get_user_meta( get_current_user_id(), \WBListora\Admin\Activation_Redirect::USER_DISMISS, true );
}

/**
 * Count one hit against a rate-limited action (Free's limiter, for add-ons).
 *
 * Actions and their caps live in Rate_Limiter::DEFAULTS; tune them with
 * `wb_listora_rate_limit_config`. An unknown action is not limited.
 *
 * @since 2.0.0
 *
 * @param string $action Action key, e.g. 'review_photo'.
 * @return true|\WP_Error 429 listora_rate_limit with data.retry_after in seconds.
 */
function wb_listora_rate_limit( string $action ) {
	return \WBListora\Rate_Limiter::check( $action );
}

/**
 * Move a list past its last page back to the last page.
 *
 * A stale or shared ?paged=99 should show the last real page, not an empty
 * state while rows exist. Updates `paged` and `offset` in an Admin_Table state.
 *
 * @since 2.0.0
 *
 * @param array<string, mixed> $state Admin_Table::request() state (paged, per_page, offset).
 * @param int                  $total Rows matching the current filters.
 * @return bool True when the page moved and the caller should query again.
 */
function wb_listora_clamp_paged( array &$state, int $total ): bool {
	$last = max( 1, (int) ceil( $total / max( 1, (int) $state['per_page'] ) ) );
	if ( $total < 1 || (int) $state['paged'] <= $last ) {
		return false;
	}
	$state['paged']  = $last;
	$state['offset'] = ( $last - 1 ) * (int) $state['per_page'];
	return true;
}

/**
 * Rows a WP_Query matches, for a page that came back empty.
 *
 * WP_Query skips its found-rows count when a page has no posts, so a page
 * past the end reports 0 total. One cheap ID-only query gets the real total.
 *
 * @since 2.0.0
 *
 * @param array<string, mixed> $args WP_Query args.
 * @return int
 */
function wb_listora_query_total( array $args ): int {
	$args['paged']          = 1;
	$args['posts_per_page'] = 1;
	$args['fields']         = 'ids';
	$args['no_found_rows']  = false;
	return (int) ( new \WP_Query( $args ) )->found_posts;
}

/**
 * A counter that resets a fixed time after its first hit.
 *
 * Unlike re-setting a transient on every hit (which restarts the window),
 * the window start is kept, so a limit answers with the seconds left.
 *
 * @since 2.0.0
 *
 * @param string $key    Transient key.
 * @param int    $window Window length in seconds.
 * @param bool   $add    Count one hit.
 * @return array{count: int, wait: int} Hits so far, seconds until the window ends.
 */
function wb_listora_window_counter( string $key, int $window, bool $add = false ): array {
	$hit   = get_transient( $key );
	$count = is_array( $hit ) ? (int) ( $hit['n'] ?? 0 ) : (int) $hit; // An integer is a counter stored before 2.0.0.
	$start = is_array( $hit ) ? (int) ( $hit['t'] ?? time() ) : time();
	$wait  = max( 1, $start + $window - time() );
	if ( $add ) {
		++$count;
		set_transient(
			$key,
			array(
				'n' => $count,
				't' => $start,
			),
			$wait
		);
	}
	return array(
		'count' => $count,
		'wait'  => $wait,
	);
}

/**
 * A Listora (Free or Pro) asset URL with `ver` set to the file's modified time.
 *
 * Hooked only on -dev builds; a release keeps the plugin version.
 *
 * @since 2.0.0
 *
 * @param string|false $src Asset URL.
 * @return string|false
 */
function wb_listora_dev_asset_version( $src ) {
	if ( ! is_string( $src ) || false === strpos( $src, '/plugins/wb-listora' ) ) {
		return $src;
	}
	$file = WP_PLUGIN_DIR . '/' . ltrim( (string) wp_parse_url( substr( $src, strpos( $src, '/plugins/' ) + 9 ), PHP_URL_PATH ), '/' );
	return is_readable( $file ) ? add_query_arg( 'ver', (string) filemtime( $file ), $src ) : $src;
}

/**
 * The one gate for every action on an existing review: it exists, and reviews
 * are on for its listing (site switch and type).
 *
 * Votes, reports and replies also need the review to be published, since
 * nobody but its author and moderators can see a pending one. Edits and photo
 * uploads by the author do not.
 *
 * @since 2.0.0
 *
 * @param int  $review_id     Review ID.
 * @param bool $approved_only Also require an approved review.
 * @return true|\WP_Error 404 listora_not_found, 403 listora_reviews_disabled or listora_review_not_approved.
 */
function wb_listora_review_gate( int $review_id, bool $approved_only = false ) {
	global $wpdb;
	$table = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one row by primary key; table name from the trusted prefix.
	$review = $wpdb->get_row( $wpdb->prepare( "SELECT listing_id, status FROM {$table} WHERE id = %d", $review_id ) );
	if ( ! $review ) {
		return new \WP_Error( 'listora_not_found', __( 'Review not found.', 'wb-listora' ), array( 'status' => 404 ) );
	}
	if ( ! wb_listora_listing_reviews_enabled( (int) $review->listing_id ) ) {
		return new \WP_Error( 'listora_reviews_disabled', __( 'Reviews are currently disabled on this site.', 'wb-listora' ), array( 'status' => 403 ) );
	}
	if ( $approved_only && 'approved' !== $review->status ) {
		return new \WP_Error( 'listora_review_not_approved', __( 'This review is not published yet.', 'wb-listora' ), array( 'status' => 403 ) );
	}
	return true;
}

if ( ! function_exists( 'wb_listora_user_can_edit_listing' ) ) {
	/**
	 * Whether a user may edit a listing from the frontend form or the submit API.
	 *
	 * The listing's author, or anyone who can edit others' posts. One rule for
	 * the edit form, POST /submit with listing_id and PUT /submit/{id}: the form
	 * let an admin open a member's listing while the save routes were author-only,
	 * so the admin's save fell through to "create" and hit the duplicate check
	 * against the listing itself.
	 *
	 * @since 1.9.1
	 *
	 * @param \WP_Post|int $post    Listing post or ID.
	 * @param int|null     $user_id User to check, or null for the current user.
	 * @return bool
	 */
	function wb_listora_user_can_edit_listing( $post, $user_id = null ) {
		$post    = get_post( $post );
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( ! $post || 'listora_listing' !== $post->post_type || ! $user_id ) {
			return false;
		}

		return (int) $post->post_author === $user_id || wb_listora_user_can_moderate_listings( $user_id );
	}
}

/**
 * Whether a member may buy a Featured upgrade for a listing themselves.
 *
 * The button on the listing page and the REST route both ask, so hiding the button can
 * never leave the route open. Staff are not asked: featuring is their editorial call.
 *
 * @since 2.1.2
 *
 * @param int $listing_id Listing ID.
 * @param int $user_id    Member, 0 for the current user.
 * @return bool
 */
function wb_listora_member_can_feature( int $listing_id, int $user_id = 0 ): bool {
	$user_id = $user_id ?: get_current_user_id();
	if ( wb_listora_user_can_moderate_listings( $user_id ) ) {
		return true;
	}
	// A paid upgrade is not offered while members cannot see or buy credits; free would hand it to everyone.
	if ( ! wb_listora_should_show_member_credits() ) {
		return false;
	}

	/**
	 * Filters whether a member may buy a Featured upgrade for this listing.
	 *
	 * Listora Pro returns false for a listing type that sells plans, so the plan is the one
	 * way to Featured there.
	 *
	 * @since 2.1.2
	 *
	 * @param bool $allowed    Default true; the upgrade also needs a credit cost above 0.
	 * @param int  $listing_id Listing ID.
	 * @param int  $user_id    Member asking.
	 */
	return (bool) apply_filters( 'wb_listora_member_can_feature', true, $listing_id, $user_id );
}

/**
 * Where a guest goes to log in: the site's own login page.
 *
 * `wp_login_url()` is the answer on purpose. Core runs it through the `login_url` filter, which
 * a membership plugin, a theme or BuddyNext already uses to point sign-in at its own page, so
 * every one of them is followed with no code here. The `wb_listora_login_url` filter overrides
 * it for Listora alone. The visitor's current page is added as `redirect_to` when the link is
 * followed, so it is not part of the address returned here.
 *
 * @since 2.1.1
 *
 * @return string Login page URL.
 */
function wb_listora_login_url(): string {
	/**
	 * Filters the login page Listora sends a guest to (Save, Claim, Report, Review, Respond).
	 *
	 * @since 2.1.1
	 *
	 * @param string $url Login page URL, from wp_login_url().
	 */
	return (string) apply_filters( 'wb_listora_login_url', wp_login_url() );
}

/**
 * The visitor's IP address: the one resolver for Free and Pro.
 *
 * Reads REMOTE_ADDR. A site behind a reverse proxy or CDN opts in with the
 * `wb_listora_trust_proxy_headers` filter, and the address is then taken from
 * X-Forwarded-For. The entry used is the one the LAST trusted proxy appended, counted
 * from the right (`wb_listora_trusted_proxy_hops`, default 1), never the leftmost: the
 * leftmost entry is whatever the client typed, so reading it let one visitor spoof a
 * fresh rate-limit bucket on every request.
 *
 * @since 2.1.1
 *
 * @return string A valid IP address, or an empty string when none can be trusted.
 */
function wb_listora_client_ip(): string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	$ip = false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';

	/**
	 * Whether this site sits behind a reverse proxy or CDN whose X-Forwarded-For is trusted.
	 *
	 * @param bool $trust Default false: plain hosts let a client send any header.
	 */
	if ( ! apply_filters( 'wb_listora_trust_proxy_headers', false ) || empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
		return $ip;
	}

	/**
	 * How many trusted proxies sit in front of WordPress and each append to X-Forwarded-For.
	 *
	 * @since 2.1.1
	 *
	 * @param int $hops Default 1 (one CDN or load balancer).
	 */
	$hops  = max( 1, (int) apply_filters( 'wb_listora_trusted_proxy_hops', 1 ) );
	$chain = array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) );
	$seen  = $chain[ count( $chain ) - $hops ] ?? '';

	return false !== filter_var( $seen, FILTER_VALIDATE_IP ) ? $seen : $ip;
}

/**
 * Whether a user may act on any member's listing (staff: administrators,
 * editors, Listora Moderators).
 *
 * The plugin's own capability, not WordPress's `edit_others_posts`: that one
 * is held by roles that have nothing to do with the directory (a WooCommerce
 * Shop Manager) and missed Listora Moderators, who hold the listing capability
 * but not the core one.
 *
 * @since 2.1.0
 *
 * @param int|null $user_id User, or null for the current user.
 * @return bool
 */
function wb_listora_user_can_moderate_listings( $user_id = null ) {
	$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;

	return $user_id > 0 && user_can( $user_id, 'edit_others_listora_listings' );
}

/**
 * Contact-form leads received since a moment, from the stored rows.
 *
 * The same rows the Leads screen lists, so a dashboard count and that screen agree.
 *
 * @since 2.1.0
 *
 * @param string $since_gmt Lower bound, 'Y-m-d H:i:s' in UTC.
 * @return int
 */
function wb_listora_count_leads_since( $since_gmt ) {
	$result = \WBListora\Core\Leads::query(
		array(
			'after' => (string) $since_gmt,
			'limit' => 1,
		)
	);

	return (int) $result['total'];
}

/**
 * Print a number field whose stored 0 means "no limit", with a labelled box for it.
 *
 * @since 2.1.0
 *
 * @param string $id        Input id.
 * @param string $name      Input name.
 * @param int    $value     Stored value (0 = the "off" meaning).
 * @param string $off_label Checkbox label, e.g. "Unlimited".
 * @param string $unit      Unit text after the number.
 * @param int    $fallback  Value restored when the box is unticked with nothing typed before.
 * @return void
 */
function wb_listora_render_optional_number( $id, $name, $value, $off_label, $unit = '', $fallback = 1 ) {
	$value = max( 0, (int) $value );
	?>
	<span class="listora-optional-number" data-listora-optional-number data-fallback="<?php echo esc_attr( (string) max( 1, (int) $fallback ) ); ?>">
		<label class="listora-optional-number__off">
			<input type="checkbox" data-listora-optional-off <?php checked( 0, $value ); ?> />
			<?php echo esc_html( $off_label ); ?>
		</label>
		<input type="number" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" min="0" step="1" class="small-text" data-listora-optional-input />
		<?php if ( '' !== $unit ) : ?>
			<span><?php echo esc_html( $unit ); ?></span>
		<?php endif; ?>
	</span>
	<?php
}

if ( ! function_exists( 'wb_listora_listing_is_interactable' ) ) {
	/**
	 * Whether a listing may be favorited, claimed, or reviewed by the given
	 * (or current) user.
	 *
	 * A published listing is open to everyone; a non-public one only to its
	 * author or someone who can moderate.
	 *
	 * @since 1.9.0
	 *
	 * @param \WP_Post|int $post    Listing post or ID.
	 * @param int|null     $user_id User to check, or null for the current user.
	 * @return bool
	 */
	function wb_listora_listing_is_interactable( $post, $user_id = null ) {
		$post = get_post( $post );
		if ( ! $post || 'listora_listing' !== $post->post_type ) {
			return false;
		}

		if ( 'publish' === $post->post_status ) {
			return true;
		}

		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( $user_id && (int) $post->post_author === $user_id ) {
			return true;
		}

		return wb_listora_user_can_moderate_listings();
	}
}

if ( ! function_exists( 'wb_listora_listing_has_owner' ) ) {
	/**
	 * Whether a listing already has an owner, so nobody may claim it.
	 *
	 * A claimed listing has one, and so does a listing a member listed
	 * themselves. A listing put up by the directory's staff (or by a removed
	 * account) has none: that is the listing a business claims. Every claim
	 * surface asks this: the Claim button, the claim route and the REST
	 * detail the app reads.
	 *
	 * @since 2.3.1
	 *
	 * @param \WP_Post|int $post Listing post or ID.
	 * @return bool
	 */
	function wb_listora_listing_has_owner( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}

		$author = (int) $post->post_author;
		$owned  = (bool) get_post_meta( $post->ID, '_listora_is_claimed', true )
			|| ( $author > 0 && get_userdata( $author ) && ! wb_listora_user_can_moderate_listings( $author ) );

		/**
		 * Filters whether a listing has an owner (and so cannot be claimed).
		 *
		 * @since 2.3.1
		 *
		 * @param bool     $owned Whether the listing has an owner.
		 * @param \WP_Post $post  The listing.
		 */
		return (bool) apply_filters( 'wb_listora_listing_has_owner', $owned, $post );
	}
}

if ( ! function_exists( 'wb_listora_expand_category_ids_with_descendants' ) ) {
	/**
	 * A set of `listora_listing_cat` term IDs, plus every descendant of each.
	 *
	 * Allowing a parent category allows its children. The one place this
	 * expansion happens: every consumer of a type's allowed categories (REST,
	 * the submission form, Pro's plan matching) calls this, not the raw list.
	 *
	 * @since 1.10.0
	 *
	 * @param int[] $term_ids Category term IDs (typically a type's stored
	 *                        allowed-categories list).
	 * @return int[] $term_ids plus every descendant, deduplicated. Invalid or
	 *               already-covered IDs are silently dropped.
	 */
	function wb_listora_expand_category_ids_with_descendants( array $term_ids ) {
		$term_ids = array_values( array_unique( array_map( 'absint', $term_ids ) ) );
		$expanded = $term_ids;

		foreach ( $term_ids as $parent_id ) {
			$children = get_term_children( $parent_id, 'listora_listing_cat' );
			if ( ! is_wp_error( $children ) ) {
				$expanded = array_merge( $expanded, array_map( 'absint', $children ) );
			}
		}

		return array_values( array_unique( $expanded ) );
	}
}

/**
 * The colour a category shows: its own, else its listing type's.
 *
 * The one place this fallback happens: the category tile, the REST
 * categories endpoint and the calendar all call this, not the raw meta.
 *
 * @since 2.1.0
 *
 * @param int                               $term_id `listora_listing_cat` term ID.
 * @param \WBListora\Core\Listing_Type|null $type    The type the category is shown under.
 * @return string Hex colour, or '' when neither the category nor the type has one.
 */
function wb_listora_category_color( $term_id, $type = null ) {
	$color = (string) get_term_meta( (int) $term_id, '_listora_color', true );
	if ( '' === $color && $type ) {
		$color = (string) $type->get_color();
	}
	return $color;
}

if ( ! function_exists( 'wb_listora_sort_terms_hierarchically' ) ) {
	/**
	 * A flat set of `listora_listing_cat` terms, reordered parent-then-children
	 * with each term's depth, for rendering as indentation.
	 *
	 * Siblings keep their input order (pass them alphabetical). A term whose
	 * parent is not in $terms becomes its own root; every input term appears
	 * exactly once.
	 *
	 * @since 1.10.0
	 *
	 * @param \WP_Term[] $terms Flat term list, one taxonomy.
	 * @return array<int, array{term: \WP_Term, depth: int}>
	 */
	function wb_listora_sort_terms_hierarchically( array $terms ) {
		$by_id = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$by_id[ (int) $term->term_id ] = $term;
			}
		}

		$children_of = array();
		foreach ( $by_id as $id => $term ) {
			$parent_id = (int) $term->parent;
			// Treat an out-of-set parent as "no parent" so the term still
			// surfaces, at depth 0, instead of vanishing from the list.
			if ( 0 === $parent_id || ! isset( $by_id[ $parent_id ] ) ) {
				$parent_id = 0;
			}
			$children_of[ $parent_id ][] = $id;
		}

		$ordered = array();
		$walk    = static function ( $parent_id, $depth ) use ( &$walk, &$ordered, $children_of, $by_id ) {
			foreach ( (array) ( $children_of[ $parent_id ] ?? array() ) as $id ) {
				$ordered[] = array(
					'term'  => $by_id[ $id ],
					'depth' => $depth,
				);
				$walk( $id, $depth + 1 );
			}
		};
		$walk( 0, 0 );

		return $ordered;
	}
}

/**
 * The refusal for a category that still needs a subcategory, while the owner's "Require a
 * subcategory" setting is on. The same on every route that writes a listing.
 *
 * Only subcategories the submission form would offer count: the ones the listing type allows, plus
 * those the listing already carries. So a member is never asked for one they cannot pick. People
 * who may edit other members' listings sort them, so they are never refused.
 *
 * @since 2.2.0
 *
 * @param int[]                             $term_ids Category term IDs about to be stored.
 * @param \WBListora\Core\Listing_Type|null $type     The listing's type; null counts every subcategory.
 * @param int                               $post_id  Existing listing, or 0 for a new one.
 * @return \WP_Error|null
 */
function wb_listora_subcategory_error( array $term_ids, $type = null, int $post_id = 0 ): ?\WP_Error {
	if ( ! wb_listora_get_setting( 'require_subcategory', false ) || current_user_can( 'edit_others_listora_listings' ) ) {
		return null;
	}

	$offered = $type ? wb_listora_expand_category_ids_with_descendants( $type->get_allowed_categories() ) : null;
	if ( $offered && $post_id ) {
		$stored  = wp_get_object_terms( $post_id, 'listora_listing_cat', array( 'fields' => 'ids' ) );
		$offered = array_merge( $offered, is_wp_error( $stored ) ? array() : array_map( 'intval', $stored ) );
	}

	foreach ( array_filter( $term_ids ) as $term_id ) {
		$children = get_terms(
			array(
				'taxonomy'   => 'listora_listing_cat',
				'parent'     => (int) $term_id,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		if ( is_wp_error( $children ) || ! $children || ( null !== $offered && ! array_intersect( $children, $offered ) ) ) {
			continue;
		}

		return new \WP_Error(
			'listora_subcategory_required',
			/* translators: %s: category name, e.g. Food and Drink. */
			sprintf( __( 'Choose a subcategory of %s.', 'wb-listora' ), wb_listora_decode_text( get_term_field( 'name', (int) $term_id, 'listora_listing_cat', 'raw' ) ) ),
			array(
				'status' => 400,
				'fields' => array( 'category' ),
			)
		);
	}

	return null;
}

/**
 * A text cell made safe for a CSV export: a leading = + - @ tab or CR is
 * prefixed with a quote so a spreadsheet does not run it as a formula.
 * Use for text that members or visitors wrote, never for numbers.
 *
 * @since 2.0.0
 *
 * @param mixed $value Cell value.
 * @return string
 */
function wb_listora_csv_cell( $value ) {
	return \WBListora\ImportExport\CSV_Exporter::sanitize_csv_field( $value );
}
