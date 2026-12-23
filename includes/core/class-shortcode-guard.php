<?php
/**
 * Text members type is printed as typed, never run as a shortcode or a block.
 *
 * @package WBListora
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress prints blocks at the_content priority 9 and reads shortcodes in the
 * finished page at 11. What our blocks print is final, so "[" becomes "&#091;"
 * there, which browsers show as "[". Never "&#91;": do_shortcode() turns that
 * back into "[" for the next pass. The page's own shortcodes are outside our
 * blocks and work as before. The blocks are marked first and cleaned later:
 * WordPress fills in Interactivity API data after the render_block filters.
 *
 * Descriptions go through the_content themselves. Shortcodes and blocks in them
 * work when the author may post unfiltered HTML, so text of anyone else must
 * never be stored under such an author with a live one (see on_save(), on_user_removed()
 * and the importers).
 *
 * @since 2.3.0
 */
final class Shortcode_Guard {

	private const BLOCKS  = '~^listora(-pro)?/~';
	private const FILTERS = array( 'the_content', 'widget_block_content' );
	private const TYPES   = array( 'listora_listing', 'listora_need' );

	/**
	 * Name of the marks, random per request so typed text can never match it.
	 *
	 * @var string
	 */
	private static string $mark = '';

	/**
	 * Posts whose excerpts are being made, innermost last. The post in the loop can be another one.
	 *
	 * @var array<int, \WP_Post|null>
	 */
	private static array $excerpts = array();

	/**
	 * Hook the output and save filters.
	 *
	 * @return void
	 */
	public static function init(): void {
		self::$mark = bin2hex( random_bytes( 16 ) );
		add_filter( 'render_block', array( self::class, 'mark_block' ), PHP_INT_MAX, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'own_shortcode' ), PHP_INT_MAX, 2 );
		// Late, so it runs after every filter that adds a block at priority 10.
		add_action( 'wp_loaded', array( self::class, 'hook_content' ), PHP_INT_MAX );

