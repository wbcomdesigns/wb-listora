<?php
/**
 * Stop a page whose feature is gone from serving a blank 200.
 *
 * When a page's feature or owning plugin is off, its blocks render nothing;
 * a 404 is more honest for visitors and search engines. Cautious, because a
 * wrong 404 is worse: only pages this plugin CREATED (creation meta key),
 * only when nothing else is on the page, never in admin or for a user who
 * can edit it, and `wb_listora_hide_unavailable_pages` turns it off.
 *
 * @package WBListora\Core
 * @since 1.7.0
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Serves 404 for a registered page whose feature is unavailable.
 */
class Page_Availability {

	/**
	 * Register the guard.
	 */
	public static function init(): void {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_hide' ) );

		// A page that 404s must not be offered to search engines either.
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'filter_core_sitemap' ), 10, 2 );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( __CLASS__, 'filter_id_list' ) );
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'filter_rank_math_entry' ), 10, 3 );
	}

	/**
	 * Turn a blank feature page into an honest 404.
	 */
	public static function maybe_hide(): void {
		if ( is_admin() || ! is_page() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		// Someone who can fix it must be able to see it.
		if ( current_user_can( 'edit_post', $post->ID ) || ! self::is_hidden( $post ) ) {
			return;
		}

		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Whether a visitor gets a 404 for this page: one of ours, its feature off, nothing else on it.
	 *
	 * @since 2.1.4
	 *
	 * @param \WP_Post $post Page.
	 * @return bool
	 */
	public static function is_hidden( \WP_Post $post ): bool {
		if ( 'page' !== $post->post_type ) {
			return false;
		}

		$key = Page_Registry::key_for_page( (int) $post->ID );
		if ( '' === $key || Page_Registry::is_available( $key ) ) {
			return false;
		}

		/**
		 * Filter whether to 404 a Listora page whose feature is unavailable.
		 *
		 * Return false for a page whose block explains itself while its
		 * feature is off (Pro's Buy Credits says purchases are paused).
		 *
		 * @since 1.7.0
		 * @since 1.9.0 Passes the page and its registry key.
		 *
		 * @param bool     $enabled True to hide.
		 * @param \WP_Post $post    Page being viewed.
		 * @param string   $key     Its Page_Registry key.
		 */
		if ( ! apply_filters( 'wb_listora_hide_unavailable_pages', true, $post, $key ) ) {
			return false;
		}

		// The owner has added something of their own — that content does not
		// depend on the feature, so the page is not empty and stays up.
		return ! self::has_own_content( $post );
	}

	/**
	 * IDs of the published pages this plugin made that visitors currently get a 404 for.
	 *
	 * @since 2.1.4
	 *
	 * @return int[]
	 */
	public static function hidden_page_ids(): array {
		$created = get_option( Page_Registry::OPTION_CREATED, array() );
		$ids     = array_merge(
			is_array( $created ) ? array_map( 'intval', $created ) : array(),
			get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'meta_key'       => Page_Registry::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a handful of plugin pages; sitemap requests only.
					'fields'         => 'ids',
					'posts_per_page' => 100,
					'no_found_rows'  => true,
				)
			)
		);

		$hidden = array();
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status && self::is_hidden( $post ) ) {
				$hidden[] = (int) $id;
			}
		}
		return $hidden;
	}

	/**
	 * Core sitemap: leave out hidden pages.
	 *
	 * @param array<string, mixed> $args      WP_Query args.
	 * @param string               $post_type Post type of this sitemap.
	 * @return array<string, mixed>
	 */
	public static function filter_core_sitemap( $args, $post_type ) {
		if ( 'page' === $post_type ) {
			$hidden = self::hidden_page_ids();
			if ( $hidden ) {
				$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $hidden );
			}
		}
		return $args;
	}

	/**
	 * Yoast: add hidden pages to its excluded IDs.
	 *
	 * @param int[] $ids Excluded post IDs.
	 * @return int[]
	 */
	public static function filter_id_list( $ids ) {
		return array_merge( (array) $ids, self::hidden_page_ids() );
	}

	/**
	 * Rank Math: an empty entry drops the URL.
	 *
	 * @param array<string, mixed>|string $url  Sitemap entry.
	 * @param string                      $type Entry type.
	 * @param object                      $post Post.
	 * @return array<string, mixed>|string
	 */
	public static function filter_rank_math_entry( $url, $type, $post ) {
		return ( 'post' === $type && $post instanceof \WP_Post && self::is_hidden( $post ) ) ? '' : $url;
	}

	/**
	 * Whether the page holds anything beyond Listora blocks.
	 *
	 * @param \WP_Post $post Page being viewed.
	 * @return bool
	 */
	private static function has_own_content( \WP_Post $post ): bool {
		$content = (string) $post->post_content;

		if ( ! has_blocks( $content ) ) {
			// Classic content: any non-whitespace at all counts as theirs.
			return '' !== trim( wp_strip_all_tags( $content ) );
		}

		foreach ( parse_blocks( $content ) as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );

			// A null blockName is the raw text between blocks — usually just
			// the newlines WordPress puts there.
			if ( '' === $name ) {
				if ( '' !== trim( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ) ) ) {
					return true;
				}

				continue;
			}

			if ( 0 !== strpos( $name, 'listora/' ) && 0 !== strpos( $name, 'listora-pro/' ) ) {
				return true;
			}
		}

		return false;
	}
}
