<?php
/**
 * A Listora page that 404s because its feature is off is left out of every sitemap.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Page_Availability;
use WBListora\Core\Page_Registry;

/**
 * @group listora
 */
class HiddenPageSitemapTest extends WP_UnitTestCase {

	private function page( string $content ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => $content ) );
		update_post_meta( $id, Page_Registry::META_KEY, 'no_such_feature_page' ); // Its owner (say Pro) is off: the key is unregistered.
		return $id;
	}

	public function test_a_hidden_page_is_out_of_the_core_and_yoast_sitemaps() {
		$hidden = $this->page( '<!-- wp:listora-pro/comparison /-->' );
		$kept   = $this->page( '<!-- wp:listora-pro/comparison /--><!-- wp:paragraph --><p>Our own text</p><!-- /wp:paragraph -->' );
		$plain  = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );

		$args = Page_Availability::filter_core_sitemap( array(), 'page' );
		$this->assertContains( $hidden, $args['post__not_in'] );
		$this->assertNotContains( $kept, $args['post__not_in'] );
		$this->assertNotContains( $plain, $args['post__not_in'] );
		$this->assertSame( array(), Page_Availability::filter_core_sitemap( array(), 'post' ) );

		$this->assertSame( array( 5, $hidden ), Page_Availability::filter_id_list( array( 5 ) ) );
	}

	public function test_rank_math_drops_only_the_hidden_page() {
		$hidden = get_post( $this->page( '<!-- wp:listora-pro/credit-purchase /-->' ) );
		$plain  = get_post( self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) ) );

		$this->assertSame( '', Page_Availability::filter_rank_math_entry( array( 'loc' => 'x' ), 'post', $hidden ) );
		$this->assertSame( array( 'loc' => 'y' ), Page_Availability::filter_rank_math_entry( array( 'loc' => 'y' ), 'post', $plain ) );
	}

	public function test_the_owner_filter_keeps_a_page_in() {
		$id = $this->page( '<!-- wp:listora-pro/comparison /-->' );
		add_filter( 'wb_listora_hide_unavailable_pages', '__return_false' );
		$this->assertFalse( Page_Availability::is_hidden( get_post( $id ) ) );
		remove_filter( 'wb_listora_hide_unavailable_pages', '__return_false' );
	}
}