		add_filter( 'the_content', array( self::class, 'loop_content' ), 1 );
		// Around wp_trim_excerpt() at 10.
		add_filter(
			'get_the_excerpt',
			static function ( $text, $post = null ) {
				self::$excerpts[] = get_post( $post );
				return $text;
			},
			9,
			2
		);
		add_filter(
			'get_the_excerpt',
			static function ( $text ) {
				array_pop( self::$excerpts );
				return $text;
			},
			11
		);
		add_filter( 'wp_insert_post_data', array( self::class, 'on_title' ), 10, 3 );
		add_filter( 'wp_insert_post_data', array( self::class, 'on_save' ), PHP_INT_MAX, 3 );
		// WordPress moves the posts of a removed user with a direct query, past the filter above.
		add_action( 'delete_user', array( self::class, 'on_user_removed' ), 10, 2 );
		add_action(
			'remove_user_from_blog',
			static function ( $user_id, $blog_id, $reassign = 0 ) {
				self::on_user_removed( $user_id, $reassign );
			},
			10,
			3
		);
	}

	/**
	 * Clean the content before shortcodes run, and again after: a block printed
	 * by a shortcode is marked too.
	 *
	 * @return void
	 */
	public static function hook_content(): void {
		foreach ( self::FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'clean' ), 10 );
			add_filter( $filter, array( self::class, 'clean' ), 12 );
		}
	}

	/**
	 * Mark our blocks, Free's and Pro's.
	 *
	 * @param mixed $html  Block HTML.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function mark_block( $html, $block ) {
		return is_string( $html ) && preg_match( self::BLOCKS, (string) ( $block['blockName'] ?? '' ) ) ? self::mark( $html ) : $html;
	}

	/**
	 * Clean what our own shortcodes print at once: a page builder may run shortcodes again over the result.
	 *
	 * @param mixed  $html Shortcode output.
	 * @param string $tag  Shortcode name.
	 * @return mixed
	 */
	public static function own_shortcode( $html, $tag ) {
		return is_string( $html ) && str_starts_with( $tag, 'listora_' ) ? self::clean( '<!--' . self::$mark . '-->' . $html . '<!--/' . self::$mark . '-->' ) : $html;
	}

	/**
	 * Mark finished HTML of ours. Outside the content filters nothing would remove the marks, so none are added.
	 *
	 * @param string $html Finished HTML.
	 * @return string
	 */
	public static function mark( string $html ): string {
		return '' !== self::$mark && array_filter( self::FILTERS, 'doing_filter' ) ? '<!--' . self::$mark . '-->' . $html . '<!--/' . self::$mark . '-->' : $html;
	}

	/**
	 * Replace "[" between the marks and remove the marks.
	 *
	 * Scripts and styles stay as they are: "[" is code there. Never print typed
	 * text inside a script or style in a block.
	 *
	 * @param mixed $content Page or widget content.
	 * @return mixed
	 */
	public static function clean( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, self::$mark ) ) {
			return $content;
		}
		$open  = '<!--' . self::$mark . '-->';
		$close = '<!--/' . self::$mark . '-->';
		$depth = 0;
		$out   = '';
		$parts = preg_split( '#(<!--/?' . self::$mark . '-->|<(?:script|style)\b.*?</(?:script|style)>)#is', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( false === $parts ? array( $open, str_replace( array( $open, $close ), '', $content ) ) : $parts as $part ) {
			if ( $open === $part ) {
				++$depth;
			} elseif ( $close === $part ) {
				--$depth;
			} else {
				$out .= $depth > 0 && ! preg_match( '#^<(?:script|style)\b#i', $part ) ? str_replace( '[', '&#091;', $part ) : $part;
			}
		}
		return $out;
	}

	/**
	 * A listing's or request's text through the_content. Shortcodes run only for a trusted author.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function content( \WP_Post $post ): string {
		$text = self::trusted( (int) $post->post_author ) ? $post->post_content : self::encode( $post->post_content );
		return (string) apply_filters( 'the_content', $text ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
	}

	/**
	 * The same rule where WordPress or a theme prints the text itself: feeds and archives.
	 *
	 * @param mixed $content Content of the post in the loop.
	 * @return mixed
	 */
	public static function loop_content( $content ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}
		// The post an excerpt is made for and the post in the loop: either one is reason enough.
		foreach ( array( end( self::$excerpts ), get_post() ) as $i => $post ) {
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, self::TYPES, true ) || self::trusted( (int) $post->post_author ) ) {
				continue;
			}
			// Only the post's own text, never a page builder's template around it. WordPress splits it at
			// "more" and "nextpage", and trims it for an excerpt, so then it no longer equals the stored text.
			if ( 0 === $i || $content === $post->post_content || preg_match( '~<!--(?:more|nextpage)~', $post->post_content ) ) {
				return self::encode( $content );
			}
		}
		return $content;
	}

	/**
	 * Text in which nothing can run: comments are removed and "[" is stored as "&#091;".
	 *
	 * Removing a comment can join the halves of another one around it, and WordPress drops
	 * backslashes when it saves, so whatever could still open a comment is made text.
	 *
	 * @param string $html Text or HTML.
	 * @return string
	 */
	public static function encode( string $html ): string {
		$html = preg_replace( '~<!--(?!(?:more|nextpage)-->).*?-->~s', '', $html ) ?? $html;
		$html = preg_replace( '~<(?=\\\\*+!\\\\*+-\\\\*+-)(?!!--(?:more|nextpage)-->)~', '&lt;', $html ) ?? str_replace( '<', '&lt;', $html );
		return str_replace( '[', '&#091;', $html );
	}

	/**
	 * Keep "<" in a title as it was typed. WordPress removes "<b" from "a<b" when the user may not
	 * post unfiltered HTML (an administrator on multisite), and stores a live tag when they may.
	 *
	 * @since 2.3.0
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be saved.
	 * @param array<string, mixed> $postarr Data passed to wp_insert_post(), cleaned.
	 * @param array<string, mixed> $sent    The same as it was sent.
	 * @return array<string, mixed>
	 */
	public static function on_title( $data, $postarr, $sent = array() ) {
		$title = (string) ( $sent['post_title'] ?? '' );
		if ( str_contains( $title, '<' ) && in_array( $data['post_type'] ?? '', array( ...self::TYPES, 'listora_plan' ), true ) ) {
			$data['post_title'] = sanitize_post_field( 'post_title', str_replace( '<', '&lt;', $title ), (int) ( $postarr['ID'] ?? 0 ), 'db' );
		}
		return $data;
	}

	/**
	 * Encode text that lands under a trusted author but was not written by one:
	 * an editor without that right changed it, or the listing changed hands.
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be saved.
	 * @param array<string, mixed> $postarr Data passed to wp_insert_post(), cleaned.
	 * @param array<string, mixed> $sent    The same as it was sent. A scheduled job cleans text it did not change, so only this shows a change.
	 * @return array<string, mixed>
	 */
	public static function on_save( $data, $postarr, $sent = array() ) {
		if ( ! in_array( $data['post_type'] ?? '', self::TYPES, true ) || ! self::trusted( (int) $data['post_author'] ) ) {
			return $data;
		}
		$before = empty( $postarr['ID'] ) ? null : get_post( (int) $postarr['ID'] );
		$moved  = $before && (int) $before->post_author !== (int) $data['post_author'] && ! self::trusted( (int) $before->post_author );
		if ( $moved ) {
			self::encode_stored( 'JOIN %i p ON p.ID = t.post_parent WHERE t.post_type = \'revision\' AND p.ID = %d', (int) $before->ID );
		}
		if ( ! preg_match( '~\[|<!--~', (string) $data['post_content'] ) ) {
			return $data;
		}
		$content = (string) wp_unslash( $data['post_content'] );
		$changed = ! $before || $before->post_content !== (string) wp_unslash( $sent['post_content'] ?? $data['post_content'] );

		if ( $moved || ( $changed && ! self::trusted( get_current_user_id() ) ) ) {
			$data['post_content'] = wp_slash( self::encode( $content ) );
		}
		return $data;
	}

	/**
	 * Encode a removed user's texts before WordPress gives them to a trusted user.
	 *
	 * @param int|string      $user_id  User being removed.
	 * @param int|string|null $reassign Who gets the posts.
	 * @return void
	 */
	public static function on_user_removed( $user_id, $reassign ): void {
		if ( ! self::trusted( (int) $reassign ) || self::trusted( (int) $user_id ) ) {
			return;
		}
		$types = "'" . implode( "', '", self::TYPES ) . "'";
		self::encode_stored( "JOIN %i p ON p.ID = t.ID WHERE p.post_type IN ( {$types} ) AND p.post_author = %d", (int) $user_id );
		self::encode_stored( "JOIN %i p ON p.ID = t.post_parent WHERE t.post_type = 'revision' AND p.post_type IN ( {$types} ) AND p.post_author = %d", (int) $user_id );
	}

	/**
	 * Encode saved texts in place, like WordPress's own reassign: no save hooks.
	 *
	 * @param string $which Rest of the query, from fixed text: a join on the posts table and one number.
	 * @param int    $id    The number.
	 * @return void
	 */
	private static function encode_stored( string $which, int $id ): void {
		global $wpdb;
		$texts = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off, only texts holding "[" or a comment.
			$wpdb->prepare( "SELECT t.ID, t.post_content FROM %i t {$which} AND ( t.post_content LIKE %s OR t.post_content LIKE %s )", $wpdb->posts, $wpdb->posts, $id, '%[%', '%<!--%' ) // phpcs:ignore WordPress.DB.PreparedSQL -- $which is fixed text of this class.
		);
		foreach ( $texts as $text ) {
			$wpdb->update( $wpdb->posts, array( 'post_content' => self::encode( $text->post_content ) ), array( 'ID' => $text->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above.
			clean_post_cache( (int) $text->ID );
		}
	}

	/**
	 * Whether this user may post unfiltered HTML, the right WordPress ties to trust in what someone writes.
	 *
	 * @param int $user_id User ID; 0 is nobody.
	 * @return bool
	 */
	private static function trusted( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'unfiltered_html' ); // phpcs:ignore WordPress.WP.Capabilities -- a property of the writer, not a permission gate for the viewer.
	}
}
