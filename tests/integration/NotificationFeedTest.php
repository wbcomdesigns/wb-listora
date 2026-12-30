<?php
/**
 * The member's notification list, email choices, and the app's "not changed" answers.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use WBListora\Workflow\Status_Manager;

/**
 * @group listora
 */
class NotificationFeedTest extends WP_UnitTestCase {

	private int $owner;
	private int $guest;
	private int $admin;

	public function set_up() {
		parent::set_up();
		$this->owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->guest = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	private function listing( array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_type'   => 'listora_listing',
				'post_author' => $this->owner,
				'post_status' => 'publish',
				'post_date'   => '2026-01-05 10:00:00',
			)
		);
	}

	private function review( int $listing, int $user, array $more = array() ): int {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		// Both times from PHP's clock, as every product write sets them: the column's DEFAULT CURRENT_TIMESTAMP
		// is the database server's clock, which can run behind PHP's and make a new review look already read.
		$wpdb->insert(
			$wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews',
			$more + array(
				'listing_id'     => $listing,
				'user_id'        => $user,
				'overall_rating' => 4,
				'title'          => 'Good',
				'content'        => 'Good place, friendly people.',
				'status'         => 'approved',
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function call( int $user, string $method, string $route, array $params = array(), string $etag = '' ) {
		wp_set_current_user( $user );
		$request = new WP_REST_Request( $method, '/listora/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( '' !== $etag ) {
			$request->set_header( 'If-None-Match', $etag );
		}
		return rest_get_server()->dispatch( $request );
	}

	private function feed( int $user, int $per_page = 20 ): array {
		return $this->call( $user, 'GET', '/dashboard/notifications', array( 'per_page' => $per_page ) )->get_data();
	}

	/** Mark all read as it was a minute ago, so what happens now is later. */
	private function read_a_minute_ago( int $user ): void {
		update_user_meta( $user, '_listora_notifications_read_at', gmdate( 'Y-m-d H:i:s', time() - 60 ) );
	}

	public function test_unread_count_does_not_depend_on_the_page_size() {
		for ( $i = 0; $i < 4; $i++ ) {
			$this->listing();
		}
		$small = $this->feed( $this->owner, 2 );
		$this->assertCount( 2, $small['notifications'] );
		$this->assertSame( 4, $small['unread_count'] );
		$this->assertSame( 4, $this->feed( $this->owner, 50 )['unread_count'] );
	}

	public function test_the_pages_hold_every_event_once() {
		// Same date, and one review with the number of a listing: only the type tells them apart.
		$date = '2026-01-05 10:00:00';
		for ( $i = 0; $i < 4; $i++ ) {
			$id = $this->listing( array( 'post_date_gmt' => $date ) );
			$this->review( $id, $this->guest, array( 'id' => $id, 'created_at' => $date ) );
		}
		$this->listing( array( 'post_author' => $this->guest ) );

		$ids = array();
		foreach ( array( 1 => true, 2 => true, 3 => false ) as $page => $more ) {
			$feed = $this->call( $this->owner, 'GET', '/dashboard/notifications', array( 'per_page' => 3, 'page' => $page ) )->get_data();
			$this->assertSame( array( 8, 8, 3, $more ), array( $feed['unread_count'], $feed['total'], $feed['pages'], $feed['has_more'] ), "Page $page" );
			$ids = array_merge( $ids, array_column( $feed['notifications'], 'id' ) );
		}
		$this->assertCount( 8, $ids );
		$this->assertCount( 8, array_unique( $ids ) );

		$past = $this->call( $this->owner, 'GET', '/dashboard/notifications', array( 'per_page' => 3, 'page' => 9 ) )->get_data();
		$this->assertSame( array( array(), 8, false ), array( $past['notifications'], $past['total'], $past['has_more'] ) );
		$this->assertSame( 400, $this->call( $this->owner, 'GET', '/dashboard/notifications', array( 'page' => 0 ) )->get_status() );

		$none = $this->feed( $this->admin );
		$this->assertSame( array( 0, 0, 0, false ), array( $none['unread_count'], $none['total'], $none['pages'], $none['has_more'] ) );
	}

	public function test_a_review_is_news_when_it_is_approved_not_when_it_was_written() {
		$this->listing( array( 'post_author' => $this->admin ) );
		$review = $this->review( $this->listing( array( 'post_date_gmt' => '2026-01-05 10:00:00' ) ), $this->guest, array( 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
		$this->read_a_minute_ago( $this->owner );
		$this->assertSame( 0, $this->feed( $this->owner )['unread_count'] );
		$this->assertSame( 200, $this->call( $this->admin, 'PUT', "/reviews/$review", array( 'status' => 'approved' ) )->get_status() );
		$this->assertSame( 1, $this->feed( $this->owner )['unread_count'] );
	}

	public function test_saving_a_review_without_changes_is_no_news() {
		global $wpdb;
		$this->listing( array( 'post_author' => $this->admin ) );
		$review = $this->review( $this->listing( array( 'post_date_gmt' => '2026-01-05 10:00:00' ) ), $this->guest, array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
		$this->read_a_minute_ago( $this->owner );
		$same = $wpdb->get_row( "SELECT overall_rating, title, content, status FROM {$wpdb->prefix}listora_reviews WHERE id = $review", ARRAY_A );
		$told = 0;
		add_action( 'wb_listora_review_status_changed', static function () use ( &$told ) { $told++; } );
		$this->assertSame( 200, $this->call( $this->guest, 'PUT', "/reviews/$review", array_diff_key( $same, array( 'status' => 1 ) ) )->get_status() );
		$this->assertSame( 200, $this->call( $this->admin, 'PUT', "/reviews/$review", $same )->get_status() );
		$this->assertSame( array( 0, 0 ), array( $this->feed( $this->owner )['unread_count'], $told ) );
		$this->assertSame( 200, $this->call( $this->admin, 'PUT', "/reviews/$review", array( 'overall_rating' => 2 ) )->get_status() );
		$this->assertSame( 1, $this->feed( $this->owner )['unread_count'] );
	}

	public function test_a_blocked_reviewer_is_not_in_the_feed_and_sends_no_email() {
		$listing = $this->listing( array( 'post_date_gmt' => '2026-01-05 10:00:00' ) );
		$review  = $this->review( $listing, $this->guest );
		$this->assertSame( 2, $this->feed( $this->owner )['total'] );
		$mails = 0;
		add_filter( 'pre_wp_mail', static function ( $sent ) use ( &$mails ) { $mails++; return $sent; } );
		$emails = new \WBListora\Workflow\Notifications();
		$emails->review_received( $review, $listing, $this->guest );
		$this->assertSame( 1, $mails );

		$this->assertSame( 201, $this->call( $this->owner, 'POST', '/me/blocks', array( 'user_id' => $this->guest ) )->get_status() );
		$this->assertSame( array( 'listing_approved' ), array_column( $this->feed( $this->owner )['notifications'], 'type' ) );
		$emails->review_received( $review, $listing, $this->guest );
		$this->assertSame( 1, $mails );
	}

	public function test_a_blank_reply_keeps_the_one_that_is_there() {
		global $wpdb;
		$review = $this->review( $this->listing(), $this->guest );
		$this->assertSame( 200, $this->call( $this->owner, 'POST', "/reviews/$review/reply", array( 'content' => 'Thank you.' ) )->get_status() );
		$this->assertSame( 400, $this->call( $this->owner, 'POST', "/reviews/$review/reply", array( 'content' => "  \n " ) )->get_status() );
		$this->assertSame( 'Thank you.', $wpdb->get_var( "SELECT owner_reply FROM {$wpdb->prefix}listora_reviews WHERE id = $review" ) );
	}

	public function test_erasing_covers_every_page_and_leaves_no_blank_pending_review() {
		global $wpdb;
		add_filter( 'wb_listora_privacy_erase_per_page', static fn() => 2 );
		$first = $this->listing();
		$this->review( $first, 0 );
		$this->review( $first, $this->guest );
		$this->review( $this->listing(), $this->guest, array( 'status' => 'pending' ) );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->review( $this->listing(), $this->guest );
		}
		$email = get_userdata( $this->guest )->user_email;
		$page  = 1;
		do {
			$done = \WBListora\Privacy\Privacy_Eraser::erase( $email, $page )['done'];
		} while ( ! $done && ++$page < 9 );
		$left = $wpdb->get_results( "SELECT user_id, status, COUNT(*) AS n FROM {$wpdb->prefix}listora_reviews GROUP BY user_id, status", ARRAY_A );
		$this->assertEquals( array( array( 'user_id' => 0, 'status' => 'approved', 'n' => 4 ) ), $left );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_a_later_page_costs_no_more_queries() {
		global $wpdb;
		for ( $i = 0; $i < 6; $i++ ) {
			$this->listing();
		}
		$this->feed( $this->owner );
		$cost = function ( int $page ) use ( $wpdb ): int {
			wp_cache_flush_group( 'posts' );
			$before = $wpdb->num_queries;
			$this->call( $this->owner, 'GET', '/dashboard/notifications', array( 'per_page' => 2, 'page' => $page ) );
			return $wpdb->num_queries - $before;
		};
		$this->assertSame( $cost( 1 ), $cost( 3 ) );
	}

	public function test_rows_have_an_id_and_reviews_a_review_id() {
		$review = $this->review( $this->listing(), $this->guest );
		$rows   = $this->feed( $this->owner )['notifications'];
		$this->assertSame( array( 'review_received-' . $review, $review ), array( $rows[0]['id'], $rows[0]['review_id'] ) );
		$this->assertCount( 2, array_unique( array_column( $rows, 'id' ) ) );
	}

	public function offsets(): array {
		return array(
			'Kolkata'  => array( 5.5 ),
			'New York' => array( -5 ),
		);
	}

	/** @dataProvider offsets */
	public function test_reading_and_editing_away_from_utc( $offset ) {
		update_option( 'gmt_offset', $offset );
		$listing = $this->listing();
		wp_update_post( array( 'ID' => $listing, 'post_content' => 'Edited' ) );

		$this->call( $this->owner, 'PUT', '/dashboard/notifications/read' );
		$this->assertSame( 0, $this->feed( $this->owner )['unread_count'], 'Read right after mark all read' );

		$this->read_a_minute_ago( $this->owner );
		wp_update_post( array( 'ID' => $listing, 'post_content' => 'Edited again' ) );
		$this->assertSame( 0, $this->feed( $this->owner )['unread_count'], 'An edit is not a new approval' );

		$this->review( $listing, $this->guest );
		$this->assertSame( 1, $this->feed( $this->owner )['unread_count'], 'A new review is unread' );
	}

	public function test_a_rejected_listing_is_news_when_it_is_approved() {
		$listing = $this->listing( array( 'post_status' => 'pending' ) );
		wp_set_current_user( $this->admin );
		Status_Manager::change_status( $listing, 'listora_rejected' );
		Status_Manager::change_status( $listing, 'pending' );
		$this->read_a_minute_ago( $this->owner );
		Status_Manager::change_status( $listing, 'publish' );

		$feed = $this->feed( $this->owner );
		$this->assertSame( array( 1, 'listing_approved' ), array( $feed['unread_count'], $feed['notifications'][0]['type'] ) );
	}

	public function test_each_way_to_approve_gives_one_unread_row() {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$ways = array(
			'admin list' => function ( int $id ) {
				$_GET  = array( 'post' => $id, '_wpnonce' => wp_create_nonce( 'listora_approve_listing_' . $id ) );
				$_REQUEST = $_GET;
				$stop  = static function () {
					throw new \RuntimeException( 'redirected' );
				};
				add_filter( 'wp_redirect', $stop );
				try {
					( new \WBListora\Admin\Listing_Columns() )->handle_approve_listing();
				} catch ( \RuntimeException $e ) {
					remove_filter( 'wp_redirect', $stop );
				}
				$_GET     = array();
				$_REQUEST = array();
			},
			'bulk'       => fn( int $id ) => ( new \WBListora\Admin\Listing_Bulk_Actions() )->handle_bulk_actions( 'edit.php', 'listora_bulk_approve', array( $id ) ),
			'API'        => fn( int $id ) => $this->call( $this->admin, 'POST', '/listings/bulk-moderate', array( 'ids' => array( $id ), 'action' => 'approve' ) ),
		);
		foreach ( $ways as $way => $approve ) {
			$listing = $this->listing( array( 'post_status' => 'pending' ) );
			$this->read_a_minute_ago( $this->owner );
			wp_set_current_user( $this->admin );
			$approve( $listing );
			$this->assertSame( 'publish', get_post_status( $listing ), $way );
			$this->assertContains( 'listing_approved-' . $listing, array_column( $this->feed( $this->owner )['notifications'], 'id' ), $way );
			$this->assertSame( 1, $this->feed( $this->owner )['unread_count'], $way );
			$this->call( $this->owner, 'PUT', '/dashboard/notifications/read' );
			wp_delete_post( $listing, true );
		}
	}

	public function test_the_owner_reads_why_a_listing_was_rejected() {
		$id     = $this->listing( array( 'post_status' => 'pending', 'post_title' => 'Corner Bakery' ) );
		$reject = array( 'ids' => array( $id ), 'action' => 'reject' );
		$this->assertSame( 200, $this->call( $this->admin, 'POST', '/listings/bulk-moderate', $reject + array( 'reason' => 'Photos are missing' ) )->get_status() );

		$this->assertSame( 'Photos are missing', $this->call( $this->owner, 'GET', "/listings/{$id}/detail" )->get_data()['rejection_reason'] );
		$this->assertSame( 'Photos are missing', $this->call( $this->owner, 'GET', '/dashboard/notifications' )->get_data()['notifications'][0]['rejection_reason'] );
		$this->assertSame( 404, $this->call( $this->guest, 'GET', "/listings/{$id}/detail" )->get_status() );

		// Sent again and rejected without a reason: the first reason is not repeated.
		wp_update_post( array( 'ID' => $id, 'post_status' => 'pending' ) );
		$this->assertArrayNotHasKey( 'rejection_reason', $this->call( $this->owner, 'GET', "/listings/{$id}/detail" )->get_data() );
		$this->assertSame( 200, $this->call( $this->admin, 'POST', '/listings/bulk-moderate', $reject )->get_status() );
		$this->assertSame( '', $this->call( $this->owner, 'GET', "/listings/{$id}/detail" )->get_data()['rejection_reason'] );
	}

	public function test_a_listing_that_was_live_keeps_its_date_through_a_rejection() {
		$listing = $this->listing();
		$date    = get_post( $listing )->post_date_gmt;
		wp_set_current_user( $this->admin );
		foreach ( array( 'pending', 'listora_rejected', 'pending', 'publish' ) as $status ) {
			Status_Manager::change_status( $listing, $status );
		}
		$this->assertSame( 'publish', get_post_status( $listing ) );
		$this->assertSame( $date, get_post( $listing )->post_date_gmt );
	}

	public function test_an_owner_reply_is_one_row_and_one_event_for_the_reviewer() {
		// The test bootstrap fires init twice, so every listener is doubled here.
		remove_all_actions( 'wb_listora_review_reply' );
		new \WBListora\Workflow\Suite_Notifications();
		$events = array();
		add_action(
			'wb_listora_notification_created',
			function ( $user, $type, $data ) use ( &$events ) {
				$events[] = array( $user, $type, $data['object_id'] );
			},
			10,
			3
		);
		$listing = $this->listing();
		$review  = $this->review( $listing, $this->guest );
		$own     = $this->review( $listing, $this->owner );

		foreach ( array( $review, $own ) as $id ) {
			$status = $this->call( $this->owner, 'POST', "/reviews/$id/reply", array( 'content' => 'Thank you' ) )->get_status();
			$this->assertSame( 200, $status );
		}

		$this->assertSame( array( array( $this->guest, 'review_reply', $review ) ), $events );
		$feed = $this->feed( $this->guest );
		$this->assertSame( array( 'review_reply-' . $review ), array_column( $feed['notifications'], 'id' ) );
		$this->assertSame( 1, $feed['unread_count'] );
		$this->assertNotContains( 'review_reply', array_column( $this->feed( $this->owner )['notifications'], 'type' ) );

		wp_update_post( array( 'ID' => $listing, 'post_status' => 'draft', 'post_title' => 'Unannounced name' ) );
		$this->assertStringNotContainsString( 'Unannounced name', wp_json_encode( $this->feed( $this->guest ) ) );
		$this->assertStringContainsString( 'Unannounced name', wp_json_encode( $this->feed( $this->owner ) ) );
	}

	public function test_one_email_choice_leaves_the_others() {
		$response = $this->call( $this->guest, 'PUT', '/dashboard/profile', array( 'notification_prefs' => array( 'review_reply' => false, 'made_up' => true ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '0', get_user_meta( $this->guest, '_listora_notify_review_reply', true ) );
		$this->assertFalse( metadata_exists( 'user', $this->guest, '_listora_notify_claim_approved' ) );
		$this->assertFalse( metadata_exists( 'user', $this->guest, '_listora_notify_made_up' ) );
	}

	public function test_an_unchanged_answer_is_a_304_until_the_listing_changes() {
		$listing = $this->listing( array( 'post_title' => 'Before' ) );
		foreach ( array( "/listings/$listing/detail", '/listing-types', '/search', '/favorites', '/settings/app-config' ) as $route ) {
			$first = $this->call( $this->guest, 'GET', $route );
			$this->assertSame( 200, $first->get_status(), $route );
			$etag = $first->get_headers()['ETag'];
			$same = $this->call( $this->guest, 'GET', $route, array(), 'W/' . $etag );
			$this->assertSame( array( 304, null ), array( $same->get_status(), $same->get_data() ), $route );
		}

		$route = "/listings/$listing/detail";
		$etag  = $this->call( $this->guest, 'GET', $route )->get_headers()['ETag'];
		wp_update_post( array( 'ID' => $listing, 'post_title' => 'After' ) );
		$this->assertSame( 200, $this->call( $this->guest, 'GET', $route, array(), $etag )->get_status() );
	}

	public function test_a_member_never_gets_a_304_for_another_members_view() {
		$listing = $this->listing();
		$this->call( $this->guest, 'POST', '/favorites', array( 'listing_id' => $listing ) );
		$route = "/listings/$listing/detail";
		$saved = $this->call( $this->guest, 'GET', $route );
		$other = $this->call( $this->admin, 'GET', $route, array(), $saved->get_headers()['ETag'] );
		$this->assertSame( 200, $other->get_status() );
		$this->assertNotSame( $saved->get_headers()['ETag'], $other->get_headers()['ETag'] );
	}

	public function test_app_config_has_the_shared_time_and_a_reason_when_off() {
		update_option( 'gmt_offset', 5.5 );
		$config = $this->call( 0, 'GET', '/settings/app-config' )->get_data();
		$this->assertSame( 5.5, $config['time']['gmt_offset'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $config['time']['server_utc'] );
		$this->assertSame( 'pro_inactive', $config['disabled']['code'] );

		add_filter( 'wb_listora_app_config', fn( $data ) => array( 'app_enabled' => true ) + $data );
		$this->assertArrayNotHasKey( 'disabled', $this->call( 0, 'GET', '/settings/app-config' )->get_data() );
	}
}
