<?php
/**
 * A feature or a field the owner removed leaves no control behind on the site.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Listing_Type_Registry;

/**
 * @group listora
 */
class SwitchedOffPartsTest extends WP_UnitTestCase {

	public function tear_down() {
		unset( $_GET['listora_sort'], $_GET['listora_min_rating'] );
		parent::tear_down();
	}

	public function test_ratings_leave_the_filters_and_the_sort_list() {
		Listing_Type_Registry::instance()->install_default( 'restaurant' );
		self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		$_GET['listora_sort']       = 'rating';
		$_GET['listora_min_rating'] = '4';
		foreach ( array( true, false ) as $on ) {
			add_filter( 'wb_listora_feature_reviews_enabled', $on ? '__return_true' : '__return_false', 20 + (int) ! $on );
			$html = do_blocks( '<!-- wp:listora/listing-search /--><!-- wp:listora/listing-grid /-->' );
			foreach ( array( 'Minimum Rating', 'Highest Rated', 'Most Reviewed' ) as $text ) {
				$this->assertSame( $on, str_contains( $html, $text ), $text );
			}
			$this->assertStringContainsString( 'A to Z', $html );
			$this->assertSame( $on ? 'rating' : 'featured', wb_listora_search_sort_from_url() );
			$this->assertSame( $on ? 4 : 0, wb_listora_search_args_from_url()['min_rating'] );
		}
	}

	public function test_related_cards_have_no_heart_when_saving_is_off() {
		Listing_Type_Registry::instance()->install_default( 'restaurant' );
		$term = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat' ) );
		$ids  = self::factory()->post->create_many( 2, array( 'post_type' => 'listora_listing' ) );
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, 'restaurant', 'listora_listing_type' );
			wp_set_object_terms( $id, array( $term ), 'listora_listing_cat' );
		}
		foreach ( array( true, false ) as $on ) {
			add_filter( 'wb_listora_feature_favorites_enabled', $on ? '__return_true' : '__return_false', 20 + (int) ! $on );
			$this->go_to( get_permalink( $ids[0] ) );
			$html = do_blocks( '<!-- wp:listora/listing-detail {"listingId":' . $ids[0] . '} /-->' );
			$this->assertStringContainsString( 'listora-detail__related-grid', $html );
			$related = substr( $html, strpos( $html, 'listora-detail__related-grid' ) );
			$this->assertSame( $on, str_contains( $related, 'listora-card__favorite' ) );
		}
	}

	public function test_a_type_without_a_video_field_asks_for_no_video() {
		$types = Listing_Type_Registry::instance();
		$types->install_default( 'restaurant' );
		$render = static function (): string {
			ob_start();
			wb_listora_get_template( 'blocks/listing-submission/step-media.php', array( 'listing_type' => 'restaurant', 'is_edit_mode' => false, 'edit_gallery' => array(), 'edit_video' => '', 'edit_thumbnail_id' => 0, 'edit_gallery_ids' => '' ) );
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( 'name="video"', $render() );
		$term   = get_term_by( 'slug', 'restaurant', 'listora_listing_type' );
		$groups = get_term_meta( $term->term_id, '_listora_field_groups', true );
		$groups = is_string( $groups ) ? json_decode( $groups, true ) : $groups;
		foreach ( $groups as &$group ) {
			$group['fields'] = array_values( array_filter( $group['fields'], static fn( $field ) => 'video' !== $field['key'] ) );
		}
		unset( $group );
		update_term_meta( $term->term_id, '_listora_field_groups', $groups );
		$types->flush();
		$this->assertStringNotContainsString( 'name="video"', $render() );
		$this->assertStringContainsString( 'name="gallery"', $render() );
	}
}
