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
}
