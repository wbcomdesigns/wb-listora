<?php
/**
 * Weekly summary email for listing owners.
 *
 * Once a week (Monday morning, site time) each owner whose listings had any
 * activity in the last seven days gets one email: views, contact clicks, leads
 * and new reviews against the week before, plus the newest lead still waiting
 * for a reply. Quiet weeks send nothing.
 *
 * On by default. The site turns it off under Settings > Notifications; a member
 * turns it off on their dashboard Profile tab or with the one-click link in the
 * email (event `weekly_summary`, the usual notification gates).
 *
 * The weekly job only finds the owners with activity and queues them in
 * batches; each batch builds and sends its owners' emails, so a large
 * directory never does the whole run in one request.
 *
 * @package WBListora\Workflow
 */

namespace WBListora\Workflow;

use WBListora\Core\Leads;

defined( 'ABSPATH' ) || exit;

/**
 * Weekly_Summary class.
 */
class Weekly_Summary {

	const EVENT      = 'weekly_summary';
	const HOOK       = 'wb_listora_weekly_summary';
	const BATCH_HOOK = 'wb_listora_weekly_summary_batch';
	const BATCH      = 50;

	/**
	 * The week an owner last got, so a re-run never mails them twice.
	 */
	const SENT_META = '_listora_weekly_summary_sent';

	/**
	 * Analytics events counted as "contact clicks" (recorded by Pro).
	 */
	const CLICK_EVENTS = array( 'phone_click', 'website_click', 'email_click', 'direction_click' );

	/**
	 * Most listings read per owner.
	 *
	 * Ponytail: an owner with more published listings is summarised on their
	 * newest 500; raise or paginate if such owners appear.
	 */
	const MAX_LISTINGS = 500;

