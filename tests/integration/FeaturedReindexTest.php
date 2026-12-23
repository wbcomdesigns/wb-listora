<?php
/**
 * Featuring and its expiry update the search index straight away.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Featured;

/**
 * @group listora
 */
class FeaturedReindexTest extends WP_UnitTestCase {

	private function indexed_featured( int $id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT is_featured FROM {$wpdb->prefix}listora_search_index WHERE listing_id = %d", $id ) );
	}

	public function test_feature_unfeature_and_expiry_reach_the_index() {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		$this->assertSame( '0', $this->indexed_featured( $id ) );

		Featured::feature_listing( $id, 30 );
		$this->assertSame( '1', $this->indexed_featured( $id ), 'Featured at once, not at the next edit.' );

		Featured::unfeature_listing( $id );
		$this->assertSame( '0', $this->indexed_featured( $id ) );

		Featured::feature_listing( $id, 30 );
		update_post_meta( $id, Featured::META_FEATURED_UNTIL, time() - HOUR_IN_SECONDS );
		Featured::expire_featured_listings();
		$this->assertSame( '0', $this->indexed_featured( $id ), 'The sweep clears the index too.' );
	}

	public function test_hard_deleting_a_featured_listing_leaves_no_index_row() {
		global $wpdb;
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		Featured::feature_listing( $id, 30 );

		wp_delete_post( $id, true );

		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}listora_search_index WHERE listing_id = %d", $id ) ), 'Deleting the featured meta must not re-index the deleted listing.' );
	}

	public function test_trashed_featured_listing_is_not_reindexed() {
		global $wpdb;
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		wp_trash_post( $id );

		Featured::feature_listing( $id, 30 );

		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}listora_search_index WHERE listing_id = %d", $id ) ) );
	}

	private function in_category( string $slug ): array {
		return ( new \WBListora\Search\Search_Engine() )->search( array( 'category' => $slug ) )['listing_ids'];
	}

	public function test_a_removed_or_deleted_category_leaves_stored_search_results() {
		global $wpdb;
		$cat = self::factory()->term->create_and_get( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Zebrahouse' ) );
		$ids = self::factory()->post->create_many( 2, array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, $cat->term_id, 'listora_listing_cat' );
		}
		$text = static fn( $id ) => (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_text FROM {$wpdb->prefix}listora_search_index WHERE listing_id = %d", $id ) );
		$this->assertEqualSets( $ids, $this->in_category( $cat->slug ) );

		wp_remove_object_terms( $ids[0], $cat->term_id, 'listora_listing_cat' );
		$this->assertSame( array( $ids[1] ), array_map( 'intval', $this->in_category( $cat->slug ) ) );
		$this->assertStringNotContainsString( 'Zebrahouse', $text( $ids[0] ) );

		wp_delete_term( $cat->term_id, 'listora_listing_cat' );
		$this->assertSame( array(), $this->in_category( $cat->slug ) );
		$this->assertNotFalse( get_option( 'wb_listora_reindex_offset' ), 'The rows are rebuilt in the background.' );
	}

	public function test_hard_deleting_a_listing_with_a_category_leaves_no_index_row() {
		global $wpdb;
		$cat = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat' ) );
		$id  = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		wp_set_object_terms( $id, $cat, 'listora_listing_cat' );

		wp_delete_post( $id, true );

		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}listora_search_index WHERE listing_id = %d", $id ) ) );
	}
}
