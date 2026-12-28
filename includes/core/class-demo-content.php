<?php
/**
 * Demo content in steps, for the site owner's tools and AI.
 *
 * The content and its removal are the ones of the setup wizard (demo/). This adds what a caller
 * over REST needs: how many of what, small steps, a dry run, and nothing fetched or sent.
 *
 * @package WBListora\Core
 * @since 2.3.0
 */

namespace WBListora\Core;

use WBListora\Demo\Demo_Seeder;

defined( 'ABSPATH' ) || exit;

/**
 * Used by the manage/demo REST route.
 */
class Demo_Content {

	/** Listings made in one request. */
	const PER_STEP = 5;

	/**
	 * What can be added: kind (a demo pack) => name, listings in the pack, words of a business it suits.
	 *
	 * @return array<string, array{label: string, count: int, words: string}>
	 */
	public static function kinds(): array {
		return array(
			'general' => array(
				'label' => __( 'Mixed local directory', 'wb-listora' ),
				'count' => 20,
				'words' => 'local|city|town|business|service',
			),
			'restaurant' => array(
				'label' => __( 'Restaurants', 'wb-listora' ),
				'count' => 20,
				'words' => 'restaurant|food|cafe|dining|eat',
			),
			'hotel' => array(
				'label' => __( 'Hotels', 'wb-listora' ),
				'count' => 20,
				'words' => 'hotel|hostel|travel|stay|booking',
			),
			'real-estate' => array(
				'label' => __( 'Property', 'wb-listora' ),
				'count' => 20,
				'words' => 'real estate|property|properties|home|apartment|rent',
			),
			'job-board' => array(
				'label' => __( 'Jobs', 'wb-listora' ),
				'count' => 20,
				'words' => 'job|career|hiring|recruit',
			),
			'classified' => array(
				'label' => __( 'Classified ads', 'wb-listora' ),
				'count' => 8,
				'words' => 'classified|second.?hand|used',
			),
			'education' => array(
				'label' => __( 'Schools and courses', 'wb-listora' ),
				'count' => 6,
				'words' => 'school|education|course|training|college',
			),
			'healthcare' => array(
				'label' => __( 'Doctors and clinics', 'wb-listora' ),
				'count' => 6,
				'words' => 'health|doctor|clinic|medical|dentist',
			),
			'place' => array(
				'label' => __( 'Places to visit', 'wb-listora' ),
				'count' => 8,
				'words' => 'place|attraction|tourism|sight|park',
			),
			'event' => array(
				'label' => __( 'Events', 'wb-listora' ),
				'count' => 8,
				'words' => 'event|concert|festival|meetup',
			),
		);
	}

