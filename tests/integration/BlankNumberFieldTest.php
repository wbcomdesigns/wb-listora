<?php
/**
 * A blank optional number field stays blank; it is never saved as 0.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Field;
use WBListora\Core\Meta_Handler;

/**
 * @group listora
 */
class BlankNumberFieldTest extends WP_UnitTestCase {

	private function saved( $raw ) {
		$field   = new Field( array( 'key' => 'year_established', 'type' => 'number' ) );
		$post_id = self::factory()->post->create();
		Meta_Handler::set_value( $post_id, 'year_established', call_user_func( $field->get_sanitize_callback(), $raw ) );
		return get_post_meta( $post_id, WB_LISTORA_META_PREFIX . 'year_established', true );
	}

	public function test_blank_stays_blank() {
		$this->assertSame( '', $this->saved( '' ) );
		$this->assertSame( '', $this->saved( null ) );
		$this->assertSame( '', $this->saved( 'not a number' ) );
	}

	public function test_an_explicit_zero_stays_zero() {
		$this->assertEquals( 0, $this->saved( '0' ) );
		$this->assertNotSame( '', $this->saved( '0' ) );
	}

	public function test_a_number_is_kept() {
		$this->assertEquals( 1998, $this->saved( '1998' ) );
	}
}
