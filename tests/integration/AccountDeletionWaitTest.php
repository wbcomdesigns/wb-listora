<?php
/**
 * "Delete my account" (Account Deletion Standard): confirm, a paused wait with Cancel, then the
 * delete job removes everything the member posted (reviews with their star ratings, listings, saved listings, claims,
 * reports, messages), a page per job, and the account. Payments stay without the billing name and email. Also the
 * clean-up when anyone else deletes the account.
 *
 * @package WBListora\Tests\Integration
 * @group   listora
 * @group   privacy
 */

namespace WBListora\Tests\Integration;

use WBListora\Core\Member_Suspension;
use WBListora\Privacy\Account_Deletion;
use WP_UnitTestCase;

/**
 * @group listora
 * @group privacy
 */
class AccountDeletionWaitTest extends WP_UnitTestCase {

	private int $member;
	private int $owner;
	private int $other_listing;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'wb_listora_account_delete_wait', static fn() => HOUR_IN_SECONDS );
		$this->member        = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->owner         = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other_listing = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $this->owner,
			)
		);
	}

	public function tear_down(): void {
		_set_cron_array( array() );
		parent::tear_down();
	}

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $name;
	}

	private function rows( string $name, int $uid, string $col = 'user_id' ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed names.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( $name )} WHERE {$col} = %d", $uid ) );
	}

	/**
	 * 5,000+ rows: 1,800 reviews, 1,800 saved listings, 700 claims, 700 messages, 30 payments, 12 listings, plus one
	 * approved review on another owner's listing and a report.
	 *
	 * @return int The approved review on the other listing.
	 */
	private function seed( int $uid ): int {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$owner = $this->owner;
		$bulk  = function ( string $table, string $cols, int $n, callable $row ) use ( $wpdb ) {
			foreach ( array_chunk( range( 1, $n ), 500 ) as $chunk ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- each row prepared.
				$wpdb->query( "INSERT INTO {$this->table( $table )} ({$cols}) VALUES " . implode( ',', array_map( $row, $chunk ) ) );
			}
		};
		$bulk( 'reviews', 'listing_id,user_id,overall_rating,title,content,status,created_at,updated_at', 1800, static fn( $i ) => $wpdb->prepare( "(%d,%d,3,'t','c','pending',%s,%s)", 200000 + $i, $uid, $now, $now ) );
		$bulk( 'favorites', 'listing_id,user_id', 1800, static fn( $i ) => $wpdb->prepare( '(%d,%d)', 300000 + $i, $uid ) );
		$bulk( 'claims', 'listing_id,user_id,proof_text', 700, static fn( $i ) => $wpdb->prepare( "(%d,%d,'proof')", 400000 + $i, $uid ) );
		$bulk( 'leads', 'listing_id,owner_id,sender_id,email,message,created_at', 700, static fn( $i ) => $wpdb->prepare( "(%d,%d,%d,'me@example.test','hi',%s)", 500000 + $i, $owner, $uid, $now ) );
		$bulk( 'payments', 'user_id,gateway,gateway_payment_id,billing_name,billing_email', 30, static fn( $i ) => $wpdb->prepare( "(%d,'test',%s,'Pat Member','me@example.test')", $uid, "p{$uid}-{$i}" ) );
		for ( $i = 0; $i < 12; $i++ ) {
			self::factory()->post->create(
				array(
					'post_type'   => 'listora_listing',
					'post_status' => 'publish',
					'post_author' => $uid,
				)
			);
		}
		$wpdb->insert(
			$this->table( 'reviews' ),
			array(
				'listing_id'     => $this->other_listing,
				'user_id'        => $uid,
				'overall_rating' => 1,
				'title'          => 'Bad',
				'content'        => 'Bad',
				'status'         => 'approved',
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		$review = (int) $wpdb->insert_id;
		update_option( '_listora_listing_reports_' . $this->other_listing, array( array( 'user_id' => $uid, 'reason' => 'spam', 'details' => 'call 555' ) ) );
		return $review;
	}

	/** Confirm the member's own request the way core's email link does. */
	private function confirm( int $uid ): int {
		$state = Account_Deletion::request_account_deletion( get_userdata( $uid ) );
		$this->assertIsArray( $state );
		$this->assertSame( 'pending', $state['status'] );
		_wp_privacy_account_request_confirmed( $state['request_id'] );
		do_action( 'user_request_action_confirmed', $state['request_id'] );
		return (int) $state['request_id'];
	}

	/** Pending copies of the member's job, in Action Scheduler and in WP-Cron. */
	private function pending_jobs( int $uid ): int {
		$args = array( $uid, get_current_blog_id() );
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
		foreach ( (array) _get_cron_array() as $hooks ) {
			foreach ( (array) ( $hooks[ Account_Deletion::ERASE_HOOK ] ?? array() ) as $event ) {
				$n += ( (array) $event['args'] === $args ) ? 1 : 0;
			}
		}
		return $n;
	}

	/** Run the job a step at a time, as the scheduler would, checking there is never more than one pending copy. */
	private function drain( int $uid, int $max = 500 ): int {
		$steps = 0;
		while ( false !== get_option( 'wb_listora_erase_' . $uid ) && $steps < $max ) {
			$this->assertLessThanOrEqual( 1, $this->pending_jobs( $uid ), 'More than one pending job for the member.' );
			Account_Deletion::run_erase_job( $uid, get_current_blog_id() );
			++$steps;
		}
		return $steps;
	}

	/** Run the job until the pause has hidden everything; returns the runs. */
	private function drain_hiding( int $uid ): int {
		$runs = 0;
		while ( empty( ( (array) get_option( 'wb_listora_erase_' . $uid ) )['hidden'] ) && $runs < 100 ) {
			$this->assertLessThanOrEqual( 1, $this->pending_jobs( $uid ) );
			Account_Deletion::run_erase_job( $uid, get_current_blog_id() );
			++$runs;
		}
		return $runs;
	}

	private function end_wait( int $uid ): void {
		update_user_option( $uid, Account_Deletion::PAUSE_OPTION, time() - 1 );
	}

	public function test_confirming_pauses_and_deletes_nothing_before_the_wait(): void {
		$this->seed( $this->member );
		$waiting = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'pending',
				'post_author' => $this->member,
			)
		);
		$expired = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'listora_expired',
				'post_author' => $this->member,
			)
		);
		$this->confirm( $this->member );

		$this->assertSame( 'scheduled', Account_Deletion::deletion_status( $this->member )['status'] );
		$this->assertTrue( Member_Suspension::is_write_blocked( $this->member ), 'A paused member must not post.' );
		$this->assertSame( 'listora_account_paused', Member_Suspension::block_details( $this->member )['code'] );
		$this->assertSame( 1, $this->pending_jobs( $this->member ) );
		// The email link's request only pauses and queues: the listings are hidden by the job, a page at a time.
		$this->assertSame( 12, count( get_posts( array( 'post_type' => 'listora_listing', 'author' => $this->member, 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1 ) ) ) );
		add_filter( 'wb_listora_account_delete_batch', static fn() => 5 );
		$runs = $this->drain_hiding( $this->member );
		$this->assertGreaterThan( 2, $runs, 'Hidden in pages.' );
		$this->assertSame( 'listora_deactivated', get_post_status( $waiting ), 'A listing waiting for approval leaves the moderation queue.' );
		$this->assertSame( 'listora_deactivated', get_post_status( $expired ), 'An expired listing (still reachable by URL) goes offline too.' );

		// Hidden: the member's review leaves other people's view and the listing's rating; their listings leave the directory.
		wp_set_current_user( $this->owner );
		$this->assertContains( $this->member, wb_listora_hidden_review_authors() );
		$this->assertSame( 0, (int) \WBListora\Core\Listing_Data::rating_aggregate( $this->other_listing )['review_count'] );
		$this->assertSame( 0, count( get_posts( array( 'post_type' => 'listora_listing', 'author' => $this->member, 'post_status' => 'publish', 'fields' => 'ids' ) ) ) );

		// The job runs early (a stale cron tick): it moves itself to the end of the wait and deletes nothing.
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		$this->assertSame( 1801, $this->rows( 'reviews', $this->member ) );
		$this->assertNotFalse( get_userdata( $this->member ) );
		$this->assertSame( 1, $this->pending_jobs( $this->member ) );
	}

	public function test_cancel_restores_everything(): void {
		$this->seed( $this->member );
		$waiting = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'pending',
				'post_author' => $this->member,
			)
		);
		$this->confirm( $this->member );
		$this->drain_hiding( $this->member );
		$this->assertSame( array( $this->member ), Account_Deletion::paused_members( 0, 20 )['ids'], "The owner's Account deletions list shows the member." );
		$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );

		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
		$this->assertFalse( Member_Suspension::is_write_blocked( $this->member ) );
		$this->drain( $this->member ); // The restore runs in the member's one job, a page at a time.
		$this->assertSame( 0, $this->pending_jobs( $this->member ) );
		$this->assertSame( 12, count( get_posts( array( 'post_type' => 'listora_listing', 'author' => $this->member, 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1 ) ) ) );
		$this->assertSame( 1, (int) \WBListora\Core\Listing_Data::rating_aggregate( $this->other_listing )['review_count'] );
		$this->assertSame( 'pending', get_post_status( $waiting ), 'Back in the moderation queue.' );
		$this->assertSame( array(), Account_Deletion::paused_members( 0, 20 )['ids'] );
		$this->assertWPError( Account_Deletion::cancel_account_deletion( $this->member ), 'Nothing left to cancel.' );
	}

	public function test_after_the_wait_everything_goes_in_steps_and_a_killed_step_resumes(): void {
		$this->seed( $this->member );
		$request = $this->confirm( $this->member );
		$this->end_wait( $this->member );

		// One step runs, then a second dies mid-way (no finish): the retry it queued first picks it up.
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		$this->assertGreaterThan( 0, $this->rows( 'reviews', $this->member ), 'One step must not delete everything.' );
		$kill = static function () {
			throw new \RuntimeException( 'killed' );
		};
		add_filter( 'wb_listora_erase_user_pass', $kill );
		try {
			Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}
		remove_filter( 'wb_listora_erase_user_pass', $kill );
		$this->assertSame( 1, $this->pending_jobs( $this->member ), 'The killed step left its retry queued.' );

		$steps = $this->drain( $this->member );
		$this->assertGreaterThan( 10, $steps, 'Deleted in many small steps.' );

		foreach ( array( 'reviews', 'favorites', 'claims' ) as $t ) {
			$this->assertSame( 0, $this->rows( $t, $this->member ), "{$t} left behind." );
		}
		$this->assertSame( 0, $this->rows( 'leads', $this->member, 'sender_id' ) );
		$this->assertSame( 700, $this->rows( 'leads', $this->owner, 'owner_id' ), 'Messages stay in the owner inbox.' );
		global $wpdb;
		$lead = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->table( 'leads' )} WHERE owner_id = %d LIMIT 1", $this->owner ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( array( 'Deleted account', '', 0 ), array( \WBListora\Core\Leads::get( $lead )['name'], \WBListora\Core\Leads::get( $lead )['email'], \WBListora\Core\Leads::get( $lead )['sender_id'] ) );
		$this->assertSame( array(), get_option( '_listora_listing_reports_' . $this->other_listing, array() ) ?: array() );
		global $wpdb;
		$this->assertSame( array(), $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT(ID,':',post_status,':',post_type) FROM {$wpdb->posts} WHERE post_type = 'listora_listing' AND post_author = %d", $this->member ) ) );
		$this->assertSame( 0, (int) \WBListora\Core\Listing_Data::rating_aggregate( $this->other_listing )['review_count'], 'The deleted star rating left the average.' );
		$this->assertFalse( get_userdata( $this->member ), 'The account is deleted.' );
		$this->assertSame( 'request-completed', get_post_status( $request ) );
		$this->assertSame( 0, $this->pending_jobs( $this->member ) );

		// Money records stay for the books, detached (user_id 0, as WooCommerce does) and without the name or email.
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table.
		$this->assertSame( 30, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( 'payments' )} WHERE gateway_payment_id LIKE %s AND user_id = 0 AND billing_name = '' AND billing_email = ''", 'p' . $this->member . '-%' ) ), 'Payments stay, detached from the account and without name or email.' );
	}

	public function test_an_admin_deletion_clears_the_data_in_steps(): void {
		global $wpdb;
		$this->seed( $this->member );
		wp_delete_user( $this->member, $this->owner );

		$this->assertSame( 1, $this->pending_jobs( $this->member ), 'Queued, not run inside the delete request.' );
		$this->assertGreaterThan( 0, $this->rows( 'favorites', $this->member ) );
		$this->assertGreaterThan( 1, $this->drain( $this->member ) );
		foreach ( array( 'favorites', 'claims' ) as $t ) {
			$this->assertSame( 0, $this->rows( $t, $this->member ), "{$t} left behind." );
		}
		$this->assertSame( 0, $this->rows( 'reviews', $this->member ), 'Pending reviews deleted, the approved one anonymised.' );
		// The owner's policy: an approved review keeps its star rating without a name.
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( 'reviews' )} WHERE listing_id = %d AND user_id = 0", $this->other_listing ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_nothing_is_queued_for_a_user_with_no_data(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . \WBListora\Workflow\Email_Log::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed name.
		$empty = self::factory()->user->create();
		wp_delete_user( $empty );
		$this->assertSame( 0, $this->pending_jobs( $empty ) );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $empty ) );
	}

	public function test_an_admin_is_never_paused(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->confirm( $admin );
		$this->assertFalse( Account_Deletion::is_paused( $admin ) );
		$this->assertSame( 0, $this->pending_jobs( $admin ) );
	}

	public function test_a_request_for_an_old_email_is_never_adopted(): void {
		$old = Account_Deletion::request_account_deletion( get_userdata( $this->member ) )['request_id'];
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'new-' . $this->member . '@example.test',
			)
		);
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'], 'Its link went to the old address.' );

		// The old address's link still opens: it confirms nothing, and the request goes.
		_wp_privacy_account_request_confirmed( $old );
		do_action( 'user_request_action_confirmed', $old );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $this->member ) );
		$this->assertNull( get_post( $old ) );

		// Asking again files a new request at the current address.
		$state = Account_Deletion::request_account_deletion( get_userdata( $this->member ) );
		$this->assertSame( 'pending', $state['status'] );
		$this->assertSame( 'new-' . $this->member . '@example.test', wp_get_user_request( $state['request_id'] )->email );
	}

	public function test_a_confirmed_request_at_an_old_email_is_replaced_on_the_next_ask(): void {
		$old = Account_Deletion::request_account_deletion( get_userdata( $this->member ) )['request_id'];
		_wp_privacy_account_request_confirmed( $old ); // Confirmed, but the wait never started (e.g. an admin was confirming).
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'renamed-' . $this->member . '@example.test',
			)
		);
		$state = Account_Deletion::request_account_deletion( get_userdata( $this->member ) );
		$this->assertSame( 'pending', $state['status'] );
		$this->assertNotSame( $old, $state['request_id'] );
		$this->assertNull( get_post( $old ) );
	}

	public function test_the_members_own_request_is_found_among_many_lookalike_ids(): void {
		$own = Account_Deletion::request_account_deletion( get_userdata( $this->member ) )['request_id'];
		_wp_privacy_account_request_confirmed( $own );
		// Newer requests for user ids that start with the member's id (12 -> 120..1211).
		for ( $i = 0; $i < 12; $i++ ) {
			wp_create_user_request(
				"other{$i}@example.test",
				'remove_personal_data',
				array(
					'wb_listora_delete_account' => true,
					'wb_listora_user_id'        => (int) ( $this->member . $i ),
				),
				'pending'
			);
		}
		// Found by the member's id alone (the email no longer matches): asking again replaces it, leaving no stray.
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'moved-' . $this->member . '@example.test',
			)
		);
		Account_Deletion::request_account_deletion( get_userdata( $this->member ) );
		$this->assertNull( get_post( $own ) );
	}

	public function test_paused_member_rest_writes_are_refused_but_cancel_is_reachable(): void {
		$this->confirm( $this->member );
		wp_set_current_user( $this->member );
		$server = rest_get_server();

		$write = new \WP_REST_Request( 'POST', '/listora/v1/favorites' );
		$write->set_param( 'listing_id', $this->other_listing );
		$write = $server->dispatch( $write );
		$this->assertSame( 403, $write->get_status() );
		$this->assertSame( 'listora_account_paused', $write->get_data()['code'] );

		$upper = new \WP_REST_Request( 'POST', '/LISTORA/v1/favorites' );
		$upper->set_param( 'listing_id', $this->other_listing );
		$upper = $server->dispatch( $upper );
		$this->assertSame( 403, $upper->get_status(), 'An upper-case route must not slip past the gate.' );

		$status = $server->dispatch( new \WP_REST_Request( 'GET', '/listora/v1/account/delete' ) );
		$this->assertSame( 'scheduled', $status->get_data()['status'] );

		$cancel = $server->dispatch( new \WP_REST_Request( 'POST', '/listora/v1/account/delete/cancel' ) );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertSame( 'none', $cancel->get_data()['status'] );
	}

	/** POST /account/delete as the member. */
	private function post_delete( array $body ): \WP_REST_Response {
		wp_set_current_user( 0 );
		wp_set_current_user( $this->member );
		$req = new \WP_REST_Request( 'POST', '/listora/v1/account/delete' );
		foreach ( $body as $key => $value ) {
			$req->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $req );
	}

	public function test_switching_listora_off_and_on_does_not_lose_a_waiting_deletion(): void {
		$this->confirm( $this->member );
		$this->drain_hiding( $this->member );
		$this->assertSame( 1, $this->pending_jobs( $this->member ) );
		\WBListora\Workflow\Cron_Scheduler::unschedule_all_jobs( array() ); // What deactivation does.
		$this->assertSame( 0, $this->pending_jobs( $this->member ) );

		Account_Deletion::requeue_lost_jobs();
		Account_Deletion::requeue_lost_jobs();
		$this->assertSame( 1, $this->pending_jobs( $this->member ) );
		$this->assertNotFalse( has_action( 'wb_listora_daily_cleanup', array( Account_Deletion::class, 'requeue_lost_jobs' ) ) );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		$this->assertNotFalse( get_userdata( $this->member ), 'The date is kept.' );

		$this->end_wait( $this->member );
		$this->drain( $this->member );
		$this->assertFalse( get_userdata( $this->member ) );

		// A job that gave up stays stopped.
		update_option( 'wb_listora_erase_987654', array( 'request' => 0, 'delete' => false, 'page' => 1, 'tries' => 3 ), false );
		Account_Deletion::requeue_lost_jobs();
		$this->assertSame( 0, $this->pending_jobs( 987654 ) );
	}

	public function test_a_claimed_listing_goes_back_instead_of_being_deleted(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$ids   = array();
		foreach ( array( 'own', 'claimed', 'old_claim' ) as $key ) {
			$ids[ $key ] = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $this->member ) );
		}
		update_post_meta( $ids['claimed'], '_listora_is_claimed', 1 );
		update_post_meta( $ids['claimed'], '_listora_pre_claim_author', $admin );
		update_post_meta( $ids['old_claim'], '_listora_is_claimed', 1 ); // Approved before the previous owner was recorded.

		$this->confirm( $this->member );
		$this->drain_hiding( $this->member );
		$this->end_wait( $this->member );
		$this->drain( $this->member );

		$this->assertFalse( get_userdata( $this->member ) );
		$this->assertNull( get_post( $ids['own'] ), 'Their own listing goes with them.' );
		foreach ( array( 'claimed', 'old_claim' ) as $key ) {
			clean_post_cache( $ids[ $key ] );
			$this->assertSame( 'publish', get_post_status( $ids[ $key ] ), $key );
			$this->assertEmpty( get_post_meta( $ids[ $key ], '_listora_is_claimed', true ), 'It can be claimed again.' );
			$this->assertTrue( user_can( (int) get_post_field( 'post_author', $ids[ $key ] ), 'manage_options' ), $key );
		}
		$this->assertSame( $admin, (int) get_post_field( 'post_author', $ids['claimed'] ) );
	}

	public function test_the_right_password_starts_the_wait_at_once(): void {
		wp_set_password( 'right-pass', $this->member );
		$mails = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short, $atts ) use ( &$mails ) {
				$mails[] = $atts;
				return true;
			},
			5,
			2
		);
		$member = get_userdata( $this->member );

		$res = $this->post_delete( array( 'password' => 'right-pass', 'confirm' => 'anything' ) );

		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'scheduled', $res->get_data()['status'] );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( 'request-confirmed', get_post_status( (int) $res->get_data()['request_id'] ) );
		$to_member = array_values( array_filter( $mails, static fn( $m ) => in_array( $member->user_email, (array) $m['to'], true ) ) );
		$this->assertCount( 1, $to_member, 'One email: the wait notice.' );
		$this->assertStringContainsString( wb_listora_get_dashboard_url(), (string) $to_member[0]['message'], 'It holds the Cancel link.' );
	}

	public function test_a_wrong_password_changes_nothing(): void {
		wp_set_password( 'right-pass', $this->member );
		$res = $this->post_delete( array( 'password' => 'wrong' ) );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'listora_bad_password', $res->get_data()['code'] );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
	}

	public function test_the_email_link_files_a_pending_request_and_opening_it_starts_the_wait(): void {
		$res = $this->post_delete( array( 'method' => 'email' ) );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'pending', $res->get_data()['status'] );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );

		$request_id = (int) $res->get_data()['request_id'];
		_wp_privacy_account_request_confirmed( $request_id );
		do_action( 'user_request_action_confirmed', $request_id );
		$this->assertSame( 'scheduled', Account_Deletion::deletion_status( $this->member )['status'] );
	}

	public function test_an_account_without_a_password_uses_the_email_link(): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_pass' => '' ), array( 'ID' => $this->member ) );
		clean_user_cache( $this->member );

		$res = $this->post_delete( array( 'password' => '' ) );
		$this->assertSame( 403, $res->get_status() );
		$this->assertSame( 'listora_delete_no_password', $res->get_data()['code'] );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( 'pending', $this->post_delete( array( 'method' => 'email' ) )->get_data()['status'] );
	}

	public function test_the_old_apps_delete_call_sends_the_link(): void {
		wp_set_current_user( $this->member );
		$req = new \WP_REST_Request( 'DELETE', '/listora/v1/me' );
		$req->set_param( 'confirm', 'DELETE' );
		$res = rest_get_server()->dispatch( $req );
		$this->assertSame( 'pending', $res->get_data()['status'] );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
	}

	public function test_password_guesses_are_limited_before_the_check(): void {
		wp_set_password( 'right-pass', $this->member );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 403, $this->post_delete( array( 'password' => 'wrong' ) )->get_status() );
		}
		$this->assertSame( 429, $this->post_delete( array( 'password' => 'right-pass' ) )->get_status(), 'The sixth try is refused, even with the right password.' );
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
		// The email link has its own allowance.
		$this->assertSame( 200, $this->post_delete( array( 'method' => 'email' ) )->get_status() );
	}

	public function test_email_links_are_limited_separately(): void {
		wp_set_password( 'right-pass', $this->member );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 200, $this->post_delete( array( 'method' => 'email' ) )->get_status() );
		}
		$this->assertSame( 429, $this->post_delete( array( 'method' => 'email' ) )->get_status() );
		$this->assertSame( 'scheduled', $this->post_delete( array( 'password' => 'right-pass' ) )->get_data()['status'] );
	}

	public function test_the_email_path_never_adopts_a_request_confirmed_for_another_purpose(): void {
		$member     = get_userdata( $this->member );
		$request_id = wp_create_user_request( $member->user_email, 'remove_personal_data', array( 'note' => 'owner' ), 'confirmed' );
		$res        = $this->post_delete( array( 'method' => 'email' ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'listora_delete_request_open', $res->get_data()['code'] );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( 'request-confirmed', get_post_status( $request_id ), "The owner's request is left as it was." );
		$this->assertSame( array( 'note' => 'owner' ), (array) wp_get_user_request( $request_id )->request_data );
	}

	public function test_cancel_gives_back_an_adopted_owner_request(): void {
		wp_set_password( 'right-pass', $this->member );
		$member = get_userdata( $this->member );
		foreach ( array( 'pending', 'confirmed' ) as $status ) {
			$owner = wp_create_user_request( $member->user_email, 'remove_personal_data', array( 'note' => 'owner' ), $status );
			$this->assertIsInt( $owner );
			$res = $this->post_delete( array( 'password' => 'right-pass' ) );
			$this->assertSame( 'scheduled', $res->get_data()['status'], $status );
			$this->assertSame( $owner, (int) $res->get_data()['request_id'], 'The open request is reused.' );

			$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );
			$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
			$request = wp_get_user_request( $owner );
			$this->assertInstanceOf( \WP_User_Request::class, $request, "The owner's {$status} request is kept." );
			$this->assertSame( "request-{$status}", $request->status );
			$this->assertSame( array( 'note' => 'owner' ), (array) $request->request_data, "Without the member's deletion on it." );
			wp_delete_post( $owner, true );
		}
	}

	public function test_cancel_deletes_the_members_own_request(): void {
		wp_set_password( 'right-pass', $this->member );
		$request_id = (int) $this->post_delete( array( 'password' => 'right-pass' ) )->get_data()['request_id'];
		Account_Deletion::cancel_account_deletion( $this->member );
		$this->assertNull( get_post( $request_id ) );
	}

	public function test_cancel_sends_one_email(): void {
		wp_set_password( 'right-pass', $this->member );
		$this->post_delete( array( 'password' => 'right-pass' ) );
		$mails = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short, $atts ) use ( &$mails ) {
				$mails[] = $atts;
				return true;
			},
			5,
			2
		);
		Account_Deletion::cancel_account_deletion( $this->member );
		$this->assertCount( 1, $mails );
		$this->assertStringContainsString( "If this wasn't you, change your password: " . wp_lostpassword_url(), (string) $mails[0]['message'] );
	}

	public function test_password_while_link_pending_starts_the_wait(): void {
		wp_set_password( 'right-pass', $this->member );
		$pending = (int) $this->post_delete( array( 'method' => 'email' ) )->get_data()['request_id'];
		$res     = $this->post_delete( array( 'password' => 'right-pass' ) );
		$this->assertSame( 'scheduled', $res->get_data()['status'] );
		$this->assertSame( $pending, (int) $res->get_data()['request_id'] );
	}

	public function test_app_password_revoke_works_while_paused(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wp_is_application_passwords_available_for_user', '__return_true' );
		wp_set_password( 'right-pass', $this->member );
		$this->post_delete( array( 'password' => 'right-pass' ) );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ) );
		[ , $item ] = \WP_Application_Passwords::create_new_application_password( $this->member, array( 'name' => 'App' ) );

		$res = rest_get_server()->dispatch( new \WP_REST_Request( 'DELETE', '/wp/v2/users/me/application-passwords/' . $item['uuid'] ) );

		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertNull( \WP_Application_Passwords::get_user_application_password( $this->member, $item['uuid'] ) );
	}

	public function test_tools_erase_during_the_wait_keeps_data_and_the_job_still_deletes(): void {
		global $wpdb;
		wp_set_password( 'right-pass', $this->member );
		$request_id = (int) $this->post_delete( array( 'password' => 'right-pass' ) )->get_data()['request_id'];
		$wpdb->insert( $this->table( 'favorites' ), array( 'listing_id' => 777001, 'user_id' => $this->member ) );
		$email = get_userdata( $this->member )->user_email;

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertArrayHasKey( 'wb-listora', $erasers );
		$reply = call_user_func( $erasers['wb-listora']['callback'], $email, 1 );
		$this->assertTrue( $reply['done'] );
		$this->assertFalse( $reply['items_removed'] );
		$this->assertStringContainsString( 'is deleted on', implode( ' ', $reply['messages'] ) );
		$count = fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( 'favorites' )} WHERE user_id = %d", $this->member ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( 1, $count() );
		_wp_privacy_completed_request( $request_id );

		// The date comes: the job runs to the end.
		update_user_option( $this->member, Account_Deletion::PAUSE_OPTION, time() - 1 );
		for ( $i = 0; $i < 30 && get_userdata( $this->member ); $i++ ) {
			do_action( Account_Deletion::ERASE_HOOK, $this->member, get_current_blog_id() );
		}
		$this->assertFalse( get_userdata( $this->member ), 'The account is deleted, not unpaused.' );
		$this->assertSame( 0, $count() );
	}

	public function test_an_email_change_drops_the_pending_link_and_the_old_link_starts_nothing(): void {
		$request_id = (int) $this->post_delete( array( 'method' => 'email' ) )->get_data()['request_id'];
		$this->assertSame( 'request-pending', get_post_status( $request_id ) );

		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'moved-' . $this->member . '@example.test',
			)
		);

		$this->assertNull( get_post( $request_id ), 'The link went to the old address: the request goes.' );
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
	}

	public function test_the_notice_says_messages_stay_from_a_deleted_account(): void {
		foreach ( array( 0, time() + DAY_IN_SECONDS ) as $after ) {
			$this->assertStringContainsString( 'stay with them, from a deleted account, without the photos and files you sent in them.', Account_Deletion::wait_notice( $after ) );
		}
	}

	public function test_a_staff_members_site_content_goes_to_the_first_admin(): void {
		$admin = (int) get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		)[0];
		( new \WP_User( $this->member ) )->set_role( 'editor' );
		$post = self::factory()->post->create( array( 'post_author' => $this->member ) );
		$page = self::factory()->post->create(
			array(
				'post_author' => $this->member,
				'post_type'   => 'page',
			)
		);
		$this->seed( $this->member );
		$listings = get_posts(
			array(
				'post_type'      => 'listora_listing',
				'author'         => $this->member,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
			)
		);
		$this->assertNotEmpty( $listings );
		$this->confirm( $this->member );
		$this->end_wait( $this->member );
		$this->drain( $this->member );

		$this->assertFalse( get_userdata( $this->member ), 'The account is deleted.' );
		foreach ( $listings as $id ) {
			$this->assertNull( get_post( $id ), 'Listora listings are deleted, not handed over.' );
		}
		$this->assertSame( $admin, (int) get_post_field( 'post_author', $post ), 'The post is handed over, not deleted.' );
		$this->assertSame( $admin, (int) get_post_field( 'post_author', $page ) );
	}

	/**
	 * Each page queues the next from inside its own run, through the real Action Scheduler store (where a `unique`
	 * insert is refused while the running copy exists): a member with many pages must still be deleted.
	 */
	public function test_a_many_page_job_runs_to_the_end_through_action_scheduler(): void {
		// A test install is mid-migration, so AS answers with its hybrid store, whose save drops `unique`. A live site
		// runs on the database store itself: use it, or this test cannot see the bug.
		$slot = new \ReflectionProperty( \ActionScheduler_Store::class, 'store' );
		$was  = $slot->getValue();
		$slot->setValue( null, new \ActionScheduler_DBStore() );
		try {
			$this->run_many_page_job();
		} finally {
			$slot->setValue( null, $was );
		}
	}

	private function run_many_page_job(): void {
		$this->seed( $this->member );
		wp_delete_user( $this->member, $this->owner );
		$query = array(
			'hook'   => Account_Deletion::ERASE_HOOK,
			'args'   => array( $this->member, get_current_blog_id() ),
			'status' => \ActionScheduler_Store::STATUS_PENDING,
		);
		$runs  = 0;
		while ( ( $ids = as_get_scheduled_actions( $query, 'ids' ) ) && $runs < 200 ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Squiz.PHP.DisallowMultipleAssignments.FoundInControlStructure
			$this->assertCount( 1, $ids, 'One pending copy at a time.' );
			\ActionScheduler::runner()->process_action( (int) $ids[0], 'WP CLI' );
			$this->assertSame( \ActionScheduler_Store::STATUS_COMPLETE, \ActionScheduler::store()->get_status( (int) $ids[0] ) );
			++$runs;
		}
		$this->assertGreaterThan( 1, $runs, 'More than one page.' );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $this->member ), 'The job finished.' );
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( 'favorites' )} WHERE user_id = %d", $this->member ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_a_step_that_keeps_failing_fails_its_scheduled_action(): void {
		$this->seed( $this->member );
		wp_delete_user( $this->member, $this->owner );
		$ids = as_get_scheduled_actions(
			array(
				'hook'   => Account_Deletion::ERASE_HOOK,
				'args'   => array( $this->member, get_current_blog_id() ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			'ids'
		);
		$this->assertCount( 1, $ids );
		$key            = 'wb_listora_erase_' . $this->member;
		$state          = (array) get_option( $key );
		$state['tries'] = 3;
		update_option( $key, $state, false );

		\ActionScheduler::runner()->process_action( (int) $ids[0], 'WP CLI' );

		$this->assertSame( \ActionScheduler_Store::STATUS_FAILED, \ActionScheduler::store()->get_status( (int) $ids[0] ) );
		$logs = array_map( static fn( $log ) => $log->get_message(), \ActionScheduler_Logger::instance()->get_logs( (int) $ids[0] ) );
		$this->assertNotEmpty( preg_grep( '/failed 3 times/', $logs ), 'Shown in Tools > Scheduled Actions without WP_DEBUG: ' . wp_json_encode( $logs ) );
		$this->assertNotFalse( get_option( $key ), 'The state stays for the owner to finish.' );
	}

	public function test_a_job_that_never_runs_dry_stops(): void {
		$this->seed( $this->member );
		wp_delete_user( $this->member, $this->owner );
		$key           = 'wb_listora_erase_' . $this->member;
		$state         = (array) get_option( $key );
		$state['page'] = 100001;
		update_option( $key, $state, false );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'still finding rows' );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
	}

	public function test_a_refused_review_delete_is_not_counted_as_work(): void {
		global $wpdb;
		$this->seed( $this->member );
		$refuse = static fn( $q ) => preg_match( '/^DELETE FROM `?\w*listora_reviews`?\s/i', ltrim( $q ) ) ? 'SELECT * FROM no_such_table_x' : $q;
		add_filter( 'query', $refuse );
		$suppress = $wpdb->suppress_errors( true );
		$work     = \WBListora\Privacy\Privacy_Eraser::erase_user_page( $this->member, 10, true, false );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $refuse );
		$this->assertSame( 1801, $this->rows( 'reviews', $this->member ) );
		$this->assertSame( 20, $work, 'Only the 10 saved listings and 10 claims count; the refused reviews are not work done.' );
	}

	public function test_an_account_wordpress_did_not_delete_stays_paused_with_its_job(): void {
		$this->confirm( $this->member );
		$this->end_wait( $this->member );
		$boom = static function () {
			throw new \RuntimeException( 'another plugin failed' );
		};
		add_action( 'delete_user', $boom, 5 );
		try {
			$this->drain( $this->member, 50 );
			$this->fail( 'The other plugin should have thrown.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'another plugin failed', $e->getMessage() );
		}
		remove_action( 'delete_user', $boom, 5 );

		$this->assertNotFalse( get_userdata( $this->member ) );
		$this->assertTrue( Account_Deletion::is_paused( $this->member ), 'Still paused, not live with its content gone.' );
		$this->assertNotFalse( get_option( 'wb_listora_erase_' . $this->member ), 'The job is kept.' );
		$this->assertSame( 1, $this->pending_jobs( $this->member ), 'Its retry is queued.' );

		$this->drain( $this->member );
		$this->assertFalse( get_userdata( $this->member ), 'The retry finishes it.' );
	}

	public function test_uploads_no_listing_holds_are_deleted_not_handed_to_the_admin(): void {
		$loose = array();
		foreach ( array( \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, \WBListora\Plugin::MEMBER_MEDIA_META ) as $marker ) {
			$id = self::factory()->attachment->create(
				array(
					'post_author'    => $this->member,
					'post_parent'    => 0,
					'post_mime_type' => 'image/jpeg',
				)
			);
			update_post_meta( $id, $marker, 1 );
			$loose[] = $id;
		}
		$other = self::factory()->attachment->create(
			array(
				'post_author' => $this->member,
				'post_parent' => 0,
			)
		);
		$this->confirm( $this->member );
		$this->end_wait( $this->member );
		$this->drain( $this->member );

		$this->assertFalse( get_userdata( $this->member ) );
		foreach ( $loose as $id ) {
			$this->assertNull( get_post( $id ), 'An upload no listing holds is deleted.' );
		}
		$this->assertNotNull( get_post( $other ), 'A file not uploaded through Listora goes to the admin with the rest of the site content.' );
	}

	public function test_an_admin_delete_with_reassign_deletes_the_members_loose_uploads(): void {
		$upload = function ( int $author, bool $marked ): int {
			$id = self::factory()->attachment->create(
				array(
					'post_author'    => $author,
					'post_parent'    => 0,
					'post_mime_type' => 'image/jpeg',
				)
			);
			if ( $marked ) {
				update_post_meta( $id, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, '1' );
			}
			return $id;
		};
		$loose  = $upload( $this->member, true );
		$used   = $upload( $this->member, true );
		$plain  = $upload( $this->member, false );
		$theirs = $upload( $this->owner, true );
		// Something that stays still shows $used.
		update_post_meta( $this->other_listing, '_thumbnail_id', $used );

		wp_delete_user( $this->member, $this->owner );
		$this->drain( $this->member );

		$this->assertNull( get_post( $loose ), 'A Listora upload no listing holds is deleted, not handed to the new owner.' );
		$this->assertSame( $this->owner, (int) get_post( $used )->post_author, 'An upload kept content still uses stays.' );
		$this->assertSame( $this->owner, (int) get_post( $plain )->post_author, 'A file not uploaded through Listora is reassigned like the rest.' );
		$this->assertNotNull( get_post( $theirs ), 'Another member\'s upload is never touched.' );
		$this->assertFalse( get_option( 'wb_listora_erase_' . $this->member ), 'The job finished.' );
	}

	public function test_an_admin_delete_with_reassign_keeps_photos_listora_tables_still_use(): void {
		global $wpdb;
		$listing = self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $this->member,
			)
		);
		$photo   = function (): int {
			$id = self::factory()->attachment->create(
				array(
					'post_author'    => $this->member,
					'post_parent'    => 0,
					'post_mime_type' => 'image/jpeg',
				)
			);
			update_post_meta( $id, \WBListora\Core\Listing_Data_Eraser::UPLOAD_META, '1' );
			return $id;
		};
		$service = $photo();
		$gallery = $photo();
		$review  = $photo();
		$wpdb->insert( $this->table( 'services' ), array( 'listing_id' => $listing, 'title' => 'Cut', 'description' => '', 'image_id' => $service, 'gallery' => wp_json_encode( array( 1, $gallery ) ) ) );
		$wpdb->insert( $this->table( 'reviews' ), array( 'listing_id' => $listing, 'user_id' => $this->owner, 'overall_rating' => 5, 'title' => 't', 'content' => 'c', 'status' => 'approved', 'photos' => wp_json_encode( array( $review ) ) ) );

		wp_delete_user( $this->member, $this->owner );
		$this->drain( $this->member );

		$this->assertSame( $this->owner, (int) get_post_field( 'post_author', $listing ), 'The listing was handed over.' );
		foreach ( array( $service, $gallery, $review ) as $id ) {
			$this->assertNotNull( get_post( $id ), 'A photo the handed-over listing still shows stays.' );
		}
	}

	public function test_messages_sent_while_signed_out_lose_the_members_details(): void {
		global $wpdb;
		$wpdb->insert(
			$this->table( 'leads' ),
			array(
				'listing_id' => $this->other_listing,
				'owner_id'   => $this->owner,
				'sender_id'  => 0,
				'name'       => 'Pat',
				'email'      => get_userdata( $this->member )->user_email,
				'phone'      => '555',
				'message'    => 'hi',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$lead = (int) $wpdb->insert_id;

		wp_delete_user( $this->member, $this->owner );
		$this->assertSame( 1, $this->pending_jobs( $this->member ), 'A guest message alone is data to clear.' );
		$this->drain( $this->member );

		$row = \WBListora\Core\Leads::get( $lead );
		$this->assertSame( array( '', '' ), array( $row['email'], $row['phone'] ) );
	}
}
