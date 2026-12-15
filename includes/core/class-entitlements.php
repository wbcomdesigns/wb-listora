<?php
/**
 * What a listing's plan includes: photos, description length, unlocked fields.
 *
 * Free owns the rule and every place it applies; Pro (pricing plans) supplies
 * each plan's limits through `wb_listora_plan_entitlements`. A listing with no
 * plan, or a plan with nothing set, is unrestricted, so a site that never sets
 * a limit sees no change.
 *
 * Limits hide, they never delete: a listing moved to a smaller plan keeps its
 * photos, text and field values, and shows them again on a plan that allows
 * them. The submission form and API refuse new content over a limit.
 *
 * @package WBListora\Core
 */

namespace WBListora\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Entitlements class.
 */
class Entitlements {

	/**
	 * Unrestricted: 0 means no limit, null fields means every field.
	 */
	const NONE = array(
		'max_photos'      => 0,
		'max_description' => 0,
		'fields'          => null,
	);

	/**
	 * Per-request cache, plan ID => entitlements.
	 *
	 * @var array<int, array{max_photos: int, max_description: int, fields: string[]|null}>
	 */
	private static $plans = array();

	/**
	 * Hook the display gate.
	 */
	public static function init(): void {
		add_filter( 'wb_listora_visible_meta', array( __CLASS__, 'filter_visible_meta' ), 5, 3 );
		// Core's own doors to the description: REST (wp/v2 and Listora's controller, which extends it) and feeds.
		add_filter( 'rest_prepare_listora_listing', array( __CLASS__, 'filter_rest' ), 10, 2 );
		add_filter( 'the_content_feed', array( __CLASS__, 'filter_feed_content' ) );
		add_filter( 'the_excerpt_rss', array( __CLASS__, 'filter_feed_excerpt' ) );
		// A theme's archive or search results print the excerpt directly.
		add_filter( 'get_the_excerpt', array( __CLASS__, 'filter_theme_excerpt' ), 20, 2 );
	}

	/**
	 * A listing's excerpt cut at its plan's description length.
	 *
	 * @param string        $excerpt Excerpt.
	 * @param \WP_Post|null $post    Post.
	 * @return string
	 */
	public static function filter_theme_excerpt( $excerpt, $post = null ) {
		return $post && 'listora_listing' === $post->post_type ? self::excerpt( (int) $post->ID, (string) $excerpt ) : $excerpt;
	}

