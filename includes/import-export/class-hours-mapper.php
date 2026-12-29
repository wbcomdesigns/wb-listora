<?php
/**
 * Business-hours shape mapping for competitor migrators.
 *
 * Each competitor stores hours in its own shape, none of which
 * `wb_listora_normalize_hours()` accepts, so unmapped values would import as
 * no hours. One shared class so the parsing cannot drift between migrators.
 *
 * @package WBListora\ImportExport
 */

namespace WBListora\ImportExport;

defined( 'ABSPATH' ) || exit;

/**
 * Converts competitor business-hours payloads into Listora's canonical shape.
 *
 * Canonical target: a list of entries, each carrying an integer `day` where
 * 0 is Sunday, plus `open`/`close`, or a `closed` / `is_24h` state flag.
 */
final class Hours_Mapper {

	/**
	 * Day short-name to Listora day index (0 = Sunday).
	 *
	 * @var array<string,int>
	 */
	private const SHORT_DAYS = array(
		'su' => 0,
		'mo' => 1,
		'tu' => 2,
		'we' => 3,
		'th' => 4,
		'fr' => 5,
		'sa' => 6,
	);

	/**
	 * Full day names to Listora day index (0 = Sunday).
	 *
	 * @var array<string,int>
	 */
	private const FULL_DAYS = array(
		'sunday'    => 0,
		'monday'    => 1,
		'tuesday'   => 2,
		'wednesday' => 3,
		'thursday'  => 4,
		'friday'    => 5,
		'saturday'  => 6,
	);

