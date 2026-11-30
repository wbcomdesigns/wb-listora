<?php
/**
 * Read/write model for the listora_space_listings table.
 *
 * A member submits a listing they own to a BuddyNext space (status 'pending');
 * the space team approves it ('approved') before it shows in that space's
 * Businesses tab. The curator can also add a listing already approved. One row
 * per (space, listing) - the UNIQUE key makes a re-submit idempotent.
 *
 * `space_id` is an OPAQUE BuddyNext id - this plugin never resolves it. All
 * authorization (who may submit, who may approve) is decided by the caller
 * (BuddyNext, via the integration); this model only stores and reads links.
 *
 * @package WB_Listora
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Business listing <-> space link store.
 */
class Space_Listings_Model {

	const STATUS_PENDING  = 'pending';
	const STATUS_APPROVED = 'approved';

	/**
	 * Most ids one call returns. approved_listing_ids() with no limit used to read every approved
	 * link of a Space; a Space with tens of thousands of businesses made that one query and one
	 * array. Callers that need more page with `$limit` and `$offset`.
	 */
	const MAX_IDS_PER_CALL = 500;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'space_listings';
	}

	/**
	 * Submit a listing to a space (pending the space team's approval).
	 * Idempotent: a re-submit of an existing (space, listing) row leaves its
	 * current status untouched.
	 *
	 * @param int $space_id   Opaque space id.
	 * @param int $listing_id Listing post id.
	 * @param int $user_id    Submitting member (the listing owner).
	 * @return bool True when a new pending row was created.
	 */
	public static function submit( $space_id, $listing_id, $user_id ) {
		global $wpdb;
		$space_id   = (int) $space_id;
		$listing_id = (int) $listing_id;
		if ( $space_id <= 0 || $listing_id <= 0 ) {
			return false;
		}
		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$done = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} ( space_id, listing_id, status, submitted_by, created_at, updated_at )
				 VALUES ( %d, %d, %s, %d, %s, %s )",
				$space_id,
				$listing_id,
				self::STATUS_PENDING,
				max( 0, (int) $user_id ),
				current_time( 'mysql', true ),
				current_time( 'mysql', true )
			)
		);

		return (int) $done > 0;
	}

	/**
	 * Approve a submission (or flip a curator's direct add to approved).
	 *
	 * @param int $space_id   Space id.
	 * @param int $listing_id Listing id.
	 * @param int $approver   Space team member approving.
	 * @return bool
	 */
	public static function approve( $space_id, $listing_id, $approver ) {
		global $wpdb;
		$space_id   = (int) $space_id;
		$listing_id = (int) $listing_id;
		if ( $space_id <= 0 || $listing_id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom plugin table, no WP API
		$updated = $wpdb->update(
			self::table(),
			array(
				'status'      => self::STATUS_APPROVED,
				'approved_by' => max( 0, (int) $approver ),
				'updated_at'  => current_time( 'mysql', true ),
			),
			array(
				'space_id'   => $space_id,
				'listing_id' => $listing_id,
			),
			array( '%s', '%d', '%s' ),
			array( '%d', '%d' )
		);

		return false !== $updated;
	}

	/**
	 * A curator places a listing straight into the showcase (skips the queue).
	 *
	 * @param int $space_id   Space id.
	 * @param int $listing_id Listing id.
	 * @param int $curator    Space team member.
	 * @return bool
	 */
	public static function add_approved( $space_id, $listing_id, $curator ) {
		self::submit( $space_id, $listing_id, $curator );
		return self::approve( $space_id, $listing_id, $curator );
	}

	/**
	 * Remove a link entirely (reject a submission, or take a listing down).
	 *
	 * @param int $space_id   Space id.
	 * @param int $listing_id Listing id.
	 * @return bool
	 */
	public static function remove( $space_id, $listing_id ) {
		global $wpdb;
		$space_id   = (int) $space_id;
		$listing_id = (int) $listing_id;
		if ( $space_id <= 0 || $listing_id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom plugin table, no WP API
		$deleted = $wpdb->delete(
			self::table(),
			array(
				'space_id'   => $space_id,
				'listing_id' => $listing_id,
			),
			array( '%d', '%d' )
		);

		return (int) $deleted > 0;
	}

	/**
	 * Approved listing ids for a space, newest first - the showcase set.
	 *
	 * @param int $space_id Space id.
	 * @param int $limit    Max rows. 0, or more than MAX_IDS_PER_CALL, returns MAX_IDS_PER_CALL.
	 * @param int $offset   Page offset.
	 * @return int[]
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function approved_listing_ids( $space_id, $limit = 0, $offset = 0 ) {
		return self::ids_by_status( $space_id, self::STATUS_APPROVED, (int) $limit, (int) $offset );
	}

	/**
	 * Pending submissions for a space (the moderation queue), newest first.
	 *
	 * @param int $space_id Space id.
	 * @param int $per_page  Rows to return; 0 returns every row (internal
	 *                       counting callers only - the REST queue always pages).
	 * @param int $offset    Rows to skip.
	 * @return array<int,array{listing_id:int,submitted_by:int,created_at:string}>
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function pending( $space_id, int $per_page = 0, int $offset = 0 ) {
		global $wpdb;
		$space_id = (int) $space_id;
		if ( $space_id <= 0 ) {
			return array();
		}
		$table = self::table();

		/*
		 * Bounded by default. `$per_page` of 0 means unbounded, for the internal
		 * callers that count rather than render.
		 */
		$per_page = max( 0, (int) $per_page );
		$offset   = max( 0, (int) $offset );

		/*
		 * listing_id is a tiebreaker, not decoration. `created_at` has
		 * one-second resolution, so several submissions in the same second sort
		 * arbitrarily - and with LIMIT/OFFSET an arbitrary sort means a row can
		 * appear on two pages while another appears on none. A curator then
		 * moderates the same submission twice and never sees the one it
		 * displaced. Caught by the pagination test, which seeds 25 rows inside
		 * one second; a bulk import does the same thing in production.
		 */
		$sql  = "SELECT listing_id, submitted_by, created_at
				   FROM {$table}
				  WHERE space_id = %d AND status = %s
				  ORDER BY created_at DESC, listing_id DESC";
		$args = array( $space_id, self::STATUS_PENDING );

		if ( $per_page > 0 ) {
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = $per_page;
			$args[] = $offset;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- custom plugin table, no WP API, table name is the site table prefix, query string came from prepare() above
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, ...$args ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL string built above from the plugin table and placeholders.
			ARRAY_A
		);

		return array_map(
			static function ( $row ) {
				return array(
					'listing_id'   => (int) $row['listing_id'],
					'submitted_by' => (int) $row['submitted_by'],
					'created_at'   => (string) $row['created_at'],
				);
			},
			(array) $rows
		);
	}

	/**
	 * Count pending submissions for a space (moderation badge).
	 *
	 * @param int $space_id Space id.
	 * @return int
	 */
	public static function pending_count( $space_id ) {
		return self::count_by_status( $space_id, self::STATUS_PENDING );
	}

	/**
	 * Count approved listings in a space (showcase pager).
	 *
	 * @param int $space_id Space id.
	 * @return int
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function approved_count( $space_id ) {
		global $wpdb;
		$space_id = (int) $space_id;
		if ( $space_id <= 0 ) {
			return 0;
		}
		$table = self::table();
		// Count only what the showcase can render - published listings - so
		// X-WP-Total never discloses rows it hides.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} s INNER JOIN {$wpdb->posts} p ON p.ID = s.listing_id WHERE s.space_id = %d AND s.status = %s AND p.post_type = %s AND p.post_status = 'publish'",
				$space_id,
				self::STATUS_APPROVED,
				'listora_listing'
			)
		);
	}

	/**
	 * Count a member's pending submissions in a space (anti-flood guard on submit).
	 *
	 * @param int $space_id Space id.
	 * @param int $user_id  Submitter.
	 * @return int
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function pending_count_for_user( $space_id, $user_id ) {
		global $wpdb;
		$space_id = (int) $space_id;
		$user_id  = (int) $user_id;
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return 0;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE space_id = %d AND submitted_by = %d AND status = %s",
				$space_id,
				$user_id,
				self::STATUS_PENDING
			)
		);
	}

	/**
	 * A listing's link status in a space, or '' when none - so the UI shows the
	 * right control (submit / pending / listed).
	 *
	 * @param int $space_id   Space id.
	 * @param int $listing_id Listing id.
	 * @return string 'pending' | 'approved' | ''.
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function status_for( $space_id, $listing_id ) {
		global $wpdb;
		$space_id   = (int) $space_id;
		$listing_id = (int) $listing_id;
		if ( $space_id <= 0 || $listing_id <= 0 ) {
			return '';
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$status = $wpdb->get_var(
			$wpdb->prepare( "SELECT status FROM {$table} WHERE space_id = %d AND listing_id = %d", $space_id, $listing_id )
		);

		return null === $status ? '' : (string) $status;
	}

	/**
	 * One member's listings in a space, pending and approved, newest first.
	 *
	 * The member is the listing's author, not `submitted_by` (a curator who adds
	 * an approved listing is its submitter). Only published listings count, as in
	 * the showcase and submit(). Two queries: the page and its COUNT.
	 *
	 * @since 2.1.1
	 *
	 * @param int $space_id Space id.
	 * @param int $user_id  Listing author.
	 * @param int $per_page Rows per page (1-100).
	 * @param int $offset   Rows to skip.
	 * @return array{rows:array<int,array{listing_id:int,status:string}>,total:int}
	 */
	public static function for_member( $space_id, $user_id, int $per_page = 20, int $offset = 0 ): array {
		global $wpdb;
		$space_id = (int) $space_id;
		$user_id  = (int) $user_id;
		$empty    = array(
			'rows'  => array(),
			'total' => 0,
		);
		if ( $space_id <= 0 || $user_id <= 0 ) {
			return $empty;
		}
		$table    = self::table();
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, $offset );
		$where    = "s.space_id = %d AND p.post_author = %d AND p.post_type = 'listora_listing' AND p.post_status = 'publish'";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- custom plugin table, no WP API, table names are the site prefix; the WHERE is fixed SQL carrying the %d placeholders.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} s INNER JOIN {$wpdb->posts} p ON p.ID = s.listing_id WHERE {$where}", $space_id, $user_id )
		);
		if ( 0 === $total ) {
			return $empty;
		}
		// listing_id breaks created_at ties, so no row repeats or goes missing between pages.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.listing_id, s.status FROM {$table} s INNER JOIN {$wpdb->posts} p ON p.ID = s.listing_id WHERE {$where} ORDER BY s.created_at DESC, s.listing_id DESC LIMIT %d OFFSET %d",
				$space_id,
				$user_id,
				$per_page,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'rows'  => array_map(
				static fn( $row ) => array(
					'listing_id' => (int) $row['listing_id'],
					'status'     => (string) $row['status'],
				),
				(array) $rows
			),
			'total' => $total,
		);
	}

	/**
	 * Link status for many listings in a space, in one query.
	 *
	 * The batch form of status_for(), for a page of listings (a picker shows 50):
	 * one indexed lookup on uniq_space_listing instead of one query per row.
	 *
	 * @since 2.1.1
	 *
	 * @param int   $space_id    Space id.
	 * @param int[] $listing_ids Listing ids (at most 500 are looked up).
	 * @return array<int,string> Listing id => 'pending' | 'approved'; unlinked ids are absent.
	 */
	public static function statuses_for( $space_id, array $listing_ids ): array {
		global $wpdb;
		$space_id    = (int) $space_id;
		$listing_ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $listing_ids ) ) ) ), 0, 500 );
		if ( $space_id <= 0 || empty( $listing_ids ) ) {
			return array();
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $listing_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- custom plugin table, no WP API; $in is %d placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT listing_id, status FROM {$table} WHERE space_id = %d AND listing_id IN ( {$in} )", $space_id, ...$listing_ids ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['listing_id'] ] = (string) $row['status'];
		}
		return $out;
	}

	/**
	 * The space ids a listing is APPROVED into (for the owner's "listed in" view
	 * and for cleanup). Newest first.
	 *
	 * @param int $listing_id Listing id.
	 * @return int[]
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function approved_spaces_for_listing( $listing_id ) {
		global $wpdb;
		$listing_id = (int) $listing_id;
		if ( $listing_id <= 0 ) {
			return array();
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT space_id FROM {$table} WHERE listing_id = %d AND status = %s ORDER BY updated_at DESC",
				$listing_id,
				self::STATUS_APPROVED
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Purge every link for a listing (its business was deleted).
	 *
	 * @param int $listing_id Listing id.
	 * @return int Rows removed.
	 */
	public static function remove_all_for_listing( $listing_id ) {
		global $wpdb;
		$listing_id = (int) $listing_id;
		if ( $listing_id <= 0 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom plugin table, no WP API
		return (int) $wpdb->delete( self::table(), array( 'listing_id' => $listing_id ), array( '%d' ) );
	}

	/**
	 * Purge every link for a space (the space was deleted in BuddyNext).
	 *
	 * @param int $space_id Space id.
	 * @return int Rows removed.
	 *
	 * @since 1.8.0 Public contract BuddyNext calls; pinned by tests/integration/SpaceListingsContractTest.php.
	 */
	public static function remove_all_for_space( $space_id ) {
		global $wpdb;
		$space_id = (int) $space_id;
		if ( $space_id <= 0 ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom plugin table, no WP API
		return (int) $wpdb->delete( self::table(), array( 'space_id' => $space_id ), array( '%d' ) );
	}

	/**
	 * Shared id-by-status reader.
	 *
	 * @param int    $space_id Space id.
	 * @param string $status   Row status.
	 * @param int    $limit    Max rows; 0 or more than MAX_IDS_PER_CALL returns MAX_IDS_PER_CALL.
	 * @param int    $offset   Offset.
	 * @return int[]
	 */
	private static function ids_by_status( $space_id, $status, $limit, $offset ) {
		global $wpdb;
		$space_id = (int) $space_id;
		if ( $space_id <= 0 ) {
			return array();
		}
		$table = self::table();

		// Only published listings, the same rule approved_count() and for_member() use, so a page of ids, the total and the page count cannot disagree.
		// One literal query, prepared in full, so nothing reaches prepare() as a variable.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is the plugin's own prefixed table name.
		$limit = $limit > 0 ? min( (int) $limit, self::MAX_IDS_PER_CALL ) : self::MAX_IDS_PER_CALL;
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT s.listing_id FROM {$table} s INNER JOIN {$wpdb->posts} p ON p.ID = s.listing_id WHERE s.space_id = %d AND s.status = %s AND p.post_type = %s AND p.post_status = 'publish' ORDER BY s.updated_at DESC, s.id DESC LIMIT %d OFFSET %d",
				$space_id,
				$status,
				'listora_listing',
				$limit,
				max( 0, (int) $offset )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Shared status-count reader.
	 *
	 * @param int    $space_id Space id.
	 * @param string $status   Row status.
	 * @return int
	 */
	private static function count_by_status( $space_id, $status ) {
		global $wpdb;
		$space_id = (int) $space_id;
		if ( $space_id <= 0 ) {
			return 0;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE space_id = %d AND status = %s", $space_id, $status )
		);
	}
}
