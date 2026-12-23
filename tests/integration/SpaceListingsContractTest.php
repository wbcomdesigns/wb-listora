<?php
/**
 * The Space_Listings_Model methods BuddyNext calls directly are a public contract: a rename or a
 * changed argument breaks the BuddyNext bridge without any error here. This pins their names,
 * argument names and order, and that no call reads an unbounded id list.
 *
 * @package WB_Listora
 */

use WBListora\Core\Space_Listings_Model;

/**
 * @group listora
 */
class SpaceListingsContractTest extends WP_UnitTestCase {

	/**
	 * Method => argument names in order, as BuddyNext's ListoraBridge calls them.
	 *
	 * @return array<string, string[]>
	 */
	private function contract(): array {
		return array(
			'for_member'                  => array( 'space_id', 'user_id', 'per_page', 'offset' ),
			'statuses_for'                => array( 'space_id', 'listing_ids' ),
			'status_for'                  => array( 'space_id', 'listing_id' ),
			'approved_spaces_for_listing' => array( 'listing_id' ),
			'approved_listing_ids'        => array( 'space_id', 'limit', 'offset' ),
			'approved_count'              => array( 'space_id' ),
			'pending'                     => array( 'space_id', 'per_page', 'offset' ),
			'pending_count_for_user'      => array( 'space_id', 'user_id' ),
			'remove_all_for_space'        => array( 'space_id' ),
		);
	}

	public function test_contract_methods_keep_their_names_and_arguments(): void {
		foreach ( $this->contract() as $method => $args ) {
			$this->assertTrue( method_exists( Space_Listings_Model::class, $method ), "$method was removed or renamed" );
			$ref = new ReflectionMethod( Space_Listings_Model::class, $method );
			$this->assertTrue( $ref->isPublic() && $ref->isStatic(), "$method must stay public static" );
			$this->assertSame( $args, array_map( static fn( $p ) => $p->getName(), $ref->getParameters() ), "$method arguments changed" );
			$this->assertStringContainsString( '@since', (string) $ref->getDocComment(), "$method needs an @since tag" );
		}
	}

	public function test_approved_listing_ids_is_bounded_without_a_limit(): void {
		$this->assertSame( 500, Space_Listings_Model::MAX_IDS_PER_CALL );
		$src = file_get_contents( ( new ReflectionClass( Space_Listings_Model::class ) )->getFileName() );
		$this->assertStringNotContainsString( "ORDER BY s.updated_at DESC, s.id DESC\",\n", $src, 'an id query without LIMIT is back' );
	}
}
