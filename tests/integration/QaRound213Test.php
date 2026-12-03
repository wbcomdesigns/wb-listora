<?php
/**
 * Ratings hidden for types with reviews off, a limit on photo uploads, released helpers that a
 * site may already define, and theme excerpts that obey a plan's description length.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class QaRound213Test extends WP_UnitTestCase {

	public function test_a_rating_is_empty_when_reviews_are_off() {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		$this->assertSame( 4.5, wb_listora_public_rating( $id, 4.5, 2 )['average'] );

		add_filter( 'wb_listora_feature_reviews_enabled', '__return_false' );
		$this->assertSame(
			array(
				'average' => 0.0,
				'count'   => 0,
			),
			wb_listora_public_rating( $id, 4.5, 2 )
		);
		remove_filter( 'wb_listora_feature_reviews_enabled', '__return_false' );
	}

	public function test_photo_uploads_are_rate_limited() {
		$one = static function ( $config, $action ) {
			return 'media_upload' === $action ? array_merge( $config, array( 'user_max' => 1, 'ip_max' => 0 ) ) : $config;
		};
		add_filter( 'wb_listora_rate_limit_config', $one, 10, 2 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$request = new WP_REST_Request( 'POST', '/listora/v1/media' );
		$this->assertSame( 400, rest_do_request( $request )->get_status(), 'The first call reaches the file check.' );
		$this->assertSame( 429, rest_do_request( $request )->get_status() );
		remove_filter( 'wb_listora_rate_limit_config', $one, 10 );
	}

	public function test_released_helpers_stay_overridable() {
		$source = file_get_contents( WB_LISTORA_PLUGIN_DIR . 'includes/helpers.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local source file.
		foreach ( array( 'wb_listora_most_favorited', 'wb_listora_submit_contact_message', 'wb_listora_expiration_enabled' ) as $name ) {
			$this->assertStringContainsString( "if ( ! function_exists( '{$name}' ) ) {", $source );
		}
	}

	public function test_a_theme_excerpt_obeys_the_plan_description_length() {
		$limit = static function ( $e ) {
			$e['max_description'] = 20;
			return $e;
		};
		add_filter( 'wb_listora_plan_entitlements', $limit );
		$id = self::factory()->post->create(
			array(
				'post_type'    => 'listora_listing',
				'post_excerpt' => str_repeat( 'word ', 30 ),
			)
		);
		update_post_meta( $id, '_listora_plan_id', 987 );

		$this->assertLessThanOrEqual( 21, mb_strlen( get_the_excerpt( $id ) ) );
		remove_filter( 'wb_listora_plan_entitlements', $limit );
	}

	public function test_a_card_without_a_photo_wears_its_type() {
		$id    = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		$types = \WBListora\Core\Listing_Type_Registry::instance()->get_all();
		wp_set_object_terms( $id, reset( $types )->get_slug(), 'listora_listing_type' );
		$data = wb_listora_prepare_card_data( $id );
		$this->assertNotEmpty( $data['type']['icon'] );

		$html = do_blocks( '<!-- wp:listora/listing-card {"listingId":' . $id . '} /-->' );
		$this->assertStringContainsString( 'listora-card__media--blank', $html );
		$this->assertStringNotContainsString( 'itemprop="image"', $html );

		$own = static function () {
			return 'http://example.org/own-placeholder.png';
		};
		add_filter( 'wb_listora_placeholder_url', $own );
		$this->assertStringNotContainsString( 'listora-card__media--blank', do_blocks( '<!-- wp:listora/listing-card {"listingId":' . $id . '} /-->' ), 'A site\'s own placeholder is kept.' );
		remove_filter( 'wb_listora_placeholder_url', $own );
	}

	public function test_email_preference_links_open_email_notifications() {
		$url = wb_listora_email_preferences_url();
		$this->assertStringContainsString( 'tab=profile', $url );
		$this->assertStringContainsString( 'section=notifications', $url );

		wp_set_current_user( 0 );
		$_GET = array(
			'tab'     => 'profile',
			'section' => 'notifications',
		);
		$out  = do_blocks( '<!-- wp:listora/user-dashboard /-->' );
		$_GET = array();
		$this->assertStringContainsString( rawurlencode( 'tab=profile&section=notifications' ), $out, 'Signing in returns to the linked tab.' );
		$this->assertStringEndsWith( '#listora-notifications', $url );

		$footer = wb_listora_get_template_html(
			'emails/parts/footer.php',
			array(
				'is_marketing'    => true,
				'unsubscribe_url' => $url,
				'site_url'        => home_url( '/' ),
				'site_name'       => 'Site',
				'footer_text'     => '',
				'colors'          => \WBListora\Workflow\Notifications::get_palette(),
			)
		);
		$this->assertStringContainsString( '#listora-notifications', $footer );
		$this->assertStringNotContainsString( 'Unsubscribe', $footer, 'No Unsubscribe link that only opens preferences.' );
	}
}