	/**
	 * Hook the job and its batches.
	 */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_batch' ), 10, 2 );
		add_filter(
			Cron_Scheduler::JOBS_FILTER,
			static function ( $jobs ) {
				$jobs[ self::HOOK ] = array(
					'schedule' => 'weekly',
					'first_at' => self::next_monday_morning(),
				);
				return $jobs;
			}
		);
	}

	/**
	 * Next Monday 09:00 in the site's timezone, as a timestamp.
	 *
	 * @return int
	 */
	public static function next_monday_morning(): int {
		$next = new \DateTimeImmutable( 'next monday 09:00', wp_timezone() );
		return $next->getTimestamp();
	}

	/**
	 * The week that ended yesterday and the one before, in site dates and UTC bounds.
	 *
	 * @param string $week_end Last day of the week, site 'Y-m-d'. Default yesterday.
	 * @return array{this_from: string, this_to: string, last_from: string, last_to: string, this_from_utc: string, this_to_utc: string, last_from_utc: string}
	 */
	public static function weeks( string $week_end = '' ): array {
		$tz   = wp_timezone();
		$end  = '' !== $week_end ? new \DateTimeImmutable( $week_end, $tz ) : new \DateTimeImmutable( 'yesterday', $tz );
		$end  = $end->setTime( 0, 0 );
		$from = $end->modify( '-6 days' );
		$utc  = static fn( \DateTimeImmutable $d ) => $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		return array(
			'this_from'     => $from->format( 'Y-m-d' ),
			'this_to'       => $end->format( 'Y-m-d' ),
			'last_from'     => $from->modify( '-7 days' )->format( 'Y-m-d' ),
			'last_to'       => $from->modify( '-1 day' )->format( 'Y-m-d' ),
			'this_from_utc' => $utc( $from ),
			'this_to_utc'   => $utc( $end->modify( '+1 day' ) ),
			'last_from_utc' => $utc( $from->modify( '-7 days' ) ),
		);
	}

	/**
	 * Weekly job: find the owners with activity and queue them in batches.
	 *
	 * @param string $week_end Optional site 'Y-m-d' (WP-CLI / tests). Default yesterday.
	 */
	public static function run( $week_end = '' ): void {
		if ( ! wb_listora_notification_enabled( self::EVENT ) ) {
			return;
		}
		$weeks = self::weeks( is_string( $week_end ) ? $week_end : '' );
		foreach ( array_chunk( self::active_owners( $weeks ), self::BATCH ) as $owners ) {
			Cron_Scheduler::enqueue_async( self::BATCH_HOOK, array( $owners, $weeks['this_to'] ) );
		}
	}

	/**
	 * One batch: build and send each owner's summary.
	 *
	 * @param int[]  $owner_ids Owners.
	 * @param string $week_end  Site 'Y-m-d' the week ends on.
	 */
	public static function run_batch( $owner_ids, $week_end ): void {
		$weeks = self::weeks( (string) $week_end );
		foreach ( array_map( 'intval', (array) $owner_ids ) as $owner_id ) {
			if ( $owner_id <= 0 || get_user_meta( $owner_id, self::SENT_META, true ) === $weeks['this_to'] ) {
				continue;
			}
			// One owner's failure (a mailer that throws, bad data) must not cost the rest of the batch their email.
			try {
				$summary = self::summary( $owner_id, $weeks );
				if ( ! $summary['active'] ) {
					continue;
				}
				$summary['weeks'] = $weeks;
				/**
				 * An owner's weekly summary is ready to mail. Notifications sends it.
				 *
				 * @since 2.1.3
				 *
				 * @param int                 $owner_id Owner.
				 * @param array<string,mixed> $summary  Weekly_Summary::summary().
				 */
				do_action( 'wb_listora_weekly_summary_due', $owner_id, $summary );
				update_user_meta( $owner_id, self::SENT_META, $weeks['this_to'] );
			} catch ( \Throwable $e ) {
				// Not marked as sent, so a re-run tries this owner again.
				error_log( sprintf( 'WB Listora weekly summary failed for user %d: %s', $owner_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the only trace an unattended job leaves.
			}
		}
	}

	/**
	 * Owners of listings with any views, clicks, leads or reviews this week.
	 *
	 * @param array<string, string> $weeks self::weeks().
	 * @return int[]
	 */
	public static function active_owners( array $weeks ): array {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin tables; analytics idx_date, leads idx_created.
		$from_analytics = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.post_author FROM {$prefix}analytics a JOIN {$wpdb->posts} p ON p.ID = a.listing_id AND p.post_status = 'publish' WHERE a.event_date BETWEEN %s AND %s",
				$weeks['this_from'],
				$weeks['this_to']
			)
		);
		$from_leads     = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT owner_id FROM {$prefix}leads WHERE created_at >= %s AND created_at < %s", $weeks['this_from_utc'], $weeks['this_to_utc'] ) );
		// Ponytail: reviews has no created_at index, so this reads the week's rows by scan once a week; add KEY (created_at) if it shows up in slow logs.
		$from_reviews = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.post_author FROM {$prefix}reviews r JOIN {$wpdb->posts} p ON p.ID = r.listing_id WHERE r.status = 'approved' AND r.created_at >= %s AND r.created_at < %s",
				$weeks['this_from_utc'],
				$weeks['this_to_utc']
			)
		);
		// phpcs:enable
		$owners = array_unique( array_map( 'intval', array_merge( (array) $from_analytics, (array) $from_leads, (array) $from_reviews ) ) );
		return array_values( array_filter( $owners ) );
	}

	/**
	 * One owner's numbers for the week and the week before.
	 *
	 * @param int                   $owner_id Owner.
	 * @param array<string, string> $weeks    self::weeks().
	 * @return array<string, mixed> active, listing_ids, views[this,last], clicks[this,last], leads[this,last], waiting{count,latest}, reviews{count,avg}, photos (single listing only).
	 */
	public static function summary( int $owner_id, array $weeks ): array {
		global $wpdb;
		$prefix = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX;
		$ids    = array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'listora_listing',
					'post_status'    => 'publish',
					'author'         => $owner_id,
					'fields'         => 'ids',
					'posts_per_page' => self::MAX_LISTINGS,
					'orderby'        => 'date',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			)
		);
		$out    = array(
			'active'      => false,
			'listing_ids' => $ids,
			'views'       => array( 0, 0 ),
			'clicks'      => array( 0, 0 ),
			'leads'       => array( 0, 0 ),
			'waiting'     => array(
				'count'  => 0,
				'latest' => null,
			),
			'reviews'     => array(
				'count' => 0,
				'avg'   => 0.0,
			),
			'photos'      => null,
		);
		if ( ! $ids ) {
			return $out;
		}

		$in     = implode( ',', $ids ); // Integers from get_posts( fields => ids ).
		$clicks = "'" . implode( "','", self::CLICK_EVENTS ) . "'";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin tables; $in is integers, $clicks is a class constant.
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT IF(event_type = 'view', 'view', 'click') AS kind, SUM(IF(event_date >= %s, count, 0)) AS this_week, SUM(IF(event_date < %s, count, 0)) AS last_week FROM {$prefix}analytics WHERE listing_id IN ({$in}) AND event_type IN ('view', {$clicks}) AND event_date BETWEEN %s AND %s GROUP BY kind",
				$weeks['this_from'],
				$weeks['this_from'],
				$weeks['last_from'],
				$weeks['this_to']
			),
			ARRAY_A
		);
		$review = $wpdb->get_row(
			$wpdb->prepare( "SELECT COUNT(*) AS n, AVG(overall_rating) AS avg_rating FROM {$prefix}reviews WHERE listing_id IN ({$in}) AND status = 'approved' AND created_at >= %s AND created_at < %s", $weeks['this_from_utc'], $weeks['this_to_utc'] ),
			ARRAY_A
		);
		// phpcs:enable
		foreach ( (array) $rows as $row ) {
			$out[ 'view' === $row['kind'] ? 'views' : 'clicks' ] = array( (int) $row['this_week'], (int) $row['last_week'] );
		}
		$out['leads']   = array(
			Leads::query(
				array(
					'owner_id' => $owner_id,
					'after'    => $weeks['this_from_utc'],
					'before'   => $weeks['this_to_utc'],
					'limit'    => 1,
				)
			)['total'],
			Leads::query(
				array(
					'owner_id' => $owner_id,
					'after'    => $weeks['last_from_utc'],
					'before'   => $weeks['this_from_utc'],
					'limit'    => 1,
				)
			)['total'],
		);
		$out['waiting'] = Leads::waiting( $owner_id, $weeks['this_from_utc'], $weeks['this_to_utc'] );
		$out['reviews'] = array(
			'count' => (int) ( $review['n'] ?? 0 ),
			'avg'   => round( (float) ( $review['avg_rating'] ?? 0 ), 1 ),
		);
		if ( 1 === count( $ids ) ) {
			$out['photos'] = count( array_filter( (array) get_post_meta( $ids[0], WB_LISTORA_META_PREFIX . 'gallery', true ) ) ) + ( has_post_thumbnail( $ids[0] ) ? 1 : 0 );
		}
		$out['active'] = ( $out['views'][0] + $out['clicks'][0] + $out['leads'][0] + $out['reviews']['count'] ) > 0;
		return $out;
	}
}
