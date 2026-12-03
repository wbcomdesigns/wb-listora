<?php
/**
 * A page already placed in a menu by a Custom Link, or used as the front page, is not offered again.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class MenuPromptCustomLinkTest extends WP_UnitTestCase {

	public function test_a_relative_and_an_absolute_link_to_a_page_compare_equal() {
		$method = new ReflectionMethod( \WBListora\Admin\Menu_Prompt::class, 'path_of' );
		$method->setAccessible( true );
		$this->assertSame( $method->invoke( null, home_url( '/listings/' ) ), $method->invoke( null, '/listings/' ) );
		$this->assertNotSame( $method->invoke( null, home_url( '/listings/' ) ), $method->invoke( null, 'https://elsewhere.test/listings/' ) );
	}
}
