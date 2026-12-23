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

	public function test_importing_an_export_changes_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			'wb_listora_settings',
			array(
				'listing_limits_per_role' => array(
					'subscriber' => 3,
					'author'     => -1,
				),
				'map_tile_attribution'    => '<a href="https://osm.org">OSM</a>',
				'reviews'                 => array(
					'auto_approve'    => false,
					'min_length'      => 25,
					'allow_reply'     => true,
					'one_per_listing' => true,
				),
				'social_platforms'        => array( 'facebook' ),
				'submission_roles'        => array( 'administrator', 'author', 'editor' ),
			)
		);
		$before = get_option( 'wb_listora_settings' );
		$file   = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/export' ) )->get_data();

		$request = new WP_REST_Request( 'POST', '/listora/v1/settings/import' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $file ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$after = get_option( 'wb_listora_settings' );
		foreach ( $before as $key => $value ) {
			$this->assertEquals( $value, $after[ $key ], $key );
		}
	}

	/**
	 * Every setting with a fixed list of values, and the tile placeholder, through both REST doors.
	 */
	public function test_wrong_values_keep_the_owners_choices() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$chosen = array(
			'currency_position'             => 'after',
			'captcha_provider'              => 'recaptcha_v3',
			'listing_limits_period'         => 'calendar_month',
			'listing_beyond_limit_behavior' => 'credits',
			'map_tile_url'                  => 'https://tiles.example.com/{z}/{x}/{y}.png',
		);
		$wrong  = array_fill_keys( array_keys( $chosen ), 'zzbogus' );

		$wrong['map_tile_url'] = 'https://tiles.example.com/{z}/{x}/{y}.png?key=YOUR_KEY';

		// Both refuse the request and save nothing.
		foreach ( array( array( 'PUT', '/listora/v1/settings', $wrong, 400 ), array( 'POST', '/listora/v1/settings/import', array( 'settings' => $wrong ), 400 ) ) as $call ) {
			update_option( 'wb_listora_settings', $chosen );
			$request = new WP_REST_Request( $call[0], $call[1] );
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $call[2] ) );
			$this->assertSame( $call[3], rest_do_request( $request )->get_status(), $call[1] );

			$saved = get_option( 'wb_listora_settings' );
			foreach ( $chosen as $key => $value ) {
				$this->assertSame( $value, $saved[ $key ], $call[1] . ' ' . $key );
			}
		}
	}

	private function send( string $method, string $route, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_a_wrong_value_or_no_known_setting_changes_nothing() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'wb_listora_settings', array( 'per_page' => 33, 'default_country' => 'IN', 'default_city' => 'Lucknow' ) );
		$before = get_option( 'wb_listora_settings' );
		$import = '/listora/v1/settings/import';

		foreach ( array( array( 'per_page' => 'abc' ), array( 'zz' => 1 ), array( 'per_page' => 12, 'reviews' => array( 'min_length' => 'long' ) ), array( 'per_page' => array( 1 ) ) ) as $wrong ) {
			$this->assertSame( 400, $this->send( 'POST', $import, array( 'settings' => $wrong ) )->get_status(), wp_json_encode( $wrong ) );
			$this->assertSame( 400, $this->send( 'PUT', '/listora/v1/settings', $wrong )->get_status(), wp_json_encode( $wrong ) );
		}
		$this->assertSame( 400, $this->send( 'DELETE', '/listora/v1/settings', array( 'keys' => array( 'zz' ) ) )->get_status() );
		$this->assertSame( $before, get_option( 'wb_listora_settings' ) );

		$answer = $this->send( 'POST', $import, array( 'settings' => array( 'per_page' => '12', 'removed_setting' => 1 ) ) )->get_data();
		$this->assertSame( array( array( 'removed_setting' ), 12 ), array( $answer['ignored'], $answer['settings']['per_page'] ) );

		$answer = $this->send( 'DELETE', '/listora/v1/settings', array( 'keys' => array( 'per_page' ) ) )->get_data();
		$this->assertSame( array( 'IN', 'Lucknow' ), array( $answer['settings']['default_country'], $answer['settings']['default_city'] ) );
		$this->assertNotSame( 12, $answer['settings']['per_page'] );
	}

	public function test_an_upload_that_php_refused_says_why() {
		$text = static fn( $file ) => ( $e = wb_listora_upload_error( $file, 'x' ) ) ? $e->get_error_message() : '';
		$this->assertStringContainsString( size_format( wp_max_upload_size() ), $text( array( 'error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => '' ) ) );
		$this->assertStringContainsString( '3', $text( array( 'error' => UPLOAD_ERR_PARTIAL ) ) );
		$this->assertSame( array( '', '' ), array( $text( array( 'error' => 0 ) ), $text( null ) ) );
		$_SERVER['CONTENT_LENGTH'] = PHP_INT_MAX;
		$this->assertSame( (bool) wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) ), '' !== $text( null ) );
		unset( $_SERVER['CONTENT_LENGTH'] );
	}
}
