<?php
/**
 * Background Import — runs demo packs and large CSV/JSON imports on
 * Action Scheduler batches instead of one long synchronous request.
 *
 * A run's state lives in one autoload-off option, `wb_listora_bg_import_{run_id}`.
 * `wb_listora_bg_import_batch` processes one chunk and queues the next;
 * `wb_listora_bg_import_finalize` reindexes the run's new posts. The cursor is
 * saved after each chunk and rows are fingerprinted, so a retried chunk never
 * double-creates a listing. Small runs (or no Action Scheduler) run inline.
 *
 * @package WBListora\ImportExport
 *
 * @since 1.2.0
 */

declare(strict_types=1);

namespace WBListora\ImportExport;

defined( 'ABSPATH' ) || exit;

use WBListora\Workflow\Cron_Scheduler;

/**
 * Orchestrates resumable, idempotent imports over Action Scheduler batches.
 */
class Background_Import {

	/**
	 * Action Scheduler group — shared with the rest of Free's jobs so the
	 * deactivation sweep ({@see Cron_Scheduler::unschedule_all()}) clears
	 * import jobs too.
	 *
	 * @var string
	 */
	const GROUP = Cron_Scheduler::GROUP;

	/**
	 * AS hook that processes a single chunk of a run.
	 *
	 * @var string
	 */
	const HOOK_BATCH = 'wb_listora_bg_import_batch';

	/**
	 * AS hook that rebuilds the search index once a run's rows are exhausted.
	 *
	 * @var string
	 */
	const HOOK_FINALIZE = 'wb_listora_bg_import_finalize';

	/**
	 * Hook that looks after a run: a server that kills the process leaves no exception to catch.
	 *
	 * @var string
	 */
	const HOOK_WATCH = 'wb_listora_bg_import_watch';

	/**
	 * Hook that deletes the source file of a failed file import when nobody continued it.
	 *
	 * @var string
	 */
	const HOOK_EXPIRE = 'wb_listora_bg_import_expire';

	/**
	 * How long the source file of a failed import is kept, so that it can be continued. It may hold contact details.
	 *
	 * @var int
	 */
	const KEEP_FAILED = DAY_IN_SECONDS;

	/**
	 * Put before the file name while an import is failed, so that old ones can be found without their run.
	 *
	 * @var string
	 */
	const FAILED_PREFIX = 'failed-';

	/**
	 * Seconds without progress after which a run counts as killed. Longer than the slowest single row.
	 *
	 * @var int
	 */
	const WATCH_AFTER = 20 * MINUTE_IN_SECONDS;

	/**
	 * Seconds after which a chunk stops and lets the next job go on: rows with pictures are slow.
	 *
	 * @var int
	 */
	const CHUNK_SECONDS = 20;

	/**
	 * Option-name prefix for per-run state. The opaque run_id is appended.
	 *
	 * @var string
	 */
	const STATE_PREFIX = 'wb_listora_bg_import_';

	/**
	 * Added to a run's option name for the rows of the chunk at work; see note_rows().
	 *
	 * @var string
	 */
	const ROWS_SUFFIX = '_rows';

	/**
	 * Rows processed per chunk for file-based (CSV/JSON) imports.
	 *
	 * @var int
	 */
	const ROW_CHUNK = 25;

	/**
	 * At or below this item count the run executes synchronously rather than
	 * queueing AS jobs. Tiny packs (a handful of listings) finish faster
	 * inline than via a cron round-trip.
	 *
	 * @var int
	 */
	const SYNC_THRESHOLD = 10;

	/**
	 * Consecutive failed attempts at the same chunk before the run is marked
	 * failed. Action Scheduler does NOT retry failed actions by itself —
	 * {@see self::run_batch()} re-queues the chunk explicitly and uses this
	 * cap as the terminal-failure threshold.
	 *
	 * @var int
	 */
	const MAX_CHUNK_RETRIES = 3;

	/**
	 * Run statuses.
	 */
	const STATUS_QUEUED   = 'queued';
	const STATUS_RUNNING  = 'running';
	const STATUS_FINALIZE = 'finalizing';
	const STATUS_DONE     = 'done';
	const STATUS_FAILED   = 'failed';

	/**
	 * Register the Action Scheduler handlers.
	 *
	 * Bound once on `init` by {@see self::init()}. The progress REST route is
	 * registered separately via the `wb_listora_rest_api_init` extension hook
	 * so it shares the plugin's REST bootstrap.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::HOOK_BATCH, array( __CLASS__, 'run_batch' ), 10, 1 );
		add_action( self::HOOK_FINALIZE, array( __CLASS__, 'run_finalize' ), 10, 1 );
		add_action( self::HOOK_WATCH, array( __CLASS__, 'watch' ), 10, 1 );
		add_action( self::HOOK_EXPIRE, array( __CLASS__, 'expire' ), 10, 1 );

		// Self-register the progress endpoint inside the plugin's REST cycle.
		add_action( 'wb_listora_rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
	}

	// ─── Public API (called by the setup wizard / admin / CLI) ───

	/**
	 * Queue (or synchronously run) a demo-pack import.
	 *
	 * @param string[] $packs       Pack slugs to run, in order.
	 * @param int      $est_per_pack Estimated listings per pack (for progress UI).
	 * @return string The run_id. Poll {@see self::get_progress()} with it.
	 */
	public static function queue_demo( array $packs, int $est_per_pack = 20 ): string {
		$packs = array_values( array_filter( array_map( 'sanitize_key', $packs ) ) );
		$total = max( 1, count( $packs ) * max( 1, $est_per_pack ) );

		$run_id = self::new_run(
			array(
				'kind'   => 'demo',
				'packs'  => $packs,
				'units'  => $packs,            // One AS unit per pack.
				'cursor' => 0,                 // Index into `units`.
				'total'  => $total,
			)
		);

		return self::dispatch( $run_id );
	}

	/**
	 * Queue (or synchronously run) a file-based import (CSV or JSON).
	 *
	 * The uploaded temp file is copied into the uploads dir so it survives
	 * past the request that received it (PHP deletes the multipart tmp file
	 * at request end, but AS jobs run in later requests).
	 *
	 * @param string                   $kind      'csv' | 'json'.
	 * @param string                   $file_path Path to the readable source file.
	 * @param string                   $type_slug Listing type slug for new listings.
	 * @param array<int|string,string> $mapping Column/field mapping (CSV only).
	 * @param int                      $total     Pre-counted row total (for progress UI).
	 * @return string|\WP_Error The run_id, or WP_Error if the file is unusable.
	 */
	public static function queue_file( string $kind, string $file_path, string $type_slug, array $mapping = array(), int $total = 0 ) {
		$kind = in_array( $kind, array( 'csv', 'json' ), true ) ? $kind : 'csv';

		$stored = self::stash_source_file( $file_path, $kind );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		$run_id = self::new_run(
			array(
				'kind'      => $kind,
				'source'    => $stored,
				'type_slug' => sanitize_text_field( $type_slug ),
				'mapping'   => self::sanitize_mapping( $mapping ),
				'cursor'    => 0,              // Row offset.
				'total'     => max( 0, (int) $total ),
			)
		);

		return self::dispatch( $run_id );
	}

