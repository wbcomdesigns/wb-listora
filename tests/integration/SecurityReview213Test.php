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

	public function test_ability_answers_hide_what_works_without_a_login() {
		$method = new ReflectionMethod( \WBListora\Core\Abilities::class, 'hide_secrets' );
		$method->setAccessible( true );
		$this->assertSame(
			array( 'items' => array( array( 'id' => 3, 'url' => 'https://example.com', 'secret' => str_repeat( '*', 32 ) ) ), 'latest_receipt_url' => '', 'history' => array( array( 'receipt_url' => '' ) ) ),
			$method->invoke( null, array( 'items' => array( array( 'id' => 3, 'url' => 'https://example.com', 'secret' => 'whsec_x' ) ), 'latest_receipt_url' => 'https://a/?token=1', 'history' => array( array( 'receipt_url' => 'https://a/?token=2' ) ) ) )
		);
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
