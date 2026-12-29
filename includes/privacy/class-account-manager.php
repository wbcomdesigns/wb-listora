<?php
/**
 * Account lifecycle — deactivation (reversible) and deletion (irreversible).
 *
 * DEACTIVATE destroys nothing: listings leave the directory and each records
 * its prior status, which reactivation restores exactly (blanket-publishing
 * would let a `pending` listing skip moderation).
 *
 * DELETE really deletes (App Store Guideline 5.1.1(v) rejects deactivate-only):
 * the erasure map runs and `wp_delete_user()` removes the user row, so
 * pointer-only tables may be retained here but not on the Erase Personal Data
 * path. See `privacy-helpers.php` for the two-path model.
 *
 * @package WBListora\Privacy
 * @since   1.2.3
 */

namespace WBListora\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Deactivates, reactivates, and deletes member accounts.
 */
class Account_Manager {

	/**
	 * Post meta key holding a listing's status from before account deactivation.
	 *
	 * Present ONLY on listings this flow actually transitioned. Its presence is
	 * the marker that says "we changed this one, and here is what to put back".
	 */
	const LISTING_PRIOR_STATUS_META = '_listora_account_deactivated_prior_status';

	/**
	 * User meta key: unix timestamp of when the account was deactivated.
	 */
	const DEACTIVATED_META = '_listora_account_deactivated';

	/**
	 * Rows processed per batch by the generic erasure executor.
	 *
	 * Bounds memory + lock time for members with very large histories.
	 */
	const ERASE_BATCH = 500;

	/**
	 * Deactivate an account: hide the profile, unpublish listings, retain all data.
	 *
	 * Idempotent — deactivating an already-deactivated account is a no-op that
	 * reports success, so a double-tapped button can't corrupt the saved prior
	 * statuses (the second pass would otherwise record `listora_deactivated` as
	 * the "prior" status and make reactivation a no-op).
	 *
	 * @since 1.2.3
	 *
	 * @param int $user_id User to deactivate.
	 * @return array|\WP_Error Result payload, or WP_Error on failure.
	 */
	public static function deactivate( $user_id ) {
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );

		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error(
				'listora_not_found',
				__( 'Account not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		if ( wb_listora_is_account_deactivated( $user_id ) ) {
			return array(
				'deactivated'         => true,
				'already_deactivated' => true,
				'listings_hidden'     => 0,
				'message'             => __( 'Your account is already deactivated.', 'wb-listora' ),
			);
		}

		// A restore still running after a cancelled deletion would put back what this takes offline.
		Account_Deletion::drop_restore( $user_id );
		$hidden = self::hide_listings( $user_id );

		update_user_meta( $user_id, self::DEACTIVATED_META, time() );

		/**
		 * Fires after a member's account is deactivated.
		 *
		 * Pro and integrations hook here to hide their own surfaces (BuddyPress
		 * profile, directories, digests). Everything is retained and reversible —
		 * listeners must HIDE, never destroy.
		 *
		 * @since 1.2.3
		 *
		 * @param int $user_id         The deactivated user's ID.
		 * @param int $listings_hidden Number of listings taken out of the directory.
		 */
		do_action( 'wb_listora_account_deactivated', $user_id, $hidden );

		return array(
			'deactivated'         => true,
			'already_deactivated' => false,
			'listings_hidden'     => $hidden,
			'message'             => __( 'Your account has been deactivated. Your listings are hidden from the directory and nothing has been deleted - sign in and reactivate at any time to restore everything.', 'wb-listora' ),
		);
	}

