<?php
/**
 * CSV export writes through a temporary file that is never web-readable.
 *
 * @package WBListora\Tests
 */

use WBListora\ImportExport\CSV_Exporter;
use WBListora\Tests\Factories\Factories;

/**
 * @group listora
 */
class CsvExportTest extends WP_UnitTestCase {

	public function test_export_file_is_outside_uploads_and_complete() {
		$first  = Factories::listing()->create( array( 'title' => 'Export One', 'type_slug' => 'restaurant' ) );
		$second = Factories::listing()->create( array( 'title' => '=Export Two', 'type_slug' => 'restaurant' ) );

		$path = CSV_Exporter::export( array( 'type' => 'restaurant' ) );

		$this->assertIsString( $path );
		$this->assertStringStartsNotWith( wp_upload_dir()['basedir'], $path, 'Nothing may be written under the public uploads folder.' );

		$lines = file( $path, FILE_IGNORE_NEW_LINES );
		wp_delete_file( $path );

		$this->assertStringStartsWith( 'ID,Title', $lines[0] );
		$this->assertCount( 3, array_filter( $lines ), 'Header plus the two listings.' );
		$this->assertStringContainsString( "'=Export Two", implode( "\n", $lines ), 'Formula cells stay neutralised.' );
		$this->assertContains( $first, CSV_Exporter::listing_ids( array( 'type' => 'restaurant' ) ) );
		$this->assertContains( $second, CSV_Exporter::listing_ids( array( 'type' => 'restaurant' ) ) );
	}

	public function test_every_header_is_unique() {
		// Classified and Education label their address field "Location", the same as the core column.
		\WBListora\Core\Listing_Type_Registry::instance()->save_type(
			'qa-csv-loc',
			array(
				'props'        => array( 'name' => 'QA CSV' ),
				'field_groups' => array( array( 'key' => 'where', 'label' => 'Where', 'fields' => array( array( 'key' => 'address', 'label' => 'Location', 'type' => 'text' ) ) ) ),
			)
		);
		Factories::listing()->create( array( 'title' => 'Header Check', 'type_slug' => 'qa-csv-loc' ) );

		$path    = CSV_Exporter::export( array( 'type' => 'qa-csv-loc' ) );
		$handle  = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading the test's own temp file.
		$headers = fgetcsv( $handle, null, ',', '"', '\\' );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same file.
		wp_delete_file( $path );

		$this->assertSame( array_unique( $headers ), $headers, 'Two "Location" columns sent the address into the location on re-import.' );
		$this->assertContains( 'Location (address)', $headers );
	}

	public function test_a_page_loads_only_its_own_listings() {
		global $wpdb;
		\WBListora\Core\Listing_Type_Registry::instance()->install_default( 'hotel' );
		$ids = self::factory()->post->create_many( CSV_Exporter::PAGE + 3, array( 'post_type' => 'listora_listing', 'post_status' => 'pending', 'post_date' => '2026-01-02 10:00:00' ) );
		wp_set_object_terms( $ids[0], 'hotel', 'listora_listing_type' ); // Only on the last page, and not published.

		$largest = 0;
		$count   = static function ( $query ) use ( &$largest ) {
			$largest = max( $largest, preg_match( '/IN \(([\d, ]+)\)/', $query, $in ) ? substr_count( $in[1], ',' ) + 1 : 0 );
			return $query;
		};
		add_filter( 'query', $count );
		$first  = CSV_Exporter::page( array( 'status' => 'pending' ), 1 );
		$second = CSV_Exporter::page( array( 'status' => 'pending' ), 2 );
		remove_filter( 'query', $count );

		$this->assertSame( array( CSV_Exporter::PAGE + 3, 2, 3 ), array( $first['total'], $first['total_pages'], count( $second['rows'] ) ) );
		$this->assertEqualsCanonicalizing( $ids, array_merge( array_column( $first['rows'], 0 ), array_column( $second['rows'], 0 ) ), 'Same date: each listing once.' );
		$this->assertGreaterThan( 11, count( $first['columns'] ), 'Page 1 names the fields of a type that is only on page 2.' );
		$this->assertCount( count( $first['columns'] ), $second['rows'][0] );
		$this->assertLessThanOrEqual( CSV_Exporter::PAGE, $largest, 'No query carries the IDs of the whole directory.' );
	}

	public function test_nothing_to_export_is_an_error_not_an_empty_file() {
		$result = CSV_Exporter::export( array( 'type' => 'no-such-type' ) );

		$this->assertWPError( $result );
	}
}
