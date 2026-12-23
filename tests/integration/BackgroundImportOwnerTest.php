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
		$dir    = wp_upload_dir()['basedir'] . '/wb-listora-import/src-*';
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

	/**
	 * Serve every picture; the given callback sees each request first.
	 */
	private function serve_pictures( callable $on_request ): callable {
		$serve = static function ( $pre, $args, $url ) use ( $on_request ) {
			if ( empty( $args['filename'] ) ) {
				return new WP_Error( 'no_loopback' ); // The queue starting itself.
			}
			$on_request( $url, $args );
			file_put_contents( $args['filename'], base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAAEklEQVR4nGP4z8CAFWEXHbQSACj/P8Fu7N9hAAAAAElFTkSuQmCC' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'filename' => $args['filename'],
			);
		};
		add_filter( 'pre_http_request', $serve, 10, 3 );
		return $serve;
	}

	private function queue_with_pictures( int $rows, string $title ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$csv = "title,image,gallery\n";
		for ( $i = 1; $i <= $rows; $i++ ) {
			$csv .= "$title $i,https://example.com/main-$i.png,https://example.com/a-$i.png|https://example.com/b-$i.png\n";
		}
		$file = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, '', array( 'title', 'image_url', 'gallery' ), $rows );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		return $run_id;
	}

	/** Run a chunk the way a killed process leaves it: no handler gets to run. */
	private function run_and_kill( string $run_id ): void {
		$option = Background_Import::STATE_PREFIX . $run_id;
		update_option( $option, array( 'status' => 'running', 'working' => true ) + get_option( $option ) );
		try {
			( new ReflectionMethod( Background_Import::class, 'process_unit' ) )->invoke( null, $run_id, get_option( $option ) );
			$this->fail( 'The process was not cut off.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}
	}

	/** Let the time without progress pass. */
	private function wait_for_watch( string $run_id ): void {
		foreach ( array( '', Background_Import::ROWS_SUFFIX ) as $suffix ) {
			$option = Background_Import::STATE_PREFIX . $run_id . $suffix;
			$value  = get_option( $option );
			if ( $value ) {
				update_option( $option, array( 'active_at' => time() - Background_Import::WATCH_AFTER ) + $value );
			}
		}
	}

	public function test_a_killed_import_continues_and_creates_no_listing_twice() {
		$killed = false;
		$limits = array();
		$serve  = $this->serve_pictures(
			static function ( $url, $args ) use ( &$killed, &$limits ) {
				$limits[ basename( $url ) ] = $args['timeout'];
				if ( ! $killed && str_ends_with( $url, 'b-7.png' ) ) {
					$killed = true;
					throw new \RuntimeException( 'killed' );
				}
			}
		);
		$run_id = $this->queue_with_pictures( 12, 'QA Killed' );
		$this->run_and_kill( $run_id );

		Background_Import::watch( $run_id );
		$this->assertSame( 0, wb_listora_get_import_progress( $run_id )['processed'], 'Still moving a moment ago: left alone.' );
		$this->wait_for_watch( $run_id );
		Background_Import::watch( $run_id );
		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertSame( array( 'queued', 7, 7 ), array( $progress['status'], $progress['processed'], $progress['imported'] ) );
		$this->assertStringContainsString( 'interrupted', implode( ' ', $progress['messages'] ) );

		for ( $i = 0; $i < 5 && ! $progress['done']; $i++ ) {
			Background_Import::run_batch( $run_id );
			Background_Import::run_finalize( $run_id );
			$progress = wb_listora_get_import_progress( $run_id );
		}
		remove_filter( 'pre_http_request', $serve, 10 );

		$this->assertSame( array( 'done', 12, 12, 0 ), array( $progress['status'], $progress['processed'], $progress['imported'], $progress['skipped'] ) );
		$ids = get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 's' => 'QA Killed', 'numberposts' => -1, 'fields' => 'ids' ) );
		$this->assertCount( 12, $ids );
		foreach ( $ids as $id ) {
			$this->assertTrue( has_post_thumbnail( $id ), get_the_title( $id ) );
			$this->assertCount( 2, (array) \WBListora\Core\Meta_Handler::get_value( $id, 'gallery' ), get_the_title( $id ) );
		}
		$this->assertSame( 15, $limits['a-1.png'], 'A slow gallery picture gives up after 15 seconds.' );
		$this->assertFalse( get_option( Background_Import::STATE_PREFIX . $run_id . Background_Import::ROWS_SUFFIX ) );
	}

	public function test_an_import_killed_three_times_at_one_row_fails_with_a_message() {
		$run_id = $this->queue_with_pictures( 2, 'QA Stuck' );
		$option = Background_Import::STATE_PREFIX . $run_id;
		for ( $i = 0; $i < 3; $i++ ) {
			update_option( $option, array( 'status' => 'running', 'working' => true, 'active_at' => 1 ) + get_option( $option ) );
			Background_Import::watch( $run_id );
		}
		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertSame( 'failed', $progress['status'] );
		$this->assertStringContainsString( 'at row 1.', end( $progress['messages'] ) );
		$this->assertStringNotContainsString( 'remove', end( $progress['messages'] ), 'Nothing is done yet.' );
	}

	public function test_the_message_names_the_exact_row_also_after_skipped_rows() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$file = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, "title,description\nQA Exact,a\n,no title\nQA Exact,a\nQA Killer,b\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, '', array( 'title', 'description' ), 4 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );

		// The process dies while row 4 is created: only what was saved by then is left.
		$names = array( Background_Import::STATE_PREFIX . $run_id, Background_Import::STATE_PREFIX . $run_id . Background_Import::ROWS_SUFFIX );
		$left  = null;
		$die   = static function ( $data ) use ( $names, &$left ) {
			if ( 'QA Killer' === $data['post_title'] ) {
				$left = array_map( 'get_option', $names );
				throw new \RuntimeException( 'killed' );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $die );
		for ( $i = 0; $i < 8 && ! wb_listora_get_import_progress( $run_id )['done']; $i++ ) {
			update_option( $names[0], array( 'status' => 'running', 'working' => true ) + get_option( $names[0] ) );
			( new ReflectionMethod( Background_Import::class, 'process_unit' ) )->invoke( null, $run_id, get_option( $names[0] ) );
			foreach ( $names as $n => $name ) {
				$left[ $n ] ? update_option( $name, $left[ $n ] ) : delete_option( $name );
			}
			$this->wait_for_watch( $run_id );
			Background_Import::watch( $run_id );
		}
		remove_filter( 'wp_insert_post_data', $die );

		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertSame( array( 'failed', 3, 1, 2 ), array( $progress['status'], $progress['processed'], $progress['imported'], $progress['skipped'] ) );
		$this->assertStringContainsString( 'at row 4.', end( $progress['messages'] ) );
		$this->assertStringContainsString( 'The first 3 rows are done', end( $progress['messages'] ) );
		$this->assertCount( 1, get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 'title' => 'QA Exact' ) ) );
	}

	public function test_the_import_folder_is_closed_to_the_web() {
		$this->queue_with_pictures( 1, 'QA Closed' );
		$dir = wp_upload_dir()['basedir'] . '/wb-listora-import/';
		$this->assertStringContainsString( 'denied', (string) file_get_contents( $dir . '.htaccess' ) );
		$this->assertFileExists( $dir . 'index.html' );
	}

	public function test_an_import_only_waiting_for_its_turn_uses_no_attempt() {
		$run_id = $this->queue_with_pictures( 2, 'QA Waiting' );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->wait_for_watch( $run_id );
			Background_Import::watch( $run_id );
		}
		$this->assertSame( 'queued', wb_listora_get_import_progress( $run_id )['status'] );
	}

	public function test_pictures_that_kill_twice_are_left_out_but_the_required_fields_are_checked() {
		$serve  = $this->serve_pictures(
			static function ( $url ) {
				if ( str_ends_with( $url, 'a-1.png' ) ) {
					throw new \RuntimeException( 'killed' );
				}
			}
		);
		$run_id = $this->queue_with_pictures( 2, 'QA Twice' );
		$option = Background_Import::STATE_PREFIX . $run_id;
		\WBListora\Core\Listing_Type_Registry::instance()->register(
			'qa-needs-phone',
			new \WBListora\Core\Listing_Type( 'qa-needs-phone', array( 'name' => 'Needs phone' ), array( array( 'key' => 'main', 'fields' => array( array( 'key' => 'phone', 'label' => 'Phone', 'type' => 'phone', 'required' => true ) ) ) ) )
		);
		update_option( $option, array( 'type_slug' => 'qa-needs-phone' ) + get_option( $option ) );
		$this->run_and_kill( $run_id );
		$this->run_and_kill( $run_id );
		( new ReflectionMethod( Background_Import::class, 'process_unit' ) )->invoke( null, $run_id, get_option( $option ) );
		remove_filter( 'pre_http_request', $serve, 10 );

		$this->assertSame( 2, wb_listora_get_import_progress( $run_id )['imported'] );
		$ids = get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 's' => 'QA Twice', 'numberposts' => -1, 'fields' => 'ids' ) );
		$this->assertCount( 2, $ids );
		$this->assertSame( array( 'draft', 'draft' ), array_map( 'get_post_status', $ids ), 'A listing without its required fields is not published.' );
	}
}
