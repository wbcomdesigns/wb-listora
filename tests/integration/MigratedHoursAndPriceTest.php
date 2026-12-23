<?php
/**
 * Directorist hours Listora cannot read are kept and reported, and the price comes along.
 *
 * @package WBListora\Tests
 */

use WBListora\ImportExport\Directorist_Migrator;

/**
 * @group listora
 * @group import
 */
class MigratedHoursAndPriceTest extends WP_UnitTestCase {

	public function test_unreadable_hours_are_kept_and_told() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$source = self::factory()->post->create( array( 'post_type' => 'at_biz_dir', 'post_status' => 'publish', 'post_title' => 'Old Shop' ) );
		update_post_meta( $source, '_bdbh', 'Mon to Fri, nine to five' );
		update_post_meta( $source, '_price', '25' );
		$told = 0;
		add_action(
			'wb_listora_migrated_hours_unreadable',
			static function () use ( &$told ) {
				++$told;
			}
		);

		( new Directorist_Migrator() )->migrate_all();

		$ids = get_posts( array( 'post_type' => 'listora_listing', 'title' => 'Old Shop', 'post_status' => 'any', 'fields' => 'ids' ) );
		$this->assertCount( 1, $ids );
		$this->assertSame( 1, $told );
		$this->assertSame( 'Mon to Fri, nine to five', get_post_meta( $ids[0], '_listora_migrated_hours_raw', true ) );
		$this->assertSame( '', get_post_meta( $ids[0], '_listora_business_hours', true ) );
		$price = get_post_meta( $ids[0], '_listora_price', true );
		$this->assertEquals( 25, is_array( $price ) ? $price['amount'] : $price );
	}
}
