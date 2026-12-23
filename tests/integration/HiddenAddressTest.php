<?php
/**
 * An address the owner hides is hidden everywhere: search, map, distance, street search and the API.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Entitlements;
use WBListora\Core\Listing_Type_Registry;
use WBListora\Core\Meta_Handler;
use WBListora\Search\Geo_Query;
use WBListora\Search\Search_Indexer;
use WBListora\Workflow\Cron_Scheduler;
use WBListora\Tests\Factories\Factories;

/**
 * @group listora
 */
class HiddenAddressTest extends WP_UnitTestCase {

	private const TYPE    = 'qa-hidden';
	private const ADDRESS = array(
		'address'     => '77 Quillfeather Lane',
		'city'        => 'Zanzport',
		'state'       => 'QZ',
		'country'     => 'Testland',
		'postal_code' => 'ZX9 7QQ',
		'lat'         => 40.7411,
		'lng'         => -73.9897,
	);

	private int $id;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->save_type( true );
		$this->id = $this->listing( 'Quiet Studio' );
		wp_set_current_user( 0 );
		Cron_Scheduler::unschedule( Search_Indexer::REINDEX_CRON_HOOK );
	}

	private function save_type( bool $shown ): void {
		$registry = Listing_Type_Registry::instance();
		$registry->save_type(
			self::TYPE,
			array(
				'props'        => array( 'name' => 'QA Hidden' ),
				'field_groups' => array(
					array(
						'key'    => 'contact',
						'label'  => 'Contact',
						'fields' => array(
							array(
								'key'            => 'address',
								'label'          => 'Address',
								'type'           => 'map_location',
								'searchable'     => true,
								'filterable'     => true,
								'show_in_detail' => $shown,
							),
						),
					),
				),
			)
		);
		$registry->flush();
		$registry->init();
	}

	private function listing( string $title ): int {
		$id = Factories::listing()->create( array( 'title' => $title ) );
		wp_set_object_terms( $id, self::TYPE, 'listora_listing_type' );
		Meta_Handler::set_value( $id, 'address', self::ADDRESS );
		( new Search_Indexer() )->index_listing( $id );
		return $id;
	}

	/** Run the queued rebuild to its end. */
	private function rebuild(): void {
		$this->assertTrue( (bool) Cron_Scheduler::has_scheduled( Search_Indexer::REINDEX_CRON_HOOK ), 'The change queued a rebuild.' );
		( new Search_Indexer() )->process_scheduled_reindex();
	}

	private function get( string $route, array $params = array() ): array {
		wp_cache_flush();
		$request = new WP_REST_Request( 'GET', '/listora/v1' . $route );
		$request->set_query_params( $params );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), $route );
		return json_decode( wp_json_encode( $response->get_data() ), true );
	}

	private function found( array $params ): bool {
		return in_array( $this->id, wp_list_pluck( $this->get( '/search', $params )['listings'], 'id' ), true );
	}

	private function cluster_total(): int {
		return (int) $this->get( '/search/map-clusters', array( 'zoom' => 12, 'type' => self::TYPE ) )['total'];
	}

	private function markers(): string {
		return (string) wp_json_encode( ( new Geo_Query() )->markers_for( array( $this->id ) ) );
	}

	/** The keyword text. Read directly: MySQL full text does not see rows of an open transaction. */
	private function search_text(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_text FROM {$wpdb->prefix}listora_search_index WHERE listing_id = %d", $this->id ) );
	}

	/** What a guest can still learn, on every public path. */
	private function assert_place_closed(): void {
		wp_set_current_user( 0 );
		$geo = $this->get( "/listings/{$this->id}/detail" )['geo'];
		foreach ( array( 'address', 'city', 'state', 'country', 'postal_code' ) as $key ) {
			$this->assertSame( '', $geo[ $key ], $key );
		}
		$this->assertNull( $geo['lat'] );
		$this->assertNull( $geo['lng'] );
		$this->assertNull( $geo['plus_code'] );
		$this->assertNotEmpty( $geo['timezone'], 'Open now still needs the timezone.' );

		$search = $this->get( '/search', array( 'type' => self::TYPE ) );
		$this->assertTrue( $this->found( array( 'type' => self::TYPE ) ), 'The listing itself stays in search.' );
		$this->assertStringNotContainsString( '40.74', wp_json_encode( $search ) );
		$this->assertStringNotContainsString( 'Quillfeather', wp_json_encode( $search ) );
		$this->assertStringNotContainsString( 'Quillfeather', $this->search_text(), 'Keyword search for the street.' );
		$this->assertFalse( $this->found( array( 'location' => 'Quillfeather' ) ), 'Location search for the street.' );
		$this->assertFalse( $this->found( array( 'lat' => 40.7411, 'lng' => -73.9897, 'radius' => 1 ) ), 'Near me.' );
		$this->assertSame( 0, $this->cluster_total(), 'No pin, and no false one at 0,0.' );
		$this->assertStringNotContainsString( '40.74', $this->markers() );
	}

	private function assert_place_open(): void {
		wp_set_current_user( 0 );
		$geo = $this->get( "/listings/{$this->id}/detail" )['geo'];
		$this->assertSame( '77 Quillfeather Lane', $geo['address'] );
		$this->assertSame( 40.7411, $geo['lat'] );
		$this->assertNotEmpty( $geo['plus_code'] );
		$this->assertStringContainsString( 'Quillfeather', $this->search_text() );
		$this->assertTrue( $this->found( array( 'location' => 'Quillfeather' ) ) );
		$this->assertTrue( $this->found( array( 'lat' => 40.7411, 'lng' => -73.9897, 'radius' => 1 ) ) );
		$this->assertSame( 1, $this->cluster_total() );
		$this->assertStringContainsString( '40.74', $this->markers() );
	}

	public function test_the_owners_switch_hides_the_place_and_brings_it_back() {
		$this->assert_place_open();

		$this->save_type( false );
		// The detail route closes at once, before the rebuild.
		$this->assertNull( $this->get( "/listings/{$this->id}/detail" )['geo']['lat'] );
		$this->assertStringNotContainsString( '40.74', wp_json_encode( $this->get( '/search', array( 'type' => self::TYPE ) ) ) );

		// An admin's rebuild must not put it back: editors see every field.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->rebuild();
		$this->assert_place_closed();

		$this->save_type( true );
		$this->rebuild();
		$this->assert_place_open();
	}

	/** Related listings, favourites and single map pins all send this card. */
	public function test_a_hidden_address_leaves_the_api_card() {
		$this->assertSame( 'Zanzport, QZ', wb_listora_get_listing_cards( array( $this->id ) )[ $this->id ]['location'] );
		$this->save_type( false );
		$this->assertSame( '', wb_listora_get_listing_cards( array( $this->id ) )[ $this->id ]['location'] );
		$this->assertSame( 'Zanzport, QZ', \WBListora\Automation\Payload::listing( $this->id )['location'], "The owner's own automations keep the place." );
	}

	public function test_a_plan_limit_hides_the_place_of_its_listing() {
		$plan   = 987654;
		$limits = static fn( $e, $id ) => $plan === (int) $id ? array( 'fields' => array( 'phone' ) ) : $e;
		add_filter( 'wb_listora_plan_entitlements', $limits, 10, 2 );

		update_post_meta( $this->id, '_listora_plan_id', $plan );
		$this->assert_place_closed();

		delete_post_meta( $this->id, '_listora_plan_id' );
		$this->assert_place_open();
	}

	public function test_editors_still_get_the_stored_address() {
		$this->save_type( false );
		$this->rebuild();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$geo = $this->get( "/listings/{$this->id}/detail" )['geo'];
		$this->assertSame( '77 Quillfeather Lane', $geo['address'] );
		$this->assertSame( 40.7411, $geo['lat'] );
		$this->assertSame( 'Zanzport', Meta_Handler::get_value( $this->id, 'address' )['city'] );
	}

	public function test_a_listing_without_an_address_still_has_no_geo() {
		$id = Factories::listing()->create( array( 'title' => 'Online only' ) );
		wp_set_object_terms( $id, self::TYPE, 'listora_listing_type' );
		( new Search_Indexer() )->index_listing( $id );
		$this->assertNull( $this->get( "/listings/{$id}/detail" )['geo'] );
	}

	public function test_a_type_save_that_leaves_the_switch_alone_queues_nothing() {
		$this->save_type( true );
		$this->assertFalse( (bool) Cron_Scheduler::has_scheduled( Search_Indexer::REINDEX_CRON_HOOK ) );
	}

	/** @dataProvider importers */
	public function test_an_import_does_not_bring_a_hidden_address_back( string $class ) {
		global $wpdb;
		$this->save_type( false );
		$create = new ReflectionMethod( $class, 'set_geo_data' );
		$create->invoke( null, $this->id, array( 'address' => self::ADDRESS, 'lat' => 40.7411, 'lng' => -73.9897 ) );
		( new Search_Indexer() )->index_listing( $this->id );
		$this->assertSame( '77 Quillfeather Lane', Meta_Handler::get_value( $this->id, 'address' )['address'] );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}listora_geo WHERE listing_id = %d", $this->id ) ) );
	}

	public function importers(): array {
		return array(
			'JSON'    => array( \WBListora\ImportExport\JSON_Importer::class ),
			'GeoJSON' => array( \WBListora\ImportExport\GeoJSON_Importer::class ),
		);
	}

	public function test_a_second_save_during_a_rebuild_skips_no_listing() {
		$this->save_type( false );
		$restart = static function () use ( &$restart ) {
			remove_action( 'wb_listora_listing_indexed', $restart );
			Search_Indexer::schedule_full_reindex(); // The owner saves again while a batch runs.
		};
		update_option( 'wb_listora_reindex_offset', '200:first-run', false );
		$this->listing( 'Another' );
		add_filter( 'posts_pre_query', $batch = fn( $posts, $query ) => 200 === (int) $query->get( 'offset' ) ? array( $this->id ) : $posts, 10, 2 );
		add_action( 'wb_listora_listing_indexed', $restart );

		( new Search_Indexer() )->process_scheduled_reindex();
		$this->assertStringStartsWith( '0:', (string) get_option( 'wb_listora_reindex_offset' ), 'The new run starts from the first listing.' );
		$this->assertTrue( (bool) Cron_Scheduler::has_scheduled( Search_Indexer::REINDEX_CRON_HOOK ) );
	}

	public function test_upgrade_rebuilds_only_sites_that_hide_an_address() {
		\WBListora\DB\Migrator::migrate_1_9_1_25();
		$before = (bool) Cron_Scheduler::has_scheduled( Search_Indexer::REINDEX_CRON_HOOK );
		$this->save_type( false );
		Cron_Scheduler::unschedule( Search_Indexer::REINDEX_CRON_HOOK );
		\WBListora\DB\Migrator::migrate_1_9_1_25();
		$this->assertFalse( $before, 'Nothing hidden, nothing to do.' );
		$this->assertTrue( (bool) Cron_Scheduler::has_scheduled( Search_Indexer::REINDEX_CRON_HOOK ) );
	}
}
