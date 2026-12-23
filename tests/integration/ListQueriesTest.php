<?php
/**
 * A longer list does not cost more queries, and what it says stays the same.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ListQueriesTest extends WP_UnitTestCase {

	/** @var int[] */
	private $ids = array();

	/** @var int[] */
	private $cats;

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		// A test that alters a table commits what came before it, so an earlier run can leave rows here.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}" . WB_LISTORA_TABLE_PREFIX . 'search_index' );
		$term       = static fn( $taxonomy, $name ) => self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => $name ) );
		$this->cats = array( $term( 'listora_listing_cat', 'Zoo' ), $term( 'listora_listing_cat', 'Art' ), $term( 'listora_listing_cat', 'Music' ) );
		$tags       = array( $term( 'listora_listing_tag', 'late' ), $term( 'listora_listing_tag', 'early' ) );
		for ( $i = 0; $i < 20; $i++ ) {
			$id = self::factory()->post->create(
				array(
					'post_type'    => 'listora_listing',
					'post_status'  => 'publish',
					'post_author'  => self::factory()->user->create(),
					'post_content' => 'Long text.',
					'post_excerpt' => '',
				)
			);
			wp_set_object_terms( $id, $this->cats, 'listora_listing_cat' );
			wp_set_object_terms( $id, $tags, 'listora_listing_tag' );
			set_post_thumbnail( $id, self::factory()->attachment->create_object( "p$i.jpg", $id, array( 'post_mime_type' => 'image/jpeg', 'post_type' => 'attachment' ) ) );
			$this->index( $id, 3.5 );
			$this->ids[] = $id;
		}
	}

	private function index( int $id, float $rating ): void {
		global $wpdb;
		( new \WBListora\Search\Search_Indexer() )->index_listing( $id, get_post( $id ) );
		$wpdb->update( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'search_index', array( 'avg_rating' => $rating, 'review_count' => 2 ), array( 'listing_id' => $id ) );
	}

	/** The rows of a list keyed by ID, and what it cost with nothing in the cache. */
	private function page( string $route, array $params ): array {
		global $wpdb;
		wp_cache_flush();
		$request = new WP_REST_Request( 'GET', '/listora/v1' . $route );
		$request->set_query_params( $params );
		$before   = $wpdb->num_queries;
		$response = rest_do_request( $request );
		$cost     = $wpdb->num_queries - $before;
		$this->assertSame( 200, $response->get_status() );
		return array( array_column( $response->get_data()['listings'], null, 'id' ), $cost );
	}

	public function test_search_costs_the_same_for_5_and_20() {
		$this->page( '/search', array( 'per_page' => 1 ) ); // Fills what is stored outside the cache.
		list( $few, $small ) = $this->page( '/search', array( 'per_page' => 5 ) );
		list( $all, $large ) = $this->page( '/search', array( 'per_page' => 20 ) );
		$this->assertCount( 5, $few );
		$this->assertCount( 20, $all );
		$this->assertSame( $small, $large );
	}

	/** @dataProvider modes */
	public function test_listings_cost_only_the_revision_count_of_wordpress_per_row( array $mode ) {
		$this->page( '/listings', $mode + array( 'per_page' => 1 ) );
		list( $few, $small ) = $this->page( '/listings', $mode + array( 'per_page' => 5 ) );
		list( $all, $large ) = $this->page( '/listings', $mode + array( 'per_page' => 20 ) );
		$this->assertCount( 5, $few );
		$this->assertCount( 20, $all );
		$this->assertLessThanOrEqual( 2 * 15, $large - $small );
	}

	public static function modes(): array {
		return array( 'pages' => array( array() ), 'cursor' => array( array( 'cursor' => 0 ) ) );
	}

	public function test_rows_say_the_same_as_before() {
		list( $rows ) = $this->page( '/listings', array( 'per_page' => 20 ) );
		$row          = $rows[ $this->ids[3] ];
		$this->assertSame( array( 'Art', 'Music', 'Zoo' ), array_column( $row['listing_categories'], 'name' ) );
		$this->assertSame( wp_get_object_terms( $this->ids[3], 'listora_listing_cat', array( 'fields' => 'ids' ) ), array_column( $row['listing_categories'], 'id' ) );
		$this->assertSame( array( 'early', 'late' ), array_column( $row['listing_tags'], 'name' ) );
		$this->assertSame( array(), $row['listing_features'] );
		$this->assertSame( array( 'average' => 3.5, 'count' => 2 ), $row['rating'] );
	}

	/** @dataProvider pages */
	public function test_has_more_is_false_on_the_last_page( array $params, bool $more ) {
		$request = new WP_REST_Request( 'GET', '/listora/v1/listings' );
		$request->set_query_params( $params );
		$data = rest_do_request( $request )->get_data();
		$this->assertSame( 20, $data['total'] );
		$this->assertSame( $more, $data['has_more'] );
	}

	public static function pages(): array {
		return array(
			'page, last'      => array( array( 'per_page' => 5, 'page' => 4 ), false ),
			'page, before'    => array( array( 'per_page' => 5, 'page' => 3 ), true ),
			'offset, last'    => array( array( 'per_page' => 5, 'offset' => 15 ), false ),
			'offset, before'  => array( array( 'per_page' => 5, 'offset' => 14 ), true ),
			'cursor, exactly' => array( array( 'per_page' => 20, 'cursor' => 0 ), false ),
			'cursor, before'  => array( array( 'per_page' => 19, 'cursor' => 0 ), true ),
		);
	}

	public function test_search_sends_names_as_plain_text() {
		wp_set_object_terms( $this->ids[0], 'Bar & Grill', 'listora_listing_cat' );
		list( $rows ) = $this->page( '/search', array( 'per_page' => 20 ) );
		$this->assertStringContainsString( '"Bar & Grill"', wp_json_encode( $rows[ $this->ids[0] ] ) );
	}

	public function test_a_rating_changed_after_the_list_is_read_live() {
		$this->page( '/listings', array( 'per_page' => 20 ) );
		$this->index( $this->ids[0], 1.0 );
		$this->assertSame( 1.0, rest_do_request( new WP_REST_Request( 'GET', "/listora/v1/listings/{$this->ids[0]}" ) )->get_data()['rating']['average'] );
	}

	public function test_missing_picture_author_and_terms() {
		list( $bare, $broken ) = $this->ids;
		delete_post_thumbnail( $bare );
		wp_set_object_terms( $bare, array(), 'listora_listing_cat' );
		wp_delete_attachment( get_post_thumbnail_id( $broken ), true );
		update_post_meta( $broken, '_thumbnail_id', 999999 );
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_author' => 999999 ), array( 'ID' => $broken ) );

		list( $found )  = $this->page( '/search', array( 'per_page' => 20 ) );
		list( $listed ) = $this->page( '/listings', array( 'per_page' => 20 ) );
		$this->assertNull( $found[ $bare ]['featured_image'] );
		$this->assertArrayHasKey( $broken, $found );
		$this->assertSame( array(), $listed[ $bare ]['listing_categories'] );
		$this->assertArrayHasKey( $broken, $listed );
	}
}
