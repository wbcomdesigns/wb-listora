<?php
/**
 * The findings of the 2.1.3 security review.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class SecurityReview213Test extends WP_UnitTestCase {

	public function test_a_suspended_member_cannot_add_listings_under_the_default_setting() {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertTrue( user_can( $id, 'submit_listora_listing' ) );
		$suspended = static function ( $value, $user_id, $key ) use ( $id ) {
			return (int) $user_id === $id && false !== strpos( (string) $key, 'suspend' ) ? array( '1' ) : $value;
		};
		add_filter( 'get_user_metadata', $suspended, 10, 3 );
		$this->assertTrue( \WBListora\Core\Member_Suspension::is_suspended( $id ) );
		$this->assertFalse( user_can( $id, 'submit_listora_listing' ) );
		remove_filter( 'get_user_metadata', $suspended, 10 );
	}

	public function test_only_secrets_and_outgoing_actions_are_kept_from_mcp() {
		$method = new ReflectionMethod( \WBListora\Core\Abilities::class, 'is_public' );
		$method->setAccessible( true );
		foreach ( array( 'create-webhook', 'get-my-credits', 'get-receipt', 'purchase-plan' ) as $name ) {
			$this->assertFalse( $method->invoke( null, $name, false ), $name );
		}
		$this->assertFalse( $method->invoke( null, 'reply-to-lead', true ), 'It sends mail.' );
		foreach ( array( 'list-leads', 'get-lead', 'delete-lead', 'list-claims', 'get-audit-log', 'get-notification-log', 'list-webhooks', 'list-webhook-deliveries', 'get-billing-details', 'get-coupon-usage', 'list-moderators', 'list-need-responses', 'list-my-needs' ) as $name ) {
			$this->assertTrue( $method->invoke( null, $name, false ), $name );
		}
	}

	public function test_the_visitor_answers_whoever_wrote_the_reply() {
		$owner   = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$manager = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $owner->ID ) );
		$lead    = array( 'listing_id' => $listing, 'email' => 'visitor@example.com', 'name' => 'Visitor', 'message' => 'Hi' );
		$headers = array();
		$catch   = static function ( $null, $atts ) use ( &$headers ) {
			$headers = (array) $atts['headers'];
			return true;
		};
		add_filter( 'pre_wp_mail', $catch, 10, 2 );
		foreach ( array( $owner, $manager ) as $writer ) {
			apply_filters( 'wb_listora_send_lead_reply', false, $lead, 'Hello', $writer->ID );
			$reply_to = implode( ' ', preg_grep( '/^Reply-To:/i', $headers ) );
			$this->assertStringContainsString( $writer->user_email, $reply_to );
		}
		$this->assertStringNotContainsString( $owner->user_email, implode( ' ', $headers ), 'A manager reply keeps the owner address out.' );
		remove_filter( 'pre_wp_mail', $catch, 10 );
	}
}
