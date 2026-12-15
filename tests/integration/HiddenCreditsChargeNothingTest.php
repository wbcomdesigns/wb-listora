<?php
/**
 * Members are never charged credits they cannot see or buy (owner decision 2026-12-15, card 10607023549).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class HiddenCreditsChargeNothingTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$s = (array) get_option( 'wb_listora_settings', array() );
		$s['default_listing_credit_cost'] = 2;
		$s['featured_credit_cost']        = 5;
		update_option( 'wb_listora_settings', $s );
	}

	public function tear_down() {
		remove_all_filters( 'wb_listora_show_credits' );
		parent::tear_down();
	}

	public function test_hidden_credits_cost_nothing_and_offer_no_paid_upgrade() {
		$member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $member ) );
		add_filter( 'wb_listora_show_credits', '__return_false' );

		// The form hid the cost while the submit still held 2 credits.
		$this->assertSame( 0, wb_listora_member_listing_cost( $member, 1 ) );
		$this->assertSame( 0, wb_listora_listing_submission_cost( $listing ) );
		$this->assertFalse( wb_listora_member_can_feature( $listing, $member ), 'Featuring is not given away free.' );
	}

	public function test_visible_credits_keep_their_prices() {
		$member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $member ) );
		add_filter( 'wb_listora_show_credits', '__return_true' );

		$this->assertSame( 2, wb_listora_member_listing_cost( $member, 1 ) );
		$this->assertSame( 2, wb_listora_listing_submission_cost( $listing ) );
		$this->assertTrue( wb_listora_member_can_feature( $listing, $member ) );
	}
}
