<?php
/**
 * A member with no listings left is told before the form, not after filling it in (Basecamp 10642373878).
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Listing_Limits;

/**
 * @group listora
 */
class ListingLimitAtStartTest extends WP_UnitTestCase {

	private int $member = 0;

	public function set_up() {
		parent::set_up();
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->settings( array( 'listing_limits_per_role' => array( 'subscriber' => 1 ) ) );
		wp_set_current_user( $this->member );
	}

	public function tear_down() {
		unset( $_GET['edit'] );
		if ( wb_listora_credits_ready() ) {
			$GLOBALS['wpdb']->delete( \Wbcom\Credits\Ledger::table_name( 'listora' ), array( 'user_id' => $this->member ) );
		}
		wb_listora_get_setting( null, null, true );
		parent::tear_down();
	}

	private function settings( array $s ): void {
		update_option( 'wb_listora_settings', $s );
		wb_listora_get_setting( null, null, true );
	}

	private function form(): string {
		return do_blocks( '<!-- wp:listora/listing-submission /-->' );
	}

	public function test_the_form_opens_only_while_listings_are_left() {
		$this->assertStringContainsString( 'listora-submission__form', $this->form() );

		$id   = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $this->member ) );
		$html = $this->form();
		$this->assertStringContainsString( 'listora-submission__limit', $html );
		$this->assertStringContainsString( Listing_Limits::reached_text(), $html );
		$this->assertStringNotContainsString( 'listora-submission__form', $html );

		$_GET['edit'] = (string) $id;
		$this->assertStringContainsString( 'listora-submission__form', $this->form(), 'Editing is not adding.' );
	}

	public function test_paying_past_the_limit_opens_the_form_and_is_counted_only_on_submit() {
		self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $this->member ) );
		add_filter( 'wb_listora_show_credits', '__return_true' );
		$this->settings( array( 'listing_limits_per_role' => array( 'subscriber' => 1 ), 'listing_beyond_limit_behavior' => 'credits' ) );
		update_option( Listing_Limits::OVERFLOW_COST_OPTION, 5 );
		if ( ! wb_listora_credits_ready() ) {
			$this->markTestSkipped( 'The credits library is not ready.' );
		}
		global $wpdb;
		$ledger = \Wbcom\Credits\Ledger::table_name( 'listora' );
		$wpdb->delete( $ledger, array( 'user_id' => $this->member ) );
		$this->assertSame( 'insufficient_credits', Listing_Limits::limit_error( $this->member )->get_error_code() );

		\Wbcom\Credits\Credits::topup_money( WB_LISTORA_CREDITS_SLUG, $this->member, 7.0, 'test' );
		$fired = did_action( 'wb_listora_listing_limit_overflow' );
		$this->assertStringContainsString( 'listora-submission__form', $this->form() );
		$this->assertSame( $fired, did_action( 'wb_listora_listing_limit_overflow' ) );
		$this->assertTrue( Listing_Limits::enforce_on_create( true ) );
		$this->assertSame( $fired + 1, did_action( 'wb_listora_listing_limit_overflow' ) );
	}
}
