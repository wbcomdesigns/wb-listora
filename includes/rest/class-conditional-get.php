<?php
/**
 * "Not changed" (304) answers for repeat reads by the mobile app.
 *
 * A route opts in with `'listora_etag' => true` in its GET handler.
 *
 * @package WBListora
 * @since   2.2.0
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

/**
 * ETag and If-None-Match for opted-in listora/v1 reads.
 *
 * @since 2.2.0
 */
class Conditional_Get {

	/**
	 * Add the tag, or answer 304 when the client already holds this body.
	 *
	 * The tag covers the final body, which holds the viewer's own state (saved, own listing),
	 * so two members never share a tag for different views.
	 *
	 * @since 2.2.0
	 *
	 * @param mixed            $response Response.
	 * @param array<mixed>     $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function after_callbacks( $response, $handler, $request ) {
		if ( empty( $handler['listora_etag'] ) || 'GET' !== $request->get_method() || ! $response instanceof \WP_REST_Response || 200 !== $response->get_status() ) {
			return $response;
		}

		$body = $response->get_data();
		// The app config's clock changes every second; it is not a change.
		unset( $body['time']['server_utc'] );
		$etag = '"' . md5( (string) wp_json_encode( $body ) ) . '"';

		// A proxy that compresses weakens the tag to W/"...".
		$known = trim( (string) preg_replace( '/^\s*W\//i', '', (string) $request->get_header( 'If-None-Match' ) ) );
		if ( $known === $etag ) {
			$response->set_status( 304 );
			$response->set_data( null );
		}
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'private, no-cache' );

		return $response;
	}
}
