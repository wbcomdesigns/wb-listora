<?php
/**
 * Listing term archives render the Directory page.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Category, location, tag, feature and type archives must not fall through to the
 * theme's blog loop: keep the term URL and render the owner's Directory page there,
 * pre-filtered to the term, with the term title, description and a
 * breadcrumb. The bare listing post-type archive redirects to the Directory.
 *
 * Works on block and classic themes because WordPress itself loads the
 * Directory page; the term only becomes the filter the Directory already
 * reads from the URL (wb_listora_url_arg()).
 */
class Term_Archives {

	/**
	 * Taxonomy => the Directory's URL filter name.
	 */
	private const FILTERS = array(
		'listora_listing_cat'      => 'category',
		'listora_listing_location' => 'location',
		'listora_listing_tag'      => 'tags',
		'listora_listing_feature'  => 'features',
		'listora_listing_type'     => 'type',
	);

	/**
	 * The term being shown, when this request is a term archive.
	 *
	 * @var \WP_Term|null
	 */
	private $term = null;

	/**
	 * True while a menu or page list is printed: its labels stay the page's own.
	 *
	 * @var bool
	 */
	private $in_menu = false;

	/**
	 * Hook into WordPress.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'request', array( $this, 'route_term_archive' ) );
		add_action( 'template_redirect', array( $this, 'redirect_post_type_archive' ) );
		add_filter( 'document_title_parts', array( $this, 'document_title' ) );
		add_filter( 'the_title', array( $this, 'page_title' ), 10, 2 );
		add_filter( 'single_post_title', array( $this, 'page_title' ), 10, 2 );
		add_filter( 'the_content', array( $this, 'intro' ), 5 );
		add_filter( 'redirect_canonical', array( $this, 'keep_term_url' ) );
		// Every way WordPress prints a page's name in a menu: a classic menu, the page list of a theme
		// without one, and the Page List block (also inside Navigation).
		add_filter( 'wp_setup_nav_menu_item', array( $this, 'menu_label' ) );
		add_filter( 'wp_list_pages_excludes', array( $this, 'menu_starts' ) );
		add_filter( 'wp_list_pages', array( $this, 'menu_ends' ) );
		add_filter( 'pre_render_block', array( $this, 'page_list_starts' ), 10, 2 );
		add_filter( 'render_block_core/page-list', array( $this, 'menu_ends' ) );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		add_filter( 'get_canonical_url', array( $this, 'canonical' ) );
		add_filter( 'wpseo_canonical', array( $this, 'canonical' ) );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'canonical' ) );
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/frontend/title' ) as $hook ) {
			add_filter( $hook, array( $this, 'seo_title' ) );
		}
	}

	/**
	 * Swap a listing term request for the Directory page, filtered to the term.
	 *
	 * @param array<string, mixed> $vars Parsed query vars.
	 * @return array<string, mixed>
	 */
	public function route_term_archive( $vars ) {
		if ( is_admin() || ! is_array( $vars ) ) {
			return $vars;
		}

		/**
		 * Filter: map of listing taxonomy => Directory URL filter used for term archives.
		 *
		 * Return an empty array to leave term archives to the theme.
		 *
		 * @since 1.9.1
		 *
		 * @param array<string, string> $filters Taxonomy => filter name.
		 */
		$filters = (array) apply_filters( 'wb_listora_term_archive_filters', self::FILTERS );

		foreach ( $filters as $taxonomy => $filter ) {
			$tax = get_taxonomy( $taxonomy );
			$qv  = $tax && $tax->query_var ? $tax->query_var : '';
			if ( '' === $qv || empty( $vars[ $qv ] ) || ! is_string( $vars[ $qv ] ) ) {
				continue;
			}

			$slug = basename( $vars[ $qv ] );
			$term = get_term_by( 'slug', $slug, $taxonomy );
			$page = Page_Registry::get_id( 'directory' );
			if ( ! $term || ! $page ) {
				return $vars; // Unknown term: let WordPress 404. No Directory page: theme archive.
			}

			$this->term = $term;
			// The Directory blocks read their filters from the URL.
			$_GET[ 'listora_' . $filter ] = $term->slug; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter, same as a ?listora_category= link.

			return array( 'page_id' => $page );
		}

		return $vars;
	}

	/**
	 * The bare /listing/ archive is the theme's blog loop; send it to the Directory.
	 *
	 * @return void
	 */
	public function redirect_post_type_archive() {
		if ( ! is_post_type_archive( 'listora_listing' ) || is_feed() ) {
			return;
		}
		$url = wb_listora_get_page_url( 'directory' );
		if ( '' !== $url ) {
			wp_safe_redirect( $url, 301 );
			exit;
		}
	}

	/**
	 * Stay on the term's address when the Directory is also the front page. WordPress would send any other
	 * address of the front page to the home page, and the filter would be lost.
	 *
	 * @param string|false $url Where WordPress wants to redirect.
	 * @return string|false
	 */
	public function keep_term_url( $url ) {
		return $this->term && is_front_page() ? false : $url;
	}

