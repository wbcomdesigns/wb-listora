<?php
/**
 * Photos follow their review: only who may see the review gets the addresses.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Member_Blocks;
use WBListora\Core\Reviews_Model;
use WBListora\Tests\Factories\Factories;

/**
 * @group listora
 * @group reviews
 */
class ReviewPhotosVisibilityTest extends WP_UnitTestCase {

	private int $author;
	private int $owner;
	private int $listing;

	public function set_up() {
		parent::set_up();
		$this->author  = self::factory()->user->create();
		$this->owner   = self::factory()->user->create();
		$this->listing = Factories::listing()->create( array( 'title' => 'Place', 'type_slug' => 'restaurant', 'post_author' => $this->owner ) );
		wp_update_post( array( 'ID' => $this->listing, 'post_author' => $this->owner ) );
		add_filter(
			'wb_listora_review_photos',
			static function ( $photos, $rows ) {
				foreach ( $rows as $row ) {
					$photos[ (int) $row['id'] ] = array( array( 'id' => 1, 'small' => 's', 'large' => 'l', 'alt' => '' ) );
				}
				return $photos;
			},
			10,
			2
		);
	}

	private function review( string $status ): int {
		return Factories::review()->create( array( 'listing_id' => $this->listing, 'user_id' => $this->author, 'status' => $status ) );
	}

	private function sees( int $viewer, int $review ): bool {
		wp_set_current_user( $viewer );
		return array() !== Reviews_Model::photos( array( Reviews_Model::get( $review ) ) );
	}

	public function test_an_approved_review_shows_its_photos_to_everyone() {
		$this->assertTrue( $this->sees( 0, $this->review( 'approved' ) ) );
	}

	/** @dataProvider hidden_statuses */
	public function test_an_unapproved_review_shows_them_to_its_author_and_moderators_only( string $status ) {
		$review = $this->review( $status );
		$this->assertFalse( $this->sees( 0, $review ), 'guest' );
		$this->assertFalse( $this->sees( self::factory()->user->create(), $review ), 'member' );
		$this->assertFalse( $this->sees( $this->owner, $review ), 'listing owner' );
		$this->assertTrue( $this->sees( $this->author, $review ), 'author' );
		$moderator = self::factory()->user->create_and_get();
		$moderator->add_cap( 'moderate_listora_reviews' );
		$this->assertTrue( $this->sees( $moderator->ID, $review ), 'moderator' );
	}

	public function hidden_statuses(): array {
		return array( array( 'pending' ), array( 'rejected' ), array( 'spam' ) );
	}

	public function test_a_blocked_authors_photos_leave_the_owners_list_at_once_even_from_the_cache() {
		$this->review( 'approved' );
		wp_set_current_user( $this->owner );
		$get = static fn() => rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/dashboard/reviews' ) )->get_data()['received'][0]['photos'];
		$this->assertCount( 1, $get() );
		Member_Blocks::block( $this->owner, $this->author );
		$this->assertSame( array(), $get() );
	}

	public function test_the_listing_route_sends_photos_and_a_guest_never_gets_a_pending_one() {
		$shown = $this->review( 'approved' );
		Factories::review()->create( array( 'listing_id' => $this->listing, 'user_id' => $this->owner + 500, 'status' => 'pending' ) );
		wp_set_current_user( 0 );
		$reviews = rest_do_request( new WP_REST_Request( 'GET', "/listora/v1/listings/{$this->listing}/reviews" ) )->get_data()['reviews'];
		$this->assertSame( array( $shown ), wp_list_pluck( $reviews, 'id' ) );
		$this->assertSame( 's', $reviews[0]['photos'][0]['small'] );
	}

	public function test_the_profile_names_each_switch_except_those_the_owner_turned_off() {
		wp_set_current_user( $this->author );
		$keys = static fn() => wp_list_pluck( rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/dashboard/profile' ) )->get_data()['notification_events'], 'name', 'key' );
		$this->assertSame( 'Owner replied to my review', $keys()['review_reply'] );
		$settings                                  = (array) get_option( 'wb_listora_settings', array() );
		$settings['notifications']['review_reply'] = false;
		update_option( 'wb_listora_settings', $settings );
		$this->assertArrayNotHasKey( 'review_reply', $keys() );
		$this->assertArrayHasKey( 'review_received', $keys() );
	}
}
