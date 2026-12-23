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
}
