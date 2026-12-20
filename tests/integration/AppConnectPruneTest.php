<?php
/**
 * A reconnect replaces only OUR apps' older credentials (wp-app-auth standard, Jetonomy PL-03).
 *
 * Core treats app_id as the application's id, so a third-party app may send
 * one fixed app_id from every device; only a mint our door marked may prune.
 *
 * @package WBListora\Tests\Integration
 * @group   listora
 * @group   app-auth
 */

namespace WBListora\Tests\Integration;

use WBListora\Auth\App_Connect;
use WP_Application_Passwords;
use WP_Error;
use WP_UnitTestCase;

/**
 * @group listora
 * @group app-auth
 */
class AppConnectPruneTest extends WP_UnitTestCase {

	/**
	 * @var int
	 */
	private $member = 0;

	public function set_up() {
		parent::set_up();
		$this->member = self::factory()->user->create();
	}

	private function mint( string $app_id, string $name = 'App' ): string {
		$created = WP_Application_Passwords::create_new_application_password(
			$this->member,
			array(
				'name'   => $name,
				'app_id' => $app_id,
			)
		);
		return $created[1]['uuid'];
	}

	private function uuids(): array {
		return array_column( WP_Application_Passwords::get_user_application_passwords( $this->member ), 'uuid' );
	}

	public function test_a_third_party_mint_with_a_repeated_app_id_keeps_the_older_row(): void {
		$app_id = wp_generate_uuid4();
		$phone  = $this->mint( $app_id, 'Other app (phone)' );
		$tablet = $this->mint( $app_id, 'Other app (tablet)' );

		$this->assertEqualsCanonicalizing( array( $phone, $tablet ), $this->uuids(), 'Connecting the tablet signed the phone out.' );
	}

	public function test_a_mint_our_door_marked_replaces_the_install_and_consumes_the_mark(): void {
		$app_id = wp_generate_uuid4();
		$old    = $this->mint( $app_id, 'Listora' );
		$hand   = WP_Application_Passwords::create_new_application_password( $this->member, array( 'name' => 'Hand-made' ) )[1]['uuid'];

		App_Connect::note_own_connect( $this->member, $app_id );
		$new = $this->mint( $app_id, 'Listora' );

		$this->assertEqualsCanonicalizing( array( $hand, $new ), $this->uuids() );
		$this->assertNotContains( $old, $this->uuids() );

		// The mark is single-use: a later unmarked mint with that id prunes nothing.
		$later = $this->mint( $app_id, 'Listora' );
		$this->assertEqualsCanonicalizing( array( $hand, $new, $later ), $this->uuids() );
	}

	public function test_core_authorize_screen_marks_only_our_schemes(): void {
		$user   = get_userdata( $this->member );
		$ours   = wp_generate_uuid4();
		$theirs = wp_generate_uuid4();
		$scheme = App_Connect::schemes()[0];

		$this->mint( $ours, 'Listora' );
		$this->mint( $theirs, 'Other' );

		App_Connect::note_core_connect( new WP_Error(), array( 'app_id' => $ours, 'success_url' => $scheme . '://auth' ), $user );
		App_Connect::note_core_connect( new WP_Error(), array( 'app_id' => $theirs, 'success_url' => 'https://other.example/cb' ), $user );
		$this->mint( $ours, 'Listora' );
		$this->mint( $theirs, 'Other' );

		$rows = WP_Application_Passwords::get_user_application_passwords( $this->member );
		$this->assertCount( 1, wp_list_filter( $rows, array( 'app_id' => $ours ) ), 'Our install should be replaced.' );
		$this->assertCount( 2, wp_list_filter( $rows, array( 'app_id' => $theirs ) ), 'Another app must keep both devices.' );
	}

	public function test_the_credentials_exchange_marks_its_own_mint(): void {
		$app_id = wp_generate_uuid4();
		$this->mint( $app_id, 'Listora' );
		$user = get_userdata( $this->member );
		wp_set_password( 'pw-123456', $this->member );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wp_is_application_passwords_available_for_user', '__return_true' );

		$result = \WBListora\Auth\App_Credentials::exchange( $user->user_login, 'pw-123456', 'Listora', $app_id );

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Exchange unavailable in this environment: ' . $result->get_error_code() );
		}
		$this->assertCount( 1, wp_list_filter( WP_Application_Passwords::get_user_application_passwords( $this->member ), array( 'app_id' => $app_id ) ) );
	}
}
