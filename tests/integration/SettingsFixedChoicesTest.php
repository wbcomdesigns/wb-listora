<?php
/**
 * A setting with a fixed set of values only ever holds one of them, whichever entry point saved it.
 *
 * @package WBListora\Tests
 */

use WBListora\Admin\Settings_Page;

/**
 * @group listora
 */
class SettingsFixedChoicesTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'wb_listora_settings' );
		parent::tear_down();
	}

	public function test_a_value_outside_the_choices_falls_back_to_the_default() {
		$saved = Settings_Page::sanitize(
			array(
				'moderation'                 => 'banana',
				'distance_unit'              => 'parsecs',
				'map_provider'               => 'nope',
				'unverified_listings_action' => 'burn',
			)
		);

		$this->assertSame( 'manual', $saved['moderation'] );
		$this->assertSame( 'km', $saved['distance_unit'] );
		$this->assertSame( 'osm', $saved['map_provider'] );
		$this->assertSame( 'trash', $saved['unverified_listings_action'] );
	}

	public function test_a_listed_value_is_kept_and_a_list_is_refused() {
		$saved = Settings_Page::sanitize(
			array(
				'moderation'    => 'auto_approve',
				'distance_unit' => array( 'km' ),
			)
		);

		$this->assertSame( 'auto_approve', $saved['moderation'] );
		$this->assertSame( 'km', $saved['distance_unit'] );
	}
}
