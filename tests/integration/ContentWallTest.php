<?php
/**
 * A private community closes every door to the directory (card 10628778116).
 *
 * @package WBListora\Tests
 */

namespace WBListora\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @group listora
 * @group content-wall
 */
class ContentWallTest extends WP_UnitTestCase {

	/**
	 * A published listing.
	 *
	 * @var int
	 */
	private $listing;

	public function set_up() {
		parent::set_up();
		$this->listing = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_title'  => 'Harbour Cafe',
				'post_status' => 'publish',
			)
		);
	}

	public function tear_down() {
		remove_all_filters( 'wb_listora_require_login_for_content' );
		remove_all_filters( 'wb_listora_content_can_access' );
		remove_all_filters( 'wb_listora_hold_page_url' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function close(): void {
		add_filter( 'wb_listora_require_login_for_content', '__return_true' );
	}

	private function status( string $route, string $method = 'GET' ): int {
		$request  = new WP_REST_Request( $method, $route );
		$response = apply_filters( 'rest_post_dispatch', rest_get_server()->dispatch( $request ), rest_get_server(), $request );
		return $response->get_status();
	}

	/**
	 * What a page request ends in: 'open', or where it was sent.
	 */
	private function page( string $url ): string {
		$stop = static function ( $to ) {
			throw new \RuntimeException( 'to ' . $to );
		};
		$die  = static fn() => static function ( $message, $title, $args ) {
			throw new \RuntimeException( 'status ' . $args['response'] );
		};
		add_filter( 'wp_redirect', $stop );
		add_filter( 'wp_die_handler', $die );
		add_filter( 'wp_die_xml_handler', $die );
		$this->go_to( $url );
		try {
			\WBListora\Core\Content_Wall::guard_page();
			return 'open';
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
			remove_filter( 'wp_die_handler', $die );
			remove_filter( 'wp_die_xml_handler', $die );
		}
	}

	public function test_public_by_default() {
		$this->assertFalse( wb_listora_content_walled() );
		$this->assertSame( 200, $this->status( '/listora/v1/search' ) );
		$this->assertSame( 'open', $this->page( get_permalink( $this->listing ) ) );
	}

	public function test_who_gets_through() {
		$member = self::factory()->user->create();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->close();

		$this->assertTrue( wb_listora_content_walled( 0 ) );
		$this->assertFalse( wb_listora_content_walled( $member ) );

		add_filter( 'wb_listora_content_can_access', '__return_false' );
		$this->assertTrue( wb_listora_content_walled( $member ), 'A member the host refuses is walled too.' );
		$this->assertFalse( wb_listora_content_walled( $admin ), 'Whoever runs the directory always passes.' );

		add_filter( 'wb_listora_require_login_for_content', '__return_false', 99 );
		$this->assertFalse( wb_listora_content_walled( 0 ), 'An owner can keep the directory public.' );
	}

	/**
	 * @dataProvider closed_routes
	 */
	public function test_rest_reads_are_closed( string $route ) {
		$route = str_replace( '{id}', (string) $this->listing, $route );
		$this->assertNotContains( $this->status( $route ), array( 401, 403, 404 ), "$route answers a guest while public." );
		$this->close();
		$this->assertSame( 401, $this->status( $route ), $route );
	}

	public static function closed_routes(): array {
		return array_map(
			static fn( $route ) => array( $route ),
			array(
				'/listora/v1/search',
				'/LISTORA/v1/Search',
				'/listora/v1/listings/{id}/detail',
				'/listora/v1/listings/{id}/reviews',
				'/listora/v1/listings/{id}/services',
				'/listora/v1/listings/{id}/related',
				'/listora/v1/listing-types',
				'/wp/v2/listings',
				"/wp/v2/listings\n",
				'/wp/v2/listings/{id}',
			)
		);
	}

	public function test_guest_401_refused_member_403_and_one_code() {
		$this->close();
		$guest = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/listora/v1/search' ) );
		$this->assertSame( array( 401, 'listora_login_required' ), array( $guest->get_status(), $guest->get_data()['code'] ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 200, $this->status( '/listora/v1/search' ) );
		add_filter( 'wb_listora_content_can_access', '__return_false' );
		$member = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/listora/v1/search' ) );
		$this->assertSame( array( 403, 'listora_login_required' ), array( $member->get_status(), $member->get_data()['code'] ) );
	}

	public function test_what_a_guest_needs_first_stays_open() {
		$this->close();
		$this->assertSame( 200, $this->status( '/listora/v1/settings/app-config' ) );
		$this->assertSame( 200, $this->status( '/wp/v2/posts' ) );
		foreach ( array( array( 'POST', '/listora/v1/auth/app-password' ), array( 'GET', '/listora/v1/unsubscribe' ) ) as $call ) {
			$response = rest_get_server()->dispatch( new WP_REST_Request( $call[0], $call[1] ) );
			$this->assertNotSame( 'listora_login_required', $response->get_data()['code'] ?? '', $call[1] );
		}
	}

	public function test_a_refused_member_can_still_leave() {
		$this->close();
		add_filter( 'wb_listora_content_can_access', '__return_false' );
		$this->assertSame( 401, $this->status( '/listora/v1/me/deactivate', 'POST' ), 'A guest still has to sign in.' );
		wp_set_current_user( self::factory()->user->create() );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/listora/v1/me' ) );
		$this->assertNotSame( 'listora_login_required', $response->get_data()['code'] ?? '' );
	}

	public function test_answers_are_not_kept_by_a_shared_cache() {
		$this->close();
		$request  = new WP_REST_Request( 'GET', '/listora/v1/search' );
		$dispatch = static fn() => apply_filters( 'rest_post_dispatch', rest_get_server()->dispatch( $request ), rest_get_server(), $request )->get_headers()['Cache-Control'] ?? '';
		$this->assertSame( 'no-store', $dispatch() );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'private, no-cache', $dispatch() );
	}

	public function test_pages_send_a_guest_to_sign_in_and_back() {
		$page  = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => '<!-- wp:listora/listing-grid /-->' ) );
		$plain = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => 'Hello' ) );
		$urls  = array(
			get_permalink( $this->listing ),
			get_permalink( $page ),
			home_url( '/?post_type=listora_listing' ),
			home_url( '/?post_type[]=listora_listing' ),
			home_url( '/?post_type=any' ),
		);
		foreach ( $urls as $url ) {
			$this->assertSame( 'open', $this->page( $url ), $url );
		}

		$this->close();
		foreach ( $urls as $url ) {
			$to = $this->page( $url );
			$this->assertStringStartsWith( 'to ' . wp_login_url(), $to, $url );
			$this->assertStringContainsString( 'redirect_to=', $to );
		}
		$this->assertStringContainsString( rawurlencode( get_permalink( $this->listing ) ), $this->page( get_permalink( $this->listing ) ) );
		$this->assertSame( 'open', $this->page( get_permalink( $plain ) ), 'Other pages are not ours to close.' );
		$this->assertSame( 'status 401', $this->page( home_url( '/?post_type=listora_listing&feed=rss2' ) ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'open', $this->page( get_permalink( $this->listing ) ) );
		add_filter( 'wb_listora_content_can_access', '__return_false' );
		$this->assertSame( 'status 403', $this->page( get_permalink( $this->listing ) ), 'Never the login form again.' );
	}

	public function test_a_held_member_is_sent_to_clear_the_hold() {
		$url  = get_permalink( $this->listing );
		$hold = home_url( '/verify/' );
		$page = $hold;
		add_filter(
			'wb_listora_hold_page_url',
			static function () use ( &$page ) {
				return $page;
			}
		);
		$message = static fn() => rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/listora/v1/search' ) )->get_data()['message'];
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'open', $this->page( $url ), 'A public site changes nothing.' );
		$this->close();
		$this->assertSame( 'open', $this->page( $url ), 'A member who gets in is not sent away.' );

		add_filter( 'wb_listora_content_can_access', '__return_false' );
		$this->assertSame( 'to ' . $hold, $this->page( $url ) );
		$this->assertSame( 'status 403', $this->page( home_url( '/?post_type=listora_listing&feed=rss2' ) ), 'A feed reader cannot use the page.' );
		$this->assertStringContainsString( 'Finish setting up your account', $message() );

		foreach ( array( '', 'https://elsewhere.example/verify' ) as $page ) {
			$this->assertSame( 'status 403', $this->page( $url ), $page );
			$this->assertStringContainsString( 'Contact the site owner', $message() );
		}

		$page = $hold;
		wp_set_current_user( 0 );
		$this->assertStringContainsString( 'redirect_to=', $this->page( $url ), 'A guest still signs in.' );
	}

	/** Where WordPress's own redirects send this visitor, or 'none'. */
	private function core_redirect( string $url ): string {
		$this->go_to( $url );
		$old = '';
		$see = static function ( $to ) use ( &$old ) {
			$old = $to;
			return false;
		};
		add_filter( 'old_slug_redirect_url', $see, 99 );
		wp_old_slug_redirect();
		remove_filter( 'old_slug_redirect_url', $see, 99 );
		return $old ? $old : (string) ( redirect_canonical( $url, false ) ?: 'none' );
	}

	public function test_a_guest_cannot_look_up_a_listings_name() {
		$this->set_permalink_structure( '/%postname%/' );
		( new \WBListora\Core\Post_Types() )->register();
		flush_rewrite_rules( false );
		$photo   = self::factory()->attachment->create( array( 'post_parent' => $this->listing, 'post_title' => 'Photo' ) );
		$page    = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'About our town' ) );
		$address = get_permalink( $this->listing );
		$numbers = array( "/?p={$this->listing}", "/?page_id={$this->listing}", "/?attachment_id={$this->listing}", "/?p=$photo", "/?attachment_id=$photo" );
		$names   = array( '/harbour-ca', '/?name=harbour-ca', '/?name=harbour-cafe', '/?pagename=harbour-cafe' );
		$this->assertSame( $address, $this->core_redirect( home_url( "/?p={$this->listing}" ) ) );
		$this->assertSame( $address, $this->core_redirect( home_url( '/harbour-ca' ) ) );

		$this->close();
		foreach ( $numbers as $url ) {
			$to = $this->page( home_url( $url ) );
			$this->assertStringStartsWith( 'to ' . wp_login_url(), $to, $url );
			$this->assertStringNotContainsString( 'harbour', $to, $url );
		}
		$this->assertSame( 'status 401', $this->page( home_url( "/?p={$this->listing}&feed=rss2" ) ) );
		foreach ( $names as $url ) {
			$this->assertSame( 'open', $this->page( home_url( $url ) ), $url );
			$this->assertSame( 'none', $this->core_redirect( home_url( $url ) ), $url );
		}
		$this->assertSame( get_permalink( $page ), $this->core_redirect( home_url( '/about-our-to' ) ), 'Other pages still redirect.' );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( $address, $this->core_redirect( home_url( '/harbour-ca' ) ), 'A member still gets there.' );
	}

	public function test_a_listings_photo_does_not_name_it() {
		$photo = self::factory()->attachment->create( array( 'post_parent' => $this->listing, 'post_title' => 'Photo' ) );
		$other = self::factory()->attachment->create( array( 'post_title' => 'Logo' ) );
		$list  = static function () {
			$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/media' ) );
			return array( wp_list_pluck( $response->get_data(), 'id' ), (int) $response->get_headers()['X-WP-Total'] );
		};
		$this->assertContains( $photo, $list()[0] );
		$this->assertSame( 200, $this->status( "/wp/v2/media/$photo" ) );
		$this->assertSame( $photo, apply_filters( 'oembed_request_post_id', $photo, '' ) );

		$this->close();
		$this->assertSame( array( array( $other ), 1 ), $list() );
		$this->assertSame( 401, $this->status( "/wp/v2/media/$photo" ) );
		$this->assertSame( 200, $this->status( "/wp/v2/media/$other" ) );
		$this->assertSame( -1, apply_filters( 'oembed_request_post_id', $photo, '' ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertContains( $photo, $list()[0] );
		$this->assertSame( 200, $this->status( "/wp/v2/media/$photo" ) );
	}

	public function test_a_renamed_listing_sends_a_guest_to_sign_in_before_its_new_name() {
		$this->set_permalink_structure( '/%postname%/' );
		( new \WBListora\Core\Post_Types() )->register();
		flush_rewrite_rules( false );
		$old = get_permalink( $this->listing );
		wp_update_post( array( 'ID' => $this->listing, 'post_name' => 'secret-new-name' ) );
		$this->assertSame( get_permalink( $this->listing ), $this->core_redirect( $old ) );

		$this->close();
		$to = $this->page( $old );
		$this->assertStringStartsWith( 'to ' . wp_login_url(), $to );
		$this->assertStringNotContainsString( 'secret-new-name', $to );
		$this->assertSame( 'none', $this->core_redirect( home_url( '/?name=harbour-cafe' ) ) );
		$plain = home_url( '/?listora_listing=secret-new-name' );
		$this->assertFalse( \WBListora\Core\Content_Wall::guard_canonical( $plain ), 'Plain permalinks.' );
		$this->assertSame( home_url( '/?p=0' ), \WBListora\Core\Content_Wall::guard_canonical( home_url( '/?p=0' ) ) );
	}

	public function test_an_emailed_confirmation_link_still_works() {
		// Both are answered before any wall: this one, and Pro's at 1.
		$this->assertSame( 0, has_action( 'template_redirect', array( \WBListora\Auth\Email_Change::class, 'maybe_confirm' ) ) );
		$first = array();
		foreach ( $GLOBALS['wp_filter']['template_redirect']->callbacks[0] ?? array() as $callback ) {
			$first[] = is_array( $callback['function'] ) ? $callback['function'][1] : '';
		}
		$this->assertContains( 'handle_verify_url', $first );
	}

	public function test_a_made_up_confirmation_link_opens_nothing() {
		$this->close();
		foreach ( array( 'listora-verify', 'listora-confirm-email' ) as $word ) {
			$_GET[ $word ] = '1';
			$result        = $this->page( add_query_arg( $word, '1', get_permalink( $this->listing ) ) );
			$feed          = $this->page( home_url( "/?feed=rss2&post_type=listora_listing&$word=1" ) );
			unset( $_GET[ $word ] );
			$this->assertStringStartsWith( 'to ' . wp_login_url(), $result, $word );
			$this->assertSame( 'status 401', $feed, $word );
		}
	}

	public function test_a_photos_own_address_and_seo_plugins_stay_closed() {
		$photo = self::factory()->attachment->create( array( 'post_parent' => $this->listing, 'post_name' => 'quay-view' ) );
		$ask   = static fn( string $hook, string $type ): bool => (bool) apply_filters( $hook, false, $type );
		$this->assertFalse( $ask( 'wpseo_sitemap_exclude_post_type', 'listora_listing' ) );

		$this->close();
		$this->assertStringStartsWith( 'to ' . wp_login_url(), $this->page( home_url( '/?attachment=quay-view' ) ), "photo $photo" );
		foreach ( array( 'wpseo_sitemap_exclude_', 'rank_math/sitemap/exclude_' ) as $hook ) {
			$this->assertTrue( $ask( $hook . 'post_type', 'listora_listing' ) );
			$this->assertTrue( $ask( $hook . 'taxonomy', 'listora_listing_cat' ) );
			$this->assertFalse( $ask( $hook . 'post_type', 'post' ) );
		}
		$this->assertFalse( apply_filters( 'rank_math/sitemap/enable_caching', true ) );

		// Closed for every address: the plugins and url_to_postid() read `?p=1` and `&listora_listing=` differently.
		foreach ( array( '/yoast/v1/get_head', '/rankmath/v1/getHead' ) as $route ) {
			$head = new WP_REST_Request( 'GET', $route );
			$head->set_param( 'url', get_permalink( self::factory()->post->create() ) );
			$head->set_param( 'listora_listing', get_post_field( 'post_name', $this->listing ) );
			$this->assertWPError( \WBListora\Core\Content_Wall::guard_rest( null, $head, $route ) );
		}
	}

	public function test_blocks_search_previews_sitemaps_and_activity() {
		$post   = self::factory()->post->create( array( 'post_title' => 'Harbour news' ) );
		$search = function (): array {
			$this->go_to( home_url( '/?s=Harbour' ) );
			return wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
		};
		$rest   = static function (): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/search' );
			$request->set_param( 'search', 'Harbour' );
			return wp_list_pluck( rest_get_server()->dispatch( $request )->get_data(), 'id' );
		};
		$loop   = array( 'post_type' => 'listora_listing' );
		$types  = array(
			'post'            => 1,
			'listora_listing' => 1,
		);

		$this->assertContains( $this->listing, $search() );
		$this->assertContains( $this->listing, $rest() );
		$this->assertSame( $this->listing, apply_filters( 'oembed_request_post_id', $this->listing, '' ) );
		$this->assertSame( $loop, apply_filters( 'query_loop_block_query_vars', $loop ) );
		$this->assertArrayHasKey( 'listora_listing', apply_filters( 'wp_sitemaps_post_types', $types ) );

		$this->close();
		$this->assertSame( array( $post ), $search(), 'The rest of the site stays searchable.' );
		$this->assertSame( 'open', $this->page( home_url( '/?s=Harbour' ) ) );
		$this->assertSame( array( $post ), $rest() );
		$this->assertSame( '', render_block( array( 'blockName' => 'listora/listing-grid', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ) );
		$this->assertSame( '', apply_filters( 'pre_do_shortcode_tag', false, 'listora_compare', array(), array() ) );
		$this->assertFalse( apply_filters( 'pre_do_shortcode_tag', false, 'gallery', array(), array() ) );
		$this->assertSame( -1, apply_filters( 'oembed_request_post_id', $this->listing, '' ) );
		$this->assertSame( array( 0 ), apply_filters( 'query_loop_block_query_vars', $loop )['post__in'] );
		$this->assertSame( array( 'post' => 1 ), apply_filters( 'wp_sitemaps_post_types', $types ) );
		$this->assertArrayHasKey( 'listora_hidden', apply_filters( 'bp_activity_get_where_conditions', array() ) );
	}
}
