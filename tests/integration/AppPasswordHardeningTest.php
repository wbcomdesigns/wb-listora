<?php
/**
 * The password sign-in door honours the second factor, the app switch and core's login normalisation.
 *
 * @package WBListora\Tests
 */

use WBListora\Auth\App_Credentials;

/**
 * @group listora
 */
class AppPasswordHardeningTest extends WP_UnitTestCase {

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
				'user_login' => 'member',
				'user_email' => 'member@example.org',
				'user_pass'  => self::PASSWORD,
			)
		);
	}

	private function sign_in( string $who, string $password = self::PASSWORD ): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/listora/v1/auth/app-password' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'username' => $who, 'password' => $password ) ) );
		return rest_do_request( $req );
	}

	private function rows(): int {
		return count( WP_Application_Passwords::get_user_application_passwords( $this->user_id ) );
	}

	public function test_a_member_with_a_second_factor_is_sent_to_the_website() {
		$uses_2fa = fn( $needs, $user ) => $needs || $this->user_id === (int) $user->ID;
		add_filter( 'wb_listora_app_password_requires_interactive', $uses_2fa, 10, 2 );
		$response = $this->sign_in( 'member' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wb_listora_second_factor', $response->as_error()->get_error_code() );
		$this->assertSame( 0, $this->rows(), 'The password alone mints nothing for a two-factor member.' );
		$this->assertSame( 0, App_Credentials::lockout_remaining( 'user:member' ) );
	}

	public function test_app_switched_off_closes_the_password_door_too() {
		remove_filter( 'wb_listora_app_enabled', '__return_true' ); // Free alone, or Pro with a lapsed licence.
		$response = $this->sign_in( 'member' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->rows() );

		$config = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data();
		$this->assertFalse( $config['app_enabled'] );
		$this->assertFalse( $config['password_login'], 'What the app is told matches what the route does.' );
		$this->assertFalse( $config['auth']['password'] );

		add_filter( 'wb_listora_app_enabled', '__return_true' );
		$config = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data();
		$this->assertTrue( $config['app_enabled'] );
		$this->assertTrue( $config['password_login'] );
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status() );
	}

	public function test_spellings_core_would_rewrite_never_reach_the_account() {
		// Each of these signs in as this member through core (some sanitize twice), so with a fresh bucket each would
		// be a free run of guesses. They are refused, even with the right password, before any lookup.
		$variants = array( 'member@example.org&amp;', 'member@example.org&nbsp;', 'member@example.org&#160;', ' member ', 'member&#039;', 'member%4&a;1@example.org', 'member%4%4&a;11' );
		foreach ( $variants as $variant ) {
			$response = $this->sign_in( $variant );
			$this->assertSame( 401, $response->get_status(), $variant );
			$this->assertSame( 'wb_listora_login_failed', $response->as_error()->get_error_code(), $variant );
		}
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 200, $this->sign_in( 'member@example.org' )->get_status(), 'The real spellings still sign in.' );
	}

	public function test_an_over_long_login_is_refused_before_any_lookup() {
		$response = $this->sign_in( str_repeat( 'a', 101 ) );

		$this->assertSame( 400, $response->get_status(), 'The route schema caps the login at 100 characters.' );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_administrators_and_editors_are_sent_to_the_website() {
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			$id = self::factory()->user->create( array( 'role' => $role, 'user_login' => 'staff-' . $role, 'user_pass' => self::PASSWORD ) );
			$this->assertSame( 409, $this->sign_in( 'staff-' . $role )->get_status(), $role );
			$this->assertSame( 0, count( WP_Application_Passwords::get_user_application_passwords( $id ) ), $role );
		}
	}

	public function test_the_bridge_owner_decides_who_may_mint() {
		$as = fn( string $owner ) => fn( $info ) => array_merge( $info, array( 'owner' => $owner ) );

		add_filter( 'wb_listora_app_connect_bridge', $as( 'some-login-plugin' ), 10, 1 );
		$this->assertSame( 409, $this->sign_in( 'member' )->get_status(), 'Another plugin owns sign-in.' );
		remove_all_filters( 'wb_listora_app_connect_bridge' );

		add_filter( 'wb_listora_app_connect_bridge', $as( 'buddynext' ), 10, 1 );
		$this->assertSame( 409, $this->sign_in( 'member' )->get_status(), 'BuddyNext owns it but its two-factor service cannot be asked.' );
		remove_all_filters( 'wb_listora_app_connect_bridge' );

		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status(), 'Listora owns sign-in: a plain member mints.' );
	}

	private function lock_account_by_email(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( 100 + $i );
			$this->sign_in( 'member@example.org', 'guess-' . $i );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
	}

	public function test_a_locked_account_typed_exactly_answers_like_an_unknown_login() {
		$this->lock_account_by_email();
		$member = $this->sign_in( 'member' );
		$ghost  = $this->sign_in( 'ghost', 'guess' );

		$this->assertSame( 401, $member->get_status() );
		$this->assertSame( $ghost->as_error()->get_error_code(), $member->as_error()->get_error_code() );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_a_masked_refusal_counts_and_costs_like_a_wrong_password() {
		$this->lock_account_by_email();
		$hashed = 0;
		add_filter(
			'check_password',
			static function ( $check ) use ( &$hashed ) {
				++$hashed;
				return $check;
			}
		);
		$answers = array();
		foreach ( array( 'member', 'ghost' ) as $login ) {
			for ( $i = 0; $i < 6; $i++ ) {
				$_SERVER['REMOTE_ADDR']  = '198.51.100.' . ( 10 * strlen( $login ) + $i );
				$answers[ $login ][]     = $this->sign_in( $login, 'guess-' . $i )->get_status();
			}
		}

		$this->assertSame( array( 401, 401, 401, 401, 401, 429 ), $answers['member'] );
		$this->assertSame( $answers['ghost'], $answers['member'], 'The same tries reach 429 for an account and for no account.' );
		$this->assertGreaterThanOrEqual( 5, $hashed, 'Each masked refusal checks a password hash.' );
	}

	public function test_a_login_that_is_another_members_email_is_not_tracked_by_one_bucket() {
		$a = self::factory()->user->create( array( 'user_login' => 'shared@example.org', 'user_email' => 'a-own@example.org', 'user_pass' => self::PASSWORD ) );
		$b = self::factory()->user->create( array( 'user_login' => 'bee', 'user_email' => 'shared@example.org', 'user_pass' => 'bee-password-1!' ) );

		$this->assertSame( 401, $this->sign_in( 'shared@example.org' )->get_status() );
		$this->assertSame( 0, count( WP_Application_Passwords::get_user_application_passwords( $a ) ) );
		$this->assertSame( 0, count( WP_Application_Passwords::get_user_application_passwords( $b ) ) );
		$this->assertSame( 200, $this->sign_in( 'a-own@example.org' )->get_status(), 'The other spelling still signs in.' );
	}
}
