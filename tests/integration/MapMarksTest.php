<?php
/**
 * The map answer stays small on a big directory and still counts every listing.
 *
 * @package WBListora\Tests
 */

use WBListora\Search\Search_Engine;

/**
 * @group listora
 * @group search
 */
class MapMarksTest extends WP_UnitTestCase {

	private int $next = 900000;

	/** @param array<int,array{0:float,1:float}> $places */
	private function listings_at( array $places ): void {
		global $wpdb;
		foreach ( array_chunk( $places, 500 ) as $chunk ) {
			$index = array();
			$geo   = array();
			foreach ( $chunk as list( $lat, $lng ) ) {
				$id      = $this->next++;
				$index[] = $wpdb->prepare( "(%d,'publish','Place','','',%f,%f)", $id, $lat, $lng );
				$geo[]   = $wpdb->prepare( '(%d,%f,%f)', $id, $lat, $lng );
			}
			$wpdb->query( "INSERT INTO {$wpdb->prefix}listora_search_index (listing_id,status,title,content_text,meta_text,lat,lng) VALUES " . implode( ',', $index ) );
			$wpdb->query( "INSERT INTO {$wpdb->prefix}listora_geo (listing_id,lat,lng) VALUES " . implode( ',', $geo ) );
		}
	}

	private function map( array $args ): array {
		return ( new Search_Engine() )->map_clusters( $args );
	}

	private function assert_counts_add_up( int $expected, array $map ): void {
		$this->assertSame( $expected, $map['total'] );
		$this->assertSame( $expected, count( $map['points'] ) + (int) array_sum( array_column( $map['clusters'], 'count' ) ) );
	}

	public function test_two_thousand_spots_make_at_most_500_marks_in_a_few_queries() {
		$places = array();
		for ( $i = 0; $i < 2000; $i++ ) {
			$places[] = array( -80 + intdiv( $i, 50 ) * 4, -174 + ( $i % 50 ) * 7 );
		}
		$this->listings_at( $places );

		$tries = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$tries ) {
				$tries += (int) str_contains( $sql, 'GROUP BY cell_lat' );
				return $sql;
			}
		);

		foreach ( array( 0, 5, 11, 22 ) as $zoom ) {
			$tries = 0;
			$map    = $this->map( array( 'zoom' => $zoom ) );
			$marks  = count( $map['points'] ) + count( $map['clusters'] );
			$this->assertGreaterThan( 0, $marks );
			$this->assertLessThanOrEqual( Search_Engine::MAX_MAP_MARKS, $marks, "zoom $zoom" );
			$this->assert_counts_add_up( 2000, $map );
			$this->assertLessThanOrEqual( 6, $tries, "zoom $zoom" );
		}
	}

	public function test_close_listings_join_far_out_and_separate_close_up() {
		$this->listings_at( array( array( 40.7100, -74.0100 ), array( 40.7200, -74.0200 ) ) );

		$this->assertCount( 1, $this->map( array( 'zoom' => 5 ) )['clusters'] );
		$this->assertCount( 2, $this->map( array( 'zoom' => 16 ) )['points'] );
	}

	/**
	 * @dataProvider boxes_over_the_date_line
	 */
	public function test_a_box_over_the_180_degree_line_finds_both_sides( float $west, float $east, int $expected ) {
		$this->listings_at( array( array( -17.8, 178.4 ), array( -16.8, -179.9 ), array( -17.0, 10.0 ) ) );

		$bounds = array( 'sw_lat' => -20, 'ne_lat' => -15, 'sw_lng' => $west, 'ne_lng' => $east );
		$this->assert_counts_add_up( $expected, $this->map( array( 'zoom' => 8, 'bounds' => $bounds ) ) );
		$this->assertSame( $expected, ( new Search_Engine() )->search( array( 'bounds' => $bounds ) )['total'] );
	}

	public function boxes_over_the_date_line(): array {
		return array(
			'as the maps send it, going east' => array( 175, 185, 2 ),
			'as the maps send it, going west' => array( -185, -175, 2 ),
			'as degrees on the globe'         => array( 175, -175, 2 ),
			'one turn further'                => array( 535, 545, 2 ),
			'the whole world and more'        => array( -200, 200, 3 ),
			'an ordinary box'                 => array( 170, 179, 1 ),
		);
	}
}
