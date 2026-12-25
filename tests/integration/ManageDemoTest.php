<?php
/**
 * Demo content in steps, and the plugin's description of itself.
 *
 * @package WBListora
 */

use WBListora\Core\Demo_Content;

/**
 * @group listora
 */
class ManageDemoTest extends WP_UnitTestCase {

	/** @var int Requests to other sites, and mails that left. */
	private int $out = 0;

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		global $wpdb;
		foreach ( array( 'reviews', 'claims', 'favorites', 'services', 'analytics', 'search_index' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $table ) ); // Rows of older runs, whose listings are gone.
		}
		add_filter( 'pre_http_request', function () {
			++$this->out;
			return new WP_Error( 'offline', 'offline' );
		} );
		add_action( 'phpmailer_init', function () {
			++$this->out;
		} );
	}

	private function demo( string $method, array $params = array(), int $status = 200 ): array {
		$request = new WP_REST_Request( $method, '/listora/v1/manage/demo' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$answer = rest_do_request( $request );
		$this->assertSame( $status, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		return (array) json_decode( (string) wp_json_encode( $answer->get_data() ), true );
	}

	/** Rows in everything the demo writes to. */
	private function rows(): array {
		global $wpdb;
		$rows = array( 'users' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) );
		foreach ( array( 'listora_listing', 'attachment' ) as $type ) {
			$rows[ $type ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $type ) );
		}
		foreach ( array( 'reviews', 'claims', 'favorites', 'services', 'analytics', 'search_index' ) as $table ) {
			$rows[ $table ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $table ) );
		}
		$rows['terms'] = (int) wp_count_terms( array( 'taxonomy' => array( 'listora_listing_cat', 'listora_listing_feature', 'listora_listing_location', 'listora_listing_tag' ), 'hide_empty' => false ) );
		return $rows;
	}

	public function test_seed_in_steps_then_remove() {
		$own    = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_title' => 'My own cafe' ) );
		$before = $this->rows();

		$dry = $this->demo( 'POST', array( 'kinds' => array( 'restaurant' => 6, 'event' => 2 ), 'dry_run' => true ) );
		$this->assertSame( array( 'restaurant' => 6, 'event' => 2 ), $dry['counts'] );
		$this->assertSame( $before, $this->rows(), 'A dry run writes nothing.' );

		$ids  = array();
		$args = array( 'kinds' => array( 'restaurant' => 6, 'event' => 2 ) );
		for ( $i = 0; $i < 5; $i++ ) {
			$answer = $this->demo( 'POST', $args );
			foreach ( $answer['created'] as $kind => $new ) {
				$ids[ $kind ] = array_merge( $ids[ $kind ] ?? array(), $new );
			}
			if ( ! $answer['next_step'] ) {
				break;
			}
			$args = array( 'step' => $answer['next_step'] );
		}
		$this->assertSame( array( 6, 2 ), array( count( $ids['restaurant'] ), count( $ids['event'] ) ) );
		foreach ( $ids['restaurant'] as $id ) {
			$this->assertSame( 'publish', get_post_status( $id ) );
			$this->assertNotEmpty( get_post_thumbnail_id( $id ), get_the_title( $id ) );
		}
		$this->assertSame( 0, $this->out, 'Nothing is downloaded or mailed.' );
		$state = $this->demo( 'GET' );
		$this->assertSame( array( true, 8 ), array( $state['present'], $state['counts']['listings'] ) );
		$this->assertGreaterThan( $before['reviews'], $this->rows()['reviews'] );

		$full = $this->rows();
		$this->assertSame( array(), $this->demo( 'POST' )['created'], 'A second run adds nothing.' );
		$this->assertSame( $full, $this->rows() );

		$this->demo( 'DELETE', array(), 400 );
		$this->assertSame( $full, $this->rows(), 'Nothing goes without confirm.' );
		$this->assertFalse( $this->demo( 'DELETE', array( 'confirm' => true ) )['present'] );
		$this->assertSame( $before, $this->rows() );
		$this->assertSame( 'My own cafe', get_the_title( $own ) );
	}

	public function test_the_given_people_are_used_and_stay() {
		$people = self::factory()->user->create_many( 4 );
		$answer = $this->demo( 'POST', array( 'kinds' => array( 'hotel' => 5 ), 'people' => $people, 'start_date' => gmdate( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ) ) );
		global $wpdb;
		foreach ( $answer['created']['hotel'] as $id ) {
			$this->assertContains( (int) get_post_field( 'post_author', $id ), $people );
			$this->assertGreaterThan( time() - 12 * DAY_IN_SECONDS, get_post_time( 'U', true, $id ) );
			$writers = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM %i WHERE listing_id = %d', $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', $id ) ) );
			$this->assertNotEmpty( $writers );
			$this->assertSame( array(), array_diff( $writers, $people ) );
			$this->assertNotContains( (int) get_post_field( 'post_author', $id ), $writers, 'No owner reviews their own listing.' );
			$owner = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM %i WHERE listing_id = %d AND status = 'approved'", $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'claims', $id ) );
			if ( $owner ) {
				$this->assertSame( (int) $owner, (int) get_post_field( 'post_author', $id ), 'An approved claim owns the listing.' );
			}
		}
		$this->assertFalse( get_user_by( 'login', 'contributor1' ), 'No sample accounts.' );
		$this->demo( 'DELETE', array( 'confirm' => true ) );
		foreach ( $people as $id ) {
			$this->assertNotFalse( get_userdata( $id ) );
		}
	}

	public function test_the_types_offer_what_they_did_before() {
		wp_insert_term( 'Generic feature', 'listora_listing_feature' );
		$hotel = \WBListora\Core\Listing_Type_Registry::instance()->install_default( 'hotel' );
		$event = \WBListora\Core\Listing_Type_Registry::instance()->install_default( 'event' );
		$own   = wp_insert_term( 'Only for events', 'listora_listing_feature' )['term_id'];
		update_term_meta( $hotel, '_listora_allowed_features', array() );
		update_term_meta( $event, '_listora_allowed_features', array( $own ) );
		$lists = static fn() => array( get_term_meta( $hotel, '_listora_allowed_features', true ), get_term_meta( $hotel, '_listora_allowed_categories', true ), get_term_meta( $event, '_listora_allowed_features', true ) );
		$then  = $lists();
		$this->demo( 'POST', array( 'kinds' => array( 'hotel' => 3 ) ) );
		$this->demo( 'POST', array( 'step' => 'hotel:3,event:2@3' ) );
		$this->assertNotSame( $then, $lists() );
		$this->demo( 'DELETE', array( 'confirm' => true ) );
		$this->assertEquals( $then, $lists() );
	}

	public function test_a_member_with_a_demo_login_gets_no_demo_reviews() {
		$real = self::factory()->user->create( array( 'user_login' => 'author1', 'user_email' => 'real@example.org' ) );
		$this->assertNotContains( $real, \WBListora\Demo\Demo_Seeder::ensure_test_users() );
	}

	public function test_content_can_be_reworded_and_keeps_its_photo() {
		$word = static function ( $content, $plugin, $profile ) {
			$content['listings'][0]['title'] = $profile['business'] . ' ' . $content['listings'][0]['title'];
			return $content;
		};
		add_filter( 'wbcom_demo_content', $word, 10, 3 );
		$answer = $this->demo( 'POST', array( 'profile' => array( 'business' => 'Hostel guide' ) ) );
		remove_filter( 'wbcom_demo_content', $word );
		$this->assertSame( array( 'hotel' ), array_keys( $answer['created'] ), 'The business picks the kind.' );
		$this->assertStringStartsWith( 'Hostel guide ', get_the_title( $answer['created']['hotel'][0] ) );
		$this->assertNotEmpty( get_post_thumbnail_id( $answer['created']['hotel'][0] ) );
	}

	public function test_wrong_input_is_refused() {
		$before = $this->rows();
		foreach ( array(
			array( 'kinds' => array( 'spaceship' => 3 ) ),
			array( 'kinds' => array( 'hotel' => -1 ) ),
			array( 'people' => array( 99999999 ) ),
			array( 'start_date' => '2999-01-01' ),
			array( 'step' => '../../x@1' ),
			array( 'step' => 'spaceship:3@0' ),
		) as $args ) {
			$this->demo( 'POST', $args, 400 );
		}
		$this->assertSame( $before, $this->rows() );
	}

	public function test_only_an_administrator() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->demo( 'GET', array(), 403 );
		$this->demo( 'POST', array(), 403 );
		$this->demo( 'DELETE', array( 'confirm' => true ), 403 );
	}

	public function test_describe_matches_the_packs() {
		$about = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/manage/describe' ) )->get_data();
		$this->assertSame( WB_LISTORA_VERSION, $about['version'] );
		$this->assertNotEmpty( $about['settings_sections'] );
		$this->assertSame( array(), array_diff( $about['does'], array( 'learn', 'meet', 'hire', 'buy', 'sell', 'list', 'discuss', 'share', 'give-feedback', 'get-support', 'plan-work', 'advertise' ) ) );
		$this->assertEqualsCanonicalizing( wb_listora_get_demo_packs(), array_column( $about['demo_kinds'], 'id' ) );
		foreach ( Demo_Content::kinds() as $kind => $row ) {
			$this->assertSame( $row['count'], preg_match_all( "/^\t\t'title' +=>/m", (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . "demo/$kind-pack.php" ) ), $kind );
		}
	}

	public function test_a_pack_that_fails_says_so() {
		$break = static function () {
			throw new RuntimeException( 'broken pack' );
		};
		add_action( 'save_post_listora_listing', $break );
		$answer = $this->demo( 'POST', array( 'kinds' => array( 'hotel' => 3 ) ) );
		remove_action( 'save_post_listora_listing', $break );
		$this->assertStringContainsString( 'stopped with an error', implode( ' ', $answer['notes'] ) );
		$this->assertStringNotContainsString( 'already has', implode( ' ', $answer['notes'] ) );
	}

	public function test_demo_members_have_a_picture_and_real_members_keep_theirs(): void {
		$demo = self::factory()->user->create( array( 'user_email' => 'priya.raman@listora.test' ) );
		$real = self::factory()->user->create( array( 'user_email' => 'priya.raman@example.org' ) );
		$this->assertStringContainsString( 'demo-people/priya.raman.webp', get_avatar_url( $demo ) );
		$this->assertStringNotContainsString( 'demo-people', get_avatar_url( $real ) );
		$own = static fn( $args ) => array( 'url' => 'https://example.org/own.jpg' ) + $args;
		add_filter( 'pre_get_avatar_data', $own, 5 );
		$this->assertStringContainsString( 'own.jpg', get_avatar_url( $demo ) );
		remove_filter( 'pre_get_avatar_data', $own, 5 );
	}
}
