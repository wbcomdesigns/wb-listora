<?php
/**
 * Cursor lists, imported galleries, hidden setting keys and ability flags (2.3.0).
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class ListingFixes221Test extends WP_UnitTestCase {

	private function rest( string $method, string $route, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/listora/v1' . $route );
		'GET' === $method ? $request->set_query_params( $params ) : $request->set_body_params( $params );
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_cursor_list_uses_the_same_filters_and_total() {
		$ann = self::factory()->user->create();
		$ids = self::factory()->post->create_many( 5, array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => $ann, 'post_title' => 'Lamp' ) );
		self::factory()->post->create_many( 3, array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => self::factory()->user->create(), 'post_title' => 'Chair' ) );

		foreach ( array( array( 'author' => $ann ), array( 'search' => 'Lamp' ) ) as $filter ) {
			$cursor = 0;
			$got    = array();
			do {
				$page = $this->rest( 'GET', '/listings', $filter + array( 'per_page' => 2, 'cursor' => $cursor ) )->get_data();
				$this->assertSame( array( 5, 3 ), array( $page['total'], $page['pages'] ) );
				$got    = array_merge( $got, wp_list_pluck( $page['listings'], 'id' ) );
				$cursor = $page['next_cursor'];
			} while ( $page['has_more'] );
			$this->assertNull( $cursor );
			$this->assertSame( array_reverse( $ids ), $got );
			$this->assertSame( 5, $this->rest( 'GET', '/listings', $filter )->get_data()['total'] );
		}

		$none = $this->rest( 'GET', '/listings', array( 'search' => 'zzqq', 'cursor' => 0 ) )->get_data();
		$this->assertSame( array( array(), 0, false ), array( $none['listings'], $none['total'], $none['has_more'] ) );
		$this->assertSame( 400, $this->rest( 'GET', '/listings', array( 'status' => 'draft', 'cursor' => 0 ) )->get_status(), 'A visitor cannot ask for drafts.' );
		$this->assertSame( 8, $this->rest( 'GET', '/listings' )->get_data()['total'], 'The cursor leaves nothing behind.' );
	}

	public function test_an_imported_gallery_keeps_pictures_only() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$text  = self::factory()->attachment->create( array( 'post_mime_type' => 'text/plain' ) );
		$get   = static function ( $pre, $args, $url ) {
			if ( ! str_starts_with( $url, 'https://example.org/' ) ) {
				return $pre;
			}
			$ok = str_contains( $url, 'good' );
			$ok && copy( DIR_TESTDATA . '/images/canola.jpg', $args['filename'] );
			return array( 'headers' => array(), 'body' => '', 'cookies' => array(), 'filename' => $args['filename'], 'response' => array( 'code' => $ok ? 200 : 404, 'message' => '' ) );
		};
		add_filter( 'pre_http_request', $get, 10, 3 );

		$list = array( $image, $text, wp_get_attachment_url( $image ), 'https://example.org/good.jpg', 'https://example.org/gone.jpg' );
		$file = wp_tempnam( 'g.json' );
		file_put_contents( $file, wp_json_encode( array( array( 'title' => 'Json Cafe', 'gallery' => $list ) ) ) );
		$json = \WBListora\ImportExport\JSON_Importer::import( $file, 'restaurant' );
		file_put_contents( $file, wp_json_encode( array( 'type' => 'Feature', 'geometry' => null, 'properties' => array( 'title' => 'Geo Cafe', 'gallery' => $list ) ) ) );
		$geo = \WBListora\ImportExport\GeoJSON_Importer::import( $file, 'restaurant' );

		foreach ( array( 'Json Cafe' => $json, 'Geo Cafe' => $geo ) as $title => $stats ) {
			$id      = get_posts( array( 'post_type' => 'listora_listing', 'post_status' => 'any', 'title' => $title, 'fields' => 'ids' ) )[0];
			$gallery = get_post_meta( $id, '_listora_gallery', true );
			$this->assertCount( 2, $gallery, 'The same picture twice counts once.' );
			$this->assertSame( $image, $gallery[0] );
			$this->assertStringContainsString( $text . ', https://example.org/gone.jpg', implode( ' ', $stats['messages'] ) );
			$this->assertSame( array( '777' ), wb_listora_import_gallery( $id, '777' ) );
			$this->assertSame( $gallery, get_post_meta( $id, '_listora_gallery', true ), 'Nothing usable: the saved gallery stays.' );
		}
	}

	public function test_setting_keys_are_hidden_and_a_hidden_key_changes_nothing() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_role( 'administrator' )->add_cap( 'manage_listora_settings' );
		wp_set_current_user( $admin );
		update_option( 'wb_listora_settings', array( 'captcha_secret_key' => 'real-secret' ) + (array) get_option( 'wb_listora_settings', array() ) );

		$read = $this->rest( 'GET', '/settings' );
		$this->assertStringNotContainsString( 'real-secret', (string) wp_json_encode( $read->get_data() ) );
		$hidden = $read->get_data()['captcha_secret_key'];
		$this->assertNotEmpty( $hidden );

		$this->assertSame( 200, $this->rest( 'PUT', '/settings', array( 'captcha_secret_key' => $hidden, 'per_page' => 21 ) )->get_status() );
		$saved = get_option( 'wb_listora_settings' );
		$this->assertSame( array( 'real-secret', 21 ), array( $saved['captcha_secret_key'], (int) $saved['per_page'] ) );

		$import = new WP_REST_Request( 'POST', '/listora/v1/settings/import' );
		$import->set_header( 'content-type', 'application/json' );
		$import->set_body( wp_json_encode( array( 'settings' => array( 'captcha_secret_key' => $hidden, 'per_page' => 22 ) ) ) );
		$this->assertStringNotContainsString( 'real-secret', (string) wp_json_encode( rest_get_server()->dispatch( $import )->get_data() ) );
		$saved = get_option( 'wb_listora_settings' );
		$this->assertSame( array( 'real-secret', 22 ), array( $saved['captcha_secret_key'], (int) $saved['per_page'] ) );

		$this->rest( 'PUT', '/settings', array( 'captcha_secret_key' => 'new-secret' ) );
		$this->assertSame( 'new-secret', get_option( 'wb_listora_settings' )['captcha_secret_key'] );
	}

	public function test_every_ability_row_has_its_label_and_four_flags() {
		$old  = static fn( $rows ) => $rows + array( 'old-shape' => array( 'POST', '/search', 'Old', 'destroy' ) );
		$rows = \WBListora\Core\Abilities::definitions();
		foreach ( $rows as $name => $row ) {
			$this->assertContains( count( $row ), array( 9, 10 ), $name ); // The tenth part says how a list is shortened.
			$this->assertNotEmpty( $row[3], $name );
			$this->assertSame( array(), array_filter( array_slice( $row, 4, 4 ), static fn( $flag ) => ! is_bool( $flag ) ), $name );
			$this->assertFalse( $row[4] && $row[5], $name );
			$this->assertTrue( 'GET' !== $row[0] || $row[4], $name );
		}
		foreach ( array( 'unblock-member', 'remove-favorite', 'remove-space-listing', 'reinstate-member' ) as $name ) {
			$this->assertFalse( $rows[ $name ][5], $name );
		}
		$this->assertTrue( $rows['update-review'][5] && ! $rows['update-settings'][5] && $rows['contact-listing-owner'][7] );
		add_filter( 'wb_listora_abilities', $old );
		$this->assertCount( 4, \WBListora\Core\Abilities::definitions()['old-shape'] );
	}
}
