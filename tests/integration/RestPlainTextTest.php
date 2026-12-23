<?php
/**
 * Texts members typed leave the API as typed, because apps print them as they are.
 *
 * @package WBListora
 */

use WBListora\Core\Leads;
use WBListora\REST\Claims_Controller;
use WBListora\REST\Reviews_Controller;

/**
 * @group listora
 */
class RestPlainTextTest extends WP_UnitTestCase {

	public function test_messages_reviews_and_claims() {
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		$typed   = 'Room for a<b & "two"?';
		$lead    = Leads::record( $listing, array( 'name' => 'Ann', 'email' => 'ann@example.org', 'message' => $typed ) );
		$this->assertStringContainsString( '&lt;', Leads::get( $lead )['message'], 'The stored text stays.' );
		foreach ( array( "/listora/v1/leads/$lead", '/listora/v1/leads' ) as $path ) {
			$data = rest_do_request( new WP_REST_Request( 'GET', $path ) )->get_data();
			$this->assertSame( $typed, ( $data[0] ?? $data )['message'], $path );
		}

		$stored = wb_listora_clean_text( $typed );
		$this->assertStringContainsString( '&lt;', $stored );
		$row    = array( 'id' => 1, 'listing_id' => $listing, 'user_id' => 0, 'overall_rating' => 5, 'title' => $stored, 'content' => $stored, 'helpful_count' => 0, 'owner_reply' => $stored, 'owner_reply_at' => '', 'created_at' => '' );
		$review = Reviews_Controller::format_review_row( $row );
		$this->assertSame( array( $typed, $typed, $typed ), array( $review['title'], $review['content'], $review['owner_reply'] ) );
		$this->assertNull( Reviews_Controller::format_review_row( array( 'owner_reply' => null ) + $row )['owner_reply'] );

		$claim = Claims_Controller::format_claim_row( array( 'id' => 1, 'listing_id' => $listing, 'listing_title' => 'A', 'user_id' => 0, 'user_name' => '', 'user_email' => '', 'status' => 'pending', 'proof_text' => $stored, 'proof_files' => '', 'admin_notes' => null, 'created_at' => '' ) );
		$this->assertSame( array( $typed, '' ), array( $claim['proof_text'], $claim['admin_notes'] ) );
	}

	public function test_the_dashboard_reviews_leave_as_typed() {
		global $wpdb;
		do_action( 'rest_api_init' );
		$author  = self::factory()->user->create( array( 'display_name' => 'Tom &amp; Jerry' ) );
		$owner   = self::factory()->user->create();
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $owner, 'post_status' => 'publish', 'post_title' => 'Tea &amp; Cake' ) );
		$prefix  = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$wpdb->replace( "{$prefix}search_index", array( 'listing_id' => $listing, 'title' => 'Tea &amp; Cake', 'status' => 'publish' ) );
		$typed = 'Tea & cake: a<b, 5>3, code &lt;';
		$save  = static fn( $reply ) => $wpdb->insert( "{$prefix}reviews", array( 'listing_id' => $listing, 'user_id' => $author, 'overall_rating' => 5, 'title' => esc_html( str_replace( '&', '&amp;', $typed ) ), 'content' => 'Tea &amp; cake: a&lt;b, 5&gt;3, code &amp;lt;', 'owner_reply' => $reply, 'status' => 'approved', 'created_at' => current_time( 'mysql', true ) ) );
		$wpdb->query( "DELETE FROM {$prefix}reviews" );
		$save( 'a&lt;b' );

		foreach ( array( 'written' => $author, 'received' => $owner ) as $list => $user ) {
			wp_set_current_user( $user );
			foreach ( array( 'first', 'from the cache' ) as $read ) {
				$row = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/dashboard/reviews' ) )->get_data()[ $list ][0];
				$this->assertSame( array( $typed, $typed, 'a<b', 'Tea & Cake' ), array( $row['title'], $row['content'], $row['owner_reply'], $row['listing_title'] ), "$list, $read" );
			}
		}
		$this->assertSame( 'Tom & Jerry', $row['user_name'] );
	}
}
