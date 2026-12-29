<?php
/**
 * REST Submission Controller — handles frontend listing submissions.
 *
 * @package WBListora\REST
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;
use WBListora\Rest\Request_Shape_Guard;

/**
 * Handles frontend listing creation and editing.
 */
class Submission_Controller extends WP_REST_Controller {

	protected $namespace = WB_LISTORA_REST_NAMESPACE;
	protected $rest_base = 'submit';

	/**
	 * The request whose CAPTCHA already passed (see verify_captcha()).
	 *
	 * @var WP_REST_Request|null
	 */
	private $captcha_passed = null;

	/**
	 * Register routes.
	 */
	public function register_routes() {
		// POST /submit — create listing from frontend.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'submit_listing' ),
					'permission_callback' => array( $this, 'submit_listing_permissions' ),
					'args'                => array(
						// Text the route reads; declared so a list is refused (Request_Shape_Guard).
						'title'                   => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'description'             => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'website'                 => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'listora_nonce'           => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'listing_type'            => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'agree_terms'             => array(
							'type'              => 'boolean',
							// No 'default'. A default makes get_param() return
							// false for a request that never mentioned the
							// field, which is indistinguishable from one that
							// explicitly declined — and that killed
							// check_terms_acceptance()'s $default_value on this
							// route. The "an edit is not a fresh acceptance"
							// rule it documents therefore never applied, so
							// every edit posted here was refused unless it
							// re-sent consent. Absent must stay null so each
							// caller can decide what absence means.
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'confirmed_not_duplicate' => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						// Feature term IDs. Array from the form's `features[]`
						// checkboxes; a comma-separated string is also accepted
						// for API callers.
						'features'                => array(
							'required' => false,
						),
						// Complete category set. Replaces every assigned
						// category, unlike the single `category` field which
						// only speaks for the one slot the form renders.
						'categories'              => array(
							'required' => false,
						),
						'duplicate_explanation'   => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'wb_listora_clean_text',
						),
					) + Request_Shape_Guard::single_value_args(
						array(
							'tags'                     => 'string',
							'status'                   => 'string',
							'video'                    => 'string',
							'category'                 => 'integer',
							'plan_id'                  => 'integer',
							'featured_image'           => 'integer',
							'lat'                      => 'number',
							'lng'                      => 'number',
							'listing_id'               => 'integer',
							'listora_hp_field'         => 'string',
							'listora_captcha_token'    => 'string',
							'listora_captcha_provider' => 'string',
						)
					),
				),
			)
		);

		// POST /submit/check-duplicate — check for duplicate listings.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/check-duplicate',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'check_duplicate_endpoint' ),
					'permission_callback' => function () {
						if ( ! is_user_logged_in() ) {
							return new \WP_Error(
								'listora_unauthorized',
								__( 'You do not have permission to perform this action.', 'wb-listora' ),
								array( 'status' => 401 )
							);
						}
						return true;
					},
					'args'                => array(
						'title' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'type'  => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'lat'   => array(
							'type'    => 'number',
							'default' => null,
						),
						'lng'   => array(
							'type'    => 'number',
							'default' => null,
						),
					),
				),
			)
		);

		// POST /submission/resend-verification — resend the verify-email link.
		register_rest_route(
			$this->namespace,
			'/submission/resend-verification',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resend_verification_endpoint' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'listing_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'email'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_email',
						),
					),
				),
			)
		);

		// GET /submission/verify — REST mirror of the public verify URL.
		register_rest_route(
			$this->namespace,
			'/submission/verify',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'verify_endpoint' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'listing_id' => array(
							'required'          => true,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'token'      => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// PUT /submit/{id} — edit own listing.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_listing' ),
					'args'                => array(
						// No default, unlike /submit. An edit that never
						// mentions terms is an edit, not a fresh acceptance —
						// only an explicit `false` is refused.
						// Text the route reads; declared so a list is refused (Request_Shape_Guard).
						'title'         => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'description'   => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'listora_nonce' => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'listing_type'  => array(
							'type'              => 'string',
							'sanitize_callback' => 'rest_sanitize_request_arg',
						),
						'agree_terms'   => array(
							'type'              => 'boolean',
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'features'      => array(
							'required' => false,
						),
						// Complete category set; see the /submit route.
						'categories'    => array(
							'required' => false,
						),
					) + Request_Shape_Guard::single_value_args(
						array(
							'tags'           => 'string',
							'status'         => 'string',
							'video'          => 'string',
							'category'       => 'integer',
							'plan_id'        => 'integer',
							'featured_image' => 'integer',
						)
					),
					'permission_callback' => function ( $request ) {
						if ( ! is_user_logged_in() ) {
							return new \WP_Error(
								'listora_unauthorized',
								__( 'You do not have permission to perform this action.', 'wb-listora' ),
								array( 'status' => 401 )
							);
						}
						if ( 'listora_listing' !== get_post_type( (int) $request->get_param( 'id' ) ) ) {
							return new \WP_Error( 'listora_not_found', __( 'Listing not found.', 'wb-listora' ), array( 'status' => 404 ) );
						}
						if ( ! wb_listora_user_can_edit_listing( (int) $request->get_param( 'id' ) ) ) {
							return new \WP_Error(
								'listora_forbidden',
								__( 'You do not have permission to perform this action.', 'wb-listora' ),
								array( 'status' => 403 )
							);
						}
						return true;
					},
				),
			)
		);
	}

	/**
	 * Write an edit's fields: the post row, terms, images, video and type meta.
	 *
	 * Called inside the update transaction, so any exception rolls the lot back.
	 *
	 * @param int             $post_id     Listing ID.
	 * @param array<string, mixed> $update_data wp_update_post() data, including ID.
	 * @param WP_REST_Request $request     Request.
	 * @param string          $type_slug   The listing's type slug.
	 */
	private function write_listing_fields( int $post_id, array $update_data, $request, string $type_slug ): void {
		wp_update_post( $update_data );

		// Update category. Non-destructive for the categories the single-select
		// form cannot express; see resolve_category_terms().
		$category_ids = $this->resolve_category_terms( $request, $post_id );
		if ( null !== $category_ids ) {
			wp_set_object_terms( $post_id, $category_ids, 'listora_listing_cat' );
		}

		// Update tags.
		$tags = $request->get_param( 'tags' );
		if ( null !== $tags ) {
			$tags_sanitized = sanitize_text_field( $tags );
			if ( $tags_sanitized ) {
				$tag_array = array_map( 'trim', explode( ',', $tags_sanitized ) );
				wp_set_object_terms( $post_id, $tag_array, 'listora_listing_tag' );
			} else {
				wp_set_object_terms( $post_id, array(), 'listora_listing_tag' );
			}
		}

		// Update features (amenities).
		//
		// Only when the client actually sent the field: a partial update that
		// never mentions features must not wipe the ones an admin assigned
		// from wp-admin. An empty array IS meaningful — it means the member
		// unticked everything.
		$feature_ids = $this->resolve_feature_terms( $request );
		if ( ! is_wp_error( $feature_ids ) && null !== $feature_ids ) {
			wp_set_object_terms( $post_id, $feature_ids, 'listora_listing_feature' );
		}

		// Update featured image.
		$featured_image = $request->get_param( 'featured_image' );
		if ( null !== $featured_image ) {
			$image_id = absint( $featured_image );
			if ( $image_id > 0 && wb_listora_user_can_attach( $image_id ) ) {
				set_post_thumbnail( $post_id, $image_id );
				wb_listora_attach_media_to_listing( $post_id, array( $image_id ) );
			}
		}

		// Update gallery, with the same max_gallery_images guard as create.
		$gallery = $request->get_param( 'gallery' );
		if ( null !== $gallery ) {
			if ( $gallery ) {
				$gallery_ids = wb_listora_filter_attachable_ids( wp_parse_id_list( $gallery ) );
				$max_gallery = max( 1, (int) wb_listora_get_setting( 'max_gallery_images', 20 ) );
				if ( count( $gallery_ids ) > $max_gallery ) {
					$gallery_ids = array_slice( $gallery_ids, 0, $max_gallery );
				}
				\WBListora\Core\Meta_Handler::set_value( $post_id, 'gallery', $gallery_ids );
				wb_listora_attach_media_to_listing( $post_id, $gallery_ids );
			} else {
				\WBListora\Core\Meta_Handler::set_value( $post_id, 'gallery', array() );
			}
		}

		// Update video.
		$video = $request->get_param( 'video' );
		if ( is_string( $video ) ) {
			\WBListora\Core\Meta_Handler::set_value( $post_id, 'video', esc_url_raw( $video ) );
		}
		$this->save_meta_fields( $post_id, $type_slug, $request );
	}

	/**
	 * Permission callback for listing submissions.
	 *
	 * Allows logged-in users with the submit_listora_listing capability.
	 * There is no guest path: logged-out visitors get the login gate.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return bool|\WP_Error
	 */
	public function submit_listing_permissions( $request ) {
		// The submission feature toggle gates the REST endpoint, not just the
		// block UI — otherwise a capable user could POST directly and create a
		// listing while submissions are disabled site-wide.
		if ( function_exists( 'wb_listora_feature_enabled' ) && ! wb_listora_feature_enabled( 'submission' ) ) {
			return new \WP_Error(
				'listora_submission_disabled',
				__( 'Listing submission is currently disabled.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		if ( current_user_can( 'submit_listora_listing' ) ) {
			return true;
		}

		// Listing submission requires an account — there is no guest path.
		// A logged-out visitor is directed to log in / register by the
		// submission block, and reaches this endpoint only via a crafted
		// request, which we reject here. 401 is for them alone: an app signs a member out on it.
		if ( is_user_logged_in() ) {
			return new \WP_Error(
				'listora_forbidden',
				__( 'Your account does not have permission to add listings on this site. If you think it should, please contact the site owner.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		return new \WP_Error(
			'listora_unauthorized',
			__( 'Please log in to submit a listing.', 'wb-listora' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Meta key recording that the submitter accepted the Terms of Service.
	 *
	 * Stores the GMT timestamp of acceptance. Deliberately no IP address: that
	 * would create a new personal-data surface the privacy exporter/eraser
	 * would then have to carry, and the timestamp alone is what makes the
	 * consent auditable.
	 *
	 * @var string
	 */
	const TERMS_META_KEY = '_listora_terms_accepted';

	/**
	 * Resolve posted feature term IDs to ones that actually exist.
	 *
	 * Features are a controlled vocabulary the owner curates, so unknown
	 * terms are dropped rather than created (that is what tags are for).
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return int[]|null|\WP_Error Term IDs, null when the client did not send
	 *                                the field, or WP_Error when it sent a feature
	 *                                the listing type does not allow.
	 */
	private function resolve_feature_terms( $request ) {
		$raw = $request->get_param( 'features' );

		if ( null === $raw ) {
			return null;
		}

		$candidates = is_array( $raw )
			? $raw
			: preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );

		$ids = array();

		foreach ( (array) $candidates as $candidate ) {
			$term_id = absint( $candidate );

			if ( $term_id <= 0 ) {
				continue;
			}

			$term = get_term( $term_id, 'listora_listing_feature' );

			if ( $term && ! is_wp_error( $term ) ) {
				$ids[] = (int) $term->term_id;
			}
		}

		$ids = array_values( array_unique( $ids ) );

		/*
		 * Honour the listing type's feature allowlist.
		 *
		 * A site owner who restricts a type to five features expects those five
		 * to be the only ones a listing of that type can carry. The check above
		 * only asked whether a term EXISTS, so a client posting any feature ID
		 * in the taxonomy had it accepted — the restriction held only while the
		 * form happened to render the right boxes, and not at all for a direct
		 * REST call.
		 *
		 * An empty allowlist means "every feature", which is the historical
		 * default and what every type has until an owner opts one in.
		 */
		$type_slug = sanitize_title( (string) ( $request->get_param( 'listing_type' ) ?? '' ) );

		if ( '' === $type_slug || empty( $ids ) ) {
			return $ids;
		}

		$registry = \WBListora\Core\Listing_Type_Registry::instance();
		$registry->init();
		$type = $registry->get( $type_slug );

		if ( ! $type || ! method_exists( $type, 'get_allowed_features' ) ) {
			return $ids;
		}

		$allowed = array_values( array_filter( array_map( 'absint', (array) $type->get_allowed_features() ) ) );

		if ( empty( $allowed ) ) {
			return $ids;
		}

		$disallowed = array_values( array_diff( $ids, $allowed ) );

		if ( empty( $disallowed ) ) {
			return array_values( array_intersect( $ids, $allowed ) );
		}

		/**
		 * Whether to refuse a submission carrying features the type disallows.
		 *
		 * True (default) returns 400 naming the offending term ids. Return
		 * false to drop them silently and accept the rest, which is what
		 * happened before 1.7.0.
		 *
		 * @since 1.7.0
		 *
		 * @param bool  $refuse     Refuse the request.
		 * @param int[] $disallowed Term ids the type does not allow.
		 * @param string $type_slug Listing type being submitted.
		 */
		$refuse = (bool) apply_filters( 'wb_listora_refuse_disallowed_features', true, $disallowed, $type_slug );

		if ( ! $refuse ) {
			return array_values( array_intersect( $ids, $allowed ) );
		}

		// Say what was refused rather than quietly dropping it. The old
		// behaviour intersected the extras away and returned 201, so a client
		// was told its submission succeeded exactly as sent while some of what
		// it sent had been discarded — and had no way to discover that except
		// by re-reading the listing afterwards.
		return new \WP_Error(
			'listora_feature_not_allowed',
			__( 'One or more selected features are not available for this listing type.', 'wb-listora' ),
			array(
				'status' => 400,
				'params' => array(
					'features' => __( 'Some of these features are not available for the chosen listing type.', 'wb-listora' ),
				),
				'data'   => array(
					'disallowed' => $disallowed,
					'allowed'    => $allowed,
				),
			)
		);
	}

	/**
	 * Sanitize a loose category payload into existing term ids.
	 *
	 * @since 1.6.0
	 *
	 * @param mixed $raw Array, or a comma/space separated string.
	 * @return int[] Term ids that exist in listora_listing_cat.
	 */
	private function sanitize_category_ids( $raw ) {
		$candidates = is_array( $raw )
			? $raw
			: preg_split( '/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY );

		$ids = array();

		foreach ( (array) $candidates as $candidate ) {
			$term_id = absint( $candidate );

			if ( $term_id <= 0 ) {
				continue;
			}

			$term = get_term( $term_id, 'listora_listing_cat' );

			if ( $term && ! is_wp_error( $term ) ) {
				$ids[] = (int) $term->term_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Resolve the category term set to write for a submission.
	 *
	 * Categories are multi-valued but the form has one `category` select, so
	 * `category` replaces only the term the form was showing
	 * (`$edit_cat_terms[0]` in blocks/listing-submission/render.php) and keeps
	 * the rest. `categories` is a complete set and replaces wholesale.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param int              $post_id Listing being updated; 0 when creating.
	 * @return int[]|null Term ids to write, or null to leave categories untouched.
	 */
	private function resolve_category_terms( $request, $post_id = 0 ) {
		$complete = $request->get_param( 'categories' );

		if ( null !== $complete ) {
			return $this->sanitize_category_ids( $complete );
		}

		$primary = $request->get_param( 'category' );

		if ( null === $primary ) {
			return null;
		}

		$primary = $this->sanitize_category_ids( array( $primary ) );

		if ( ! $primary ) {
			return null;
		}

		if ( $post_id <= 0 ) {
			return $primary;
		}

		$existing = wp_get_object_terms( $post_id, 'listora_listing_cat', array( 'fields' => 'ids' ) );

		if ( is_wp_error( $existing ) || empty( $existing ) ) {
			return $primary;
		}

		// Drop only the slot the form was showing; keep what it could not express.
		$preserved = array_slice( array_map( 'absint', $existing ), 1 );

		return array_values( array_unique( array_merge( $primary, $preserved ) ) );
	}

	/**
	 * Require Terms of Service acceptance on a submission.
	 *
	 * Returns WP_Error when consent is missing so callers can bail early.
	 *
	 * @since 1.6.0
	 *
	 * @param \WP_REST_Request $request       Request.
	 * @param bool             $default_value Value assumed when the param is absent.
	 *                                        True on edit (an edit is not a fresh
	 *                                        acceptance), false on create.
	 * @return true|WP_Error
	 */
	private function check_terms_acceptance( $request, $default_value = false ) {
		/**
		 * Filters whether Terms of Service acceptance is enforced.
		 *
		 * Honouring a previously-ignored parameter is a behaviour change, so
		 * production rule 3 requires an escape hatch. Two audiences need it:
		 *
		 * - Integrators posting to `/submit` from their own client before
		 *   1.6.0, while they add the field.
		 * - Sites that set the submission block's `showTerms` attribute to
		 *   false. That attribute lives on the block, not in site settings, so
		 *   the REST layer cannot read it — those sites render no checkbox,
		 *   send no `agree_terms`, and must opt out here:
		 *
		 *       add_filter( 'wb_listora_require_terms_acceptance', '__return_false' );
		 *
		 * The default stays "required" because this is a legal gate: failing
		 * closed is the only safe direction when the answer is unknown.
		 *
		 * @since 1.6.0
		 *
		 * @since 2.3.1 Defaults to false while the site has no terms page or address.
		 *
		 * @param bool             $required Whether acceptance is required.
		 * @param \WP_REST_Request $request  The submission request.
		 */
		if ( ! apply_filters( 'wb_listora_require_terms_acceptance', '' !== wb_listora_get_terms_url(), $request ) ) {
			return true;
		}

		$accepted = $request->get_param( 'agree_terms' );
		$accepted = null === $accepted ? $default_value : rest_sanitize_boolean( $accepted );

		if ( ! $accepted ) {
			return new WP_Error(
				'listora_terms_required',
				// Same string the form shows, so the client can surface the
				// server's message without a second translation.
				__( 'Please accept the Terms of Service to continue.', 'wb-listora' ),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * Handle listing submission.
	 *
	 * If a listing_id is present in the body and the current user owns that listing,
	 * this routes to update_listing() instead of creating a new post.
	 */
	public function submit_listing( $request ) {
		// Honeypot check.
		$hp = $request->get_param( 'listora_hp_field' );
		if ( ! empty( $hp ) ) {
			return new WP_Error( 'listora_spam', __( 'Submission blocked.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		// Nonce check — validates when present (HTML form submissions).
		// REST API has its own CSRF protection via X-WP-Nonce header in permission_callback.
		$nonce = $request->get_param( 'listora_nonce' );
		if ( $nonce && ! wp_verify_nonce( $nonce, 'listora_submit_listing' ) ) {
			return new WP_Error( 'listora_nonce_failed', __( 'Security check failed.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		// ─── CAPTCHA verification ───
		//
		// Only on the request that takes the listing out of draft. Turnstile and
		// reCAPTCHA v2 tokens are single-use, so verifying every Save Draft spent
		// the token and refused the next save or the final Submit while the widget
		// still read Success. A draft is never public, its author is signed in,
		// and a new draft still passes the submission rate limit below.
		// update_listing() runs the same check for PUT /submit/{id}.
		if ( 'draft' !== $request->get_param( 'status' ) ) {
			$captcha_result = $this->verify_captcha( $request );
			if ( is_wp_error( $captcha_result ) ) {
				return $captcha_result;
			}
		}

		// ─── Anti-spam (Akismet + keyword + URL density) ───
		//
		// Captcha catches bots; Anti_Spam catches paid-human spammers. Admins
		// + editors are exempt by default (see Anti_Spam::check filter).
		$submission_author = wp_get_current_user();
		$antispam_result   = \WBListora\Anti_Spam::check(
			array(
				'title'        => (string) $request->get_param( 'title' ),
				'description'  => (string) $request->get_param( 'description' ),
				'author_name'  => (string) $submission_author->display_name,
				'author_email' => (string) $submission_author->user_email,
				'author_url'   => (string) ( $request->get_param( 'website' ) ?? '' ),
				'source'       => 'submission',
			)
		);
		if ( is_wp_error( $antispam_result ) ) {
			return $antispam_result;
		}

		// Edit mode: a listing_id in the body is an edit, never a new listing. It
		// must not fall through to create for anyone but the author, or an admin's
		// edit of a member's listing is duplicate-checked against itself.
		$listing_id = absint( $request->get_param( 'listing_id' ) ?? 0 );
		if ( $listing_id > 0 ) {
			if ( ! wb_listora_user_can_edit_listing( $listing_id ) ) {
				return new WP_Error( 'listora_forbidden', __( 'You do not have permission to edit this listing.', 'wb-listora' ), array( 'status' => 403 ) );
			}
			// Inject the id param so update_listing() can read it.
			$request->set_param( 'id', $listing_id );
			return $this->update_listing( $request );
		}

		// ─── Rate limiting ───
		// Centralised in \WBListora\Rate_Limiter so every public POST
		// endpoint shares the same per-user / per-IP transient counters.
		// New listings only (after the edit routing above), so saving a
		// draft or editing one's own listing never counts against the cap.
		$rate_check = \WBListora\Rate_Limiter::check( 'submission' );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$title       = wb_listora_clean_line( $request->get_param( 'title' ) );
		$description = wb_listora_clean_html( $request->get_param( 'description' ) );
		$type_slug   = sanitize_text_field( $request->get_param( 'listing_type' ) ?? '' );
		$category    = absint( $request->get_param( 'category' ) ?? 0 );
		$tags        = sanitize_text_field( $request->get_param( 'tags' ) ?? '' );

		$status = $request->get_param( 'status' ) === 'draft' ? 'draft' : $this->get_submission_status( $type_slug );

		// Refuse a disallowed feature BEFORE the listing is written. Checking
		// it at the point the terms are set would leave a created listing
		// behind alongside the 400 — a refusal that still changed the site.
		$listora_feature_check = $this->resolve_feature_terms( $request );
		if ( is_wp_error( $listora_feature_check ) ) {
			return $listora_feature_check;
		}

		$listora_meta_check = Request_Shape_Guard::refuse_list_for_single_value_fields( $request, $type_slug );
		if ( is_wp_error( $listora_meta_check ) ) {
			return $listora_meta_check;
		}

		if ( empty( $title ) ) {
			return new WP_Error( 'listora_title_required', __( 'Title is required.', 'wb-listora' ), array( 'status' => 400 ) );
		}

		// A web address is not a business name. See wb_listora_title_is_url()
		// for why this refuses only a title that IS an address, and leaves
		// names like "Booking.com" alone.
		if ( wb_listora_title_is_url( $title ) ) {
			return new WP_Error(
				'listora_title_is_url',
				__( 'Enter the name of the business or listing, not a web address.', 'wb-listora' ),
				array(
					'status' => 400,
					'field'  => 'title',
				)
			);
		}

		// Terms of Service consent is enforced here, not only in the form,
		// because client-side gates are bypassable by any REST caller.
		/*
		 * A listing must have a TYPE that exists: a typeless listing misses
		 * the type filter, its custom fields and its icon. Escape hatch:
		 * add_filter( 'wb_listora_require_listing_type', '__return_false' );
		 */
		if ( apply_filters( 'wb_listora_require_listing_type', true, $request ) ) {
			if ( '' === $type_slug ) {
				return new WP_Error(
					'listora_listing_type_required',
					__( 'Please choose a listing type.', 'wb-listora' ),
					array( 'status' => 400 )
				);
			}

			// By slug only: term_exists() also accepts a numeric term ID, which
			// wp_set_object_terms() would then store as a new type named "123".
			$listora_type_obj = \WBListora\Core\Listing_Type_Registry::instance()->get( $type_slug );
			if ( ! $listora_type_obj ) {
				return new WP_Error(
					'listora_listing_type_invalid',
					sprintf(
						/* translators: %s: submitted listing type slug. */
						__( '"%s" is not a listing type on this site.', 'wb-listora' ),
						$type_slug
					),
					array( 'status' => 400 )
				);
			}

			// A draft type is hidden from the wizard; a crafted request must
			// not be able to submit into it either.
			if ( ! $listora_type_obj->is_active() ) {
				return new WP_Error(
					'listora_listing_type_invalid',
					__( 'That listing type is not open for submissions yet.', 'wb-listora' ),
					array( 'status' => 400 )
				);
			}
		}

		if ( 'draft' !== $status ) {
			$listora_required_check = $this->missing_required_fields( $request, $type_slug ) ?? $this->subcategory_error( $request, $type_slug );
			if ( is_wp_error( $listora_required_check ) ) {
				return $listora_required_check;
			}
			$listora_plan_check = $this->plan_limits_error( $request, 0 );
			if ( $listora_plan_check ) {
				return $listora_plan_check;
			}
		}

		// Terms of Service. A draft is exempt: it publishes nothing, so consent
		// is not due yet, and the checkbox lives on the wizard's LAST step. With
		// the gate applied to drafts, every autosave fired while the member was
		// still typing returned 400 listora_terms_required into an empty catch —
		// so the draft feature was silently dead for the whole wizard, which is
		// exactly when a member needs it (leaving to buy credits, back button,
		// session timeout). Consent is still mandatory to go live: the draft ->
		// publish transition in update_listing() demands it explicitly rather
		// than defaulting to accepted.
		$terms_accepted = true;
		if ( 'draft' === $status ) {
			// A draft may be saved without consent, so it may also carry none.
			$terms_accepted = (bool) rest_sanitize_boolean( $request->get_param( 'agree_terms' ) );
		} else {
			$terms_check = $this->check_terms_acceptance( $request );
			if ( is_wp_error( $terms_check ) ) {
				return $terms_check;
			}
		}

		// Duplicate check — skip if the client has confirmed it is not a duplicate.
		$confirmed_not_duplicate = rest_sanitize_boolean( $request->get_param( 'confirmed_not_duplicate' ) );
		if ( ! $confirmed_not_duplicate ) {
			$lat = $request->get_param( 'lat' );
			$lng = $request->get_param( 'lng' );

			$duplicates = $this->check_duplicates(
				$title,
				$type_slug,
				null !== $lat ? (float) $lat : null,
				null !== $lng ? (float) $lng : null
			);

			if ( ! empty( $duplicates ) ) {
				return new WP_REST_Response(
					array(
						'code'       => 'listora_duplicate_detected',
						'message'    => __( 'Potential duplicate listing(s) found. Please confirm this is not a duplicate to proceed.', 'wb-listora' ),
						'duplicates' => $duplicates,
					),
					409
				);
			}
		} else {
			// Bypassing duplicate check requires a substantive explanation so
			// moderators can review WHY this is not actually a duplicate.
			$explanation_check = trim( (string) ( $request->get_param( 'duplicate_explanation' ) ?? '' ) );
			if ( strlen( $explanation_check ) < 20 ) {
				return new WP_Error(
					'listora_duplicate_explanation_required',
					__( 'Please explain how your listing is different from the listed duplicates (at least 20 characters).', 'wb-listora' ),
					array( 'status' => 400 )
				);
			}
		}

		// Create the post.
		$author_id = get_current_user_id();

		// A listing that goes to review or live pays the submission cost up
		// front unless a plan pays instead. A draft publishes nothing.
		if ( 'draft' !== $status && (int) $request->get_param( 'plan_id' ) <= 0 ) {
			$short = $this->submission_credits_short( $author_id, wb_listora_member_listing_cost( $author_id, 1 ) );
			if ( $short ) {
				return $short;
			}
		}

		/**
		 * Filters whether to allow creating a listing. Return WP_Error to abort.
		 *
		 * @param bool|WP_Error   $check   True to proceed, WP_Error to abort.
		 * @param string          $title   Listing title.
		 * @param WP_REST_Request $request REST request.
		 */
		$check = apply_filters( 'wb_listora_before_create_listing', true, $title, $request );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$post_data = array(
			'post_type'    => 'listora_listing',
			'post_title'   => $title,
			'post_content' => $description,
			'post_status'  => $status,
			'post_author'  => $author_id,
		);

		// Name the type at insert time, not only after it: anything gating the
		// insert on the listing's type (Pro's plan gate) sees a new post with no
		// terms yet. wp_set_object_terms() below still assigns it, since core
		// only applies tax_input for users who can assign terms.
		if ( $type_slug ) {
			$post_data['tax_input'] = array( 'listora_listing_type' => array( $type_slug ) );
		}

		// Wrap multi-step write in a transaction to prevent orphaned data.
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.

		try {
			$post_id = wp_insert_post( $post_data, true );

			if ( is_wp_error( $post_id ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
				return $post_id;
			}

			// Record the Terms of Service acceptance that got us here. Before
			// 1.6.0 nothing was written anywhere, so an accepted submission and
			// a bypassed one were indistinguishable after the fact.
			//
			// Conditional since drafts became exempt from the gate: stamping
			// this unconditionally was safe only while nothing could reach the
			// insert ungated. An unconsented draft that recorded consent would
			// be worse than the bug that motivated the exemption — the preview
			// step reads this meta to PRE-TICK the checkbox, so the member
			// would be shown their own agreement to something they never saw.
			if ( $terms_accepted && '' !== wb_listora_get_terms_url() ) {
				update_post_meta( $post_id, self::TERMS_META_KEY, current_time( 'mysql', true ) );
			}

			// Set listing type.
			if ( $type_slug ) {
				wp_set_object_terms( $post_id, $type_slug, 'listora_listing_type' );
			}

			// Set category (multi-valued; see resolve_category_terms()).
			$category_ids = $this->resolve_category_terms( $request );
			if ( null !== $category_ids ) {
				wp_set_object_terms( $post_id, $category_ids, 'listora_listing_cat' );
			}

			// Set tags.
			if ( $tags ) {
				$tag_array = array_map( 'trim', explode( ',', $tags ) );
				wp_set_object_terms( $post_id, $tag_array, 'listora_listing_tag' );
			}

			// Features (amenities).
			$feature_ids = $this->resolve_feature_terms( $request );
			if ( ! is_wp_error( $feature_ids ) && null !== $feature_ids ) {
				wp_set_object_terms( $post_id, $feature_ids, 'listora_listing_feature' );
			}

			// Set featured image.
			// Ownership-checked: a media ID is a guess away from someone
			// else's file, and the public detail response hands out its
			// uploads URL. See wb_listora_user_can_attach().
			$featured_image = absint( $request->get_param( 'featured_image' ) ?? 0 );
			if ( $featured_image > 0 && wb_listora_user_can_attach( $featured_image ) ) {
				set_post_thumbnail( $post_id, $featured_image );
				// Parent it too. set_post_thumbnail() writes _thumbnail_id and
				// nothing else, so without this the file stays "Unattached" in
				// the Media Library with an empty "Uploaded to" column.
				wb_listora_attach_media_to_listing( $post_id, array( $featured_image ) );
			}

			// Set gallery. Enforces max_gallery_images server-side so the
			// client cap cannot be bypassed via REST; excess IDs are trimmed.
			$gallery = $request->get_param( 'gallery' );
			if ( $gallery ) {
				$gallery_ids = wb_listora_filter_attachable_ids( wp_parse_id_list( $gallery ) );
				$max_gallery = max( 1, (int) wb_listora_get_setting( 'max_gallery_images', 20 ) );
				if ( count( $gallery_ids ) > $max_gallery ) {
					$gallery_ids = array_slice( $gallery_ids, 0, $max_gallery );
				}
				\WBListora\Core\Meta_Handler::set_value( $post_id, 'gallery', $gallery_ids );
				wb_listora_attach_media_to_listing( $post_id, $gallery_ids );
			}

			// Set video. A non-string value (e.g. a JSON array) is ignored.
			$video = $request->get_param( 'video' );
			$video = is_string( $video ) ? esc_url_raw( $video ) : '';
			if ( $video ) {
				\WBListora\Core\Meta_Handler::set_value( $post_id, 'video', $video );
			}

			// Save type-specific meta fields.
			$this->save_meta_fields( $post_id, $type_slug, $request );

			// Persist the user-supplied "different business" explanation when
			// they bypassed the duplicate check. Stored as post meta so admins
			// can review it during moderation. Also flag the listing so the
			// admin column can surface it without a meta_query on text.
			if ( $confirmed_not_duplicate ) {
				$explanation = wb_listora_clean_text( $request->get_param( 'duplicate_explanation' ) );
				if ( '' !== $explanation ) {
					update_post_meta( $post_id, '_listora_duplicate_explanation', $explanation );
				}
				update_post_meta( $post_id, '_listora_duplicate_confirmed', '1' );
			}

			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.

			// A deadlock inside the transaction (two submissions indexing at
			// once) makes InnoDB roll the whole thing back, post included,
			// while $wpdb only logs it. Carrying on worked on a listing that
			// no longer existed and answered with its id.
			clean_post_cache( $post_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
			if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ) ) {
				// The index tables are not all transactional: drop what the
				// lost listing wrote so search never returns it.
				foreach ( array( 'search_index', 'field_index', 'geo', 'hours' ) as $listora_table ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom plugin table, no WP API
					$wpdb->delete( $wpdb->prefix . WB_LISTORA_TABLE_PREFIX . $listora_table, array( 'listing_id' => $post_id ) );
				}
				return new WP_Error(
					'listora_submission_retry',
					__( 'Your listing could not be saved because the site was busy. Please submit it again.', 'wb-listora' ),
					array( 'status' => 503 )
				);
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
			return new WP_Error(
				'listora_submission_failed',
				$e->getMessage(),
				array( 'status' => 500 )
			);
		}

		/**
		 * Fires when a submitted listing's payment is due, BEFORE anything is announced.
		 *
		 * Pro's plan handler activates the chosen plan here (charging, or pausing the
		 * listing for credits). Free's own submission charge follows, and only then do
		 * `wb_listora_listing_submitted` and `wb_listora_after_create_listing` fire, so a
		 * listing that cannot be paid for is never announced.
		 *
		 * @since 2.1.1
		 *
		 * @param int             $post_id Post ID.
		 * @param string|false    $status  Post status.
		 * @param WP_REST_Request $request Request.
		 * @param array           $context Empty for a member's own submission.
		 */
		do_action( 'wb_listora_listing_payment_due', $post_id, $status, $request, array() );

		// Charge now that Pro's plan handler has run (a plan listing costs 0
		// here). A draft pays when it is submitted. Nothing is announced before this.
		if ( 'draft' !== $status && ! \WBListora\Core\Charge::submission( (int) $post_id ) ) {
			// Lost a race with another spend: keep the work, not the listing.
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			);
			$short = $this->submission_credits_short( $author_id, wb_listora_listing_submission_cost( $post_id ) );
			if ( $short ) {
				$short->add_data( array_merge( (array) $short->get_error_data(), array( 'listing_id' => $post_id ) ) );
				return $short;
			}
		}

		// `wb_listora_listing_submitted`, unless the listing is held for credits.
		\WBListora\Core\Charge::announce_submitted( (int) $post_id, $request );

		/**
		 * Fires after a listing is created via the submission form.
		 *
		 * @param int             $post_id Post ID.
		 * @param WP_REST_Request $request REST request.
		 */
		do_action( 'wb_listora_after_create_listing', $post_id, $request );

		// Re-read post status. Pro's plan-on-submit handler may have flipped
		// the listing to `listora_payment` if credit deduction failed — the
		// vendor must be told their listing is paused right here in the
		// submission response, not discover it later by hunting through
		// their dashboard. The status_now is the source of truth for the
		// success message.
		$status_now = get_post_status( $post_id );

		$response_data = array(
			'id'     => $post_id,
			'status' => $status_now,
			'url'    => get_permalink( $post_id ),
		);

		$response_data['paused']  = 'listora_payment' === $status_now;
		$response_data['message'] = self::submission_message( $status_now );

		/**
		 * Filters the listing submission REST response data.
		 *
		 * Pro's Pricing_Plans hooks into this filter to attach pending
		 * plan context (`pending_plan_id`, `plan_name`, `credits_required`,
		 * `current_balance`, `credits_short`) when the listing is paused.
		 *
		 * @param array           $response_data Response data.
		 * @param \WP_Post        $post          Post object.
		 * @param WP_REST_Request $request       REST request.
		 */
		$response_data = apply_filters( 'wb_listora_rest_prepare_listing', $response_data, get_post( $post_id ), $request );

		return new WP_REST_Response( $response_data, 201 );
	}

	/**
	 * The 402 a member gets when their balance does not cover a cost.
	 *
	 * Same shape as the Featured upgrade and renewal refusals.
	 *
	 * @since 1.9.0
	 *
	 * @param int $user_id Member.
	 * @param int $cost    Credits due.
	 * @return \WP_Error|null Null when the balance covers it (or nothing is due).
	 */
	private function submission_credits_short( $user_id, $cost ) {
		if ( $cost <= 0 ) {
			return null;
		}
		$balance = wb_listora_credit_balance( (int) $user_id );
		if ( $balance >= $cost ) {
			return null;
		}

		return new WP_Error(
			'insufficient_credits',
			sprintf(
				/* translators: 1: credits required, 2: current balance */
				_n( 'Submitting a listing costs %1$s credit and you have %2$s. Buy credits, then submit again.', 'Submitting a listing costs %1$s credits and you have %2$s. Buy credits, then submit again.', wb_listora_plural_n( $cost ), 'wb-listora' ),
				wb_listora_format_credits( $cost ),
				wb_listora_format_credits( $balance )
			),
			array(
				'status'          => 402,
				'required'        => $cost,
				'balance'         => $balance,
				'credits_buy_url' => wb_listora_get_credits_return_url(),
			)
		);
	}

	/**
	 * What to tell the member after a submission, by the status it ended in.
	 *
	 * @param string|false $status Listing status after the submission (false if unknown).
	 * @return string
	 */
	private static function submission_message( $status ) {
		switch ( $status ) {
			case 'listora_payment':
				return __( 'Listing saved. It will activate as soon as you top up enough credits to cover the selected plan.', 'wb-listora' );
			case 'draft':
				return __( 'Draft saved.', 'wb-listora' );
			case 'publish':
				return __( 'Your listing is live.', 'wb-listora' );
			default:
				return __( 'Your listing was submitted and is waiting for review. We will email you when it is approved.', 'wb-listora' );
		}
	}

	/**
	 * Verify the request's CAPTCHA once.
	 *
	 * POST /submit with a listing_id is checked in submit_listing() and then
	 * routed here; a second siteverify call on the same single-use token would
	 * be refused, so a request that already passed is not sent again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	private function verify_captcha( $request ) {
		if ( $this->captcha_passed === $request ) {
			return true;
		}
		$result = \WBListora\Captcha::verify(
			sanitize_text_field( (string) ( $request->get_param( 'listora_captcha_token' ) ?? '' ) ),
			sanitize_text_field( (string) ( $request->get_param( 'listora_captcha_provider' ) ?? '' ) )
		);
		if ( true === $result ) {
			$this->captcha_passed = $request;
		}
		return $result;
	}

	/**
	 * Update an existing listing.
	 */
	public function update_listing( $request ) {
		// Nonce check — same nonce used for the submission form.
		$nonce = $request->get_param( 'listora_nonce' );
		if ( $nonce && ! wp_verify_nonce( $nonce, 'listora_submit_listing' ) ) {
			return new WP_Error( 'listora_nonce_failed', __( 'Security check failed.', 'wb-listora' ), array( 'status' => 403 ) );
		}

		$post_id = $request->get_param( 'id' );
		$post    = get_post( $post_id );

		if ( ! $post || 'listora_listing' !== $post->post_type ) {
			return new WP_Error( 'listora_not_found', __( 'Listing not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}

		// The edit form re-posts every file on the listing, including ones an
		// admin added; those stay.
		wb_listora_keep_listing_media( (int) $post_id );

		/**
		 * Filters whether to allow updating a listing. Return WP_Error to abort.
		 *
		 * @param bool|WP_Error   $check      True to proceed, WP_Error to abort.
		 * @param int             $post_id    Post ID.
		 * @param WP_REST_Request $request    REST request.
		 */
		$check = apply_filters( 'wb_listora_before_update_listing', true, $post_id, $request );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		// Same pre-write refusal as the create path. Without it an edit that
		// carried a disallowed feature returned 200 with the features simply
		// not applied — the silent drop, one entry point further along.
		$listora_feature_check = $this->resolve_feature_terms( $request );
		if ( is_wp_error( $listora_feature_check ) ) {
			return $listora_feature_check;
		}

		// An edit does not change the type, so the meta fields it may carry are the
		// listing's own; the submitted type is used only for a listing that has none.
		$types     = wp_get_object_terms( $post_id, 'listora_listing_type', array( 'fields' => 'slugs' ) );
		$type_slug = ! is_wp_error( $types ) && ! empty( $types ) ? $types[0] : sanitize_title( (string) ( $request->get_param( 'listing_type' ) ?? '' ) );

		$listora_meta_check = Request_Shape_Guard::refuse_list_for_single_value_fields( $request, $type_slug );
		if ( is_wp_error( $listora_meta_check ) ) {
			return $listora_meta_check;
		}

		// Terms of Service. Defaulted true here: an edit that never mentions
		// the field is an edit, not a fresh acceptance, and refusing those
		// would break every partial update. An explicit `false` — which is what
		// the edit form posts when the box is unticked — is still refused.
		//
		// The draft -> live transition is the exception and defaults to REFUSED.
		// Drafts are exempt from the gate on create, so this is the first and
		// only point at which the submitter's consent is due; defaulting it to
		// accepted here would publish a listing whose author never agreed to
		// anything, by saving a draft and then submitting it.
		$terms_default = ! ( 'draft' === $post->post_status && 'draft' !== $request->get_param( 'status' ) )
			// The Terms are the member's agreement; an admin or moderator editing
			// is not asked (the edit form shows them no box either).
			|| current_user_can( 'edit_others_listora_listings' );
		$terms_check = $this->check_terms_acceptance( $request, $terms_default );
		if ( is_wp_error( $terms_check ) ) {
			return $terms_check;
		}

		// Stamp the acceptance when a draft is the one being taken live. Only
		// the create path recorded this, so a listing that started as an exempt
		// draft would go public with no record of consent anywhere — the very
		// audit gap the meta key was introduced to close.
		// An explicit acceptance on any update counts too: a listing with no
		// consent on file (made in wp-admin, imported) was asked again on every
		// edit because ticking the box was never recorded.
		$terms_given = ! $terms_default || wp_validate_boolean( $request->get_param( 'agree_terms' ) );
		if ( $terms_given && '' !== wb_listora_get_terms_url() && ! get_post_meta( $post_id, self::TERMS_META_KEY, true ) ) {
			update_post_meta( $post_id, self::TERMS_META_KEY, current_time( 'mysql', true ) );
		}

		$update_data = array( 'ID' => $post_id );

		$title = $request->get_param( 'title' );
		if ( null !== $title ) {
			if ( '' === trim( wb_listora_clean_line( $title ) ) ) {
				return new WP_Error( 'listora_title_required', __( 'Title is required.', 'wb-listora' ), array( 'status' => 400 ) );
			}
			// Same check as the create path. Without it here, editing is a
			// second way to the same result — which is how a guard on one
			// route and not the other reads as fixed while the gap stays open.
			if ( wb_listora_title_is_url( $title ) ) {
				return new WP_Error(
					'listora_title_is_url',
					__( 'Enter the name of the business or listing, not a web address.', 'wb-listora' ),
					array(
						'status' => 400,
						'field'  => 'title',
					)
				);
			}

			$update_data['post_title'] = wb_listora_clean_line( $title );
		}

		$description = $request->get_param( 'description' );
		// The form's textarea shows the stored content as plain text, so an
		// untouched description comes back equal to that text: keep the original
		// markup (headings, lists, bold) instead of flattening it on an unrelated edit.
		if ( null !== $description
			&& trim( str_replace( "\r\n", "\n", (string) $description ) ) !== wb_listora_description_for_textarea( (string) $post->post_content )
		) {
			$update_data['post_content'] = wb_listora_clean_html( $description );
		}

		// Publish a still-draft listing when the caller submits it (i.e. is
		// not explicitly re-saving as a draft). Without this, "Publish" on a
		// saved draft only rewrote title/content and left post_status = draft,
		// so the listing never went live. Resolve the target state with the
		// same moderation-aware logic as a new submission (auto-approve →
		// publish, otherwise → pending). Never downgrade an already-live
		// listing here — only transition out of draft.
		// Distinguish a draft being PUBLISHED (submitted) from a re-save as draft
		// or an edit to an already-live listing. Only the publish transition
		// runs the monetization path below, so an already-live listing is never
		// re-charged or downgraded through this endpoint.
		$was_draft = ( 'draft' === $post->post_status );
		$was_rejected = 'listora_rejected' === $post->post_status;
		// Only a draft can be saved as one, and a rejected listing keeps its status when it is only
		// saved (Buy Credits does that). On any other listing "draft" is ignored, so it never skips
		// the checks below.
		$saving_as_draft = ( $was_draft || $was_rejected ) && 'draft' === $request->get_param( 'status' );
		// A member who corrects a rejected listing is submitting it again. A moderator's
		// edit decides nothing: they approve it with the moderation buttons.
		$resubmits            = $was_rejected && ! $saving_as_draft && ! current_user_can( 'edit_others_listora_listings' );
		$is_submit_transition = $resubmits || ( $was_draft && ! $saving_as_draft );

		// Taking a draft live is the request that proves a person: drafts skip
		// CAPTCHA, so PUT /submit/{id} must not publish one without it.
		if ( $is_submit_transition ) {
			$captcha_result = $this->verify_captcha( $request );
			if ( is_wp_error( $captcha_result ) ) {
				return $captcha_result;
			}
		}

		if ( ! $saving_as_draft ) {
			$listora_type_slug      = (string) \WBListora\Core\Listing_Type_Registry::instance()->get_for_post( (int) $post_id )?->get_slug();
			$listora_required_check = $this->missing_required_fields( $request, $listora_type_slug, (int) $post_id, $is_submit_transition )
				?? $this->subcategory_error( $request, $listora_type_slug, (int) $post_id, $is_submit_transition );
			if ( is_wp_error( $listora_required_check ) ) {
				return $listora_required_check;
			}
			$listora_plan_check = $this->plan_limits_error( $request, (int) $post_id );
			if ( $listora_plan_check ) {
				return $listora_plan_check;
			}
		}

		if ( $was_draft ) {
			$update_data['post_status'] = $saving_as_draft
				? 'draft'
				: $this->get_submission_status( (int) $post_id );
		} elseif ( $resubmits ) {
			// Always back to review, also where new listings go live by themselves: a person refused this one.
			$update_data['post_status'] = 'pending';
		}

		// Submitting a saved draft pays like a new submission. Fail fast here
		// when no plan was chosen; the charge itself runs after Pro's plan
		// handler (below), so a request plan_id alone never waives it.
		if ( $is_submit_transition && (int) $request->get_param( 'plan_id' ) <= 0 ) {
			$short = $this->submission_credits_short( (int) $post->post_author, wb_listora_listing_submission_cost( $post_id ) );
			if ( $short ) {
				return $short;
			}
		}

		// One transaction for the whole field write. A failure part-way (a deadlock,
		// a filter that throws) used to leave the title and status saved and the terms
		// and meta not, answer 500, and re-fire the update hooks on the retry. The
		// index tables are not all transactional; the next save re-indexes them.
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
		try {
			$this->write_listing_fields( (int) $post_id, $update_data, $request, $type_slug );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control has no WP API.
			clean_post_cache( $post_id );
			return new WP_Error( 'listora_update_failed', __( 'Your listing could not be saved. Nothing was changed.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		clean_post_cache( $post_id );

		// A draft going live must run the SAME plan/credit path as a fresh
		// submission. Without this, a vendor could save a plan-gated listing as
		// a draft (no charge), then Publish it live with no credit hold and no
		// plan activation — a revenue bypass on monetized (Free+Pro) sites.
		// Firing the canonical submission hook AFTER the plan meta is saved lets
		// Pro's Pricing_Plans hold/deduct credits and, when the balance is
		// short, flip the listing to `listora_payment` (paused) exactly as it
		// would for a brand-new submission. Editing an already-live listing
		// never sets $is_submit_transition, so it is never re-charged.
		$submit_status = get_post_status( $post_id );
		$announce      = $is_submit_transition && 'pending_verification' !== $submit_status;
		if ( $announce ) {
			/** This action is documented in this file (create path). */
			do_action( 'wb_listora_listing_payment_due', $post_id, $submit_status, $request, array() );
		}

		// Charge now that Pro's plan handler has run (a real plan costs 0 here), same as
		// the create path. Nothing is announced before this.
		if ( $is_submit_transition && ! \WBListora\Core\Charge::submission( (int) $post_id ) ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			);
			$short = $this->submission_credits_short( (int) $post->post_author, wb_listora_listing_submission_cost( $post_id ) );
			if ( $short ) {
				$short->add_data( array_merge( (array) $short->get_error_data(), array( 'listing_id' => $post_id ) ) );
				return $short;
			}
		}

		if ( $announce ) {
			// 4th arg $context — empty array = user-driven submission (matches
			// the create path; migration/import paths pass a source to opt out).
			\WBListora\Core\Charge::announce_submitted( (int) $post_id, $request );
		}

		/**
		 * Fires after a listing is updated from the frontend.
		 *
		 * @param int             $post_id Post ID.
		 * @param string|false    $status  Post status.
		 * @param WP_REST_Request $request Request.
		 */
		do_action( 'wb_listora_listing_updated', $post_id, get_post_status( $post_id ), $request );

		/**
		 * Fires after a listing is updated via the submission form.
		 *
		 * @param int             $post_id Post ID.
		 * @param WP_REST_Request $request REST request.
		 */
		do_action( 'wb_listora_after_update_listing', $post_id, $request );

		// Re-read status: Pro's plan-on-submit handler may have flipped the
		// listing to `listora_payment` when credits were short, so the vendor is
		// told their listing is paused right here instead of discovering it later.
		$status_now    = get_post_status( $post_id );
		$response_data = array(
			'id'        => $post_id,
			'status'    => $status_now,
			'url'       => get_permalink( $post_id ),
			// Submitting a saved draft or a corrected rejected listing is a submission, not an edit.
			'message'   => $is_submit_transition ? self::submission_message( $status_now ) : __( 'Your listing has been updated.', 'wb-listora' ),
			'submitted' => (bool) $is_submit_transition,
		);

		if ( 'listora_payment' === $status_now ) {
			$response_data['paused']  = true;
			$response_data['message'] = self::submission_message( $status_now );
		}

		/**
		 * Filters the listing update REST response data.
		 *
		 * @param array           $response_data Response data.
		 * @param \WP_Post        $post          Post object.
		 * @param WP_REST_Request $request       REST request.
		 */
		$response_data = apply_filters( 'wb_listora_rest_prepare_listing', $response_data, get_post( $post_id ), $request );

		return new WP_REST_Response( $response_data, 200 );
	}

	/**
	 * REST endpoint: check for duplicate listings before submission.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function check_duplicate_endpoint( $request ) {
		$title = wb_listora_clean_line( $request->get_param( 'title' ) );
		$type  = sanitize_text_field( $request->get_param( 'type' ) ?? '' );
		$lat   = $request->get_param( 'lat' );
		$lng   = $request->get_param( 'lng' );

		$lat = null !== $lat ? (float) $lat : null;
		$lng = null !== $lng ? (float) $lng : null;

		$duplicates = $this->check_duplicates( $title, $type, $lat, $lng );

		return new WP_REST_Response(
			array(
				'duplicates' => $duplicates,
				'has_match'  => ! empty( $duplicates ),
			),
			200
		);
	}

	/**
	 * Check for potential duplicate listings by title similarity and geo proximity.
	 *
	 * Phase 1: Title similarity — compares against existing listings of the same type.
	 * Phase 2: Geo proximity — if lat/lng provided and no title matches, checks within 100m.
	 *
	 * @param string     $title Listing title.
	 * @param string     $type  Listing type slug.
	 * @param float|null $lat   Latitude.
	 * @param float|null $lng   Longitude.
	 * @return array Array of potential duplicate listings.
	 */
	private function check_duplicates( $title, $type, $lat = null, $lng = null ) {
		global $wpdb;

		$duplicates = array();

		if ( empty( $title ) ) {
			return $duplicates;
		}

		// A listing waiting for review counts only when it is the submitter's own, so the check cannot be
		// used to read other members' titles. An own draft never counts: it is the listing being written.
		$author = get_current_user_id();

		// Phase 1: Title similarity — use SQL LIKE for initial filtering, then refine with similar_text.
		// This avoids loading 100 rows and doing O(n) string comparisons in PHP.
		$like_title = '%' . $wpdb->esc_like( $title ) . '%';

		if ( $type ) {
			$existing = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
					INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
					INNER JOIN {$wpdb->terms} t ON tt.term_id = t.term_id
					WHERE p.post_type = 'listora_listing'
					AND ( p.post_status = 'publish' OR ( p.post_status = 'pending' AND p.post_author = %d ) )
					AND tt.taxonomy = 'listora_listing_type'
					AND t.slug = %s
					AND p.post_title LIKE %s
					LIMIT 20",
					$author,
					$type,
					$like_title
				)
			);
		} else {
			$existing = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_title FROM {$wpdb->posts} p
					WHERE p.post_type = 'listora_listing'
					AND ( p.post_status = 'publish' OR ( p.post_status = 'pending' AND p.post_author = %d ) )
					AND p.post_title LIKE %s
					LIMIT 20",
					$author,
					$like_title
				)
			);
		}

		if ( $existing ) {
			$title_lower = strtolower( $title );

			foreach ( $existing as $post ) {
				similar_text( $title_lower, strtolower( $post->post_title ), $percent );

				if ( $percent > 80 ) {
					$duplicates[] = array(
						'id'         => (int) $post->ID,
						'title'      => wb_listora_decode_text( $post->post_title ), // The form prints it with textContent.
						'similarity' => round( $percent ),
						'url'        => get_permalink( $post->ID ),
					);
				}
			}
		}

		// Phase 2: If lat/lng provided, check for nearby listings with similar names.
		if ( null !== $lat && null !== $lng && empty( $duplicates ) ) {
			// The geo table columns are listing_id / lat / lng (see
			// class-activator.php geo schema). The earlier query referenced
			// post_id / latitude / longitude — columns that do not exist — so
			// the proximity guard silently errored and never ran. listing_id is
			// aliased to post_id so the result-row reads below stay unchanged.
			$nearby = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT g.listing_id AS post_id, p.post_title,
					( 6371000 * acos(
						cos( radians( %f ) ) * cos( radians( g.lat ) )
						* cos( radians( g.lng ) - radians( %f ) )
						+ sin( radians( %f ) ) * sin( radians( g.lat ) )
					) ) AS distance
					FROM {$wpdb->prefix}listora_geo g
					INNER JOIN {$wpdb->posts} p ON g.listing_id = p.ID
					WHERE ( p.post_status = 'publish' OR ( p.post_status = 'pending' AND p.post_author = %d ) )
					HAVING distance < 100
					ORDER BY distance
					LIMIT 5",
					$lat,
					$lng,
					$lat,
					$author
				)
			);

			if ( $nearby ) {
				$title_lower = strtolower( $title );

				foreach ( $nearby as $near ) {
					similar_text( $title_lower, strtolower( $near->post_title ), $percent );

					if ( $percent > 60 ) {
						$duplicates[] = array(
							'id'         => (int) $near->post_id,
							'title'      => wb_listora_decode_text( $near->post_title ),
							'similarity' => round( $percent ),
							'distance'   => round( (float) $near->distance ),
							'url'        => get_permalink( $near->post_id ),
						);
					}
				}
			}
		}

		return $duplicates;
	}

	/**
	 * Every field's value as this request leaves it: the value sent, else the one already stored.
	 * What a field's condition is judged against, for both the required check and the write.
	 *
	 * @param \WBListora\Core\Listing_Type $type    Listing type.
	 * @param WP_REST_Request               $request Request.
	 * @param int                           $post_id Existing listing, or 0.
	 * @return array<string, mixed>
	 */
	private function field_values( $type, $request, $post_id ) {
		$params = $request->get_params();
		$values = array();
		foreach ( $type->get_all_fields() as $field ) {
			$key = $field->get_key();
			if ( array_key_exists( 'meta_' . $key, $params ) ) {
				$values[ $key ] = $params[ 'meta_' . $key ];
			} elseif ( $post_id ) {
				$values[ $key ] = \WBListora\Core\Meta_Handler::get_value( $post_id, $key );
			}
		}

		// The category the request sets, else the one stored.
		$cats = $this->resolve_category_terms( $request, (int) $post_id );
		$values[ \WBListora\Core\Field::CATEGORY_SOURCE ] = null !== $cats
			? \WBListora\Core\Field::category_condition_values( (array) $cats )
			: ( $post_id ? \WBListora\Core\Field::category_condition_values_for( (int) $post_id ) : array() );

		return $values;
	}

	/**
	 * The plan a submission is on: the one picked now, else the listing's own.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id Listing, or 0 for a new one.
	 * @return int
	 */
	private function plan_id( $request, int $post_id ): int {
		$picked = absint( $request->get_param( 'plan_id' ) );
		return $picked ? $picked : ( $post_id ? (int) get_post_meta( $post_id, '_listora_plan_id', true ) : 0 );
	}

	/**
	 * Refuse photos or a description over the plan's limits (Entitlements::check()).
	 *
	 * Only new content is refused. The edit form sends every photo and the description on each
	 * save, so what is already stored is not counted again: after a move to a smaller plan the
	 * owner can still fix a typo, and the extra stays hidden.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id Listing, or 0 for a new one.
	 * @return WP_Error|null
	 */
	private function plan_limits_error( $request, int $post_id ): ?WP_Error {
		$plan_id = $this->plan_id( $request, $post_id );
		if ( ! $plan_id ) {
			return null;
		}
		$gallery  = $request->get_param( 'gallery' );
		$featured = $request->get_param( 'featured_image' );
		$photos   = null;
		if ( null !== $gallery || null !== $featured ) {
			$old_featured = $post_id ? (int) get_post_thumbnail_id( $post_id ) : 0;
			$old_gallery  = $post_id ? wp_parse_id_list( (array) \WBListora\Core\Meta_Handler::get_value( $post_id, 'gallery', array() ) ) : array();
			$new_featured = null !== $featured ? absint( $featured ) : $old_featured;
			$new_gallery  = null !== $gallery ? wp_parse_id_list( $gallery ) : $old_gallery;
			$added        = array_diff( array_filter( array_merge( array( $new_featured ), $new_gallery ) ), array_merge( array( $old_featured ), $old_gallery ) );
			if ( $added ) {
				$photos = ( $new_featured ? 1 : 0 ) + count( $new_gallery );
			}
		}
		$description = $request->get_param( 'description' );
		if ( null !== $description && $post_id ) {
			$plain = static fn( $text ) => preg_replace( '/\s+/', ' ', trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES ) ) ); // decode-ok: tags stripped first; used only to compare two texts.
			if ( $plain( wb_listora_clean_html( $description ) ) === $plain( get_post_field( 'post_content', $post_id, 'raw' ) ) ) {
				$description = null;
			}
		}
		return \WBListora\Core\Entitlements::check( $plan_id, $photos, null === $description ? null : wb_listora_clean_html( $description ) );
	}

	/**
	 * Refuse a submission that leaves out a field its listing type requires.
	 *
	 * The form marks these fields required in HTML, which no REST caller (the app, an import, an
	 * integration) is bound by, so the rule is enforced here once for create and update. A field a
	 * condition hides is not required, judged by Field::check_conditional() like the form. Drafts are
	 * never checked: a draft may be incomplete.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param string          $type_slug Listing type slug.
	 * @param int             $post_id   Existing listing, or 0 for a new one. A value already stored counts as given.
	 * @param bool            $all       True to require every field (a submission); false to refuse only a field the request itself empties (an edit of a live listing, so a legacy listing is not locked out of unrelated edits).
	 * @return WP_Error|null
	 */
	private function missing_required_fields( $request, $type_slug, $post_id = 0, $all = true ) {
		$type = $type_slug ? \WBListora\Core\Listing_Type_Registry::instance()->get( $type_slug ) : null;
		if ( ! $type ) {
			return null;
		}

		$sent = array();
		foreach ( array_keys( $request->get_params() ) as $param ) {
			if ( 0 === strpos( (string) $param, 'meta_' ) ) {
				$sent[] = substr( (string) $param, 5 );
			}
		}
		$missing = $type->missing_required_fields( $this->field_values( $type, $request, $post_id ), $all ? null : $sent );
		// A field the plan hides is not asked for.
		foreach ( \WBListora\Core\Entitlements::locked( \WBListora\Core\Entitlements::for_plan( $this->plan_id( $request, (int) $post_id ) ), array_keys( $missing ) ) as $locked ) {
			unset( $missing[ $locked ] );
		}

		if ( ! $missing ) {
			return null;
		}

		return new WP_Error(
			'listora_required_fields',
			/* translators: %s: comma-separated field labels. */
			sprintf( __( 'Please fill in: %s.', 'wb-listora' ), implode( ', ', $missing ) ),
			array(
				'status' => 400,
				'fields' => array_keys( $missing ),
			)
		);
	}

	/**
	 * Refuse a category that still needs a subcategory, while the owner requires one.
	 *
	 * Judges what the request picks, not the categories an edit keeps: the form shows one, so the
	 * member could never correct the others.
	 *
	 * @param WP_REST_Request $request   Request.
	 * @param string          $type_slug Listing type slug.
	 * @param int             $post_id   Existing listing, or 0 for a new one.
	 * @param bool            $going_live True when a draft is submitted: the stored categories count when none are sent.
	 * @return WP_Error|null
	 */
	private function subcategory_error( $request, $type_slug, int $post_id = 0, bool $going_live = false ): ?WP_Error {
		$picked = $this->sanitize_category_ids( $request->get_param( 'categories' ) ?? array( $request->get_param( 'category' ) ) );
		if ( ! $picked && $going_live ) {
			$picked = (array) wp_get_object_terms( $post_id, 'listora_listing_cat', array( 'fields' => 'ids' ) );
		}

		return wb_listora_subcategory_error( $picked, $type_slug ? \WBListora\Core\Listing_Type_Registry::instance()->get( $type_slug ) : null, $post_id );
	}

	/**
	 * Save type-specific meta fields from the request.
	 */
	private function save_meta_fields( $post_id, $type_slug, $request ) {
		if ( ! $type_slug ) {
			return;
		}

		$registry = \WBListora\Core\Listing_Type_Registry::instance();
		$type     = $registry->get( $type_slug );

		if ( ! $type ) {
			return;
		}

		$all_params = $request->get_params();
		$values     = $this->field_values( $type, $request, (int) $post_id );

		foreach ( $type->get_all_fields() as $field ) {
			$param_key = 'meta_' . $field->get_key();

			// A field its condition hides holds no value: a stale answer to a question the form no
			// longer asks (a Rent price on a listing switched to Sale) would otherwise stay on the
			// listing, in search and in the API.
			if ( ! $field->check_conditional( $values ) ) {
				delete_post_meta( $post_id, WB_LISTORA_META_PREFIX . $field->get_key() );
				continue;
			}

			if ( ! isset( $all_params[ $param_key ] ) ) {
				continue;
			}

			$value    = $all_params[ $param_key ];
			$sanitize = $field->get_sanitize_callback();

			if ( is_callable( $sanitize ) ) {
				$value = call_user_func( $sanitize, $value );
			}

			\WBListora\Core\Meta_Handler::set_value( $post_id, $field->get_key(), $value );

		}
	}

	/**
	 * REST: resend verification email.
	 *
	 * Accepts `{ listing_id, email? }`. When the listing is owned by a
	 * logged-in user we trust the cookie. For guests we require the email
	 * address to match the listing author.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function resend_verification_endpoint( $request ) {
		// F-02: per-IP rate limit on top of the per-listing 5-min cooldown
		// inside Email_Verification::resend_verification. The existing
		// per-listing cooldown blocks spam against a single listing; this
		// IP cap stops an attacker from probing many listing IDs in
		// sequence (a 403 from the email-match gate still costs DB queries).
		$gate = \WBListora\Rate_Limiter::check( 'resend_verification' );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$listing_id = absint( $request->get_param( 'listing_id' ) );
		$email      = sanitize_email( $request->get_param( 'email' ) ?? '' );

		$post = $listing_id ? get_post( $listing_id ) : null;

		if ( ! $post || 'listora_listing' !== $post->post_type ) {
			return new WP_REST_Response(
				array(
					'sent'  => false,
					'error' => 'not_found',
				),
				404
			);
		}

		// Authorize BEFORE revealing the listing's verification state. Either the
		// logged-in author OR a guest who supplies the matching author email may
		// proceed. Doing the ownership gate first is what stops this endpoint
		// being an enumeration oracle: a non-owner gets the same 403 whether the
		// listing is a pending (unverified) guest submission or an already-live
		// listing, so probing IDs no longer reveals which ones are unverified.
		// (A missing author collapses into the same 403 for the same reason.)
		$author      = get_user_by( 'id', (int) $post->post_author );
		$is_owner    = $author && is_user_logged_in() && get_current_user_id() === (int) $author->ID;
		$email_match = $author && $email && strtolower( $email ) === strtolower( $author->user_email );

		if ( ! $is_owner && ! $email_match ) {
			return new WP_REST_Response(
				array(
					'sent'  => false,
					'error' => 'forbidden',
				),
				403
			);
		}

		// Only an authorized requester reaches the verification-state check.
		if ( ! \WBListora\Workflow\Email_Verification::is_pending_verification( $listing_id ) ) {
			return new WP_REST_Response(
				array(
					'sent'  => false,
					'error' => 'not_pending',
				),
				400
			);
		}

		$result   = \WBListora\Workflow\Email_Verification::resend_verification( $listing_id );
		$status   = ! empty( $result['sent'] ) ? 200 : ( 'rate_limited' === ( $result['error'] ?? '' ) ? 429 : 400 );
		$response = new WP_REST_Response( $result, $status );
		if ( 429 === $status && ! empty( $result['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) (int) $result['retry_after'] );
		}

		return $response;
	}

	/**
	 * REST: verify an email-verification token.
	 *
	 * Mirror of the public /?listora-verify=1 URL — apps and SPAs can call
	 * this directly and avoid HTML.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function verify_endpoint( $request ) {
		// Throttle by IP so the listing/token lookup can't be used to probe
		// listing IDs in sequence (the different 404 / not-pending / verified
		// responses would otherwise leak which IDs exist).
		$gate = \WBListora\Rate_Limiter::check( 'verify_email' );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		$confirmed = \WBListora\Workflow\Email_Verification::confirm(
			absint( $request->get_param( 'listing_id' ) ),
			(string) $request->get_param( 'token' ),
			$request
		);

		if ( is_wp_error( $confirmed ) ) {
			return new WP_REST_Response(
				array(
					'verified' => false,
					'error'    => $confirmed->get_error_code(),
				),
				(int) ( $confirmed->get_error_data()['status'] ?? 400 )
			);
		}

		return new WP_REST_Response(
			array(
				'verified'   => true,
				'status'     => $confirmed['status'],
				'listing_id' => $confirmed['listing_id'],
				'url'        => get_permalink( $confirmed['listing_id'] ),
			),
			200
		);
	}

	/**
	 * Determine the post status for a new submission.
	 *
	 * @param int|string $listing_or_type Listing ID (edit) or type slug (create).
	 */
	private function get_submission_status( $listing_or_type ) {
		// A listing a person refused goes back to a person, also after it was a draft in between.
		if ( is_int( $listing_or_type ) && \WBListora\Workflow\Status_Manager::was_refused( $listing_or_type ) && ! current_user_can( 'edit_others_listora_listings' ) ) {
			return 'pending';
		}

		if ( 'auto' === wb_listora_listing_moderation( $listing_or_type ) ) {
			return 'publish';
		}

		if ( current_user_can( 'publish_listora_listings' ) ) {
			return 'publish';
		}

		return 'pending';
	}
}
