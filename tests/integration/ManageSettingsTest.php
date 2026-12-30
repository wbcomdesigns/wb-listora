<?php
/**
 * The settings registry and its REST route.
 *
 * @package WBListora
 */

use WBListora\Core\Settings_Registry;

/**
 * @group listora
 */
class ManageSettingsTest extends WP_UnitTestCase {

	/** Saved keys the settings screen has no field for, the one a person must switch on because it deletes everything, and one with a row in Pro. */
	private const LEFT_OUT = array( 'default_sort', 'category_slug', 'location_slug', 'feature_slug', 'tag_slug', 'submission_page', 'dashboard_page', 'directory_page', 'setup_complete', 'verification_link_expiry_hours', 'unverified_listings_action', 'unverified_listings_max_days', 'delete_on_uninstall', 'pagination_type' );

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function send( string $method, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/listora/v1/manage/settings' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_every_setting_saves_alone_and_goes_back() {
		$this->check_rows( Settings_Registry::all() );
	}

	public function test_no_saved_key_is_missing() {
		$covered = array_unique( array_map( static fn( $id ) => explode( '.', (string) $id )[0], array_keys( Settings_Registry::all() ) ) );
		$this->assertSame( array(), array_values( array_diff( array_keys( wb_listora_get_default_settings() ), $covered, self::LEFT_OUT ) ) );
	}

	public function test_one_wrong_value_saves_nothing() {
		$before = get_option( 'wb_listora_settings' );
		$answer = $this->send( 'PUT', array( 'settings' => array( 'per_page' => 7, 'nope' => 1 ) ) );
		$this->assertSame( 400, $answer->get_status() );
		$answer = $this->send( 'PUT', array( 'settings' => array( 'per_page' => 7, 'low_credit_threshold' => 'many' ) ) );
		$this->assertSame( 400, $answer->get_status() );
		$answer = $this->send( 'PUT', array( 'settings' => array( 'per_page' => 7 ), 'dry_run' => true ) );
		$this->assertSame( 7, $answer->get_data()['changed']->per_page['new'] );
		$this->assertSame( $before, get_option( 'wb_listora_settings' ) );
	}

	public function test_a_secret_is_never_shown_and_its_mask_keeps_it() {
		$answer = $this->send( 'PUT', array( 'settings' => array( 'google_maps_key' => 'REAL-KEY' ), 'confirm' => true ) );
		$this->assertSame( 200, $answer->get_status() );
		$shown = $this->send( 'GET', array( 'search' => 'google_maps_key' ) )->get_data()['settings'][0]['value'];
		$this->assertStringNotContainsString( 'REAL-KEY', wp_json_encode( array( $answer->get_data(), $shown ) ) );
		$this->send( 'PUT', array( 'settings' => array( 'google_maps_key' => $shown ) ) );
		$this->assertSame( 'REAL-KEY', wb_listora_get_setting( 'google_maps_key' ) );
	}

	public function test_a_key_and_an_opening_need_a_yes() {
		update_option( 'wb_listora_settings', array( 'google_maps_key' => 'REAL-KEY' ) );
		update_option( 'wb_listora_app_password_login', 0 );
		wb_listora_get_setting( null, null, true );
		foreach ( array( array( 'google_maps_key' => 'OTHER' ), array( 'google_maps_key' => '' ), array( 'app_password_login' => true ) ) as $change ) {
			$id  = array_key_first( $change );
			$dry = $this->send( 'PUT', array( 'settings' => $change, 'dry_run' => true ) );
			$this->assertTrue( $dry->get_data()['changed']->{$id}['needs_confirm'] );
			$this->assertSame( 400, $this->send( 'PUT', array( 'settings' => $change + array( 'per_page' => 7 ) ) )->get_status() );
			$this->assertSame( 'REAL-KEY', get_option( 'wb_listora_settings' )['google_maps_key'] );
			$this->assertNotSame( 7, get_option( 'wb_listora_settings' )['per_page'] ?? 0 );
		}
		$needs = fn( $id, $value ) => isset( $this->send( 'PUT', array( 'settings' => array( $id => $value ), 'dry_run' => true ) )->get_data()['changed']->{$id}['needs_confirm'] );
		foreach ( array( 'moderation' => array( 'manual', 'auto_approve' ), 'captcha_provider' => array( 'recaptcha_v2', 'none' ), 'submission_roles' => array( array( 'editor' ), array( 'editor', 'subscriber' ) ), 'submission_who' => array( 'roles', 'any' ) ) as $id => $values ) {
			Settings_Registry::update( array( $id => $values[0] ), false, true );
			$this->assertTrue( $needs( $id, $values[1] ), $id );
			Settings_Registry::update( array( $id => $values[1] ), false, true );
			$this->assertFalse( $needs( $id, $values[0] ), $id );
		}
		$this->assertSame( 200, $this->send( 'PUT', array( 'settings' => array( 'google_maps_key' => '' ), 'confirm' => true ) )->get_status() );
		$this->assertSame( '', get_option( 'wb_listora_settings' )['google_maps_key'] );
		$this->send( 'PUT', array( 'settings' => array( 'app_password_login' => true ), 'confirm' => true ) );
		$this->assertSame( 200, $this->send( 'PUT', array( 'settings' => array( 'app_password_login' => false ) ) )->get_status(), 'Closing needs no yes.' );
	}

