<?php
/**
 * Every account deletion clears what the personal-data eraser clears.
 *
 * An admin or WP-CLI deletion once purged member blocks only, so the
 * member's favorites, claims, reviews and billing details outlived the
 * account. A row is planted in every table the eraser covers; deleting the
 * user queues Account_Deletion's job, and once it has run no row is keyed to
 * that member.
 *
 * @package WBListora\Tests\Integration
 * @group   listora
 * @group   privacy
 */

namespace WBListora\Tests\Integration;

use WP_UnitTestCase;

/**
 * @group listora
 * @group privacy
 */
class AccountDeletionErasureTest extends WP_UnitTestCase {

	/**
	 * Tables the eraser deletes or anonymises, matched on user_id.
	 */
	private const USER_TABLES = array( 'reviews', 'favorites', 'claims' );

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $name;
	}

	private function count_for( string $name, int $user_id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table list.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table( $name )} WHERE user_id = %d", $user_id ) );
	}

	public function test_an_admin_deletion_leaves_no_row_in_any_erased_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$member  = self::factory()->user->create( array( 'user_email' => 'erase-parity@example.test' ) );
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_author' => self::factory()->user->create() ) );

		$this->assertNotFalse( $wpdb->insert( $this->table( 'reviews' ), array( 'listing_id' => $listing, 'user_id' => $member, 'content' => 'Mine', 'overall_rating' => 4 ) ) );
		$this->assertNotFalse( $wpdb->insert( $this->table( 'favorites' ), array( 'listing_id' => $listing, 'user_id' => $member ) ) );
		$this->assertNotFalse( $wpdb->insert( $this->table( 'claims' ), array( 'listing_id' => $listing, 'user_id' => $member, 'proof_text' => 'My ID' ) ) );
		$this->assertNotFalse( $wpdb->insert( $this->table( 'payments' ), array( 'user_id' => $member, 'billing_name' => 'Pat Member', 'billing_email' => 'erase-parity@example.test' ) ) );
		$payment = (int) $wpdb->insert_id;
		foreach ( self::USER_TABLES as $name ) {
			$this->assertSame( 1, $this->count_for( $name, $member ), "{$name} should hold the planted row." );
		}

		wp_delete_user( $member );
		for ( $i = 0; $i < 20 && false !== get_option( 'wb_listora_erase_' . $member ); $i++ ) {
			\WBListora\Privacy\Account_Deletion::run_erase_job( $member, get_current_blog_id() );
		}

		foreach ( self::USER_TABLES as $name ) {
			$this->assertSame( 0, $this->count_for( $name, $member ), "{$name} rows outlived the deleted account." );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table.
		$billing = $wpdb->get_row( $wpdb->prepare( "SELECT billing_name, billing_email FROM {$this->table( 'payments' )} WHERE id = %d", $payment ), ARRAY_A );
		$this->assertSame( array( '', '' ), array( (string) $billing['billing_name'], (string) $billing['billing_email'] ), 'Billing details outlived the deleted account.' );
	}

	public function test_the_email_log_forgets_a_deleted_member(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$mail   = 'pat.m+x@example.test';
		$member = self::factory()->user->create( array( 'user_email' => $mail ) );
		$keep   = $this->plant_emails( $mail );

		wp_delete_user( $member );
		$this->assertIsArray( get_option( 'wb_listora_erase_' . $member ), 'A member whose only data is in the Email Log still queues the job.' );
		for ( $i = 0; $i < 20 && false !== get_option( 'wb_listora_erase_' . $member ); $i++ ) {
			\WBListora\Privacy\Account_Deletion::run_erase_job( $member, get_current_blog_id() );
		}
		$this->assertSame( $keep, $this->email_ids() );
	}

	public function test_the_personal_data_tool_clears_the_email_log(): void {
		$mail = 'pat.m+x@example.test';
		self::factory()->user->create( array( 'user_email' => $mail ) );
		$keep = $this->plant_emails( $mail );

		$result = \WBListora\Privacy\Privacy_Eraser::erase( $mail );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( $keep, $this->email_ids() );
	}

	public function test_the_payment_log_forgets_the_buyer_on_both_paths(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		global $wpdb;
		$table = $wpdb->prefix . 'listora_credit_gateway_log';
		\Wbcom\Credits\Gateways\Transaction_Log::maybe_create_table( 'listora' );
		$users = array();
		foreach ( array( 'tool', 'gone' ) as $n ) {
			$users[ $n ] = self::factory()->user->create( array( 'user_email' => "{$n}@example.test" ) );
			\Wbcom\Credits\Gateways\Transaction_Log::insert_checkout( array( 'slug' => WB_LISTORA_CREDITS_SLUG, 'gateway' => 'stripe', 'session_id' => $n, 'payment_intent' => $n, 'event_id' => $n, 'user_id' => $users[ $n ], 'credits' => 5, 'amount_cents' => 500, 'currency' => 'USD', 'ledger_id' => 0, 'billing' => array( 'name' => 'Pat Buyer' ) ) );
		}
		$count = static fn( string $where ): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE session_id IN ( 'tool', 'gone' ) AND {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed.
		$this->assertSame( 2, $count( "billing LIKE '%Pat Buyer%'" ) );

		\WBListora\Privacy\Privacy_Eraser::erase( 'tool@example.test' );
		wp_delete_user( $users['gone'] );

		$this->assertSame( 0, $count( 'billing IS NOT NULL' ) );
		$this->assertSame( 2, $count( 'amount_cents = 500' ) );
	}

	/**
	 * Three emails about the person and three about others.
	 *
	 * @param string $mail Their address.
	 * @return int[] Ids of the others.
	 */
	private function plant_emails( string $mail ): array {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$this->table( 'email_log' )}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table.
		$log = static fn( string $to, string $headers = '', string $body = '' ): int => \WBListora\Workflow\Email_Log::insert( array( 'event_key' => 'test', 'recipient' => $to, 'subject' => 'S', 'headers' => $headers, 'body' => $body, 'success' => 1 ) );
		$log( $mail );
		$log( 'owner@example.test', "Reply-To: Pat <{$mail}>" );
		$log( 'owner@example.test', '', "<p>Email: {$mail}.</p>" );
		return array(
			$log( 'owner@example.test', '', 'Hello' ),
			$log( 'jo.' . $mail, "Reply-To: jo.{$mail}", "Write to jo.{$mail}" ),
			$log( 'owner@example.test', '', 'patxm+x@example.test' ),
		);
	}

	/**
	 * @return int[]
	 */
	private function email_ids(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$this->table( 'email_log' )} ORDER BY id" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table.
	}
}
