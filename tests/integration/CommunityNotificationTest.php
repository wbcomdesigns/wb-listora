<?php
/**
 * What Listora tells a community inbox (BuddyNext): the payload, the types, who may see it, what is gone.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WP_REST_Request;
use WP_UnitTestCase;
use WBListora\Core\Claims_Model;
use WBListora\Core\Member_Blocks;
use WBListora\Workflow\Suite_Notifications;

/**
 * @group listora
 */
class CommunityNotificationTest extends WP_UnitTestCase {

	private int $owner;
	private int $guest;
	private int $admin;
	private array $events = array();
	private array $gone   = array();

	public function set_up() {
		parent::set_up();
		$this->owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->guest = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		// The test bootstrap fires init twice, so every listener is doubled here.
		foreach ( array( 'listing_status_changed', 'review_submitted', 'review_status_changed', 'review_reply', 'after_submit_claim', 'after_update_claim', 'after_delete_review', 'after_delete_claim', 'listing_data_deleted' ) as $hook ) {
			remove_all_actions( 'wb_listora_' . $hook );
		}
		new Suite_Notifications();
		add_action( 'wb_listora_notification_created', fn( $user, $type, $data ) => $this->events[] = $data, 10, 3 );
		add_action( 'wb_listora_community_notification_removed', fn( $type, $id ) => $this->gone[] = "$type $id", 10, 2 );
	}

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $name;
	}

	private function listing( string $status = 'publish', string $title = 'Blue Cafe' ): int {
		return self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $this->owner, 'post_status' => $status, 'post_title' => $title ) );
	}

	private function review( int $listing, string $status = 'approved' ): int {
		global $wpdb;
		$wpdb->insert( $this->table( 'reviews' ), array( 'listing_id' => $listing, 'user_id' => $this->guest, 'overall_rating' => 4, 'title' => 'Good', 'content' => 'Good place.', 'status' => $status, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		return (int) $wpdb->insert_id;
	}

	private function claim( int $listing ): int {
		global $wpdb;
		$wpdb->insert( $this->table( 'claims' ), array( 'listing_id' => $listing, 'user_id' => $this->guest, 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		return (int) $wpdb->insert_id;
	}

	private function sees( int $viewer, string $type, int $id ): bool {
		return apply_filters( 'wb_listora_community_notification_visible', array( 'k' => true ), $viewer, array( 'k' => array( 'object_type' => $type, 'object_id' => $id ) ) )['k'];
	}

	public function test_the_payload_has_the_shared_shape_in_plain_text() {
		$listing = $this->listing( 'pending', "Joe's Bar & Grill" );
		wp_publish_post( $listing );
		$link = get_permalink( $listing );
		$this->assertSame(
			array(
				'recipient_id' => $this->owner,
				'type'         => 'listing_approved',
				'message'      => "Your listing \"Joe's Bar & Grill\" was approved",
				'link'         => $link,
				'url'          => $link,
				'actor_id'     => 0,
				'object_type'  => 'listing',
				'object_id'    => $listing,
				'listing_id'   => $listing,
				'context'      => array( 'type' => 'listing', 'id' => $listing, 'label' => "Joe's Bar & Grill" ),
			),
			$this->events[0]
		);
	}

	public function test_every_type_sent_is_declared_and_names_its_object() {
		$listing = $this->listing( 'pending' );
		foreach ( array( 'publish', 'listora_expired', 'publish', 'pending', 'listora_rejected', 'pending', 'publish' ) as $status ) {
			wp_update_post( array( 'ID' => $listing, 'post_status' => $status ) );
		}
		$review = $this->review( $listing );
		do_action( 'wb_listora_review_submitted', $review, $listing, $this->guest );
		$GLOBALS['wpdb']->update( $this->table( 'reviews' ), array( 'owner_reply' => 'Thanks' ), array( 'id' => $review ) );
		do_action( 'wb_listora_review_reply', $review );
		$claim = $this->claim( $listing );
		do_action( 'wb_listora_after_submit_claim', $claim, $listing );
		do_action( 'wb_listora_after_update_claim', $claim, 'approved' );
		do_action( 'wb_listora_after_update_claim', $claim, 'rejected' );

		$sent     = array_values( array_unique( array_column( $this->events, 'type' ) ) );
		$declared = array_keys( apply_filters( 'wb_listora_community_notification_types', array() ) );
		sort( $sent );
		sort( $declared );
		$this->assertSame( $declared, $sent );

		$ids = array( 'listing' => $listing, 'review' => $review, 'claim' => $claim );
		foreach ( $this->events as $event ) {
			$this->assertSame( $ids[ $event['object_type'] ], $event['object_id'], $event['type'] );
			$this->assertSame( array( 'type' => 'listing', 'id' => $listing, 'label' => 'Blue Cafe' ), $event['context'], $event['type'] );
		}
	}

	public function test_a_review_waiting_for_approval_is_announced_when_approved() {
		$listing = $this->listing();
		$review  = $this->review( $listing, 'pending' );
		do_action( 'wb_listora_review_submitted', $review, $listing, $this->guest );
		$this->assertSame( array(), $this->events );

		wp_set_current_user( $this->admin );
		$request = new WP_REST_Request( 'PUT', "/listora/v1/reviews/$review" );
		$request->set_param( 'status', 'approved' );
		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( array( 'review_received' ), array_column( $this->events, 'type' ) );
		$this->assertSame( $this->guest, $this->events[0]['actor_id'] );
	}

	public function test_a_paid_listing_going_live_is_announced_like_its_email() {
		wp_publish_post( $this->listing( 'listora_payment' ) );
		// The bootstrap also doubles the indexer that fires the status event.
		$this->assertSame( array( 'listing_approved' ), array_unique( array_column( $this->events, 'type' ) ) );
	}

	public function test_a_listing_row_follows_the_listing() {
		foreach ( array( 'publish' => array( true, true ), 'listora_rejected' => array( true, false ), 'listora_expired' => array( true, false ), 'trash' => array( false, false ) ) as $status => $seen ) {
			$listing = $this->listing( $status );
			$this->assertSame( $seen, array( $this->sees( $this->owner, 'listing', $listing ), $this->sees( $this->guest, 'listing', $listing ) ), $status );
		}
		$this->assertFalse( $this->sees( $this->owner, 'listing', 999999 ) );
	}

	public function test_a_review_row_follows_the_review_and_member_blocks() {
		$listing = $this->listing();
		$review  = $this->review( $listing );
		$this->assertTrue( $this->sees( $this->owner, 'review', $review ) );
		$this->assertTrue( $this->sees( $this->guest, 'review', $review ) );
		$this->assertFalse( $this->sees( $this->owner, 'review', $this->review( $this->listing(), 'rejected' ) ) );
		$this->assertFalse( $this->sees( $this->owner, 'review', 999999 ) );

		Member_Blocks::block( $this->owner, $this->guest );
		$this->assertFalse( $this->sees( $this->owner, 'review', $review ) );
		$this->assertFalse( $this->sees( $this->guest, 'review', $review ) );
	}

	public function test_a_claim_row_is_the_claimants_only() {
		$claim = $this->claim( $this->listing() );
		$this->assertTrue( $this->sees( $this->guest, 'claim', $claim ) );
		$this->assertFalse( $this->sees( $this->owner, 'claim', $claim ) );
		$this->assertFalse( $this->sees( $this->guest, 'claim', 999999 ) );
	}

	public function test_a_member_shut_out_of_the_directory_sees_no_rows() {
		$listing = $this->listing();
		add_filter( 'wb_listora_require_login_for_content', '__return_true' );
		$this->assertTrue( $this->sees( $this->owner, 'listing', $listing ) );
		add_filter( 'wb_listora_content_can_access', '__return_false' );
		$this->assertFalse( $this->sees( $this->owner, 'listing', $listing ) );
	}

	public function test_a_full_inbox_page_costs_the_same_as_a_short_one() {
		$targets = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$listing   = $this->listing();
			$targets[] = array( 'object_type' => 'listing', 'object_id' => $listing );
			$targets[] = array( 'object_type' => 'review', 'object_id' => $this->review( $listing ) );
		}
		$cost = function ( array $targets ): int {
			wp_cache_flush();
			$before = get_num_queries();
			$seen   = apply_filters( 'wb_listora_community_notification_visible', array(), $this->owner, $targets );
			$this->assertCount( count( $targets ), array_filter( $seen ) );
			return get_num_queries() - $before;
		};
		$this->assertSame( $cost( array_slice( $targets, 0, 2 ) ), $cost( $targets ) );
	}

	public function test_a_permanent_delete_says_what_is_gone() {
		$listing = $this->listing();
		$review  = $this->review( $listing );
		$claim   = $this->claim( $listing );
		wp_trash_post( $listing );
		$this->assertSame( array(), $this->gone );
		wp_delete_post( $listing, true );
		$this->assertEqualsCanonicalizing( array( "review $review", "claim $claim", "listing $listing" ), $this->gone );

		$this->gone = array();
		$listing    = $this->listing();
		$review     = $this->review( $listing );
		$claim      = $this->claim( $listing );
		wp_set_current_user( $this->admin );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', "/listora/v1/reviews/$review" ) )->get_status() );
		$this->assertTrue( Claims_Model::delete( $claim ) );
		$this->assertSame( array( "review $review", "claim $claim" ), $this->gone );
	}
}
