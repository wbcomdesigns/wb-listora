<?php
/**
 * The directory page and the REST search read per-type field filters with one parser.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class FieldFiltersFromUrlTest extends WP_UnitTestCase {

	private const TYPE = 'fieldfilter-test';

	public function set_up() {
		parent::set_up();
		\WBListora\Core\Listing_Type_Registry::instance()->register(
			self::TYPE,
			new \WBListora\Core\Listing_Type(
				self::TYPE,
				array( 'name' => 'Field filter test' ),
				array(
					array(
						'key'    => 'main',
						'label'  => 'Main',
						'fields' => array(
							array(
								'key'        => 'cuisine',
								'type'       => 'text',
								'label'      => 'Cuisine',
								'filterable' => true,
							),
							// Keyed like the listing-type argument (support: the type tab came back empty).
							array(
								'key'        => 'type',
								'type'       => 'radio',
								'label'      => 'Offer',
								'filterable' => true,
								'options'    => array(
									array( 'value' => 'offered', 'label' => 'Offered' ),
									array( 'value' => 'wanted', 'label' => 'Wanted' ),
								),
							),
						),
					),
				)
			)
		);
	}

	private function filterable_key(): string {
		return 'cuisine';
	}

	public function test_a_prefixed_page_param_becomes_a_filter() {
		$key = $this->filterable_key();

		$filters = wb_listora_field_filters( self::TYPE, array( 'listora_' . $key => 'chinese' ) );

		$this->assertSame( array( $key => 'chinese' ), $filters );
	}

	public function test_the_bare_rest_param_and_a_comma_list_work_and_unknown_params_are_ignored() {
		$key = $this->filterable_key();

		$filters = wb_listora_field_filters( self::TYPE, array( $key => 'a, b', 'not_a_field' => 'x' ) );

		$this->assertSame( array( $key => array( 'a', 'b' ) ), $filters );
	}

	/** Publish one listing of a type. */
	private function listing( string $type ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		wp_set_object_terms( $id, $type, 'listora_listing_type' );
		return $id;
	}

	private function search_block(): string {
		return render_block( array( 'blockName' => 'listora/listing-search', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
	}

	public function test_a_directory_with_one_type_filters_without_naming_it() {
		$this->listing( self::TYPE );
		$_GET = array( 'listora_field_type' => 'wanted' );
		$args = wb_listora_search_args_from_url();
		$html = $this->search_block();
		$_GET = array();
		$this->assertSame( array( '', array( 'type' => 'wanted' ) ), array( $args['type'], $args['field_filters'] ) );
		$this->assertStringContainsString( 'data-listora-type-filters="' . self::TYPE . '">', $html, 'Its filters are not hidden.' );
		$this->assertMatchesRegularExpression( '/<option value="wanted"\s+selected/', $html );

		$other = \WBListora\Core\Listing_Type_Registry::instance();
		$other->register( 'fieldfilter-other', new \WBListora\Core\Listing_Type( 'fieldfilter-other', array( 'name' => 'Other' ), array() ) );
		$this->listing( 'fieldfilter-other' );
		$this->assertSame( array(), wb_listora_field_filters( '', array( 'field_type' => 'wanted' ) ), 'With two types the visitor picks one.' );
		$this->assertStringContainsString( 'data-listora-type-filters="' . self::TYPE . '" hidden>', $this->search_block() );
	}

	public function test_open_now_in_the_address_reaches_the_search_and_the_box() {
		$types = \WBListora\Core\Listing_Type_Registry::instance();
		$types->register( 'fieldfilter-hours', new \WBListora\Core\Listing_Type( 'fieldfilter-hours', array( 'name' => 'Hours' ), array( array( 'key' => 'main', 'label' => 'Main', 'fields' => array( array( 'key' => 'business_hours', 'type' => 'business_hours', 'label' => 'Hours', 'filterable' => true ) ) ) ) ) );
		$this->listing( 'fieldfilter-hours' );
		$ticked = '/checked=.checked.\s+data-wp-on--change="actions.setFilterToggle"\s+data-wp-context=\S*open_now/';

		$this->assertFalse( wb_listora_search_args_from_url()['open_now'] );
		$this->assertDoesNotMatchRegularExpression( $ticked, $this->search_block() );
		$_GET = array( 'listora_open_now' => '1' );
		$args = wb_listora_search_args_from_url();
		$html = $this->search_block();
		$_GET = array();
		$this->assertTrue( $args['open_now'] );
		$this->assertMatchesRegularExpression( $ticked, $html );
		$this->assertSame( '1', wp_interactivity_state( 'listora/directory' )['filters']['open_now'] );
		$this->assertSame( 0, ( new \WBListora\Search\Search_Engine() )->search( $args )['total'], 'A listing without hours is not open.' );
	}

	public function test_no_type_means_no_filters() {
		$this->assertSame( array(), wb_listora_field_filters( '', array( 'cuisine' => 'x' ) ) );
	}

	public function test_page_search_args_carry_the_filter_to_the_engine() {
		$key         = $this->filterable_key();
		$_GET        = array( 'listora_type' => self::TYPE, 'listora_' . $key => 'chinese' );
		$args        = wb_listora_search_args_from_url();
		$_GET        = array();

		$this->assertSame( array( $key => 'chinese' ), $args['field_filters'] );
	}

	public function test_the_type_tab_is_not_read_as_a_field_keyed_type() {
		$_GET = array( 'listora_type' => self::TYPE );
		$args = wb_listora_search_args_from_url();
		$_GET = array();

		$this->assertSame( array(), $args['field_filters'], 'listora_type is the listing type, not the Offer field.' );
	}

	public function test_a_field_keyed_type_travels_as_field_type() {
		$this->assertSame( 'field_type', wb_listora_field_filter_param( 'type' ) );
		$this->assertSame( 'cuisine', wb_listora_field_filter_param( 'cuisine' ) );

		$_GET = array( 'listora_type' => self::TYPE, 'listora_field_type' => 'offered' );
		$args = wb_listora_search_args_from_url();
		$_GET = array();

		$this->assertSame( array( 'type' => 'offered' ), $args['field_filters'] );
		$this->assertSame( array( 'type' => 'offered' ), wb_listora_field_filters( self::TYPE, array( 'type' => self::TYPE, 'field_type' => 'offered' ) ), 'REST search names.' );
	}

	public function test_field_filters_round_trip_through_their_params() {
		$params = wb_listora_field_filter_params(
			array(
				'type'    => 'offered',
				'cuisine' => array( 'a', 'b' ),
			)
		);

		$this->assertSame( array( 'field_type' => 'offered', 'cuisine' => 'a,b' ), $params );
		$this->assertSame( array( 'cuisine' => array( 'a', 'b' ), 'type' => 'offered' ), wb_listora_field_filters( self::TYPE, $params ) );
	}

	public function test_the_filter_panel_shows_the_urls_choice() {
		$_GET = array( 'listora_type' => self::TYPE, 'listora_field_type' => 'wanted' );
		$html = render_block( array( 'blockName' => 'listora/listing-search', 'attrs' => array( 'listingType' => self::TYPE ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
		$_GET = array();
		// A shared or reloaded filtered link showed "All" while the results were filtered.
		$this->assertMatchesRegularExpression( '/<option value="wanted"\s+selected/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<option value="offered"\s+selected/', $html );
	}

	public function test_the_map_area_in_the_address_reaches_the_script() {
		$area = array( 'ne_lat' => 51.6, 'ne_lng' => 0.1, 'sw_lat' => 51.4, 'sw_lng' => -0.3 );

		$_GET = array( 'listora_bounds' => array_map( 'strval', $area ) );
		( new \WBListora\Assets() )->enqueue_frontend();
		$this->assertSame( $area, wp_interactivity_state( 'listora/directory' )['mapBounds'] ?? null );

		$_GET = array();
		( new \WBListora\Assets() )->enqueue_frontend();
		$this->assertNull( wp_interactivity_state( 'listora/directory' )['mapBounds'] );
	}

	public function test_the_fields_route_names_each_filters_search_param() {
		do_action( 'rest_api_init' );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/listing-types/' . self::TYPE . '/fields' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$params = wp_list_pluck( $response->get_data()['filters'], 'param', 'key' );
		// The store fetches this route on a type-chip switch; a raw `type` would be read as the listing type.
		$this->assertSame( 'field_type', $params['type'] ?? null );
		$this->assertSame( 'cuisine', $params['cuisine'] ?? null );
	}

	public function test_a_field_with_a_category_condition_filters_only_for_that_category() {
		$hostels = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Hostels', 'slug' => 'hostels-t' ) );
		$small   = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Small hostels', 'slug' => 'small-hostels-t', 'parent' => $hostels ) );
		self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Rentals', 'slug' => 'rentals-t' ) );
		$field = static fn( string $key, $condition ) => array( 'key' => $key, 'type' => 'text', 'label' => $key, 'filterable' => true, 'conditional' => $condition );
		\WBListora\Core\Listing_Type_Registry::instance()->register(
			'cond-test',
			new \WBListora\Core\Listing_Type(
				'cond-test',
				array( 'name' => 'Condition test' ),
				array(
					array(
						'key'    => 'main',
						'label'  => 'Main',
						'fields' => array(
							$field( 'meals', null ),
							$field( 'dorm', array( 'field' => '_category', 'operator' => 'contains', 'value' => (string) $hostels ) ),
							$field( 'garden', array( 'field' => '_category', 'operator' => 'not_contains', 'value' => (string) $hostels ) ),
						),
					),
				)
			)
		);
		$params = array( 'listora_meals' => 'a', 'listora_dorm' => 'b', 'listora_garden' => 'c' );
		$keys   = static fn( $category ) => array_keys( wb_listora_field_filters( 'cond-test', $params, $category ) );

		$this->assertSame( array( 'meals', 'dorm' ), $keys( 'hostels-t' ) );
		$this->assertSame( array( 'meals', 'dorm' ), $keys( $small ), 'A subcategory counts as its parent.' );
		$this->assertSame( array( 'meals', 'garden' ), $keys( 'rentals-t' ) );
		$this->assertSame( array( 'meals', 'garden' ), $keys( '' ), 'All categories.' );
		$this->assertSame( array( 'meals', 'dorm', 'garden' ), $keys( null ), 'An app that names no category.' );
	}
}
