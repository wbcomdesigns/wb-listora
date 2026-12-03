<?php
/**
 * Importing a settings file changes what the file holds and nothing else.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class SettingsImportKeepsTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'wb_listora_settings' );
		parent::tear_down();
	}

	public function test_a_partial_file_keeps_everything_it_does_not_include() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			'wb_listora_settings',
			array(
				'distance_unit'    => 'mi',
				'moderation'       => 'auto_approve',
				'per_page'         => 33,
				'social_platforms' => array( 'facebook' ),
			)
		);

		$request = new WP_REST_Request( 'POST', '/listora/v1/settings/import' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'settings' => array( 'per_page' => 12 ) ) ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$saved = get_option( 'wb_listora_settings' );
		$this->assertSame( 12, $saved['per_page'] );
		$this->assertSame( 'mi', $saved['distance_unit'] );
		$this->assertSame( 'auto_approve', $saved['moderation'] );
		$this->assertSame( array( 'facebook' ), $saved['social_platforms'] );
	}
}
