<?php
/**
 * 2.3.3: a member waiting for deletion cannot bring listings back, a late deletion can still be cancelled, one member's
 * helpful vote counts once, and report and claim texts have a length limit. Each test fails on the code before.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WBListora\Privacy\Account_Deletion;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * @group listora
 * @group privacy
 */
class BoardFixes233Test extends WP_UnitTestCase {

	private int $member;
	private int $listing;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_wp_mail', '__return_true' );
		self::factory()->user->create( array( 'role' => 'administrator' ) ); // Takes over site content of a deleted member.
		$this->member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->listing = $this->listing_by( $this->member );
	}

	public function tear_down(): void {
		_set_cron_array( array() );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function listing_by( int $author ): int {
		return self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $author ) );
	}

	private function review_by( int $author ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', array( 'listing_id' => $this->listing, 'user_id' => $author, 'overall_rating' => 5, 'title' => 't', 'content' => 'c', 'status' => 'approved' ) );
		return (int) $wpdb->insert_id;
	}

	private function post( string $route, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/listora/v1' . $route );
		$request->set_body_params( $params );
		return rest_do_request( $request );
	}

	private function run_job(): void {
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
	}

	private function pause(): void {
		wp_set_current_user( $this->member );
		Account_Deletion::request_account_deletion( get_userdata( $this->member ), true );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ) );
		$this->run_job();
		$this->run_job();
		$this->assertNotSame( 'publish', get_post_status( $this->listing ), 'The pause hid the listing.' );
	}

	private function end_wait(): void {
		update_user_option( $this->member, Account_Deletion::PAUSE_OPTION, time() - DAY_IN_SECONDS );
	}

	public function test_a_paused_member_cannot_bring_listings_back(): void {
		$this->pause();
		foreach ( array( '/me/deactivate', '/me/reactivate' ) as $route ) {
			$answer = $this->post( $route );
			$this->assertSame( 403, $answer->get_status(), $route );
			$this->assertSame( 'listora_account_paused', $answer->get_data()['code'], $route );
		}
		$this->assertNotSame( 'publish', get_post_status( $this->listing ) );
	}

	public function test_a_member_who_deactivated_themselves_can_still_come_back(): void {
		wp_set_current_user( $this->member );
		$this->assertSame( 200, $this->post( '/me/deactivate' )->get_status() );
		$this->assertSame( 200, $this->post( '/me/reactivate' )->get_status() );
		$this->assertSame( 'publish', get_post_status( $this->listing ) );
	}

	public function test_a_late_deletion_can_be_cancelled_until_the_job_starts(): void {
		$this->pause();
		$this->end_wait();
		$state = Account_Deletion::payload( $this->member );
		$this->assertSame( 'scheduled', $state['status'] );
		$this->assertTrue( $state['can_cancel'] );
		$this->assertStringContainsString( 'has not started', $state['message'] );

		$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( 'publish', get_post_status( $this->listing ), 'Back without waiting for the scheduler.' );
		$this->run_job();
		$this->run_job();
		$this->assertNotFalse( get_userdata( $this->member ), 'A job that comes late deletes nothing.' );
		$this->assertSame( 'publish', get_post_status( $this->listing ) );
	}

	public function test_a_late_deletion_shows_cancel_on_the_dashboard_and_the_admin_screen(): void {
		$this->pause();
		$this->end_wait();
		$dashboard = do_blocks( '<!-- wp:listora/user-dashboard /-->' );
		$this->assertStringContainsString( 'has not started', $dashboard );
		$this->assertStringContainsString( 'listora-dashboard__notice--deletion', $dashboard );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		\WBListora\Admin\Account_Deletions_Page::render();
		$screen = (string) ob_get_clean();
		$this->assertStringContainsString( 'Starts soon', $screen );
		$this->assertStringContainsString( 'Cancel deletion', $screen );
	}

	public function test_once_the_job_has_started_there_is_no_way_back(): void {
		add_filter( 'wb_listora_account_delete_batch', static fn() => 1 );
		$this->listing_by( $this->member );
		$this->pause();
		$this->run_job();
		$this->run_job();
		$this->end_wait();
		$this->run_job();
		$this->assertNotFalse( get_userdata( $this->member ), 'More pages to go.' );
		$this->assertSame( 'deleting', Account_Deletion::deletion_status( $this->member )['status'] );
		$this->assertWPError( Account_Deletion::cancel_account_deletion( $this->member ) );
		for ( $i = 0; $i < 100 && get_userdata( $this->member ); $i++ ) {
			$this->run_job();
		}
		$this->assertFalse( get_userdata( $this->member ), 'The deletion still ends.' );
	}

	public function test_two_votes_at_once_count_once(): void {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$review = $this->review_by( $this->member );
		$voter  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $voter );
		// The other request's row lands right after this one has checked that there is none.
		$other = static function ( $sql ) use ( &$other, $wpdb, $prefix, $review, $voter ) {
			if ( str_contains( $sql, 'review_votes' ) && preg_match( '/^\s*INSERT/', $sql ) ) {
				remove_filter( 'query', $other );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$prefix}review_votes ( user_id, review_id, created_at ) VALUES ( %d, %d, %s )", $voter, $review, current_time( 'mysql', true ) ) ); // phpcs:ignore
			}
			return $sql;
		};
		add_filter( 'query', $other );
		$wpdb->suppress_errors( true );
		$answer = $this->post( "/reviews/{$review}/helpful" );
		$wpdb->suppress_errors( false );
		$this->assertSame( 409, $answer->get_status() );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT helpful_count FROM {$prefix}reviews WHERE id = %d", $review ) ) ); // phpcs:ignore

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 1, $this->post( "/reviews/{$review}/helpful" )->get_data()['helpful_count'], 'A normal vote counts.' );
	}

	public function test_report_details_and_claim_proof_have_a_limit(): void {
		$review = $this->review_by( $this->member );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 400, $this->post( "/reviews/{$review}/report", array( 'reason' => 'spam', 'details' => str_repeat( 'a', 1001 ) ) )->get_status() );
		$this->assertSame( 200, $this->post( "/reviews/{$review}/report", array( 'reason' => 'spam', 'details' => str_repeat( 'é', 1000 ) ) )->get_status() );

		$open = $this->listing_by( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 400, $this->post( '/claims', array( 'listing_id' => $open, 'proof_text' => str_repeat( 'a', 5001 ) ) )->get_status() );
		$this->assertLessThan( 300, $this->post( '/claims', array( 'listing_id' => $open, 'proof_text' => str_repeat( 'a', 5000 ) ) )->get_status() );
	}
}
