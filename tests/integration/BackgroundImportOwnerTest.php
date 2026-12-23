<?php
/**
 * Background import batches run as the member who started the import.
 *
 * @package WBListora\Tests
 */

use WBListora\ImportExport\Background_Import;

/**
 * @group listora
 * @group import
 */
class BackgroundImportOwnerTest extends WP_UnitTestCase {

	public function test_a_batch_run_by_cron_keeps_the_importers_authorship() {
		$owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $owner );

		$file = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, "title\nQA Owned Import One\nQA Owned Import Two\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, '', array( 0 => 'title' ), 2 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$this->assertIsString( $run_id );

		wp_set_current_user( 0 ); // Action Scheduler / WP-Cron.
		for ( $i = 0; $i < 5 && ! wb_listora_get_import_progress( $run_id )['done']; $i++ ) {
			Background_Import::run_batch( $run_id );
		}

		$this->assertSame( 0, get_current_user_id(), 'The runner\'s user is restored.' );
		$ids = get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 's' => 'QA Owned Import', 'fields' => 'ids' ) );
		$this->assertNotEmpty( $ids );
		foreach ( $ids as $id ) {
			$this->assertSame( $owner, (int) get_post_field( 'post_author', $id ) );
		}
	}

	public function test_a_row_that_breaks_does_not_repeat_the_rows_before_it() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$file = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, "title\nQA Chunk One\nQA Chunk Two\nQA Chunk Broken\nQA Chunk Four\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$break = static function ( $data ) {
			if ( 'QA Chunk Broken' === $data['post_title'] ) {
				throw new \RuntimeException( 'broken row' );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $break );
		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, '', array( 0 => 'title' ), 4 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		for ( $i = 0; $i < 5 && ! wb_listora_get_import_progress( $run_id )['done']; $i++ ) {
			try {
				Background_Import::run_batch( $run_id );
			} catch ( \RuntimeException $e ) {
				continue; // What Action Scheduler does before the retry.
			}
		}
		remove_filter( 'wp_insert_post_data', $break );

		$titles = wp_list_pluck( get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 's' => 'QA Chunk', 'numberposts' => -1 ) ), 'post_title' );
		sort( $titles );
		$this->assertSame( array( 'QA Chunk Four', 'QA Chunk One', 'QA Chunk Two' ), $titles );
	}

	public function test_a_failed_run_leaves_no_source_file_in_uploads() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$dir    = wp_upload_dir()['basedir'] . '/wb-listora-import/*';
		$before = (array) glob( $dir );
		$file   = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, "title\nQA Gone\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, '', array( 0 => 'title' ), 1 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$this->assertCount( count( $before ) + 1, (array) glob( $dir ) );

		( new ReflectionMethod( Background_Import::class, 'mark_failed' ) )->invoke( null, $run_id );
		$this->assertSame( $before, (array) glob( $dir ) );
	}
}