	/**
	 * Queue a competitor migration (Directorist, GeoDirectory, ...) one source batch per job.
	 *
	 * A source has one run: starting it again while it works returns that run, because two at once can copy a listing twice.
	 *
	 * @since 1.9.1
	 *
	 * @param string $source Migrator source slug (see wb_listora_get_migrators()).
	 * @param int    $total  Source listing count (for progress UI).
	 * @return string|\WP_Error The run_id, or WP_Error for an unknown source.
	 */
	public static function queue_migration( string $source, int $total = 0 ) {
		$source = sanitize_key( $source );
		if ( ! self::migrator_for( $source ) ) {
			return new \WP_Error( 'listora_unknown_migrator', __( 'No migrator is registered for that source.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		$run_id = substr( md5( 'migration-' . $source ), 0, 20 );
		$state  = self::get_state( $run_id );
		if ( $state && ! in_array( $state['status'], array( self::STATUS_FAILED, self::STATUS_DONE ), true ) ) {
			self::watch( $run_id ); // Its jobs are gone when the plugin was deactivated; a working run is left alone.
			return $run_id;
		}

		self::new_run(
			array(
				'run_id' => $run_id,
				'kind'   => 'migration',
				'source' => $source,
				'cursor' => 0,              // Source offset.
				'total'  => max( 0, $total ),
			)
		);

		return self::dispatch( $run_id );
	}

	/**
	 * Registered migrator for a source slug.
	 *
	 * @param string $source Source slug.
	 * @return Migration_Base|null
	 */
	private static function migrator_for( string $source ) {
		foreach ( Migration_Base::get_migrators() as $migrator ) {
			if ( $migrator->get_source_slug() === $source ) {
				return $migrator;
			}
		}
		return null;
	}

	/**
	 * Read the progress of a run for the polling UI.
	 *
	 * @param string $run_id Run identifier.
	 * @return array<string,mixed>|null Progress payload, or null if unknown.
	 */
	public static function get_progress( string $run_id ): ?array {
		$state = self::get_state( $run_id );
		if ( null === $state ) {
			return null;
		}

		$total     = (int) ( $state['total'] ?? 0 );
		$processed = (int) ( $state['processed'] ?? 0 );
		$percent   = $total > 0 ? (int) floor( min( 100, ( $processed / $total ) * 100 ) ) : 0;

		// A done run reads 100% even if the estimate undershot the real count.
		if ( self::STATUS_DONE === ( $state['status'] ?? '' ) ) {
			$percent = 100;
		}

		$done = in_array( $state['status'] ?? '', array( self::STATUS_DONE, self::STATUS_FAILED ), true );

		// A demo run's total is a guess (queue_demo() counts 20 per pack, and a re-run skips listings that exist):
		// once it ends, the total is what it imported, so "6 / 20" never reads as a failure.
		if ( $done && 'demo' === ( $state['kind'] ?? '' ) ) {
			$total = (int) ( $state['imported'] ?? 0 );
		}

		$created = array_filter( array_map( 'intval', (array) ( $state['created'] ?? array() ) ) );

		return array(
			'run_id'       => $run_id,
			'kind'         => (string) ( $state['kind'] ?? '' ),
			'status'       => (string) ( $state['status'] ?? self::STATUS_QUEUED ),
			'total'        => $total,
			'processed'    => $processed,
			'imported'     => (int) ( $state['imported'] ?? 0 ),
			'skipped'      => (int) ( $state['skipped'] ?? 0 ),
			'errors'       => (int) ( $state['errors'] ?? 0 ),
			'percent'      => $percent,
			'messages'     => array_slice( (array) ( $state['messages'] ?? array() ), -10 ),
			'done'         => $done,
			// A file import publishes every row, except one that misses a required field; the messages name the field.
			'drafts'       => $done && $created && self::is_file_run( $state ) ? count(
				get_posts(
					array(
						'post_type'   => 'listora_listing',
						'post_status' => 'draft',
						'post__in'    => $created,
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				)
			) : 0,
			'can_continue' => '' !== self::kept_source( $state ),
			'left_out'     => array_map( 'intval', (array) ( $state['left_out'] ?? array() ) ),
		);
	}

	/**
	 * The newest file import that is still running or can be continued, so that the import screen finds it after a reload.
	 *
	 * @since 2.3.0
	 *
	 * @return string Run identifier, or '' when there is none.
	 */
	public static function open_file_run(): string {
		global $wpdb;
		// shortcut: looks at the 20 newest runs of any kind; raise it if a site starts more than that in a day.
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- there is no core call for options by prefix.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s ORDER BY option_id DESC LIMIT 20",
				$wpdb->esc_like( self::STATE_PREFIX ) . '%',
				'%' . $wpdb->esc_like( self::ROWS_SUFFIX )
			)
		);
		foreach ( $names as $name ) {
			$run_id = substr( $name, strlen( self::STATE_PREFIX ) );
			$state  = self::get_state( $run_id );
			if ( null === $state || ! self::is_file_run( $state ) ) {
				continue;
			}
			$over = in_array( $state['status'], array( self::STATUS_DONE, self::STATUS_FAILED ), true );
			// Nothing for a day: its jobs are gone, for example because the plugin was switched off.
			if ( '' !== self::kept_source( $state ) || ( ! $over && (int) ( $state['active_at'] ?? 0 ) > time() - DAY_IN_SECONDS ) ) {
				return $run_id;
			}
		}
		return '';
	}

	// ─── Action Scheduler handlers ───

	/**
	 * Process one chunk of a run, then self-queue the next chunk while rows
	 * remain. Resumable: reads the persisted cursor, so an AS retry continues
	 * from the last committed position rather than restarting.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 *
	 * @throws \Throwable Re-thrown when a chunk fails so Action Scheduler
	 *                    records the failure. The method self-queues a bounded
	 *                    retry from the persisted cursor and marks the run
	 *                    failed after {@see self::MAX_CHUNK_RETRIES}
	 *                    consecutive failures.
	 */
	public static function run_batch( $run_id ): void {
		// Chained batches run from Action Scheduler or WP-Cron with no user (or
		// whoever's request triggered the queue): act as the member who started
		// the import, so its listings and images are theirs, not author 0.
		$state    = self::get_state( (string) $run_id );
		$previous = get_current_user_id();
		if ( ! empty( $state['user_id'] ) ) {
			wp_set_current_user( (int) $state['user_id'] );
		}
		try {
			self::run_batch_as_owner( (string) $run_id );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * One batch of a run, as the user who started it (see run_batch()).
	 *
	 * @param string $run_id Run ID.
	 * @return void
	 */
	private static function run_batch_as_owner( string $run_id ): void {
		$state = self::get_state( $run_id );
		if ( null === $state ) {
			return;
		}

		// FAILED and DONE are terminal — a stray duplicate action must not
		// resurrect a finished run back to RUNNING.
		if ( in_array( $state['status'] ?? '', array( self::STATUS_FAILED, self::STATUS_DONE ), true ) ) {
			return;
		}

		$state['status']  = self::STATUS_RUNNING;
		$state['working'] = true;
		self::put_state( $run_id, $state );

		try {
			$has_more = self::process_unit( $run_id, $state );
		} catch ( \Throwable $e ) {
			// Action Scheduler does NOT retry failed actions on its own, so a
			// thrown chunk must self-recover: re-queue the same hook+arg (the
			// persisted cursor lets the retry resume from the last committed
			// position) and count consecutive failures. Once the cap is hit,
			// mark the run failed so the progress UI surfaces a terminal state
			// instead of polling a dead RUNNING import forever.
			self::append_message( $run_id, $e->getMessage() );
			self::bump( $run_id, 'errors', 1 );

			self::retry( $run_id );

			throw $e; // Re-throw so AS records the failure on this action.
		}

		// A chunk processor may have marked the run failed mid-chunk (e.g.
		// missing source file) — do not let the finalize hand-off overwrite
		// that terminal state with FINALIZE → DONE.
		$state = self::get_state( $run_id ) ?? $state;
		if ( self::STATUS_FAILED === ( $state['status'] ?? '' ) ) {
			return;
		}

		// A committed chunk clears the consecutive-failure counter so a long
		// import with scattered transient errors is not cut short.
		$state['chunk_retries'] = 0;
		$state['working']       = false;
		self::put_state( $run_id, $state );

		if ( $has_more ) {
			self::enqueue_batch( $run_id );
			return;
		}

		// Source exhausted — hand off to the finalize (index rebuild) job.
		$state           = self::get_state( $run_id ) ?? $state;
		$state['status'] = self::STATUS_FINALIZE;
		self::put_state( $run_id, $state );
		self::enqueue_finalize( $run_id );
	}

	/**
	 * Try the current chunk again, or mark the run failed after {@see self::MAX_CHUNK_RETRIES} tries without progress.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function retry( string $run_id ): void {
		$state = self::save_rows( $run_id );
		if ( null === $state ) {
			return;
		}

		$retries                = (int) ( $state['chunk_retries'] ?? 0 ) + 1;
		$state['chunk_retries'] = $retries;
		$state['working']       = false;
		$finalizing             = self::STATUS_FINALIZE === $state['status'];
		if ( ! $finalizing ) {
			$state['status'] = self::STATUS_QUEUED;
		}
		self::put_state( $run_id, $state );

		if ( $retries >= self::MAX_CHUNK_RETRIES ) {
			self::mark_failed( $run_id );
			self::append_message( $run_id, self::gave_up_message( $state, $retries ) );
		} elseif ( $finalizing ) {
			self::enqueue_finalize( $run_id );
		} else {
			self::enqueue_batch( $run_id ); // PENDING-only dedupe permits a self-requeue.
		}
	}

	/**
	 * Continue a failed file import. The row it gave up at is left out: it would stop there again. No finished row is
	 * made twice, because the same run goes on.
	 *
	 * @since 2.3.0
	 *
	 * @param string $run_id Run identifier.
	 * @return true|\WP_Error
	 */
	public static function continue_run( string $run_id ) {
		$run_id = self::sanitize_run_id( $run_id );
		$result = new \WP_Error( 'listora_import_busy', __( 'The site is busy. Please try again.', 'wb-listora' ), array( 'status' => 503 ) );
		$option = self::STATE_PREFIX . $run_id;
		// Two presses at once: the second finds a run that is queued again.
		\WBListora\Core\Setup::one_at_a_time(
			static function () use ( $run_id, &$result ) {
				$result = self::reopen( $run_id );
			},
			array( $option, $option . self::ROWS_SUFFIX )
		);
		if ( true === $result ) {
			self::start_queue();
		}
		return $result;
	}

	/**
	 * Queue a failed file import again; see continue_run().
	 *
	 * @param string $run_id Run identifier.
	 * @return true|\WP_Error
	 */
	private static function reopen( string $run_id ) {
		$state = self::save_rows( $run_id );
		if ( null === $state ) {
			return self::run_not_found();
		}
		if ( self::STATUS_FAILED !== $state['status'] || ! self::is_file_run( $state ) ) {
			return new \WP_Error( 'listora_import_not_failed', __( 'Only a file import that failed can be continued.', 'wb-listora' ), array( 'status' => 409 ) );
		}
		$source = self::kept_source( $state );
		if ( '' === $source ) {
			self::expire( $run_id );
			return new \WP_Error(
				'listora_import_file_gone',
				trim( __( 'This import cannot be continued: its file was deleted. A file is kept for one day after an import fails.', 'wb-listora' ) . ' ' . self::finished_rows_message( (int) $state['cursor'] ) ),
				array( 'status' => 410 )
			);
		}

		// The kept file goes only after the state is saved: a run cut off in between can be continued again.
		$active = self::active_name( $source );
		if ( ! self::copy_sealed( $source, $active, false ) ) {
			return new \WP_Error( 'listora_import_file_locked', __( 'The import file could not be opened. Please try again.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		$state['source'] = $active;

		$finalizing = ! empty( $state['failed_finalizing'] );
		$message    = '';
		$retries    = 0;
		if ( $finalizing ) {
			$state['status'] = self::STATUS_FINALIZE;
		} else {
			$state['status'] = self::STATUS_QUEUED;
			if ( (int) ( $state['chunk_retries'] ?? 0 ) < self::MAX_CHUNK_RETRIES ) {
				$retries = 1; // It did not give up at a row. Note every row from here on, so that the next stop names one.
			} elseif ( ! empty( $state['unfinished'] ) ) {
				$state['unfinished'] = null;
				/* translators: %d: row number. */
				$message = sprintf( __( 'Row %d was added, but it may be incomplete. Check this listing.', 'wb-listora' ), $state['cursor'] );
			} else {
				++$state['cursor'];
				$state['processed']  = (int) ( $state['processed'] ?? 0 ) + 1;
				$state['errors']     = (int) ( $state['errors'] ?? 0 ) + 1;
				$state['left_out'][] = $state['cursor'];
				/* translators: %d: row number. */
				$message = sprintf( __( 'Row %d was left out. Add it by hand.', 'wb-listora' ), $state['cursor'] );
			}
		}
		$state['chunk_retries'] = $retries;
		$state['working']       = false;
		unset( $state['failed_at'], $state['failed_finalizing'] );
		Cron_Scheduler::schedule_single( self::HOOK_WATCH, array( $run_id ), self::WATCH_AFTER, self::GROUP );
		self::put_state( $run_id, $state );
		wp_delete_file( $source );
		if ( '' !== $message ) {
			self::append_message( $run_id, $message );
		}

		$finalizing ? self::enqueue_finalize( $run_id ) : self::enqueue_batch( $run_id );
		return true;
	}

	/**
	 * Delete the source file of a failed import once it was kept for {@see self::KEEP_FAILED}.
	 *
	 * @since 2.3.0
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	public static function expire( $run_id ): void {
		$run_id = (string) $run_id;
		$state  = self::get_state( $run_id );
		if ( null === $state || self::STATUS_FAILED !== $state['status'] || ! self::is_file_run( $state ) || ! file_exists( (string) $state['source'] ) ) {
			return;
		}
		$left = (int) ( $state['failed_at'] ?? 0 ) + self::KEEP_FAILED - time();
		if ( $left > 0 ) {
			Cron_Scheduler::schedule_single( self::HOOK_EXPIRE, array( $run_id ), $left, self::GROUP ); // Continued, and failed again later.
			return;
		}
		self::delete_kept( $state['source'] );
	}

	/**
	 * The name a kept file has while its import runs.
	 *
	 * @param string $kept Path of the kept file.
	 * @return string
	 */
	private static function active_name( string $kept ): string {
		return dirname( $kept ) . '/' . substr( basename( $kept ), strlen( self::FAILED_PREFIX ) );
	}

	/**
	 * Delete a kept file, and the readable copy left behind when the process stopped while it was put away.
	 *
	 * @param string $kept Path of the kept file.
	 * @return void
	 */
	private static function delete_kept( string $kept ): void {
		$active = self::active_name( $kept );
		if ( file_exists( $active ) && filemtime( $active ) < filemtime( $kept ) ) { // A newer one is read by a continued run.
			wp_delete_file( $active );
		}
		wp_delete_file( $kept );
	}

	/**
	 * Copy an import file, encrypted or back to plain. A kept file is encrypted because not every web server obeys the
	 * rule file of its folder.
	 *
	 * @param string $from Path to read.
	 * @param string $to   Path to write.
	 * @param bool   $seal True to encrypt, false to decrypt.
	 * @return bool False when the copy could not be made; nothing is left at $to then.
	 */
	private static function copy_sealed( string $from, string $to, bool $seal ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- streamed: an import file can be larger than the memory; a failure is returned.
		$in  = @fopen( $from, 'rb' );
		$out = $in ? @fopen( $to, 'wb' ) : false;
		$ok  = false;
		if ( $in && $out ) {
			try {
				$key   = sodium_crypto_generichash( wp_salt() . 'listora-import' );
				$extra = $seal ? 0 : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
				$last  = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
				if ( $seal ) {
					[ $stream, $header ] = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );
					$ok                  = strlen( $header ) === fwrite( $out, $header );
				} else {
					$stream = sodium_crypto_secretstream_xchacha20poly1305_init_pull( (string) stream_get_contents( $in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES ), $key );
					$ok     = true;
				}
				do {
					$part = (string) stream_get_contents( $in, 65536 + $extra );
					$end  = strlen( $part ) < 65536 + $extra; // Always one short part at the end, so a cut file is noticed.
					if ( $seal ) {
						$part = sodium_crypto_secretstream_xchacha20poly1305_push( $stream, $part, '', $end ? $last : 0 );
					} else {
						$pulled = sodium_crypto_secretstream_xchacha20poly1305_pull( $stream, $part );
						$ok     = $ok && $pulled && ( $last === $pulled[1] ) === $end;
						$part   = $pulled ? $pulled[0] : '';
					}
					$ok = $ok && strlen( $part ) === fwrite( $out, $part );
				} while ( $ok && ! $end );
			} catch ( \SodiumException $e ) {
				$ok = false;
			}
		}
		$in && fclose( $in );
		$ok = $out && fclose( $out ) && $ok;
		if ( $out && ! $ok ) {
			wp_delete_file( $to );
		}
		// phpcs:enable
		return $ok;
	}

	/**
	 * Whether a run reads an uploaded file. A migration's source is a name, not a file.
	 *
	 * @param array<string,mixed> $state Run state.
	 * @return bool
	 */
	private static function is_file_run( array $state ): bool {
		return in_array( $state['kind'] ?? '', array( 'csv', 'json' ), true ) && ! empty( $state['source'] );
	}

	/**
	 * The file a failed import can continue with, or '' when it cannot.
	 *
	 * @param array<string,mixed> $state Run state.
	 * @return string
	 */
	private static function kept_source( array $state ): string {
		$kept = self::STATUS_FAILED === ( $state['status'] ?? '' ) && self::is_file_run( $state )
			&& (int) ( $state['failed_at'] ?? 0 ) > time() - self::KEEP_FAILED && file_exists( $state['source'] );
		return $kept ? (string) $state['source'] : '';
	}

	/**
	 * How to import the rest of a file again without doubles.
	 *
	 * @param int $done Finished rows.
	 * @return string Empty when no row is finished.
	 */
	private static function finished_rows_message( int $done ): string {
		return $done < 1 ? '' : sprintf(
			/* translators: %d: number of rows. */
			_n( 'The first %d row is done: remove it from the file before you import the rest, or it is added again.', 'The first %d rows are done: remove them from the file before you import the rest, or they are added again.', $done, 'wb-listora' ),
			$done
		);
	}

	/**
	 * Why a run gave up. For a file: the row it stopped at, and what Continue does.
	 *
	 * @param array<string,mixed> $state   Run state.
	 * @param int                 $retries Tries without progress.
	 * @return string
	 */
	private static function gave_up_message( array $state, int $retries ): string {
		if ( self::STATUS_FINALIZE === $state['status'] || ! in_array( $state['kind'], array( 'csv', 'json' ), true ) ) {
			return sprintf(
				/* translators: %d: number of failed attempts at the same import chunk. */
				_n( 'Import failed after %d attempt at the same chunk.', 'Import failed after %d attempts at the same chunk.', $retries, 'wb-listora' ),
				$retries
			);
		}

		$done = (int) $state['cursor'];
		if ( ! empty( $state['unfinished'] ) ) { // Its listing exists, its pictures stopped the import.
			/* translators: %d: row number. */
			return sprintf( __( 'The import stopped several times at row %d. The first listing in the file is row 1. Continue goes on with the next row. The file is kept for one day.', 'wb-listora' ), $done );
		}
		/* translators: %d: row number. */
		return sprintf( __( 'The import stopped several times at row %d. The first listing in the file is row 1. Continue leaves this row out and goes on with the next one. The file is kept for one day.', 'wb-listora' ), $done + 1 );
	}

	/**
	 * Continue a run whose process was killed (memory, time limit, a restart). Runs until the run is over.
	 *
	 * @since 2.3.0
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	public static function watch( $run_id ): void {
		$run_id = (string) $run_id;
		$state  = self::get_state( $run_id );
		if ( null === $state || in_array( $state['status'] ?? '', array( self::STATUS_FAILED, self::STATUS_DONE ), true ) ) {
			return;
		}

		$rows   = get_option( self::STATE_PREFIX . $run_id . self::ROWS_SUFFIX );
		$active = max( (int) ( $state['active_at'] ?? 0 ), (int) ( is_array( $rows ) ? $rows['active_at'] : 0 ) );
		if ( $active <= time() - self::WATCH_AFTER ) {
			if ( ! empty( $state['working'] ) ) {
				self::append_message( $run_id, __( 'The import was interrupted and continues where it stopped.', 'wb-listora' ) );
				self::retry( $run_id );
			} elseif ( self::STATUS_FINALIZE === $state['status'] ) {
				self::enqueue_finalize( $run_id ); // Nothing was cut off; only a lost job is queued again.
			} else {
				self::enqueue_batch( $run_id );
			}
		}

		$state = self::get_state( $run_id );
		if ( self::STATUS_FAILED !== ( $state['status'] ?? '' ) ) {
			Cron_Scheduler::schedule_single( self::HOOK_WATCH, array( $run_id ), self::WATCH_AFTER, self::GROUP );
		}
	}

	/**
	 * Rebuild the search index for the run's newly created listings, then
	 * mark the run done and clean up the stashed source file.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	public static function run_finalize( $run_id ): void {
		$run_id = (string) $run_id;
		$state  = self::get_state( $run_id );
		if ( null === $state ) {
			return;
		}

		if ( in_array( $state['status'] ?? '', array( self::STATUS_FAILED, self::STATUS_DONE ), true ) ) {
			return;
		}
		$state['working'] = true;
		self::put_state( $run_id, $state );

		$post_ids = array_values( array_unique( array_map( 'intval', (array) ( $state['created'] ?? array() ) ) ) );

		if ( ! empty( $post_ids ) && class_exists( '\WBListora\Search\Search_Indexer' ) ) {
			$indexer = new \WBListora\Search\Search_Indexer();
			foreach ( $post_ids as $post_id ) {
				$post = get_post( $post_id );
				if ( $post ) {
					$indexer->index_listing( $post_id, $post );
				}
			}
		}

		// Drop the stashed source file — it's no longer needed.
		if ( ! empty( $state['source'] ) && file_exists( $state['source'] ) ) {
			wp_delete_file( $state['source'] );
		}

		$state['status']      = self::STATUS_DONE;
		$state['working']     = false;
		$state['finished_at'] = time();
		self::put_state( $run_id, $state );
	}

	// ─── Chunk processors ───

	/**
	 * Run a single demo pack (one AS unit). Demo packs are idempotent on their
	 * own (they re-detect already-seeded content), so a retry is safe.
	 *
	 * @param string              $run_id Run identifier.
	 * @param array<string,mixed> $state  Current run state.
	 * @return bool True if more units remain after this one.
	 */
	private static function process_demo_unit( string $run_id, array $state ): bool {
		$units  = array_values( (array) ( $state['units'] ?? array() ) );
		$cursor = (int) ( $state['cursor'] ?? 0 );

		if ( ! isset( $units[ $cursor ] ) ) {
			return false;
		}

		$pack   = sanitize_key( $units[ $cursor ] );
		$before = self::count_listings();

		self::ensure_demo_seeder();

		// First unit also provisions the shared demo users.
		if ( 0 === $cursor && class_exists( '\WBListora\Demo\Demo_Seeder' ) ) {
			\WBListora\Demo\Demo_Seeder::ensure_test_users();
		}

		$pack_file = WB_LISTORA_PLUGIN_DIR . 'demo/' . $pack . '-pack.php';
		if ( file_exists( $pack_file ) ) {
			require $pack_file; // Self-contained + idempotent (see wizard guard).
		} else {
			self::append_message(
				$run_id,
				/* translators: %s: demo pack slug */
				sprintf( __( 'Demo pack "%s" not found, skipped.', 'wb-listora' ), $pack )
			);
		}

		$created = max( 0, self::count_listings() - $before );

		// Advance cursor + counters atomically against the freshest state.
		$state              = self::get_state( $run_id ) ?? $state;
		$state['cursor']    = $cursor + 1;
		$state['processed'] = (int) ( $state['processed'] ?? 0 ) + max( 1, $created );
		$state['imported']  = (int) ( $state['imported'] ?? 0 ) + $created;
		self::put_state( $run_id, $state );

		return isset( $units[ $cursor + 1 ] );
	}

	/**
	 * Process one chunk of rows from a CSV/JSON source. Each row is
	 * fingerprinted and skipped if its hash is already mapped for this run,
	 * so a retried chunk never double-creates listings. Each new listing is
	 * recorded before its pictures load, so a killed process continues at the
	 * next row.
	 *
	 * @param string              $run_id Run identifier.
	 * @param array<string,mixed> $state  Current run state.
	 * @return bool True if more rows remain after this chunk.
	 */
	private static function process_file_chunk( string $run_id, array $state ): bool {
		$state  = self::save_rows( $run_id ) ?? $state; // What a killed process left.
		$kind   = (string) ( $state['kind'] ?? 'csv' );
		$source = (string) ( $state['source'] ?? '' );
		$offset = (int) ( $state['cursor'] ?? 0 );
		$limit  = self::ROW_CHUNK;

		if ( '' === $source || ! file_exists( $source ) ) {
			self::append_message( $run_id, __( 'Import source file is missing.', 'wb-listora' ) );
			self::mark_failed( $run_id );
			return false;
		}

		$type_slug = (string) ( $state['type_slug'] ?? '' );
		$mapping   = (array) ( $state['mapping'] ?? array() );
		$until     = time() + self::CHUNK_SECONDS;

		// The listing the last process was cut off at. Cut off a second time: go on without its pictures.
		if ( ! empty( $state['unfinished'] ) ) {
			$cut_off             = $state['unfinished'];
			$data                = empty( $cut_off['again'] ) ? $cut_off['data'] : array( 'title' => $cut_off['data']['title'] );
			$state['unfinished'] = array( 'again' => true ) + $cut_off;
			self::put_state( $run_id, $state );
			self::finish_listing( $run_id, (int) $cut_off['id'], $data, $type_slug );
			$state               = self::get_state( $run_id ) ?? $state;
			$state['unfinished'] = null;
			self::put_state( $run_id, $state );
		}

		$rows = self::read_rows( $kind, $source, $offset, $limit );
		if ( empty( $rows ) ) {
			return false;
		}

		$seen = (array) ( $state['seen'] ?? array() ); // hash => post_id.
		$done = array(
			'cursor'     => $offset,
			'imported'   => 0,
			'skipped'    => 0,
			'errors'     => 0,
			'seen'       => array(),
			'unfinished' => null,
		);

		foreach ( $rows as $row ) {
			if ( time() >= $until ) {
				break;
			}
			if ( ! empty( $state['chunk_retries'] ) ) {
				self::note_rows( $run_id, $done ); // A process died here: note skipped rows as well, so that the next stop is at an exact row.
			}
			++$done['cursor'];

			$data = ( 'csv' === $kind )
				? self::map_csv_row( $row, $mapping )
				: self::map_json_row( $row );

			if ( empty( $data['title'] ) ) {
				++$done['skipped'];
				continue;
			}

			$hash = self::row_hash( $kind, $type_slug, $data );

			// Idempotency: a hash already created this run is a retry — skip.
			if ( isset( $seen[ $hash ] ) || isset( $done['seen'][ $hash ] ) ) {
				++$done['skipped'];
				continue;
			}

			$unread = wb_listora_import_unread( $data, $type_slug, 'meta_' );
			if ( $unread ) {
				self::append_message( $run_id, wb_listora_import_unread_message( (string) $data['title'], $unread ) );
			}

			// One bad row must not stop the chunk: a retry would create the rows before it again.
			try {
				$post_id = self::create_listing( $data, $type_slug );
			} catch ( \Throwable $e ) {
				$post_id = new \WP_Error( 'listora_import_row_failed', $data['title'] . ': ' . $e->getMessage() );
			}
			if ( is_wp_error( $post_id ) ) {
				++$done['errors'];
				self::append_message( $run_id, $post_id->get_error_message() );
				continue;
			}

			$done['seen'][ $hash ] = $post_id;
			++$done['imported'];
			$done['unfinished'] = array(
				'id'   => $post_id,
				'data' => $data,
			);
			self::note_rows( $run_id, $done );

			self::finish_listing( $run_id, $post_id, $data, $type_slug );
			$done['unfinished'] = null;
			self::note_rows( $run_id, $done );
		}

		self::note_rows( $run_id, $done );
		self::save_rows( $run_id );

		return $done['cursor'] < $offset + count( $rows ) || count( $rows ) >= $limit;
	}

	/**
	 * The slow part of a row: its pictures, then the check for missing required fields.
	 *
	 * @param string              $run_id    Run identifier.
	 * @param int                 $post_id   The new listing.
	 * @param array<string,mixed> $data      Mapped row data.
	 * @param string              $type_slug Listing type slug.
	 * @return void
	 */
	private static function finish_listing( string $run_id, int $post_id, array $data, string $type_slug ): void {
		if ( ! empty( $data['image_url'] ) && ! has_post_thumbnail( $post_id ) ) {
			$image_id = wb_listora_sideload_listing_image( (string) $data['image_url'], $post_id );
			if ( $image_id && ! is_wp_error( $image_id ) ) {
				set_post_thumbnail( $post_id, $image_id );
			}
		}

		$failed = empty( $data['gallery'] ) ? array() : wb_listora_import_gallery( $post_id, $data['gallery'] );
		if ( $failed ) {
			self::append_message( $run_id, wb_listora_import_gallery_message( (string) $data['title'], $failed ) );
		}
		$missing = wb_listora_import_hold_incomplete( $post_id, $type_slug );
		if ( $missing ) {
			self::append_message( $run_id, wb_listora_import_incomplete_message( (string) $data['title'], $missing ) );
		}
	}

	/**
	 * Process the next unit of a run by its kind; shared by the async and synchronous runners.
	 *
	 * @param string               $run_id Run identifier.
	 * @param array<string, mixed> $state  Current state.
	 * @return bool True while work remains.
	 */
	private static function process_unit( string $run_id, array $state ): bool {
		switch ( (string) ( $state['kind'] ?? '' ) ) {
			case 'demo':
				return self::process_demo_unit( $run_id, $state );
			case 'migration':
				return self::process_migration_batch( $run_id, $state );
			default:
				return self::process_file_chunk( $run_id, $state );
		}
	}

	/**
	 * Run one competitor-migration batch. Already-migrated listings are skipped, so a retry is safe.
	 *
	 * @param string               $run_id Run identifier.
	 * @param array<string, mixed> $state  Current state.
	 * @return bool True while source listings remain.
	 */
	private static function process_migration_batch( string $run_id, array $state ): bool {
		$migrator = self::migrator_for( (string) ( $state['source'] ?? '' ) );
		if ( ! $migrator ) {
			self::append_message( $run_id, __( 'The migration source is no longer available.', 'wb-listora' ) );
			self::mark_failed( $run_id );
			return false;
		}

		$offset = (int) ( $state['cursor'] ?? 0 );
		$batch  = $migrator->migrate_batch( $offset );
		if ( 0 === $batch['count'] ) {
			return false;
		}

		foreach ( array_slice( $batch['messages'], -5 ) as $message ) {
			self::append_message( $run_id, $message );
		}

		$state              = self::get_state( $run_id ) ?? $state;
		$state['cursor']    = $offset + $batch['count'];
		$state['processed'] = (int) ( $state['processed'] ?? 0 ) + $batch['count'];
		$state['imported']  = (int) ( $state['imported'] ?? 0 ) + $batch['imported'];
		$state['skipped']   = (int) ( $state['skipped'] ?? 0 ) + $batch['skipped'];
		$state['errors']    = (int) ( $state['errors'] ?? 0 ) + $batch['errors'];
		$state['created']   = array_merge( (array) ( $state['created'] ?? array() ), $batch['created'] );
		self::put_state( $run_id, $state );

		return true;
	}

	// ─── Row reading + mapping ───

	/**
	 * Read a bounded window of rows from a source file. CSV rows come back as
	 * indexed arrays; JSON rows as associative arrays.
	 *
	 * @param string $kind   'csv' | 'json'.
	 * @param string $path   Source file path.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit  Max rows to read.
	 * @return array<int,array<int|string,mixed>>
	 */
	private static function read_rows( string $kind, string $path, int $offset, int $limit ): array {
		if ( 'json' === $kind ) {
			// New runs stage JSON as JSON Lines (.jsonl) so we stream it exactly
			// like CSV — O(chunk) memory instead of re-decoding the whole
			// document on every batch (the OOM + O(N^2) parse this fixes). A
			// legacy .json source (a run queued before the JSONL change) falls
			// back to the bounded whole-file decode.
			if ( 'jsonl' === strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
				return self::read_jsonl_rows( $path, $offset, $limit );
			}
			return self::read_json_array_rows( $path, $offset, $limit );
		}

		// CSV: stream past the header + the already-processed offset.
		$rows   = array();
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams a large import file line by line, WP_Filesystem has no stream API.
		if ( false === $handle ) {
			return array();
		}

		fgetcsv( $handle, null, ',', '"', '\\' ); // Discard header row.

		$skipped = 0;
		while ( $skipped < $offset && false !== fgetcsv( $handle, null, ',', '"', '\\' ) ) {
			++$skipped;
		}

		$read = 0;
		while ( $read < $limit ) {
			$row = fgetcsv( $handle, null, ',', '"', '\\' );
			if ( false === $row ) {
				break;
			}
			$rows[] = $row;
			++$read;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the stream opened above.

		return $rows;
	}

	/**
	 * Stream a bounded window of rows from a JSON Lines file (one compact
	 * listing object per line). Offset is by line, which equals offset by row
	 * because {@see self::stage_json_as_jsonl()} writes exactly one line per
	 * listing. Memory stays O($limit) regardless of file size.
	 *
	 * @param string $path   JSONL file path.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit  Max rows to read.
	 * @return array<int,array<int|string,mixed>>
	 */
	private static function read_jsonl_rows( string $path, int $offset, int $limit ): array {
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams a large import file line by line, WP_Filesystem has no stream API.
		if ( false === $handle ) {
			return array();
		}

		$skipped = 0;
		while ( $skipped < $offset ) {
			if ( false === fgets( $handle ) ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the stream opened above.
				return array();
			}
			++$skipped;
		}

		$rows = array();
		while ( count( $rows ) < $limit ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$decoded = json_decode( $line, true );
			if ( is_array( $decoded ) ) {
				$rows[] = $decoded;
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the stream opened above.

		return $rows;
	}

	/**
	 * Legacy JSON reader — decodes an entire JSON document and slices the
	 * requested window. Retained only for runs staged before JSON imports were
	 * normalized to JSON Lines; new runs never hit this path.
	 *
	 * @param string $path   JSON file path.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit  Max rows to read.
	 * @return array<int,array<int|string,mixed>>
	 */
	private static function read_json_array_rows( string $path, int $offset, int $limit ): array {
		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local staged import file.
		if ( false === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		// Accept either a top-level array or a { listings: [...] } envelope.
		if ( isset( $decoded['listings'] ) && is_array( $decoded['listings'] ) ) {
			$decoded = $decoded['listings'];
		}
		return array_slice( array_values( $decoded ), $offset, $limit );
	}

	/**
	 * Map an indexed CSV row to listing data using the column mapping.
	 *
	 * @param array<int|string,mixed>  $row     CSV row values (int-indexed at runtime).
	 * @param array<int|string,string> $mapping Column index => field key.
	 * @return array<string,mixed>
	 */
	private static function map_csv_row( array $row, array $mapping ): array {
		$data = array();
		foreach ( $mapping as $col_idx => $field_key ) {
			$col_idx = (int) $col_idx;
			if ( '_skip' === $field_key || ! isset( $row[ $col_idx ] ) ) {
				continue;
			}
			$value = trim( (string) $row[ $col_idx ] );
			if ( '' === $value ) {
				continue;
			}
			$data[ $field_key ] = $value;
		}
		return $data;
	}

	/**
	 * Map a JSON object to listing data. Mirrors the core field set the
	 * JSON_Importer accepts so a single source format works on both paths.
	 *
	 * @param array<int|string,mixed> $item JSON listing object (string-keyed at runtime).
	 * @return array<string,mixed>
	 */
	private static function map_json_row( array $item ): array {
		$data = array();

		if ( ! empty( $item['title'] ) ) {
			$data['title'] = (string) $item['title'];
		}
		if ( ! empty( $item['description'] ) ) {
			$data['description'] = (string) $item['description'];
		}
		if ( ! empty( $item['category'] ) ) {
			$data['category'] = (string) $item['category'];
		} elseif ( ! empty( $item['categories'] ) && is_array( $item['categories'] ) ) {
			$data['category'] = implode( ',', array_map( 'strval', $item['categories'] ) );
		}
		if ( ! empty( $item['tags'] ) ) {
			$data['tags'] = is_array( $item['tags'] ) ? implode( ',', array_map( 'strval', $item['tags'] ) ) : (string) $item['tags'];
		}
		if ( ! empty( $item['location'] ) ) {
			$data['location'] = is_array( $item['location'] ) ? implode( ',', array_map( 'strval', $item['location'] ) ) : (string) $item['location'];
		}
		if ( ! empty( $item['image_url'] ) ) {
			$data['image_url'] = (string) $item['image_url'];
		}
		if ( ! empty( $item['gallery'] ) ) {
			$data['gallery'] = $item['gallery'];
		}
		if ( ! empty( $item['meta'] ) && is_array( $item['meta'] ) ) {
			foreach ( $item['meta'] as $key => $value ) {
				$data[ 'meta_' . sanitize_key( $key ) ] = is_scalar( $value ) ? (string) $value : wp_json_encode( $value );
			}
		}

		return $data;
	}

	/**
	 * Create a listing from mapped data, with the term and meta helpers the
	 * synchronous importers use. Its pictures follow in finish_listing().
	 *
	 * @param array<string,mixed> $data      Mapped listing data.
	 * @param string              $type_slug Listing type slug.
	 * @return int|\WP_Error Post ID or error.
	 */
	private static function create_listing( array $data, string $type_slug ) {
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'listora_listing',
				'post_title'   => wb_listora_clean_line( $data['title'] ),
				'post_content' => wb_listora_clean_outside_html( $data['description'] ?? '' ),
				'post_status'  => 'publish',
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		wp_set_object_terms( $post_id, $type_slug, 'listora_listing_type' );

		if ( ! empty( $data['category'] ) ) {
			$cats = array_map( 'trim', explode( ',', (string) $data['category'] ) );
			Term_Helper::set_terms( $post_id, $cats, 'listora_listing_cat' );
		}
		if ( ! empty( $data['tags'] ) ) {
			$tags = array_map( 'trim', explode( ',', (string) $data['tags'] ) );
			Term_Helper::set_terms( $post_id, $tags, 'listora_listing_tag' );
		}
		if ( ! empty( $data['location'] ) ) {
			Term_Helper::set_location_from_text( $post_id, (string) $data['location'] );
		}

		foreach ( $data as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'meta_' ) && class_exists( '\WBListora\Core\Meta_Handler' ) ) {
				\WBListora\Core\Meta_Handler::set_value( $post_id, substr( (string) $key, 5 ), $value );
			}
		}

		return (int) $post_id;
	}


	// ─── REST progress endpoint ───

	/**
	 * Register the progress route: GET reads a run, POST continues a failed one. Self-registered on the plugin's
	 * `wb_listora_rest_api_init` hook so the route lives inside the import
	 * subsystem rather than the shared controller list.
	 *
	 * @return void
	 */
	public static function register_rest_routes(): void {
		$run_id_arg = array(
			'run_id' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => array( __CLASS__, 'sanitize_run_id' ),
				'description'       => __( 'Background import run identifier.', 'wb-listora' ),
			),
		);
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/import/progress/(?P<run_id>[A-Za-z0-9]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_progress' ),
					'permission_callback' => array( __CLASS__, 'progress_permissions' ),
					'args'                => $run_id_arg,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_continue' ),
					'permission_callback' => array( __CLASS__, 'progress_permissions' ),
					'args'                => $run_id_arg,
				),
			)
		);

		// POST /import/queue/csv — stage an uploaded CSV and queue a resumable,
		// idempotent background import. Returns the run_id the admin UI polls
		// against the progress route above. Self-registered here (rather than in
		// the synchronous Import_Export_Controller) so the whole background
		// pipeline — queue + progress — lives inside this subsystem.
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/import/queue/csv',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_queue_csv' ),
					'permission_callback' => array( __CLASS__, 'progress_permissions' ),
					'args'                => array(
						'type_slug' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'description'       => __( 'Listing type slug for imported listings.', 'wb-listora' ),
						),
						'mapping'   => array(
							// JSON-encoded column->field map carried inside the
							// multipart body (FormData cannot nest objects), so
							// accept a string and decode it in the handler.
							'type'        => array( 'string', 'object' ),
							'required'    => true,
							'description' => __( 'Column index to field key mapping, JSON-encoded.', 'wb-listora' ),
						),
					),
				),
			)
		);
	}

