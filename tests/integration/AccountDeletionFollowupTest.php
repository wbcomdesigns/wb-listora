<?php
/**
 * Account deletion review follow-ups: Cancel restores the listings in the job's pages, a running wait's confirmed
 * request survives an email change, Tools > Erase finds the member by the request's stored user id, and a lead reply
 * never reaches a paused sender. Each test fails on the code before.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WBListora\Privacy\Account_Deletion;
use WP_UnitTestCase;

/**
 * @group listora
 * @group privacy
 */
class AccountDeletionFollowupTest extends WP_UnitTestCase {

	private int $member;

	/** @var array<int,array<string,mixed>> */
	private array $mails = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		add_filter( 'wb_listora_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->member = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'leaver@example.test',
			)
		);
	}

	public function tear_down(): void {
		_set_cron_array( array() );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function confirm(): int {
		$state = Account_Deletion::request_account_deletion( get_userdata( $this->member ) );
		_wp_privacy_account_request_confirmed( $state['request_id'] );
		do_action( 'user_request_action_confirmed', $state['request_id'] );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ) );
		return (int) $state['request_id'];
	}

	private function state(): array {
		return (array) get_option( 'wb_listora_erase_' . $this->member );
	}

	private function listing(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $this->member,
			)
		);
	}

	private function live( array $ids ): int {
		return count( array_filter( $ids, static fn( $id ) => 'publish' === get_post_status( $id ) ) );
	}

	public function test_cancel_unpauses_at_once_and_restores_the_listings_in_the_jobs_pages(): void {
		add_filter( 'wb_listora_account_delete_batch', static fn() => 1 );
		$ids = array( $this->listing(), $this->listing(), $this->listing() );
		$this->confirm();
		for ( $i = 0; $i < 10 && empty( $this->state()['hidden'] ); $i++ ) {
			Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		}
		$this->assertSame( 0, $this->live( $ids ) );

		$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ), 'Cancel unpauses at once.' );
		$this->assertSame( 0, $this->live( $ids ), 'No listing is restored inside the Cancel request.' );

		$runs = 0;
		while ( false !== get_option( 'wb_listora_erase_' . $this->member ) && $runs < 10 ) {
			Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
			++$runs;
			if ( $runs < 3 ) {
				$this->assertSame( $runs, $this->live( $ids ), 'One listing a page.' );
			}
		}
		$this->assertSame( 3, $this->live( $ids ) );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $this->member ), 'The job is done.' );
	}

	private function pending_jobs(): int {
		$args = array( $this->member, get_current_blog_id() );
		$n    = function_exists( 'as_get_scheduled_actions' ) ? count(
			as_get_scheduled_actions(
				array(
					'hook'     => Account_Deletion::ERASE_HOOK,
					'args'     => $args,
					'status'   => 'pending',
					'per_page' => 10,
				),
				'ids'
			)
		) : 0;
		return $n + ( wp_next_scheduled( Account_Deletion::ERASE_HOOK, $args ) ? 1 : 0 );
	}

	/** Hide three listings, Cancel, and run the first restore page (one listing a page); returns the listings. */
	private function cancel_mid_restore(): array {
		add_filter( 'wb_listora_account_delete_batch', static fn() => 1 );
		$ids = array( $this->listing(), $this->listing(), $this->listing() );
		$this->confirm();
		for ( $i = 0; $i < 10 && empty( $this->state()['hidden'] ); $i++ ) {
			Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		}
		$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		$this->assertSame( 1, $this->live( $ids ) );
		$this->assertSame( 'restore', $this->state()['kind'] ?? '' );
		return $ids;
	}

	public function test_deleting_again_during_the_restore_keeps_the_deletions_state_and_job(): void {
		$this->cancel_mid_restore();
		// The member asks to delete again while the next restore page is putting a listing back.
		$again = function () use ( &$again, &$request_id ) {
			remove_action( 'transition_post_status', $again );
			$request_id = $this->confirm();
		};
		$request_id = 0;
		add_action( 'transition_post_status', $again );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );

		$this->assertGreaterThan( 0, $request_id );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( $request_id, (int) ( $this->state()['request'] ?? 0 ), 'The new deletion keeps its state.' );
		$this->assertSame( 1, $this->pending_jobs(), 'The new deletion keeps its job.' );
	}

	public function test_a_restore_page_stops_when_the_member_has_deactivated(): void {
		$ids = $this->cancel_mid_restore();
		update_user_meta( $this->member, \WBListora\Privacy\Account_Manager::DEACTIVATED_META, time() );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		$this->assertSame( 1, $this->live( $ids ), 'Nothing more goes back.' );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $this->member ), 'The restore is dropped.' );
	}

	public function test_deactivating_drops_a_pending_restore(): void {
		$ids = $this->cancel_mid_restore();
		\WBListora\Privacy\Account_Manager::deactivate( $this->member );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $this->member ), 'The restore is dropped.' );
		$this->assertSame( 0, $this->pending_jobs(), 'Its job is gone.' );
		$this->assertSame( 0, $this->live( $ids ) );
	}

	public function test_a_running_waits_request_survives_an_email_change_and_another_ask(): void {
		$request_id = $this->confirm();
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'moved@example.test',
			)
		);
		$state = Account_Deletion::request_account_deletion( get_userdata( $this->member ) );

		$this->assertSame( 'scheduled', $state['status'] );
		$this->assertSame( 'request-confirmed', get_post_status( $request_id ), 'The confirmed request stays.' );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ) );
	}

	public function test_tools_erase_finds_the_member_by_the_request_after_an_email_change(): void {
		$this->confirm();
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'moved@example.test',
			)
		);
		// Another account now holds the address the request was filed with.
		self::factory()->user->create( array( 'user_email' => 'leaver@example.test' ) );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$ids     = array_filter( array_keys( $erasers ), static fn( $id ) => 0 === strpos( (string) $id, 'wb-listora' ) );
		$this->assertNotEmpty( $ids );
		foreach ( $ids as $id ) {
			$reply = call_user_func( $erasers[ $id ]['callback'], 'leaver@example.test', 1 );
			$this->assertFalse( $reply['items_removed'], $id );
			$this->assertStringContainsString( 'is deleted on', implode( ' ', $reply['messages'] ), $id );
		}
	}

	public function test_a_lead_reply_never_reaches_a_paused_sender(): void {
		$owner   = self::factory()->user->create( array( 'role' => 'author' ) );
		$listing = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $owner,
			)
		);
		$lead    = array(
			'id'         => 1,
			'listing_id' => $listing,
			'sender_id'  => $this->member,
			'name'       => 'Leaver',
			'email'      => 'leaver@example.test',
			'message'    => 'Is it open?',
		);
		$this->confirm();
		$this->mails = array();

		$sent = apply_filters( 'wb_listora_send_lead_reply', false, $lead, 'Yes, open.', $owner );

		$this->assertFalse( $sent );
		$this->assertSame( array(), array_filter( $this->mails, static fn( $m ) => in_array( 'leaver@example.test', (array) $m['to'], true ) ) );
	}
}
