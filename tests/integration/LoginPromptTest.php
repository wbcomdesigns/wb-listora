<?php
/**
 * Every guest-gated block shows the one login prompt (10606983910).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class LoginPromptTest extends WP_UnitTestCase {

	private function prompt( string $block ): string {
		wp_set_current_user( 0 );
		return render_block( array( 'blockName' => $block, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
	}

	public function test_dashboard_and_add_listing_share_the_prompt_and_its_h1() {
		update_option( 'users_can_register', 0 );
		foreach ( array( 'listora/user-dashboard', 'listora/listing-submission' ) as $block ) {
			$html = $this->prompt( $block );
			$this->assertStringContainsString( 'listora-login-prompt', $html, $block );
			$this->assertMatchesRegularExpression( '/<h1 class="listora-empty__title">/', $html, $block . ': the prompt is the page, so its title is the h1.' );
			$this->assertStringNotContainsString( 'Create Account', $html, $block . ': no register link while registration is closed.' );
		}
	}

	public function test_create_account_follows_the_registration_setting_and_filter() {
		update_option( 'users_can_register', 1 );
		$this->assertStringContainsString( 'Create Account', $this->prompt( 'listora/user-dashboard' ) );

		update_option( 'users_can_register', 0 );
		$invite = static fn() => 'https://example.org/invite/';
		add_filter( 'wb_listora_submission_register_url', $invite );
		$this->assertStringContainsString( 'https://example.org/invite/', $this->prompt( 'listora/user-dashboard' ) );
		remove_filter( 'wb_listora_submission_register_url', $invite );
	}
}
