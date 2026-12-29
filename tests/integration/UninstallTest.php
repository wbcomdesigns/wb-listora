<?php
/**
 * uninstall.php removes what the plugin wrote, and nothing when not opted in.
 *
 * Table drops are not asserted: the WP test suite rewrites DROP TABLE to
 * DROP TEMPORARY TABLE, so real tables survive by design. Rows are asserted.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 * @group uninstall
 */
class UninstallTest extends WP_UnitTestCase {

	/**
	 * Seed one of each thing uninstall must remove; return the upload file path.
	 */
	private function seed(): string {
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		update_post_meta( $listing, '_listora_phone', '555' );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $page, '_wb_listora_page_key', 'dashboard' );
		update_option( 'wb_listora_bg_import_abc', array( 'rows' => 1 ), false );
		update_option( 'wb-listora_license_key', 'KEY123' );
		update_option( 'edd_sl_' . md5( (string) wp_json_encode( array( 'wb-listora', 'KEY123', 0 ) ) ), array( 'cached' ) );
		update_option( 'edd_sl_' . md5( 'another-plugin' ), array( 'theirs' ) );
		wp_schedule_event( time() + 60, 'weekly', 'edd_sl_sdk_weekly_license_check_wb-listora' );
		wp_schedule_event( time() + 60, 'weekly', 'edd_sl_sdk_weekly_license_check_other' );

		$dir = wp_upload_dir()['basedir'] . '/wb-listora-import';
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/customers.csv', "name\nAda\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		return $dir . '/customers.csv';
	}

	public function tear_down() {
		// remove_caps() edits the role objects in memory; the DB side rolls back.
		( new \WBListora\Core\Capabilities() )->add_caps();
		parent::tear_down();
	}

	private function run_uninstall(): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'wb-listora/wb-listora.php' );
		include dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	public function test_opted_in_uninstall_removes_plugin_data_only() {
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$file = $this->seed();

		$this->run_uninstall();

		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'listora_listing'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_listora\\_%' OR meta_key = '_wb_listora_page_key'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'wb\\_listora\\_%' OR option_name LIKE 'wb-listora\\_%'" ) );
		$this->assertFalse( get_option( 'edd_sl_' . md5( (string) wp_json_encode( array( 'wb-listora', 'KEY123', 0 ) ) ) ) );
		$this->assertFalse( wp_next_scheduled( 'edd_sl_sdk_weekly_license_check_wb-listora' ) );
		$this->assertFileDoesNotExist( $file );

		// Rows of other plugins that share the licensing SDK stay.
		$this->assertSame( array( 'theirs' ), get_option( 'edd_sl_' . md5( 'another-plugin' ) ) );
		$this->assertNotFalse( wp_next_scheduled( 'edd_sl_sdk_weekly_license_check_other' ) );
	}

	public function test_opted_in_uninstall_removes_claim_proof_files() {
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$proof = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf', 'file' => 'proof-x.pdf' ) );
		update_post_meta( $proof, \WBListora\Core\Claim_Proofs::META_IS_PROOF, 1 );
		$photo = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg', 'file' => 'site-photo.jpg' ) );

		$this->run_uninstall();

		$this->assertNull( get_post( $proof ) );
		$this->assertNotNull( get_post( $photo ), 'The site\'s own media stays.' );
	}

	public function test_opted_in_uninstall_removes_what_members_keep_per_site() {
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$member = self::factory()->user->create();
		\WBListora\Core\Member_Reports::add( $member, self::factory()->user->create(), 'spam', 'Free text' );
		update_user_option( $member, \WBListora\Privacy\Account_Deletion::PAUSE_OPTION, time() );
		update_user_option( $member, 'someone_elses', 'kept' );

		$this->run_uninstall();

		wp_cache_flush();
		$this->assertFalse( get_user_option( \WBListora\Core\Member_Reports::META, $member ) );
		$this->assertFalse( get_user_option( \WBListora\Privacy\Account_Deletion::PAUSE_OPTION, $member ) );
		$this->assertSame( 'kept', get_user_option( 'someone_elses', $member ) );
	}

	public function test_without_opt_in_nothing_is_removed() {
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => false ) );
		$file = $this->seed();

		$this->run_uninstall();

		$this->assertSame( 'KEY123', get_option( 'wb-listora_license_key' ) );
		$this->assertNotFalse( get_option( 'wb_listora_bg_import_abc' ) );
		$this->assertNotFalse( wp_next_scheduled( 'edd_sl_sdk_weekly_license_check_wb-listora' ) );
		$this->assertFileExists( $file );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
	}

	public function test_multisite_uninstall_runs_on_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Run with WP_MULTISITE=1.' );
		}
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		restore_current_blog();

		$this->run_uninstall();

		switch_to_blog( $site );
		$this->assertNull( get_post( $listing ) );
		$this->assertFalse( get_option( 'wb_listora_settings' ) );
		restore_current_blog();
	}

	public function test_multisite_uninstall_reads_each_sites_own_listing_types() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Run with WP_MULTISITE=1.' );
		}
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		\WBListora\Core\Listing_Type_Registry::instance()->init(); // Site 1's types are loaded first, as on a real network.

		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$type = wp_insert_term( 'Boat', 'listora_listing_type', array( 'slug' => 'qa-boat' ) );
		update_term_meta(
			$type['term_id'],
			'_listora_field_groups',
			array(
				array(
					'key'    => 'media',
					'label'  => 'Media',
					'fields' => array(
						array(
							'key'   => 'brochure',
							'label' => 'Brochure',
							'type'  => 'file',
						),
					),
				),
			)
		);
		// Only a file the owner uploaded for the listing goes with it.
		$owner   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $owner ) );
		wp_set_object_terms( $listing, 'qa-boat', 'listora_listing_type' );
		$file = self::factory()->attachment->create( array( 'post_mime_type' => 'application/pdf', 'file' => 'brochure.pdf', 'post_author' => $owner ) );
		update_post_meta( $file, \WBListora\Plugin::MEMBER_MEDIA_META, 1 );
		update_post_meta( $listing, '_listora_brochure', $file );
		restore_current_blog();

		$this->run_uninstall();

		switch_to_blog( $site );
		$this->assertNull( get_post( $file ), 'The subsite type\'s file field is found, so its attachment goes.' );
		restore_current_blog();
	}

	public function test_multisite_user_meta_kept_while_any_site_keeps_data() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Run with WP_MULTISITE=1.' );
		}
		$user = self::factory()->user->create();
		update_user_meta( $user, '_listora_saved', 'yes' );
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => false ) );
		restore_current_blog();

		$this->run_uninstall();
		wp_cache_flush();
		$this->assertSame( 'yes', get_user_meta( $user, '_listora_saved', true ), 'One site keeps its data, so shared user meta stays.' );

		switch_to_blog( $site );
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		restore_current_blog();
		update_option( 'wb_listora_settings', array( 'delete_on_uninstall' => true ) );
		$this->run_uninstall();
		wp_cache_flush();
		$this->assertSame( '', get_user_meta( $user, '_listora_saved', true ), 'Every site opted in, so user meta goes.' );
	}
}

