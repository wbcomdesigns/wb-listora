<?php
/**
 * "Require a subcategory": a member cannot file a listing under a main category that has
 * subcategories they could pick, on any route that writes a listing.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Listing_Type_Registry;

/**
 * @group listora
 */
class RequireSubcategoryTest extends WP_UnitTestCase {

	private const TYPE = 'subcat-test';

	private int $food;
	private int $italian;
	private int $sicilian;
	private int $parks;
	private int $member;

	public function set_up() {
		parent::set_up();
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		add_filter( 'query', array( $this, 'nest_transactions' ) );

		$cat            = fn( $name, $parent = 0 ) => self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => $name, 'parent' => $parent ) );
		$this->food     = $cat( 'Food & Drink' );
		$this->italian  = $cat( 'Italian', $this->food );
		$this->sicilian = $cat( 'Sicilian', $this->italian );
		$this->parks    = $cat( 'Parks' );
		$this->allow( array( $this->food, $this->parks ) );

		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->member );
		$this->setting( true );
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		delete_option( 'wb_listora_settings' );
		wb_listora_get_setting( null, null, true );
		remove_filter( 'query', array( $this, 'nest_transactions' ) );
		parent::tear_down();
	}

	/** A route's own transaction becomes a savepoint inside the test's. */
	public function nest_transactions( $query ) {
		$map = array(
			'START TRANSACTION' => 'SAVEPOINT listora_subcat',
			'COMMIT'            => 'RELEASE SAVEPOINT listora_subcat',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT listora_subcat',
		);
		return $map[ strtoupper( trim( $query ) ) ] ?? $query;
	}

	private function setting( bool $on ): void {
		update_option( 'wb_listora_settings', array( 'require_subcategory' => $on, 'moderation' => 'auto_approve' ) );
		wb_listora_get_setting( null, null, true );
	}

	/** The categories the listing type allows. */
	private function allow( array $ids ): void {
		$this->assertNotWPError( Listing_Type_Registry::instance()->save_type( self::TYPE, array( 'props' => array( 'name' => 'Subcat test' ), 'categories' => $ids ) ) );
	}

	private function listing( string $status, int $category ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => $status, 'post_title' => 'Before', 'post_author' => $this->member ) );
		wp_set_object_terms( $id, self::TYPE, 'listora_listing_type' );
		wp_set_object_terms( $id, array( $category ), 'listora_listing_cat' );
		return $id;
	}

	private function send( string $method, string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function submit( array $params ): WP_REST_Response {
		return $this->send( 'POST', '/listora/v1/submit', $params + array( 'title' => 'Luigi', 'description' => 'Pasta made here.', 'listing_type' => self::TYPE, 'agree_terms' => true ) );
	}

	private function assertRefused( WP_REST_Response $response, string $name ): void {
		$data = $response->get_data();
		$this->assertSame( array( 400, 'listora_subcategory_required' ), array( $response->get_status(), $data['code'] ?? '' ), (string) wp_json_encode( $data ) );
		$this->assertStringContainsString( $name, $data['message'] );
	}

	private function assertAccepted( WP_REST_Response $response ): void {
		$this->assertLessThan( 300, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_off_by_default_and_a_main_category_is_fine() {
		$this->assertFalse( wb_listora_get_default_settings()['require_subcategory'] );
		$this->setting( false );
		$this->assertAccepted( $this->submit( array( 'category' => $this->food ) ) );
	}

	public function test_submit_refuses_a_main_category_and_writes_nothing() {
		$count = fn() => (int) wp_count_posts( 'listora_listing' )->publish + (int) wp_count_posts( 'listora_listing' )->pending;
		$before = $count();
		$this->assertRefused( $this->submit( array( 'category' => $this->food ) ), 'Food & Drink' );
		$this->assertRefused( $this->submit( array( 'category' => $this->italian ) ), 'Italian' );
		// Several at once: the one that failed is named, and nothing is written.
		$this->assertRefused( $this->submit( array( 'categories' => array( $this->parks, $this->sicilian, $this->italian ) ) ), 'Italian' );
		$this->assertSame( $before, $count() );
	}

	public function test_submit_accepts_the_lowest_level_a_childless_category_and_a_draft() {
		$this->assertAccepted( $this->submit( array( 'category' => $this->sicilian ) ) );
		$this->assertAccepted( $this->submit( array( 'title' => 'Hyde', 'category' => $this->parks ) ) );
		$this->assertAccepted( $this->submit( array( 'title' => 'Later', 'category' => $this->food, 'status' => 'draft' ) ) );
	}

	public function test_an_edit_that_picks_a_main_category_is_refused_and_changes_nothing() {
		$id = $this->listing( 'publish', $this->food );
		$this->assertRefused( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'title' => 'After', 'category' => $this->food ) ), 'Food & Drink' );
		$this->assertSame( 'Before', get_post( $id )->post_title );
		// An edit that leaves the category alone still works on an old listing.
		$this->assertAccepted( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'title' => 'After' ) ) );
		$this->assertAccepted( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'category' => $this->sicilian ) ) );
	}

	public function test_a_draft_under_a_main_category_cannot_go_live() {
		$id = $this->listing( 'draft', $this->food );
		$this->assertAccepted( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'title' => 'Still a draft', 'status' => 'draft' ) ) );
		$this->assertRefused( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'agree_terms' => true ) ), 'Food & Drink' );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	/** The type no longer allows this tree, so the form offers none of its subcategories. */
	public function test_a_main_category_whose_subcategories_the_type_does_not_allow_is_accepted() {
		$id = $this->listing( 'publish', $this->food );
		$this->allow( array( $this->parks ) );
		$this->assertAccepted( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'title' => 'After', 'category' => $this->food ) ) );
		$this->allow( array( $this->food ) );
		$this->assertRefused( $this->send( 'PUT', "/listora/v1/submit/$id", array( 'category' => $this->food ) ), 'Food & Drink' );
	}

	/** @dataProvider listing_routes */
	public function test_the_listing_routes_follow_the_same_rule( string $route ) {
		$member = wp_get_current_user();
		foreach ( array( 'edit_listora_listings', 'edit_published_listora_listings', 'publish_listora_listings' ) as $cap ) {
			$member->add_cap( $cap );
		}
		$id = $this->listing( 'publish', $this->food );

		$this->assertRefused( $this->send( 'POST', $route, array( 'title' => 'New', 'status' => 'pending', 'listing-categories' => array( $this->food ) ) ), 'Food & Drink' );
		$this->assertRefused( $this->send( 'PUT', "$route/$id", array( 'title' => 'After', 'listing-categories' => array( $this->food ) ) ), 'Food & Drink' );
		$this->assertSame( 'Before', get_post( $id )->post_title );
		$this->assertAccepted( $this->send( 'PUT', "$route/$id", array( 'title' => 'After' ) ) );

		$draft = $this->listing( 'draft', $this->food );
		$this->assertAccepted( $this->send( 'PUT', "$route/$draft", array( 'title' => 'Still a draft' ) ) );
		$this->assertRefused( $this->send( 'PUT', "$route/$draft", array( 'status' => 'pending' ) ), 'Food & Drink' );
	}

	public function listing_routes(): array {
		return array( array( '/listora/v1/listings' ), array( '/wp/v2/listings' ) );
	}

	public function test_an_admin_is_not_held_to_it() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertAccepted( $this->submit( array( 'category' => $this->food ) ) );
	}

	public function test_the_settings_screen_saves_both_answers() {
		$save = fn( $v ) => \WBListora\Admin\Settings_Page::sanitize( array( 'require_subcategory' => $v ) )['require_subcategory'];
		$this->assertTrue( $save( '1' ) );
		$this->assertFalse( $save( '0' ) );
	}
}
