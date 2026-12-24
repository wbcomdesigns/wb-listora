<?php
/**
 * Text a member types between "<" and a later ">" is kept, and never runs.
 *
 * @package WBListora\Tests
 */

/**
 * @group listora
 */
class TypedLessThanTest extends WP_UnitTestCase {

	private const TYPED = 'if a<b and c>d, 5<6 & 7>6 <b>x</b> <script>alert(1)</script> <img src=x onerror=alert(1)>';

	private function send( string $method, string $route, array $params ) {
		do_action( 'rest_api_init' );
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	private function listing( array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_type'   => 'listora_listing',
				'post_status' => 'publish',
				'post_author' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
			)
		);
	}

	public function test_plain_text_is_kept_and_stable() {
		foreach ( array( 'wb_listora_clean_line', 'wb_listora_clean_text' ) as $clean ) {
			$stored = $clean( self::TYPED );
			$this->assertStringNotContainsString( '<', $stored );
			$this->assertSame( self::TYPED, wb_listora_decode_text( $stored ) );
			$this->assertSame( $stored, $clean( $stored ), 'Text the app encoded is not encoded again.' );
			$this->assertSame( $stored, $clean( wb_listora_decode_text( $stored ) ), 'A second save changes nothing.' );
			$this->assertSame( '', $clean( array( 'x' ) ) );
		}
		$this->assertSame( "a&lt;b\nline two", wb_listora_clean_text( "a<b\nline two" ) );
		$this->assertSame( '&amp;lt;', wb_listora_clean_line( '&amp;lt;' ) );
	}

	public function test_description_keeps_text_and_formatting() {
		$this->assertSame( 'Waited if a&lt;b then left. More', wb_listora_clean_html( 'Waited if a<b then left. More' ) );
		$this->assertSame( 'a&lt;b and c>d', str_replace( '&gt;', '>', wb_listora_clean_html( 'a<b and c>d' ) ) );
		$kept = "<!-- wp:paragraph -->\n<p class=\"x\">Hi <strong>all</strong><br><a href=\"https://example.org/?a=1\">link</a></p>\n<!-- /wp:paragraph -->";
		$this->assertSame( $kept, wb_listora_clean_html( $kept ) );
		foreach ( array( '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '<a href="javascript:alert(1)">x</a>', '<p onclick="alert(1)">x</p>', '<<b>script>alert(1)</script>', '<b x="<script>">' ) as $bad ) {
			$html = wb_listora_clean_html( $bad );
			$this->assertSame( wp_kses_post( $html ), $html );
			$this->assertDoesNotMatchRegularExpression( '~<script|<[^>]+\son\w+\s*=|="javascript:~i', $html );
		}
		$this->assertNotSame( '', wb_listora_clean_html( '<p ' . str_repeat( 'a=b ', 50000 ) ), 'Long broken markup does not lose the text.' );
	}

	public function test_review_reply_report_and_bio_routes() {
		$listing = $this->listing();
		$owner   = (int) get_post( $listing )->post_author;
		$member  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member );
		$answer = $this->send( 'POST', '/listora/v1/listings/' . $listing . '/reviews', array( 'overall_rating' => 4, 'title' => self::TYPED, 'content' => self::TYPED . ' and more words here' ) );
		$this->assertSame( 201, $answer->get_status(), wp_json_encode( $answer->get_data() ) );

		global $wpdb;
		$table = $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . 'reviews';
		$row   = $wpdb->get_row( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB
		$this->assertSame( self::TYPED, wb_listora_decode_text( $row['title'] ) );
		$this->assertSame( self::TYPED . ' and more words here', wb_listora_decode_text( $row['content'] ) );
		$this->assertStringNotContainsString( '<', $row['title'] . $row['content'] );

		$refused = $this->send( 'POST', '/listora/v1/listings/' . $listing . '/reviews', array( 'overall_rating' => 4, 'title' => array( 'x' ), 'content' => 'Enough words for a review here' ) );
		$this->assertSame( 400, $refused->get_status() );

		$this->send( 'PUT', '/listora/v1/dashboard/profile', array( 'description' => self::TYPED ) );
		$this->assertSame( self::TYPED, wb_listora_decode_text( get_user_meta( $member, 'description', true ) ) );

		wp_set_current_user( $owner );
		$wpdb->update( $table, array( 'status' => 'approved' ), array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB
		$reply = $this->send( 'POST', '/listora/v1/reviews/' . $row['id'] . '/reply', array( 'content' => self::TYPED ) );
		$this->assertSame( 200, $reply->get_status(), wp_json_encode( $reply->get_data() ) );
		$this->assertSame( self::TYPED, wb_listora_decode_text( $wpdb->get_var( $wpdb->prepare( "SELECT owner_reply FROM {$table} WHERE id = %d", $row['id'] ) ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_listing_edit_excerpt_and_schema() {
		$id = $this->listing( array( 'post_title' => 'Old', 'post_content' => 'Old text', 'post_excerpt' => '' ) );
		wp_set_current_user( (int) get_post( $id )->post_author );
		$text = 'Open if a<b then closed. Ask us for more';
		$this->send( 'PUT', '/listora/v1/submit/' . $id, array( 'id' => $id, 'title' => 'Rooms a<b and c>d', 'description' => $text ) );

		$post = get_post( $id );
		$this->assertSame( 'Rooms a<b and c>d', wb_listora_decode_text( $post->post_title ) );
		$this->assertStringNotContainsString( '<', $post->post_title );
		$this->assertSame( $text, wb_listora_description_for_textarea( $post->post_content ) );

		$this->send( 'PUT', '/listora/v1/submit/' . $id, array( 'id' => $id, 'title' => 'Rooms a<b and c>d', 'description' => $text ) );
		$this->assertSame( $post->post_content, get_post( $id )->post_content, 'Saving the form unchanged stores the same text.' );

		$data = $this->send( 'GET', '/listora/v1/listings/' . $id . '/detail', array() )->get_data();
		$this->assertStringContainsString( $text, $data['excerpt'] );
	}

	public function test_search_finds_the_typed_word() {
		$this->assertSame( 'alpha&lt;b>bold', wb_listora_clean_line( 'alpha<b>bold' ) );
		$id = $this->listing( array( 'post_title' => 'zebrafish&lt;bravo cafe', 'post_author' => 0 ) );
		( new \WBListora\Search\Search_Indexer() )->index_listing( $id, get_post( $id ) );
		$this->commit_transaction(); // FULLTEXT sees committed rows only.
		$ids = array_column( $this->send( 'GET', '/listora/v1/search', array( 'keyword' => 'zebrafish<bravo' ) )->get_data()['listings'] ?? array(), 'id' );
		wp_delete_post( $id, true );
		$this->commit_transaction();
		$this->assertContains( $id, $ids );

		$expr = ( new ReflectionMethod( \WBListora\Search\Search_Engine::class, 'build_boolean_keyword' ) )->invoke( null, 'alpha&lt;bravo' );
		$this->assertStringContainsString( '+alpha* +bravo*', $expr );
	}
}
