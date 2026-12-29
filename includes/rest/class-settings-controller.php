<?php
/**
 * REST Settings Controller.
 *
 * @package WBListora\REST
 */

namespace WBListora\REST;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Provides settings endpoints for admin and public map config.
 */
class Settings_Controller extends WP_REST_Controller {

	/** Settings holding a key; a reader sees only that one is set. */
	private const SECRETS = array( 'captcha_secret_key', 'google_maps_key', 'kakao_maps_key', 'naver_maps_key', 'amap_maps_key', 'amap_security_code' );
	private const HIDDEN  = '********';

	protected $namespace = WB_LISTORA_REST_NAMESPACE;
	protected $rest_base = 'settings';

	/**
	 * Version of the /settings/app-config payload contract.
	 *
	 * Bump only when the shape changes in a way a shipped client cannot
	 * tolerate (a key removed or re-typed); additive keys and more-correct
	 * values within a field's domain are not a bump. Versions
	 * `/settings/app-config` only. The rule is also in `docs/REST-API.md`.
	 *
	 * @since 1.2.3
	 * @var int
	 */
	const APP_CONTRACT_VERSION = 1;

	/**
	 * Register routes.
	 */
	public function register_routes() {
		// GET /settings — all settings (admin only).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_all_settings' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'reset_settings' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
					'args'                => array(
						'keys'    => array(
							'description' => __( 'Only these wb_listora_settings keys (one settings tab). Empty resets everything.', 'wb-listora' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'default'     => array(),
						),
						'options' => array(
							'description' => __( 'Only these standalone options, when they are on the reset list.', 'wb-listora' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'default'     => array(),
						),
					),
				),
			)
		);

