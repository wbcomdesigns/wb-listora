<?php
/**
 * Review fixes on account deletion: a pending listing never comes back published, the pause is read per listing,
 * a file embedded in a top-level page is kept, a page that changes nothing is a failed step, a listing handed over
 * is never left deactivated, and a paused member is sent nothing. Each test fails on the code before.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WBListora\Privacy\Account_Deletion;
use WBListora\Privacy\Account_Manager;
use WBListora\Workflow\Notifications;
use WP_UnitTestCase;

/**
 * @group listora
 * @group privacy
 */
class AccountDeletionReviewFixesTest extends WP_UnitTestCase {

	private int $member;
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'wb_listora_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	public function tear_down(): void {
		_set_cron_array( array() );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function listing( string $status ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => $status,
				'post_author' => $this->member,
			)
		);
	}

	private function confirm(): int {
		$state = Account_Deletion::request_account_deletion( get_userdata( $this->member ) );
		_wp_privacy_account_request_confirmed( $state['request_id'] );
		do_action( 'user_request_action_confirmed', $state['request_id'] );
		return (int) $state['request_id'];
	}

	private function state(): array {
		return (array) get_option( 'wb_listora_erase_' . $this->member );
	}

	/** Run the job until it stops itself or fails; returns the exception message, '' when it ran dry. */
	private function run_until_stopped( int $max = 30 ): string {
		for ( $i = 0; $i < $max && false !== get_option( 'wb_listora_erase_' . $this->member ); $i++ ) {
			try {
				Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
			} catch ( \RuntimeException $e ) {
				return $e->getMessage();
			}
		}
		return '';
	}

	// A listing waiting for review that the pause (or deactivation) took offline goes back to review, never live:
	// through the per-listing Reactivate route and through a plain save by its owner.
	public function test_a_pending_listing_taken_offline_never_comes_back_published(): void {
		$rest = $this->listing( 'pending' );
		$save = $this->listing( 'pending' );
		$this->assertSame( 2, Account_Manager::hide_listings( $this->member, array( 'listora_listing' ), 0, array( 'pending' ) ) );
		$this->assertSame( 'listora_deactivated', get_post_status( $rest ) );

		wp_set_current_user( $this->member );
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'POST', "/listora/v1/listings/{$rest}/reactivate" ) );
		$this->assertLessThan( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'pending', get_post_status( $rest ) );
		$this->assertSame( '', get_post_meta( $rest, Account_Manager::LISTING_PRIOR_STATUS_META, true ), 'the marker goes once restored' );

		wp_update_post(
			array(
				'ID'          => $save,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 'pending', get_post_status( $save ) );
	}

	// Cancel in another request while a hide page runs: the page stops at its next listing.
	public function test_the_hide_page_stops_once_the_pause_is_gone(): void {
		$ids = array( $this->listing( 'publish' ), $this->listing( 'publish' ), $this->listing( 'publish' ) );
		$this->confirm();
		$cancel = function ( $new_status ) {
			if ( 'listora_deactivated' === $new_status ) {
				delete_user_option( $this->member, Account_Deletion::PAUSE_OPTION ); // Another request's Cancel.
			}
		};
		add_action( 'transition_post_status', $cancel );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		remove_action( 'transition_post_status', $cancel );
		$hidden = count( array_filter( $ids, static fn( $id ) => 'listora_deactivated' === get_post_status( $id ) ) );
		$this->assertSame( 1, $hidden );
	}

	// Cancel restores the listings while the account is still paused, then lifts the pause.
	public function test_cancel_restores_listings_before_lifting_the_pause(): void {
		$listing = $this->listing( 'publish' );
		$this->confirm();
		for ( $i = 0; $i < 5 && empty( $this->state()['hidden'] ); $i++ ) {
			Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		}
		$this->assertSame( 'listora_deactivated', get_post_status( $listing ) );
		$paused_then = null;
		$spy         = function ( $new_status ) use ( &$paused_then ) {
			if ( 'publish' === $new_status ) {
				wp_cache_delete( $this->member, 'user_meta' );
				$paused_then = Account_Deletion::is_paused( $this->member );
			}
		};
		add_action( 'transition_post_status', $spy );
		$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );
		remove_action( 'transition_post_status', $spy );
		$this->assertSame( 'publish', get_post_status( $listing ) );
		$this->assertTrue( $paused_then );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
	}

	// The member's upload embedded in a top-level page (no parent) is still in use: kept, given to the first admin.
	public function test_an_upload_embedded_in_a_top_level_page_is_kept(): void {
		$upload = self::factory()->attachment->create(
			array(
				'post_author'    => $this->member,
				'post_parent'    => 0,
				'post_mime_type' => 'image/jpeg',
				'file'           => '2026/12/member-shot.jpg',
			)
		);
		update_post_meta( $upload, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, 1 );
		update_post_meta( $upload, '_wp_attached_file', '2026/12/member-shot.jpg' );
		self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_parent'  => 0,
				'post_author'  => $this->admin,
				'post_content' => '<img class="wp-image-' . $upload . '" src="/wp-content/uploads/2026/12/member-shot.jpg">',
			)
		);
		$this->confirm();
		update_user_option( $this->member, Account_Deletion::PAUSE_OPTION, time() - 1 );
		$this->run_until_stopped();

		$this->assertFalse( get_userdata( $this->member ) );
		clean_post_cache( $upload );
		$this->assertNotNull( get_post( $upload ), 'still shown on the page' );
		$this->assertNotSame( $this->member, (int) get_post( $upload )->post_author );
		$this->assertTrue( user_can( (int) get_post( $upload )->post_author, 'manage_options' ), 'given to the first admin' );
	}

	// A full hide page whose listings all refuse to move is a failed step, not "everything hidden".
	public function test_a_hide_page_that_moves_nothing_is_a_failed_step(): void {
		add_filter( 'wb_listora_account_delete_batch', static fn() => 2 );
		$stuck = array( $this->listing( 'publish' ), $this->listing( 'publish' ) );
		$rest  = $this->listing( 'publish' );
		add_filter( 'wb_listora_allow_status_transition', static fn( $allow, $old, $new, $id ) => in_array( (int) $id, $stuck, true ) ? false : $allow, 10, 4 );
		$this->confirm();
		$this->assertStringContainsString( 'failed', $this->run_until_stopped() );
		$this->assertEmpty( $this->state()['hidden'] ?? false, 'never marked as all hidden' );
		$this->assertSame( 'publish', get_post_status( $rest ), 'not hidden either: the owner is told the job stopped' );
	}

	// A page of uploads none of which can be deleted stops the job before the account goes, so core never hands them on.
	public function test_a_media_page_that_deletes_nothing_keeps_the_account(): void {
		$upload = self::factory()->attachment->create(
			array(
				'post_author' => $this->member,
				'post_parent' => 0,
			)
		);
		update_post_meta( $upload, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, 1 );
		add_filter( 'pre_delete_attachment', static fn( $check, $post ) => (int) $post->ID === $upload ? false : $check, 10, 2 );
		$this->confirm();
		update_user_option( $this->member, Account_Deletion::PAUSE_OPTION, time() - 1 );
		$this->assertStringContainsString( 'failed', $this->run_until_stopped() );
		$this->assertNotFalse( get_userdata( $this->member ) );
		$this->assertSame( $this->member, (int) get_post( $upload )->post_author );
	}

	// Reassigned listings never stay deactivated under their new owner: one the member switched off goes as a draft.
	public function test_a_reassigned_listing_with_no_marker_becomes_a_draft(): void {
		$off = $this->listing( 'listora_deactivated' );
		add_filter( 'wb_listora_account_deletion_listing_strategy', static fn() => 'reassign' );
		add_filter( 'wb_listora_account_deletion_reassign_user_id', fn() => $this->admin );
		$this->confirm();
		update_user_option( $this->member, Account_Deletion::PAUSE_OPTION, time() - 1 );
		$this->run_until_stopped();
		$this->assertSame( $this->admin, (int) get_post( $off )->post_author );
		$this->assertSame( 'draft', get_post_status( $off ) );
	}

	// A paused member is sent nothing: no email, no push (which asks the same gate), no bell.
	public function test_a_paused_member_is_sent_no_notifications(): void {
		$this->assertTrue( Notifications::should_send( 'listing_approved', $this->member ) );
		$created = 0;
		add_action( 'wb_listora_notification_created', static function () use ( &$created ) {
			++$created;
		} );
		$this->confirm();
		$this->assertFalse( Notifications::should_send( 'listing_approved', $this->member ) );
		$this->assertFalse( Notifications::should_send( 'listing_approved', $this->member, array( 'channel' => 'push' ) ) );
		$listing = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'pending',
				'post_author' => $this->member,
			)
		);
		wp_set_current_user( $this->admin );
		wp_update_post(
			array(
				'ID'          => $listing,
				'post_status' => 'publish',
			)
		);
		$this->assertSame( 0, $created, 'no bell or push for the paused member' );
	}
}
