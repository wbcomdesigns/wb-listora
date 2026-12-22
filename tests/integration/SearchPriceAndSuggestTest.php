<?php
/**
 * Listings without a price come last, and a suggestion always leads somewhere.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class SearchPriceAndSuggestTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
	}

	private function get( string $route, array $params ): array {
		$request = new WP_REST_Request( 'GET', '/listora/v1' . $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data();
	}

	private function listing(): int {
		return self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
	}

	public function test_no_price_is_last_in_both_directions() {
		global $wpdb;
		$ids = array();
		foreach ( array( 0, 200, 65 ) as $price ) {
			$id = $this->listing();
			( new \WBListora\Search\Search_Indexer() )->index_listing( $id, get_post( $id ) );
			$wpdb->update( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'search_index', array( 'price_value' => $price ), array( 'listing_id' => $id ) );
			$ids[ $price ] = $id;
		}
		$order = fn( $sort ) => array_column( $this->get( '/search', array( 'sort' => $sort, 'per_page' => 20 ) )['listings'], 'id' );
		$this->assertSame( array( $ids[65], $ids[200], $ids[0] ), $order( 'price_asc' ) );
		$this->assertSame( array( $ids[200], $ids[65], $ids[0] ), $order( 'price_desc' ) );
	}

	private function suggested( string $taxonomy, string $q ): array {
		$type = 'listora_listing_cat' === $taxonomy ? 'category' : 'location';
		return array_values( wp_list_pluck( wp_list_filter( $this->get( '/search/suggest', array( 'q' => $q ) )['suggestions'], array( 'type' => $type ) ), 'text' ) );
	}

	/** @dataProvider taxonomies */
	public function test_only_terms_that_lead_to_a_listing( string $taxonomy ) {
		$term = static fn( $name, $parent = 0 ) => self::factory()->term->create( array( 'taxonomy' => $taxonomy, 'name' => $name, 'parent' => $parent ) );
		$term( 'Zital empty' );
		$term( 'Zital empty child', $term( 'Zital empty parent' ) );
		$filled = $term( 'Zital town' );
		$below  = $term( 'Quarter', $term( 'Zital parent' ) );
		// Three filled names that only contain the text must not push a real match out.
		$inside = array( $term( 'A vizital' ), $term( 'B vizital' ), $term( 'C vizital' ) );
		$id     = $this->listing();
		wp_set_object_terms( $id, array_merge( array( $filled, $below ), $inside ), $taxonomy );

		$this->assertEqualsCanonicalizing( array( 'Zital town', 'Zital parent' ), $this->suggested( $taxonomy, 'zital' ) );
	}

	public static function taxonomies(): array {
		return array( array( 'listora_listing_cat' ), array( 'listora_listing_location' ) );
	}
}
