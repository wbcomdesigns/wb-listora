<?php
/**
 * Listings with the same date (an import, a bulk create) all appear once across pages and index batches.
 *
 * @package WBListora\Tests\Integration
 * @group   listora
 */

namespace WBListora\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @group listora
 */
class SameDatePagesTest extends WP_UnitTestCase {

	/** @var string[] */
	private $queries = array();

	public function test_pages_and_batches_miss_no_listing() {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$ids  = self::factory()->post->create_many(
			25,
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $user,
				'post_date'   => '2026-01-01 10:00:00',
			)
		);
		sort( $ids );
		add_filter( 'posts_request', array( $this, 'keep' ) );

		wp_set_current_user( $user );
		do_action( 'rest_api_init', rest_get_server() );
		$seen = array();
		foreach ( array( 1, 2, 3 ) as $page ) {
			$request = new WP_REST_Request( 'GET', '/listora/v1/dashboard/listings' );
			$request->set_query_params(
				array(
					'per_page' => 10,
					'page'     => $page,
				)
			);
			$data = rest_do_request( $request )->get_data();
			$seen = array_merge( $seen, wp_list_pluck( $data['listings'] ?? $data['items'], 'id' ) );
		}
		sort( $seen );
		$this->assertSame( $ids, array_map( 'intval', $seen ) );
		$this->assertOrderedById( 'dashboard' );

		$this->queries = array();
		$stats         = ( new \WBListora\Search\Search_Indexer() )->batch_reindex( array( 'batch_size' => 10 ) );
		$this->assertSame( 25, $stats['indexed'] );
		$this->assertOrderedById( 'index' );
	}

	public function keep( $sql ) {
		$this->queries[] = $sql;
		return $sql;
	}

	/** A tie may come out right by luck, so the ORDER BY itself is checked too. */
	private function assertOrderedById( string $what ): void {
		$paged = preg_grep( '/listora_listing.*LIMIT \d+, 10/s', $this->queries );
		$this->assertNotEmpty( $paged, $what );
		foreach ( $paged as $sql ) {
			$this->assertMatchesRegularExpression( '/ORDER BY.*posts\.ID/s', $sql, $what );
		}
	}
}
