<?php
/**
 * An autosaved draft does not email the admin "awaiting your review"; the real submit does, once.
 *
 * @package WBListora\Tests
 */

use WBListora\Workflow\Notifications;

/**
 * @group listora
 */
class DraftSubmissionEmailTest extends WP_UnitTestCase {

	/** @var string[] */
	private array $subjects = array();

	/** @var string[] */
	private array $bodies = array();

	public function set_up(): void {
		parent::set_up();
		$this->subjects = array();
		$this->bodies   = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->subjects[] = (string) $atts['subject'];
				$this->bodies[]   = (string) $atts['message'];
				return true;
			},
			10,
			2
		);
	}

	private function submit( string $status ): void {
		$author  = self::factory()->user->create();
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => $status, 'post_author' => $author ) );
		( new Notifications() )->listing_submitted( $listing, $status, null, array() );
	}

	public function test_a_draft_save_sends_nothing() {
		$this->submit( 'draft' );

		$this->assertCount( 0, $this->subjects );
	}

	public function test_the_real_submit_sends_one() {
		$this->submit( 'pending' );

		$this->assertCount( 1, $this->subjects );
	}

	public function test_the_email_says_review_only_for_a_listing_that_waits() {
		$this->submit( 'pending' );
		$this->submit( 'publish' );

		$this->assertStringContainsString( 'awaiting your review', $this->bodies[0] );
		$this->assertStringContainsString( 'New listing published', $this->subjects[1] );
		$this->assertStringContainsString( 'has been published', $this->bodies[1] );
		$this->assertStringNotContainsStringIgnoringCase( 'review', $this->bodies[1] );
	}

	/**
	 * @dataProvider went_live_from
	 */
	public function test_the_member_reads_approved_only_after_an_approval( string $from, bool $approved ) {
		$listing = self::factory()->post->create( array( 'post_type' => 'listora_listing', 'post_status' => 'publish', 'post_author' => self::factory()->user->create() ) );
		$this->subjects = array();
		$this->bodies   = array();
		( new Notifications() )->listing_approved( $listing, $from );

		$this->assertCount( 1, $this->subjects );
		foreach ( array( $this->subjects[0], $this->bodies[0] ) as $text ) {
			$this->assertSame( $approved, str_contains( $text, 'approved' ), $text );
		}
	}

	public static function went_live_from(): array {
		return array(
			'waited for review' => array( 'pending', true ),
			'rejected before'   => array( 'listora_rejected', true ),
			'saved draft'       => array( 'draft', false ),
			'paid'              => array( 'listora_payment', false ),
		);
	}
}
