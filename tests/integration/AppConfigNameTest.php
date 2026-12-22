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
}