	/**
	 * Keep "Directory" on a menu item without its own label.
	 *
	 * @param \stdClass $item Menu item, set up: in fact a WP_Post with title, type and object_id.
	 * @return \stdClass
	 */
	public function menu_label( $item ) {
		$page_id = 'post_type' === ( $item->type ?? '' ) ? (int) ( $item->object_id ?? 0 ) : 0;
		if ( $this->term && '' === ( $item->post_title ?? '' ) && $page_id && Page_Registry::get_id( 'directory' ) === $page_id ) {
			$this->in_menu = true;
			$item->title   = get_the_title( $page_id );
			$this->in_menu = false;
		}
		return $item;
	}

	/**
	 * A list of pages starts.
	 *
	 * @param mixed $value Filtered value, passed through.
	 * @return mixed
	 */
	public function menu_starts( $value ) {
		$this->in_menu = true;
		return $value;
	}

	/**
	 * The list of pages is printed.
	 *
	 * @param mixed $value Filtered value, passed through.
	 * @return mixed
	 */
	public function menu_ends( $value ) {
		$this->in_menu = false;
		return $value;
	}

	/**
	 * The Page List block starts.
	 *
	 * @param string|null          $html  Null unless another plugin prints the block.
	 * @param array<string, mixed> $block Parsed block.
	 * @return string|null
	 */
	public function page_list_starts( $html, $block ) {
		if ( null === $html && 'core/page-list' === ( $block['blockName'] ?? '' ) ) {
			$this->in_menu = true;
		}
		return $html;
	}

	/**
	 * Browser tab and SEO title: the term, not "Directory".
	 *
	 * @param array<string, string> $parts Title parts.
	 * @return array<string, string>
	 */
	public function document_title( $parts ) {
		if ( $this->term ) {
			$parts['title'] = $this->term->name;
		}
		return $parts;
	}

	/**
	 * The same title for Yoast SEO and Rank Math, which write their own from the Directory page.
	 *
	 * @since 2.3.0
	 *
	 * @param string $title Their title.
	 * @return string
	 */
	public function seo_title( $title ) {
		if ( ! $this->term ) {
			return $title;
		}
		/** This filter is documented in wp-includes/general-template.php */
		$separator = (string) apply_filters( 'document_title_separator', '-' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter.
		return $this->term->name . ' ' . $separator . ' ' . get_bloginfo( 'name', 'display' );
	}

	/**
	 * Page heading: the term name instead of the Directory page title.
	 *
	 * Theme heroes and breadcrumbs read the title outside the loop, so only a
	 * secondary loop (a widget listing pages) keeps the raw title.
	 *
	 * @param string           $title Post title.
	 * @param int|\WP_Post|null $post  Post ID, or the post for single_post_title.
	 * @return string
	 */
	public function page_title( $title, $post = 0 ) {
		$post_id = $post instanceof \WP_Post ? $post->ID : (int) $post;
		if ( $this->term && ! $this->in_menu && $post_id === Page_Registry::get_id( 'directory' ) && ( ! in_the_loop() || is_main_query() ) ) {
			return $this->term->name;
		}
		return $title;
	}

	/**
	 * Breadcrumb and term description above the directory.
	 *
	 * @param string $content Page content.
	 * @return string
	 */
	public function intro( $content ) {
		if ( ! $this->term || ! in_the_loop() || ! is_main_query() || get_the_ID() !== Page_Registry::get_id( 'directory' ) ) {
			return $content;
		}

		$crumbs = sprintf(
			'<nav class="listora-term-archive__crumbs" aria-label="%1$s"><a href="%2$s">%3$s</a> <span aria-hidden="true">›</span> <span aria-current="page">%4$s</span></nav>',
			esc_attr__( 'Breadcrumb', 'wb-listora' ),
			esc_url( wb_listora_get_page_url( 'directory' ) ),
			// Raw title: get_the_title() runs page_title() above and would print the term twice.
			esc_html( get_post( Page_Registry::get_id( 'directory' ) )->post_title ?? '' ),
			esc_html( $this->term->name )
		);
		$description = term_description( $this->term->term_id );
		$intro       = '<div class="listora-term-archive">' . $crumbs . ( $description ? '<div class="listora-term-archive__desc">' . wp_kses_post( $description ) . '</div>' : '' ) . '</div>';

		/**
		 * Filter: the markup printed above the directory on a term archive.
		 *
		 * @since 1.9.1
		 *
		 * @param string   $intro Breadcrumb + description HTML.
		 * @param \WP_Term $term  The term.
		 */
		return apply_filters( 'wb_listora_term_archive_intro', $intro, $this->term ) . $content;
	}

	/**
	 * Body classes a theme or site can style the term view with.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public function body_class( $classes ) {
		if ( $this->term ) {
			$classes[] = 'listora-term-archive';
			$classes[] = 'listora-term-archive--' . sanitize_html_class( $this->term->taxonomy );
		}
		return $classes;
	}

	/**
	 * Canonical stays the term URL, not the Directory page.
	 *
	 * @param string $url Canonical URL.
	 * @return string
	 */
	public function canonical( $url ) {
		if ( ! $this->term ) {
			return $url;
		}
		$link = get_term_link( $this->term );
		return is_wp_error( $link ) ? $url : $link;
	}
}
