<?php
/**
 * A new listing address rebuilds the links on the next load.
 *
 * @package WBListora
 */

/**
 * @group listora
 */
class ListingAddressChangeTest extends WP_UnitTestCase {

	public function test_only_a_changed_address_asks_for_a_rebuild() {
		update_option( 'wb_listora_settings', array( 'listing_slug' => 'listing' ) );
		delete_transient( 'wb_listora_flush_rewrites_pending' );
		\WBListora\Admin\Settings_Page::sanitize( array( 'listing_slug' => 'listing' ) );
		$this->assertFalse( get_transient( 'wb_listora_flush_rewrites_pending' ) );
		\WBListora\Admin\Settings_Page::sanitize( array( 'listing_slug' => 'company' ) );
		$this->assertNotFalse( get_transient( 'wb_listora_flush_rewrites_pending' ) );
	}
}
