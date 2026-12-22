<?php
/**
 * A listing owner sees the reviews left on their listings, never the reviewer's IP address.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Dashboard_Data;

/**
 * @group listora
 * @group privacy
 */
class DashboardReviewPrivacyTest extends WP_UnitTestCase {

	public function test_reviews_received_and_written_carry_no_ip_address() {
		global $wpdb;
		$owner    = self::factory()->user->create();
		$reviewer = self::factory()->user->create();
		$listing  = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $owner ) );
		$wpdb->insert(
			$wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews',
			array(
				'listing_id'     => $listing,
				'user_id'        => $reviewer,
				'overall_rating' => 5,
				'title'          => 'Great',
				'content'        => 'Really great',
				'status'         => 'approved',
				'ip_address'     => '203.0.113.7',
			)
		);

		$received = Dashboard_Data::list_reviews_received( $owner, 10 );
		$written  = Dashboard_Data::list_reviews_written( $reviewer, 10 );

		$this->assertCount( 1, $received );
		$this->assertArrayNotHasKey( 'ip_address', $received[0] );
		$this->assertSame( 'Great', $received[0]['title'] );
		$this->assertCount( 1, $written );
		$this->assertArrayNotHasKey( 'ip_address', $written[0] );
	}

	/** The owner sees who wrote each review, by the public page's name, in no extra query per row. */
	public function test_reviews_received_name_the_reviewer() {
		global $wpdb;
		$owner   = self::factory()->user->create();
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $owner ) );
		$add     = static function ( $user_id ) use ( $wpdb, $listing ) {
			$wpdb->insert(
				$wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews',
				array(
					'listing_id'     => $listing,
					'user_id'        => $user_id,
					'overall_rating' => 5,
					'content'        => 'Good',
					'status'         => 'approved',
				)
			);
		};
		$count   = static function () use ( $wpdb, $owner ) {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$rows   = Dashboard_Data::list_reviews_received( $owner, 50 );
			return array( $wpdb->num_queries - $before, $rows );
		};

		$add( self::factory()->user->create( array( 'display_name' => 'Mira Rao' ) ) );
		$add( 0 );
		$add( 99999999 );
		list( $few, $rows ) = $count();
		$this->assertEqualsCanonicalizing( array( 'Mira Rao', 'Anonymous', 'Former member' ), array_column( $rows, 'user_name' ) );

		foreach ( self::factory()->user->create_many( 10 ) as $id ) {
			$add( $id );
		}
		list( $many, $rows ) = $count();
		$this->assertCount( 13, $rows );
		$this->assertSame( $few, $many );
	}
}