	/**
	 * Map GeoDirectory's business-hours value.
	 *
	 * Stored as a string like
	 * `["Mo 09:00-17:00","Tu 09:00-12:00,13:00-17:00","Su Closed"],["UTC":"+0"]`;
	 * `geodir_schema_to_array()` parses it to `[ 'hours' => [ 'Mo' => [ [ 'opens',
	 * 'closes' ] ] ], ... ]`, where a closed day is `opens => 'Closed'` and a
	 * split shift is two entries. Accepts either form, because whether
	 * GeoDirectory is active decides which one the migrator can obtain.
	 *
	 * @param mixed $value Raw or parsed GeoDirectory hours value.
	 * @return array<int, array<string, mixed>> Canonical entries, empty when unmappable.
	 */
	public static function from_geodirectory( $value ): array {
		if ( is_string( $value ) && function_exists( 'geodir_schema_to_array' ) ) {
			$value = \geodir_schema_to_array( stripslashes_deep( $value ) );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		// Tolerate both the wrapper and a bare hours map.
		$hours = isset( $value['hours'] ) && is_array( $value['hours'] ) ? $value['hours'] : $value;

		$out = array();

		foreach ( $hours as $day_key => $ranges ) {
			$day = self::day_index( (string) $day_key );
			if ( null === $day || ! is_array( $ranges ) ) {
				continue;
			}

			foreach ( $ranges as $range ) {
				if ( ! is_array( $range ) ) {
					continue;
				}

				$opens  = trim( (string) ( $range['opens'] ?? '' ) );
				$closes = trim( (string) ( $range['closes'] ?? '' ) );

				// GeoDirectory writes the literal word rather than a flag.
				if ( '' === $opens || 0 === strcasecmp( $opens, 'Closed' ) ) {
					$out[] = array(
						'day'    => $day,
						'closed' => true,
					);
					continue;
				}

				$entry = self::range_entry( $day, $opens, $closes );
				if ( $entry ) {
					$out[] = $entry;
				}
			}
		}

		return $out;
	}

	/**
	 * Map a day-keyed payload of the shape most competitors settle on.
	 *
	 * Keys are day names (short or full, any case); values are a range, a list
	 * of ranges, or a state marker. Covers Directorist's `_bdbh` and
	 * ListingPro's `business_hours`, hence the broad open/close aliases.
	 * Not verified against a live install of either (both are paid).
	 *
	 * @param mixed $value Day-keyed hours payload.
	 * @return array<int, array<string, mixed>> Canonical entries, empty when unmappable.
	 */
	public static function from_day_keyed( $value ): array {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : maybe_unserialize( $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();

		foreach ( $value as $day_key => $entry ) {
			$day = self::day_index( (string) $day_key );
			if ( null === $day ) {
				continue;
			}

			foreach ( self::as_range_list( $entry ) as $range ) {
				if ( ! is_array( $range ) ) {
					continue;
				}

				if ( self::is_truthy( $range, array( 'closed', 'is_closed', 'off' ) ) ) {
					$out[] = array(
						'day'    => $day,
						'closed' => true,
					);
					continue;
				}

				if ( self::is_truthy( $range, array( 'is_24h', 'open_24_hours', 'enable247hour', 'always_open' ) ) ) {
					$out[] = array(
						'day'    => $day,
						'is_24h' => true,
					);
					continue;
				}

				$opens  = self::first_value( $range, array( 'open', 'opens', 'start', 'from', 'opening_time', 'start_time' ) );
				$closes = self::first_value( $range, array( 'close', 'closes', 'end', 'to', 'closing_time', 'end_time' ) );

				$mapped = self::range_entry( $day, $opens, $closes );
				if ( $mapped ) {
					$out[] = $mapped;
				}
			}
		}

		return $out;
	}

	/**
	 * Read English opening hours written as text: "Daily 8am to 6pm", "Mon-Fri 9:00-17:00, Sat 10am-2pm; Sun closed".
	 *
	 * Nothing is guessed: when any part cannot be read, or can mean two things ("9-5"), the answer is empty
	 * and the caller reports the value.
	 *
	 * @param string $text Hours text.
	 * @return array<int, array<string, mixed>> Canonical entries, empty when unreadable.
	 */
	public static function from_text( string $text ): array {
		$text = strtolower( (string) preg_replace( array( '/[\p{Z}\s]+/u', '/\p{Pd}/u' ), array( ' ', '-' ), $text ) );
		$text = trim( str_replace( array( 'a.m.', 'p.m.', '12 noon', 'noon', '12 midnight', 'midnight' ), array( 'am', 'pm', '12pm', '12pm', '12am', '12am' ), $text ), ' .,;' );
		if ( '24/7' === $text || 'open 24/7' === $text ) {
			$text = 'daily 24 hours';
		}

		$day    = '(?:mon|tues?|wed(?:nes)?|thu(?:rs?)?|fri|sat(?:ur)?|sun)(?:day)?s?|mo|tu|we|th|fr|sa|su';
		$days   = "(?<all>daily|every ?day)|(?<weekdays>weekdays)|(?<weekend>weekends?)|(?<from>$day)(?: ?(?:-|to|through|thru|until|till) ?(?<to>$day))?";
		$time   = '(\d{1,2})(?:[:.](\d{2}))? ?([ap]m)?';
		$tokens = array(
			'closed_on' => "/\\Gclosed(?: on)? (?:$days)\\b/",
			'days'      => "/\\G(?:$days)\\b/",
			'closed'    => '/\G(?:closed|off)\b/',
			'is_24h'    => '/\G(?:open )?24 ?(?:hours|hrs|h)\b/',
			'range'     => "/\\G$time ?(?:-|to|until|till) ?$time(?![\\d:])/",
			'gap'       => '/\G(?:[ ,;|:.&+\/]+|(?:and|from|open)\b)/',
		);

		$week  = array(); // Day => its entries, and how many days the group they came from has.
		$group = array();
		$last  = 'value';
		$at    = 0;
		$end   = strlen( $text );

		while ( $at < $end ) {
			$found = '';
			foreach ( $tokens as $name => $pattern ) {
				// "Sun closed Mon 9am-5pm": the word belongs to the day before it when that has no hours yet.
				if ( ( 'closed_on' !== $name || 'value' === $last ) && preg_match( $pattern, $text, $m, 0, $at ) ) {
					$found = $name;
					$at   += strlen( $m[0] );
					break;
				}
			}
			if ( '' === $found ) {
				return array();
			}
			if ( 'gap' === $found ) {
				continue;
			}

			if ( 'days' === $found || 'closed_on' === $found ) {
				$group = array_merge( 'value' === $last ? array() : $group, self::days_from_match( $m ) );
				$last  = 'days';
				if ( 'days' === $found ) {
					continue;
				}
			}
			if ( ! $group ) {
				return array();
			}

			$entry = 'range' === $found ? self::range_from_match( array_pad( $m, 7, '' ) ) : array( 'is_24h' === $found ? 'is_24h' : 'closed' => true );
			if ( ! $entry ) {
				return array();
			}
			foreach ( $group as $index ) {
				// "Daily 9am-5pm, Sun closed": the narrower group wins. The same size adds a second shift.
				if ( ! isset( $week[ $index ] ) || $week[ $index ]['size'] > count( $group ) ) {
					$week[ $index ] = array(
						'size'    => count( $group ),
						'entries' => array(),
					);
				}
				$week[ $index ]['entries'][] = array( 'day' => $index ) + $entry;
			}
			$last = 'value';
		}

		ksort( $week );
		$entries = array_merge( array(), ...array_column( $week, 'entries' ) );
		return 'value' === $last && true === wb_listora_validate_business_hours( $entries ) ? $entries : array();
	}

	/**
	 * The day indexes a day match of from_text() stands for.
	 *
	 * @param array<int|string,string> $m Match groups.
	 * @return int[]
	 */
	private static function days_from_match( array $m ): array {
		if ( ! empty( $m['all'] ) ) {
			return range( 0, 6 );
		}
		if ( ! empty( $m['weekdays'] ) ) {
			return range( 1, 5 );
		}
		if ( ! empty( $m['weekend'] ) ) {
			return array( 6, 0 );
		}
		$day  = (int) self::day_index( $m['from'] );
		$to   = empty( $m['to'] ) ? $day : (int) self::day_index( $m['to'] );
		$days = array( $day );
		while ( $day !== $to ) {
			$day    = ( $day + 1 ) % 7;
			$days[] = $day;
		}
		return $days;
	}

	/**
	 * Open and close times of a range match of from_text().
	 *
	 * @param string[] $m Match groups: open hour, minutes, am or pm; then the same for close.
	 * @return array<string,mixed>|null Null when the times are wrong or can mean two things.
	 */
	private static function range_from_match( array $m ): ?array {
		list( , $open, $open_min, $open_half, $close, $close_min, $close_half ) = $m;

		$marked = '' !== $open_half || '' !== $close_half;
		if ( ! $marked && ( ( '' === $open_min && '' === $close_min ) || ( (int) $close <= (int) $open && (int) $open < 12 ) ) ) {
			return null; // "9-5" and "9:00-5:00" may leave out a pm.
		}
		foreach ( array( array( $open, $open_half ), array( $close, $close_half ) ) as list( $hour, $half ) ) {
			if ( '' !== $half && ( (int) $hour < 1 || (int) $hour > 12 ) ) {
				return null;
			}
		}

		$minutes = static fn( string $hour, string $min, string $half ): int => 60 * ( '' === $half ? (int) $hour : (int) $hour % 12 + ( 'pm' === $half ? 12 : 0 ) ) + (int) $min;
		$start   = $minutes( $open, $open_min, $open_half );
		$stop    = $minutes( $close, $close_min, $close_half );
		// One side says am or pm: the other takes the half that makes the shorter range ("8-6pm" is 8am, "9am-5" is 5pm).
		if ( '' === $open_half && $marked && (int) $open <= 12 ) {
			$start = $minutes( $open, $open_min, 'am' );
			$start = ( $stop - $start - 720 + 1440 ) % 1440 < ( $stop - $start + 1440 ) % 1440 && $stop !== $start + 720 ? $start + 720 : $start;
		} elseif ( '' === $close_half && $marked && (int) $close <= 12 ) {
			$stop = $minutes( $close, $close_min, 'am' );
			$stop = ( $stop + 720 - $start + 1440 ) % 1440 < ( $stop - $start + 1440 ) % 1440 && $start !== $stop + 720 ? $stop + 720 : $stop;
		}
		if ( $start >= 1440 || $stop > 1440 || (int) $open_min > 59 || (int) $close_min > 59 ) {
			return null;
		}

		$entry = self::range_entry( 0, sprintf( '%02d:%02d', intdiv( $start, 60 ), $start % 60 ), sprintf( '%02d:%02d', intdiv( $stop, 60 ) % 24, $stop % 60 ) );
		unset( $entry['day'] );
		return $entry;
	}

	/**
	 * Resolve a day key to Listora's 0-6 index.
	 *
	 * Accepts short names (Mo), full names (Monday), and numeric keys. Numeric
	 * keys are taken as already being Listora's convention — a source that
	 * numbers days differently must be mapped by its own method rather than
	 * guessed at here, because an off-by-one silently shifts every listing's
	 * opening hours by a day and nothing downstream can detect it.
	 *
	 * @param string $key Raw day key.
	 * @return int|null 0-6, or null when unrecognised.
	 */
	private static function day_index( string $key ): ?int {
		$key = strtolower( trim( $key ) );

		if ( '' === $key ) {
			return null;
		}

		if ( ctype_digit( $key ) ) {
			$n = (int) $key;
			return ( $n >= 0 && $n <= 6 ) ? $n : null;
		}

		if ( isset( self::FULL_DAYS[ $key ] ) ) {
			return self::FULL_DAYS[ $key ];
		}

		$short = substr( $key, 0, 2 );

		return self::SHORT_DAYS[ $short ] ?? null;
	}

	/**
	 * Build one canonical range entry, or null when the times are unusable.
	 *
	 * @param int    $day    Day index.
	 * @param string $opens  Opening time.
	 * @param string $closes Closing time.
	 * @return array<string, mixed>|null
	 */
	private static function range_entry( int $day, string $opens, string $closes ): ?array {
		$open  = self::time( $opens );
		$close = self::time( $closes );

		if ( '' === $open ) {
			return null;
		}

		// A day that opens and closes at the same moment is how several sources
		// encode "open all day"; recording it as a zero-length range would show
		// the listing as shut.
		if ( '' !== $close && $open === $close ) {
			return array(
				'day'    => $day,
				'is_24h' => true,
			);
		}

		return array(
			'day'   => $day,
			'open'  => $open,
			'close' => $close,
		);
	}

	/**
	 * Normalise a time to 24-hour HH:MM.
	 *
	 * @param string $raw Raw time.
	 * @return string HH:MM, or empty when unparseable.
	 */
	private static function time( string $raw ): string {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return '';
		}

		if ( preg_match( '/^(\d{1,2}):(\d{2})/', $raw, $m ) ) {
			$hour = (int) $m[1];
			$min  = (int) $m[2];

			// 12-hour sources carry a meridiem suffix.
			if ( preg_match( '/([ap])\.?m/i', $raw, $mer ) ) {
				$is_pm = 0 === strcasecmp( $mer[1], 'p' );
				if ( $is_pm && $hour < 12 ) {
					$hour += 12;
				} elseif ( ! $is_pm && 12 === $hour ) {
					$hour = 0;
				}
			}

			if ( $hour > 23 || $min > 59 ) {
				return '';
			}

			return sprintf( '%02d:%02d', $hour, $min );
		}

		return '';
	}

	/**
	 * Coerce a day's value into a list of range arrays.
	 *
	 * @param mixed $entry Range, list of ranges, or state marker.
	 * @return array<int, mixed>
	 */
	private static function as_range_list( $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array();
		}

		// A list of ranges has sequential integer keys.
		if ( array_keys( $entry ) === range( 0, count( $entry ) - 1 ) ) {
			return $entry;
		}

		return array( $entry );
	}

	/**
	 * Whether any of the given keys is set and truthy.
	 *
	 * @param array<string,mixed> $range Range array.
	 * @param array<int,string>   $keys  Candidate keys.
	 * @return bool
	 */
	private static function is_truthy( array $range, array $keys ): bool {
		foreach ( $keys as $key ) {
			// empty() already rejects '', '0', 0 and false. The only value that
			// still reads as true but means false is the literal string
			// "false", which JSON-ish sources produce.
			if ( ! empty( $range[ $key ] ) && 'false' !== $range[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * First non-empty value among candidate keys.
	 *
	 * @param array<string,mixed> $range Range array.
	 * @param array<int,string>   $keys  Candidate keys in priority order.
	 * @return string
	 */
	private static function first_value( array $range, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $range[ $key ] ) && is_scalar( $range[ $key ] ) && '' !== (string) $range[ $key ] ) {
				return (string) $range[ $key ];
			}
		}

		return '';
	}
}
