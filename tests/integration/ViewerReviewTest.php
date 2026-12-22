<?php
/**
 * The reviews answer says what the signed-in member's own review here is.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ViewerReviewTest extends WP_UnitTestCase {

	private function answer( int $listing, int $viewer ): array {
		wp_set_current_user( $viewer );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/listings/' . $listing . '/reviews' ) );
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data();
	}

	public function test_only_the_reviewer_gets_their_review_in_every_state() {
		global $wpdb;
		do_action( 'rest_api_init' );
		$listing  = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => self::factory()->user->create() ) );
		$other    = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		$reviewer = self::factory()->user->create();
		$member   = self::factory()->user->create();

		$this->assertNull( $this->answer( $listing, $reviewer )['viewer_review'], 'No review yet.' );

		$table = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews';
		$wpdb->insert( $table, array( 'listing_id' => $listing, 'user_id' => $reviewer, 'overall_rating' => 4, 'title' => 'Good', 'content' => 'Good place.', 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$id = (int) $wpdb->insert_id;

		// Rejected too: the site refuses a second review then, so an app must not offer the form.
		foreach ( array( 'pending', 'approved', 'rejected' ) as $status ) {
			$wpdb->update( $table, array( 'status' => $status ), array( 'id' => $id ) );
			$this->assertSame( array( 'id' => $id, 'status' => $status ), $this->answer( $listing, $reviewer )['viewer_review'] );
			$this->assertTrue( \WBListora\Core\Listing_Data::review_limit_reached( $listing, $reviewer ) );
			$this->assertSame( 'pending' === $status, \WBListora\Core\Listing_Data::has_pending_review( $listing, $reviewer ) );
			$this->assertNull( $this->answer( $listing, $member )['viewer_review'], 'Another member.' );
			$this->assertNull( $this->answer( $listing, 0 )['viewer_review'], 'A visitor.' );
			$this->assertNull( $this->answer( $other, $reviewer )['viewer_review'], 'Another listing.' );
		}
	}
}
