<?php
/**
 * A guest in the app can message a listing with the token its detail answer carries.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 * @group rest
 */
class GuestContactTokenTest extends WP_UnitTestCase {

	private int $listing;

	public function set_up() {
		parent::set_up();
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		$this->listing = $this->listing();
		wp_set_current_user( 0 );
	}

	private function listing(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => self::factory()->user->create(),
			)
		);
	}

	private function detail( string $fields = 'detail' ): array {
		$request = new WP_REST_Request( 'GET', "/listora/v1/listings/{$this->listing}/detail" );
		$request->set_param( 'fields', $fields );
		return rest_do_request( $request )->get_data();
	}

	private function send( int $listing, string $token, string $email = 'guest@example.com' ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/listora/v1/listings/$listing/contact-form" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'name'     => 'Guest',
					'email'    => $email,
					'message'  => 'Are you open on Sunday?',
					'_wpnonce' => $token,
				)
			)
		);
		return rest_do_request( $request );
	}

	public function test_a_guest_sends_a_message_with_the_token_from_detail() {
		$mails = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$mails ) {
				++$mails;
				return true;
			}
		);

		$token = $this->detail()['contact_token'];
		$this->assertSame( 200, $this->send( $this->listing, $token )->get_status() );
		$this->assertGreaterThan( 0, $mails, 'The owner is emailed.' );
	}

	public function test_a_second_guest_may_use_the_same_cached_token() {
		$token = $this->detail()['contact_token'];
		$this->assertSame( 200, $this->send( $this->listing, $token )->get_status() );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$this->assertSame( 200, $this->send( $this->listing, $token, 'second@example.com' )->get_status() );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	}

	public function test_no_token_or_another_listings_token_is_refused() {
		$token = $this->detail()['contact_token'];
		$this->assertSame( 403, $this->send( $this->listing, '' )->get_status() );
		$this->assertSame( 403, $this->send( $this->listing(), $token )->get_status() );
	}

	public function test_the_sender_limit_still_holds() {
		$token = $this->detail()['contact_token'];
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 200, $this->send( $this->listing, $token )->get_status() );
		}
		$this->assertSame( 429, $this->send( $this->listing, $token )->get_status() );
	}

	public function test_no_token_for_members_cards_or_a_form_that_is_off() {
		$this->assertArrayNotHasKey( 'contact_token', $this->detail( 'card' ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertArrayNotHasKey( 'contact_token', $this->detail() );

		wp_set_current_user( 0 );
		add_filter( 'wb_listora_render_contact_form', '__return_false' );
		$this->assertArrayNotHasKey( 'contact_token', $this->detail() );
	}
}