		// GET /settings/maps — public map config (provider, API key for frontend).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/maps',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_map_settings' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		// GET /settings/app-config — public bootstrap payload for native apps.
		// Returns only non-sensitive keys an app needs at startup so it doesn't
		// hardcode per_page, currency, or mode.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/app-config',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_app_config' ),
					'permission_callback' => '__return_true',
					'listora_etag'        => true,
				),
			)
		);

		// GET /settings/export — download settings as JSON.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/export',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'export_settings' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
				),
			)
		);

		// POST /settings/import — upload JSON to replace settings.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/import',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import_settings' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
					'args'                => array(
						'settings' => array(
							'type'                 => 'object',
							'additionalProperties' => true,
							'description'          => __( 'The "settings" part of an export, or some of it.', 'wb-listora' ),
						),
					),
				),
			)
		);

		// GET /settings/notifications/preview — one email as it would be sent,
		// with sample values; nothing is mailed or logged.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications/preview',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'preview_notification' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
					'args'                => array(
						'event_key' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		// POST /settings/notifications/test — admin-only test send.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications/test',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_test_notification' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
					'args'                => array(
						'event_key'       => array(
							'type'     => 'string',
							'required' => true,
						),
						'recipient_email' => array(
							'type'     => 'string',
							'required' => false,
						),
					),
				),
			)
		);

		// GET /settings/notifications/log — paginated send activity.
		// DELETE /settings/notifications/log — clear the log.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications/log',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_notification_log' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 25,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear_notification_log' ),
					'permission_callback' => array( $this, 'manage_settings_permissions' ),
				),
			)
		);

		// GET /settings/notifications/log/export — full log as CSV download.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications/log/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export_notification_log' ),
				'permission_callback' => array( $this, 'manage_settings_permissions' ),
			)
		);

		// POST /settings/notifications/log/retention — update retention policy.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notifications/log/retention',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_notification_retention' ),
				'permission_callback' => array( $this, 'manage_settings_permissions' ),
				'args'                => array(
					'days' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Permission check: manage_listora_settings.
	 *
	 * Returns WP_Error (not bare false) so the JSON error envelope matches
	 * other Listora REST controllers — `listora_unauthorized` 401 for anon,
	 * `listora_forbidden` 403 for logged-in users without the cap. Same shape
	 * as Import_Export_Controller::manage_options_permissions. Headless / mobile
	 * clients reading error.code branch on a single enum across the API.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return true|WP_Error
	 */
	public function manage_settings_permissions( $request ) {
		unset( $request );
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'listora_unauthorized',
				__( 'You do not have permission to perform this action.', 'wb-listora' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( 'manage_listora_settings' ) ) {
			return new WP_Error(
				'listora_forbidden',
				__( 'You do not have permission to perform this action.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Preview one notification (admin only).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function preview_notification( WP_REST_Request $request ) {
		$preview = ( new \WBListora\Workflow\Notifications() )->preview( (string) $request->get_param( 'event_key' ) );
		if ( null === $preview ) {
			return new \WP_Error( 'listora_unknown_event', __( 'There is no email for that event.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( $preview, 200 );
	}

	/**
	 * Send a test notification (admin only).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function send_test_notification( WP_REST_Request $request ): WP_REST_Response {
		$event_key = sanitize_key( (string) $request->get_param( 'event_key' ) );
		$recipient = (string) $request->get_param( 'recipient_email' );

		if ( '' === $recipient ) {
			$current   = wp_get_current_user();
			$recipient = $current && $current->ID ? $current->user_email : (string) get_option( 'admin_email' );
		}

		$recipient = sanitize_email( $recipient );

		$notifications = new \WBListora\Workflow\Notifications();
		$result        = $notifications->send_test( $event_key, $recipient );

		return new WP_REST_Response( $result, $result['sent'] ? 200 : 400 );
	}

	/**
	 * Read the rolling email log (admin only).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function get_notification_log( WP_REST_Request $request ): WP_REST_Response {
		$page     = (int) $request->get_param( 'page' );
		$per_page = (int) $request->get_param( 'per_page' );

		$page_data = \WBListora\Workflow\Notifications::get_log_paginated(
			array(
				'page'     => $page > 0 ? $page : 1,
				'per_page' => $per_page > 0 ? $per_page : 25,
			)
		);

		return new WP_REST_Response(
			array(
				'enabled'        => (bool) apply_filters( 'wb_listora_notification_log_enabled', true ),
				'retention_days' => \WBListora\Workflow\Notifications::get_retention_days(),
				'entries'        => $page_data['entries'],
				'total'          => $page_data['total'],
				'page'           => $page_data['page'],
				'per_page'       => $page_data['per_page'],
				'pages'          => $page_data['pages'],
			),
			200
		);
	}

	/**
	 * Clear the rolling email log (admin only).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function clear_notification_log( WP_REST_Request $request ): WP_REST_Response {
		\WBListora\Workflow\Notifications::clear_log();
		return new WP_REST_Response( array( 'cleared' => true ), 200 );
	}

	/**
	 * Stream the rolling email log as a CSV download.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|void Empty 204 on success — body is the CSV stream.
	 */
	public function export_notification_log( WP_REST_Request $request ) {
		unset( $request );

		// Every row, a page at a time, so a large log never sits in memory.
		$entries = array();
		for ( $offset = 0; ; $offset += 500 ) {
			$page    = \WBListora\Workflow\Email_Log::query(
				array(
					'limit'  => 500,
					'offset' => $offset,
				)
			)['rows'];
			$entries = array_merge( $entries, $page );
			if ( count( $page ) < 500 ) {
				break;
			}
		}

		$timestamp = gmdate( 'Y-m-d-Hi' );
		$filename  = sprintf( 'listora-email-log-%s.csv', $timestamp );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( sprintf( 'Content-Disposition: attachment; filename="%s"', $filename ) );

		$output = fopen( 'php://output', 'w' );
		if ( $output ) {
			fputcsv( $output, array( 'sent_at_utc', 'event_key', 'recipient', 'subject', 'success', 'error' ), ',', '"', '\\' );
			foreach ( $entries as $row ) {
				fputcsv(
					$output,
					array(
						(string) ( $row['sent_at'] ?? '' ),
						(string) ( $row['event_key'] ?? '' ),
						\WBListora\ImportExport\CSV_Exporter::sanitize_csv_field( (string) ( $row['recipient'] ?? '' ) ),
						\WBListora\ImportExport\CSV_Exporter::sanitize_csv_field( (string) ( $row['subject'] ?? '' ) ),
						! empty( $row['success'] ) ? 'success' : 'failed',
						\WBListora\ImportExport\CSV_Exporter::sanitize_csv_field( (string) ( $row['error'] ?? '' ) ),
					),
					',',
					'"',
					'\\'
				);
			}
			// php://output is a streaming I/O wrapper, not a filesystem path — WP_Filesystem does not apply.
			fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the php://output stream, not a file.
		}
		exit;
	}

	/**
	 * Update the email-log retention policy (admin only).
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function set_notification_retention( WP_REST_Request $request ): WP_REST_Response {
		$days    = (int) $request->get_param( 'days' );
		$choices = \WBListora\Workflow\Notifications::retention_choices();

		if ( ! array_key_exists( $days, $choices ) ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid_retention_days',
					/* translators: %s: allowed values. */
					'message' => sprintf( __( 'Retention must be one of: %s (0 keeps everything).', 'wb-listora' ), implode( ', ', array_keys( $choices ) ) ),
				),
				400
			);
		}

		$dropped = \WBListora\Workflow\Notifications::set_retention( $days );

		return new WP_REST_Response(
			array(
				'retention_days' => $days,
				'entries_pruned' => $dropped,
			),
			200
		);
	}

	/**
	 * Get all settings (admin).
	 */
	public function get_all_settings( $request ) {
		$settings = get_option( 'wb_listora_settings', array() );
		$defaults = wb_listora_get_default_settings();

		return new WP_REST_Response( self::hide_secrets( wp_parse_args( $settings, $defaults ) ), 200 );
	}

	/**
	 * Settings as a reader may see them.
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @return array<string, mixed>
	 */
	private static function hide_secrets( array $settings ): array {
		foreach ( self::SECRETS as $key ) {
			if ( ! empty( $settings[ $key ] ) ) {
				$settings[ $key ] = self::HIDDEN;
			}
		}
		return $settings;
	}

	/**
	 * Sent settings without the hidden keys: a hidden key means "no change", never the new key.
	 *
	 * @param array<string, mixed> $sent Settings from a request.
	 * @return array<string, mixed>
	 */
	private static function drop_hidden( array $sent ): array {
		foreach ( self::SECRETS as $key ) {
			if ( self::HIDDEN === ( $sent[ $key ] ?? null ) ) {
				unset( $sent[ $key ] );
			}
		}
		return $sent;
	}

	/**
	 * The answer when nothing that was sent is a setting.
	 *
	 * @param array<int, int|string> $names Names sent.
	 * @return WP_Error
	 */
	private static function unknown_settings( array $names ): WP_Error {
		return new WP_Error(
			'listora_unknown_setting',
			/* translators: %s: comma-separated names sent in the request */
			sprintf( __( 'Nothing was saved. These are not settings: %s.', 'wb-listora' ), implode( ', ', $names ) ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Update settings (admin).
	 */
	public function update_settings( $request ) {
		$params = self::drop_hidden( $request->get_params() );

		// Route through the ONE canonical sanitizer that the wp-admin options.php
		// path uses. A private type-switch handling only bool/int/float and falling
		// through to sanitize_text_field((string) $value) would store array-typed
		// settings (listing_limits_per_role, reviews, notifications) as the
		// literal 'Array', and int-cast a blank listing_limits_default to 0 (which
		// blocks every non-admin submission). Settings_Page::sanitize() has the
		// array-typed handlers, the Listing_Limits guards, and the legal-field URL/
		// email sanitizers, and it starts from the stored option so unsubmitted keys
		// are preserved (PATCH semantics). One sanitizer for both write paths
		// (AUDIT-M — headless/SPA corruption).
		// A key that is no setting (a typo, a removed setting, a {"settings":{...}} wrapper) would save nothing yet answer 200.
		// Body keys only: get_params() also carries request plumbing such as _locale and rest_route.
		$body    = $request->get_json_params() ?: $request->get_body_params();
		$unknown = array_values( array_diff( array_keys( (array) $body ), \WBListora\Admin\Settings_Page::known_keys() ) );
		if ( $unknown ) {
			return self::unknown_settings( $unknown );
		}

		// A REST caller is told when a choice is refused; the sanitizer alone would keep the old value silently.
		$invalid = array();
		foreach ( \WBListora\Admin\Settings_Page::allowed_choices() as $key => $choices ) {
			if ( array_key_exists( $key, $params ) && ! ( is_scalar( $params[ $key ] ) && in_array( (string) $params[ $key ], $choices, true ) ) ) {
				$invalid[ $key ] = $choices;
			}
		}
		if ( $invalid ) {
			return new WP_Error(
				'listora_invalid_setting',
				/* translators: %s: comma-separated setting names */
				sprintf( __( 'Nothing was saved. These settings have a value that is not one of their choices: %s.', 'wb-listora' ), implode( ', ', array_keys( $invalid ) ) ),
				array(
					'status'  => 400,
					'allowed' => $invalid,
				)
			);
		}

		$wrong = \WBListora\Core\Settings_Registry::problems( array_intersect_key( $params, (array) $body ) );
		if ( $wrong ) {
			return $wrong;
		}

		$sanitized = \WBListora\Admin\Settings_Page::sanitize( $params );

		// autoload=false: this option holds ~40 keys including secrets and is
		// only read on admin/REST requests, never on every front-end page load.
		update_option( 'wb_listora_settings', $sanitized, false );

		return new WP_REST_Response( array( 'updated' => true ), 200 );
	}

	/**
	 * Get public map settings (no auth required).
	 */
	public function get_map_settings( $request ) {
		$provider = (string) wb_listora_get_setting( 'map_provider', 'osm' );
		$tiles    = function_exists( 'wb_listora_get_map_tiles' )
			? wb_listora_get_map_tiles( $provider )
			: array(
				'url'         => '',
				'attribution' => '',
			);

		return new WP_REST_Response(
			array(
				'provider'         => $provider,
				'default_lat'      => (float) wb_listora_get_setting( 'map_default_lat', 40.7128 ),
				'default_lng'      => (float) wb_listora_get_setting( 'map_default_lng', -74.0060 ),
				'default_zoom'     => (int) wb_listora_get_setting( 'map_default_zoom', 12 ),
				'clustering'       => (bool) wb_listora_get_setting( 'map_clustering', true ),
				// Native clients must not hardcode a tile source (OSM's usage
				// policy forbids it), so the server names it. Empty for `google`,
				// where the client uses the Google SDK instead of a raster layer.
				'tile_url'         => (string) $tiles['url'],
				'tile_attribution' => (string) $tiles['attribution'],
			),
			200
		);
	}

	/**
	 * Public bootstrap payload for native apps and third-party clients.
	 *
	 * Returns only non-sensitive keys an app needs at startup — defaults for
	 * pagination, distance units, currency, moderation mode, feature toggles.
	 * Never leaks API keys, secrets, or admin-only settings.
	 *
	 * @param WP_REST_Request $request Full request data.
	 * @return WP_REST_Response
	 */
	public function get_app_config( WP_REST_Request $request ): WP_REST_Response {
		// Published as an ordered list of { slug, label } rather than a map, so
		// clients keep the site's own ordering and can render a filter control
		// straight from it.
		$listing_statuses = array();
		if ( class_exists( '\\WBListora\\Workflow\\Status_Manager' ) ) {
			foreach ( \WBListora\Workflow\Status_Manager::get_statuses() as $status_slug => $status_label ) {
				$listing_statuses[] = array(
					'slug'  => (string) $status_slug,
					'label' => (string) $status_label,
				);
			}
		}

		$currency_format = function_exists( 'wb_listora_get_currency_format' )
			? wb_listora_get_currency_format()
			: array(
				'code'     => (string) wb_listora_get_setting( 'currency', 'USD' ),
				'symbol'   => '',
				'position' => 'before',
				'decimals' => 2,
			);

		$data = array(
			'contract_version'  => self::APP_CONTRACT_VERSION,
			'plugin_version'    => defined( 'WB_LISTORA_VERSION' ) ? WB_LISTORA_VERSION : '',
			'rest_namespace'    => WB_LISTORA_REST_NAMESPACE,
			'directory_url'     => function_exists( 'wb_listora_get_directory_url' ) ? wb_listora_get_directory_url() : home_url( '/' ),
			'submit_url'        => function_exists( 'wb_listora_get_submit_url' ) ? wb_listora_get_submit_url() : '',
			'dashboard_url'     => function_exists( 'wb_listora_get_dashboard_url' ) ? wb_listora_get_dashboard_url() : '',
			'per_page'          => (int) wb_listora_get_setting( 'per_page', 20 ),
			'distance_unit'     => (string) wb_listora_get_setting( 'distance_unit', 'km' ),
			'near_me_radius'    => (int) wb_listora_get_setting( 'near_me_radius' ),
			'currency'          => (string) $currency_format['code'],
			// Native clients cannot derive these from the ISO code alone —
			// without them `Intl.NumberFormat` renders "US$35.00" instead of the
			// site's "$35.00", and any custom symbol / suffix position /
			// zero-decimal currency is silently ignored. Same source as
			// wb_listora_format_currency(), so app and web agree by construction.
			'currency_symbol'   => (string) $currency_format['symbol'],
			'currency_position' => (string) $currency_format['position'],
			'decimals'          => (int) $currency_format['decimals'],
			// Listing statuses and their labels, from the same canonical map
			// that drives register_post_status(). Clients must not carry their own
			// copy: it drifts (`expired` where the real slug is `listora_expired`,
			// `listora_payment` shown as "Payment" where the site says "Awaiting
			// Credits" - a word instead of an instruction for someone whose listing
			// is parked for credits).
			'listing_statuses'  => $listing_statuses,
			// The longest text each member field takes; Pro adds `review_photos` here.
			'limits'            => wb_listora_text_limits(),
			// The lists the two report routes check, so a client never offers a reason that is refused.
			'report_reasons'    => array(
				'listing' => self::options( \WBListora\Admin\Report_Metabox::reasons() ),
				'review'  => self::options( wb_listora_get_review_report_reasons() ),
				'member'  => self::options( \WBListora\Core\Member_Reports::reasons() ),
			),
			'default_country'   => (string) wb_listora_get_setting( 'default_country', '' ),
			'default_city'      => (string) wb_listora_get_setting( 'default_city', '' ),
			'moderation'        => (string) wb_listora_get_setting( 'moderation', 'manual' ),
			'enable_claiming'   => (bool) wb_listora_feature_enabled( 'claims' ),
			// `enable_guest_submission` was removed from the app-config contract:
			// guest listing submission no longer exists (submitting requires an
			// account), so advertising the flag misled native clients into
			// rendering a guest path that always 401s. Clients must treat
			// submission as login-required.
			'enable_reviews'    => (bool) wb_listora_feature_enabled( 'reviews' ),
			'enable_favorites'  => (bool) wb_listora_feature_enabled( 'favorites' ),
			'enable_captcha'    => class_exists( '\\WBListora\\Captcha' ) && \WBListora\Captcha::is_enabled(),
			'captcha_provider'  => (string) wb_listora_get_setting( 'captcha_provider', 'none' ),
			'is_pro_active'     => function_exists( 'wb_listora_is_pro_active' ) && wb_listora_is_pro_active(),

			/*
			 * The contact endpoint this site actually serves, as a path
			 * template the client fills in. Only one of Free's
			 * `/listings/{id}/contact-form` and Pro's `/listings/{id}/contact`
			 * renders on a site, and a client cannot infer which. A full path,
			 * so a future route changes one server string. Pro overrides via
			 * `wb_listora_app_config`. Both routes enforce member blocking.
			 */
			'contact_path'      => '/listings/{id}/contact-form',

			/*
			 * Pro-only gate for the native app.
			 *
			 * The mobile app is a Pro benefit, so Free declares false.
			 * WB Listora Pro flips this true via the `wb_listora_app_enabled`
			 * filter (App_Connect::app_enabled(), also read by the password
			 * sign-in route), and ONLY when the site holds a valid Pro license. When
			 * false the app shows a "requires WB Listora Pro" screen and
			 * refuses to sign in, so it never runs against a free-only or
			 * unlicensed install. Fail closed.
			 *
			 * This gates the CLIENT, not the DATA. It is a public boolean and
			 * therefore trivially spoofable — it is a licensing/product gate,
			 * never an authorization gate. Per-user authorization stays in the
			 * REST permission callbacks.
			 */
			'app_enabled'       => \WBListora\Auth\App_Connect::app_enabled(),

			/*
			 * Minimum app build the site will serve. Lets us retire a broken
			 * client: below this the app shows a force-upgrade screen. Free
			 * ships a permissive floor; site owners raise it via the filter.
			 */
			'min_app_version'   => '0.0.0',

			/*
			 * Branding for the app shell. `app_name` is the site title, which
			 * the app's sign-in names the site by, `logo_url` the theme's own
			 * logo. Free has no other branding settings, so it leaves the rest
			 * empty. Pro's white label feature fills them through the filter. Free never reads Pro's options
			 * (INV-1: no runtime dependency on Pro).
			 *
			 * Every field is optional. Clients MUST provide their own fallback.
			 */
			'branding'          => array(
				'app_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), // decode-ok: plain text for the app, which draws it as text.
				'accent_color'   => '',
				'logo_url'       => (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'medium' ),
				'login_bg_url'   => '',
				// The site's own marks for the app header and sign-in, the same three fields every Wbcom app reads.
				'site_icon_url'  => (string) get_site_icon_url( 512 ),
				'logo_light_url' => (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'full' ),
				'logo_dark_url'  => self::dark_logo_url(),
			),

			/*
			 * Legal surface. Apple requires reachable privacy/terms links in
			 * the app itself. `privacy_policy_url` reuses core's page when the
			 * site has one set; the rest are filterable.
			 */
			'legal'             => array(
				'privacy_policy_url'       => (string) get_privacy_policy_url(),
				'terms_url'                => (string) esc_url_raw( wb_listora_get_terms_url() ),
				'community_guidelines_url' => (string) esc_url_raw( (string) wb_listora_get_setting( 'legal_community_guidelines_url', '' ) ),
				'abuse_contact_email'      => (string) sanitize_email( (string) wb_listora_get_setting( 'legal_abuse_contact_email', '' ) ),
			),

			// What "Delete my account" does on this site, in the plugin's words: the app shows them, it decides nothing.
			'account_deletion'  => array(
				'wait_days' => (int) round( (int) apply_filters( 'wb_listora_account_delete_wait', WEEK_IN_SECONDS, 0 ) / DAY_IN_SECONDS ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- documented in Account_Deletion::start_wait().
				'notice'    => \WBListora\Privacy\Account_Deletion::wait_notice( 0 ),
			),

			/*
			 * Canonical feature registry — every free toggle, under its real
			 * key. The `enable_*` keys above are the pre-1.2.3 spelling and are
			 * kept for back-compat; new clients read `features`.
			 *
			 * Pro merges its own 20 toggles in via the filter. A client must
			 * gate on these: a free toggle that is off returns 403, and a Pro
			 * toggle that is off UNREGISTERS its routes entirely (404), so an
			 * ungated screen renders controls that cannot work.
			 */
			'features'          => $this->free_feature_flags(),

			/*
			 * How this SITE signs a member into the app — the Wbcom App Auth
			 * standard block, so ONE reader in the app serves every Wbcom
			 * product. On sites where BuddyNext runs alongside Listora,
			 * `connect_url` is BuddyNext's connect bridge (it owns site auth
			 * there); standalone it is empty and the app routes through core's
			 * authorize screen or the credentials exchange below.
			 */
			'auth'              => \WBListora\Auth\App_Connect::auth_block(),

			/*
			 * May a member sign in by typing their WordPress password
			 * (POST /auth/app-password), or must they go through the
			 * interactive approval flow? Owner switch, default on. The app
			 * needs to know BEFORE it renders the control, so it never offers
			 * a path this site will refuse.
			 */
			'password_login'    => \WBListora\Auth\App_Credentials::is_enabled(),

			'languages'         => array(
				'current' => get_locale(),
				'site'    => get_bloginfo( 'language' ),
			),
			'timezone'          => array(
				'string' => wp_timezone_string(),
				'offset' => (float) get_option( 'gmt_offset' ),
			),
			// The shape every Wbcom app reads; `timezone` stays for older clients.
			'time'              => array(
				'site_timezone' => (string) get_option( 'timezone_string', '' ),
				'gmt_offset'    => (float) get_option( 'gmt_offset', 0 ),
				'server_utc'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
		);

		/**
		 * Filter the public app-config payload. Use this to add plugin-specific
		 * startup data, flip `app_enabled` for a licensed Pro site, merge extra
		 * feature flags, or supply white-label branding.
		 *
		 * NEVER add secrets here — the endpoint is publicly readable. In
		 * particular do not expose license keys, customer emails, or API keys.
		 *
		 * @since 1.2.3 The `$request` argument was added.
		 *
		 * @param array           $data    Config payload.
		 * @param WP_REST_Request $request The config request.
		 */
		$data = (array) apply_filters( 'wb_listora_app_config', $data, $request );

		// After the filter, so it follows Pro's White Label: the owner's own logo is the app's light logo,
		// with no dark logo so dark mode shows the same tile. The theme's logos stay only while logo_url is the theme's.
		$own_logo = (string) ( $data['branding']['logo_url'] ?? '' );
		if ( '' !== $own_logo && $own_logo !== (string) wp_get_attachment_image_url( (int) get_theme_mod( 'custom_logo' ), 'medium' ) ) {
			$data['branding']['logo_light_url'] = $own_logo;
			$data['branding']['logo_dark_url']  = '';
		}

		// After the filter, so it follows what Pro and the site decided.
		if ( empty( $data['app_enabled'] ) && empty( $data['disabled'] ) ) {
			$data['disabled'] = array(
				'code'    => defined( 'WB_LISTORA_PRO_VERSION' ) ? 'licence_inactive' : 'pro_inactive',
				'message' => __( 'The app is not available for this site yet. You can use the website.', 'wb-listora' ),
			);
		}

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * The active theme's dark-mode logo, for the app's dark scheme.
	 *
	 * Reign keeps `reign_dark_mode_logo` (an attachment id or a URL); BuddyX and BuddyX Pro keep
	 * `dark_mode_logo` (a URL). Theme mods belong to the active theme, so only its key holds a value.
	 *
	 * @return string Absolute URL, or '' when the theme has none.
	 */
	private static function dark_logo_url(): string {
		$logo = get_theme_mod( 'reign_dark_mode_logo' ) ?: get_theme_mod( 'dark_mode_logo' );
		$url  = is_numeric( $logo ) ? (string) wp_get_attachment_image_url( (int) $logo, 'full' ) : (string) $logo;

		/**
		 * Filter the dark-mode logo the app shows, so a theme Listora does not know can supply its own.
		 *
		 * @since 2.3.1
		 * @param string $url Dark logo URL, or ''.
		 */
		return esc_url_raw( (string) apply_filters( 'wb_listora_app_dark_logo_url', $url ) );
	}

	/**
	 * A key => label map as a list, so JSON keeps its order.
	 *
	 * @since 2.2.0
	 *
	 * @param array<string,string> $map Key => label.
	 * @return array<int,array{value:string,label:string}>
	 */
	private static function options( array $map ): array {
		$options = array();
		foreach ( $map as $value => $label ) {
			$options[] = array(
				'value' => (string) $value,
				'label' => (string) $label,
			);
		}
		return $options;
	}

	/**
	 * Every FREE feature toggle, keyed by its canonical registry key.
	 *
	 * Read from the live registry so new toggles cannot drift out of the
	 * contract. Only `store => 'free'` rows are resolved: Pro's rows live in
	 * another option (reading them here would report defaults), so Pro merges
	 * its own flags via `wb_listora_app_config`.
	 *
	 * @since 1.2.3
	 *
	 * @return array<string,bool>
	 */
	private function free_feature_flags(): array {
		$flags = array();

		if ( ! function_exists( 'wb_listora_features_registry' ) || ! function_exists( 'wb_listora_feature_enabled' ) ) {
			return $flags;
		}

		foreach ( (array) wb_listora_features_registry() as $key => $config ) {
			$store = isset( $config['store'] ) ? (string) $config['store'] : 'free';

			if ( 'free' !== $store ) {
				continue;
			}

			$flags[ (string) $key ] = (bool) wb_listora_feature_enabled( $key );
		}

		return $flags;
	}

	/**
	 * Reset all settings to defaults (DELETE /settings).
	 *
	 * Deletes the stored option so defaults regenerate automatically.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reset_settings( $request ) {
		$keys    = array_values( array_filter( array_map( 'sanitize_key', (array) $request->get_param( 'keys' ) ) ) );
		$options = array_values( array_filter( array_map( 'sanitize_key', (array) $request->get_param( 'options' ) ) ) );

		// Free's own option is the baseline reset.
		$option_keys = array( 'wb_listora_settings' );

		/**
		 * Filters the list of option keys deleted on Reset to Defaults.
		 *
		 * Pro and 3rd-party extensions register their own option keys here so
		 * tabs whose data lives outside `wb_listora_settings` (white_label,
		 * visibility, notification_mode, etc.) actually reset when the admin
		 * clicks "Reset to Defaults". Without this hook the button used to
		 * be a silent no-op for every tab whose data lived in a sibling
		 * option.
		 *
		 * Re-runs activator's set_default_options afterwards, so options
		 * deleted here get re-seeded with the same defaults a fresh install
		 * would have.
		 *
		 * @param string[] $option_keys Default ['wb_listora_settings'].
		 */
		$option_keys = (array) apply_filters( 'wb_listora_reset_option_keys', $option_keys );

		// One tab: only the settings on that tab go back to their defaults;
		// every other tab keeps its values. Standalone options are honoured
		// only when they are on the reset list above.
		if ( $keys || $options ) {
			/**
			 * Fields that post under their own name but are stored inside
			 * wb_listora_settings: field name => setting key. Pro's Pagination
			 * style posts wb_listora_pro_pagination_type and is stored as
			 * pagination_type.
			 *
			 * @since 1.9.0
			 *
			 * @param array<string, string> $aliases Field name => setting key.
			 */
			$aliases = (array) apply_filters( 'wb_listora_reset_field_aliases', array() );
			foreach ( $options as $option ) {
				if ( isset( $aliases[ $option ] ) ) {
					$keys[] = sanitize_key( (string) $aliases[ $option ] );
				}
			}

			// The screen also sends fields that hold no setting, so only a request that names none at all is refused.
			$known = array_merge( \WBListora\Admin\Settings_Page::known_keys(), $option_keys, array_keys( $aliases ) );
			if ( ! array_intersect( array_merge( $keys, $options ), $known ) ) {
				return self::unknown_settings( array_merge( $keys, $options ) );
			}

			$settings = (array) get_option( 'wb_listora_settings', array() );
			foreach ( $keys as $key ) {
				unset( $settings[ $key ] );
			}
			update_option( 'wb_listora_settings', $settings );
			$option_keys = array_values( array_intersect( array_diff( $options, array( 'wb_listora_settings' ) ), $option_keys ) );
		}

		foreach ( array_unique( array_filter( array_map( 'strval', $option_keys ) ) ) as $key ) {
			delete_option( $key );
		}

		/**
		 * Fires after Reset to Defaults wipes Listora options. Activators
		 * (Free + Pro) can re-seed defaults here so sites don't sit with
		 * empty options until the next page load that auto-creates them.
		 */
		do_action( 'wb_listora_after_reset_settings', $option_keys );

		return new WP_REST_Response(
			array(
				'reset'    => true,
				'scope'    => ( $keys || $options ) ? 'tab' : 'all',
				'settings' => self::hide_secrets( wp_parse_args( get_option( 'wb_listora_settings', array() ), wb_listora_get_default_settings() ) ),
				'cleared'  => array_values( $option_keys ),
			),
			200
		);
	}

	/**
	 * Export settings as JSON (GET /settings/export).
	 *
	 * The file holds the real keys on purpose: owners use it to move a site.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response
	 */
	public function export_settings( $request ) {
		$settings = get_option( 'wb_listora_settings', array() );
		$defaults = wb_listora_get_default_settings();

		$response = new WP_REST_Response(
			array(
				'plugin'   => 'wb-listora',
				'version'  => defined( 'WB_LISTORA_VERSION' ) ? WB_LISTORA_VERSION : '1.0.0',
				'exported' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'settings' => $request->get_param( 'hide_keys' ) ? self::hide_secrets( wp_parse_args( $settings, $defaults ) ) : wp_parse_args( $settings, $defaults ),
			),
			200
		);

		$response->header( 'Content-Disposition', 'attachment; filename=wb-listora-settings.json' );

		return $response;
	}

	/**
	 * Import settings from JSON (POST /settings/import).
	 *
	 * Accepts a JSON body with a "settings" key containing settings to merge.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_settings( $request ) {
		$body = $request->get_json_params();

		if ( empty( $body['settings'] ) || ! is_array( $body['settings'] ) ) {
			return new WP_REST_Response(
				array( 'error' => __( 'Invalid import data. Expected a JSON object with a "settings" key.', 'wb-listora' ) ),
				400
			);
		}

		// A file from another version may name settings this one does not have: they are left out, and named.
		$ignored = array_values( array_diff( array_keys( $body['settings'] ), \WBListora\Admin\Settings_Page::known_keys() ) );
		if ( count( $ignored ) === count( $body['settings'] ) ) {
			return self::unknown_settings( $ignored );
		}

		$imported = self::drop_hidden( $body['settings'] );
		$wrong    = \WBListora\Core\Settings_Registry::problems( $imported );
		if ( $wrong ) {
			return $wrong;
		}
		$stored = (array) get_option( 'wb_listora_settings', array() );

		// A file may hold part of a group of switches; the rest of the group stays.
		foreach ( array( 'reviews', 'notifications' ) as $group ) {
			if ( isset( $imported[ $group ], $stored[ $group ] ) && is_array( $imported[ $group ] ) ) {
				$imported[ $group ] = array_merge( (array) $stored[ $group ], $imported[ $group ] );
			}
		}

		// The one sanitizer the settings screen and PUT /settings use: it starts from the stored
		// option, so the file changes what it includes and nothing else.
		$clean = \WBListora\Admin\Settings_Page::sanitize( $imported );

		// autoload=false — see update_settings(); never read on the public front end.
		update_option( 'wb_listora_settings', $clean, false );

		return new WP_REST_Response(
			array(
				'imported' => true,
				'settings' => self::hide_secrets( $clean ),
				'ignored'  => $ignored,
			),
			200
		);
	}
}
