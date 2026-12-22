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

	public function test_an_emailed_confirmation_link_still_works() {
		$this->close();
		$_GET['listora-verify'] = 'token';
		$result                 = $this->page( add_query_arg( 'listora-verify', 'token', get_permalink( $this->listing ) ) );
		unset( $_GET['listora-verify'] );
		$this->assertSame( 'open', $result );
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
