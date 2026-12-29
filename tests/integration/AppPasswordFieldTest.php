<?php
/**
 * The password field of POST /auth/app-password takes the account password only.
 *
 * @package WBListora\Tests
 */

/**
 * On a REST request core's wp_authenticate_application_password() also accepts an
 * application password, so without the guard a leaked (revocable) app credential
 * could be exchanged for a fresh one that outlives its revoke.
 *
 * @group listora
 */
class AppPasswordFieldTest extends WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	private int $user_id = 0;

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wb_listora_app_enabled', '__return_true' );
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		do_action( 'rest_api_init' );
		$this->user_id = (int) self::factory()->user->create(
			array(
				'user_login' => 'fieldtest',
				'user_pass'  => self::PASSWORD,
			)
		);
	}

	public function tear_down() {
		remove_all_filters( 'application_password_is_api_request' );
		parent::tear_down();
	}

	private function exchange( string $password ): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/listora/v1/auth/app-password' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'username' => 'fieldtest', 'password' => $password ) ) );
		return rest_do_request( $req );
	}

	private function rows(): int {
		return count( WP_Application_Passwords::get_user_application_passwords( $this->user_id ) );
	}

	public function test_an_app_password_in_the_password_field_is_refused() {
		// A live REST request (REST_REQUEST is not defined under PHPUnit).
		add_filter( 'application_password_is_api_request', '__return_true' );
		$device = WP_Application_Passwords::create_new_application_password( $this->user_id, array( 'name' => 'phone' ) );

		$response = $this->exchange( (string) $device[0] );

		$this->assertSame( 401, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wb_listora_login_failed', $response->get_data()['code'] );
		$this->assertSame( 1, $this->rows(), 'No credential is minted from a credential.' );

		$ok = $this->exchange( self::PASSWORD );
		$this->assertSame( 200, $ok->get_status(), 'The account password still exchanges.' );
		$this->assertSame( 2, $this->rows() );
	}
}
