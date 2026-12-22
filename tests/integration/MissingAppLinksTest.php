<?php
/**
 * The owner is told which links the app has nothing for, only while the app is on.
 *
 * @package WBListora\Tests
 */

use WBListora\Admin\Advanced_Settings_Tab;

/**
 * @group listora
 * @group settings
 */
class MissingAppLinksTest extends WP_UnitTestCase {

	private function app( bool $on ): void {
		add_filter(
			'wb_listora_app_config',
			static function ( $data ) use ( $on ) {
				$data['app_enabled'] = $on;
				return $data;
			}
		);
	}

	private function screen(): string {
		ob_start();
		Advanced_Settings_Tab::render();
		return (string) ob_get_clean();
	}

	public function test_nothing_is_said_while_the_app_is_off() {
		$this->app( false );
		$this->assertNull( Advanced_Settings_Tab::missing_app_links() );
		$this->assertStringNotContainsString( 'The app is on for this site', $this->screen() );
	}

	public function test_each_empty_field_is_named_until_it_is_filled() {
		$this->app( true );
		$fields = array( 'app-terms', 'app-guidelines', 'app-abuse-contact' );
		$this->assertSame( $fields, array_keys( Advanced_Settings_Tab::missing_app_links() ) );
		$html = $this->screen();
		foreach ( $fields as $id ) {
			$this->assertStringContainsString( 'href="#' . $id . '"', $html );
			$this->assertStringContainsString( '<tr id="' . $id . '"', $html );
		}
		$this->assertStringNotContainsString( get_option( 'admin_email' ), $html );

		// A draft page gives the app no link, so it still counts as empty.
		$draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		update_option( 'wb_listora_settings', array( 'legal_terms_page_id' => $draft, 'legal_community_guidelines_url' => 'https://example.com/rules' ) );
		$this->assertSame( array( 'app-terms', 'app-abuse-contact' ), array_keys( Advanced_Settings_Tab::missing_app_links() ) );

		wp_publish_post( $draft );
		update_option( 'wb_listora_settings', array( 'legal_terms_page_id' => $draft, 'legal_community_guidelines_url' => 'https://example.com/rules', 'legal_abuse_contact_email' => 'abuse@example.com' ) );
		$this->assertSame( array(), Advanced_Settings_Tab::missing_app_links() );
		$this->assertStringNotContainsString( 'The app is on for this site', $this->screen() );
	}
}
