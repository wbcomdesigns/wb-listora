<?php
/**
 * What a member types is either saved or refused with the reason, never dropped.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WBListora\Contact_Form;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Found in the app test of 2.3.1.
 *
 * @group listora
 * @group rest-api
 */
class MemberInputLimitsTest extends WP_UnitTestCase {

	private int $owner;
	private int $member;
	private int $listing;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'wb_listora_rate_limit_bypass', '__return_true' );
		do_action( 'rest_api_init' );
		$this->owner   = self::factory()->user->create();
		$this->member  = self::factory()->user->create( array( 'display_name' => 'Asha Rao' ) );
		$this->listing = $this->listing( $this->owner );
		wp_set_current_user( $this->member );
	}

	private function listing( int $author ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => $author,
			)
		);
	}

	private function call( string $method, string $path, array $params = array() ): array {
		$request = new WP_REST_Request( $method, '/listora/v1' . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_do_request( $request );
		return array( $response->get_status(), $response->get_data() );
	}

	private function review( string $title = 'Good food' ): array {
		return $this->call(
			'POST',
			"/listings/{$this->listing}/reviews",
			array(
				'overall_rating' => 4,
				'title'          => $title,
				'content'        => 'A long enough review text here.',
			)
		);
	}

	public function test_review_title_is_required_and_limited() {
		$this->assertSame( array( 400, 'listora_review_title_required' ), array( ( $r = $this->review( '   ' ) )[0], $r[1]['code'] ) );
		$this->assertSame( array( 400, 'listora_review_title_too_long' ), array( ( $r = $this->review( str_repeat( 'é', 501 ) ) )[0], $r[1]['code'] ) );
		list( $status, $made ) = $this->review( str_repeat( 'é', 500 ) );
		$this->assertSame( 201, $status );

		$this->assertSame( 400, $this->call( 'PUT', "/reviews/{$made['id']}", array( 'title' => str_repeat( 'a', 501 ) ) )[0] );
		$this->assertSame( 400, $this->call( 'PUT', "/reviews/{$made['id']}", array( 'title' => ' ' ) )[0] );
		$this->assertSame( 400, $this->call( 'PUT', "/reviews/{$made['id']}", array( 'content' => str_repeat( 'a', 65536 ) ) )[0] );
		$this->assertSame( 200, $this->call( 'PUT', "/reviews/{$made['id']}", array( 'title' => 'Better' ) )[0] );
	}

	public function test_display_name_is_limited() {
		$this->assertSame( 400, $this->call( 'POST', '/dashboard/profile', array( 'display_name' => str_repeat( 'a', 251 ) ) )[0] );
		$this->assertSame( 200, $this->call( 'POST', '/dashboard/profile', array( 'display_name' => str_repeat( 'a', 250 ) ) )[0] );
		clean_user_cache( $this->member );
		$this->assertSame( 250, strlen( get_userdata( $this->member )->display_name ) );
	}

	public function test_own_review_cannot_be_reported_and_a_block_is_counted() {
		global $wpdb;
		$id = $this->review()[1]['id'];
		$wpdb->update( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', array( 'status' => 'approved' ), array( 'id' => $id ) );
		\WBListora\Core\Listing_Data::recompute_rating_aggregate( $this->listing );

		$own = $this->call( 'POST', "/reviews/{$id}/report", array( 'reason' => 'spam' ) );
		$this->assertSame( array( 403, 'listora_own_review' ), array( $own[0], $own[1]['code'] ) );
		$this->assertSame( 0, $this->call( 'GET', "/listings/{$this->listing}/reviews" )[1]['hidden_total'] );

		$reader = self::factory()->user->create();
		wp_set_current_user( $reader );
		$this->assertSame( 200, $this->call( 'POST', "/reviews/{$id}/report", array( 'reason' => 'spam' ) )[0], 'Another member still can.' );
		$this->call( 'POST', '/me/blocks', array( 'user_id' => $this->member ) );
		$data = $this->call( 'GET', "/listings/{$this->listing}/reviews" )[1];
		$this->assertSame( array( 0, 1, 1 ), array( $data['total'], $data['summary']['total'], $data['hidden_total'] ) );
	}

	public function test_detail_says_whether_the_listing_can_be_messaged() {
		$ownerless = $this->listing( 0 );
		$this->assertTrue( $this->call( 'GET', "/listings/{$this->listing}/detail" )[1]['can_contact'] );
		$this->assertFalse( $this->call( 'GET', "/listings/{$ownerless}/detail" )[1]['can_contact'] );

		ob_start();
		Contact_Form::render_form( $ownerless, '' );
		$this->assertSame( '', ob_get_clean(), 'The page offers no form either.' );

		wp_set_current_user( $this->owner );
		$this->assertFalse( Contact_Form::can_receive( $this->listing ), 'Not your own listing.' );
		wp_set_current_user( 0 );
		$this->assertTrue( Contact_Form::can_receive( $this->listing ), 'A guest can write.' );
	}
}
