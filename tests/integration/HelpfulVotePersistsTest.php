<?php
/**
 * A member's helpful vote still shows as theirs after a reload.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Listing_Data;

/**
 * @group listora
 */
class HelpfulVotePersistsTest extends WP_UnitTestCase {

	public function test_reviews_carry_the_current_members_vote() {
		global $wpdb;
		$prefix  = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$author  = self::factory()->user->create();
		$voter   = self::factory()->user->create();
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );

		$ids = array();
		foreach ( array( 'Great', 'Fine' ) as $title ) {
			$wpdb->insert( $prefix . 'reviews', array( 'listing_id' => $listing, 'user_id' => 'Great' === $title ? $author : self::factory()->user->create(), 'overall_rating' => 4, 'title' => $title, 'content' => 'A long enough review text here.', 'status' => 'approved', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
			$ids[ $title ] = (int) $wpdb->insert_id;
		}

		wp_set_current_user( $voter );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'POST', '/listora/v1/reviews/' . $ids['Great'] . '/helpful' ) )->get_status() );

		$voted = array_column( Listing_Data::get_reviews( $listing ), 'user_voted', 'title' );
		$this->assertSame( array( 'Great' => true, 'Fine' => false ), array( 'Great' => $voted['Great'], 'Fine' => $voted['Fine'] ) );

		wp_set_current_user( $author );
		$this->assertFalse( array_column( Listing_Data::get_reviews( $listing ), 'user_voted', 'title' )['Great'], 'Another member\'s vote is not yours.' );

		// The API says the same, to the voter only.
		foreach ( array( array( $voter, true ), array( $author, false ), array( 0, false ) ) as [ $viewer, $expected ] ) {
			wp_set_current_user( $viewer );
			$this->assertSame( array( 'Fine' => false, 'Great' => $expected ), $this->api_votes( $listing ), "Viewer $viewer" );
		}
	}

	public function test_the_api_reads_the_votes_once_for_the_page() {
		global $wpdb;
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', array( 'listing_id' => $listing, 'user_id' => self::factory()->user->create(), 'overall_rating' => 4, 'title' => "R$i", 'content' => 'A long enough review text here.', 'status' => 'approved', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
		}
		wp_set_current_user( self::factory()->user->create() );

		$reads = 0;
		add_filter(
			'query',
			function ( $sql ) use ( &$reads ) {
				$reads += (int) str_contains( $sql, 'review_votes' );
				return $sql;
			}
		);
		$this->assertCount( 5, $this->api_votes( $listing ) );
		$this->assertSame( 1, $reads );
	}

	private function api_votes( int $listing ): array {
		$data  = rest_do_request( new WP_REST_Request( 'GET', "/listora/v1/listings/$listing/reviews" ) )->get_data();
		$votes = array_column( $data['reviews'], 'user_voted', 'title' );
		ksort( $votes );
		return $votes;
	}
}
