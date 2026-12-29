<?php
/**
 * Reporting a member (App Store Guideline 1.2): stored, refused for yourself, flagged in app-config.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Member_Reports;

/**
 * @group listora
 * @group report-member
 */
class ReportMemberTest extends WP_UnitTestCase {

	private int $reporter = 0;
	private int $target   = 0;

	public function set_up() {
		parent::set_up();
		$this->reporter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->target   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->reporter );
	}

	private function report( int $user_id, array $body = array( 'reason' => 'spam' ) ) {
		$request = new WP_REST_Request( 'POST', '/listora/v1/members/' . $user_id . '/report' );
		$request->set_body_params( $body );
		return rest_do_request( $request );
	}

	public function test_a_member_report_is_stored_on_the_member() {
		$res = $this->report( $this->target, array( 'reason' => 'harassment', 'details' => 'Keeps messaging me.' ) );
		$this->assertSame( 200, $res->get_status() );
		$stored = Member_Reports::get( $this->target );
		$this->assertCount( 1, $stored );
		$this->assertSame( $this->reporter, $stored[0]['user_id'] );
		$this->assertSame( 'harassment', $stored[0]['reason'] );
	}

	public function test_you_cannot_report_yourself_or_a_stranger_id() {
		$this->assertSame( 403, $this->report( $this->reporter )->get_status() );
		$this->assertSame( 404, $this->report( 999999 )->get_status() );
		$this->assertSame( 400, $this->report( $this->target, array( 'reason' => 'nonsense' ) )->get_status() );
		$this->assertSame( array(), Member_Reports::get( $this->reporter ) );
	}

	public function test_a_second_report_by_the_same_member_is_a_conflict() {
		$this->report( $this->target );
		$this->assertSame( 409, $this->report( $this->target )->get_status() );
	}

	public function test_a_signed_out_visitor_is_refused() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->report( $this->target )->get_status() );
	}

	public function test_staff_see_it_in_the_queue_and_members_do_not() {
		$this->report( $this->target );
		$get = new WP_REST_Request( 'GET', '/listora/v1/members/reports' );
		$this->assertSame( 403, rest_do_request( $get )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$res = rest_do_request( $get );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( $this->target, $res->get_data()[0]['user_id'] );
	}

	public function test_app_config_carries_the_flag_and_reasons() {
		$data = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/settings/app-config' ) )->get_data();
		$this->assertTrue( $data['features']['report_members'] );
		$this->assertContains( 'harassment', array_column( $data['report_reasons']['member'], 'value' ) );
	}

	/** Everything that could still name or point at the member after they are gone. */
	private function leftovers( int $gone ): array {
		global $wpdb;
		return array(
			'meta_about' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $gone, Member_Reports::meta_key() ) ),
			'meta_by'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value LIKE %s", Member_Reports::meta_key(), '%' . $wpdb->esc_like( '"user_id";i:' . $gone . ';' ) . '%' ) ),
			'by_helper'  => Member_Reports::has_any( $gone ),
		);
	}

	public function test_the_privacy_eraser_removes_reports_about_and_by_the_member() {
		$gone = self::factory()->user->create( array( 'user_email' => 'gone@example.test', 'display_name' => 'Gone Person' ) );
		$this->report( $this->target ); // Reporter -> target.
		Member_Reports::add( $this->target, $gone, 'spam', 'Gone Person was rude' ); // $gone filed one on target.
		Member_Reports::add( $gone, $this->reporter, 'spam', '' ); // Someone reported $gone.
		$this->assertTrue( \WBListora\Privacy\Privacy_Eraser::has_reports( $gone ) );

		\WBListora\Privacy\Privacy_Eraser::erase( 'gone@example.test' );

		$this->assertSame( array( 'meta_about' => 0, 'meta_by' => 0, 'by_helper' => false ), $this->leftovers( $gone ) );
		$this->assertFalse( \WBListora\Privacy\Privacy_Eraser::has_reports( $gone ) );
		$this->assertSame( array( $this->reporter ), array_column( Member_Reports::get( $this->target ), 'user_id' ), 'Other members\' reports stay.' );
	}

	public function test_deleting_the_account_removes_reports_about_and_by_the_member() {
		$gone = self::factory()->user->create();
		Member_Reports::add( $this->target, $gone, 'spam', 'Details' );
		Member_Reports::add( $gone, $this->reporter, 'spam', '' );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $gone );
		\WBListora\Privacy\Account_Deletion::run_erase_job( $gone, get_current_blog_id() );

		$this->assertSame( array( 'meta_about' => 0, 'meta_by' => 0, 'by_helper' => false ), $this->leftovers( $gone ) );
	}

	public function test_clearing_reports_needs_a_member_you_may_edit() {
		$mod   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Member_Reports::add( $mod, $this->reporter, 'spam', '' );
		Member_Reports::add( $this->target, $this->reporter, 'spam', '' );
		wp_set_current_user( $mod );
		$clear = static fn ( int $id ) => rest_do_request( new WP_REST_Request( 'DELETE', '/listora/v1/members/' . $id . '/reports' ) )->get_status();

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $outsider ) {
			wp_set_current_user( $outsider );
			$this->assertSame( $outsider ? 403 : 401, $clear( $this->target ), 'Only a moderator clears reports.' );
			$this->assertCount( 1, Member_Reports::get( $this->target ) );
		}
		wp_set_current_user( $mod );

		$this->assertSame( 404, $clear( 999999 ) );
		$this->assertSame( 403, $clear( $mod ), 'Not your own.' );
		Member_Reports::add( $other, $this->reporter, 'spam', '' );
		$staff = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$staff->add_cap( 'moderate_listora_reviews' );
		wp_set_current_user( $staff->ID );
		$this->assertSame( 403, $clear( $other ), 'A moderator cannot clear a fellow moderator.' );
		wp_set_current_user( $mod );
		$this->assertSame( 200, $clear( $other ), 'An administrator can.' );

		$suspend = new WP_REST_Request( 'POST', '/listora/v1/members/' . $staff->ID . '/suspension' );
		$this->assertSame( 403, rest_do_request( $suspend )->get_status(), 'Staff still cannot be suspended.' );
		$this->assertCount( 1, Member_Reports::get( $mod ) );
		$this->assertSame( 200, $clear( $this->target ) );
		$this->assertSame( array(), Member_Reports::get( $this->target ) );
	}

	public function test_report_details_are_capped_for_members_and_listings() {
		$this->assertSame( 400, $this->report( $this->target, array( 'reason' => 'spam', 'details' => str_repeat( 'a', 1001 ) ) )->get_status() );
		$this->assertSame( 200, $this->report( $this->target, array( 'reason' => 'spam', 'details' => str_repeat( 'a', 1000 ) ) )->get_status() );

		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $this->target ) );
		$request = new WP_REST_Request( 'POST', '/listora/v1/listings/' . $listing . '/report' );
		$request->set_body_params( array( 'reason' => 'spam', 'details' => str_repeat( 'a', 1001 ) ) );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	public function test_staff_are_emailed_without_the_members_name_and_can_filter_the_users_list() {
		$sent = array();
		add_filter(
			'pre_wp_mail',
			static function ( $null, $atts ) use ( &$sent ) {
				$sent[] = $atts;
				return true;
			},
			10,
			2
		);
		wp_update_user( array( 'ID' => $this->target, 'display_name' => 'Zebediah Quux' ) );
		$this->report( $this->target );

		$this->assertNotEmpty( $sent );
		foreach ( $sent as $mail ) {
			$this->assertStringNotContainsString( 'Zebediah', $mail['subject'] . $mail['message'] );
			$this->assertStringContainsString( 'user_id=' . $this->target, $mail['message'] );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$views = ( new \WBListora\Admin\User_Moderation() )->add_reported_view( array() );
		$this->assertStringContainsString( '(1)', $views['listora_reported'] );
	}

	public function test_a_moderator_does_not_see_who_reported_them() {
		$mod = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $mod )->add_cap( 'moderate_listora_reviews' );
		Member_Reports::add( $mod, $this->reporter, 'spam', 'About the moderator' );
		Member_Reports::add( $this->target, $this->reporter, 'spam', '' );
		$ids = static fn () => array_column( rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/members/reports' ) )->get_data(), 'user_id' );

		wp_set_current_user( $mod );
		$this->assertSame( array( $this->target ), $ids() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertContains( $mod, $ids() );
	}

	public function test_reports_are_kept_per_site() {
		Member_Reports::add( $this->target, $this->reporter, 'spam', '' );
		$this->assertSame( '', get_user_meta( $this->target, Member_Reports::META, true ), 'A network-wide key would show them on every site.' );
		$this->assertCount( 1, get_user_option( Member_Reports::META, $this->target ) );
	}

	public function test_the_report_email_goes_to_staff_who_can_open_the_member_and_never_to_the_member() {
		$to = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short, $atts ) use ( &$to ) {
				$to = array_merge( $to, (array) $atts['to'] );
				return true;
			},
			10,
			2
		);
		$mods = array();
		foreach ( array( 'reported-mod@example.test', 'other-mod@example.test' ) as $email ) {
			$mod = self::factory()->user->create_and_get( array( 'role' => 'subscriber', 'user_email' => $email ) );
			$mod->add_cap( 'edit_others_listora_listings' );
			$mods[] = $mod->ID;
		}
		self::factory()->user->create( array( 'role' => 'administrator', 'user_email' => 'boss@example.test' ) );

		$this->report( $mods[0] );

		$this->assertContains( 'boss@example.test', $to );
		$this->assertContains( get_option( 'admin_email' ), $to );
		$this->assertNotContains( 'reported-mod@example.test', $to, 'Not the reported person.' );
		$this->assertNotContains( 'other-mod@example.test', $to, 'Not someone the link refuses.' );
	}
}
