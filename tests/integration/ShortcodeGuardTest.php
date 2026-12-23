<?php
/**
 * Shortcodes run only in text written by someone trusted with unfiltered HTML.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Shortcode_Guard;

/**
 * @group listora
 */
class ShortcodeGuardTest extends WP_UnitTestCase {

	private int $admin;
	private int $member;

	public function set_up() {
		parent::set_up();
		add_shortcode( 'lt_probe', static fn() => 'RAN' );
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
	}

	public function tear_down() {
		remove_shortcode( 'lt_probe' );
		parent::tear_down();
	}

	private function listing( int $author, string $content = 'Text [lt_probe] end' ): WP_Post {
		wp_set_current_user( $author );
		return self::factory()->post->create_and_get( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $author, 'post_title' => 'T [lt_probe]', 'post_content' => $content, 'post_excerpt' => '' ) );
	}

	private function shown( WP_Post $post ): string {
		return html_entity_decode( Shortcode_Guard::content( $post ), ENT_QUOTES );
	}

	public function test_description_follows_the_author() {
		$this->assertStringContainsString( 'Text [lt_probe] end', $this->shown( $this->listing( $this->member ) ) );
		$this->assertStringContainsString( 'Text RAN end', $this->shown( $this->listing( $this->admin ) ) );
		$this->assertStringNotContainsString( 'RAN', $this->shown( $this->listing( $this->member, '<!-- wp:search {"label":"[lt_probe]"} /-->' ) ) );
	}

	public function test_feeds_and_theme_loops_follow_the_author_too() {
		foreach ( array( $this->member => 0, $this->admin => 1 ) as $author => $ran ) {
			$GLOBALS['post'] = $this->listing( $author );
			setup_postdata( $GLOBALS['post'] );
			$this->assertSame( $ran, substr_count( apply_filters( 'the_content', get_the_content() ), 'RAN' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		}
		wp_reset_postdata();
	}

	public function test_blocks_print_text_and_the_page_keeps_its_own() {
		$listing = $this->listing( $this->member );
		$block   = '<!-- wp:listora/listing-card {"listingId":' . $listing->ID . '} /-->';
		$html    = apply_filters( 'the_content', 'Page [lt_probe]' . "\n\n" . $block . "\n\n" . 'After [lt_probe]' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertSame( 2, substr_count( $html, 'RAN' ), 'Only the two on the page itself run.' );
		$this->assertStringContainsString( 'T [lt_probe]', html_entity_decode( $html ) );
		$this->assertDoesNotMatchRegularExpression( '/<!--\/?[0-9a-f]{32}-->/', $html );
	}

	public function test_excerpt_follows_its_own_post_not_the_page() {
		register_block_type( 'lt/probe', array( 'render_callback' => static fn() => 'BLOCKRAN' ) );
		$listing = $this->listing( $this->member, 'Text [lt_pro[lt_probe]be] <!--<!-- wp:lt/probe /--> wp:lt/probe /--> end' );
		$page    = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_author' => $this->admin ) );
		$ran     = array();
		foreach ( array( 'no post' => null, 'admin page' => $page ) as $where => $global ) {
			$GLOBALS['post'] = $global;
			if ( str_contains( get_the_excerpt( $listing ), 'RAN' ) ) {
				$ran[] = $where;
			}
		}
		unset( $GLOBALS['post'] );
		unregister_block_type( 'lt/probe' );
		$this->assertSame( array(), $ran );
	}

	public function test_a_listing_printed_inside_another_posts_excerpt_is_still_checked() {
		$page    = self::factory()->post->create_and_get( array( 'post_type' => 'page', 'post_author' => $this->admin, 'post_excerpt' => 'Page' ) );
		$listing = $this->listing( $this->member );
		$inside  = '';
		$print   = static function ( $text ) use ( $listing, &$inside ) {
			$GLOBALS['post'] = $listing;
			$inside          = apply_filters( 'the_content', $listing->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			return $text;
		};
		add_filter( 'get_the_excerpt', $print );
		get_the_excerpt( $page );
		remove_filter( 'get_the_excerpt', $print );
		unset( $GLOBALS['post'] );
		$this->assertStringContainsString( 'end', $inside );
		$this->assertStringNotContainsString( 'RAN', $inside );
	}

	public function test_backslashes_in_an_import_open_no_block() {
		register_block_type( 'lt/probe', array( 'render_callback' => static fn() => 'BLOCKRAN' ) );
		wp_set_current_user( $this->admin );
		$ran = array();
		foreach ( array( '<!--\\ wp:lt/probe /-->', '<!-- \\wp:lt/probe /-->', '<!-- w\\p:lt/probe /-->', '<\\!-- wp:lt/probe /-->', '<!-\\- wp:lt/probe /-->' ) as $text ) {
			foreach ( array( wb_listora_clean_outside_html( $text ), Shortcode_Guard::encode( $text ) ) as $saved ) {
				// The importers hand the text over unslashed, and WordPress removes the backslashes.
				$id = wp_insert_post( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_title' => 'T', 'post_content' => $saved ) );
				if ( str_contains( Shortcode_Guard::content( get_post( $id ) ), 'RAN' ) ) {
					$ran[] = $text;
				}
			}
		}
		unregister_block_type( 'lt/probe' );
		$this->assertSame( array(), $ran );
		$this->assertSame( 'a <!--more--> b', Shortcode_Guard::encode( 'a <!--more--> <!-- note -->b' ) );
	}

	public function test_pro_blocks_are_covered() {
		register_block_type( 'listora-pro/lt-probe', array( 'render_callback' => static fn() => 'T [lt_probe]' ) );
		$html = apply_filters( 'the_content', '<!-- wp:listora-pro/lt-probe /-->' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		unregister_block_type( 'listora-pro/lt-probe' );
		$this->assertStringNotContainsString( 'RAN', $html );
	}

	public function test_a_second_shortcode_pass_runs_nothing() {
		$listing = $this->listing( $this->member );
		$block   = '<!-- wp:listora/listing-card {"listingId":' . $listing->ID . '} /-->';
		$html    = apply_filters( 'the_content', $block ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertStringNotContainsString( 'RAN', do_shortcode( do_shortcode( $html ) ) );
		$this->assertStringNotContainsString( 'RAN', do_shortcode( do_shortcode( Shortcode_Guard::content( $listing ) ) ) );

		add_shortcode( 'listora_lt_own', static fn() => '<b>[lt_probe]</b><script>a[0]</script>' );
		$html = do_shortcode( do_shortcode( '[listora_lt_own]' ) );
		remove_shortcode( 'listora_lt_own' );
		$this->assertSame( '<b>&#091;lt_probe]</b><script>a[0]</script>', $html );
	}

	public function test_blocks_in_member_text_never_run() {
		register_block_type( 'lt/probe', array( 'render_callback' => static fn() => 'BLOCKRAN' ) );
		$texts = array(
			'plain'  => 'Text <!-- wp:lt/probe /--> end',
			'nested' => 'Text <!--<!-- wp:lt/probe /--> wp:lt/probe /--> end',
			'pair'   => 'Text <!-- wp:shortcode -->[lt_probe]<!-- /wp:shortcode --> end',
			'more'   => 'Text <!--more--> [lt_probe] <!-- wp:lt/probe /--> end',
			'trim'   => 'Text [lt_pro[lt_probe]be] <!--<!-- wp:lt/probe /--> wp:lt/probe /--> end',
		);
		$ran = array();
		foreach ( $texts as $name => $text ) {
			$post            = $this->listing( $this->member, $text );
			$GLOBALS['post'] = $post;
			setup_postdata( $post );
			$html = array(
				'page'    => Shortcode_Guard::content( $post ),
				'loop'    => apply_filters( 'the_content', get_the_content() ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				'excerpt' => get_the_excerpt( $post ),
				'import'  => apply_filters( 'the_content', wb_listora_clean_outside_html( $text ) ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			);
			wp_set_current_user( $this->admin );
			wp_update_post( array( 'ID' => $post->ID, 'post_author' => $this->admin ) );
			$html['claimed'] = Shortcode_Guard::content( get_post( $post->ID ) );
			foreach ( $html as $where => $out ) {
				if ( str_contains( $out, 'RAN' ) ) {
					$ran[] = "$name/$where";
				}
			}
			$this->assertStringContainsString( 'end', $html['page'] );
		}
		$trusted = Shortcode_Guard::content( $this->listing( $this->admin, $texts['plain'] ) );
		unregister_block_type( 'lt/probe' );
		wp_reset_postdata();
		$this->assertSame( array(), $ran );
		$this->assertStringContainsString( 'BLOCKRAN', $trusted );
	}

	public function test_text_that_changes_hands_cannot_run() {
		// Claim approved for, or handed back to, an admin.
		$listing = $this->listing( $this->member );
		wp_set_current_user( $this->admin );
		wp_update_post( array( 'ID' => $listing->ID, 'post_author' => $this->admin ) );
		$this->assertStringContainsString( 'Text [lt_probe] end', $this->shown( get_post( $listing->ID ) ) );

		// An editor without the right rewrites an admin's listing; an unrelated save leaves the admin's own shortcode alone.
		$listing = $this->listing( $this->admin );
		wp_set_current_user( $this->member );
		wp_update_post( array( 'ID' => $listing->ID, 'post_status' => 'pending' ) );
		$this->assertStringContainsString( 'RAN', $this->shown( get_post( $listing->ID ) ) );
		wp_update_post( array( 'ID' => $listing->ID, 'post_content' => 'New [lt_probe]' ) );
		$this->assertStringContainsString( 'New [lt_probe]', $this->shown( get_post( $listing->ID ) ) );

		// A scheduled job cleans the text it saves; that is no change.
		$listing = $this->listing( $this->admin, 'Job [lt_probe] <iframe src="https://example.org"></iframe>' );
		wp_set_current_user( 0 );
		kses_init_filters();
		wp_update_post( array( 'ID' => $listing->ID, 'post_status' => 'draft' ) );
		kses_remove_filters();
		$this->assertStringContainsString( 'Job RAN', $this->shown( get_post( $listing->ID ) ) );

		// Account deleted, posts given to an admin.
		$listing = $this->listing( $this->member );
		wp_set_current_user( $this->admin );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		is_multisite() ? remove_user_from_blog( $this->member, get_current_blog_id(), $this->admin ) : wp_delete_user( $this->member, $this->admin );
		$post = get_post( $listing->ID );
		$this->assertSame( $this->admin, (int) $post->post_author );
		$this->assertStringContainsString( 'Text [lt_probe] end', $this->shown( $post ) );
	}

	public function test_encode_removes_blocks_and_imports_are_not_trusted() {
		$block = '<!-- wp:gallery {"ids":[1,2],"caption":"[lt_probe]"} -->[lt_probe]<!-- /wp:gallery -->';
		$this->assertSame( '&#091;lt_probe]', Shortcode_Guard::encode( $block ) );
		$this->assertSame( 'a &#091;lt_probe]', wb_listora_clean_outside_html( 'a [lt_probe]' ) );
	}
}
