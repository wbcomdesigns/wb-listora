<?php
/**
 * A review that waits for approval reaches the site admin, and nobody else (Basecamp 10642371006).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ReviewPendingEmailTest extends WP_UnitTestCase {

	private array $sent = array();
	private int $listing = 0;

	public function set_up() {
		parent::set_up();
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		// The test set-up hooks a second mailer; a web request has one.
		foreach ( array( 'wb_listora_review_submitted', 'wb_listora_review_status_changed' ) as $hook ) {
			remove_all_actions( $hook );
		}
		new \WBListora\Workflow\Notifications();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->sent[] = $atts;
				return true;
			},
			10,
			2
		);
		$owner         = self::factory()->user->create( array( 'role' => 'subscriber', 'user_email' => 'owner@example.test' ) );
		$this->listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $owner, 'post_title' => 'Quay Books' ) );
		$this->sent    = array();
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		wb_listora_get_setting( null, null, true );
		parent::tear_down();
	}

	private function settings( array $settings ): void {
		update_option( 'wb_listora_settings', $settings );
		wb_listora_get_setting( null, null, true );
	}

	private function call( string $method, string $route, int $user, array $body ): array {
		wp_set_current_user( $user );
		$req = new WP_REST_Request( $method, $route );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( $body ) );
		$res = rest_do_request( $req );
		$this->assertLessThan( 300, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		return $res->get_data();
	}

	private function review( string $role = 'subscriber' ): array {
		$user = self::factory()->user->create( array( 'role' => $role, 'user_email' => uniqid( 'ben' ) . '@example.test' ) );
		$data = $this->call( 'POST', "/listora/v1/listings/{$this->listing}/reviews", $user, array( 'overall_rating' => 4, 'title' => 'Lovely shop', 'content' => 'A lovely shop with many old books and good advice.' ) );
		return array( (int) $data['id'], $user );
	}

	private function waiting(): array {
		return array_values( array_filter( $this->sent, static fn( $m ) => false !== strpos( $m['subject'], 'waits for your approval' ) ) );
	}

	public function test_the_admin_is_told_and_only_the_admin() {
		$this->settings( array( 'reviews' => array( 'auto_approve' => 0 ) ) );
		$this->review();
		$this->assertCount( 1, $this->sent );
		$mail = $this->waiting()[0];
		$this->assertSame( get_option( 'admin_email' ), $mail['to'] );
		$this->assertStringContainsString( 'Lovely shop', $mail['message'] );
		$this->assertStringContainsString( 'page=listora-reviews', $mail['message'] );
		$this->assertStringNotContainsString( '@example.test', $mail['message'] );
	}

	public function test_an_edited_review_waits_again_but_the_approval_itself_does_not_mail_the_admin() {
		$this->settings( array( 'reviews' => array( 'auto_approve' => 0 ) ) );
		list( $id, $member ) = $this->review();
		$this->sent          = array();
		$this->call( 'PUT', "/listora/v1/reviews/{$id}", self::factory()->user->create( array( 'role' => 'administrator' ) ), array( 'status' => 'approved' ) );
		$this->assertCount( 0, $this->waiting() );
		$this->call( 'PUT', "/listora/v1/reviews/{$id}", $member, array( 'content' => 'An edited text about the lovely shop and its books.' ) );
		$this->assertCount( 1, $this->waiting() );
		$this->call( 'PUT', "/listora/v1/reviews/{$id}", $member, array( 'content' => 'Edited once more while it waits for the approval.' ) );
		$this->assertCount( 1, $this->waiting(), 'Still waiting: no second mail.' );
	}

	public function test_no_mail_when_nothing_waits_or_it_is_switched_off() {
		$this->settings( array( 'reviews' => array( 'auto_approve' => 1 ) ) );
		$this->review();
		$this->settings( array( 'reviews' => array( 'auto_approve' => 0 ), 'notifications' => array( 'review_pending' => 0 ) ) );
		$this->review();
		$this->assertCount( 0, $this->waiting() );
	}
}
