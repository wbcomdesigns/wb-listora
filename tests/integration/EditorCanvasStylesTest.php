<?php
/**
 * Block previews in the editor get the shared styles.
 *
 * @package WBListora
 */

/**
 * @group listora
 */
class EditorCanvasStylesTest extends WP_UnitTestCase {

	public function tear_down() {
		$GLOBALS['wp_styles'] = null;
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_editor_loads_the_shared_styles_before_the_block_styles() {
		$GLOBALS['wp_styles'] = null;
		$handle               = WP_Block_Type_Registry::get_instance()->get_registered( 'listora/user-dashboard' )->style_handles[0];
		wp_register_style( $handle, 'http://example.org/style.css', array(), '1' );

		do_action( 'enqueue_block_assets' );
		$this->assertFalse( wp_style_is( 'listora-base', 'enqueued' ), 'On the site a block asks for them itself.' );

		set_current_screen( 'post' );
		do_action( 'enqueue_block_assets' );
		$this->assertTrue( wp_style_is( 'listora-base', 'enqueued' ) );
		$this->assertContains( 'listora-base', wp_styles()->registered[ $handle ]->deps );
		$this->assertFalse( wp_styles()->registered['listora-isolation']->src, 'The reset would strip unlayered styles.' );
	}
}
