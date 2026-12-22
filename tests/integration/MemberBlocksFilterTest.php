<?php
/**
 * People another plugin hides through the filter are never saved as a member's own blocks.
 *
 * @package WBListora\Tests
 */

use WBListora\Core\Member_Blocks;

/**
 * @group listora
 */
class MemberBlocksFilterTest extends WP_UnitTestCase {

	private int $me;
	private int $theirs;
	private int $mine;

	public function set_up() {
		parent::set_up();
		list( $this->me, $this->theirs, $this->mine ) = self::factory()->user->create_many( 3 );
	}

	private function other_plugin_hides( int $id ): void {
		add_filter( 'wb_listora_blocked_members', static fn( $ids ) => array_merge( $ids, array( $id ) ) );
	}

	private function stored() {
		return get_user_meta( $this->me, Member_Blocks::META_BLOCKED, true );
	}

	public function test_only_the_members_own_block_is_stored() {
		$this->other_plugin_hides( $this->theirs );

		Member_Blocks::block( $this->me, $this->mine );
		$this->assertSame( array( $this->mine ), $this->stored() );
		$this->assertEqualSets( array( $this->mine, $this->theirs ), Member_Blocks::blocked_by( $this->me ) );

		Member_Blocks::unblock( $this->me, $this->mine );
		$this->assertSame( '', $this->stored() );
	}

	public function test_a_block_on_someone_already_hidden_is_kept_when_the_other_plugin_lets_go() {
		$this->other_plugin_hides( $this->theirs );
		Member_Blocks::block( $this->me, $this->theirs );
		remove_all_filters( 'wb_listora_blocked_members' );
		$this->assertSame( array( $this->theirs ), Member_Blocks::blocked_by( $this->me ) );
	}

	public function test_both_actions_fire_when_the_stored_list_does_not_change() {
		Member_Blocks::block( $this->me, $this->mine );
		Member_Blocks::block( $this->me, $this->mine );
		$this->assertSame( 2, did_action( 'wb_listora_member_blocked' ) );
		$this->assertSame( array( $this->mine ), $this->stored() );

		Member_Blocks::unblock( $this->me, $this->theirs );
		$this->assertSame( 1, did_action( 'wb_listora_member_unblocked' ) );
		$this->assertSame( array( $this->mine ), $this->stored() );
	}

	public function test_a_deleted_member_leaves_the_stored_list_even_when_the_filter_removes_them() {
		Member_Blocks::block( $this->me, $this->mine );
		add_filter( 'wb_listora_blocked_members', fn( $ids ) => array_diff( $ids, array( $this->mine ) ) );
		( new Member_Blocks() )->purge_deleted_user( $this->mine );
		$this->assertSame( '', $this->stored() );
	}
}
