<?php
/**
 * Save Draft never spends the CAPTCHA token; the request that takes the listing live does.
 *
 * Turnstile and reCAPTCHA v2 tokens are single-use. Before 2.1.4 every Save Draft was
 * verified, so the next save or the final Submit resent a spent token and was refused
 * while the widget still read Success (support ticket: second Save Draft fails).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class CaptchaDraftSaveTest extends WP_UnitTestCase {

	private int $verifications = 0;

	public function set_up() {
		parent::set_up();
		$settings = (array) get_option( 'wb_listora_settings', array() );
		update_option(
			'wb_listora_settings',
			array_merge(
				$settings,
				array(
					'captcha_provider'   => 'cloudflare_turnstile',
					'captcha_site_key'   => 'site123',
					'captcha_secret_key' => 'secret123',
				)
			)
		);
		wb_listora_get_setting( null, null, true );
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		// Every siteverify call is counted and refused, as Cloudflare answers a spent token.
		add_filter(
			'pre_http_request',
			function () {
				++$this->verifications;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'success' => false, 'error-codes' => array( 'timeout-or-duplicate' ) ) ),
				);
			}
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		if ( ! term_exists( 'captcha-test', 'listora_listing_type' ) ) {
			wp_insert_term( 'Captcha test', 'listora_listing_type', array( 'slug' => 'captcha-test' ) );
			\WBListora\Core\Listing_Type_Registry::instance()->flush();
		}
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		wb_listora_get_setting( null, null, true );
		parent::tear_down();
	}

	private function submit( string $status, int $listing_id = 0 ): WP_REST_Response {
		$body = array(
			'title'                    => 'Captcha draft',
			'listing_type'             => 'captcha-test',
			'description'              => 'x',
			'status'                   => $status,
			'agree_terms'              => true,
			'listora_captcha_token'    => 'spent-token',
			'listora_captcha_provider' => 'cloudflare_turnstile',
		);
		if ( $listing_id ) {
			$body['listing_id'] = $listing_id;
		}
		$req = new WP_REST_Request( 'POST', '/listora/v1/submit' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $req );
	}

	public function test_saving_a_draft_twice_never_checks_the_captcha() {
		$first = $this->submit( 'draft' );
		$this->assertSame( 201, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$id = (int) ( $first->get_data()['id'] ?? 0 );
		$this->assertGreaterThan( 0, $id );

		$second = $this->submit( 'draft', $id );
		$this->assertLessThan( 300, $second->get_status(), wp_json_encode( $second->get_data() ) );
		$this->assertSame( 0, $this->verifications, 'A draft save must not spend the token.' );
	}

	public function test_put_cannot_take_a_draft_live_without_the_captcha() {
		$id = (int) ( $this->submit( 'draft' )->get_data()['id'] ?? 0 );

		$req = new WP_REST_Request( 'PUT', '/listora/v1/submit/' . $id );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'status' => 'publish', 'agree_terms' => true ) ) );
		$response = rest_do_request( $req );

		$this->assertSame( 'listora_captcha_missing', $response->as_error()->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_post_submit_of_a_draft_checks_the_captcha_once() {
		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			function () {
				++$this->verifications;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'success' => true ) ),
				);
			}
		);
		$id = (int) ( $this->submit( 'draft' )->get_data()['id'] ?? 0 );

		$response = $this->submit( 'publish', $id );

		$this->assertLessThan( 300, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 1, $this->verifications, 'Routed through update_listing, the token is verified once.' );
	}

	public function test_submit_still_checks_the_captcha() {
		$response = $this->submit( 'publish' );

		$this->assertSame( 'listora_captcha_failed', $response->as_error()->get_error_code() );
		$this->assertSame( 1, $this->verifications );
	}
}
