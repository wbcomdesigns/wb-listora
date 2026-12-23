<?php
/**
 * A new address rebuilds the links on the next load.
 *
 * @package WBListora
 */

/**
 * @group listora
 */
class ListingAddressChangeTest extends WP_UnitTestCase {

	/** Whether these settings, saved through the settings API, ask for a rebuild. */
	private function asks( array $settings, bool $dry_run = false ): bool {
		delete_transient( 'wb_listora_flush_rewrites_pending' );
		if ( $dry_run ) {
			\WBListora\Core\Settings_Registry::update( $settings, true );
		} else {
			update_option( 'wb_listora_settings', \WBListora\Admin\Settings_Page::sanitize( $settings ) );
		}
		return false !== get_transient( 'wb_listora_flush_rewrites_pending' );
	}

	public function test_only_a_changed_address_asks_for_a_rebuild() {
		foreach ( array( 'listing_slug', 'category_slug', 'tag_slug', 'location_slug', 'feature_slug' ) as $key ) {
			delete_option( 'wb_listora_settings' );
			$this->assertFalse( $this->asks( array( 'per_page' => 11 ) ), 'First save, no address.' );
			update_option( 'wb_listora_settings', array( 'per_page' => 12 ) );
			$this->assertFalse( $this->asks( array( 'per_page' => 13 ) ), 'The address was never stored.' );
			$this->assertTrue( $this->asks( array( $key => 'new-place' ) ), $key );
			$this->assertFalse( $this->asks( array( $key => 'new-place' ) ), "$key sent again" );
		}
		$this->assertFalse( $this->asks( array( 'listing_slug' => 'other' ), true ), 'A dry run saves nothing.' );
	}

	public function test_a_full_reset_asks_only_when_an_address_was_changed() {
		foreach ( array( 'per_page' => false, 'category_slug' => true ) as $key => $expected ) {
			update_option( 'wb_listora_settings', array( $key => 'per_page' === $key ? 9 : 'new-place' ) );
			delete_transient( 'wb_listora_flush_rewrites_pending' );
			delete_option( 'wb_listora_settings' );
			$this->assertSame( $expected, false !== get_transient( 'wb_listora_flush_rewrites_pending' ), $key );
		}
	}
}
