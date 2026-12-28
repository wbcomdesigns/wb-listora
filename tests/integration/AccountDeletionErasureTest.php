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
}
