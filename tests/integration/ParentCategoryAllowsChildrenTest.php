<?php
/**
 * Ticking a parent category in a type's Allowed categories allows every descendant,
 * including ones added later (owner, 2026-12-15).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ParentCategoryAllowsChildrenTest extends WP_UnitTestCase {

	private const TYPE = 'parentcat-test';

	public function test_a_ticked_parent_offers_its_children_and_grandchildren() {
		$parent     = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Food' ) );
		$other      = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Not ticked' ) );
		$registry   = \WBListora\Core\Listing_Type_Registry::instance();
		$registry->register( self::TYPE, new \WBListora\Core\Listing_Type( self::TYPE, array( 'name' => 'Parent cat test', 'allowed_categories' => array( $parent ) ), array() ) );

		// Added after the parent was ticked: still allowed.
		$child      = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Italian', 'parent' => $parent ) );
		$grandchild = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Pizza', 'parent' => $child ) );

		$ids = wp_list_pluck( wb_listora_get_terms_for_listing_type( 'listora_listing_cat', self::TYPE, array( 'hide_empty' => false ) ), 'term_id' );

		$this->assertEqualsCanonicalizing( array( $parent, $child, $grandchild ), array_map( 'intval', $ids ) );
		$this->assertNotContains( $other, array_map( 'intval', $ids ), 'A category the type did not tick stays out.' );
		$this->assertSame( array( $parent ), $registry->get( self::TYPE )->get_allowed_categories(), 'The stored setting keeps only what the owner ticked.' );
	}
}
