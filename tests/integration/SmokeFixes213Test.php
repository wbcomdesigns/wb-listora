<?php
/**
 * Regressions found by the 2.1.3 release walk.
 *
 * @package WBListora\Tests
 * @group listora
 */

class SmokeFixes213Test extends WP_UnitTestCase {

	public function tear_down() {
		$_POST = array();
		parent::tear_down();
		// The rollback removed any type installed here; the registry still holds it.
		\WBListora\Core\Listing_Type_Registry::instance()->flush();
	}

	public function test_saving_one_tab_leaves_other_tabs_options_alone() {
		$group   = 'wb_listora_settings_group';
		$allowed = array( $group => array( 'wb_listora_settings', 'wb_listora_app_password_login', 'wb_listora_low_credit_threshold' ) );

		$_POST = array(
			'option_page'                     => $group,
			'wb_listora_low_credit_threshold' => '3',
		);
		$saved = \WBListora\Admin\Settings_Page::save_posted_options_only( $allowed );

		$this->assertSame( array( 'wb_listora_settings', 'wb_listora_low_credit_threshold' ), $saved[ $group ] );
	}

	public function test_demo_listings_do_not_trigger_review_reminders() {
		global $wpdb;
		$demo = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		$real = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		update_post_meta( $demo, '_listora_demo_content', 1 );
		foreach ( array( $demo, $real ) as $id ) {
			$wpdb->insert(
				$wpdb->prefix . 'listora_reviews',
				array(
					'listing_id'     => $id,
					'user_id'        => self::factory()->user->create(),
					'overall_rating' => 5,
					'title'          => 'Great',
					'content'        => 'Great place',
					'status'         => 'approved',
					'created_at'     => '2020-01-01 00:00:00',
				)
			);
		}
		$reminded = array();
		add_action(
			'wb_listora_review_reminder',
			static function ( $id ) use ( &$reminded ) {
				$reminded[] = $id;
			}
		);

		( new \WBListora\Workflow\Expiration_Cron() )->send_review_reminders();

		$this->assertContains( $real, $reminded );
		$this->assertNotContains( $demo, $reminded );
	}

	public function test_a_demo_pack_activates_a_draft_type() {
		\WBListora\Core\Listing_Type_Registry::instance()->install_default( 'education' );
		$term = get_term_by( 'slug', 'education', 'listora_listing_type' );
		update_term_meta( $term->term_id, '_listora_status', 'draft' );
		require_once WB_LISTORA_PLUGIN_DIR . 'demo/class-demo-seeder.php';
		$ready = new ReflectionProperty( \WBListora\Demo\Demo_Seeder::class, 'types_ready' );
		$ready->setAccessible( true );
		$ready->setValue( null, array() );
		$method = new ReflectionMethod( \WBListora\Demo\Demo_Seeder::class, 'activate_type' );
		$method->setAccessible( true );

		$method->invoke( null, 'education' );

		$this->assertSame( 'active', get_term_meta( $term->term_id, '_listora_status', true ) );
	}
}
