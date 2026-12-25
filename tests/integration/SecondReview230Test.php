<?php
/**
 * Fixes from the second review of 2.3.0: category links, menu labels, noindex, site search, required fields
 * in wp-admin, categories of the viewed type, own drafts in the duplicate check, the sitemap switch.
 *
 * @package WBListora\Tests
 */

use WBListora\Admin\Listing_Fields_Metabox;
use WBListora\Admin\Listing_Type_Metabox;
use WBListora\Admin\Taxonomy_Fields;
use WBListora\Core\Listing_Type_Registry;
use WBListora\Core\Meta_Handler;
use WBListora\Core\Page_Registry;
use WBListora\Core\Term_Archives;
use WBListora\Schema\Schema_Generator;
use WBListora\Workflow\Status_Manager;

/**
 * @group listora
 */
class SecondReview230Test extends WP_UnitTestCase {

	private int $directory;
	private WP_Term $cafe;

	public function set_up() {
		parent::set_up();
		$this->directory = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Directory' ) );
		update_option( 'wb_listora_directory_page_id', $this->directory );
		$this->assertSame( $this->directory, Page_Registry::get_id( 'directory' ) );
		$this->cafe = get_term( self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Cafe Nine' ) ) );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/** Term_Archives showing the Cafe category, hooked. */
	private function on_the_category_page(): Term_Archives {
		$archives = new Term_Archives();
		$archives->register();
		$this->assertSame( array( 'page_id' => $this->directory ), $archives->route_term_archive( array( get_taxonomy( 'listora_listing_cat' )->query_var => $this->cafe->slug ) ) );
		return $archives;
	}

	public function test_a_category_link_stays_when_the_directory_is_the_front_page() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->directory );
		$archives = $this->on_the_category_page();
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( $archives->keep_term_url( home_url( '/' ) ) );
		$this->assertSame( home_url( '/' ), ( new Term_Archives() )->keep_term_url( home_url( '/' ) ), 'Any other address of the front page still redirects.' );
	}

