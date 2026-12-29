<?php
/**
 * Reviews by a member whose account waits to be deleted leave the listing owner's dashboard, and come back.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Dashboard_Data;
use WBListora\Privacy\Account_Deletion;

/**
 * @group listora
 */
class PausedReviewerDashboardTest extends WP_UnitTestCase {

	public function test_reviews_by_a_paused_member_are_hidden_from_the_owner() {
		global $wpdb;
		$owner   = self::factory()->user->create();
		$paused  = self::factory()->user->create();
		$other   = self::factory()->user->create();
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $owner ) );
		foreach ( array( $paused, $other ) as $author ) {
			$wpdb->insert( $wpdb->prefix . 'listora_reviews', array( 'listing_id' => $listing, 'user_id' => $author, 'overall_rating' => 4, 'title' => 'Good', 'content' => 'Nice place', 'status' => 'approved', 'created_at' => current_time( 'mysql', true ) ) );
		}
		$total = static function () use ( $owner ): int {
			wp_set_current_user( $owner );
			return (int) rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/dashboard/reviews' ) )->get_data()['received_total'];
		};
		$this->assertSame( 2, $total() );

		update_user_option( $paused, Account_Deletion::PAUSE_OPTION, time() + WEEK_IN_SECONDS );
		$memo = new ReflectionProperty( Account_Deletion::class, 'paused_memo' );
		$memo->setValue( null, null );
		do_action( 'wb_listora_account_delete_paused', $paused, time() );

		$this->assertSame( 1, $total(), 'The cached answer is dropped too.' );
		$this->assertSame( 1, Dashboard_Data::count_reviews_unreplied( $owner ) );
		$this->assertSame( array( $other ), array_map( 'intval', array_column( Dashboard_Data::list_reviews_received( $owner, 10 ), 'user_id' ) ) );
		$memo->setValue( null, null );
	}
}
