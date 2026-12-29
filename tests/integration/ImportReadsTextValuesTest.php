<?php
/**
 * Import files hold text a person wrote: hours, prices and links are read, and what cannot be read is named on its row.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Field;
use WBListora\ImportExport\Background_Import;
use WBListora\ImportExport\CSV_Importer;
use WBListora\ImportExport\GeoJSON_Importer;
use WBListora\ImportExport\JSON_Importer;

/**
 * @group listora
 * @group import
 */
class ImportReadsTextValuesTest extends WP_UnitTestCase {

	private const EXPORTED = '[{"day":1,"open":"09:00","close":"17:00"},{"day":2,"closed":true}]';

	public function set_up() {
		parent::set_up();
		\WBListora\Core\Listing_Type_Registry::instance()->install_default( 'restaurant' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** "1 09:00-17:00|2 closed" for the hours a text is read as. */
	private function hours( $value ): string {
		$field = new Field( array( 'key' => 'business_hours', 'type' => 'business_hours', 'label' => 'Business Hours' ) );
		$out   = array();
		foreach ( wb_listora_normalize_hours( call_user_func( $field->get_sanitize_callback(), $value ) ) as $row ) {
			$out[] = $row['day'] . ' ' . ( ! empty( $row['closed'] ) ? 'closed' : ( ! empty( $row['is_24h'] ) ? '24h' : $row['open'] . '-' . $row['close'] ) );
		}
		return implode( '|', $out );
	}

	private function week( string $hours, array $days ): string {
		return implode( '|', array_map( static fn( $day ) => "$day $hours", $days ) );
	}

	public function test_hours_text_is_read() {
		$this->assertSame( $this->week( '08:00-18:00', range( 0, 6 ) ), $this->hours( 'Daily 8am to 6pm' ) );
		$this->assertSame( $this->week( '08:00-18:00', range( 0, 6 ) ), $this->hours( 'Every day: 8-6pm' ) );
		$this->assertSame( $this->week( '09:00-17:00', range( 1, 5 ) ), $this->hours( "Mon \u{2013} Fri 9 a.m. \u{2013} 5 p.m." ) );
		$this->assertSame( $this->week( '09:00-17:00', range( 1, 5 ) ), $this->hours( 'Monday to Friday 09:00-17:00' ) );
		$this->assertSame( $this->week( '09:00-17:00', range( 1, 5 ) ), $this->hours( 'Weekdays 9am-5' ) );
		$this->assertSame( $this->week( '24h', range( 0, 6 ) ), $this->hours( '24/7' ) );
		$this->assertSame( '0 closed|' . $this->week( '09:00-17:00', range( 1, 5 ) ) . '|6 10:00-14:00', $this->hours( 'Mon-Fri 9:00-17:00, Sat 10am-2pm; closed on Sundays' ) );
		$this->assertSame( '0 closed|' . $this->week( '09:00-17:00', range( 1, 6 ) ), $this->hours( 'Daily 9am-5pm, Sun closed' ) );
		$this->assertSame( '0 closed|1 09:00-17:00', $this->hours( 'Sun closed Mon 9am-5pm' ) );
		$this->assertSame( '1 08:00-12:00|1 13:00-17:00|3 08:00-12:00|3 13:00-17:00', $this->hours( 'Mo, We 08:00-12:00, 13:00-17:00' ) );
		$this->assertSame( '0 18:00-02:00|5 18:00-02:00|6 18:00-02:00', $this->hours( 'Fri-Sun 6pm-2am' ) );
		$this->assertSame( '5 10:00-00:00', $this->hours( 'Fri 10am to midnight' ) );
		$this->assertSame( '1 09:00-17:00|2 closed', $this->hours( array( 'Monday: 9:00 AM - 5:00 PM', 'Tuesday: Closed' ) ) );
		$this->assertSame( '1 09:00-17:00|2 closed', $this->hours( array( 'monday' => '9am-5pm', 'tuesday' => 'closed' ) ) );
		$this->assertSame( '1 09:00-17:00', $this->hours( array( 'monday' => array( 'open' => '09:00', 'close' => '17:00' ) ) ) );
	}

	public function test_hours_that_can_mean_two_things_are_not_guessed() {
		foreach ( array( '', 'Mon-Fri 9-5', 'Mon 9:00-5:00', '9am-5pm', 'By appointment', 'Mon-Fri 9am-5pm, PH off', 'Mon 25:00-26:00', 'Mon 13pm-3pm', 'Mon', 'closed', 'Mon 9am-5pm maybe', 'Mon 9am-1pm, 12pm-5pm', 'Sunset 9am-5pm' ) as $text ) {
			$this->assertSame( '', $this->hours( $text ), $text );
		}
	}

	public function test_a_price_and_links_written_as_text_are_read() {
		$price = array( new Field( array( 'key' => 'price', 'type' => 'price' ) ), 'sanitize_price' );
		foreach ( array(
			'$20'          => array( 20.0, 'USD' ),
			'$1,250'       => array( 1250.0, 'USD' ),
			'1,250.50 EUR' => array( 1250.5, 'EUR' ),
			'1.250,50 €'   => array( 1250.5, 'EUR' ),
			'£ 12,50'      => array( 12.5, 'GBP' ),
			'25'           => array( 25.0, 'USD' ),
		) as $text => $expected ) {
			$this->assertSame( array( 'amount' => $expected[0], 'currency' => $expected[1] ), $price( (string) $text ), (string) $text );
		}
		foreach ( array( '$20-30', 'from $20', '$20/night', '€1.250', 'free', '$$' ) as $text ) {
			$this->assertSame( array(), $price( $text ), $text );
		}

		$links = array( new Field( array( 'key' => 'social_links', 'type' => 'social_links' ) ), 'sanitize_social_links' );
		$this->assertSame(
			array( 'facebook' => 'https://www.facebook.com/bridge', 'twitter' => 'https://x.com/bridge', 'instagram' => 'https://instagram.com/bridge' ),
			$links( 'https://www.facebook.com/bridge, instagram.com/bridge https://x.com/bridge' )
		);
		$this->assertSame( array(), $links( 'https://facebook.example.test@evil.test/ @bridge' ) );
	}

	public function test_a_plain_price_that_can_mean_two_things_is_named() {
		$types = \WBListora\Core\Listing_Type_Registry::instance();
		$types->install_default( 'classified' );
		foreach ( array( '1.250' => true, '1.250 EUR' => true, '0.250' => false, '1.25' => false, '1250' => false, '12.500,00' => false ) as $text => $named ) {
			$row = array( 'meta_price' => (string) $text );
			$this->assertSame( $named, (bool) wb_listora_import_unread( $row, 'classified', 'meta_' ), (string) $text );
			$this->assertSame( ! $named, isset( $row['meta_price'] ), (string) $text );
		}
	}

	private function file( string $text ): string {
		$file = wp_tempnam( 'import' );
		file_put_contents( $file, $text );
		return $file;
	}

	private function saved( string $title, string $key ) {
		$ids = get_posts( array( 'post_type' => 'listora_listing', 'title' => $title, 'post_status' => 'any', 'fields' => 'ids' ) );
		$this->assertCount( 1, $ids, $title );
		return get_post_meta( $ids[0], '_listora_' . $key, true );
	}

	/** Every importer: text is saved, empty says nothing, the exported format is unchanged, an unreadable value is named. */
	private function check_rows( array $messages, string $kind, string $where ) {
		$this->assertCount( 7, wb_listora_normalize_hours( $this->saved( "$kind Text", 'business_hours' ) ) );
		$this->assertSame( json_decode( self::EXPORTED, true ), $this->saved( "$kind Exported", 'business_hours' ) );
		$this->assertEmpty( $this->saved( "$kind Unread", 'business_hours' ) );
		$this->assertSame( array( 'facebook' => 'https://facebook.com/x' ), $this->saved( "$kind Unread", 'social_links' ) );
		$told = array_values( preg_grep( '/could not read/', $messages ) );
		$this->assertCount( 1, $told, implode( "\n", $messages ) );
		$this->assertStringContainsString( $where, $told[0] );
		$this->assertStringContainsString( 'Business Hours, Social', $told[0] );
	}

	private function csv( string $kind ): string {
		return "Name,Hours,Social\n$kind Text,Daily 8am to 6pm,\n$kind Empty,,\n$kind Exported,\"" . str_replace( '"', '""', self::EXPORTED ) . "\",\n$kind Unread,By appointment,https://facebook.com/x https://yelp.com/x\n";
	}

	private function rows( string $kind ): array {
		return array(
			array( 'title' => "$kind Text", 'meta' => array( 'business_hours' => 'Daily 8am to 6pm' ) ),
			array( 'title' => "$kind Empty", 'meta' => array( 'business_hours' => array( array( 'day' => 1, 'open' => '', 'close' => '' ) ), 'social_links' => array( 'facebook' => '' ) ) ),
			array( 'title' => "$kind Exported", 'meta' => array( 'business_hours' => json_decode( self::EXPORTED, true ) ) ),
			array( 'title' => "$kind Unread", 'meta' => array( 'business_hours' => 'By appointment', 'social_links' => array( 'facebook' => 'https://facebook.com/x', 'yelp' => 'https://yelp.com/x' ) ) ),
		);
	}

	private const MAPPING = array( 0 => 'title', 1 => 'meta_business_hours', 2 => 'meta_social_links' );

	public function test_csv() {
		$this->check_rows( CSV_Importer::import( $this->file( $this->csv( 'Csv' ) ), 'restaurant', self::MAPPING )['messages'], 'Csv', 'Row 5' );
	}

	public function test_json() {
		$this->check_rows( JSON_Importer::import( $this->file( wp_json_encode( $this->rows( 'Json' ) ) ), 'restaurant' )['messages'], 'Json', 'Row 4' );
	}

	public function test_geojson() {
		$features = array_map( static fn( $row ) => array( 'type' => 'Feature', 'geometry' => null, 'properties' => array( 'title' => $row['title'] ) + $row['meta'] ), $this->rows( 'Geo' ) );
		$this->check_rows( GeoJSON_Importer::import( $this->file( wp_json_encode( array( 'type' => 'FeatureCollection', 'features' => $features ) ) ), 'restaurant' )['messages'], 'Geo', 'Feature 4' );
	}

	public function test_background_import() {
		foreach ( array( 'csv' => $this->csv( 'Queued' ), 'json' => wp_json_encode( $this->rows( 'Queuedjson' ) ) ) as $format => $text ) {
			$run_id = Background_Import::queue_file( $format, $this->file( $text ), 'restaurant', 'csv' === $format ? self::MAPPING : array(), 4 );
			$this->assertIsString( $run_id );
			for ( $i = 0; $i < 5 && 'done' !== Background_Import::get_progress( $run_id )['status']; $i++ ) {
				Background_Import::run_batch( $run_id );
			}
			$kind = 'csv' === $format ? 'Queued' : 'Queuedjson';
			$this->check_rows( Background_Import::get_progress( $run_id )['messages'], $kind, "$kind Unread" );
		}
	}
}
