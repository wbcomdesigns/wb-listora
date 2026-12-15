<?php
/**
 * Counted strings follow the count (10607187775).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class PluralFormsTest extends WP_UnitTestCase {

	public function test_grid_count_reads_singular_at_one_and_plural_otherwise() {
		$this->assertSame( "Showing 1\u{2013}1 of 1 listing", wb_listora_grid_count_text( 1, 1, 1 ) );
		$this->assertSame( "Showing 1\u{2013}2 of 2 listings", wb_listora_grid_count_text( 1, 2, 2 ) );
		$this->assertSame( '0 results', wb_listora_grid_count_text( 0, 0, 0 ) );
	}

	public function test_script_forms_and_table_follow_the_language_rule() {
		$this->assertSame( array( '%s credit', '%s credits' ), wb_listora_js_plural( _n_noop( '%s credit', '%s credits', 'wb-listora' ) ) );
		$table = wb_listora_plural_table();
		$this->assertCount( 200, $table );
		$this->assertSame( array( 1, 0, 1 ), array_slice( $table, 0, 3 ), 'English: only 1 takes the singular.' );
	}

	public function test_fractions_take_the_last_form_and_negatives_count_by_size() {
		$this->assertSame( 1, wb_listora_plural_n( 1 ) );
		$this->assertSame( 1, wb_listora_plural_n( -1 ) );
		foreach ( array( 0.5, 1.5 ) as $amount ) {
			$this->assertSame( '%s credits', _n( '%s credit', '%s credits', wb_listora_plural_n( $amount ), 'wb-listora' ), "$amount credits" );
		}
	}
}
