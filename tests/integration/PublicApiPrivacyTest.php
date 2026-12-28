<?php
/**
 * The public listing API shows what the page shows: no internal meta, no unchosen names.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WP_UnitTestCase;
use WBListora\Core\Meta_Handler;

/**
 * @group listora
 * @group rest-api
 */
class PublicApiPrivacyTest extends WP_UnitTestCase {

	public function test_visitor_gets_no_internal_meta_but_the_editor_does() {
		$owner   = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $owner ) );
		update_post_meta( $post_id, '_listora_expiration_date', '2027-01-01' );
		update_post_meta( $post_id, '_listora_demo_content', '1' );
		update_post_meta( $post_id, '_listora_timezone', 'America/New_York' );

		wp_set_current_user( 0 );
		$public = Meta_Handler::get_visible_values( $post_id, 'rest' );
		$this->assertArrayNotHasKey( 'expiration_date', $public );
		$this->assertArrayNotHasKey( 'demo_content', $public );
		$this->assertSame( 'America/New_York', $public['timezone'] ?? null, 'The app reads meta.timezone.' );

		wp_set_current_user( $owner );
		$this->assertArrayHasKey( 'expiration_date', Meta_Handler::get_visible_values( $post_id, 'rest' ) );
	}

	public function test_public_name_hides_a_login_but_keeps_a_chosen_name() {
		$login_only = self::factory()->user->create_and_get( array( 'user_login' => 'jdoe42', 'display_name' => 'jdoe42' ) );
		$chosen     = self::factory()->user->create_and_get( array( 'user_login' => 'msmith', 'display_name' => 'Maria Smith' ) );

		$this->assertSame( '', wb_listora_user_public_name( $login_only ) );
		$this->assertSame( 'Maria Smith', wb_listora_user_public_name( $chosen ) );
		$this->assertSame( 'Member', wb_listora_review_author_name( $login_only->ID ) );
	}

	/** The blocked list and the emails one member gets about another use the same public name as reviews. */
	public function test_a_member_never_learns_another_members_login(): void {
		$hidden = self::factory()->user->create_and_get( array( 'user_login' => 'pat_login', 'display_name' => 'pat_login' ) );
		$other  = self::factory()->user->create_and_get( array( 'user_login' => 'sam_login', 'display_name' => 'Sam Reed' ) );

		wp_set_current_user( $other->ID );
		\WBListora\Core\Member_Blocks::block( $other->ID, $hidden->ID );
		$items = rest_do_request( new \WP_REST_Request( 'GET', '/listora/v1/me/blocks' ) )->get_data()['items'];
		$this->assertSame( array( 'Member' ), array_column( $items, 'display_name' ) );
		\WBListora\Core\Member_Blocks::unblock( $other->ID, $hidden->ID );

		$post = static fn( $author ) => self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_title' => 'Pier Cafe', 'post_author' => $author ) );
		$review = static function ( $listing, $user ) {
			global $wpdb;
			$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', array( 'listing_id' => $listing, 'user_id' => $user, 'overall_rating' => 4, 'title' => 'Good', 'content' => 'Nice place', 'status' => 'approved', 'owner_reply' => 'Thanks', 'created_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore
			return (int) $wpdb->insert_id;
		};
		$mail = static function ( callable $send ): string {
			reset_phpmailer_instance();
			$send();
			$sent = tests_retrieve_phpmailer_instance()->mock_sent;
			return $sent ? $sent[0]['subject'] . quoted_printable_decode( $sent[0]['body'] ) : '';
		};
		$notify = new \WBListora\Workflow\Notifications();

		$listing = $post( $hidden->ID );
		$id      = $review( $listing, $other->ID );
		$body    = $mail( static fn() => $notify->review_reply( $id ) );
		$this->assertStringContainsString( 'Pier Cafe', $body );
		$this->assertStringNotContainsString( 'pat_login', $body );

		$listing = $post( $other->ID );
		$id      = $review( $listing, $hidden->ID );
		$body    = $mail( static fn() => $notify->review_received( $id, $listing, $hidden->ID ) );
		$this->assertStringContainsString( 'Pier Cafe', $body );
		$this->assertStringNotContainsString( 'pat_login', $body );
	}
}
