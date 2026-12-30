<?php
/**
 * A listing type that receives demo listings ends up active whether the setup wizard's last step or the demo
 * import finishes first; an unticked type with no demo listing stays draft.
 *
 * @package WBListora\Tests
 */

use WBListora\Admin\Setup_Wizard;
use WBListora\Demo\Demo_Seeder;

/**
 * @group listora
 */
class DemoTypeStatusRaceTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once WB_LISTORA_PLUGIN_DIR . 'demo/class-demo-seeder.php';
		Demo_Seeder::set_skip_images( true );
		$ready = new ReflectionProperty( Demo_Seeder::class, 'types_ready' );
		$ready->setValue( null, array() );
		\WBListora\Core\Listing_Type_Registry::instance()->install_default( 'hotel' );
		\WBListora\Core\Listing_Type_Registry::instance()->install_default( 'education' );
	}

	public function tear_down() {
		Demo_Seeder::set_skip_images( false ); // A static: other tests expect demo photos.
		parent::tear_down();
	}

	private function status( string $slug ): string {
		$term = get_term_by( 'slug', $slug, 'listora_listing_type' );
		return (string) get_term_meta( $term->term_id, '_listora_status', true );
	}

	private function seed( string $title ): void {
		$this->assertNotFalse(
			Demo_Seeder::seed_listing(
				array(
					'title'   => $title,
					'type'    => 'hotel',
					'content' => 'Demo hotel.',
					'meta'    => array(),
				)
			)
		);
	}

	/** The wizard finishing in the middle of the import (both halves in their real order). */
	private function finish_wizard(): void {
		$wizard = ( new ReflectionClass( Setup_Wizard::class ) )->newInstanceWithoutConstructor();
		( new ReflectionMethod( Setup_Wizard::class, 'finalize_setup' ) )->invoke(
			$wizard,
			array(
				'selected_types' => array( 'business' ),
				'import_demo'    => 1,
			)
		);
	}

	public function test_wizard_finishing_mid_import_does_not_leave_the_type_draft() {
		$this->seed( 'Race Hotel One' );
		$this->assertSame( 'active', $this->status( 'hotel' ) );

		// The wizard drafts the type in another request before it sees the next hotel.
		$term = get_term_by( 'slug', 'hotel', 'listora_listing_type' );
		update_term_meta( $term->term_id, '_listora_status', 'draft' );

		$this->seed( 'Race Hotel Two' );
		$this->assertSame( 'active', $this->status( 'hotel' ), 'A hotel saved after the wizard drafted the type turns it back on.' );
	}

	public function test_wizard_finishing_after_the_import_keeps_types_with_demo_listings() {
		$this->seed( 'Race Hotel Three' );
		$this->finish_wizard();

		$this->assertSame( 'active', $this->status( 'hotel' ), 'Unticked but holding a demo listing: active.' );
		$this->assertSame( 'draft', $this->status( 'education' ), 'Unticked and no demo listing: draft.' );
	}
}
