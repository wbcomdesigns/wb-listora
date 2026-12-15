<?php
/**
 * On a Free-only site the credit settings, which would do nothing, are not offered, and saving keeps them.
 *
 * @package WBListora\Tests
 */

use WBListora\Admin\Credits_Settings_Tab;
use WBListora\Admin\Settings_Page;

/**
 * @group listora
 */
class CreditsSettingsFreeOnlyTest extends WP_UnitTestCase {

	public function tear_down() {
		delete_option( 'wb_listora_settings' );
		parent::tear_down();
	}

	public function test_free_only_shows_the_pro_note_and_keeps_the_limits() {
		$this->assertFalse( wb_listora_is_pro_active() );
		ob_start();
		Credits_Settings_Tab::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Credits work with Listora Pro', $html );
		$this->assertStringNotContainsString( 'listora_default_listing_credit_cost', $html );
		$this->assertStringNotContainsString( 'webhooks/payment', $html );
		$this->assertStringContainsString( 'data-listora-subtab="limits"', $html ); // Listing limits per role are Free.
		$this->assertStringNotContainsString( 'Allow with credit cost', $html ); // Without Pro the cap holds.
		$this->assertStringContainsString( 'name="wb_listora_overflow_credit_cost"', $html ); // Kept, so a save does not clear it.
	}

	public function test_saving_without_the_hidden_field_keeps_the_stored_cost() {
		update_option( 'wb_listora_settings', array( 'default_renewal_credit_cost' => 7 ) );
		$saved = Settings_Page::sanitize( array( 'per_page' => 12 ) );
		$this->assertEquals( 7, $saved['default_renewal_credit_cost'] );
	}
}
