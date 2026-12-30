<?php
/**
 * A finished demo import never shows a total it did not reach: first run and a re-run where the listings exist.
 *
 * @package WBListora\Tests
 */

use WBListora\ImportExport\Background_Import;

/**
 * @group listora
 */
class DemoImportCountTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once WB_LISTORA_PLUGIN_DIR . 'demo/class-demo-seeder.php';
		\WBListora\Demo\Demo_Seeder::set_skip_images( true );
		add_filter( 'wb_listora_bg_import_use_async', '__return_false' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		\WBListora\Demo\Demo_Seeder::set_skip_images( false ); // A static: other tests expect demo photos.
		parent::tear_down();
	}

	private function import(): array {
		$run_id = Background_Import::queue_demo( array( 'healthcare' ) );
		return Background_Import::get_progress( $run_id );
	}

	public function test_a_finished_demo_import_reaches_its_total() {
		$first = $this->import();
		$this->assertSame( 'done', $first['status'] );
		$this->assertGreaterThan( 0, $first['imported'] );
		$this->assertSame( $first['imported'], $first['total'], 'Not "6 / 20": the pack holds what it imported.' );

		$again = $this->import();
		$this->assertSame( 'done', $again['status'] );
		$this->assertSame( 0, $again['imported'], 'A re-run adds nothing that exists.' );
		$this->assertSame( 0, $again['total'] );
	}
}
