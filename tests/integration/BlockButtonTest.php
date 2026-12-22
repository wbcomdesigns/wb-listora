<?php
/**
 * Block on a review carries its question, and brings the dialog that asks it.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class BlockButtonTest extends WP_UnitTestCase {

	public function test_the_button_brings_its_question_and_the_dialog() {
		do_action( 'wp_enqueue_scripts' );
		wp_dequeue_script( 'listora-confirm' );
		add_filter( 'wb_listora_block_member_message', static fn( $text, $id ) => "$text Also member $id <b>everywhere</b>.", 10, 2 );

		$context = wb_listora_block_button_context( 7, "Ann O'Hara" );

		$this->assertSame( 7, $context['blockUserId'] );
		$this->assertStringContainsString( "Ann O'Hara", $context['blockTitle'] );
		$this->assertStringContainsString( 'Blocked Members', $context['blockMessage'] );
		$this->assertTrue( wp_script_is( 'listora-confirm', 'enqueued' ) );

		// What a filter returns cannot leave the attribute.
		$attribute = wp_interactivity_data_wp_context( $context );
		$this->assertStringNotContainsString( '<b>', $attribute );
		$this->assertSame( 2, substr_count( $attribute, "'" ) );
	}

	public function test_nothing_is_blocked_without_the_dialog() {
		$js   = file_get_contents( WB_LISTORA_PLUGIN_DIR . 'src/interactivity/store.js' );
		$body = strstr( $js, 'async blockReviewAuthor' );
		$this->assertLessThan( strpos( $body, "path: '/listora/v1/me/blocks'" ), strpos( $body, '!! window.listoraConfirm && await' ) );
	}
}