	/**
	 * What demo content the site has now.
	 *
	 * @return array{present: bool, counts: array<string, int>, build_id: string|null}
	 */
	public static function state(): array {
		global $wpdb;
		$total  = Demo_Seeder::count_demo_content();
		$counts = array(
			'listings' => $total['listings'],
			'photos'   => $total['attachments'],
			'members'  => count(
				get_users(
					array(
						'meta_key'   => '_listora_demo_user', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- administrators only, ten accounts at most.
						'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- administrators only, ten accounts at most.
						'fields'     => 'ID',
					)
				)
			),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live figure for administrators, no WP API gives it.
		$first = (int) $wpdb->get_var( "SELECT MIN(m.post_id) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'listora_listing' WHERE m.meta_key = '_listora_demo_content'" );
		return array(
			'present'  => $counts['listings'] > 0,
			'counts'   => $counts,
			'build_id' => $first ? 'listora-' . $first : null,
		);
	}

	/**
	 * Add demo content, a few listings at a time.
	 *
	 * @param array<string, mixed> $args kinds, profile, people, start_date, dry_run, step.
	 * @return array<string, mixed>|\WP_Error created, counts, next_step, notes.
	 */
	public static function seed( array $args ) {
		$notes  = array();
		$all    = self::kinds();
		$plan   = (array) ( $args['kinds'] ?? array() );
		$people = array_values( array_unique( array_map( 'intval', (array) ( $args['people'] ?? array() ) ) ) );
		$from   = 0;

		// The next step says all of it, so nothing has to be stored between two requests.
		if ( ! empty( $args['step'] ) ) {
			if ( ! preg_match( '/^((?:[a-z-]+:\d+,?)+)@(\d+)$/', (string) $args['step'], $step ) ) {
				return self::wrong( __( 'This step is not one that seed-demo returned. Leave it out to start.', 'wb-listora' ) );
			}
			$from = (int) $step[2];
			$plan = array();
			foreach ( array_filter( explode( ',', $step[1] ) ) as $part ) {
				list( $kind, $count ) = explode( ':', $part );
				$plan[ $kind ]        = (int) $count;
			}
		}

		foreach ( $plan as $kind => $count ) {
			if ( ! isset( $all[ $kind ] ) ) {
				/* translators: 1: what was asked for, 2: list of what there is */
				return self::wrong( sprintf( __( 'There is no demo content called "%1$s". There is: %2$s.', 'wb-listora' ), $kind, implode( ', ', array_keys( $all ) ) ) );
			}
			if ( ! is_numeric( $count ) || $count < 0 ) {
				/* translators: %s: kind of demo content */
				return self::wrong( sprintf( __( 'The number for "%s" must be 0 or more.', 'wb-listora' ), $kind ) );
			}
			if ( $count > $all[ $kind ]['count'] ) {
				/* translators: 1: kind of demo content, 2: number */
				$notes[] = sprintf( __( '"%1$s" has %2$d listings, so that many are added.', 'wb-listora' ), $kind, $all[ $kind ]['count'] );
			}
			$plan[ $kind ] = min( (int) $count, $all[ $kind ]['count'] );
		}
		foreach ( $people as $id ) {
			if ( ! get_userdata( $id ) || ! is_user_member_of_blog( $id ) ) {
				/* translators: %d: member id */
				return self::wrong( sprintf( __( 'There is no member with the id %d.', 'wb-listora' ), $id ) );
			}
		}
		$since = 0;
		if ( ! empty( $args['start_date'] ) ) {
			$since = (int) strtotime( $args['start_date'] . ' UTC' );
			if ( $since <= 0 || $since > time() ) {
				return self::wrong( __( 'start_date must be a day in the past, such as 2026-10-01.', 'wb-listora' ) );
			}
		}

		$plan = array_filter( $plan );
		if ( ! $plan && empty( $args['kinds'] ) ) {
			$business = (string) ( $args['profile']['business'] ?? '' );
			foreach ( $all as $kind => $row ) {
				if ( preg_match( '/\b(' . $row['words'] . ')/i', $business ) ) {
					$plan[ $kind ] = $row['count'];
				}
			}
			$plan = $plan ? $plan : array( 'general' => $all['general']['count'] );
		}

		if ( empty( $args['step'] ) && self::state()['present'] ) {
			return array(
				'created'   => (object) array(),
				'counts'    => (object) array(),
				'next_step' => null,
				'notes'     => array( __( 'Already seeded. Use remove-demo first to start again.', 'wb-listora' ) ),
			);
		}
		if ( ! in_array( substr( strtolower( (string) ( $args['profile']['language'] ?? 'en' ) ), 0, 2 ), array( 'en', '' ), true ) ) {
			$notes[] = __( 'The sample texts are in English.', 'wb-listora' );
		}
		if ( ! empty( $args['dry_run'] ) ) {
			return array(
				'created'   => (object) array(),
				'counts'    => (object) $plan,
				'next_step' => null,
				'notes'     => $notes,
			);
		}

		// The kind this step is in, and the place in it.
		$before = 0;
		$kind   = null;
		foreach ( $plan as $name => $count ) {
			if ( $from < $before + $count ) {
				$kind = $name;
				break;
			}
			$before += $count;
		}
		if ( null === $kind ) {
			return array(
				'created'   => (object) array(),
				'counts'    => (object) $plan,
				'next_step' => null,
				'notes'     => $notes,
			);
		}
		$take = min( self::PER_STEP, $before + $plan[ $kind ] - $from );
		$part = Demo_Seeder::seed_part( (string) $kind, $from - $before, $take, $people, $since, (array) ( $args['profile'] ?? array() ) );
		$ids  = $part['ids'];
		$next = $from + $take;
		if ( $part['failed'] ) {
			/* translators: %s: kind of demo content */
			$notes[] = sprintf( __( 'The demo content "%s" stopped with an error, so listings are missing. The reason is in the error log of the site when debug logging is on.', 'wb-listora' ), $kind );
		} elseif ( count( $ids ) < $take ) {
			$notes[] = __( 'Listings with a title the site already has were left out.', 'wb-listora' );
		}

		$parts = array();
		foreach ( $plan as $name => $count ) {
			$parts[] = $name . ':' . $count;
		}
		return array(
			'created'   => (object) array( $kind => $ids ),
			'counts'    => (object) array( $kind => count( $ids ) ),
			'next_step' => $next < array_sum( $plan ) ? implode( ',', $parts ) . '@' . $next : null,
			'notes'     => $notes,
		);
	}

	/**
	 * The bundled portrait of a demo member, named after the first part of their made-up address.
	 *
	 * Hooked to `pre_get_avatar_data`; a picture somebody already gave stays.
	 *
	 * @param array<string, mixed> $args        Avatar arguments.
	 * @param mixed                $id_or_email User id, address, WP_User, WP_Post or WP_Comment.
	 * @return array<string, mixed>
	 */
	public static function picture( $args, $id_or_email ) {
		if ( ! empty( $args['url'] ) ) {
			return $args;
		}
		if ( $id_or_email instanceof \WP_Comment ) {
			$id_or_email = $id_or_email->user_id ? $id_or_email->user_id : $id_or_email->comment_author_email;
		} elseif ( $id_or_email instanceof \WP_Post ) {
			$id_or_email = $id_or_email->post_author;
		}
		if ( is_numeric( $id_or_email ) ) {
			$id_or_email = get_userdata( (int) $id_or_email );
		}
		$email = $id_or_email instanceof \WP_User ? $id_or_email->user_email : ( is_string( $id_or_email ) ? $id_or_email : '' );
		if ( preg_match( '/^([a-z0-9.]+)@listora\.test$/D', $email, $m ) && is_readable( WB_LISTORA_PLUGIN_DIR . 'assets/images/demo-people/' . $m[1] . '.webp' ) ) {
			$args['url']          = WB_LISTORA_PLUGIN_URL . 'assets/images/demo-people/' . $m[1] . '.webp';
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * A 400 answer.
	 *
	 * @param string $message Why.
	 * @return \WP_Error
	 */
	private static function wrong( string $message ): \WP_Error {
		return new \WP_Error( 'listora_demo_invalid', $message, array( 'status' => 400 ) );
	}
}