	public function test_the_app_reads_password_sign_in_from_the_auth_block() {
		add_filter( 'wb_listora_app_enabled', '__return_true' ); // The switch only counts while the app itself is on.
		add_filter( 'wp_is_application_passwords_available', '__return_true' ); // And on a secure connection; the test stack is plain http.
		foreach ( array( 0, 1 ) as $on ) {
			update_option( 'wb_listora_app_password_login', $on );
			$config = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data();
			$this->assertSame( array( (bool) $on, (bool) $on ), array( $config['auth']['password'] ?? null, $config['password_login'] ) );
			$this->assertSame( wp_is_application_passwords_available(), $config['auth']['app_passwords_available'], 'The approval screen in the browser stays open.' );
		}
	}

	public function test_only_an_administrator() {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'editor' ) ) ) as $user ) {
			wp_set_current_user( $user );
			$this->assertContains( $this->send( 'GET', array() )->get_status(), array( 401, 403 ) );
			$this->assertContains( $this->send( 'PUT', array( 'settings' => array( 'per_page' => 3 ) ) )->get_status(), array( 401, 403 ) );
		}
	}

	/**
	 * Every row: a new value is saved, no other setting moves, and the old value goes back.
	 */
	private function check_rows( array $rows ): void {
		$wrong = array();
		foreach ( $rows as $id => $row ) {
			if ( 'list' !== $row['type'] && 1 === count( $row['choices'] ?? array() ) ) {
				continue; // Nothing else to choose here.
			}
			$old = Settings_Registry::values( Settings_Registry::all() );
			$new = $this->other_value( $row, $old[ $id ] );
			$out = Settings_Registry::update( array( $id => $new ), false, true );
			if ( is_wp_error( $out ) ) {
				$wrong[] = $out->get_error_message();
				continue;
			}
			$now   = Settings_Registry::values( Settings_Registry::all() );
			$moved = array_keys( array_filter( $now, static fn( $value, $key ) => array_key_exists( $key, $old ) && $old[ $key ] !== $value, ARRAY_FILTER_USE_BOTH ) );
			$moved = 'submission_roles' === $id ? array_values( array_diff( $moved, array( 'submission_who' ) ) ) : $moved; // Roles only count when roles decide.
			if ( $moved !== array( $id ) || ( empty( $row['secret'] ) && $now[ $id ] !== $new ) ) {
				$wrong[] = $id . ' sent ' . wp_json_encode( $new ) . ' got ' . wp_json_encode( $now[ $id ] ) . ' moved ' . implode( ',', $moved );
			}
			$back = Settings_Registry::update( array( $id => $old[ $id ] ), false, true );
			if ( is_wp_error( $back ) || Settings_Registry::values( array( $id => $row ) )[ $id ] !== $old[ $id ] ) {
				$wrong[] = $id . ' does not go back';
			}
		}
		$this->assertSame( array(), $wrong );
	}

	private function other_value( array $row, $old ) {
		if ( 'list' === $row['type'] ) {
			return array( (string) array_key_first( $row['choices'] ) );
		}
		if ( isset( $row['choices'] ) ) {
			return (string) current( array_diff( array_map( 'strval', array_keys( $row['choices'] ) ), array( (string) $old ) ) );
		}
		switch ( $row['type'] ) {
			case 'boolean':
				return ! $old;
			case 'integer':
				return (int) $old < (int) ( $row['max'] ?? 1000 ) ? (int) $old + 1 : (int) $old - 1;
			case 'number':
				return (float) $old < (float) ( $row['max'] ?? 1000 ) ? (float) $old + 1 : (float) $old - 1;
			case 'page':
				return self::factory()->post->create( array( 'post_type' => 'page' ) );
			case 'email':
				return 'owner2@example.com';
			case 'url':
				return 'https://example.com/new';
			case 'color':
				return '#123abc';
			default:
				return 'New text';
		}
	}
}
