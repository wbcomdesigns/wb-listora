<?php
/**
 * A review says whether its author's account still exists, so an app offers Block only when it can work.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ReviewAuthorExistsTest extends WP_UnitTestCase {

	/** @var int */
	private $listing;

	public function set_up() {
		parent::set_up();
		do_action( 'rest_api_init' );
		$this->listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
	}

	private function add_review( int $author ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews', array( 'listing_id' => $this->listing, 'user_id' => $author, 'overall_rating' => 4, 'title' => 'Good', 'content' => 'Good place.', 'status' => 'approved', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private function reviews(): array {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/listora/v1/listings/' . $this->listing . '/reviews' ) );
		$this->assertSame( 200, $response->get_status() );
		return array_column( $response->get_data()['reviews'], null, 'user_id' );
	}

	public function test_it_agrees_with_the_block_rule_whatever_the_picture_is() {
		$member = self::factory()->user->create();
		$gone   = 999999321;
		array_map( array( $this, 'add_review' ), array( $member, $gone, 0 ) );
		// A site that shows no pictures: an empty one says nothing about the account.
		add_filter( 'get_avatar_url', '__return_empty_string' );
		wp_set_current_user( self::factory()->user->create() );

		$reviews = $this->reviews();
		$this->assertSame( '', $reviews[ $member ]['user_avatar'] );
		foreach ( array( $member => true, $gone => false, 0 => false ) as $author => $exists ) {
			$this->assertSame( $exists, $reviews[ $author ]['author_exists'], "Author $author" );
			$this->assertSame( $exists, true === \WBListora\Core\Member_Blocks::block( get_current_user_id(), $author ), "Block $author" );
		}
	}

	public function test_a_page_of_reviews_reads_its_authors_together() {
		global $wpdb;
		$authors = self::factory()->user->create_many( 6 );
		array_map( array( $this, 'add_review' ), $authors );
		clean_post_cache( $this->listing );
		array_map( 'clean_user_cache', $authors );

		$user_reads = 0;
		add_filter(
			'query',
			function ( $sql ) use ( $wpdb, &$user_reads ) {
				$user_reads += (int) ( false !== strpos( $sql, "FROM {$wpdb->users} WHERE" ) );
				return $sql;
			}
		);
		$this->assertCount( 6, $this->reviews() );
		$this->assertSame( 1, $user_reads );
	}
}
