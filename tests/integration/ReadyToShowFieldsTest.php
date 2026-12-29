<?php
/**
 * The API sends listing fields as the text the website shows, plus what a visitor can do.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Listing_Type_Registry;
use WBListora\Core\Meta_Handler;
use WBListora\Tests\Factories\Factories;

/**
 * @group listora
 */
class ReadyToShowFieldsTest extends WP_UnitTestCase {

	private const TYPE = 'qa-ready';

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init', rest_get_server() );
		$this->save_type(
			array(
				array( 'key' => 'price', 'label' => 'Price', 'type' => 'price', 'show_in_card' => true ),
				array( 'key' => 'format', 'label' => 'Format', 'type' => 'select', 'show_in_card' => true, 'options' => array( array( 'value' => 'in-person', 'label' => 'In Person' ), array( 'value' => 'hybrid', 'label' => 'Hybrid' ), array( 'value' => 'online', 'label' => 'Online' ) ) ),
				array( 'key' => 'start_date', 'label' => 'Start Date', 'type' => 'date', 'show_in_card' => true ),
				array( 'key' => 'end_date', 'label' => 'End Date', 'type' => 'datetime' ),
				array( 'key' => 'recurrence_type', 'label' => 'Repeat', 'type' => 'text' ),
				array( 'key' => 'deadline', 'label' => 'Deadline', 'type' => 'date' ),
				array( 'key' => 'salary_min', 'label' => 'Salary Min', 'type' => 'number', 'currency' => true, 'show_in_card' => true, 'range_end' => 'salary_max', 'range_label' => 'Salary' ),
				array( 'key' => 'salary_max', 'label' => 'Salary Max', 'type' => 'number', 'currency' => true, 'show_in_card' => true, 'range_start' => 'salary_min' ),
				array( 'key' => 'position_filled', 'label' => 'Position Filled', 'type' => 'toggle', 'show_in_card' => true ),
				array( 'key' => 'about', 'label' => 'About', 'type' => 'textarea', 'show_in_card' => true ),
				array( 'key' => 'brochure', 'label' => 'Brochure', 'type' => 'file' ),
				array( 'key' => 'secret', 'label' => 'Secret', 'type' => 'text', 'show_in_card' => true, 'show_in_detail' => false ),
				array( 'key' => 'web_only', 'label' => 'Web Only', 'type' => 'text', 'show_in_card' => true, 'show_in_rest' => false ),
				array( 'key' => 'menu_url', 'label' => 'Menu', 'type' => 'url' ),
				array( 'key' => 'booking_url', 'label' => 'Booking', 'type' => 'url' ),
				array( 'key' => 'ticket_url', 'label' => 'Tickets', 'type' => 'url' ),
				array( 'key' => 'apply_url', 'label' => 'Apply URL', 'type' => 'url' ),
				array( 'key' => 'appointment_url', 'label' => 'Appointment', 'type' => 'url' ),
				array( 'key' => 'enrollment_url', 'label' => 'Enrollment', 'type' => 'url' ),
				array( 'key' => 'seller_phone', 'label' => 'Seller Phone', 'type' => 'phone' ),
				array( 'key' => 'website', 'label' => 'Website', 'type' => 'url' ),
				array( 'key' => 'email', 'label' => 'Email', 'type' => 'email' ),
			)
		);
	}

	public function test_a_nightly_price_says_so_where_it_has_no_label(): void {
		$this->save_type( array( array( 'key' => 'price_per_night', 'label' => 'Price Per Night', 'type' => 'price', 'show_in_card' => true ) ) );
		$hotel = Listing_Type_Registry::instance()->get( self::TYPE );
		$this->assertSame( '$750 per night', wb_listora_card_price( $hotel, array( 'price_per_night' => array( 'amount' => 750 ) ) ) );
		$this->assertSame( 'Free', wb_listora_card_price( $hotel, array( 'price_per_night' => array( 'amount' => 0 ) ) ) );
		$rows = array_column( wb_listora_card_fields( $hotel, array( 'price_per_night' => array( 'amount' => 750 ) ) ), 'display_value', 'key' );
		$this->assertSame( '$750 per night', $rows['price_per_night'] );
		$row = wb_listora_detail_field( $hotel->get_field( 'price_per_night' ), array( 'price_per_night' => array( 'amount' => 750 ) ), $hotel );
		$this->assertSame( '$750', $row['value'], 'The label beside it already says per night.' );
	}

	private function save_type( array $fields ): void {
		$registry = Listing_Type_Registry::instance();
		$registry->save_type(
			self::TYPE,
			array(
				'props'        => array( 'name' => 'QA Ready' ),
				'field_groups' => array( array( 'key' => 'details', 'label' => 'Details', 'fields' => $fields ) ),
			)
		);
		$registry->flush();
		$registry->init();
	}

	private function listing( array $meta ): int {
		global $wpdb;
		$id = Factories::listing()->create( array( 'type_slug' => self::TYPE ) );
		foreach ( $meta as $key => $value ) {
			// Straight to the table: an import or old row can hold what the save path would clean.
			$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_listora_' . $key, 'meta_value' => $value ) );
		}
		clean_post_cache( $id );
		return $id;
	}

	private function get( string $route, array $params = array() ): array {
		$request = new WP_REST_Request( 'GET', '/listora/v1' . $route );
		$request->set_query_params( $params );
		return rest_do_request( $request )->get_data();
	}

	private function action_keys( array $meta ): array {
		return wp_list_pluck( wb_listora_listing_actions( $this->listing( $meta ) ), 'key' );
	}

	public function test_card_rows_are_the_websites_on_every_route() {
		$id = $this->listing(
			array(
				'price'           => 480,
				'format'          => 'in-person',
				'start_date'      => '2026-12-01',
				'salary_min'      => 140000,
				'salary_max'      => 185000,
				'position_filled' => '1',
				'about'           => 'one two three four five six seven',
				'secret'          => 'hidden by the type',
				'web_only'        => 'not for the API',
			)
		);
		( new WBListora\Search\Search_Indexer() )->index_listing( $id );

		$web = array_column( wb_listora_prepare_card_data( $id )['card_fields'], 'display_value', 'key' );
		$this->assertSame( 'In Person', $web['format'] );
		$this->assertSame( 'Position Filled', $web['position_filled'], 'A switch names itself, not "1".' );
		$this->assertArrayHasKey( 'web_only', $web );
		$this->assertArrayNotHasKey( 'secret', $web );
		unset( $web['web_only'] );

		$rows = array(
			'card helper' => wb_listora_get_listing_cards( array( $id ) )[ $id ],
			'/search'     => array_column( $this->get( '/search', array( 'type' => self::TYPE ) )['listings'], null, 'id' )[ $id ],
			'/listings'   => array_column( $this->get( '/listings', array( 'per_page' => 100 ) )['listings'], null, 'id' )[ $id ],
		);
		foreach ( $rows as $name => $row ) {
			$this->assertSame( $web, array_column( $row['card_fields'], 'value', 'key' ), $name );
			$this->assertSame( array( 'key', 'label', 'value', 'aria_label' ), array_keys( $row['card_fields'][0] ), $name );
		}
		$salary = array_column( $rows['/search']['card_fields'], null, 'key' )['salary_min'];
		$this->assertSame( 'Salary', $salary['label'] );
		$this->assertStringContainsString( ' to ', $salary['aria_label'] );
	}

	public function test_favorites_carry_the_rows() {
		$member = self::factory()->user->create();
		$id     = $this->listing( array( 'format' => 'hybrid' ) );
		( new WBListora\Search\Search_Indexer() )->index_listing( $id );
		wp_set_current_user( $member );
		$request = new WP_REST_Request( 'POST', '/listora/v1/favorites' );
		$request->set_param( 'listing_id', $id );
		rest_do_request( $request );
		$this->assertSame( 'Hybrid', $this->get( '/favorites' )['favorites'][0]['card_fields'][0]['value'] );
	}

	public function test_detail_rows_are_full_text_with_safe_links() {
		$file = self::factory()->attachment->create_object( 'menu.pdf', 0, array( 'post_mime_type' => 'application/pdf' ) );
		$id   = $this->listing(
			array(
				'price'        => 0,
				'format'       => '',
				'about'        => 'one two three four five six seven',
				'brochure'     => $file,
				'menu_url'     => 'javascript:alert(1)',
				'website'      => 'https://example.com/a?b=1&c=2',
				'seller_phone' => '(212) 555-0100',
				'email'        => 'not an email',
				'secret'       => 'hidden by the type',
				'web_only'     => 'not for the API',
			)
		);
		// Even an editor gets display text only for what the page shows.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$fields = array_column( $this->get( "/listings/$id/detail" )['fields'], null, 'key' );

		$this->assertSame( array( 'price', 'about', 'brochure', 'seller_phone', 'website', 'email' ), array_keys( $fields ) );
		$this->assertSame( 'Free', $fields['price']['value'] );
		$this->assertSame( 'one two three four five six seven', $fields['about']['value'] );
		$this->assertSame( array( 'menu.pdf', wp_get_attachment_url( $file ) ), array( $fields['brochure']['value'], $fields['brochure']['url'] ) );
		$this->assertSame( array( 'example.com', 'https://example.com/a?b=1&c=2' ), array( $fields['website']['value'], $fields['website']['url'] ) );
		$this->assertSame( 'tel:2125550100', $fields['seller_phone']['url'] );
		$this->assertSame( '', $fields['email']['url'] );
		$this->assertSame( 'Details', $fields['price']['group'] );
	}

	public function test_a_plan_limit_removes_a_field_from_all_three() {
		$id = $this->listing( array( 'format' => 'hybrid', 'website' => 'https://example.com' ) );
		add_filter( 'wb_listora_visible_meta', static fn( $values ) => array_diff_key( $values, array( 'format' => 1, 'website' => 1 ) ) );
		$detail = $this->get( "/listings/$id/detail" );
		$this->assertSame( array(), $detail['fields'] );
		$this->assertSame( array(), $detail['actions'] );
		$this->assertSame( array(), wb_listora_api_card_fields( $id ) );
	}

	public function test_actions_are_ordered_typed_and_safe() {
		$id = $this->listing(
			array(
				'booking_url'  => 'https://example.com/book',
				'seller_phone' => '+1 212 555 0100',
				'website'      => 'https://example.com',
				'email'        => 'a@example.com',
			)
		);
		$this->assertSame(
			array(
				array( 'book', 'https://example.com/book', 'external' ),
				array( 'call', 'tel:+12125550100', 'phone' ),
				array( 'website', 'https://example.com', 'external' ),
				array( 'email', 'mailto:a@example.com', 'email' ),
			),
			array_map( static fn( $a ) => array( $a['key'], $a['url'], $a['kind'] ), $this->get( "/listings/$id/detail" )['actions'] )
		);
		$this->assertSame( array(), $this->action_keys( array() ), 'No links, empty list.' );
		foreach ( array( 'javascript:alert(1)', 'data:text/html,x', 'ftp://example.com/x', 'intent://x' ) as $bad ) {
			$this->assertSame( array(), $this->action_keys( array( 'booking_url' => $bad, 'website' => $bad ) ), $bad );
		}
		$this->assertSame( array(), $this->action_keys( array( 'seller_phone' => 'ask me', 'email' => 'nobody' ) ) );
	}

	public function test_a_closed_job_has_no_apply() {
		$apply = array( 'apply_url' => 'https://example.com/apply' );
		$today = wp_date( 'Y-m-d' );
		$this->assertSame( array( 'apply' ), $this->action_keys( $apply ) );
		$this->assertSame( array( 'apply' ), $this->action_keys( $apply + array( 'position_filled' => '0', 'deadline' => $today ) ), 'The deadline day still counts.' );
		$this->assertSame( array(), $this->action_keys( $apply + array( 'position_filled' => '1' ) ) );
		$this->assertSame( array(), $this->action_keys( $apply + array( 'deadline' => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) ) ) );
	}

	public function test_an_event_that_is_over_has_no_tickets() {
		$tickets = array( 'ticket_url' => 'https://example.com/tickets' );
		$at      = static fn( int $seconds ) => wp_date( 'Y-m-d H:i', time() + $seconds );
		$this->assertSame( array( 'tickets' ), $this->action_keys( $tickets ) );
		$this->assertSame( array( 'tickets' ), $this->action_keys( $tickets + array( 'start_date' => $at( -5 * DAY_IN_SECONDS ), 'end_date' => $at( HOUR_IN_SECONDS ) ) ) );
		$this->assertSame( array(), $this->action_keys( $tickets + array( 'end_date' => $at( -HOUR_IN_SECONDS ) ) ) );
		$this->assertSame( array( 'tickets' ), $this->action_keys( $tickets + array( 'start_date' => wp_date( 'Y-m-d' ) . ' 00:00' ) ), 'No end: the start day counts.' );
		$this->assertSame( array(), $this->action_keys( $tickets + array( 'start_date' => $at( -2 * DAY_IN_SECONDS ) ) ) );
		$weekly = array( 'start_date' => $at( -8 * DAY_IN_SECONDS ), 'end_date' => $at( -8 * DAY_IN_SECONDS + 60 ), 'recurrence_type' => 'weekly' );
		$this->assertSame( array( 'tickets' ), $this->action_keys( $tickets + $weekly ), 'A repeating event goes on.' );
		$this->assertSame( array(), $this->action_keys( $tickets + $weekly + array( 'recurrence_end' => wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) ) ) );
	}

	public function test_in_person_is_true_only_when_the_course_says_so() {
		$in_person = fn( array $meta ) => wb_listora_listing_actions( $this->listing( $meta ) )[0]['in_person'];
		$enroll    = array( 'enrollment_url' => 'https://example.com/enroll' );
		$this->assertTrue( $in_person( $enroll + array( 'format' => 'in-person' ) ) );
		$this->assertTrue( $in_person( $enroll + array( 'format' => 'hybrid' ) ) );
		$this->assertFalse( $in_person( $enroll + array( 'format' => 'online' ) ) );
		$this->assertFalse( $in_person( $enroll ) );
		$this->assertFalse( $in_person( array( 'ticket_url' => 'https://example.com/t' ) ) );
	}

	/** Every built-in type: each API row equals the website's own formatter, and its cards match. */
	public function test_built_in_types_match_the_website() {
		$samples = array( 'number' => 12, 'price' => 480, 'date' => '2099-12-01', 'datetime' => '2099-12-01 19:30', 'checkbox' => '1', 'toggle' => '1', 'url' => 'https://example.com/x', 'video' => 'https://example.com/v', 'email' => 'a@example.com', 'phone' => '212 555 0100' );
		$types   = WBListora\Core\Listing_Type_Defaults::get_all();
		$own     = array( 'hotel' => 'book', 'event' => 'tickets', 'job' => null, 'healthcare' => 'appointment', 'education' => 'enroll', 'classified' => 'call' );
		$count   = 0;
		$this->assertCount( 10, $types );
		foreach ( $types as $slug => $definition ) {
			Listing_Type_Registry::instance()->save_type( $slug, $definition );
			$id   = Factories::listing()->create( array( 'type_slug' => $slug ) );
			$type = Listing_Type_Registry::instance()->get( $slug );
			foreach ( $type->get_all_fields() as $field ) {
				$options = $field->get( 'options' );
				$value   = $options ? $options[0]['value'] : ( $samples[ $field->get_type() ] ?? 'Some text' );
				if ( ! in_array( $field->get_type(), array( 'gallery', 'social_links', 'business_hours', 'map_location', 'file' ), true ) ) {
					update_post_meta( $id, '_listora_' . $field->get_key(), 'multiselect' === $field->get_type() ? array( $value ) : $value );
				}
			}
			$meta = Meta_Handler::get_visible_values( $id );
			$this->assertSame( array_column( wb_listora_card_fields( $type, $meta ), 'display_value', 'key' ), array_column( wb_listora_api_card_fields( $id ), 'value', 'key' ), $type->get_slug() );
			if ( array_key_exists( $slug, $own ) ) {
				// The sample job is filled, so it has nothing to do at all.
				$this->assertSame( $own[ $slug ], wb_listora_listing_actions( $id )[0]['key'] ?? null, $slug );
			}
			foreach ( wb_listora_api_detail_fields( $id ) as $row ) {
				if ( '' === $row['url'] && ! in_array( $row['type'], array( 'checkbox', 'toggle' ), true ) ) {
					$this->assertSame( wb_listora_field_display( $type->get_field( $row['key'] ), $meta, $type, true )['value'], $row['value'], $type->get_slug() . ': ' . $row['key'] );
				}
				++$count;
			}
		}
		$this->assertGreaterThan( 20, $count );
	}

	public function test_price_is_the_cards_own_text_or_empty() {
		$price = fn( array $meta ) => wb_listora_get_listing_cards( array( $this->indexed( $meta ) ) );
		$text  = static fn( array $cards ) => reset( $cards )['price'];
		$this->assertSame( wb_listora_format_currency( 895.0 ), $text( $price( array( 'price' => 895 ) ) ) );
		$this->assertSame( 'Free', $text( $price( array( 'price' => 0 ) ) ) );
		$this->assertSame( '', $text( $price( array( 'format' => 'hybrid' ) ) ) );

		$salary = $this->indexed( array( 'salary_min' => 140000, 'salary_max' => 185000 ) );
		$web    = array_column( wb_listora_prepare_card_data( $salary )['card_fields'], 'display_value', 'key' );
		$this->assertStringContainsString( ' – ', $web['salary_min'] );
		$this->assertSame( $web['salary_min'], wb_listora_get_listing_cards( array( $salary ) )[ $salary ]['price'] );

		add_filter( 'wb_listora_visible_meta', static fn( $values ) => array_diff_key( $values, array( 'salary_min' => 1, 'salary_max' => 1 ) ) );
		$this->assertSame( '', wb_listora_get_listing_cards( array( $salary ) )[ $salary ]['price'], 'Hidden by a plan.' );
	}

	public function test_the_owners_switch_hides_the_price() {
		$shown = static fn( bool $on ) => array( array( 'key' => 'price', 'label' => 'Price', 'type' => 'price', 'show_in_card' => true, 'show_in_detail' => $on ) );
		$this->save_type( $shown( true ) );
		$id = $this->indexed( array( 'price' => 895 ) );
		$this->assertNotSame( '', wb_listora_get_listing_cards( array( $id ) )[ $id ]['price'] );
		$this->save_type( $shown( false ) );
		$this->assertSame( '', wb_listora_get_listing_cards( array( $id ) )[ $id ]['price'] );
	}

	private function indexed( array $meta ): int {
		$id = $this->listing( $meta );
		( new WBListora\Search\Search_Indexer() )->index_listing( $id );
		return $id;
	}

	public function test_fifty_cards_cost_no_query_per_card() {
		$ids = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$ids[] = $this->listing( array( 'format' => 'hybrid', 'price' => 10 + $i ) );
		}
		foreach ( $ids as $id ) {
			( new WBListora\Search\Search_Indexer() )->index_listing( $id );
		}
		$cost = static function ( array $some ) {
			wp_cache_flush();
			Listing_Type_Registry::instance()->flush();
			Listing_Type_Registry::instance()->init();
			$before = get_num_queries();
			wb_listora_get_listing_cards( $some );
			return get_num_queries() - $before;
		};
		$cost( $ids ); // Warm anything kept for the whole request.
		$this->assertSame( $cost( array_slice( $ids, 0, 1 ) ), $cost( $ids ) );
	}
}
