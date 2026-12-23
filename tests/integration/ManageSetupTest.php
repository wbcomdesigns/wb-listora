<?php
/**
 * Setup state and run-setup.
 *
 * @package WBListora
 */

use WBListora\Core\Page_Registry;

/**
 * @group listora
 */
class ManageSetupTest extends WP_UnitTestCase {

	public function tear_down() {
		\WBListora\Core\Capabilities::sync_submission_roles( \WBListora\Core\Capabilities::default_submission_roles() ); // Role changes stay in memory after the rollback.
		parent::tear_down();
	}

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function setup_answer( string $method, bool $dry_run = false ): array {
		$request = new WP_REST_Request( $method, '/listora/v1/manage/setup' );
		if ( $dry_run ) {
			$request->set_param( 'dry_run', true );
		}
		$answer = rest_do_request( $request );
		$this->assertSame( 200, $answer->get_status() );
		return $answer->get_data();
	}

	/** A site on which nothing was set up. */
	private function fresh(): void {
		foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( array( 'directory', 'submission', 'dashboard' ) as $key ) {
			delete_option( "wb_listora_{$key}_page_id" );
		}
		delete_option( Page_Registry::OPTION_CREATED );
		delete_option( 'wb_listora_setup_complete' );
		update_option( 'wb_listora_settings', array() );
		wb_listora_get_setting( null, null, true );
		get_role( 'administrator' )->remove_cap( 'edit_others_listora_listings' );
	}

	private function pages(): int {
		return (int) wp_count_posts( 'page' )->publish;
	}

	public function test_setup_adds_what_is_missing_once() {
		$this->fresh();
		$state = $this->setup_answer( 'GET' );
		$this->assertFalse( $state['complete'] );
		$this->assertCount( 5, $state['can_fix'] );

		$dry = $this->setup_answer( 'POST', true );
		$this->assertSame( $state['can_fix'], $dry['changed'] );
		$this->assertSame( array( 0, false ), array( $this->pages(), get_role( 'administrator' )->has_cap( 'edit_others_listora_listings' ) ) );

		$ran = $this->setup_answer( 'POST' );
		$this->assertSame( $state['can_fix'], $ran['changed'] );
		$this->assertTrue( $ran['complete'] );
		$this->assertSame( array( 3, true ), array( $this->pages(), get_role( 'administrator' )->has_cap( 'edit_others_listora_listings' ) ) );

		$this->assertSame( array(), $this->setup_answer( 'POST' )['changed'] );
		$this->assertSame( 3, $this->pages() );
	}

	public function test_the_owners_choices_stay() {
		$this->fresh();
		$this->setup_answer( 'POST' );
		wp_delete_post( Page_Registry::get_id( 'dashboard' ), true );
		delete_option( 'wb_listora_setup_complete' );
		$chosen = array( 'map_provider' => 'google', 'map_default_lat' => 12.5, 'notifications' => array( 'lead_received' => 0 ), 'submission_roles' => array( 'editor' ) );
		update_option( 'wb_listora_settings', $chosen );
		wb_listora_get_setting( null, null, true );

		$this->setup_answer( 'POST' );
		$this->assertSame( 2, $this->pages(), 'A page the owner deleted does not come back.' );
		$this->assertSame( $chosen, array_intersect_key( get_option( 'wb_listora_settings' ), $chosen ) );
	}

	public function test_only_an_administrator() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		foreach ( array( 'GET', 'POST' ) as $method ) {
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( $method, '/listora/v1/manage/setup' ) )->get_status() );
		}
	}
}
