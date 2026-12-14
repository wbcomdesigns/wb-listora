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

	public function test_the_fields_route_names_each_filters_search_param() {
		do_action( 'rest_api_init' );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/listing-types/' . self::TYPE . '/fields' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$params = wp_list_pluck( $response->get_data()['filters'], 'param', 'key' );
		// The store fetches this route on a type-chip switch; a raw `type` would be read as the listing type.
		$this->assertSame( 'field_type', $params['type'] ?? null );
		$this->assertSame( 'cuisine', $params['cuisine'] ?? null );
	}
}