	public function test_a_listing_that_ran_out_while_off_comes_back_expired() {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$id    = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'listora_deactivated', 'post_author' => $owner ) );
		add_filter( 'wb_listora_expiration_enabled', '__return_true' );
		wp_set_current_user( $owner );
		update_post_meta( $id, '_listora_expiration_date', '2020-01-01 00:00:00' );
		$answer = rest_do_request( new \WP_REST_Request( 'POST', "/listora/v1/listings/$id/reactivate" ) );
		$this->assertSame( 409, $answer->get_status() );
		$this->assertSame( 'listora_expired', get_post_status( $id ) );
		$this->assertSame( '2020-01-01 00:00:00', get_post_meta( $id, '_listora_expiration_date', true ), 'No new period.' );

		$ahead = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		$id    = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'listora_deactivated', 'post_author' => $owner ) );
		update_post_meta( $id, '_listora_expiration_date', $ahead );
		$this->assertSame( 200, rest_do_request( new \WP_REST_Request( 'POST', "/listora/v1/listings/$id/reactivate" ) )->get_status() );
		$this->assertSame( array( 'publish', $ahead ), array( get_post_status( $id ), get_post_meta( $id, '_listora_expiration_date', true ) ) );
	}

	public function test_seo_plugins_get_the_category_title() {
		$this->on_the_category_page();
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'rank_math/frontend/title' ) as $hook ) {
			$this->assertSame( 'Cafe Nine - ' . get_bloginfo( 'name' ), apply_filters( $hook, 'Directory - Site' ) );
		}
	}

	public function test_a_menu_keeps_the_page_name_on_a_category_page() {
		$name = get_post( $this->directory )->post_title;
		$this->on_the_category_page();
		$this->assertSame( 'Cafe Nine', get_the_title( $this->directory ), 'The heading shows the category.' );

		$menu = wp_create_nav_menu( 'Header' );
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-object-id' => $this->directory, 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
		$this->assertSame( array( $name ), wp_list_pluck( wp_get_nav_menu_items( $menu ), 'title' ) );
		$this->assertStringNotContainsString( 'Cafe Nine', wp_list_pages( array( 'echo' => false, 'title_li' => '' ) ) );
		$this->assertStringNotContainsString( 'Cafe Nine', do_blocks( '<!-- wp:navigation --><!-- wp:page-list /--><!-- /wp:navigation -->' ) );
		$this->assertSame( 'Cafe Nine', get_the_title( $this->directory ), 'And still after the menu.' );
	}

	public function test_three_filters_are_not_for_search_engines() {
		$_GET = array( 'listora_type' => 'business', 'listora_category' => 'plumber', 'listora_page' => '2', 'listora_sort' => 'newest', 'utm_source' => 'x', 'fbclid' => 'y', 'listora_keyword' => '' );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ), 'Two filters, a page, a sort and tracking codes.' );
		$_GET['listora_open_now'] = '1';
		$this->assertTrue( apply_filters( 'wp_robots', array( 'max-image-preview' => 'large' ) )['noindex'] );
		$this->assertSame( 'noindex', apply_filters( 'wpseo_robots_array', array( 'index' => 'index' ) )['index'] );
		$this->assertSame( 'noindex', apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) )['index'] );
	}

	public function test_an_expired_listing_is_not_in_the_site_search_but_opens() {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'listora_expired', 'post_title' => 'Zanzibarbistro' ) );
		$ok = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_title' => 'Zanzibarbistro two' ) );
		$this->go_to( '/?s=Zanzibarbistro' );
		$this->assertSame( array( $ok ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->go_to( '/?post_type=listora_listing&p=' . $id );
		$this->assertSame( array( $id ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->assertCount( 2, get_posts( array( 'post_type' => 'listora_listing', 's' => 'Zanzibarbistro', 'post_status' => array( 'publish', 'listora_expired' ), 'suppress_filters' => false ) ), 'A query that asks for expired gets them.' );
	}

	/** A type with one required field. */
	private function type_with_required_price(): string {
		Listing_Type_Registry::instance()->save_type(
			'boats',
			array(
				'props'        => array( 'name' => 'Boats' ),
				'field_groups' => array( array( 'key' => 'main', 'label' => 'Main', 'fields' => array( array( 'key' => 'price', 'label' => 'Price', 'type' => 'text', 'required' => true ) ) ) ),
			)
		);
		Listing_Type_Registry::instance()->flush();
		return 'boats';
	}

	/** Save as the classic edit screen does; the meta boxes of the block editor post the same form. */
	private function save_in_admin( int $id, array $post ): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'post' );
		$_POST = $post + array(
			'action'                             => 'editpost',
			'post_ID'                            => $id,
			'post_type'                          => 'listora_listing',
			Listing_Fields_Metabox::NONCE_NAME   => wp_create_nonce( Listing_Fields_Metabox::NONCE_ACTION ),
			Listing_Type_Metabox::NONCE_NAME     => wp_create_nonce( Listing_Type_Metabox::NONCE_ACTION ),
			Listing_Fields_Metabox::GROUPS_FIELD => array( 'main' ),
		);
		$_REQUEST = $_POST;
		Listing_Fields_Metabox::save_posted();
		Listing_Type_Metabox::save_posted();
		edit_post( $_POST );
		$_POST    = array();
		$_REQUEST = array();
	}

	private function publish_over_rest( int $id, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', '/wp/v2/listings/' . $id );
		$request->set_body_params( array( 'status' => 'publish' ) + $body );
		return rest_do_request( $request );
	}

	public function test_publishing_in_wp_admin_needs_the_required_fields() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$slug = $this->type_with_required_price();
		$new  = fn() => self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'auto-draft' ) );
		$live = 0;
		add_action( 'wb_listora_listing_status_changed', function ( $id, $status ) use ( &$live ) { $live += 'publish' === $status ? 1 : 0; }, 1, 2 );
		$publish = array( 'post_status' => 'publish', 'publish' => 'Publish', 'wb_listora_listing_type' => $slug );

		$id = $new();
		$this->save_in_admin( $id, $publish );
		$this->assertSame( 'draft', get_post_status( $id ), 'Type picked and published in one go.' );
		$this->assertStringContainsString( 'Price', Listing_Fields_Metabox::incomplete_text( get_post( $id ) ) );
		$this->assertSame( 400, $this->publish_over_rest( $id )->get_status() );
		$this->assertWPError( Status_Manager::change_status( $id, 'publish' ), 'Approve.' );
		$this->assertSame( 0, $live, 'It never went live, so nobody is told it did.' );

		$this->save_in_admin( $id, array( 'meta_price' => '900' ) + $publish );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->save_in_admin( $id, array( 'meta_price' => '' ) + $publish );
		$this->assertSame( 'publish', get_post_status( $id ), 'A listing that was live stays live.' );

		$id = $new();
		wp_set_object_terms( $id, $slug, 'listora_listing_type' );
		$this->assertSame( 200, $this->publish_over_rest( $id, array( 'meta' => array( '_listora_price' => '900' ) ) )->get_status(), 'The field sent with it counts.' );
	}

	public function test_bulk_edit_and_quick_edit_need_the_required_fields() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'edit-listora_listing' );
		$slug = $this->type_with_required_price();
		$ids  = self::factory()->post->create_many( 2, array( 'post_type' => 'listora_listing', 'post_status' => 'draft' ) );
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, $slug, 'listora_listing_type' );
		}
		update_post_meta( $ids[1], '_listora_price', '900' );

		$_REQUEST = array( 'bulk_edit' => 'Update' );
		bulk_edit_posts( array( 'post_type' => 'listora_listing', 'post' => $ids, '_status' => 'publish', 'post_author' => -1 ) );
		$this->assertSame( array( 'draft', 'publish' ), array_map( 'get_post_status', $ids ) );
		ob_start();
		do_action( 'admin_notices' );
		$this->assertStringContainsString( get_the_title( $ids[0] ) . ': To publish this listing, fill in: Price.', ob_get_clean() );

		$_REQUEST = array( 'action' => 'inline-save' );
		try {
			wp_update_post( array( 'ID' => $ids[0], 'post_status' => 'publish' ) );
			$this->fail( 'Quick Edit published it.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'Price', $e->getMessage() );
		} finally {
			$_REQUEST = array();
		}
		$this->assertSame( 'draft', get_post_status( $ids[0] ) );
	}

	public function test_the_expiry_follows_the_event_dates() {
		Listing_Type_Registry::instance()->save_type( 'gigs', array( 'props' => array( 'name' => 'Gigs' ), 'field_groups' => array( array( 'key' => 'main', 'label' => 'Main', 'fields' => array( array( 'key' => 'end_date', 'label' => 'End', 'type' => 'datetime' ) ) ) ) ) );
		Listing_Type_Registry::instance()->flush();
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		wp_set_object_terms( $id, 'gigs', 'listora_listing_type' );
		$year   = (int) gmdate( 'Y' ) + 1;
		$expiry = static fn() => substr( (string) get_post_meta( $id, '_listora_expiration_date', true ), 0, 10 );
		foreach ( array( 'start_date' => "$year-01-08T10:00", 'end_date' => "$year-01-08T12:00", 'recurrence_type' => 'weekly', 'recurrence_end' => "$year-03-26" ) as $key => $value ) {
			Meta_Handler::set_value( $id, $key, $value );
		}
		$this->assertSame( "$year-03-27", $expiry(), 'Dates saved after it went live.' );
		update_post_meta( $id, '_listora_expiry_reminded_7d', '1' );
		Meta_Handler::set_value( $id, 'start_date', "$year-01-08T09:00" );
		$this->assertSame( '1', get_post_meta( $id, '_listora_expiry_reminded_7d', true ), 'Same end, no second reminder.' );
		Meta_Handler::set_value( $id, 'recurrence_end', "$year-06-25" );
		$this->assertSame( "$year-06-26", $expiry() );
		$this->assertSame( '', get_post_meta( $id, '_listora_expiry_reminded_7d', true ) );

		// A paid period never restarts because its owner edits or clears a date.
		$plan = self::factory()->post->create();
		update_post_meta( $plan, '_listora_plan_duration_days', 30 );
		update_post_meta( $id, '_listora_plan_id', $plan );
		update_post_meta( $id, '_listora_expiration_date', "$year-02-01 00:00:00" );
		update_post_meta( $id, '_listora_end_date', "$year-12-01T20:00" );
		delete_post_meta( $id, '_listora_end_date' );
		$this->assertSame( "$year-02-01", $expiry() );
	}

	public function test_a_category_added_in_a_types_view_belongs_to_the_type() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$slug = $this->type_with_required_price();
		new Taxonomy_Fields();
		$_POST = array( Taxonomy_Fields::NONCE_NAME => wp_create_nonce( Taxonomy_Fields::NONCE_ACTION ) );
		$other = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat' ) );
		$_POST['listora_add_to_type'] = $slug;
		$added = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat' ) );
		$this->assertSame( array( $added ), array_map( 'intval', Listing_Type_Registry::instance()->get( $slug )->get_allowed_categories() ) );
		wp_update_term( $other, 'listora_listing_cat', array( 'name' => 'Renamed' ) );
		$this->assertSame( array( $added ), array_map( 'intval', Listing_Type_Registry::instance()->get( $slug )->get_allowed_categories() ), 'Editing a category moves nothing.' );
	}

	public function test_an_own_draft_is_not_a_duplicate() {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$row  = array( 'post_type' => 'listora_listing', 'post_author' => $member, 'post_title' => 'Blue kayak for two' );
		$find = static function () {
			$request = new WP_REST_Request( 'POST', '/listora/v1/submit/check-duplicate' );
			$request->set_param( 'title', 'Blue kayak for two' );
			return ( new WBListora\REST\Submission_Controller() )->check_duplicate_endpoint( $request )->get_data()['has_match'];
		};
		self::factory()->post->create( $row + array( 'post_status' => 'draft' ) );
		$this->assertFalse( $find() );
		self::factory()->post->create( $row + array( 'post_status' => 'pending' ) );
		$this->assertTrue( $find(), 'One waiting for review still is.' );
	}

	public function test_the_sitemap_switch_reaches_seo_plugins() {
		$this->assertFalse( apply_filters( 'wpseo_sitemap_exclude_post_type', false, 'listora_listing' ) );
		add_filter( 'wb_listora_feature_sitemap_enabled', '__return_false' );
		$this->assertTrue( apply_filters( 'wpseo_sitemap_exclude_post_type', false, 'listora_listing' ) );
		$this->assertTrue( apply_filters( 'rank_math/sitemap/exclude_taxonomy', false, 'listora_listing_cat' ) );
		$this->assertFalse( apply_filters( 'wpseo_sitemap_exclude_post_type', false, 'post' ) );
	}

	/** A live listing saved "as a draft" is a normal update: checked, still live. */
	public function test_a_live_listing_is_not_saved_as_a_draft_without_the_checks() {
		// The save commits; a savepoint keeps it inside the test's own transaction.
		add_filter(
			'query',
			static fn( $sql ) => array(
				'START TRANSACTION' => 'SAVEPOINT listora_live',
				'COMMIT'            => 'RELEASE SAVEPOINT listora_live',
				'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT listora_live',
			)[ $sql ] ?? $sql
		);
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$slug = $this->type_with_required_price();
		$make = static function ( string $status ) use ( $member, $slug ): int {
			$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $member, 'post_title' => 'Old title', 'post_status' => $status ) );
			wp_set_object_terms( $id, $slug, 'listora_listing_type' );
			\WBListora\Core\Meta_Handler::set_value( $id, 'price', '10' );
			return $id;
		};
		$save = static function ( int $id, string $price ): int {
			$request = new WP_REST_Request( 'POST', '/listora/v1/submit' );
			$request->set_body_params( array( 'listing_id' => $id, 'listing_type' => 'boats', 'title' => 'Half ty', 'description' => 'x', 'status' => 'draft', 'agree_terms' => true, 'meta_price' => $price, 'price' => $price ) );
			return rest_do_request( $request )->get_status();
		};

		$live = $make( 'publish' );
		$this->assertSame( 400, $save( $live, '' ) );
		$this->assertSame( 'Old title', get_post( $live )->post_title );
		$this->assertSame( 200, $save( $live, '12' ) );
		$this->assertSame( 'publish', get_post_status( $live ) );

		$draft = $make( 'draft' );
		$this->assertSame( 200, $save( $draft, '' ), 'A draft may stay incomplete.' );
		$this->assertSame( 'draft', get_post_status( $draft ) );
	}
}
