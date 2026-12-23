<?php
/**
 * On a network, a site's administrator does not change or use people of another site.
 *
 * Needs a network: WP_MULTISITE=1 vendor/bin/phpunit --filter OtherSitePeopleTest
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class OtherSitePeopleTest extends WP_UnitTestCase {

	public function test_people_of_another_site_are_left_alone() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_MULTISITE=1.' );
		}
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$member = self::factory()->user->create();
		$other  = self::factory()->user->create();
		remove_user_from_blog( $other, get_current_blog_id() );
		wp_set_current_user( $admin );

		$suspend = static fn( $id ) => rest_do_request( new WP_REST_Request( 'POST', "/listora/v1/members/{$id}/suspension" ) )->get_status();
		$this->assertSame( array( 200, 403 ), array( $suspend( $member ), $suspend( $other ) ) );
		$this->assertFalse( \WBListora\Core\Member_Suspension::is_suspended( $other ) );

		$demo = new WP_REST_Request( 'POST', '/listora/v1/manage/demo' );
		$demo->set_param( 'people', array( $other ) );
		$this->assertSame( 400, rest_do_request( $demo )->get_status() );

		grant_super_admin( $admin );
		$this->assertSame( 200, $suspend( $other ), 'A network administrator may.' );
	}
}
