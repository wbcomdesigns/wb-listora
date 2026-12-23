<?php
/**
 * One display path for money: a converter changes what is shown, never what is stored.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WP_UnitTestCase;
use WBListora\Core\Field;

/**
 * @group listora
 */
class DisplayAmountTest extends WP_UnitTestCase {

	public function tear_down() {
		remove_all_filters( 'wb_listora_display_amount' );
		parent::tear_down();
	}

	public function test_converter_changes_display_but_not_charged_amounts() {
		add_filter(
			'wb_listora_display_amount',
			static function ( $display, $exact ) {
				return $exact ? $display : array(
					'amount'   => $display['amount'] * 2,
					'currency' => 'EUR',
				);
			},
			10,
			2
		);

		$this->assertSame( '€100', wb_listora_format_currency( 50 ) );
		$this->assertSame( '$25.00', wb_listora_format_currency( 25, 'USD', true ), 'Charged money stays as recorded.' );
	}

	public function test_bad_filter_return_is_ignored() {
		add_filter( 'wb_listora_display_amount', '__return_null' );
		$this->assertSame( '$50', wb_listora_format_currency( 50, 'USD' ) );
	}

	public function test_number_field_with_money_option_uses_site_currency() {
		$salary = new Field(
			array(
				'key'      => 'salary_min',
				'type'     => 'number',
				'currency' => true,
			)
		);
		$plain  = new Field(
			array(
				'key'  => 'bedrooms',
				'type' => 'number',
			)
		);

		$this->assertSame( wb_listora_format_currency( 950 ), wb_listora_format_card_value( $salary, 950 ) );
		$this->assertSame( '3', wb_listora_format_card_value( $plain, 3 ) );
	}

	/**
	 * A year is not an amount, decimals stay, and money does not change (BC 10628936493).
	 *
	 * @dataProvider number_fields
	 *
	 * @param string $key      Field key.
	 * @param string $value    Stored value.
	 * @param string $expected Shown text.
	 */
	public function test_number_fields( string $key, string $value, string $expected ) {
		$field = new \WBListora\Core\Field( array( 'key' => $key, 'type' => 'number' ) );
		$this->assertSame( $expected, wb_listora_format_card_value( $field, $value ) );
	}

	/** @return array<string,array{string,string,string}> */
	public function number_fields(): array {
		return array(
			'year established'  => array( 'year_established', '2019', '2019' ),
			'year built'        => array( 'year_built', '1931', '1931' ),
			'owner\'s own year' => array( 'model_year', '2021', '2021' ),
			'not a real year'   => array( 'year_built', '12000', '12,000' ),
			'price per year'    => array( 'price_per_year', '2000', '2,000' ),
			'years of work'     => array( 'experience_years', '1200', '1,200' ),
			'area'              => array( 'area_sqft', '1850', '1,850' ),
			'half a bathroom'   => array( 'bathrooms', '2.5', '2.5' ),
			'whole, stored .00' => array( 'bathrooms', '2.00', '2' ),
		);
	}

	public function test_a_money_field_keeps_its_currency() {
		foreach ( array( 'salary_min', 'price_per_year', 'year_price' ) as $key ) {
			$field = new \WBListora\Core\Field( array( 'key' => $key, 'type' => 'number', 'currency' => true ) );
			$this->assertSame( wb_listora_format_currency( 2000.0 ), wb_listora_format_card_value( $field, '2000' ) );
			$this->assertStringStartsWith( '$', wb_listora_format_card_value( $field, '2000' ) );
		}
	}
}
