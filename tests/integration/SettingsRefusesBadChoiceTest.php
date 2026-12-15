<?php
/**
 * The settings API refuses a value that is not one of a setting's choices, and says so.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class SettingsRefusesBadChoiceTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'wb_listora_settings' );
		parent::tear_down();
	}

	private function put( array $data ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'PUT', '/listora/v1/settings' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
		return rest_do_request( $request );
	}

	public function test_a_bad_choice_is_refused_and_nothing_is_saved() {
		update_option( 'wb_listora_settings', array( 'moderation' => 'manual', 'per_page' => 20 ) );
		$response = $this->put( array( 'moderation' => 'sometimes', 'per_page' => 12 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'listora_invalid_setting', $response->as_error()->get_error_code() );
		$saved = get_option( 'wb_listora_settings' );
		$this->assertSame( 'manual', $saved['moderation'] );
		$this->assertSame( 20, $saved['per_page'] );
	}

	public function test_a_valid_choice_saves() {
		$response = $this->put( array( 'distance_unit' => 'mi', 'captcha_provider' => 'none' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'mi', get_option( 'wb_listora_settings' )['distance_unit'] );
	}
}
