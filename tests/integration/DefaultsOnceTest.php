<?php
/**
 * The default types, categories and features are created by one request, and a half-finished run is completed.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WBListora\Core\Listing_Type_Registry;
use WP_UnitTestCase;

/**
 * @group listora
 */
class DefaultsOnceTest extends WP_UnitTestCase {

	private const TAXONOMIES = array( 'listora_listing_type', 'listora_listing_cat', 'listora_listing_feature' );

	public function set_up(): void {
		parent::set_up();
		update_option( 'wb_listora_needs_defaults', true );
		$this->another_request();
	}

	private function names(): array {
		$names = array();
		foreach ( self::TAXONOMIES as $taxonomy ) {
			foreach ( get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false ) ) as $term ) {
				$names[] = "$taxonomy: $term->name";
			}
		}
		sort( $names );
		return $names;
	}

	private function another_request(): void {
		( new \ReflectionClass( Listing_Type_Registry::class ) )->newInstanceWithoutConstructor()->init();
	}

	public function test_a_run_that_stopped_half_way_is_completed_without_doubles() {
		$all = $this->names();
		$this->assertSame( array_unique( $all ), $all );
		foreach ( array( 'classified' => 'listora_listing_type', 'ac' => 'listora_listing_feature' ) as $slug => $taxonomy ) {
			wp_delete_term( get_term_by( 'slug', $slug, $taxonomy )->term_id, $taxonomy );
		}
		update_option( 'wb_listora_needs_defaults', true );

		$this->another_request();

		$this->assertSame( $all, $this->names() );
		$this->assertFalse( get_option( 'wb_listora_needs_defaults' ) );
	}

	public function test_a_request_that_comes_too_late_creates_nothing_and_does_not_keep_a_short_list() {
		global $wpdb;
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = 'wb_listora_' . md5( $wpdb->dbname . $wpdb->prefix );
		wp_delete_term( get_term_by( 'slug', 'classified', 'listora_listing_type' )->term_id, 'listora_listing_type' );
		update_option( 'wb_listora_needs_defaults', true );
		wp_cache_delete( 'wb_listora_type_registry', 'wb_listora' );

		$this->assertSame( '1', $other->get_var( "SELECT GET_LOCK( '$lock', 0 )" ) );
		$this->another_request();

		$this->assertFalse( get_term_by( 'slug', 'classified', 'listora_listing_type' ) );
		$this->assertNotEmpty( get_option( 'wb_listora_needs_defaults' ), 'A later request must still finish.' );
		$this->assertFalse( wp_cache_get( 'wb_listora_type_registry', 'wb_listora' ) );

		$other->close(); // As when that request dies: the lock goes with it.
		$this->another_request();
		$this->assertNotFalse( get_term_by( 'slug', 'classified', 'listora_listing_type' ) );
	}
}
