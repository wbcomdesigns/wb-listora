<?php
/**
 * Saved and related listings say the same about a listing as search does.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ListingStatusInListsTest extends WP_UnitTestCase {

	private const KEYS = array( 'hours', 'timezone', 'is_verified', 'is_favorited', 'from_filter' );

	/** @var int[] */
	private $ids;

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		$type      = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_type', 'slug' => 'hotel', 'name' => 'Hotel' ) );
		$this->ids = self::factory()->post->create_many( 3, array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		foreach ( $this->ids as $id ) {
			wp_set_object_terms( $id, is_wp_error( $type ) ? 'hotel' : array( $type ), 'listora_listing_type' );
			( new \WBListora\Search\Search_Indexer() )->index_listing( $id, get_post( $id ) );
		}
		// The way Pro adds badges.
		add_filter( 'wb_listora_rest_listing_response', static fn( $row, $post ) => $row + array( 'from_filter' => $post->ID ), 10, 2 );
	}

	private function get( string $route, array $params = array() ): array {
		$request = new WP_REST_Request( 'GET', '/listora/v1' . $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), $route );
		return $response->get_data();
	}

	private function give_hours( int $id ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'hours', array( 'listing_id' => $id, 'day_of_week' => 1, 'open_time' => '09:00:00', 'close_time' => '17:00:00', 'timezone' => 'Asia/Kolkata' ) );
	}

	public function test_saved_and_related_agree_with_search() {
		global $wpdb;
		list( $page, $other ) = $this->ids;
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		update_post_meta( $other, '_listora_is_verified', 1 );
		$this->give_hours( $other );
		$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'favorites', array( 'user_id' => $member, 'listing_id' => $other, 'collection' => 'default', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );

		$pick    = static fn( $row ) => array_intersect_key( $row, array_flip( self::KEYS ) );
		$search  = $pick( array_column( $this->get( '/search', array( 'per_page' => 20 ) )['listings'], null, 'id' )[ $other ] );
		$related = $pick( array_column( $this->get( "/listings/$page/related" ), null, 'id' )[ $other ] );

		$this->assertTrue( $search['is_verified'] && $search['is_favorited'] );
		$this->assertSame( 'Asia/Kolkata', $search['timezone'] );
		$this->assertEquals( $search, $related );
		// Twice: the second answer comes from the cache.
		$this->assertEquals( $search, $pick( $this->get( '/favorites' )['favorites'][0] ) );
		update_post_meta( $other, '_listora_is_verified', 0 );
		$this->assertFalse( $this->get( '/favorites' )['favorites'][0]['is_verified'], 'The saved list keeps no old state.' );

		wp_set_current_user( 0 );
		$this->assertFalse( array_column( $this->get( "/listings/$page/related" ), null, 'id' )[ $other ]['is_favorited'] );
	}

	public function test_automations_get_what_they_got_before() {
		$this->assertSame( array(), array_intersect( self::KEYS, array_keys( \WBListora\Automation\Payload::listing( $this->ids[0] ) ) ) );
	}
}
