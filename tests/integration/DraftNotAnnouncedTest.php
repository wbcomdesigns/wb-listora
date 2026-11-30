<?php
/**
 * A saved draft is not announced as submitted; the submit that follows announces the listing once.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Charge;

/**
 * @group listora
 */
class DraftNotAnnouncedTest extends WP_UnitTestCase {

	private int $listing = 0;

	public function set_up() {
		parent::set_up();
		$this->listing = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'draft',
				'post_author' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			)
		);
	}

	public function test_a_draft_is_not_announced_and_the_submit_announces_it_once() {
		$before = did_action( 'wb_listora_listing_submitted' );

		$this->assertFalse( Charge::announce_submitted( $this->listing ) );
		$this->assertSame( $before, did_action( 'wb_listora_listing_submitted' ), 'Saving a draft must not announce.' );

		wp_update_post(
			array(
				'ID'          => $this->listing,
				'post_status' => 'pending',
			)
		);
		$this->assertTrue( Charge::announce_submitted( $this->listing ) );
		$this->assertSame( $before + 1, did_action( 'wb_listora_listing_submitted' ), 'The submit announces exactly once.' );
	}
}
