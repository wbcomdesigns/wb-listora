<?php
/**
 * Claims read model.
 *
 * Canonical home for the claims list query + COUNT(*). Both the admin Claims
 * page and the REST claims controller previously carried verbatim copies of
 * the same `SELECT ... LEFT JOIN posts/users ... ORDER BY created_at DESC
 * LIMIT/OFFSET` query (plus a matching COUNT). They now route through
 * {@see Claims_Model::get_list()} + {@see Claims_Model::get_list_count()} so the
 * list and its total stay in lockstep and there is a single place to tune the
 * query for big-site readiness.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Read model for the listora_claims table.
 */
class Claims_Model {

	/**
	 * Get the claims table name.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'claims';
	}

	/**
	 * Get the geo table name.
	 *
	 * @return string
	 */
	private static function geo_table() {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'geo';
	}

	/**
	 * Fetch a single claim row by ID.
	 *
	 * @param int $id Claim ID.
	 * @return array<string, mixed>|null The claim row as an associative array, or null if not found.
	 */
	public static function get( int $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		return $row ? $row : null;
	}

	/**
	 * Delete one claim row: the path the admin screen and REST share.
	 *
	 * Removes the request only; an approved claim's ownership transfer stays.
	 *
	 * @since 1.9.1
	 *
	 * @param int                   $id      Claim ID.
	 * @param \WP_REST_Request|null $request REST request, null from the admin screen.
	 * @return true|\WP_Error
	 */
	public static function delete( int $id, $request = null ) {
		$claim = self::get( $id );
		if ( ! $claim ) {
			return new \WP_Error( 'listora_not_found', __( 'Claim not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}

		/**
		 * Filter: return a WP_Error to stop a claim being deleted.
		 *
		 * @since 1.9.1
		 *
		 * @param true|\WP_Error        $check   True to proceed.
		 * @param int                   $id      Claim ID.
		 * @param \WP_REST_Request|null $request REST request, null from the admin screen.
		 */
		$check = apply_filters( 'wb_listora_before_delete_claim', true, $id, $request );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row write on a plugin table.
		if ( ! $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) ) ) {
			return new \WP_Error( 'listora_delete_failed', __( 'Failed to delete claim.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		Claim_Proofs::delete_files( $claim['proof_files'] ?? '' );

		/**
		 * Fires after a claim is deleted.
		 *
		 * @since 1.9.1
		 *
		 * @param int                   $id      Claim ID.
		 * @param array<string, mixed>  $claim   The deleted row.
		 * @param \WP_REST_Request|null $request REST request, null from the admin screen.
		 */
		do_action( 'wb_listora_after_delete_claim', $id, $claim, $request );

		return true;
	}

	/**
	 * Build the shared WHERE clause + bound parameters for both queries.
	 *
	 * Keeping the predicate in one place is what guarantees the list and the
	 * COUNT agree — a row that the list shows is a row the COUNT counts.
	 *
	 * @param array<string, mixed> $args Query args. See {@see Claims_Model::get_list()}.
	 * @return array{where: string, params: array<int, scalar>, geo: bool} The WHERE fragment, its ordered bound params, and whether the geo JOIN is forced.
	 */
	private static function build_where( array $args ) {
		global $wpdb;

		$where  = '1=1';
		$params = array();
		$geo    = false;

		if ( ! empty( $args['id'] ) ) {
			$where   .= ' AND c.id = %d';
			$params[] = (int) $args['id'];
		}

		if ( ! empty( $args['status'] ) ) {
			$where   .= ' AND c.status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['listing_id'] ) ) {
			$where   .= ' AND c.listing_id = %d';
			$params[] = (int) $args['listing_id'];
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where   .= ' AND (p.post_title LIKE %s OR u.display_name LIKE %s OR u.user_email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		// Bounding-box constraint on the listing's geo row. Applied only when
		// every edge is present so the query never degrades into an unbounded
		// scan of the geo table (big-site readiness — idx_lat_lng covers it).
		$has_box = isset( $args['min_lat'], $args['max_lat'], $args['min_lng'], $args['max_lng'] );
		if ( $has_box ) {
			$geo      = true;
			$where   .= ' AND g.lat BETWEEN %f AND %f AND g.lng BETWEEN %f AND %f';
			$params[] = (float) $args['min_lat'];
			$params[] = (float) $args['max_lat'];
			$params[] = (float) $args['min_lng'];
			$params[] = (float) $args['max_lng'];
		}

		return array(
			'where'  => $where,
			'params' => $params,
			'geo'    => $geo,
		);
	}

	/**
	 * Build the JOIN clause shared by both queries.
	 *
	 * @param bool $geo Whether the geo bounding-box JOIN is required.
	 * @return string
	 */
	private static function joins( $geo ) {
		global $wpdb;

		$joins  = " LEFT JOIN {$wpdb->posts} p ON c.listing_id = p.ID";
		$joins .= " LEFT JOIN {$wpdb->users} u ON c.user_id = u.ID";

		if ( $geo ) {
			$geo_table = self::geo_table();
			$joins    .= " INNER JOIN {$geo_table} g ON c.listing_id = g.listing_id";
		}

		return $joins;
	}

	/**
	 * Get a page of claims with the joined listing title + claimant identity.
	 *
	 * @param array<string, mixed> $args {
	 *     Optional query args.
	 *     @type int    $limit      Max rows to return. Default 50.
	 *     @type int    $offset     Row offset. Default 0.
	 *     @type int    $id         Filter to a single claim ID (single-row lookup with the join).
	 *     @type string $status     Filter by claim status (pending|approved|rejected).
	 *     @type int    $listing_id Filter by listing ID.
	 *     @type string $search     LIKE search across listing title + claimant name/email.
	 *     @type string $order      'ASC' or 'DESC' (default) by date.
	 *     @type float  $min_lat    Bounding-box south edge (requires all four edges).
	 *     @type float  $max_lat    Bounding-box north edge.
	 *     @type float  $min_lng    Bounding-box west edge.
	 *     @type float  $max_lng    Bounding-box east edge.
	 * }
	 * @return array<int, array<string, mixed>> Array of associative claim rows (ARRAY_A).
	 */
	public static function get_list( array $args ) {
		global $wpdb;

		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;

		$clause = self::build_where( $args );
		$table  = self::table();
		$joins  = self::joins( $clause['geo'] );

		$params   = $clause['params'];
		$params[] = $limit;
		$params[] = $offset;

		$order = isset( $args['order'] ) && 'ASC' === $args['order'] ? 'ASC' : 'DESC';

		$sql = "SELECT c.*, p.post_title as listing_title, u.display_name as user_name, u.user_email
			FROM {$table} c{$joins}
			WHERE {$clause['where']}
			ORDER BY c.created_at {$order}, c.id {$order}
			LIMIT %d OFFSET %d";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- placeholdered SQL assembled from a fixed template; only bound params are dynamic.
			$wpdb->prepare( $sql, ...$params ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count the claims matching the same filter as {@see Claims_Model::get_list()}.
	 *
	 * Accepts the same filter args (limit/offset are ignored — a COUNT spans the
	 * whole filtered set).
	 *
	 * @param array<string, mixed> $args Query args. See {@see Claims_Model::get_list()}.
	 * @return int
	 */
	public static function get_list_count( array $args ) {
		global $wpdb;

		$clause = self::build_where( $args );
		$table  = self::table();
		$joins  = self::joins( $clause['geo'] );

		$sql = "SELECT COUNT(*) FROM {$table} c{$joins} WHERE {$clause['where']}";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom plugin table, no WP API, table name is the site table prefix
		if ( empty( $clause['params'] ) ) {
			$total = $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no params in this branch, WHERE is fixed fragments only.
		} else {
			$total = $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- placeholdered SQL assembled from a fixed template; only bound params are dynamic.
				$wpdb->prepare( $sql, ...$clause['params'] )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $total;
	}

	/**
	 * Claims per status, in one query: [ 'all' => n, 'pending' => n, ... ].
	 *
	 * @since 1.9.0
	 *
	 * @return array<string, int>
	 */
	public static function status_counts() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- idx_status covers it.
		$rows   = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", ARRAY_A );
		$counts = array(
			'all'      => 0,
			'pending'  => 0,
			'approved' => 0,
			'rejected' => 0,
		);
		foreach ( $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['n'];
			$counts['all']                    += (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Every claim by the given members, newest first, for claimant history.
	 *
	 * One query for all the members on a page of the claims queue (no
	 * per-row lookups); idx_user_created covers it.
	 *
	 * @since 1.9.0
	 *
	 * @param int[] $user_ids Member IDs.
	 * @param int   $limit    Row cap.
	 * @return array<int, array<int, array<string, mixed>>> user ID => claim rows.
	 */
	public static function history_for_users( array $user_ids, $limit = 500 ) {
		global $wpdb;
		$user_ids = array_values( array_filter( array_map( 'intval', $user_ids ) ) );
		if ( empty( $user_ids ) ) {
			return array();
		}
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$params       = array_merge( $user_ids, array( (int) $limit ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.NotPrepared -- placeholders built above.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.listing_id, c.user_id, c.status, c.created_at, p.post_title AS listing_title
				FROM {$table} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.listing_id
				WHERE c.user_id IN ({$placeholders})
				ORDER BY c.created_at DESC, c.id DESC
				LIMIT %d",
				...$params
			),
			ARRAY_A
		);
		// phpcs:enable
		$by_user = array();
		foreach ( $rows as $row ) {
			$by_user[ (int) $row['user_id'] ][] = $row;
		}
		return $by_user;
	}
}
