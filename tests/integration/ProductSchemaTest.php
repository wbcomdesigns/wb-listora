<?php
/**
 * A product listing states a complete offer, or does not claim to be one on its card.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Meta_Handler;
use WBListora\Schema\Schema_Generator;

/**
 * @group listora
 */
class ProductSchemaTest extends WP_UnitTestCase {

	private function classified( array $meta ): int {
		$registry = \WBListora\Core\Listing_Type_Registry::instance();
		$registry->install_default( 'classified' );
		$registry->flush();
		$registry->init();
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		wp_set_object_terms( $id, 'classified', 'listora_listing_type' );
		foreach ( $meta as $key => $value ) {
			Meta_Handler::set_value( $id, $key, $value );
		}
		return $id;
	}

	public function test_the_offer_carries_currency_availability_and_condition() {
		$id   = $this->classified(
			array(
				'price'        => array(
					'amount'   => 8990,
					'currency' => 'NZD',
				),
				'condition'    => 'used',
				'availability' => 'available',
			)
		);
		$data = Schema_Generator::for_listing( $id )->get_data();

		$this->assertSame( 'NZD', $data['offers']['priceCurrency'] );
		$this->assertSame( 'https://schema.org/InStock', $data['offers']['availability'] );
		$this->assertSame( 'https://schema.org/UsedCondition', $data['offers']['itemCondition'] );
		$this->assertArrayNotHasKey( 'availability', $data );
		$this->assertArrayNotHasKey( 'itemCondition', $data );
	}

	public function test_a_product_without_a_price_has_no_offer() {
		$this->assertSame( array(), Schema_Generator::product_offer( $this->classified( array() ) ) );
	}
}
