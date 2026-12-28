<?php
/**
 * What the admin screens do, asked for by an administrator's AI tool.
 *
 * @group listora
 */
class AdminActionsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
	}

	/** @param array<string, mixed> $input */
	private function ask( string $name, array $input = array() ) {
		$answer = wp_get_ability( 'listora/' . $name )->execute( $input ? $input : null );
		return is_wp_error( $answer ) ? $answer : json_decode( (string) wp_json_encode( $answer ), true );
	}

	private function listing( string $status = 'publish', string $title = 'Cafe' ): int {
		return self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => $status, 'post_title' => $title ) );
	}

	public function test_terms() {
		$term = $this->ask( 'create-term', array( 'taxonomy' => 'category', 'name' => 'Food & a<b', 'icon' => 'utensils', 'color' => '#0f766e' ) );
		$this->assertNotWPError( $term );
		$this->assertSame( array( 'Food & a<b', 'utensils', '#0f766e', 0 ), array( $term['name'], $term['icon'], $term['color'], $term['image'] ) );

		$changed = $this->ask( 'update-term', array( 'taxonomy' => 'category', 'id' => $term['id'], 'description' => 'All food', 'confirm' => true ) );
		$this->assertSame( array( 'Food & a<b', 'utensils', '#0f766e', 'All food' ), array( $changed['name'], $changed['icon'], $changed['color'], $changed['description'] ) );
		$this->assertSame( '', $this->ask( 'update-term', array( 'taxonomy' => 'category', 'id' => $term['id'], 'icon' => '', 'confirm' => true ) )['icon'] );

		$this->assertSame( 1, $this->ask( 'list-terms', array( 'taxonomy' => 'category', 'search' => 'Food' ) )['total'] );
		$this->assertWPError( $this->ask( 'create-term', array( 'taxonomy' => 'tag', 'name' => 'New', 'icon' => 'star' ) ) );
		$this->assertFalse( (bool) term_exists( 'New', 'listora_listing_tag' ) );
		$this->assertWPError( $this->ask( 'delete-term', array( 'taxonomy' => 'location', 'id' => $term['id'], 'confirm' => true ) ), 'the id is of a category' );
		$this->assertWPError( $this->ask( 'delete-term', array( 'taxonomy' => 'category', 'id' => $term['id'] ) ), 'no confirm' );
		$this->assertSame( array( 'deleted' => true ), $this->ask( 'delete-term', array( 'taxonomy' => 'category', 'id' => $term['id'], 'confirm' => true ) ) );
	}

	public function test_the_no_menu_answer_fits_the_theme() {
		set_theme_mod( 'nav_menu_locations', array() );
		add_theme_support( 'menus' );
		$classic = $this->ask( 'add-pages-to-menu' );
		$this->assertSame( 'listora_no_menu', $classic->get_error_code() );
		$this->assertStringContainsString( 'Appearance, Menus', $classic->get_error_message() );
		$this->assertStringNotContainsStringIgnoringCase( 'site editor', $classic->get_error_message() );

		ob_start();
		\WBListora\Admin\Menu_Prompt::render_offer( array( 1 => 'Directory' ), 'settings' );
		$this->assertStringContainsString( esc_html( $classic->get_error_message() ), (string) ob_get_clean(), 'The setup screen says the same.' );

		register_theme_directory( DIR_TESTDATA . '/themedir1' );
		switch_theme( 'block-theme' );
		_remove_theme_support( 'menus' );
		$this->assertStringContainsString( 'Site Editor', $this->ask( 'add-pages-to-menu' )->get_error_message() );
	}

	public function test_listing_actions() {
		$id = $this->listing();
		$this->assertWPError( $this->ask( 'restore-listing', array( 'id' => $id ) ) );
		wp_trash_post( $id );
		$this->assertSame( 'draft', $this->ask( 'restore-listing', array( 'id' => $id ) )['status'] );

		$owner = self::factory()->user->create();
		$this->assertSame( $owner, $this->ask( 'set-listing-author', array( 'id' => $id, 'user_id' => $owner, 'confirm' => true ) )['user_id'] );
		$this->assertWPError( $this->ask( 'set-listing-author', array( 'id' => $id, 'user_id' => 999999, 'confirm' => true ) ) );
		$this->assertSame( $owner, (int) get_post_field( 'post_author', $id ) );

		$this->assertWPError( $this->ask( 'verify-listing-email', array( 'id' => $id, 'confirm' => true ) ), 'not waiting' );
		$waiting = $this->listing( 'pending_verification' );
		$this->assertContains( $this->ask( 'verify-listing-email', array( 'id' => $waiting, 'confirm' => true ) )['status'], array( 'pending', 'publish' ) );

		$before = did_action( 'wb_listora_listing_expiring' );
		$this->assertWPError( $this->ask( 'send-renewal-reminder', array( 'ids' => array( $id, 999999 ), 'confirm' => true ) ) );
		$this->assertSame( $before, did_action( 'wb_listora_listing_expiring' ), 'one wrong id stops all' );
		$this->assertSame( array( 'reminded' => 1 ), $this->ask( 'send-renewal-reminder', array( 'ids' => array( $id ), 'confirm' => true ) ) );
	}

	public function test_email_texts_and_log() {
		$this->ask( 'update-email-template', array( 'event' => 'lead_received', 'subject' => 'Hello', 'confirm' => true ) );
		$both = $this->ask( 'update-email-template', array( 'event' => 'lead_received', 'body' => '<p onclick="x">Text</p>', 'confirm' => true ) );
		$this->assertSame( array( 'Hello', '<p>Text</p>', true ), array( $both['subject'], $both['body'], $both['customized'] ) );
		$this->assertFalse( $this->ask( 'reset-email-template', array( 'event' => 'lead_received', 'confirm' => true ) )['customized'] );
		$this->assertWPError( $this->ask( 'update-email-template', array( 'event' => 'lead_recieved', 'subject' => 'x', 'confirm' => true ) ) );

		$this->assertWPError( $this->ask( 'resend-notification', array( 'id' => 999999, 'confirm' => true ) ) );
		\WBListora\Workflow\Email_Log::insert( array( 'event_key' => 'lead_received', 'recipient' => 'a@example.org', 'subject' => 'Hi', 'body' => 'Text', 'headers' => '', 'success' => true, 'error' => '' ) );
		$row = \WBListora\Workflow\Email_Log::query( array( 'limit' => 1 ) )['rows'][0];
		$this->assertSame( 'a@example.org', $this->ask( 'resend-notification', array( 'id' => (int) $row['id'], 'confirm' => true ) )['recipient'] );
	}

	public function test_settings_backup_never_shows_a_key() {
		$settings = (array) get_option( 'wb_listora_settings', array() );
		update_option( 'wb_listora_settings', array( 'captcha_secret_key' => 'real-key' ) + $settings );
		$export = $this->ask( 'export-settings' );
		$this->assertStringNotContainsString( 'real-key', (string) wp_json_encode( $export ) );
		$this->assertSame( 'real-key', rest_do_request( '/listora/v1/settings/export' )->get_data()['settings']['captcha_secret_key'], 'the owner\'s own file' );

		$export['settings']['per_page'] = 33;
		$this->assertNotWPError( $this->ask( 'import-settings', array( 'settings' => $export['settings'], 'confirm' => true ) ) );
		$saved = get_option( 'wb_listora_settings' );
		$this->assertSame( array( 33, 'real-key' ), array( (int) $saved['per_page'], $saved['captcha_secret_key'] ) );
	}

	public function test_keeping_messages_shorter_needs_confirm() {
		$set = fn( string $months, bool $confirm ) => $this->ask( 'update-settings', array( 'settings' => array( 'leads_retention_months' => $months ), 'confirm' => $confirm ) );
		$this->assertNotWPError( $set( '24', false ) );
		$this->assertWPError( $set( '3', false ) );
		$this->assertSame( 24, \WBListora\Core\Leads::retention_months() );
		$this->assertNotWPError( $set( '3', true ) );
		$this->assertSame( 3, \WBListora\Core\Leads::retention_months() );
		$this->assertWPError( $set( '5', true ) );
	}

	public function test_export_and_import() {
		$type = 'education';
		\WBListora\Core\Listing_Type_Registry::instance()->install_default( $type );
		$csv  = array( 'format' => 'csv', 'content' => "Name,About\nBar a<b,Good\n", 'type_slug' => $type, 'mapping' => array( '0' => 'title', '1' => 'description' ), 'confirm' => true );
		$dry = $this->ask( 'import-listings', array( 'dry_run' => true ) + $csv );
		$this->assertNotWPError( $dry );
		$this->assertSame( 1, $dry['imported'] );
		$this->assertSame( 0, $this->ask( 'export-listings', array( 'status' => 'any' ) )['total'], 'a dry run adds nothing' );
		$this->assertWPError( $this->ask( 'import-listings', array( 'mapping' => array( '0' => 'titel' ) ) + $csv ) );
		$this->assertSame( 1, $this->ask( 'import-listings', $csv )['imported'] );

		$first = $this->ask( 'export-listings', array( 'status' => 'any' ) );
		$this->assertSame( array( 1, 1, 'Title', 'Bar a<b' ), array( $first['total'], count( $first['rows'] ), $first['columns'][1], $first['rows'][0][1] ) );
		$this->assertSame( count( $first['columns'] ), count( $first['rows'][0] ) );
		$second = $this->ask( 'export-listings', array( 'status' => 'any', 'page' => 2 ) );
		$this->assertArrayNotHasKey( 'columns', $second );
		$this->assertSame( array(), $second['rows'] );
	}

	public function test_a_title_is_kept_as_typed() {
		foreach ( array( true, false ) as $trusted ) {
			$filter = static fn( $caps, $cap ) => 'unfiltered_html' === $cap ? array( $trusted ? 'exist' : 'do_not_allow' ) : $caps;
			add_filter( 'map_meta_cap', $filter, 10, 2 );
			kses_init();
			$id = $this->listing( 'publish', 'Cafe a<b "x" <i>y</i>' );
			remove_filter( 'map_meta_cap', $filter );
			kses_init();
			$this->assertSame( 'Cafe a&lt;b "x" &lt;i>y&lt;/i>', str_replace( '&gt;', '>', get_post( $id )->post_title ), $trusted ? 'trusted' : 'not trusted' );
		}
	}

	public function test_sources_and_index() {
		$this->assertContains( false, array_column( $this->ask( 'list-migrations' )['sources'], 'found' ) );
		$this->assertWPError( $this->ask( 'run-migration', array( 'source' => 'nothing', 'confirm' => true ) ) );
		$this->assertSame( array( 'scheduled' => true ), $this->ask( 'reindex-search' ) );
		$page = array_key_first( \WBListora\Core\Page_Registry::all() );
		$this->assertGreaterThan( 0, $this->ask( 'create-page', array( 'page' => $page ) )['id'] );
		$this->assertWPError( $this->ask( 'create-page', array( 'page' => $page ) ), 'exists already' );
	}

	public function test_a_list_is_short_and_says_where_the_rest_is() {
		foreach ( range( 1, 12 ) as $n ) {
			self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_title' => "Tea & cake $n", 'post_excerpt' => str_repeat( 'é', 300 ) ) );
		}
		$list = $this->ask( 'list-listings', array( 'search' => 'Tea & cake' ) );
		$this->assertSame( array( 10, 12, true ), array( count( $list['listings'] ), $list['total'], $list['has_more'] ) );
		$this->assertStringEndsWith( 'edit.php?post_type=listora_listing&s=Tea%20%26%20cake', $list['more_url'] );
		$row = $list['listings'][0];
		$this->assertStringStartsWith( 'Tea & cake', $row['title'] );
		$this->assertSame( str_repeat( 'é', 200 ) . '…', $row['excerpt'] );
		$this->assertArrayNotHasKey( 'content', $row );
		$this->assertCount( 12, $this->ask( 'list-listings', array( 'search' => 'Tea & cake', 'per_page' => 20 ) )['listings'] );
		$this->assertArrayHasKey( 'content', rest_do_request( '/listora/v1/listings' )->get_data()[0] ?? rest_do_request( '/listora/v1/listings' )->get_data()['listings'][0], 'the app keeps the full rows' );
		$this->assertFalse( $this->ask( 'list-leads' )['has_more'] );
	}

	public function test_old_versions_are_safe_after_a_change_of_author() {
		$member = self::factory()->user->create();
		foreach ( array( 'ability', 'removed' ) as $way ) {
			$id  = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => $member, 'post_content' => 'Plain' ) );
			$old = self::factory()->post->create( array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $id, 'post_author' => $member, 'post_content' => 'Hi [gallery]' ) );
			if ( 'ability' === $way ) {
				$this->ask( 'set-listing-author', array( 'id' => $id, 'user_id' => get_current_user_id(), 'confirm' => true ) );
			} else {
				do_action( 'delete_user', $member, get_current_user_id(), get_userdata( $member ) );
			}
			$this->assertStringNotContainsString( '[gallery]', get_post( $old )->post_content, $way );
		}
	}

	public function test_taking_the_captcha_away_needs_confirm() {
		update_option( 'wb_listora_settings', array( 'captcha_site_key' => 'abc' ) + (array) get_option( 'wb_listora_settings', array() ) );
		$this->assertWPError( $this->ask( 'update-settings', array( 'settings' => array( 'captcha_site_key' => '' ) ) ) );
	}
}
