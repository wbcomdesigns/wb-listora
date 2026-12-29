<?php
/**
 * The directory address narrows to one member's listings, and never names a hidden owner.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class AuthorListingsFilterTest extends WP_UnitTestCase {

	/** @var int */
	private $member;

	public function set_up() {
		parent::set_up();
		$this->member = self::factory()->user->create(
			array(
				'user_login'   => 'raw_login',
				'display_name' => 'Asha Rao',
			)
		);
	}

	public function tear_down() {
		unset( $_GET['listora_author'], $_GET['author'] );
		remove_all_filters( 'wb_listora_search_author_filter_enabled' );
		remove_all_filters( 'wb_listora_feature_owner_name_enabled' );
		remove_all_filters( 'wb_listora_page_url' );
		parent::tear_down();
	}

	public function test_the_address_is_read_and_bad_values_are_ignored() {
		foreach ( array( (string) $this->member => $this->member, 'abc' => 0, '-4' => 0, '' => 0 ) as $given => $expected ) {
			$_GET['listora_author'] = $given;
			$this->assertSame( $expected, wb_listora_search_args_from_url()['author'], "listora_author=$given" );
		}

		$_GET['listora_author'] = array( '1' );
		$this->assertSame( 0, wb_listora_search_args_from_url()['author'], 'an array is not an author' );

		unset( $_GET['listora_author'] );
		$_GET['author'] = (string) $this->member;
		$this->assertSame( 0, wb_listora_search_args_from_url()['author'], 'WordPress owns the bare name' );
	}

	public function test_one_switch_turns_it_off_for_the_page_and_the_link() {
		$_GET['listora_author'] = (string) $this->member;
		add_filter( 'wb_listora_search_author_filter_enabled', '__return_false' );
		$this->assertSame( 0, wb_listora_search_args_from_url()['author'] );
		$this->assertSame( '', wb_listora_get_author_listings_url( $this->member ) );
	}

	public function test_the_label_never_names_a_hidden_or_unknown_member() {
		$listing = array(
			'post_type'   => 'listora_listing',
			'post_status' => 'draft',
			'post_author' => $this->member,
		);
		$id = self::factory()->post->create( $listing );
		$this->assertSame( 'By one member', wb_listora_author_filter_label( $this->member ), 'no published listing: not named' );

		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->assertSame( 'By Asha Rao', wb_listora_author_filter_label( $this->member ) );
		$this->assertSame( 'By Asha Rao', wb_listora_search_summary( array( 'author' => $this->member ) ) );

		$no_name = self::factory()->user->create( array( 'user_login' => 'only_login', 'display_name' => 'only_login' ) );
		self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $no_name ) + $listing );
		$this->assertSame( 'By one member', wb_listora_author_filter_label( $no_name ) );
		$this->assertSame( 'By one member', wb_listora_author_filter_label( 99999999 ) );

		add_filter( 'wb_listora_feature_owner_name_enabled', '__return_false' );
		$this->assertSame( 'By one member', wb_listora_search_summary( array( 'author' => $this->member ) ) );
	}

	public function test_the_link_needs_a_directory_page_and_a_real_member() {
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:listora/listing-grid /-->',
			)
		);
		update_option( 'wb_listora_directory_page_id', $page );
		$this->assertSame( get_permalink( $page ) . '&listora_author=' . $this->member, wb_listora_get_author_listings_url( $this->member ) );
		$this->assertSame( '', wb_listora_get_author_listings_url( 99999999 ) );
		$this->assertSame( '', wb_listora_get_author_listings_url( 0 ) );

		add_filter( 'wb_listora_page_url', '__return_empty_string' );
		$this->assertSame( '', wb_listora_get_author_listings_url( $this->member ) );
	}

	public function test_the_member_view_is_held_back_for_hidden_and_blocked_members() {
		$viewer = self::factory()->user->create();
		wp_set_current_user( $viewer );
		$this->assertTrue( wb_listora_author_listings_open( $this->member ) );
		$this->assertFalse( wb_listora_author_listings_open( 99999999 ), 'no such member' );

		\WBListora\Core\Member_Blocks::block( $this->member, $viewer );
		$this->assertFalse( wb_listora_author_listings_open( $this->member ), 'the member blocked the viewer' );
		\WBListora\Core\Member_Blocks::unblock( $this->member, $viewer );
		\WBListora\Core\Member_Blocks::block( $viewer, $this->member );
		$this->assertFalse( wb_listora_author_listings_open( $this->member ), 'the viewer blocked the member' );
		\WBListora\Core\Member_Blocks::unblock( $viewer, $this->member );
		$this->assertTrue( wb_listora_author_listings_open( $this->member ) );

		update_user_option( $this->member, \WBListora\Privacy\Account_Deletion::PAUSE_OPTION, time() + DAY_IN_SECONDS );
		$this->assertFalse( wb_listora_author_listings_open( $this->member ), 'paused for deletion' );
		delete_user_option( $this->member, \WBListora\Privacy\Account_Deletion::PAUSE_OPTION );

		update_user_meta( $this->member, '_listora_account_deactivated', 1 );
		$this->assertFalse( wb_listora_author_listings_open( $this->member ), 'deactivated' );
		delete_user_meta( $this->member, '_listora_account_deactivated' );

		add_filter( 'wb_listora_search_author_filter_enabled', '__return_false' );
		$this->assertFalse( wb_listora_author_listings_open( $this->member ), 'the site switched the filter off' );
	}

	public function test_the_listing_detail_tells_the_app_whether_to_offer_the_member_view() {
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $this->member ) );
		$author  = static fn() => rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/listings/' . $listing . '/detail' ) )->get_data()['author'] ?? array();
		$this->assertSame( $this->member, $author()['id'] ?? null );
		$this->assertTrue( $author()['listings'] ?? null, wp_json_encode( $author() ) );

		update_user_option( $this->member, \WBListora\Privacy\Account_Deletion::PAUSE_OPTION, time() + DAY_IN_SECONDS );
		$this->assertFalse( $author()['listings'] ?? null );
	}
}
