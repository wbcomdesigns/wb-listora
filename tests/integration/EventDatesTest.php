<?php
/**
 * Date filters list every event taking place in the chosen time, and a repeating event lives until its last date.
 *
 * @package WBListora\Tests
 */

use WBListora\Search\Search_Engine;
use WBListora\Search\Search_Indexer;
use WBListora\Workflow\Status_Manager;

/**
 * @group listora
 * @group search
 */
class EventDatesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'wb_listora_search_cache_ttl', '__return_zero' );
	}

	private function event( array $dates ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		( new Search_Indexer() )->index_listing( $id );
		foreach ( $dates as $key => $value ) {
			update_post_meta( $id, '_listora_' . $key, $value );
		}
		return $id;
	}

	private function found( array $dates, array $filter ): bool {
		$id = $this->event( $dates );
		return in_array( $id, ( new Search_Engine() )->search( $filter )['listing_ids'], true );
	}

	/**
	 * @return array<string, array{0: array<string,string>, 1: string, 2: string, 3: bool}>
	 */
	public function ranges(): array {
		$evening = array( 'start_date' => '2027-01-09T18:00', 'end_date' => '2027-01-09T22:00' );
		$weekly  = $evening + array( 'recurrence_type' => 'weekly' );
		$monthly = array( 'start_date' => '2027-01-31T18:00', 'recurrence_type' => 'monthly' );
		return array(
			'timed event on its own day'      => array( $evening, '2027-01-09', '2027-01-09', true ),
			'the day after'                   => array( $evening, '2027-01-10', '2027-01-10', false ),
			'the day before'                  => array( $evening, '2027-01-08', '2027-01-08', false ),
			'no end: its start day'           => array( array( 'start_date' => '2027-01-09T18:00' ), '2027-01-09', '2027-01-09', true ),
			'no end: not later'               => array( array( 'start_date' => '2027-01-09T18:00', 'end_date' => '' ), '2027-02-01', '2027-02-28', false ),
			'multi-day, in the middle'        => array( array( 'start_date' => '2027-01-09', 'end_date' => '2027-01-12' ), '2027-01-11', '2027-01-11', true ),
			'weekly: a later date'            => array( $weekly, '2027-02-13', '2027-02-13', true ),
			'weekly: a day between'           => array( $weekly, '2027-02-14', '2027-02-14', false ),
			'weekly: the last date'           => array( $weekly + array( 'recurrence_end' => '2027-02-13' ), '2027-02-13', '2027-02-13', true ),
			'weekly: after the last date'     => array( $weekly + array( 'recurrence_end' => '2027-02-13' ), '2027-02-20', '2027-02-20', false ),
			'weekly: before it starts'        => array( $weekly, '2027-01-02', '2027-01-02', false ),
			'daily'                           => array( array( 'recurrence_type' => 'daily' ) + $evening, '2027-03-03', '2027-03-03', true ),
			'monthly: 28 February for the 31st' => array( $monthly, '2027-02-28', '2027-02-28', true ),
			'monthly: back on the 31st'       => array( $monthly, '2027-03-31', '2027-03-31', true ),
			'monthly: not the 28th of March'  => array( $monthly, '2027-03-28', '2027-03-28', false ),
			'only from'                       => array( $weekly, '2028-06-01', '', true ),
			'only from, already over'         => array( $evening, '2028-06-01', '', false ),
			'only to'                         => array( $evening, '', '2027-01-09', true ),
			'no start date'                   => array( array( 'end_date' => '2027-01-09' ), '2027-01-09', '2027-01-09', false ),
			'a start that is no date'         => array( array( 'start_date' => 'soon' ), '2027-01-09', '2027-01-09', false ),
		);
	}

	/**
	 * @dataProvider ranges
	 */
	public function test_a_range_lists_what_takes_place_in_it( array $dates, string $from, string $to, bool $listed ) {
		$this->assertSame( $listed, $this->found( $dates, array( 'date_from' => $from, 'date_to' => $to ) ) );
	}

	public function test_today_weekend_and_now() {
		$at = static fn( string $shift, string $format = 'Y-m-d\TH:i' ) => ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( $shift )->format( $format );

		$today = $at( 'now', 'Y-m-d' );
		$this->assertTrue( $this->found( array( 'start_date' => $today . 'T00:00', 'end_date' => $today . 'T23:59' ), array( 'date_filter' => 'today' ) ) );
		$this->assertTrue( $this->found( array( 'start_date' => $today . 'T00:00', 'end_date' => $today . 'T23:59' ), array( 'date_filter' => 'happening_now' ) ) );
		$this->assertTrue( $this->found( array( 'start_date' => $today, 'end_date' => $today ), array( 'date_filter' => 'happening_now' ) ), 'An end without a time lasts all day.' );
		$this->assertTrue( $this->found( array( 'start_date' => $at( '-7 days' ), 'end_date' => $at( '-7 days +1 hour' ), 'recurrence_type' => 'weekly' ), array( 'date_filter' => 'happening_now' ) ), 'A later date of a weekly event.' );
		$this->assertFalse( $this->found( array( 'start_date' => $at( '-3 hours' ), 'end_date' => $at( '-1 hour' ) ), array( 'date_filter' => 'happening_now' ) ) );
		$this->assertFalse( $this->found( array( 'start_date' => $at( '-1 hour' ) ), array( 'date_filter' => 'happening_now' ) ), 'No end date: cannot say.' );

		$sunday = 0 === (int) $at( 'now', 'w' ) ? $today : $at( 'next sunday', 'Y-m-d' );
		$this->assertTrue( $this->found( array( 'start_date' => $sunday . 'T18:00' ), array( 'date_filter' => 'weekend' ) ) );
		$this->assertFalse( $this->found( array( 'start_date' => ( new DateTimeImmutable( $sunday ) )->modify( '+1 day' )->format( 'Y-m-d' ) ), array( 'date_filter' => 'weekend' ) ) );
	}

	/**
	 * @return array<string, array{0: array<string,string>, 1: string}>
	 */
	public function expiries(): array {
		$first = array( 'start_date' => '2027-01-09T18:00', 'end_date' => '2027-01-09T22:00' );
		return array(
			'one-off, as before'       => array( $first, '2027-01-10 22:00:00' ),
			'does not repeat'          => array( $first + array( 'recurrence_type' => 'none', 'recurrence_end' => '2027-03-06' ), '2027-01-10 22:00:00' ),
			'weekly until March'       => array( $first + array( 'recurrence_type' => 'weekly', 'recurrence_end' => '2027-03-06' ), '2027-03-07 22:00:00' ),
			'overnight'                => array( array( 'start_date' => '2027-01-09T22:00', 'end_date' => '2027-01-10T02:00', 'recurrence_type' => 'daily', 'recurrence_end' => '2027-03-06' ), '2027-03-08 02:00:00' ),
			'weekly, no first end'     => array( array( 'start_date' => '2027-01-09T18:00', 'recurrence_type' => 'weekly', 'recurrence_end' => '2027-03-06' ), '2027-03-07 00:00:00' ),
			'weekly without an end'    => array( $first + array( 'recurrence_type' => 'weekly' ), '' ),
		);
	}

	/**
	 * @dataProvider expiries
	 */
	public function test_expiry_follows_the_last_date( array $dates, string $expiry ) {
		$id = $this->event( $dates );
		$this->assertSame( '' !== $expiry, Status_Manager::apply_end_date_expiry( $id ) );
		$this->assertSame( $expiry, (string) get_post_meta( $id, '_listora_expiration_date', true ) );
	}

	public function test_the_upgrade_corrects_only_a_first_date_expiry() {
		$weekly = array( 'start_date' => '2027-01-09T18:00', 'end_date' => '2027-01-09T22:00', 'recurrence_type' => 'weekly' );
		$until  = $this->event( $weekly + array( 'recurrence_end' => '2027-03-06', 'expiration_date' => '2027-01-10 22:00:00' ) );
		$open   = $this->event( $weekly + array( 'expiration_date' => '2027-01-10 22:00:00' ) );
		$plan   = $this->event( $weekly + array( 'recurrence_end' => '2027-03-06', 'expiration_date' => '2027-01-20 08:00:00' ) );

		\WBListora\DB\Migrator::migrate_1_9_1_26();

		$this->assertSame( '2027-03-07 22:00:00', get_post_meta( $until, '_listora_expiration_date', true ) );
		$this->assertSame( '', get_post_meta( $open, '_listora_expiration_date', true ) );
		$this->assertSame( '2027-01-20 08:00:00', get_post_meta( $plan, '_listora_expiration_date', true ), 'A plan or renewal date is not ours to move.' );
	}
}
