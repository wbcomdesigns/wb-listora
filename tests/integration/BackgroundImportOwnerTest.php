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

	public function test_the_file_of_a_failed_run_goes_after_a_day() {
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
		$kept = get_option( Background_Import::STATE_PREFIX . $run_id )['source'];
		$this->assertStringContainsString( '/failed-src-', $kept );
		Background_Import::expire( $run_id );
		$this->assertFileExists( $kept, 'Kept for a day.' );

		$this->a_day_later( $run_id );
		$this->assertFalse( wb_listora_get_import_progress( $run_id )['can_continue'] );
		do_action( Background_Import::HOOK_EXPIRE, $run_id ); // Through the queued hook, so the listener is proven wired.
		$this->assertFileDoesNotExist( $kept );
		$gone = Background_Import::continue_run( $run_id );
		$this->assertSame( array( 'listora_import_file_gone', 410 ), array( $gone->get_error_code(), $gone->get_error_data()['status'] ) );
	}

	/** Move the failure a day back. */
	private function a_day_later( string $run_id ): void {
		$option = Background_Import::STATE_PREFIX . $run_id;
		$state  = get_option( $option );
		touch( $state['source'], time() - DAY_IN_SECONDS - 1 );
		update_option( $option, array( 'failed_at' => time() - DAY_IN_SECONDS - 1 ) + $state );
	}

	public function test_the_next_import_deletes_only_failed_files_older_than_a_day() {
		$old = $this->queue_with_pictures( 1, 'QA Old' );
		$new = $this->queue_with_pictures( 1, 'QA New' );
		foreach ( array( $old, $new ) as $run_id ) {
			( new ReflectionMethod( Background_Import::class, 'mark_failed' ) )->invoke( null, $run_id );
		}
		$working = get_option( Background_Import::STATE_PREFIX . $this->queue_with_pictures( 1, 'QA Long' ) )['source'];
		touch( $working, time() - 2 * DAY_IN_SECONDS ); // A long import still reads its file.
		$this->a_day_later( $old );
		$this->queue_with_pictures( 1, 'QA Next' );

		$source = static fn( $run_id ) => get_option( Background_Import::STATE_PREFIX . $run_id )['source'];
		$this->assertFileDoesNotExist( $source( $old ) );
		$this->assertFileExists( $source( $new ) );
		$this->assertFileExists( $working );
	}

	public function test_the_screen_finds_the_newest_import_that_runs_or_can_be_continued() {
		$set = static function ( $run_id, $change ) {
			update_option( Background_Import::STATE_PREFIX . $run_id, $change + get_option( Background_Import::STATE_PREFIX . $run_id ) );
		};
		$this->assertSame( '', Background_Import::open_file_run() );
		$failed = $this->queue_with_pictures( 2, 'QA Found' );
		( new ReflectionMethod( Background_Import::class, 'mark_failed' ) )->invoke( null, $failed );
		$running = $this->queue_with_pictures( 2, 'QA Runs' );
		update_option( Background_Import::STATE_PREFIX . $running . Background_Import::ROWS_SUFFIX, array( 'cursor' => 0 ) );
		$this->assertSame( $running, Background_Import::open_file_run() );

		$set( $running, array( 'kind' => 'migration' ) );
		$this->assertSame( $failed, Background_Import::open_file_run(), 'Only file imports.' );
		$set( $running, array( 'kind' => 'csv', 'status' => 'done' ) );
		$this->assertSame( $failed, Background_Import::open_file_run(), 'A finished one is not open.' );
		$set( $running, array( 'status' => 'running', 'active_at' => time() - DAY_IN_SECONDS - 1 ) );
		$this->assertSame( $failed, Background_Import::open_file_run(), 'Nothing moved in it for a day.' );
		$this->a_day_later( $failed );
		$this->assertSame( '', Background_Import::open_file_run(), 'Its file is no longer kept.' );
	}

	public function test_continue_leaves_out_one_row_and_makes_no_listing_twice() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$file = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, "title\nQA Go One\nQA Go Two\nQA Go Killer\nQA Go Four\nQA Go Five\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, '', array( 'title' ), 5 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$option = Background_Import::STATE_PREFIX . $run_id;
		$post   = static function () use ( $run_id ) {
			return rest_do_request( new WP_REST_Request( 'POST', '/listora/v1/import/progress/' . $run_id ) );
		};
		$this->assertSame( 409, $post()->get_status(), 'It is not failed.' );

		// What three killed processes leave: rows 1 and 2 done, stopped at row 3.
		$dead = false;
		$die  = static function ( $data ) use ( &$dead ) {
			$dead = $dead || 'QA Go Killer' === $data['post_title'];
			if ( $dead ) { // A dead process makes no later row either.
				throw new \Error( 'killed' );
			}
			return $data;
		};
		$cut  = static function ( $value, $name ) use ( $option ) {
			return $option . Background_Import::ROWS_SUFFIX === $name && $value['cursor'] > 2 ? get_option( $name ) : $value;
		};
		add_filter( 'wp_insert_post_data', $die );
		add_filter( 'pre_update_option', $cut, 10, 2 );
		( new ReflectionMethod( Background_Import::class, 'process_unit' ) )->invoke( null, $run_id, get_option( $option ) );
		remove_filter( 'pre_update_option', $cut, 10 );
		remove_filter( 'wp_insert_post_data', $die );
		for ( $i = 0; $i < 3; $i++ ) {
			( new ReflectionMethod( Background_Import::class, 'retry' ) )->invoke( null, $run_id );
		}
		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertSame( array( 'failed', 2, true ), array( $progress['status'], $progress['processed'], $progress['can_continue'] ) );
		$this->assertStringContainsString( 'at row 3.', end( $progress['messages'] ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 403, $post()->get_status(), 'Not for a member.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$answer = $post();
		$this->assertSame( array( 200, 'queued', false ), array( $answer->get_status(), $answer->get_data()['status'], $answer->get_data()['can_continue'] ) );
		$this->assertStringContainsString( 'Row 3 was left out', implode( ' ', $answer->get_data()['messages'] ) );
		$this->assertSame( 409, $post()->get_status(), 'A second press does nothing.' );

		Background_Import::run_batch( $run_id );
		Background_Import::run_finalize( $run_id );
		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertSame( array( 'done', 5, 4, 1, array( 3 ) ), array( $progress['status'], $progress['processed'], $progress['imported'], $progress['errors'], $progress['left_out'] ) );
		$titles = wp_list_pluck( get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 's' => 'QA Go', 'numberposts' => -1 ) ), 'post_title' );
		sort( $titles );
		$this->assertSame( array( 'QA Go Five', 'QA Go Four', 'QA Go One', 'QA Go Two' ), $titles );
		$this->assertFileDoesNotExist( get_option( $option )['source'] );
	}

	public function test_the_progress_counts_the_listings_kept_as_drafts() {
		\WBListora\Core\Listing_Type_Registry::instance()->register(
			'import-required',
			new \WBListora\Core\Listing_Type( 'import-required', array( 'name' => 'Import required' ), array( array( 'key' => 'main', 'label' => 'Main', 'fields' => array( array( 'key' => 'phone', 'type' => 'phone', 'label' => 'Phone', 'required' => true ) ) ) ) )
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$file = wp_tempnam( 'listora-import.csv' );
		file_put_contents( $file, "title,phone\nQA Whole,555\nQA Gap One,\nQA Gap Two,\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		add_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$run_id = Background_Import::queue_file( 'csv', $file, 'import-required', array( 'title', 'meta_phone' ), 3 );
		remove_filter( 'wb_listora_bg_import_use_async', '__return_true' );
		$this->assertSame( 0, wb_listora_get_import_progress( $run_id )['drafts'] );
		Background_Import::run_batch( $run_id );
		Background_Import::run_finalize( $run_id );
		$progress = wb_listora_get_import_progress( $run_id );
		$this->assertSame( array( true, 3, 2 ), array( $progress['done'], $progress['imported'], $progress['drafts'] ) );
		$this->assertStringContainsString( 'QA Gap One: imported as a draft, missing Phone', implode( ' ', $progress['messages'] ) );
	}

	public function test_a_kept_file_cannot_be_read_and_still_continues() {
		$run_id = $this->queue_with_pictures( 1500, 'QA Sealed' ); // More than one 64 KB part.
		$option = Background_Import::STATE_PREFIX . $run_id;
		$active = get_option( $option )['source'];
		$plain  = file_get_contents( $active ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		( new ReflectionMethod( Background_Import::class, 'mark_failed' ) )->invoke( null, $run_id );

		$kept = get_option( $option )['source'];
		$this->assertFalse( strpos( file_get_contents( $kept ), 'QA Sealed' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertFileDoesNotExist( $active );
		$this->assertTrue( Background_Import::continue_run( $run_id ) );
		$this->assertSame( $plain, file_get_contents( get_option( $option )['source'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertFileDoesNotExist( $kept );
	}

	public function test_an_import_cut_off_while_it_is_put_away_or_continued_can_still_be_continued() {
		$run_id = $this->queue_with_pictures( 2, 'QA Cut' );
		$option = Background_Import::STATE_PREFIX . $run_id;
		$active = get_option( $option )['source'];
		$fail   = new ReflectionMethod( Background_Import::class, 'mark_failed' );
		$cut    = static function ( $value ) {
			throw new \Error( 'killed ' . $value['status'] );
		};
		foreach ( array( array( $fail, 'invoke' ), array( Background_Import::class, 'continue_run' ) ) as $i => $step ) {
			$args = $i ? array( $run_id ) : array( null, $run_id );
			add_filter( 'pre_update_option_' . $option, $cut );
			try {
				$step( ...$args );
				$this->fail( 'Not cut off.' );
			} catch ( \Error $e ) {
				$this->assertSame( $i ? 'killed queued' : 'killed failed', $e->getMessage() );
			}
			remove_filter( 'pre_update_option_' . $option, $cut );
			$answer = $step( ...$args ); // The next try finds its file.
			$this->assertFileExists( get_option( $option )['source'] );
		}
		$this->assertTrue( $answer );
		$this->assertSame( array( 'queued', $active ), array( get_option( $option )['status'], get_option( $option )['source'] ) );
	}

	public function test_continue_leaves_nothing_out_when_no_row_was_named() {
		foreach ( array( 'running' => 'queued', 'finalizing' => 'finalizing' ) as $before => $after ) {
			$run_id = $this->queue_with_pictures( 2, 'QA Unnamed ' . $before );
			$option = Background_Import::STATE_PREFIX . $run_id;
			update_option( $option, array( 'status' => $before, 'cursor' => 'finalizing' === $before ? 2 : 0, 'chunk_retries' => 'finalizing' === $before ? 3 : 0 ) + get_option( $option ) );
			( new ReflectionMethod( Background_Import::class, 'mark_failed' ) )->invoke( null, $run_id );
			$this->assertTrue( Background_Import::continue_run( $run_id ) );
			$this->assertSame( array( $after, array() ), array( wb_listora_get_import_progress( $run_id )['status'], wb_listora_get_import_progress( $run_id )['left_out'] ) );
			$this->assertSame( 'finalizing' === $before ? 2 : 0, get_option( $option )['cursor'] );
		}
	}

	public function test_continue_keeps_a_listing_whose_pictures_stopped_the_import() {
		$run_id = $this->queue_with_pictures( 2, 'QA Pictures' );
		$option = Background_Import::STATE_PREFIX . $run_id;
		update_option( $option, array( 'cursor' => 1, 'chunk_retries' => 3, 'unfinished' => array( 'id' => 1, 'data' => array( 'title' => 'x' ) ) ) + get_option( $option ) );
		( new ReflectionMethod( Background_Import::class, 'mark_failed' ) )->invoke( null, $run_id );
		$this->assertTrue( Background_Import::continue_run( $run_id ) );
		$state = get_option( $option );
		$this->assertSame( array( 1, null, array() ), array( $state['cursor'], $state['unfinished'], $state['left_out'] ?? array() ) );
		$this->assertStringContainsString( 'Row 1 was added', end( $state['messages'] ) );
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
		$this->assertStringContainsString( 'Continue leaves this row out', end( $progress['messages'] ) );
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
