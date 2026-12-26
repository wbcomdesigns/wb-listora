<?php
/**
 * A rental says what its price is for, and existing property types get the field once.
 *
 * @package WBListora\Tests
 */

namespace WBListora\Tests\Integration;

use WBListora\Core\Listing_Type_Defaults;
use WBListora\Core\Listing_Type_Registry;
use WBListora\DB\Migrator;
use WP_UnitTestCase;

/**
 * @group listora
 */
class RentPeriodTest extends WP_UnitTestCase {

	public function test_the_period_shows_with_the_price_of_a_rental_only(): void {
		$registry = Listing_Type_Registry::instance();
		$registry->save_type( 'qa-property', array( 'props' => array( 'name' => 'QA Property' ) ) + Listing_Type_Defaults::get_all()['real-estate'] );
		$registry->flush();
		$registry->init();
		$type = $registry->get( 'qa-property' );
		$meta = array( 'price' => array( 'amount' => 1200 ), 'listing_action' => 'rent', 'rent_period' => 'month' );
		$this->assertSame( '$1,200 per month', wb_listora_card_price( $type, $meta ) );
		$this->assertSame( '$1,200 per month', wb_listora_detail_field( $type->get_field( 'price' ), $meta, $type )['value'] );
		$this->assertNull( wb_listora_detail_field( $type->get_field( 'rent_period' ), $meta, $type ), 'Not a second row.' );
		$this->assertSame( '$1,200', wb_listora_card_price( $type, array( 'listing_action' => 'sale' ) + $meta ), 'Now for sale.' );
		$this->assertSame( '$1,200', wb_listora_card_price( $type, array( 'rent_period' => '' ) + $meta ) );
		$this->assertSame( 'Free', wb_listora_card_price( $type, array( 'price' => array( 'amount' => 0 ) ) + $meta ) );
	}

	public function test_saved_types_get_the_field_after_the_price_once(): void {
		$with  = $this->saved_type( 'rent' );
		$other = $this->saved_type( 'sale' );
		Migrator::migrate_1_9_1_27();
		Migrator::migrate_1_9_1_27();
		$this->assertSame( array( 'listing_action', 'price', 'rent_period', 'bedrooms' ), $this->keys( $with ) );
		$this->assertSame( array( 'listing_action', 'price', 'bedrooms' ), $this->keys( $other ), 'No rentals, no field.' );
	}

	private function saved_type( string $action ): int {
		$id = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_type' ) );
		update_term_meta( $id, '_listora_field_groups', array( array( 'key' => 'a', 'fields' => array() ), array( 'key' => 'b', 'fields' => array(
			array( 'key' => 'listing_action', 'type' => 'select', 'options' => array( array( 'value' => $action, 'label' => 'x' ) ) ),
			array( 'key' => 'price', 'type' => 'price' ),
			array( 'key' => 'bedrooms', 'type' => 'number' ),
		) ) ) );
		return $id;
	}

	private function keys( int $id ): array {
		return array_column( get_term_meta( $id, '_listora_field_groups', true )[1]['fields'], 'key' );
	}
}
