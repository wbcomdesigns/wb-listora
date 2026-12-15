<?php
/**
 * Cards can name the listing's category: the most specific one, chosen per grid or card block,
 * with the listing type staying the default badge.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class CardCategoryBadgeTest extends WP_UnitTestCase {

	private int $listing;

	public function set_up() {
		parent::set_up();
		$parent        = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Restaurants' ) );
		$child         = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Italian', 'parent' => $parent ) );
		$this->listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_title' => 'Trattoria' ) );
		// Parent first, as the submission stores the chosen child with its parents.
		wp_set_object_terms( $this->listing, array( $parent, $child ), 'listora_listing_cat' );
	}

	public function test_card_names_the_most_specific_category() {
		$this->assertSame( 'Italian', wb_listora_prepare_card_data( $this->listing )['category']['name'] );
	}

	public function test_no_category_means_none() {
		$bare = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		$this->assertNull( wb_listora_prepare_card_data( $bare )['category'] );
	}

	public function test_badge_choice_defaults_to_type() {
		$this->assertSame( 'type', wb_listora_card_badge( null ) );
		$this->assertSame( 'type', wb_listora_card_badge( array( 'both' ) ) );
		$this->assertSame( 'type', wb_listora_card_badge( 'nonsense' ) );
		$this->assertSame( 'category', wb_listora_card_badge( 'category' ) );
		$this->assertSame( 'both', wb_listora_card_badge( 'both' ) );
	}

	/**
	 * @dataProvider badges
	 */
	public function test_grid_card_shows_the_chosen_badge( string $badge, bool $shows_category ) {
		$attributes = wb_listora_grid_card_attributes( wb_listora_prepare_card_data( $this->listing ), 'standard', 0, 0, $badge );
		$block      = null;
		$content    = '';
		ob_start();
		include WB_LISTORA_PLUGIN_DIR . 'blocks/listing-card/render.php';
		$html = (string) ob_get_clean();

		$this->assertSame( $shows_category, str_contains( $html, 'listora-card__category' ), $badge );
		if ( $shows_category ) {
			$this->assertStringContainsString( 'Italian', $html );
		}
	}

	public function badges(): array {
		return array(
			'type'     => array( 'type', false ),
			'category' => array( 'category', true ),
			'both'     => array( 'both', true ),
		);
	}
}
