<?php
/**
 * Who may delete a listing over REST: its owner, and whoever wp-admin would let.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 * @group rest
 */
class ListingDeletePermissionTest extends WP_UnitTestCase {

	private function listing( int $owner ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $owner,
			)
		);
	}

	private function bulk_trash( int $id ) {
		$request = new WP_REST_Request( 'POST', '/listora/v1/listings/bulk-moderate' );
		$request->set_body_params(
			array(
				'ids'    => array( $id ),
				'action' => 'trash',
			)
		);
		return rest_do_request( $request );
	}

	public function test_moderators_and_editors_cannot_delete_others_listings() {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$id    = $this->listing( $owner );

		// A moderator role as an add-on defines it: edits others, never deletes.
		add_role(
			'listing_moderator_test',
			'Moderator',
			array(
				'read'                            => true,
				'edit_listora_listings'           => true,
				'edit_others_listora_listings'    => true,
				'edit_published_listora_listings' => true,
			)
		);
		( new \WBListora\Core\Capabilities() )->add_caps();

		foreach ( array( 'listing_moderator_test', 'editor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertTrue( current_user_can( 'edit_others_listora_listings' ), "$role still moderates." );
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'DELETE', '/listora/v1/listings/' . $id ) )->get_status(), $role );
			$this->assertSame( array( $id ), wp_list_pluck( $this->bulk_trash( $id )->get_data()['failed'], 'id' ), $role );
			$this->assertSame( 'publish', get_post_status( $id ), $role );
		}
	}

	public function test_owner_and_administrator_can_delete() {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$mine  = $this->listing( $owner );
		wp_set_current_user( $owner );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'DELETE', '/listora/v1/listings/' . $mine ) )->get_status() );
		$this->assertSame( 'trash', get_post_status( $mine ) );

		$other = $this->listing( $owner );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->bulk_trash( $other );
		$this->assertSame( 'trash', get_post_status( $other ) );
	}
}
