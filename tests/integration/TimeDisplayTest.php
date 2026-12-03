<?php
/**
 * Moments are stored in UTC and shown in the display timezone; typed dates and
 * clock times are shown as typed.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class TimeDisplayTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Kolkata' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
	}

	public function tear_down() {
		// The conversion commits its own transaction, which also commits this test's writes.
		update_option( 'timezone_string', '' );
		update_option( 'date_format', 'F j, Y' );
		update_option( 'time_format', 'g:i a' );
		delete_option( 'wb_listora_featured_until_utc' );
		delete_metadata( 'post', 0, '_listora_featured_until', '', true );
		parent::tear_down();
	}

	public function test_a_moment_moves_with_the_display_timezone_and_typed_values_do_not() {
		$this->assertSame( '2026-12-04 01:30', wb_listora_date_label( '2026-12-03 20:00:00', '', 'Y-m-d H:i' ) );

		$far = static function () {
			return new DateTimeZone( 'America/New_York' );
		};
		add_filter( 'wb_listora_display_timezone', $far );
		$this->assertSame( '2026-12-03 15:00', wb_listora_date_label( '2026-12-03 20:00:00', '', 'Y-m-d H:i' ) );
		$this->assertSame( '2026-12-03', wb_listora_wall_date( '2026-12-03' ) );
		$this->assertSame( '09:00', wb_listora_wall_date( '09:00', 'H:i' ) );
		$this->assertSame( '2026-12-03 19:30', wb_listora_wall_date( '2026-12-03T19:30', 'Y-m-d H:i' ) );
		$this->assertSame( '', wb_listora_wall_date( '' ) );
		remove_filter( 'wb_listora_display_timezone', $far );
	}

	public function test_featured_until_is_a_real_moment_and_old_values_are_converted_once() {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		\WBListora\Core\Featured::feature_listing( $id, 7 );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, \WBListora\Core\Featured::get_featured_until( $id ), 5 );
		$this->assertTrue( \WBListora\Core\Featured::is_featured( $id ) );

		$real = time() + DAY_IN_SECONDS;
		update_post_meta( $id, '_listora_featured_until', $real + 19800 ); // As 2.1.2 wrote it in Kolkata.
		delete_option( 'wb_listora_featured_until_utc' );
		\WBListora\DB\Migrator::migrate_1_9_1_24();
		$this->assertSame( $real, \WBListora\Core\Featured::get_featured_until( $id ) );
		\WBListora\DB\Migrator::migrate_1_9_1_24();
		$this->assertSame( $real, \WBListora\Core\Featured::get_featured_until( $id ), 'A repeated run takes nothing more off.' );
	}

	public function test_a_failed_conversion_changes_nothing_and_is_not_marked_done() {
		global $wpdb;
		$id   = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		$real = time() + DAY_IN_SECONDS;
		update_post_meta( $id, '_listora_featured_until', $real + 19800 );
		delete_option( 'wb_listora_featured_until_utc' );

		$break = static function ( $sql ) use ( $wpdb ) {
			return 0 === strpos( $sql, "UPDATE `{$wpdb->postmeta}`" ) ? 'UPDATE listora_no_such_table SET a = 1' : $sql;
		};
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors();
		$this->assertFalse( \WBListora\DB\Migrator::migrate_1_9_1_24() );
		$wpdb->suppress_errors( $quiet );
		remove_filter( 'query', $break );

		wp_cache_flush();
		$this->assertSame( $real + 19800, (int) get_post_meta( $id, '_listora_featured_until', true ) );
		$this->assertFalse( get_option( 'wb_listora_featured_until_utc' ) );
		$this->assertTrue( \WBListora\DB\Migrator::migrate_1_9_1_24() );
		wp_cache_flush();
		$this->assertSame( $real, (int) get_post_meta( $id, '_listora_featured_until', true ) );
	}

	public function test_the_rolling_listing_limit_counts_from_utc() {
		$source = file_get_contents( WB_LISTORA_PLUGIN_DIR . 'includes/core/class-listing-limits.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
		$this->assertStringContainsString( 'post_date_gmt >= %s', $source );
	}
}
