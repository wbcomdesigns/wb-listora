<?php
/**
 * Fixes from the second review of 2.3.0: category links, menu labels, noindex, site search, required fields
 * in wp-admin, categories of the viewed type, own drafts in the duplicate check, the sitemap switch.
 *
 * @package WBListora\Tests
 */

use WBListora\Admin\Listing_Fields_Metabox;
use WBListora\Admin\Taxonomy_Fields;
use WBListora\Core\Listing_Type_Registry;
use WBListora\Core\Page_Registry;
use WBListora\Core\Term_Archives;
use WBListora\Schema\Schema_Generator;

/**
 * @group listora
 */
class SecondReview230Test extends WP_UnitTestCase {

	private int $directory;
	private WP_Term $cafe;

	public function set_up() {
		parent::set_up();
		$this->directory = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Directory' ) );
		update_option( 'wb_listora_directory_page_id', $this->directory );
		$this->assertSame( $this->directory, Page_Registry::get_id( 'directory' ) );
		$this->cafe = get_term( self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat', 'name' => 'Cafe Nine' ) ) );
	}

	public function tear_down() {
		$_GET  = array();
		$_POST = array();
		parent::tear_down();
	}

	/** Term_Archives showing the Cafe category, hooked. */
	private function on_the_category_page(): Term_Archives {
		$archives = new Term_Archives();
		$archives->register();
		$this->assertSame( array( 'page_id' => $this->directory ), $archives->route_term_archive( array( get_taxonomy( 'listora_listing_cat' )->query_var => $this->cafe->slug ) ) );
		return $archives;
	}

	public function test_a_category_link_stays_when_the_directory_is_the_front_page() {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->directory );
		$archives = $this->on_the_category_page();
		$this->go_to( home_url( '/' ) );
		$this->assertFalse( $archives->keep_term_url( home_url( '/' ) ) );
		$this->assertSame( home_url( '/' ), ( new Term_Archives() )->keep_term_url( home_url( '/' ) ), 'Any other address of the front page still redirects.' );
	}

	public function test_a_menu_keeps_the_page_name_on_a_category_page() {
		$name = get_post( $this->directory )->post_title;
		$this->on_the_category_page();
		$this->assertSame( 'Cafe Nine', get_the_title( $this->directory ), 'The heading shows the category.' );

		$menu = wp_create_nav_menu( 'Header' );
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-object-id' => $this->directory, 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
		$this->assertSame( array( $name ), wp_list_pluck( wp_get_nav_menu_items( $menu ), 'title' ) );
		$this->assertStringNotContainsString( 'Cafe Nine', wp_list_pages( array( 'echo' => false, 'title_li' => '' ) ) );
		$this->assertStringNotContainsString( 'Cafe Nine', do_blocks( '<!-- wp:navigation --><!-- wp:page-list /--><!-- /wp:navigation -->' ) );
		$this->assertSame( 'Cafe Nine', get_the_title( $this->directory ), 'And still after the menu.' );
	}

