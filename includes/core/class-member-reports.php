<?php
/**
 * Reports against a member (App Store Guideline 1.2).
 *
 * Stored on the REPORTED member as user meta, per site of a network; WordPress drops it with the account.
 * Same row shape and 200-row cap as listing reports.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Member reports.
 */
class Member_Reports {

	const META = '_listora_member_reports';

	/**
	 * The reasons a member can be reported for.
	 *
	 * @return array<string,string> Reason key => label.
	 */
	public static function reasons(): array {
		return array(
			'spam'       => __( 'Spam or advertising', 'wb-listora' ),
			'offensive'  => __( 'Abusive or offensive behaviour', 'wb-listora' ),
			'fake'       => __( 'Fake account or impersonation', 'wb-listora' ),
			'harassment' => __( 'Harassment or threats', 'wb-listora' ),
			'other'      => __( 'Something else', 'wb-listora' ),
		);
	}

	/**
	 * The user meta key of this site's reports.
	 *
	 * @return string
	 */
	public static function meta_key(): string {
		global $wpdb;

		return $wpdb->get_blog_prefix() . self::META;
	}

	/**
	 * Reports on a member.
	 *
	 * @param int $user_id Reported member.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::meta_key(), true );

		return is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : array();
	}

	/**
	 * Store one report.
	 *
	 * @param int    $user_id  Reported member.
	 * @param int    $reporter Reporter.
	 * @param string $reason   Reason key.
	 * @param string $details  Free text.
	 * @return array<string,mixed>|\WP_Error The stored row.
	 */
	public static function add( int $user_id, int $reporter, string $reason, string $details ) {
		$reports = self::get( $user_id );

		foreach ( $reports as $report ) {
			if ( (int) ( $report['user_id'] ?? 0 ) === $reporter ) {
				return new \WP_Error( 'listora_already_reported', __( 'You have already reported this member.', 'wb-listora' ), array( 'status' => 409 ) );
			}
		}

		$report    = array(
			'user_id' => $reporter,
			'reason'  => $reason,
			'details' => $details,
			'status'  => 'open',
			'date'    => current_time( 'mysql', true ),
		);
		$reports[] = $report;

		$max = (int) apply_filters( 'wb_listora_max_stored_listing_reports', 200 );
		if ( $max > 0 && count( $reports ) > $max ) {
			$reports = array_slice( $reports, -$max );
		}

		update_user_meta( $user_id, self::meta_key(), $reports );

		/**
		 * Fires after a member is reported.
		 *
		 * @param int   $user_id Reported member.
		 * @param array $report  The report just stored.
		 * @param int   $count   Reports now stored on the member.
		 */
		do_action( 'wb_listora_member_reported', $user_id, $report, count( $reports ) );

		return $report;
	}

	/**
	 * Clear a member's reports.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public static function clear( int $user_id ): void {
		delete_user_meta( $user_id, self::meta_key() );
	}

	/**
	 * Members with reports, newest id first, one page.
	 *
	 * @param int $page     Page, from 1.
	 * @param int $per_page Page size.
	 * @param int $without  Member to leave out: a moderator does not see who reported them.
	 * @return \WP_User_Query
	 */
	public static function query( int $page = 1, int $per_page = 20, int $without = 0 ): \WP_User_Query {
		return new \WP_User_Query(
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed meta_key, paged.
				'meta_key'    => self::meta_key(),
				'exclude'     => $without > 0 ? array( $without ) : array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- one id.
				'number'      => $per_page,
				'paged'       => $page,
				'orderby'     => 'ID',
				'order'       => 'DESC',
				'count_total' => true,
			)
		);
	}

	/**
	 * Members whose reports include one filed by this reporter.
	 *
	 * @param int $reporter Reporter.
	 * @param int $limit    At most this many; 0 = all.
	 * @return int[] Reported member ids.
	 */
	public static function reported_by( int $reporter, int $limit = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- meta is keyed by the reported member, so there is no API to find rows by reporter.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s" . ( $limit > 0 ? ' LIMIT ' . (int) $limit : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- int.
				self::meta_key(),
				'%' . $wpdb->esc_like( '"user_id";i:' . $reporter . ';' ) . '%'
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Remove every report this member filed, and every report about them.
	 *
	 * @param int $user_id Member being erased.
	 * @return int Reports removed.
	 */
	// ponytail: one pass over every report this member filed; bounded by the 20/hour report limit and the 200-row cap, batch it if either is raised.
	public static function erase_member( int $user_id ): int {
		$removed = count( self::get( $user_id ) );
		self::clear( $user_id );

		foreach ( self::reported_by( $user_id ) as $target ) {
			$reports = self::get( $target );
			$kept    = array_values( array_filter( $reports, static fn ( $r ) => (int) ( $r['user_id'] ?? 0 ) !== $user_id ) );
			$removed += count( $reports ) - count( $kept );
			$kept ? update_user_meta( $target, self::meta_key(), $kept ) : self::clear( $target );
		}

		return $removed;
	}

	/**
	 * Whether any report about this member, or filed by them, is still on file.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function has_any( int $user_id ): bool {
		return (bool) self::get( $user_id ) || (bool) self::reported_by( $user_id, 1 );
	}
}