	/**
	 * Reactivate a previously deactivated account — the proof that deactivation
	 * was reversible.
	 *
	 * Restores each listing to the EXACT status recorded at deactivation time.
	 *
	 * @since 1.2.3
	 *
	 * @param int $user_id User to reactivate.
	 * @return array|\WP_Error Result payload, or WP_Error on failure.
	 */
	public static function reactivate( $user_id ) {
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );

		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error(
				'listora_not_found',
				__( 'Account not found.', 'wb-listora' ),
				array( 'status' => 404 )
			);
		}

		if ( ! wb_listora_is_account_deactivated( $user_id ) ) {
			return array(
				'reactivated'       => true,
				'already_active'    => true,
				'listings_restored' => 0,
				'message'           => __( 'Your account is already active.', 'wb-listora' ),
			);
		}

		$restored = self::restore_listings( $user_id );

		delete_user_meta( $user_id, self::DEACTIVATED_META );

		/**
		 * Fires after a member's account is reactivated.
		 *
		 * @since 1.2.3
		 *
		 * @param int $user_id           The reactivated user's ID.
		 * @param int $listings_restored Number of listings returned to their prior status.
		 */
		do_action( 'wb_listora_account_reactivated', $user_id, $restored );

		return array(
			'reactivated'       => true,
			'already_active'    => false,
			'listings_restored' => $restored,
			'message'           => __( 'Welcome back - your account is active again and your listings have been restored.', 'wb-listora' ),
		);
	}

	/**
	 * Take a member's listings out of the public directory, remembering where
	 * each one came from.
	 *
	 * Deactivation sweeps public statuses (`listora_expired` too: it stays reachable by direct URL). The deletion
	 * pause also sweeps `pending`, so a waiting listing can't be approved.
	 *
	 * @param int      $user_id    Owner.
	 * @param string[] $post_types Post types to sweep. Default: listings.
	 * @param int      $limit      Listings this call (a page of the delete job's pause); 0 = all.
	 * @param string[] $statuses   Statuses to sweep instead of the deactivation filter's.
	 * @param callable $keep_going Asked before each listing; false stops the sweep (the pause was cancelled meanwhile).
	 * @param int      $tried      Set to the listings it tried, so a caller tells "none left" from "none would move".
	 * @return int Number of listings transitioned.
	 */
	public static function hide_listings( $user_id, array $post_types = array( 'listora_listing' ), int $limit = 0, array $statuses = array(), ?callable $keep_going = null, int &$tried = 0 ) {
		/**
		 * Filters which listing statuses account deactivation takes offline.
		 *
		 * @since 1.2.3
		 *
		 * @param array<int, string> $statuses Publicly-visible statuses to sweep.
		 * @param int                $user_id  Owner being deactivated.
		 */
		$statuses = $statuses ? $statuses : (array) apply_filters(
			'wb_listora_account_deactivate_listing_statuses',
			array( 'publish', 'listora_expired' ),
			$user_id
		);

		// ponytail: deactivation hides every listing in its own request; the deletion pause pages it in its job.
		$listing_ids = self::get_listing_ids( $user_id, $statuses, $post_types, $limit );
		$hidden      = 0;

		foreach ( $listing_ids as $listing_id ) {
			if ( $keep_going && ! $keep_going() ) {
				break;
			}
			++$tried;
			$post = get_post( $listing_id );
			if ( ! $post ) {
				continue;
			}

			// Record where it came from BEFORE changing it — this meta is the
			// entire basis of reversibility.
			update_post_meta( $listing_id, self::LISTING_PRIOR_STATUS_META, $post->post_status );

			$result = wp_update_post(
				array(
					'ID'          => $listing_id,
					'post_status' => 'listora_deactivated',
				),
				true
			);

			if ( is_wp_error( $result ) || 'listora_deactivated' !== get_post_status( $listing_id ) ) {
				// Couldn't transition it (an error, or the status map kept it): drop the marker so reactivation
				// doesn't later "restore" a listing we never actually changed.
				delete_post_meta( $listing_id, self::LISTING_PRIOR_STATUS_META );
				continue;
			}

			++$hidden;
		}

		return $hidden;
	}

	/**
	 * The status a listing had before deactivation or the deletion pause took it offline, or '' when it carries no
	 * marker. Only a status the plugin recognises, so a corrupted or hand-edited value never injects a post_status.
	 *
	 * @param int $listing_id Listing.
	 * @return string
	 */
	public static function prior_status( int $listing_id ): string {
		$prior = get_post_meta( $listing_id, self::LISTING_PRIOR_STATUS_META, true );
		return is_string( $prior ) && '' !== $prior && array_key_exists( $prior, \WBListora\Workflow\Status_Manager::get_statuses() ) ? $prior : '';
	}

	/**
	 * Put the member's listings back exactly as they were.
	 *
	 * Driven by the recorded prior-status meta, NOT by a blanket transition to
	 * `publish`. Only listings carrying the marker are touched.
	 *
	 * @param int      $user_id    Owner.
	 * @param string[] $post_types Post types to restore. Default: listings.
	 * @param int      $limit      Listings this call (a page of a cancelled deletion's restore); 0 = all.
	 * @param int      $tried      Set to the listings it tried, so a caller tells "none left" from "none would move".
	 * @return int Number of listings restored.
	 */
	public static function restore_listings( $user_id, array $post_types = array( 'listora_listing' ), int $limit = 0, int &$tried = 0 ) {
		// A page only looks at listings that carry the marker, so one the member deactivated themselves (no marker,
		// left alone) never fills every page.
		$listing_ids = self::get_listing_ids( $user_id, array( 'listora_deactivated' ), $post_types, $limit, $limit > 0 ? self::LISTING_PRIOR_STATUS_META : '' );
		$restored    = 0;

		foreach ( $listing_ids as $listing_id ) {
			// No marker → the member deactivated this listing themselves before
			// closing their account. Their choice stands; leave it alone.
			$prior = self::prior_status( $listing_id );
			if ( '' === $prior ) {
				delete_post_meta( $listing_id, self::LISTING_PRIOR_STATUS_META );
				continue;
			}
			++$tried;

			$result = wp_update_post(
				array(
					'ID'          => $listing_id,
					'post_status' => $prior,
				),
				true
			);

			if ( is_wp_error( $result ) ) {
				continue;
			}

			delete_post_meta( $listing_id, self::LISTING_PRIOR_STATUS_META );
			++$restored;
		}

		return $restored;
	}

	/**
	 * Fetch a member's listing IDs for the given statuses.
	 *
	 * Uses a bounded, ID-only query — an account with thousands of listings must
	 * never load full post objects into memory.
	 *
	 * @param int                $user_id    Owner.
	 * @param array<int, string> $statuses   Post statuses to match.
	 * @param array<int, string> $post_types Post types to match.
	 * @param int                $limit      Most ids; 0 = all.
	 * @param string             $meta_key   Only listings that carry this meta key; '' = any.
	 * @return array<int, int> Listing IDs.
	 */
	private static function get_listing_ids( $user_id, array $statuses, array $post_types = array( 'listora_listing' ), int $limit = 0, string $meta_key = '' ) {
		if ( empty( $statuses ) ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'              => $post_types,
				'author'                 => (int) $user_id,
				'post_status'            => $statuses,
				'posts_per_page'         => $limit > 0 ? $limit : -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'suppress_filters'       => false,
			) + ( '' !== $meta_key ? array( 'meta_key' => $meta_key ) : array() ) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a page of one member's own listings.
		);

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Delete a member's account.
	 *
	 * @since 1.2.3
	 * @deprecated 2.3.1 The member's own deletion waits and runs in steps: Account_Deletion::request_account_deletion().
	 *
	 * @param int $user_id User to delete.
	 * @return array|\WP_Error Where the deletion stands, or WP_Error.
	 */
	public static function delete( $user_id ) {
		_doing_it_wrong( __METHOD__, esc_html__( 'Use \WBListora\Privacy\Account_Deletion::request_account_deletion(): the account is paused, then deleted in steps after the wait.', 'wb-listora' ), '2.3.1' );
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'listora_not_found', __( 'Account not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		return Account_Deletion::request_account_deletion( $user );
	}

	/**
	 * Whether a Listora account deletion is driving the registered erasers.
	 *
	 * @since 1.2.3
	 * @deprecated 2.3.1 Account deletions no longer run the erasers; Account_Deletion's job erases by user id.
	 *
	 * @return bool Always false.
	 */
	public static function is_deleting_account(): bool {
		_doing_it_wrong( __METHOD__, esc_html__( 'Account deletions no longer run the personal-data erasers.', 'wb-listora' ), '2.3.1' );
		return false;
	}

	/**
	 * Erase a member's Listora data when WordPress deletes the account.
	 *
	 * @since 2.2.0
	 * @deprecated 2.3.1 Account_Deletion::queue_user_erase() queues the job on delete_user.
	 *
	 * @param int $user_id User about to be deleted.
	 * @return void
	 */
	public static function erase_on_user_delete( $user_id ): void {
		_doing_it_wrong( __METHOD__, esc_html__( 'Account_Deletion::queue_user_erase() runs on delete_user.', 'wb-listora' ), '2.3.1' );
		Account_Deletion::queue_user_erase( (int) $user_id );
	}

	/**
	 * Execute the erasure map's `account_eraser` entries for one path.
	 *
	 * Generic by design: it reads table, column, strategy and replacements from
	 * the map and emits plain SQL. It never names a table in its own code, which
	 * is what lets Pro declare Pro-owned tables through the filter without Free
	 * ever referencing them.
	 *
	 * @param int    $user_id Data subject.
	 * @param string $path    `on_account_deletion` or `on_privacy_erasure`.
	 * @param int    $limit   Rows per table for one page of a paged erase (Account_Deletion's job); 0 = every row.
	 * @return array<string, int> Rows affected, keyed by table short-name.
	 */
	public static function run_erasure_map( $user_id, $path, int $limit = 0 ) {
		$results = array();
		foreach ( self::map_plans( (int) $user_id, $path ) as $key => $plan ) {
			$results[ $key ] = 'delete' === $plan['strategy']
				? self::delete_rows( $plan['table'], $plan['column'], (int) $user_id, $limit )
				: self::anonymize_rows( $plan['table'], $plan['column'], (int) $user_id, $plan['columns'], $limit );
		}
		return $results;
	}

	/**
	 * Whether any `account_eraser` table of the account-deletion plan still holds a row to delete, or one not
	 * anonymised yet, for this member. The same walk as run_erasure_map(), probing instead of writing.
	 *
	 * @since 2.3.1
	 *
	 * @param int $user_id Data subject.
	 * @return bool
	 */
	public static function map_rows_remain( int $user_id ): bool {
		global $wpdb;
		foreach ( self::map_plans( $user_id, 'on_account_deletion' ) as $plan ) {
			if ( ! self::table_exists( $plan['table'] ) ) {
				continue;
			}
			$where = $wpdb->prepare( "{$plan['column']} = %d", $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated identifier.
			if ( 'anonymize' === $plan['strategy'] ) {
				$same = self::already_anonymised( $plan['columns'] );
				if ( '' === $same ) {
					continue;
				}
				$where .= " AND NOT ( {$same} )";
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- validated identifiers, prepared values.
			if ( $wpdb->get_var( "SELECT 1 FROM {$plan['table']} WHERE {$where} LIMIT 1" ) ) { // gate-ok: $where is prepared above, the names come from the plugin's own table map.
				return true;
			}
		}
		return false;
	}

	/**
	 * The map's `account_eraser` delete and anonymize plans for one path, with validated identifiers.
	 *
	 * Generic by design: it never names a table in its own code, which is what lets Pro declare Pro-owned tables
	 * through the filter without Free ever referencing them.
	 *
	 * @param int    $user_id Data subject.
	 * @param string $path    `on_account_deletion` or `on_privacy_erasure`.
	 * @return array<string, array{table: string, column: string, strategy: string, columns: array<string, mixed>}>
	 */
	private static function map_plans( int $user_id, $path ): array {
		global $wpdb;
		$plans = array();
		if ( $user_id <= 0 ) {
			return $plans;
		}
		foreach ( wb_listora_get_erasure_map() as $key => $entry ) {
			$plan     = isset( $entry[ $path ] ) && is_array( $entry[ $path ] ) ? $entry[ $path ] : array();
			$strategy = (string) ( $plan['strategy'] ?? 'retain' );
			// `privacy_eraser` entries run in the registered WP erasers, `listing_lifecycle` ones through the listing's hooks.
			if ( 'account_eraser' !== ( $plan['handled_by'] ?? 'none' ) || ! in_array( $strategy, array( 'delete', 'anonymize' ), true ) ) {
				continue;
			}
			$table_key = (string) ( $entry['table'] ?? $key );
			// The match column is the FIRST declared user column; secondary ones (claims.reviewed_by) are someone else.
			$column = (string) ( ( (array) ( $entry['user_columns'] ?? array( 'user_id' ) ) )[0] ?? 'user_id' );
			// The map is filterable, so a bad third-party entry must not reach SQL.
			if ( ! self::is_safe_identifier( $table_key ) || ! self::is_safe_identifier( $column ) ) {
				continue;
			}
			$plans[ (string) $key ] = array(
				'table'    => $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $table_key,
				'column'   => $column,
				'strategy' => $strategy,
				'columns'  => (array) ( $plan['columns'] ?? array() ),
			);
		}
		return $plans;
	}

	/**
	 * SQL that is true for a row already holding every replacement value; '' when there is none to check.
	 *
	 * @param array<string, mixed> $replacements column => replacement value.
	 * @return string
	 */
	private static function already_anonymised( array $replacements ): string {
		global $wpdb;
		$same = array();
		foreach ( $replacements as $column => $value ) {
			if ( self::is_safe_identifier( $column ) ) {
				$same[] = $wpdb->prepare( "{$column} <=> " . ( is_int( $value ) ? '%d' : '%s' ), $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- validated identifier.
			}
		}
		return implode( ' AND ', $same );
	}

	/**
	 * Which tables actually still hold rows for this member under a `retain`
	 * policy.
	 *
	 * GDPR Art. 17(3) retention must be disclosed to the data subject. Counts
	 * real rows so the disclosure never claims records that don't exist.
	 *
	 * @since 1.2.3
	 *
	 * @param int    $user_id Data subject.
	 * @param string $path    `on_account_deletion` or `on_privacy_erasure`.
	 * @return array<string, int> Row counts keyed by table short-name (only non-zero).
	 */
	public static function describe_retained( $user_id, $path ) {
		global $wpdb;

		$user_id  = (int) $user_id;
		$retained = array();

		if ( $user_id <= 0 ) {
			return $retained;
		}

		foreach ( wb_listora_get_erasure_map() as $key => $entry ) {
			$plan = isset( $entry[ $path ] ) && is_array( $entry[ $path ] ) ? $entry[ $path ] : array();

			if ( ! isset( $plan['strategy'] ) || 'retain' !== $plan['strategy'] ) {
				continue;
			}

			// `listing_lifecycle` rows aren't retained PII — they mirror a
			// listing and follow it. Reporting them as "retained personal data"
			// would be misleading.
			if ( isset( $plan['handled_by'] ) && 'listing_lifecycle' === $plan['handled_by'] ) {
				continue;
			}

			$table_key = isset( $entry['table'] ) ? (string) $entry['table'] : (string) $key;
			$columns   = isset( $entry['user_columns'] ) ? (array) $entry['user_columns'] : array( 'user_id' );
			$column    = isset( $columns[0] ) ? (string) $columns[0] : 'user_id';

			if ( ! self::is_safe_identifier( $table_key ) || ! self::is_safe_identifier( $column ) ) {
				continue;
			}

			$table = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $table_key;

			if ( ! self::table_exists( $table ) ) {
				continue;
			}

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table + column are validated plugin-controlled identifiers.
					"SELECT COUNT(*) FROM {$table} WHERE {$column} = %d",
					$user_id
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( $count > 0 ) {
				$retained[ $key ] = $count;
			}
		}

		return $retained;
	}

	/**
	 * Whether a map-supplied SQL identifier is safe to interpolate.
	 *
	 * @param string $identifier Table short-name or column name.
	 * @return bool
	 */
	private static function is_safe_identifier( $identifier ) {
		return (bool) preg_match( '/^[A-Za-z0-9_]+$/', (string) $identifier );
	}

	/**
	 * Delete a member's rows from a table, in bounded batches.
	 *
	 * @param string $table       Fully-qualified table name.
	 * @param string $user_column Column holding the user ID.
	 * @param int    $user_id     Data subject.
	 * @param int    $limit       One batch of this many rows; 0 = every row.
	 * @return int Rows deleted.
	 */
	private static function delete_rows( $table, $user_column, $user_id, int $limit = 0 ) {
		global $wpdb;

		if ( ! self::table_exists( $table ) ) {
			return 0;
		}

		$total = 0;

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
			$deleted = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table + column are validated plugin-controlled identifiers, not request input.
					"DELETE FROM {$table} WHERE {$user_column} = %d LIMIT %d",
					$user_id,
					$limit > 0 ? $limit : self::ERASE_BATCH
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			$deleted = is_numeric( $deleted ) ? (int) $deleted : 0;
			$total  += $deleted;
		} while ( ! $limit && $deleted >= self::ERASE_BATCH );

		return $total;
	}

	/**
	 * Strip PII columns from a member's rows while keeping the rows themselves.
	 *
	 * @param string               $table        Fully-qualified table name.
	 * @param string               $user_column  Column holding the user ID.
	 * @param int                  $user_id      Data subject.
	 * @param array<string, mixed> $replacements column => replacement value.
	 * @param int                  $limit        Rows not yet anonymised to rewrite; 0 = every row.
	 * @return int Rows anonymised.
	 */
	private static function anonymize_rows( $table, $user_column, $user_id, array $replacements, int $limit = 0 ) {
		global $wpdb;

		if ( empty( $replacements ) || ! self::table_exists( $table ) ) {
			return 0;
		}

		$sets   = array();
		$values = array();
		foreach ( $replacements as $column => $value ) {
			if ( self::is_safe_identifier( $column ) ) {
				$sets[]   = "{$column} = " . ( is_int( $value ) ? '%d' : '%s' );
				$values[] = $value;
			}
		}

		if ( empty( $sets ) ) {
			return 0;
		}

		$values[] = $user_id;
		$where    = "{$user_column} = %d";
		if ( $limit > 0 ) {
			// One page: only rows still carrying personal data, so the next page moves on.
			$where   .= ' AND NOT ( ' . self::already_anonymised( $replacements ) . ' ) LIMIT %d';
			$values[] = $limit;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
		$updated = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table + columns are validated plugin-controlled identifiers; all VALUES are bound placeholders.
				"UPDATE {$table} SET " . implode( ', ', $sets ) . " WHERE {$where}",
				$values
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_numeric( $updated ) ? (int) $updated : 0;
	}

	/**
	 * Whether a table exists.
	 *
	 * The map may declare tables owned by a plugin that is not installed (Pro's
	 * rows on a Free-only site), so every executor call is guarded.
	 *
	 * @param string $table Fully-qualified table name.
	 * @return bool
	 */
	public static function table_exists( $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table existence probe has no WP API
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}
}
