<?php
/**
 * A longer list of reviews on the website does not cost more queries.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ReviewListQueriesTest extends WP_UnitTestCase {

	/** A listing with reviews, each by its own author and with its own photo. */
	private function listing( int $reviews ): int {
		global $wpdb;
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		for ( $i = 0; $i < $reviews; $i++ ) {
			$photo = self::factory()->attachment->create_object( "r$listing-$i.jpg", $listing, array( 'post_mime_type' => 'image/jpeg' ) );
			$wpdb->insert(
				$wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews',
				array(
					'listing_id'     => $listing,
					'user_id'        => self::factory()->user->create( array( 'display_name' => "Author $listing-$i" ) ),
					'overall_rating' => 4,
					'title'          => 'Good',
					'content'        => 'Good place.',
					'status'         => 'approved',
					'photos'         => wp_json_encode( array( $photo ) ),
				)
			);
		}
		return $listing;
	}

	/** The block's HTML and what it cost with nothing in the cache. */
	private function draw( int $listing ): array {
		global $wpdb;
		wp_cache_flush();
		$GLOBALS['post'] = get_post( $listing ); // The block shows the reviews of the current page.
		setup_postdata( $GLOBALS['post'] );
		$before = $wpdb->num_queries;
		$html   = do_blocks( '<!-- wp:listora/listing-reviews {"perPage":20} /-->' );
		return array( $html, $wpdb->num_queries - $before );
	}

	public function test_a_longer_list_costs_the_same() {
		// Pro draws the photos here, one review at a time.
		add_action(
			'wb_listora_review_after_content',
			static function ( $review ) {
				foreach ( json_decode( $review['photos'], true ) as $id ) {
					echo esc_url( wp_get_attachment_image_url( $id, 'thumbnail' ) );
				}
			}
		);
		$short = $this->listing( 5 );
		$long  = $this->listing( 20 );
		$this->draw( $short ); // What the first draw sets up once is not part of the count.

		list( , $few )       = $this->draw( $short );
		list( $html, $many ) = $this->draw( $long );

		$this->assertStringContainsString( "Author $long-0", $html );
		$this->assertStringContainsString( "Author $long-19", $html );
		$this->assertStringContainsString( "r$long-19.jpg", $html );
		$this->assertSame( $few, $many );
	}

	public function test_reviews_without_photos_or_author_are_fine() {
		global $wpdb;
		$listing = $this->listing( 3 );
		$table   = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews';
		$this->assertSame( 3, $wpdb->update( $table, array( 'photos' => null ), array( 'listing_id' => $listing ) ) );
		$this->assertSame( 1, $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET user_id = 0 WHERE listing_id = %d LIMIT 1", $listing ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertCount( 3, \WBListora\Core\Listing_Data::get_reviews( $listing ) );
	}
}
