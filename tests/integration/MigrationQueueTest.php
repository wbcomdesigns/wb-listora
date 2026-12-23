<?php
/**
 * Competitor migrations run through the background import queue.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WP_UnitTestCase;

/**
 * @group listora
 */
class MigrationQueueTest extends WP_UnitTestCase {

	/**
	 * The migrator commits its own transaction, which ends the test's; remove what it indexed.
	 */
	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}listora_search_index WHERE title LIKE 'QA %'" );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type IN ( 'at_biz_dir', 'listora_listing' ) AND post_title LIKE 'QA %'" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%wb\_listora\_bg\_import\_%'" );
		$wpdb->query( 'COMMIT' );
		parent::tear_down();
	}

	public function test_queued_directorist_migration_imports_each_listing_once() {
		foreach ( array( 'QA Coffee Bar', 'QA Book Shop', 'QA Bike Repair' ) as $title ) {
			self::factory()->post->create( array( 'post_type' => 'at_biz_dir', 'post_title' => $title, 'post_status' => 'publish', 'post_content' => 'A test listing.' ) );
		}

		add_filter( 'wb_listora_bg_import_use_async', '__return_false' );
		$run_id = wb_listora_queue_migration_import( 'directorist', 3 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_false' );

		$this->assertIsString( $run_id );
		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertTrue( $progress['done'] );
		$this->assertSame( 3, $progress['imported'], implode( ' | ', $progress['messages'] ) );

		$listings = get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 'title' => 'QA Coffee Bar', 'fields' => 'ids' ) );
		$this->assertCount( 1, $listings );

		// A second run skips what is already migrated.
		add_filter( 'wb_listora_bg_import_use_async', '__return_false' );
		$again = wb_listora_get_import_progress( wb_listora_queue_migration_import( 'directorist', 3 ) );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_false' );
		$this->assertSame( 0, $again['imported'] );
		$this->assertSame( 3, $again['skipped'] );

		$this->assertWPError( wb_listora_queue_migration_import( 'no-such-plugin' ) );
	}

	public function test_the_api_starts_one_run_and_says_how_far_it_is() {
		self::factory()->post->create_many( 12, array( 'post_type' => 'at_biz_dir', 'post_title' => 'QA Shop', 'post_status' => 'publish' ) );
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$ask = static function ( string $method, string $path = '', array $params = array() ): array {
			$request = new \WP_REST_Request( $method, '/listora/v1/manage/migrations' . $path );
			$request->set_body_params( $params );
			$answer = rest_do_request( $request );
			return array( 'http' => $answer->get_status() ) + (array) $answer->get_data();
		};

		$dry = $ask( 'POST', '', array( 'source' => 'directorist', 'dry_run' => true ) );
		$this->assertTrue( $dry['dry_run'] );
		$this->assertArrayNotHasKey( 'run_id', $dry );

		$run = $ask( 'POST', '', array( 'source' => 'directorist' ) );
		$this->assertSame( array( 200, 'queued', 0, 12, false ), array( $run['http'], $run['status'], $run['processed'], $run['total'], $run['done'] ) );
		$this->assertSame( $run['run_id'], $ask( 'POST', '', array( 'source' => 'directorist' ) )['run_id'], 'A second start is the same run.' );

		for ( $i = 0; $i < 20 && ! $ask( 'GET', '/' . $run['run_id'] )['done']; $i++ ) {
			\WBListora\ImportExport\Background_Import::run_batch( $run['run_id'] );
			if ( 'finalizing' === $ask( 'GET', '/' . $run['run_id'] )['status'] ) {
				\WBListora\ImportExport\Background_Import::run_finalize( $run['run_id'] );
			}
		}
		$end = $ask( 'GET', '/' . $run['run_id'] );
		if ( function_exists( 'wp_get_ability' ) ) {
			$this->assertSame( $run['run_id'], ( (array) wp_get_ability( 'listora/get-migration' )->execute( array( 'run_id' => $run['run_id'] ) ) )['run_id'] );
		}
		$this->assertSame( array( true, 12, 100 ), array( $end['done'], $end['imported'] + $end['skipped'], $end['percent'] ) );
		$this->assertSame( 'queued', $ask( 'POST', '', array( 'source' => 'directorist' ) )['status'], 'A finished source can be moved again.' );
		$this->assertSame( 404, $ask( 'GET', '/unknown' )['http'] );
	}

	public function test_a_second_start_continues_a_run_whose_jobs_are_gone() {
		self::factory()->post->create_many( 120, array( 'post_type' => 'at_biz_dir', 'post_status' => 'publish', 'post_title' => 'QA Lost job' ) );
		$run  = wb_listora_queue_migration_import( 'directorist', 120 );
		$jobs = \WBListora\ImportExport\Background_Import::class;
		$jobs::run_batch( $run );
		$this->assertFalse( wb_listora_get_import_progress( $run )['done'] );

		foreach ( array( $jobs::HOOK_BATCH, $jobs::HOOK_FINALIZE, $jobs::HOOK_WATCH ) as $hook ) { // What deactivating the plugin does.
			as_unschedule_all_actions( $hook );
			$this->assertFalse( as_has_scheduled_action( $hook ) );
		}
		$option = $jobs::STATE_PREFIX . $run;
		update_option( $option, array( 'active_at' => 1 ) + get_option( $option ) );

		$this->assertSame( $run, wb_listora_queue_migration_import( 'directorist', 120 ) );
		$this->assertTrue( as_has_scheduled_action( $jobs::HOOK_BATCH, array( $run ) ) );
		$this->assertTrue( as_has_scheduled_action( $jobs::HOOK_WATCH, array( $run ) ) );

		for ( $i = 0; $i < 20 && ! wb_listora_get_import_progress( $run )['done']; $i++ ) {
			$jobs::run_batch( $run );
			if ( 'finalizing' === wb_listora_get_import_progress( $run )['status'] ) {
				$jobs::run_finalize( $run );
			}
		}
		$this->assertSame( 120, wb_listora_get_import_progress( $run )['imported'] );
		$this->assertCount( 120, get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 'title' => 'QA Lost job', 'fields' => 'ids', 'numberposts' => -1 ) ) );
	}
}
