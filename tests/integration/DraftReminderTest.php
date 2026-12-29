<?php
/**
 * The draft reminder goes out once, 48 hours after the draft was last changed.
 *
 * @package WBListora\Tests
 */

use WBListora\Workflow\Expiration_Cron;

/**
 * @group listora
 * @group cron
 */
class DraftReminderTest extends WP_UnitTestCase {

	/** Listings the reminder fired for. */
	private array $reminded = array();

	public function set_up() {
		parent::set_up();
		add_action(
			'wb_listora_draft_reminder',
			function ( $post_id ) {
				$this->reminded[] = $post_id;
			}
		);
	}

	private function draft( int $hours_ago ): int {
		// A draft inserted once keeps post_modified_gmt at zero, as over REST and abilities.
		$id = wp_insert_post(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'draft',
				'post_title'  => 'Draft',
				'post_date'   => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', time() - $hours_ago * HOUR_IN_SECONDS ) ),
			)
		);
		$this->assertSame( '0000-00-00 00:00:00', get_post( $id )->post_modified_gmt );
		return $id;
	}

	/**
	 * @dataProvider timezones
	 */
	public function test_only_a_draft_older_than_48_hours_is_reminded_once( string $timezone ) {
		update_option( 'timezone_string', $timezone );
		$fresh = $this->draft( 0 );
		$near  = $this->draft( 47 );
		$old   = $this->draft( 49 );

		( new Expiration_Cron() )->send_draft_reminders();
		( new Expiration_Cron() )->send_draft_reminders();

		$this->assertSame( array( $old ), $this->reminded );
		$this->assertSame( '', get_post_meta( $fresh, '_listora_draft_reminded', true ) );
		$this->assertSame( '', get_post_meta( $near, '_listora_draft_reminded', true ) );
	}

	public function timezones(): array {
		return array( array( 'UTC' ), array( 'Pacific/Auckland' ), array( 'America/Los_Angeles' ) );
	}

	public function test_a_draft_without_a_date_is_not_old() {
		global $wpdb;
		$id = $this->draft( 0 );
		$wpdb->update( $wpdb->posts, array( 'post_modified' => '0000-00-00 00:00:00' ), array( 'ID' => $id ) );
		( new Expiration_Cron() )->send_draft_reminders();
		$this->assertSame( array(), $this->reminded );
	}

	public function test_the_api_gives_a_new_draft_a_real_updated_at() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id   = $this->draft( 0 );
		$data = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/listings/' . $id ) )->get_data();
		$this->assertSame( gmdate( 'Y-m-d' ), substr( (string) $data['updated_at'], 0, 10 ) );
	}
}
