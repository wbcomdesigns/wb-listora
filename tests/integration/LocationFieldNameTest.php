<?php
/**
 * The search bar shows a location's name, not the slug the URL carries.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class LocationFieldNameTest extends WP_UnitTestCase {

	private function field_value( string $location ): string {
		$_GET = array( 'listora_location' => $location );
		$html = render_block( array( 'blockName' => 'listora/listing-search', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
		$_GET = array();
		preg_match( '/id="[^"]*location"[^>]*?\svalue="([^"]*)"/s', $html, $m );
		return html_entity_decode( $m[1] ?? '', ENT_QUOTES );
	}

	public function test_a_location_slug_shows_as_its_name() {
		self::factory()->term->create( array( 'taxonomy' => 'listora_listing_location', 'name' => 'United States', 'slug' => 'united-states' ) );
		$this->assertSame( 'United States', $this->field_value( 'united-states' ) );
	}

	public function test_free_text_stays_as_typed() {
		$this->assertSame( 'Somewhere else', $this->field_value( 'Somewhere else' ) );
	}

	public function test_the_slug_stays_when_the_name_finds_another_term() {
		// Two "Springfield"s: the second's name would search as the first.
		self::factory()->term->create( array( 'taxonomy' => 'listora_listing_location', 'name' => 'Springfield', 'slug' => 'springfield' ) );
		self::factory()->term->create( array( 'taxonomy' => 'listora_listing_location', 'name' => 'Springfield', 'slug' => 'springfield-il' ) );
		$this->assertSame( 'springfield-il', $this->field_value( 'springfield-il' ) );
		$this->assertSame( 'Springfield', $this->field_value( 'springfield' ) );
	}
}
