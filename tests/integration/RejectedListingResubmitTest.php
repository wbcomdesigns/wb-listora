<?php
/**
 * A member who corrects a rejected listing sends it back to review, and the owner is told.
 *
 * It only got its new text: it stayed Rejected and nobody was told (Basecamp 10642362770).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class RejectedListingResubmitTest extends WP_UnitTestCase {

	private int $member = 0;
	private array $subjects = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->subjects[] = (string) $atts['subject'];
				return true;
			},
			10,
			2
		);
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		if ( ! term_exists( 'resubmit-test', 'listora_listing_type' ) ) {
			wp_insert_term( 'Resubmit test', 'listora_listing_type', array( 'slug' => 'resubmit-test' ) );
			\WBListora\Core\Listing_Type_Registry::instance()->flush();
		}
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		wb_listora_get_setting( null, null, true );
		parent::tear_down();
	}

	private function listing( string $status ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => $status, 'post_author' => $this->member, 'post_title' => 'Cafe' ) );
		wp_set_object_terms( $id, 'resubmit-test', 'listora_listing_type' );
		$this->subjects = array();
		return $id;
	}

	private function reject( int $id ): void {
		update_post_meta( $id, '_listora_rejection_reason', 'Add the address' );
		\WBListora\Workflow\Status_Manager::change_status( $id, 'listora_rejected' );
		$this->assertSame( 'listora_rejected', get_post_status( $id ) );
		$this->subjects = array();
	}

	private function save( int $id, int $user, array $more = array() ): WP_REST_Response {
		wp_set_current_user( $user );
		$req = new WP_REST_Request( 'POST', '/listora/v1/submit' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $more + array( 'listing_id' => $id, 'title' => 'Cafe on Main', 'listing_type' => 'resubmit-test', 'description' => 'New text', 'agree_terms' => true ) ) );
		return rest_do_request( $req );
	}

	public function test_the_corrected_listing_waits_again_and_the_owner_is_told_once() {
		$id = $this->listing( 'pending' );
		$this->reject( $id );
		$before = did_action( 'wb_listora_listing_submitted' );
		$data   = $this->save( $id, $this->member )->get_data();

		$this->assertSame( 'pending', get_post_status( $id ) );
		$this->assertTrue( $data['submitted'] );
		$this->assertStringContainsString( 'waiting for review', $data['message'] );
		$this->assertSame( 1, did_action( 'wb_listora_listing_submitted' ) - $before );
		$this->assertNotEmpty( preg_grep( '/New listing/', $this->subjects ) );
		$this->assertSame( '', (string) get_post_meta( $id, '_listora_rejection_reason', true ), 'The old reason is gone.' );
	}

	public function test_it_never_goes_live_by_itself() {
		update_option( 'wb_listora_settings', array( 'moderation' => 'auto_approve' ) );
		add_filter( 'user_has_cap', static fn( $caps ) => array( 'publish_listora_listings' => true ) + $caps );
		wb_listora_get_setting( null, null, true );
		$id = $this->listing( 'pending' );
		$this->reject( $id );
		foreach ( array( array(), array( 'status' => 'publish' ) ) as $more ) {
			$this->save( $id, $this->member, $more );
			$this->assertSame( 'pending', get_post_status( $id ) );
			$this->reject( $id );
		}
	}

	public function test_buy_credits_saves_the_corrections_and_it_stays_rejected() {
		$id = $this->listing( 'pending' );
		$this->reject( $id );
		$response = $this->save( $id, $this->member, array( 'status' => 'draft' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['submitted'] );
		$this->assertSame( 'listora_rejected', get_post_status( $id ) );
		$this->assertSame( 'New text', get_post( $id )->post_content );
		$this->assertSame( 'Add the address', \WBListora\Workflow\Status_Manager::rejection_reason( get_post( $id ) ) );
		$this->assertSame( array(), $this->subjects );
	}

	public function test_a_refusal_is_remembered_until_the_listing_is_live() {
		$id = $this->listing( 'pending' );
		$this->assertFalse( \WBListora\Workflow\Status_Manager::was_refused( $id ) );
		\WBListora\Workflow\Status_Manager::change_status( $id, 'listora_rejected' ); // No reason given.
		$this->save( $id, $this->member );
		$this->assertSame( 'pending', get_post_status( $id ) );
		$this->assertTrue( \WBListora\Workflow\Status_Manager::was_refused( $id ) );
		\WBListora\Workflow\Status_Manager::change_status( $id, 'publish' );
		$this->assertFalse( \WBListora\Workflow\Status_Manager::was_refused( $id ) );
	}

	public function test_a_moderators_edit_decides_nothing() {
		$id = $this->listing( 'pending' );
		$this->reject( $id );
		$this->save( $id, self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 'listora_rejected', get_post_status( $id ) );
		$this->assertSame( array(), $this->subjects );
	}

	public function test_other_listings_keep_their_status() {
		foreach ( array( 'publish', 'listora_deactivated', 'listora_expired', 'pending' ) as $status ) {
			$id = $this->listing( $status );
			$this->save( $id, $this->member );
			$this->assertSame( $status, get_post_status( $id ) );
			$this->assertSame( array(), preg_grep( '/New listing/', $this->subjects ) );
		}
	}

	public function test_it_is_paid_once_after_the_first_payment_was_given_back() {
		add_filter( 'wb_listora_show_credits', '__return_true' );
		if ( ! wb_listora_credits_ready() ) {
			$this->markTestSkipped( 'The credits library is not ready.' );
		}
		global $wpdb;
		$table = \Wbcom\Credits\Ledger::table_name( 'listora' );
		$wpdb->delete( $table, array( 'user_id' => $this->member ) );
		update_option( 'wb_listora_settings', array( 'default_listing_credit_cost' => 5 ) );
		wb_listora_get_setting( null, null, true );
		\Wbcom\Credits\Credits::topup_money( 'listora', $this->member, 7.0, 'test' );

		$id = $this->listing( 'draft' );
		$this->save( $id, $this->member );
		$this->assertSame( 2.0, (float) wb_listora_credit_balance( $this->member ) );
		$this->reject( $id );
		$this->assertSame( 7.0, (float) wb_listora_credit_balance( $this->member ), 'Rejected: given back.' );
		$this->save( $id, $this->member );
		$this->assertSame( 2.0, (float) wb_listora_credit_balance( $this->member ), 'Sent again: held again.' );
		\WBListora\Workflow\Status_Manager::change_status( $id, 'publish' );
		$this->assertSame( 2.0, (float) wb_listora_credit_balance( $this->member ), 'Approved: paid once.' );
		$wpdb->delete( $table, array( 'user_id' => $this->member ) );
	}

	public function test_terms_are_asked_only_when_there_are_terms() {
		$id = $this->listing( 'draft' );
		$this->assertSame( 200, $this->save( $id, $this->member, array( 'agree_terms' => false ) )->get_status() );
		$this->assertSame( '', (string) get_post_meta( $id, '_listora_terms_accepted', true ) );

		$id = $this->listing( 'draft' );
		$this->save( $id, $this->member );
		$this->assertSame( '', (string) get_post_meta( $id, '_listora_terms_accepted', true ), 'No terms, so no agreement on record.' );

		update_option( 'wb_listora_settings', array( 'legal_terms_url' => 'https://example.com/terms' ) );
		wb_listora_get_setting( null, null, true );
		$id = $this->listing( 'draft' );
		$this->assertSame( 400, $this->save( $id, $this->member, array( 'agree_terms' => false ) )->get_status() );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( 200, $this->save( $id, $this->member )->get_status() );
		$this->assertNotSame( '', (string) get_post_meta( $id, '_listora_terms_accepted', true ) );
	}

	public function test_the_menu_shows_what_waits() {
		global $menu, $submenu, $wpdb;
		$keep    = array( $menu, $submenu );
		$menu    = array( array( 'Listora', 'read', 'listora' ) );
		$submenu = array( 'listora' => array( array( 'All Listings', 'read', 'edit.php?post_type=listora_listing' ), array( 'Reviews', 'read', 'listora-reviews' ), array( 'Settings', 'read', 'listora-settings' ) ) );
		$id      = $this->listing( 'pending' );
		$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', array( 'listing_id' => $id, 'user_id' => $this->member, 'overall_rating' => 4, 'title' => 'Good', 'content' => 'Good food', 'status' => 'pending', 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ) );
		$admin   = ( new ReflectionClass( \WBListora\Admin\Admin::class ) )->newInstanceWithoutConstructor();

		wp_set_current_user( $this->member );
		$admin->show_waiting_counts();
		$this->assertSame( 'Listora', $menu[0][0], 'A member sees no number.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$admin->show_waiting_counts();
		$this->assertStringContainsString( 'count-', $menu[0][0] );
		$this->assertStringContainsString( 'count-', $submenu['listora'][0][0] );
		$this->assertStringContainsString( 'count-', $submenu['listora'][1][0] );
		$this->assertSame( 'Settings', $submenu['listora'][2][0] );
		list( $menu, $submenu ) = $keep;
	}

	public function test_a_refused_listing_that_became_a_draft_still_waits_for_a_person() {
		update_option( 'wb_listora_settings', array( 'moderation' => 'auto_approve' ) );
		wb_listora_get_setting( null, null, true );
		$id = $this->listing( 'pending' );
		$this->reject( $id );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'pending' ) );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); // What a failed charge leaves.
		$this->save( $id, $this->member );
		$this->assertSame( 'pending', get_post_status( $id ) );

		$fresh = $this->listing( 'draft' );
		$this->save( $fresh, $this->member );
		$this->assertSame( 'publish', get_post_status( $fresh ), 'A draft nobody refused still goes live.' );
	}
}
