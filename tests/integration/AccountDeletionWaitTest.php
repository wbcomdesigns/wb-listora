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

	private function end_wait( int $uid ): void {
		update_user_option( $uid, Account_Deletion::PAUSE_OPTION, time() - 1 );
	}

	public function test_confirming_pauses_and_deletes_nothing_before_the_wait(): void {
		$this->seed( $this->member );
		$this->confirm( $this->member );

		$this->assertSame( 'scheduled', Account_Deletion::deletion_status( $this->member )['status'] );
		$this->assertTrue( Member_Suspension::is_write_blocked( $this->member ), 'A paused member must not post.' );
		$this->assertSame( 'listora_account_paused', Member_Suspension::block_details( $this->member )['code'] );
		$this->assertSame( 1, $this->pending_jobs( $this->member ) );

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
		$this->confirm( $this->member );
		$this->assertTrue( Account_Deletion::cancel_account_deletion( $this->member ) );

		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
		$this->assertFalse( Member_Suspension::is_write_blocked( $this->member ) );
		$this->assertSame( 0, $this->pending_jobs( $this->member ) );
		$this->assertSame( 12, count( get_posts( array( 'post_type' => 'listora_listing', 'author' => $this->member, 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1 ) ) ) );
		$this->assertSame( 1, (int) \WBListora\Core\Listing_Data::rating_aggregate( $this->other_listing )['review_count'] );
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
		$state = Account_Deletion::request_account_deletion( get_userdata( $this->member ) );
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'new-' . $this->member . '@example.test',
			)
		);
		$this->assertNull( get_post( $state['request_id'] ), 'The pending request for the old address is dropped.' );
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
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

	public function test_the_request_needs_the_password(): void {
		wp_set_current_user( $this->member );
		$req = new \WP_REST_Request( 'POST', '/listora/v1/account/delete' );
		$req->set_param( 'confirm', 'DELETE' );
		$req->set_param( 'password', 'wrong' );
		$this->assertSame( 403, rest_get_server()->dispatch( $req )->get_status() );
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );

		wp_set_password( 'right-pass', $this->member );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->member );
		$req->set_param( 'password', 'right-pass' );
		$res = rest_get_server()->dispatch( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'pending', $res->get_data()['status'] );
	}

	public function test_password_guesses_are_limited_before_the_check(): void {
		wp_set_password( 'right-pass', $this->member );
		wp_set_current_user( 0 );
		wp_set_current_user( $this->member );
		$req = new \WP_REST_Request( 'POST', '/listora/v1/account/delete' );
		$req->set_param( 'confirm', 'DELETE' );
		$req->set_param( 'password', 'wrong' );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 403, rest_get_server()->dispatch( $req )->get_status() );
		}
		$req->set_param( 'password', 'right-pass' );
		$this->assertSame( 429, rest_get_server()->dispatch( $req )->get_status(), 'The sixth try is refused, even with the right password.' );
		$this->assertSame( 'none', Account_Deletion::deletion_status( $this->member )['status'] );
	}

	public function test_a_request_confirmed_for_another_purpose_is_not_consent(): void {
		$member     = get_userdata( $this->member );
		$request_id = wp_create_user_request( $member->user_email, 'remove_personal_data', array(), 'confirmed' );
		$this->assertIsInt( $request_id );

		$state = Account_Deletion::request_account_deletion( $member );
		$this->assertSame( 'pending', $state['status'], 'A fresh link is sent; the account is not paused.' );
		$this->assertFalse( Account_Deletion::is_paused( $this->member ) );
		$this->assertSame( 'request-pending', get_post_status( $request_id ) );

		// Confirming that fresh link is consent.
		_wp_privacy_account_request_confirmed( $request_id );
		do_action( 'user_request_action_confirmed', $request_id );
		$this->assertSame( 'scheduled', Account_Deletion::deletion_status( $this->member )['status'] );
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

	public function test_a_step_that_keeps_failing_is_logged_on_its_scheduled_action(): void {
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
		$key           = 'wb_listora_erase_' . $this->member;
		$state         = (array) get_option( $key );
		$state['tries'] = 3;
		update_option( $key, $state, false );

		do_action( 'action_scheduler_before_execute', (int) $ids[0], 'WP CLI' );
		Account_Deletion::run_erase_job( $this->member, get_current_blog_id() );
		do_action( 'action_scheduler_after_execute', (int) $ids[0], null, 'WP CLI' );

		$logs = array_map( static fn( $log ) => $log->get_message(), \ActionScheduler_Logger::instance()->get_logs( (int) $ids[0] ) );
		$this->assertNotEmpty( preg_grep( '/failed 3 times/', $logs ), 'Shown in Tools > Scheduled Actions without WP_DEBUG: ' . wp_json_encode( $logs ) );
	}
}
