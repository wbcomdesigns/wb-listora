<?php
/**
 * A GET form drops the query of its action, so on plain permalinks it must carry the page itself.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class GetFormPageTest extends WP_UnitTestCase {

	public function test_the_page_and_other_args_become_hidden_fields() {
		ob_start();
		wb_listora_url_query_fields( 'http://example.org/?page_id=6&lang=de&a%5B0%5D=x%22y' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="page_id" value="6"', $html );
		$this->assertStringContainsString( 'name="lang" value="de"', $html );
		$this->assertStringContainsString( 'name="a[0]" value="x&quot;y"', $html );
	}

	public function test_a_pretty_address_adds_nothing() {
		$this->expectOutputString( '' );
		wb_listora_url_query_fields( 'http://example.org/dashboard/' );
	}

	/** Every front-end GET form carries its page. */
	public function test_every_front_end_get_form_carries_its_page() {
		$forms = 0;
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WB_LISTORA_PLUGIN_DIR . 'templates' ) );
		foreach ( $files as $file ) {
			$code = 'php' === $file->getExtension() ? (string) file_get_contents( $file->getPathname() ) : '';
			if ( preg_match( '/<form[^>]*method="get"/', str_replace( '?>', '', $code ) ) ) {
				++$forms;
				$this->assertStringContainsString( 'wb_listora_url_query_fields(', $code, $file->getFilename() );
			}
		}
		$this->assertSame( 2, $forms );
	}
}
