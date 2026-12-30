<?php
/**
 * When the app is off because Pro is missing, the sign-in 403, the app-config and Settings > Advanced say so,
 * and never blame the owner's switch.
 *
 * @package WBListora\Tests
 */

use WBListora\Auth\App_Connect;

/**
 * @group listora
 */
class AppOffReasonTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		do_action( 'rest_api_init' );
		self::factory()->user->create( array( 'user_login' => 'member', 'user_pass' => 'right-password-123!' ) );
	}

	private function sign_in(): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/listora/v1/auth/app-password' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'username' => 'member', 'password' => 'right-password-123!' ) ) );
		return rest_do_request( $req );
	}

	private function advanced_tab(): string {
		require_once WB_LISTORA_PLUGIN_DIR . 'includes/admin/class-advanced-settings-tab.php';
		ob_start();
		\WBListora\Admin\Advanced_Settings_Tab::render();
		return (string) ob_get_clean();
	}

	public function test_without_pro_every_surface_names_pro_not_the_switch() {
		$this->assertFalse( defined( 'WB_LISTORA_PRO_VERSION' ), 'This suite runs Free alone.' );
		update_option( 'wb_listora_app_password_login', '1' );

		$this->assertSame( 'pro_inactive', App_Connect::off_reason() );

		$error = $this->sign_in()->as_error();
		$this->assertSame( 403, $error->get_error_data()['status'] );
		$this->assertSame( 'pro_inactive', $error->get_error_data()['reason'] );
		$this->assertStringContainsString( 'WB Listora Pro', $error->get_error_message() );
		$this->assertStringNotContainsString( 'turned off', $error->get_error_message() );

		$config = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data();
		$this->assertSame( 'pro_inactive', $config['disabled']['code'] );

		$this->assertStringContainsString( 'The mobile app needs WB Listora Pro with a valid licence.', $this->advanced_tab() );
		$this->assertSame( '1', get_option( 'wb_listora_app_password_login' ), 'The saved switch is kept.' );
	}

	public function test_with_the_app_on_there_is_no_pro_line_and_the_switch_is_the_reason() {
		add_filter( 'wb_listora_app_enabled', '__return_true' );
		update_option( 'wb_listora_app_password_login', '0' );

		$this->assertSame( '', App_Connect::off_reason() );
		$this->assertStringNotContainsString( 'The mobile app needs', $this->advanced_tab() );

		$error = $this->sign_in()->as_error();
		$this->assertSame( 'switched_off', $error->get_error_data()['reason'] );
		$this->assertStringContainsString( 'turned off app sign-in', $error->get_error_message() );

		$config = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data();
		$this->assertArrayNotHasKey( 'disabled', $config );
	}
}
