<?php
/**
 * The app's sign-in names the site by its title, from the public app-config payload.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 * @group settings
 */
class AppConfigNameTest extends WP_UnitTestCase {

	private function app_name(): string {
		return rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data()['branding']['app_name'];
	}

	public function test_the_site_title_is_sent_as_plain_text() {
		update_option( 'blogname', "Tom & Jerry's Club" );
		$this->assertSame( "Tom & Jerry's Club", $this->app_name() );
	}

	public function test_a_site_without_a_title_sends_an_empty_name() {
		update_option( 'blogname', '' );
		$this->assertSame( '', $this->app_name() );
	}

	public function test_the_themes_logo_is_sent_until_the_owner_sets_one_for_the_app() {
		$logo_url = static fn() => rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data()['branding']['logo_url'];
		$this->assertSame( '', $logo_url() );

		$logo = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg' );
		set_theme_mod( 'custom_logo', $logo );
		$this->assertNotEmpty( $logo_url() );
		$this->assertSame( wp_get_attachment_image_url( $logo, 'medium' ), $logo_url() );
	}

	public function test_the_site_icon_and_light_and_dark_logos_are_sent() {
		$branding = static fn() => rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data()['branding'];
		$logo     = self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$dark     = self::factory()->attachment->create_object( 'logo-dark.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$icon     = static fn() => 'https://example.test/icon-512.png';
		add_filter( 'get_site_icon_url', $icon );
		set_theme_mod( 'custom_logo', $logo );
		set_theme_mod( 'reign_dark_mode_logo', $dark );

		$sent = $branding();
		$this->assertSame( 'https://example.test/icon-512.png', $sent['site_icon_url'] );
		$this->assertSame( wp_get_attachment_url( $logo ), $sent['logo_light_url'] );
		$this->assertSame( wp_get_attachment_url( $dark ), $sent['logo_dark_url'], 'Reign stores its dark logo as an attachment id.' );

		$other = static fn() => 'https://example.test/other-theme-dark.png';
		add_filter( 'wb_listora_app_dark_logo_url', $other );
		$sent = $branding();
		remove_filter( 'wb_listora_app_dark_logo_url', $other );
		remove_filter( 'get_site_icon_url', $icon );
		$this->assertSame( 'https://example.test/other-theme-dark.png', $sent['logo_dark_url'] );
	}

	public function test_the_owners_own_logo_is_the_light_logo_with_no_dark_logo() {
		set_theme_mod( 'custom_logo', self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) ) );
		set_theme_mod( 'reign_dark_mode_logo', 'https://example.test/reign-dark.png' );
		// Pro's White Label merges its logo through this filter.
		$own = static function ( array $data ): array {
			$data['branding']['logo_url'] = 'https://example.test/own-logo.png';
			return $data;
		};
		add_filter( 'wb_listora_app_config', $own );

		$sent = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data()['branding'];
		remove_filter( 'wb_listora_app_config', $own );
		$this->assertSame( 'https://example.test/own-logo.png', $sent['logo_light_url'] );
		$this->assertSame( '', $sent['logo_dark_url'] );
	}
}