	public function test_three_filters_are_not_for_search_engines() {
		$_GET = array( 'listora_type' => 'business', 'listora_category' => 'plumber', 'listora_page' => '2', 'listora_sort' => 'newest', 'utm_source' => 'x', 'fbclid' => 'y', 'listora_keyword' => '' );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ), 'Two filters, a page, a sort and tracking codes.' );
		$_GET['listora_open_now'] = '1';
		$this->assertTrue( apply_filters( 'wp_robots', array( 'max-image-preview' => 'large' ) )['noindex'] );
		$this->assertSame( 'noindex', apply_filters( 'wpseo_robots_array', array( 'index' => 'index' ) )['index'] );
		$this->assertSame( 'noindex', apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) )['index'] );
	}

	public function test_an_expired_listing_is_not_in_the_site_search_but_opens() {
		$id = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'listora_expired', 'post_title' => 'Zanzibarbistro' ) );
		$ok = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_title' => 'Zanzibarbistro two' ) );
		$this->go_to( '/?s=Zanzibarbistro' );
		$this->assertSame( array( $ok ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->go_to( '/?post_type=listora_listing&p=' . $id );
		$this->assertSame( array( $id ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->assertCount( 2, get_posts( array( 'post_type' => 'listora_listing', 's' => 'Zanzibarbistro', 'post_status' => array( 'publish', 'listora_expired' ), 'suppress_filters' => false ) ), 'A query that asks for expired gets them.' );
	}

	/** A type with one required field. */
	private function type_with_required_price(): string {
		Listing_Type_Registry::instance()->save_type(
			'boats',
			array(
				'props'        => array( 'name' => 'Boats' ),
				'field_groups' => array( array( 'key' => 'main', 'label' => 'Main', 'fields' => array( array( 'key' => 'price', 'label' => 'Price', 'type' => 'text', 'required' => true ) ) ) ),
			)
		);
		Listing_Type_Registry::instance()->flush();
		return 'boats';
	}

	private function save_in_admin( int $id, string $price, string $was_live ): void {
		$_POST = array(
			Listing_Fields_Metabox::NONCE_NAME   => wp_create_nonce( Listing_Fields_Metabox::NONCE_ACTION ),
			Listing_Fields_Metabox::GROUPS_FIELD => array( 'main' ),
			'listora_was_live'                   => $was_live,
			'meta_price'                         => $price,
		);
		Listing_Fields_Metabox::save_post( $id );
	}

	public function test_publishing_in_wp_admin_needs_the_required_fields() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$slug = $this->type_with_required_price();
		$id   = self::factory()->post->create( array( 'post_type' => 'listora_listing' ) );
		wp_set_object_terms( $id, $slug, 'listora_listing_type' );

		$this->save_in_admin( $id, '', '1' );
		$this->assertSame( 'publish', get_post_status( $id ), 'A listing that was live stays live.' );
		$this->save_in_admin( $id, '', '0' );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertStringContainsString( 'Price', Listing_Fields_Metabox::incomplete_text( get_post( $id ) ) );

		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) );
		$this->save_in_admin( $id, '900', '0' );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_a_category_added_in_a_types_view_belongs_to_the_type() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$slug = $this->type_with_required_price();
		new Taxonomy_Fields();
		$_POST = array( Taxonomy_Fields::NONCE_NAME => wp_create_nonce( Taxonomy_Fields::NONCE_ACTION ) );
		$other = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat' ) );
		$_POST['listora_add_to_type'] = $slug;
		$added = self::factory()->term->create( array( 'taxonomy' => 'listora_listing_cat' ) );
		$this->assertSame( array( $added ), array_map( 'intval', Listing_Type_Registry::instance()->get( $slug )->get_allowed_categories() ) );
		wp_update_term( $other, 'listora_listing_cat', array( 'name' => 'Renamed' ) );
		$this->assertSame( array( $added ), array_map( 'intval', Listing_Type_Registry::instance()->get( $slug )->get_allowed_categories() ), 'Editing a category moves nothing.' );
	}

	public function test_an_own_draft_is_not_a_duplicate() {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$row  = array( 'post_type' => 'listora_listing', 'post_author' => $member, 'post_title' => 'Blue kayak for two' );
		$find = static function () {
			$request = new WP_REST_Request( 'POST', '/listora/v1/submit/check-duplicate' );
			$request->set_param( 'title', 'Blue kayak for two' );
			return ( new WBListora\REST\Submission_Controller() )->check_duplicate_endpoint( $request )->get_data()['has_match'];
		};
		self::factory()->post->create( $row + array( 'post_status' => 'draft' ) );
		$this->assertFalse( $find() );
		self::factory()->post->create( $row + array( 'post_status' => 'pending' ) );
		$this->assertTrue( $find(), 'One waiting for review still is.' );
	}

	public function test_the_sitemap_switch_reaches_seo_plugins() {
		$this->assertFalse( apply_filters( 'wpseo_sitemap_exclude_post_type', false, 'listora_listing' ) );
		add_filter( 'wb_listora_feature_sitemap_enabled', '__return_false' );
		$this->assertTrue( apply_filters( 'wpseo_sitemap_exclude_post_type', false, 'listora_listing' ) );
		$this->assertTrue( apply_filters( 'rank_math/sitemap/exclude_taxonomy', false, 'listora_listing_cat' ) );
		$this->assertFalse( apply_filters( 'wpseo_sitemap_exclude_post_type', false, 'post' ) );
	}
}
