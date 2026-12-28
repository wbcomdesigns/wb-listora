<?php
/**
 * Block attributes cannot carry CSS rules into the scoped style tag.
 *
 * @package WBListora\Tests\Integration
 */

namespace WBListora\Tests\Integration;

use WP_UnitTestCase;
use WBListora\Block_CSS;

/**
 * @group listora
 * @group blocks
 */
class BlockCssTest extends WP_UnitTestCase {

	public function test_valid_values_render() {
		$css = Block_CSS::generate(
			'abc123',
			array(
				'padding'      => array(
					'top'    => 10,
					'right'  => '1.5',
					'bottom' => 0,
					'left'   => 'auto',
				),
				'paddingUnit'  => 'rem',
				'boxShadow'    => true,
				'shadowColor'  => 'rgba(0, 0, 0, 0.2)',
			)
		);
		$this->assertStringContainsString( '.listora-block-abc123 {', $css );
		$this->assertStringContainsString( 'padding: 10rem 1.5rem 0rem auto;', $css );
		$this->assertStringContainsString( 'rgba(0, 0, 0, 0.2);', $css );
	}

	public function test_the_editor_preview_says_where_the_map_shows() {
		global $wp;
		$block = '<!-- wp:listora/listing-map /-->';
		$this->assertStringNotContainsString( 'listora-map__preview', do_blocks( $block ) );

		$before                       = $wp->query_vars;
		$wp->query_vars['rest_route'] = '/wp/v2/block-renderer/listora/listing-map';
		$html                         = do_blocks( $block );
		$wp->query_vars               = $before;
		$this->assertStringContainsString( 'listora-map__preview', $html );
	}

	public function test_injected_rules_are_dropped() {
		$css = Block_CSS::generate(
			'x{} body{display:none} .y',
			array(
				'margin'      => array(
					'top'    => '0;} body{display:none',
					'right'  => 1,
					'bottom' => 1,
					'left'   => 1,
				),
				'padding'     => array(
					'top'    => 1,
					'right'  => 1,
					'bottom' => 1,
					'left'   => 1,
				),
				'paddingUnit' => 'px;} body{display:none',
				'boxShadow'   => true,
				'shadowColor' => 'red;} body{background:url(https://evil.example/p.gif)',
			)
		);
		$this->assertStringNotContainsString( 'display:none', $css );
		$this->assertStringNotContainsString( 'url(', $css );
		$this->assertStringContainsString( '.listora-block-xbodydisplaynoney {', $css );
		$this->assertStringContainsString( 'padding: 1px 1px 1px 1px;', $css );
		$this->assertStringContainsString( 'rgba(0,0,0,0.12);', $css, 'An invalid colour falls back to the default shadow.' );
		$this->assertStringNotContainsString( 'margin', $css, 'A side that is not a length drops the declaration.' );
	}

	public function test_css_length_keeps_one_length_only() {
		$this->assertSame( '300px', Block_CSS::css_length( '300px', '450px' ) );
		$this->assertSame( '60vh', Block_CSS::css_length( ' 60vh ', '450px' ) );
		$this->assertSame( '400px', Block_CSS::css_length( 400, '450px' ) );
		$this->assertSame( '450px', Block_CSS::css_length( '300px;position:fixed;inset:0;background:url(https://evil.example/p.gif)', '450px' ) );
		$this->assertSame( '450px', Block_CSS::css_length( 'calc(100vh - 10px)', '450px' ) );
		$this->assertSame( '450px', Block_CSS::css_length( '', '450px' ) );
	}

	public function test_map_block_height_cannot_add_declarations() {
		$html = render_block(
			array(
				'blockName'    => 'listora/listing-map',
				'attrs'        => array( 'height' => '300px;position:fixed;inset:0;background:url(https://evil.example/p.gif)' ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$this->assertStringContainsString( 'style="height: 450px;"', $html );
		$this->assertStringNotContainsString( 'position:fixed', $html );
	}

	/** Left-to-right and right-to-left stylesheets, as served. */
	public function test_the_listing_page_map_stays_below_a_sticky_header() {
		foreach ( array( 'style', 'style-rtl', 'style.layer', 'style-rtl.layer' ) as $file ) {
			$this->assertMatchesRegularExpression( '/^\s*\.listora-detail__map-embed \{[^}]*isolation: isolate;/m', (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . "blocks/listing-detail/{$file}.css" ) );
		}
	}

	public function test_the_setup_progress_bar_uses_its_percentage() {
		foreach ( array( 'dashboard', 'dashboard-rtl' ) as $file ) {
			$this->assertMatchesRegularExpression( '/__progress-fill \{[^}]*width: var\(--listora-progress, 0%\);/', (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . "assets/css/admin/{$file}.css" ) );
		}
	}

	/** A pressed .listora-btn replaces `transform`, so a transform cannot centre one. */
	public function test_the_search_this_area_button_is_not_centred_by_a_transform() {
		foreach ( array( 'style', 'style-rtl', 'style.layer', 'style-rtl.layer' ) as $file ) {
			preg_match( '/^\s*\.listora-map__search-area-btn \{([^}]*)\}/m', (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . "blocks/listing-map/{$file}.css" ), $rule );
			$this->assertStringContainsString( 'margin-inline: auto', $rule[1] );
			$this->assertStringNotContainsString( 'transform:', $rule[1] );
		}
	}

	/** The Near me icon lies over the Location field's outline, so it has no background or border. */
	public function test_nothing_paints_the_near_me_button_solid() {
		$this->assertStringNotContainsString( 'listora-search__near-me', (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . 'assets/css/listora-components.css' ) );
	}

	/** Google, Kakao, Naver and AMap style what they draw; only the listing card inside it is ours. */
	public function test_the_isolation_reset_skips_what_a_map_provider_draws() {
		foreach ( array( 'listora-isolation', 'listora-isolation-rtl' ) as $file ) {
			$css = (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . "assets/css/{$file}.css" );
			$this->assertSame( 3, substr_count( $css, ':not(:where([data-listora-sdk-map] *:not(.listora-map__popup, .listora-map__popup *)))' ) );
		}
	}

	/** A map provider's popup stays white in dark mode, so our card inside it keeps dark text. */
	public function test_a_provider_popup_keeps_dark_text_in_dark_mode() {
		$css = (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . 'blocks/listing-map/style.css' );
		$this->assertMatchesRegularExpression( '/\[data-listora-sdk-map\] \.listora-map__popup \{[^}]*--listora-text-l-max: 0\.48/', $css );
		$this->assertMatchesRegularExpression( '/\[data-listora-sdk-map\] \{\s*color-scheme: light/', (string) file_get_contents( WB_LISTORA_PLUGIN_DIR . 'assets/css/listora-components.css' ) );
	}
}