	/**
	 * REST handler: stage an uploaded CSV and queue a background import run.
	 *
	 * Mirrors the validation the synchronous Import_Export_Controller applies
	 * (file presence, MIME allowlist, upload-error guard, mapping decode) so
	 * the two import paths reject the same malformed input identically, then
	 * hands off to {@see self::queue_file()} and returns the run_id + total.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_queue_csv( $request ) {
		$files  = $request->get_file_params();
		$failed = wb_listora_upload_error( $files['file'] ?? null, 'listora_import_upload_error' );
		if ( $failed ) {
			return $failed;
		}

		if ( empty( $files['file'] ) || empty( $files['file']['tmp_name'] ) ) {
			return new \WP_Error(
				'listora_import_no_file',
				__( 'No CSV file uploaded. Send the file as "file" in multipart/form-data.', 'wb-listora' ),
				array( 'status' => 400 )
			);
		}

		$file = $files['file'];

		$mime_types = array( 'text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel' );
		if ( ! empty( $file['type'] ) && ! in_array( $file['type'], $mime_types, true ) ) {
			return new \WP_Error(
				'listora_import_invalid_type',
				__( 'Invalid file type. Please upload a CSV file.', 'wb-listora' ),
				array( 'status' => 400 )
			);
		}

		$type_slug = sanitize_text_field( (string) $request->get_param( 'type_slug' ) );

		$mapping = $request->get_param( 'mapping' );
		if ( is_string( $mapping ) ) {
			$decoded = json_decode( $mapping, true );
			$mapping = is_array( $decoded ) ? $decoded : array();
		}
		if ( ! is_array( $mapping ) || empty( $mapping ) ) {
			return new \WP_Error(
				'listora_import_invalid_mapping',
				__( 'Invalid or empty column mapping. Map at least one column to a listing field.', 'wb-listora' ),
				array( 'status' => 400 )
			);
		}

		$total  = self::count_csv_rows( (string) $file['tmp_name'] );
		$run_id = self::queue_file( 'csv', (string) $file['tmp_name'], $type_slug, $mapping, $total );

		if ( is_wp_error( $run_id ) ) {
			return $run_id;
		}

		$progress = self::get_progress( $run_id );

		return new \WP_REST_Response(
			array(
				'run_id'   => $run_id,
				'total'    => $total,
				'status'   => is_array( $progress ) ? ( $progress['status'] ?? self::STATUS_QUEUED ) : self::STATUS_QUEUED,
				'done'     => is_array( $progress ) ? (bool) ( $progress['done'] ?? false ) : false,
				'imported' => is_array( $progress ) ? (int) ( $progress['imported'] ?? 0 ) : 0,
			),
			200
		);
	}

	/**
	 * Count data rows in a CSV (excluding the header) for the progress total.
	 *
	 * @param string $path Path to the readable CSV file.
	 * @return int
	 */
	private static function count_csv_rows( string $path ): int {
		if ( '' === $path || ! is_readable( $path ) ) {
			return 0;
		}
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- streams a large import file line by line, WP_Filesystem has no stream API.
		if ( false === $handle ) {
			return 0;
		}
		fgetcsv( $handle, null, ',', '"', '\\' ); // Discard header.
		$count = 0;
		while ( false !== fgetcsv( $handle, null, ',', '"', '\\' ) ) {
			++$count;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the stream opened above.
		return $count;
	}

	/**
	 * REST handler for the progress poll.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_progress( $request ) {
		$run_id   = self::sanitize_run_id( (string) $request->get_param( 'run_id' ) );
		$progress = self::get_progress( $run_id );

		if ( null === $progress ) {
			return self::run_not_found();
		}

		return new \WP_REST_Response( $progress, 200 );
	}

	/**
	 * REST handler: continue a failed file import. Answers with the progress of the run, like the poll.
	 *
	 * @since 2.3.0
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_continue( $request ) {
		$result = self::continue_run( (string) $request->get_param( 'run_id' ) );
		return is_wp_error( $result ) ? $result : self::rest_progress( $request );
	}

	/**
	 * The answer for an unknown run.
	 *
	 * @return \WP_Error
	 */
	private static function run_not_found(): \WP_Error {
		return new \WP_Error(
			'listora_import_run_not_found',
			__( 'Import run not found. It may have completed and been cleaned up.', 'wb-listora' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Permission check for the progress endpoint — same `manage_options`
	 * gate as the import controller, returning WP_Error so headless clients
	 * branch on a single error-code enum.
	 *
	 * @return true|\WP_Error
	 */
	public static function progress_permissions() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'listora_unauthorized',
				__( 'You do not have permission to perform this action.', 'wb-listora' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error(
				'listora_forbidden',
				__( 'You do not have permission to perform this action.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	// ─── State helpers ───

	/**
	 * Create a new run option and return its run_id.
	 *
	 * @param array<string,mixed> $seed Initial state fields.
	 * @return string The run_id.
	 */
	private static function new_run( array $seed ): string {
		$run_id = $seed['run_id'] ?? self::generate_run_id();

		$state = wp_parse_args(
			$seed,
			array(
				'run_id'     => $run_id,
				'status'     => self::STATUS_QUEUED,
				'processed'  => 0,
				'imported'   => 0,
				'skipped'    => 0,
				'errors'     => 0,
				'created'    => array(),
				'seen'       => array(),
				'messages'   => array(),
				'started_at' => time(),
				'user_id'    => get_current_user_id(),
			)
		);

		self::put_state( $run_id, $state );

		return $run_id;
	}

	/**
	 * Decide between the AS-batched path and the synchronous fallback, then
	 * kick off whichever applies. Returns the run_id either way.
	 *
	 * @param string $run_id Run identifier.
	 * @return string
	 */
	private static function dispatch( string $run_id ): string {
		$state = self::get_state( $run_id );
		if ( null === $state ) {
			return $run_id;
		}

		Cron_Scheduler::schedule_single( self::HOOK_WATCH, array( $run_id ), self::WATCH_AFTER, self::GROUP );

		$total     = (int) ( $state['total'] ?? 0 );
		$use_async = Cron_Scheduler::has_action_scheduler() && $total > self::SYNC_THRESHOLD;

		/**
		 * Filter whether a given run executes asynchronously over Action
		 * Scheduler. Returning false forces the synchronous fallback.
		 *
		 * @param bool                $use_async Whether to run async.
		 * @param array<string,mixed> $state     The run state.
		 */
		$use_async = (bool) apply_filters( 'wb_listora_bg_import_use_async', $use_async, $state );

		if ( $use_async ) {
			self::enqueue_batch( $run_id );
			self::start_queue();
			return $run_id;
		}

		// Synchronous fallback — drain the run inline, then finalize.
		self::run_synchronously( $run_id );
		return $run_id;
	}

	/**
	 * Let the queue start now, not at the next cron run.
	 *
	 * @return void
	 */
	private static function start_queue(): void {
		if ( class_exists( 'ActionScheduler_AsyncRequest_QueueRunner' ) && class_exists( 'ActionScheduler' ) ) {
			( new \ActionScheduler_AsyncRequest_QueueRunner( \ActionScheduler::store() ) )->maybe_dispatch();
		}
	}

	/**
	 * Drain a run inline (no AS), used for tiny packs or AS-less installs.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function run_synchronously( string $run_id ): void {
		$guard = 0;
		do {
			$state = self::get_state( $run_id );
			if ( null === $state ) {
				return;
			}
			$state['status']  = self::STATUS_RUNNING;
			$state['working'] = true;
			self::put_state( $run_id, $state );

			try {
				$has_more = self::process_unit( $run_id, $state );
			} catch ( \Throwable $e ) {
				self::append_message( $run_id, $e->getMessage() );
				self::bump( $run_id, 'errors', 1 );
				self::mark_failed( $run_id );
				return;
			}
			++$guard;
		} while ( $has_more && $guard < 10000 );

		// A chunk processor may have marked the run failed mid-chunk (e.g.
		// missing source file) — don't overwrite that with DONE.
		$state = self::get_state( $run_id );
		if ( null !== $state && self::STATUS_FAILED === ( $state['status'] ?? '' ) ) {
			return;
		}

		self::run_finalize( $run_id );
	}

	/**
	 * Queue the next batch action for a run (idempotent — won't double-queue).
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function enqueue_batch( string $run_id ): void {
		// Delegates to the Cron_Scheduler abstraction, which is idempotent on
		// the AS path and falls back to a WP-Cron single event when Action
		// Scheduler is absent — so a chained batch still advances on a
		// Free-only install rather than stalling.
		Cron_Scheduler::enqueue_async( self::HOOK_BATCH, array( $run_id ), self::GROUP );
	}

	/**
	 * Queue the finalize (index rebuild) action for a run.
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function enqueue_finalize( string $run_id ): void {
		Cron_Scheduler::enqueue_async( self::HOOK_FINALIZE, array( $run_id ), self::GROUP );
	}

	/**
	 * Read run state.
	 *
	 * @param string $run_id Run identifier.
	 * @return array<string,mixed>|null
	 */
	private static function get_state( string $run_id ): ?array {
		$run_id = self::sanitize_run_id( $run_id );
		if ( '' === $run_id ) {
			return null;
		}
		$state = get_option( self::STATE_PREFIX . $run_id, null );
		return is_array( $state ) ? $state : null;
	}

	/**
	 * Write run state. Stored with autoload off — these are large, transient
	 * blobs that must not bloat the alloptions cache.
	 *
	 * @param string              $run_id Run identifier.
	 * @param array<string,mixed> $state  Full state to persist.
	 * @return void
	 */
	private static function put_state( string $run_id, array $state ): void {
		$run_id = self::sanitize_run_id( $run_id );
		if ( '' === $run_id ) {
			return;
		}
		$state['active_at'] = time();
		update_option( self::STATE_PREFIX . $run_id, $state, false );
	}

	/**
	 * Note the rows done in this chunk. Apart from the run state, which holds every row of
	 * the import and is too big to write once per row.
	 *
	 * @param string              $run_id Run identifier.
	 * @param array<string,mixed> $done   Position, counters and new listings of this chunk.
	 * @return void
	 */
	private static function note_rows( string $run_id, array $done ): void {
		update_option( self::STATE_PREFIX . $run_id . self::ROWS_SUFFIX, $done + array( 'active_at' => time() ), false );
	}

	/**
	 * Move the noted rows into the run state. Safe to repeat: rows already in it are not counted twice.
	 *
	 * @param string $run_id Run identifier.
	 * @return array<string,mixed>|null The run state.
	 */
	private static function save_rows( string $run_id ): ?array {
		$state = self::get_state( $run_id );
		$done  = get_option( self::STATE_PREFIX . $run_id . self::ROWS_SUFFIX );
		if ( null === $state || ! is_array( $done ) ) {
			return $state;
		}

		$rows = $done['cursor'] - (int) ( $state['cursor'] ?? 0 );
		if ( $rows > 0 ) {
			$state['cursor']        = $done['cursor'];
			$state['processed']     = (int) ( $state['processed'] ?? 0 ) + $rows;
			$state['seen']          = (array) ( $state['seen'] ?? array() ) + $done['seen'];
			$state['created']       = array_merge( (array) ( $state['created'] ?? array() ), array_values( $done['seen'] ) );
			$state['unfinished']    = $done['unfinished'];
			$state['chunk_retries'] = 0;
			foreach ( array( 'imported', 'skipped', 'errors' ) as $counter ) {
				$state[ $counter ] = (int) ( $state[ $counter ] ?? 0 ) + $done[ $counter ];
			}
			self::put_state( $run_id, $state );
		}
		delete_option( self::STATE_PREFIX . $run_id . self::ROWS_SUFFIX );
		return $state;
	}

	/**
	 * Increment a numeric counter in the freshest run state.
	 *
	 * @param string $run_id Run identifier.
	 * @param string $key    Counter key.
	 * @param int    $by     Amount to add.
	 * @return void
	 */
	private static function bump( string $run_id, string $key, int $by ): void {
		$state = self::get_state( $run_id );
		if ( null === $state ) {
			return;
		}
		$state[ $key ] = (int) ( $state[ $key ] ?? 0 ) + $by;
		self::put_state( $run_id, $state );
	}

	/**
	 * Append a capped message to the run log (keeps the last 50).
	 *
	 * @param string $run_id  Run identifier.
	 * @param string $message Message text.
	 * @return void
	 */
	private static function append_message( string $run_id, string $message ): void {
		$state = self::get_state( $run_id );
		if ( null === $state ) {
			return;
		}
		$messages          = (array) ( $state['messages'] ?? array() );
		$messages[]        = sanitize_text_field( $message );
		$state['messages'] = array_slice( $messages, -50 );
		self::put_state( $run_id, $state );
	}

	/**
	 * Mark a run failed. The file of a file import is kept for {@see self::KEEP_FAILED}, see continue_run().
	 *
	 * @param string $run_id Run identifier.
	 * @return void
	 */
	private static function mark_failed( string $run_id ): void {
		$state = self::get_state( $run_id );
		if ( null === $state ) {
			return;
		}
		$state['failed_finalizing'] = self::STATUS_FINALIZE === $state['status'];
		$state['status']            = self::STATUS_FAILED;
		$state['failed_at']         = time();

		$keep = self::is_file_run( $state ) && file_exists( $state['source'] );
		if ( $keep ) {
			$active = $state['source'];
			$kept   = dirname( $active ) . '/' . self::FAILED_PREFIX . basename( $active );
			$keep   = self::copy_sealed( $active, $kept, true );
			if ( $keep ) {
				$state['source'] = $kept;
			}
		}
		self::put_state( $run_id, $state );
		if ( isset( $active ) ) {
			wp_delete_file( $active ); // Kept or not: never leave a file nobody would find again.
		}
		if ( $keep ) {
			Cron_Scheduler::schedule_single( self::HOOK_EXPIRE, array( $run_id ), self::KEEP_FAILED, self::GROUP );
		}
	}

	// ─── Small utilities ───

	/**
	 * Generate a URL-safe opaque run identifier.
	 *
	 * @return string
	 */
	private static function generate_run_id(): string {
		return substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 20 );
	}

	/**
	 * Sanitize a run_id to the generated alphabet (alphanumeric).
	 *
	 * @param string $run_id Raw run_id.
	 * @return string
	 */
	public static function sanitize_run_id( $run_id ): string {
		return preg_replace( '/[^A-Za-z0-9]/', '', (string) $run_id );
	}

	/**
	 * Deterministic fingerprint for a source row, used for idempotency.
	 *
	 * @param string              $kind      Import kind.
	 * @param string              $type_slug Listing type slug.
	 * @param array<string,mixed> $data      Mapped row data.
	 * @return string
	 */
	private static function row_hash( string $kind, string $type_slug, array $data ): string {
		ksort( $data );
		return md5( $kind . '|' . $type_slug . '|' . wp_json_encode( $data ) );
	}

	/**
	 * Count published + draft listings (used to estimate demo-pack output).
	 *
	 * @return int
	 */
	private static function count_listings(): int {
		$counts = (array) wp_count_posts( 'listora_listing' );
		$total  = 0;
		foreach ( array( 'publish', 'draft', 'pending', 'private' ) as $status ) {
			$total += (int) ( $counts[ $status ] ?? 0 );
		}
		return $total;
	}

	/**
	 * Copy a transient upload into the uploads dir so it survives past the
	 * request. Returns the stable path or a WP_Error.
	 *
	 * @param string $file_path Source (often a PHP upload tmp file).
	 * @param string $kind      Import kind (for the extension).
	 * @return string|\WP_Error
	 */
	private static function stash_source_file( string $file_path, string $kind ) {
		if ( '' === $file_path || ! is_readable( $file_path ) ) {
			return new \WP_Error(
				'listora_import_unreadable_source',
				__( 'The import source file could not be read.', 'wb-listora' ),
				array( 'status' => 400 )
			);
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new \WP_Error( 'listora_import_no_uploads', (string) $uploads['error'], array( 'status' => 500 ) );
		}

		$dir = trailingslashit( $uploads['basedir'] ) . 'wb-listora-import';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error(
				'listora_import_mkdir_failed',
				__( 'Could not create the import staging directory.', 'wb-listora' ),
				array( 'status' => 500 )
			);
		}

		\WBListora\Core\Claim_Proofs::protect( $dir ); // The files can hold contact details.
		// Deactivating the plugin removes the job that deletes the file of a failed import.
		foreach ( glob( trailingslashit( $dir ) . self::FAILED_PREFIX . '*' ) ?: array() as $old ) {
			if ( filemtime( $old ) <= time() - self::KEEP_FAILED ) {
				self::delete_kept( $old );
			}
		}

		$ext  = ( 'json' === $kind ) ? 'jsonl' : 'csv';
		$dest = trailingslashit( $dir ) . 'src-' . self::generate_run_id() . '.' . $ext;

		// JSON is normalized to JSON Lines (one listing per line) once, here at
		// stage time, so every subsequent batch streams the file instead of
		// decoding the whole document per chunk. CSV already streams, so it is
		// copied verbatim.
		if ( 'json' === $kind ) {
			return self::stage_json_as_jsonl( $file_path, $dest );
		}

		if ( ! @copy( $file_path, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- copy failure is handled by the return check below.
			return new \WP_Error(
				'listora_import_copy_failed',
				__( 'Could not stage the import file for background processing.', 'wb-listora' ),
				array( 'status' => 500 )
			);
		}

		return $dest;
	}

	/**
	 * Decode an uploaded JSON document a single time and re-emit it as JSON
	 * Lines (one compact object per line) so the background reader can stream it
	 * per batch. The one decode is bounded by a filterable byte ceiling to keep
	 * a pathological upload from exhausting memory — above the ceiling the
	 * caller is told to split the file or use CSV, which streams natively.
	 *
	 * @param string $src  Uploaded JSON file path.
	 * @param string $dest Destination .jsonl path.
	 * @return string|\WP_Error Destination path on success, WP_Error otherwise.
	 */
	private static function stage_json_as_jsonl( string $src, string $dest ) {
		/**
		 * Maximum byte size of a JSON import decoded in a single pass. A larger
		 * document should be split or exported as CSV, which streams row-by-row
		 * and has no equivalent in-memory ceiling. Set to 0 to disable the guard.
		 *
		 * @param int $max_bytes Default 64 MiB.
		 */
		$max_bytes = (int) apply_filters( 'wb_listora_import_json_max_bytes', 64 * MB_IN_BYTES );
		$size      = (int) @filesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- missing file reads as size 0 and is handled below.
		if ( $max_bytes > 0 && $size > $max_bytes ) {
			return new \WP_Error(
				'listora_import_json_too_large',
				sprintf(
					/* translators: %s: human-readable size limit. */
					__( 'This JSON file is too large to import safely. Split it into smaller files or export as CSV (limit: %s).', 'wb-listora' ),
					size_format( $max_bytes )
				),
				array( 'status' => 413 )
			);
		}

		$raw = file_get_contents( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local staged import file.
		if ( false === $raw ) {
			return new \WP_Error(
				'listora_import_read_failed',
				__( 'Could not read the uploaded JSON file.', 'wb-listora' ),
				array( 'status' => 500 )
			);
		}

		$decoded = json_decode( $raw, true );
		unset( $raw ); // Free the source string before writing the JSONL output.
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error(
				'listora_import_invalid_json',
				__( 'The uploaded file is not valid JSON.', 'wb-listora' ),
				array( 'status' => 400 )
			);
		}
		// Accept either a top-level array or a { listings: [...] } envelope.
		if ( isset( $decoded['listings'] ) && is_array( $decoded['listings'] ) ) {
			$decoded = $decoded['listings'];
		}

		$handle = fopen( $dest, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- writes the staged file line by line, WP_Filesystem has no stream API.
		if ( false === $handle ) {
			return new \WP_Error(
				'listora_import_stage_failed',
				__( 'Could not stage the import file for background processing.', 'wb-listora' ),
				array( 'status' => 500 )
			);
		}
		foreach ( array_values( $decoded ) as $row ) {
			fwrite( $handle, wp_json_encode( $row ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- writes the staged file line by line, WP_Filesystem has no stream API.
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the stream opened above.

		return $dest;
	}

	/**
	 * Normalize a column/field mapping to int keys + sanitized values.
	 *
	 * @param array<int|string,string> $mapping Raw mapping.
	 * @return array<int,string>
	 */
	private static function sanitize_mapping( array $mapping ): array {
		$clean = array();
		foreach ( $mapping as $col => $field ) {
			$clean[ (int) $col ] = sanitize_text_field( (string) $field );
		}
		return $clean;
	}

	/**
	 * Ensure the demo seeder class is loaded (it lives outside the autoload
	 * tree under demo/).
	 *
	 * @return void
	 */
	private static function ensure_demo_seeder(): void {
		if ( class_exists( '\WBListora\Demo\Demo_Seeder' ) ) {
			return;
		}
		$file = WB_LISTORA_PLUGIN_DIR . 'demo/class-demo-seeder.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
}
