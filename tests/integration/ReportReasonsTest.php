<?php
/**
 * The reasons a client is told about are the ones the report routes accept.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 * @group rest
 */
class ReportReasonsTest extends WP_UnitTestCase {

	private function accepted( string $route ): array {
		$routes = rest_get_server()->get_routes();
		return $routes[ $route ][0]['args']['reason']['enum'];
	}

	public function test_app_config_sends_what_each_report_route_accepts() {
		add_filter( 'wb_listora_review_report_reasons', static fn( $reasons ) => $reasons + array( 'rude' => 'Rude' ) );
		$GLOBALS['wp_rest_server'] = null;

		$sent = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data()['report_reasons'];

		$this->assertTrue( array_is_list( $sent['listing'] ) && array_is_list( $sent['review'] ) );
		$this->assertSame( $this->accepted( '/listora/v1/listings/(?P<id>[\d]+)/report' ), array_column( $sent['listing'], 'value' ) );
		$this->assertSame( $this->accepted( '/listora/v1/reviews/(?P<id>[\d]+)/report' ), array_column( $sent['review'], 'value' ) );
		$this->assertContains( array( 'value' => 'rude', 'label' => 'Rude' ), $sent['review'] );
		$this->assertNotContains( 'inaccurate', array_column( $sent['review'], 'value' ) );
		$this->assertSame( array( 'inaccurate', 'spam', 'closed', 'duplicate', 'offensive', 'other' ), array_column( $sent['listing'], 'value' ) );
	}
}
