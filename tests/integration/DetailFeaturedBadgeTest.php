<?php
/**
 * A featured listing shows the Featured badge on its own page, the same badge as its card.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class DetailFeaturedBadgeTest extends WP_UnitTestCase {

	private function detail_html( int $id ): string {
		$this->go_to( get_permalink( $id ) );
		$GLOBALS['post'] = get_post( $id );
		setup_postdata( $GLOBALS['post'] );
		$html = render_block( array( 'blockName' => 'listora/listing-detail', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
		wp_reset_postdata();
		// The header only: related listings below can carry another listing's Featured badge.
		preg_match( '/<header class="listora-detail__header">.*?<\/header>/s', $html, $m );
		return $m[0] ?? '';
	}

	public function test_featured_listing_shows_the_badge_and_others_do_not() {
		$featured = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		$plain    = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		update_post_meta( $featured, \WBListora\Core\Featured::META_IS_FEATURED, 1 );

		// Free alone drew Featured on the card only; the listing's page had none (10606983970).
		$this->assertStringContainsString( 'listora-badge listora-badge--featured', $this->detail_html( $featured ) );
		$this->assertStringNotContainsString( 'listora-badge--featured', $this->detail_html( $plain ) );
	}

	public function test_an_expired_feature_shows_no_badge() {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish' ) );
		update_post_meta( $id, \WBListora\Core\Featured::META_IS_FEATURED, 1 );
		update_post_meta( $id, \WBListora\Core\Featured::META_FEATURED_UNTIL, time() - 60 );
		$this->assertStringNotContainsString( 'listora-badge--featured', $this->detail_html( $id ) );
	}
}
