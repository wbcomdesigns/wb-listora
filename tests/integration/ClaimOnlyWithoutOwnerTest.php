<?php
/**
 * Only a listing with no owner can be claimed: one a member listed themselves already has one.
 *
 * @package WBListora\Tests
 */

use WBListora\REST\Claims_Controller;

/**
 * @group listora
 * @group claims
 */
class ClaimOnlyWithoutOwnerTest extends WP_UnitTestCase {

	private function listing( int $author ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
	}

	public function test_owner_rule(): void {
		$staff  = $this->listing( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$member = $this->listing( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$author = $this->listing( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$orphan = $this->listing( 0 );
		$taken  = $this->listing( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_post_meta( $taken, '_listora_is_claimed', true );

		$this->assertFalse( wb_listora_listing_has_owner( $staff ), 'A listing the directory staff put up is open to claim.' );
		$this->assertFalse( wb_listora_listing_has_owner( $orphan ) );
		$this->assertTrue( wb_listora_listing_has_owner( $member ), 'A member who listed it owns it.' );
		$this->assertTrue( wb_listora_listing_has_owner( $author ) );
		$this->assertTrue( wb_listora_listing_has_owner( $taken ) );
	}

	public function test_claiming_a_members_listing_is_refused(): void {
		update_option( 'wb_listora_settings', array_merge( (array) get_option( 'wb_listora_settings', array() ), array( 'enable_claims' => true ) ) );
		wp_set_current_user( self::factory()->user->create() );
		$listing = $this->listing( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$request = new WP_REST_Request( 'POST', '/listora/v1/claims' );
		$request->set_param( 'listing_id', $listing );
		$request->set_param( 'proof_text', 'I own this place and can prove it.' );
		$result = ( new Claims_Controller() )->submit_claim( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'listora_has_owner', $result->get_error_code() );
	}
}
