<?php
/**
 * Cross-origin headers for the app's web build.
 *
 * @package WBListora
 */

/**
 * @group listora
 *
 * A browser client on another origin (the app's web build) can send the headers the app sends and read the
 * ones Listora adds. Without them a site without BuddyNext refused every outbox write at the preflight.
 */
class RestCorsHeadersTest extends WP_UnitTestCase {

	/** Core's own preflight list (WP_REST_Server::serve_request). */
	private const CORE_ALLOWED = array( 'Authorization', 'X-WP-Nonce', 'Content-Disposition', 'Content-MD5', 'Content-Type' );

	public function test_the_preflight_allows_the_retry_key_and_the_etag_check(): void {
		$allowed = array_map( 'strtolower', (array) apply_filters( 'rest_allowed_cors_headers', self::CORE_ALLOWED, new \WP_REST_Request( 'POST', '/listora/v1/listings' ) ) );

		$this->assertContains( 'idempotency-key', $allowed, 'A listing, review or favorite sent with a retry key from the web app passes the preflight.' );
		$this->assertContains( 'if-none-match', $allowed );
		$this->assertContains( 'authorization', $allowed, "Core's list is kept." );
	}

	public function test_the_etag_wait_and_cursor_are_readable(): void {
		$exposed = array_map( 'strtolower', (array) apply_filters( 'rest_exposed_cors_headers', array( 'X-WP-Total', 'X-WP-TotalPages', 'Link' ), new \WP_REST_Request( 'GET', '/listora/v1/listings' ) ) );

		$this->assertContains( 'etag', $exposed );
		$this->assertContains( 'retry-after', $exposed );
		$this->assertContains( 'x-wp-nextcursor', $exposed );
	}

	public function test_a_name_already_listed_is_not_doubled(): void {
		$allowed = (array) apply_filters( 'rest_allowed_cors_headers', array_merge( self::CORE_ALLOWED, array( 'idempotency-key' ) ), new \WP_REST_Request( 'GET', '/' ) );

		$this->assertCount( 1, array_filter( $allowed, static fn( $h ) => 'idempotency-key' === strtolower( $h ) ) );
	}
}