	/**
	 * The description in a REST response as the plan shows it; editors keep the full text.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post          $post     Listing.
	 * @return \WP_REST_Response
	 */
	public static function filter_rest( $response, $post ) {
		if ( wb_listora_user_can_edit_listing( (int) $post->ID ) || self::for_listing( (int) $post->ID )['max_description'] <= 0 ) {
			return $response;
		}
		$data = $response->get_data();
		if ( isset( $data['content']['rendered'] ) ) {
			$data['content']['rendered'] = self::description( (int) $post->ID, (string) $data['content']['rendered'] );
		}
		if ( isset( $data['excerpt']['rendered'] ) ) {
			$data['excerpt']['rendered'] = wpautop( esc_html( self::excerpt( (int) $post->ID, wp_strip_all_tags( (string) $data['excerpt']['rendered'] ) ) ) );
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * A listing's full text in a feed, as the plan shows it.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function filter_feed_content( $content ) {
		return 'listora_listing' === get_post_type() ? self::description( (int) get_the_ID(), (string) $content ) : $content;
	}

	/**
	 * A listing's summary in a feed, as the plan shows it.
	 *
	 * @param string $excerpt Excerpt.
	 * @return string
	 */
	public static function filter_feed_excerpt( $excerpt ) {
		return 'listora_listing' === get_post_type() ? self::excerpt( (int) get_the_ID(), wp_strip_all_tags( (string) $excerpt ) ) : $excerpt;
	}

	/**
	 * A plan's limits.
	 *
	 * @param int $plan_id Plan ID; 0 for none.
	 * @return array{max_photos: int, max_description: int, fields: string[]|null}
	 */
	public static function for_plan( int $plan_id ): array {
		if ( $plan_id <= 0 ) {
			return self::NONE;
		}
		if ( ! isset( self::$plans[ $plan_id ] ) ) {
			/**
			 * A plan's limits. Pro's pricing plans fill this from the plan editor.
			 *
			 * @since 2.1.3
			 *
			 * @param array $entitlements max_photos (0 = no limit), max_description (characters, 0 = no limit),
			 *                            fields (field keys the plan shows, null = every field).
			 * @param int   $plan_id      Plan ID.
			 */
			$e                       = (array) apply_filters( 'wb_listora_plan_entitlements', self::NONE, $plan_id );
			self::$plans[ $plan_id ] = array(
				'max_photos'      => max( 0, (int) ( $e['max_photos'] ?? 0 ) ),
				'max_description' => max( 0, (int) ( $e['max_description'] ?? 0 ) ),
				'fields'          => isset( $e['fields'] ) && is_array( $e['fields'] ) ? array_values( array_map( 'strval', $e['fields'] ) ) : null,
			);
		}
		return self::$plans[ $plan_id ];
	}

	/**
	 * The limits of a listing's current plan.
	 *
	 * @param int $listing_id Listing ID.
	 * @return array{max_photos: int, max_description: int, fields: string[]|null}
	 */
	public static function for_listing( int $listing_id ): array {
		return self::for_plan( (int) get_post_meta( $listing_id, '_listora_plan_id', true ) );
	}

	/**
	 * Field keys a plan hides, from a list of keys.
	 *
	 * @param array<string, mixed> $entitlements self::for_plan().
	 * @param string[]             $keys         Field keys.
	 * @return string[]
	 */
	public static function locked( array $entitlements, array $keys ): array {
		return null === $entitlements['fields'] ? array() : array_values( array_diff( $keys, $entitlements['fields'] ) );
	}

	/**
	 * Gate what a viewer sees: drop fields the plan hides, keep only the photos it allows.
	 *
	 * Editors reading through the API get everything, so the edit form never
	 * loses a hidden value.
	 *
	 * @param array<string, mixed> $values  Field key => value.
	 * @param int                  $post_id Listing ID.
	 * @param string               $context 'detail' or 'rest'.
	 * @return array<string, mixed>
	 */
	public static function filter_visible_meta( $values, $post_id, $context = 'detail' ) {
		$values = (array) $values;
		if ( 'rest' === $context && wb_listora_user_can_edit_listing( (int) $post_id ) ) {
			return $values;
		}
		$e = self::for_listing( (int) $post_id );
		if ( null !== $e['fields'] ) {
			$type = Listing_Type_Registry::instance()->get_for_post( (int) $post_id );
			$keys = $type ? array_map( static fn( $field ) => $field->get_key(), $type->get_all_fields() ) : array();
			foreach ( self::locked( $e, $keys ) as $key ) {
				unset( $values[ $key ] );
			}
		}
		if ( $e['max_photos'] > 0 && ! empty( $values['gallery'] ) && is_array( $values['gallery'] ) ) {
			$values['gallery'] = array_slice( $values['gallery'], 0, self::gallery_allowance( (int) $post_id, $e ) );
		}
		return $values;
	}

	/**
	 * How many gallery photos show: the plan's photos minus the featured image.
	 *
	 * @param int                  $listing_id   Listing ID.
	 * @param array<string, mixed> $entitlements self::for_plan().
	 * @return int
	 */
	public static function gallery_allowance( int $listing_id, array $entitlements ): int {
		return max( 0, (int) $entitlements['max_photos'] - ( has_post_thumbnail( $listing_id ) ? 1 : 0 ) );
	}

	/**
	 * The description as the plan shows it: cut at its length, never changed in the database.
	 *
	 * @param int    $listing_id Listing ID.
	 * @param string $html       Description HTML.
	 * @return string HTML.
	 */
	public static function description( int $listing_id, string $html ): string {
		$max = self::for_listing( $listing_id )['max_description'];
		if ( $max <= 0 || self::text_length( $html ) <= $max ) {
			return $html;
		}
		return wpautop( esc_html( wp_html_excerpt( $html, $max, '…' ) ) );
	}

	/**
	 * A plain-text excerpt cut at the plan's description length.
	 *
	 * @param int    $listing_id Listing ID.
	 * @param string $text       Excerpt.
	 * @return string
	 */
	public static function excerpt( int $listing_id, string $text ): string {
		$max = self::for_listing( $listing_id )['max_description'];
		return $max > 0 && mb_strlen( $text ) > $max ? wp_html_excerpt( $text, $max, '…' ) : $text;
	}

	/**
	 * Visible characters in a description.
	 *
	 * @param string $html Description HTML.
	 * @return int
	 */
	public static function text_length( string $html ): int {
		return mb_strlen( trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES ) ) ); // decode-ok: tags stripped first; used only to count characters.
	}

	/**
	 * Refuse new content over a plan's limits (form and API, create and edit).
	 *
	 * @param int         $plan_id     Plan the listing is or will be on.
	 * @param int|null    $photos      Photos being saved (featured + gallery), null when not sent.
	 * @param string|null $description Description being saved, null when not sent.
	 * @return \WP_Error|null
	 */
	public static function check( int $plan_id, ?int $photos, ?string $description ): ?\WP_Error {
		$e    = self::for_plan( $plan_id );
		$name = get_the_title( $plan_id );
		if ( null !== $photos && $e['max_photos'] > 0 && $photos > $e['max_photos'] ) {
			return new \WP_Error(
				'listora_plan_photo_limit',
				/* translators: 1: plan name, 2: photos allowed, 3: photos sent. */
				sprintf( _n( 'The %1$s plan includes %2$s photo; you added %3$s. Remove some or choose a bigger plan.', 'The %1$s plan includes %2$s photos; you added %3$s. Remove some or choose a bigger plan.', $e['max_photos'], 'wb-listora' ), $name, number_format_i18n( $e['max_photos'] ), number_format_i18n( $photos ) ),
				array(
					'status' => 400,
					'limit'  => $e['max_photos'],
				)
			);
		}
		if ( null !== $description && $e['max_description'] > 0 ) {
			$length = self::text_length( $description );
			if ( $length > $e['max_description'] ) {
				return new \WP_Error(
					'listora_plan_description_limit',
					/* translators: 1: plan name, 2: characters allowed, 3: characters sent. */
					sprintf( _n( 'The %1$s plan includes a description of up to %2$s character; yours has %3$s. Shorten it or choose a bigger plan.', 'The %1$s plan includes a description of up to %2$s characters; yours has %3$s. Shorten it or choose a bigger plan.', (int) $e['max_description'], 'wb-listora' ), $name, number_format_i18n( $e['max_description'] ), number_format_i18n( $length ) ),
					array(
						'status' => 400,
						'limit'  => $e['max_description'],
					)
				);
			}
		}
		return null;
	}
}
