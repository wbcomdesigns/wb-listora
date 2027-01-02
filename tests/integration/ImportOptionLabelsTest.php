<?php
/**
 * A file holds option labels a person wrote: they are stored as option values, and a form shows older imports' labels as chosen.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Field;
use WBListora\Core\Listing_Type_Registry;
use WBListora\ImportExport\CSV_Importer;

/**
 * @group listora
 * @group import
 */
class ImportOptionLabelsTest extends WP_UnitTestCase {

	private function field( string $type, array $options ): Field {
		return new Field( array( 'key' => 'extra', 'type' => $type, 'label' => 'Extra', 'options' => $options ) );
	}

	public function test_labels_values_and_lists_are_read() {
		$field = $this->field( 'multiselect', array( 'High chair', 'Gluten free choices', 'Tea, coffee', "Caf\u{e9} & bar" ) );
		$this->assertSame( array( array( 'high-chair', 'gluten-free-choices' ), array() ), $field->match_options( 'High chair, gluten FREE choices' ) );
		$this->assertSame( array( array( 'tea-coffee' ), array() ), $field->match_options( 'Tea, coffee' ) );
		$this->assertSame( array( array( 'tea-coffee', 'high-chair' ), array() ), $field->match_options( 'Tea, coffee | High chair' ) );
		$this->assertSame( array( array( 'high-chair' ), array( 'Sofa' ) ), $field->match_options( 'High chair; Sofa' ) );
		$this->assertSame( array( array( 'cafe-bar' ), array() ), $field->match_options( array( "Caf\u{e9} & bar", 'cafe-bar' ) ) );
		$this->assertSame( array( array( 'high-chair' ), array() ), $field->match_options( '["high-chair"]' ) );
	}

	public function test_signs_and_swapped_labels_are_not_mixed_up() {
		$price = $this->field( 'select', array( array( 'value' => '1', 'label' => '$' ), array( 'value' => '2', 'label' => '$$' ) ) );
		$this->assertSame( array( array( '2' ), array() ), $price->match_options( '$$' ) );
		$this->assertSame( array( array(), array( '$$$' ) ), $price->match_options( '$$$' ) );
		$swap = $this->field( 'select', array( array( 'value' => 'a', 'label' => 'b' ), array( 'value' => 'b', 'label' => 'c' ) ) );
		$this->assertSame( array( array( 'b' ), array() ), $swap->match_options( 'b' ) );
		$this->assertSame( array( array( 'PHP', 'Go' ), array() ), $this->field( 'multiselect', array() )->match_options( 'PHP, Go' ) );
	}

	public function test_csv_stores_values_and_names_what_no_option_matches() {
		Listing_Type_Registry::instance()->install_default( 'restaurant' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$file = wp_tempnam( 'import' );
		file_put_contents( $file, "Name,Cuisine,Reservations\nOne,\"Italian, Chinese\",No\nTwo,\"Italian, Martian\",Maybe\n" );
		$messages = CSV_Importer::import( $file, 'restaurant', array( 0 => 'title', 1 => 'meta_cuisine', 2 => 'meta_reservations' ) )['messages'];
		$saved    = static function ( $title, $key ) {
			$id = get_posts( array( 'post_type' => 'listora_listing', 'title' => $title, 'post_status' => 'any', 'fields' => 'ids' ) )[0];
			return get_post_meta( $id, '_listora_' . $key, true );
		};
		$this->assertSame( array( 'italian', 'chinese' ), $saved( 'One', 'cuisine' ) );
		$this->assertSame( 'no', $saved( 'One', 'reservations' ) );
		$this->assertSame( array( 'italian' ), $saved( 'Two', 'cuisine' ) );
		$this->assertEmpty( $saved( 'Two', 'reservations' ) );
		$told = array_values( preg_grep( '/could not read/', $messages ) );
		$this->assertCount( 1, $told );
		$this->assertStringContainsString( 'Row 3', $told[0] );
		$this->assertStringContainsString( 'Cuisine, Reservations', $told[0] );
	}

	public function test_a_form_shows_a_label_stored_by_an_older_import() {
		$render = static function ( Field $field, $value ): string {
			ob_start();
			wb_listora_render_submission_field( $field, $value );
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( 'value="no" selected', $render( $this->field( 'select', array( 'Yes', 'No' ) ), 'No' ) );
		$this->assertStringContainsString( 'value="high-chair" checked', $render( $this->field( 'multiselect', array( 'High chair' ) ), array( 'High chair' ) ) );
		$this->assertStringNotContainsString( 'selected', $render( $this->field( 'select', array( 'Yes', 'No' ) ), '' ) );
	}
}
