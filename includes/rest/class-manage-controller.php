<?php
/**
 * REST: the product as a whole, for AI tools and scripts.
 *
 * Administrators only. The website and the app keep using their own routes.
 *
 * @package WBListora\REST
 * @since 2.3.0
 */

namespace WBListora\REST;

use WBListora\Admin\Admin;
use WBListora\Core\Claims_Model;
use WBListora\Core\Demo_Content;
use WBListora\Core\Reviews_Model;
use WBListora\Core\Settings_Registry;
use WBListora\Core\Setup;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under listora/v1/manage.
 */
class Manage_Controller {

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/manage/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'search'  => array(
							'type'        => 'string',
							'description' => __( 'Plain words to look for in the names and descriptions, such as "email" or "credits".', 'wb-listora' ),
						),
						'section' => array(
							'type'        => 'string',
							'description' => __( 'Only this section, by the id in "sections".', 'wb-listora' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'settings' => array(
							'type'                 => 'object',
							'required'             => true,
							'minProperties'        => 1,
							'additionalProperties' => true,
							'description'          => __( 'Setting id => new value, with the ids get-settings returns.', 'wb-listora' ),
						),
						'dry_run'  => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Only show what would change. needs_confirm marks what will not be saved without confirm.', 'wb-listora' ),
						),
						'confirm'  => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Send true after the site owner agreed to a change that needs_confirm marks.', 'wb-listora' ),
						),
					),
				),
			)
		);
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/manage/setup',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( Setup::state() ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run_setup' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'dry_run' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Only show what would be done.', 'wb-listora' ),
						),
					),
				),
			)
		);
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/manage/describe',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'describe' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/manage/overview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/manage/demo',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static fn() => new WP_REST_Response( Demo_Content::state() ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => static fn( WP_REST_Request $request ) => rest_ensure_response( Demo_Content::seed( $request->get_params() ) ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'kinds'      => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'integer' ),
							'description'          => __( 'How many listings of each kind, such as {"restaurant": 10}. The kinds are in describe. Empty: what suits the business, or a mixed directory.', 'wb-listora' ),
						),
						'profile'    => array(
							'type'        => 'object',
							'properties'  => array(
								'business' => array( 'type' => 'string' ),
								'audience' => array( 'type' => 'string' ),
								'tone'     => array( 'type' => 'string' ),
								'language' => array( 'type' => 'string' ),
							),
							'description' => __( 'What the site is about: business, audience, tone, language. Send the same with every step.', 'wb-listora' ),
						),
						'people'     => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => __( 'IDs of members to own the listings and write the reviews. Empty: sample accounts are made. Send the same list with every step.', 'wb-listora' ),
						),
						'start_date' => array(
							'type'        => 'string',
							'format'      => 'date',
							'pattern'     => '^\\d{4}-\\d{2}-\\d{2}$',
							'description' => __( 'Earliest publish date of the listings, such as 2026-10-01. Empty: the last 60 days. Send the same with every step.', 'wb-listora' ),
						),
						'dry_run'    => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Only show what would be added.', 'wb-listora' ),
						),
						'step'       => array(
							'type'        => 'string',
							'description' => __( 'The next_step of the answer before. Send people, profile and start_date again with it. Repeat until next_step is null.', 'wb-listora' ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_demo' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'confirm' => array(
							'type'        => 'boolean',
							'required'    => true,
							'enum'        => array( true ),
							'description' => __( 'Must be true.', 'wb-listora' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The settings, all or the ones asked for.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_settings( WP_REST_Request $request ) {
		$rows     = Settings_Registry::all();
		$sections = Settings_Registry::sections();
		$section  = (string) $request->get_param( 'section' );
		$words    = array_filter( explode( ' ', mb_strtolower( (string) $request->get_param( 'search' ) ) ), static fn( $word ) => '' !== $word );

		if ( '' !== $section && ! isset( $sections[ $section ] ) ) {
			/* translators: %s: comma-separated section ids */
			return new \WP_Error( 'listora_unknown_section', sprintf( __( 'There is no such section. Choose one of: %s.', 'wb-listora' ), implode( ', ', array_keys( $sections ) ) ), array( 'status' => 400 ) );
		}

		$used = array_intersect_key( $sections, array_flip( array_column( $rows, 'section' ) ) );
		$rows = array_filter(
			$rows,
			static function ( $row, $id ) use ( $section, $sections, $words ) {
				$text = mb_strtolower( implode( ' ', array( $id, $sections[ $row['section'] ], $row['group'], $row['label'], $row['description'] ) ) );
				foreach ( $words as $word ) {
					if ( ! str_contains( $text, $word ) ) {
						return false;
					}
				}
				return '' === $section || $section === $row['section'];
			},
			ARRAY_FILTER_USE_BOTH
		);

		$values = Settings_Registry::values( $rows );
		$list   = array();
		foreach ( $rows as $id => $row ) {
			$item = array(
				'id'          => (string) $id,
				'label'       => $row['label'],
				'description' => $row['description'],
				'section'     => $row['section'],
				'where'       => implode( ' > ', array_filter( array( 'Listora', __( 'Settings', 'wb-listora' ), $sections[ $row['section'] ], $row['group'] ) ) ),
				'type'        => $row['type'],
				'value'       => $values[ $id ],
				'default'     => $row['default'],
			);
			foreach ( array( 'min', 'max', 'secret' ) as $key ) {
				if ( isset( $row[ $key ] ) ) {
					$item[ $key ] = $row[ $key ];
				}
			}
			foreach ( $row['choices'] ?? array() as $value => $label ) {
				$item['choices'][] = array(
					'value' => (string) $value,
					'label' => (string) $label,
				);
			}
			$list[] = $item;
		}

		return new WP_REST_Response(
			array(
				'settings' => $list,
				'sections' => array_map(
					static fn( $id, $label ) => array(
						'id'    => (string) $id,
						'label' => $label,
					),
					array_keys( $used ),
					$used
				),
				'total'    => count( $list ),
			)
		);
	}

	/**
	 * Change settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function update_settings( WP_REST_Request $request ) {
		$dry_run = (bool) $request->get_param( 'dry_run' );
		$changed = Settings_Registry::update( (array) $request->get_param( 'settings' ), $dry_run, (bool) $request->get_param( 'confirm' ) );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		return new WP_REST_Response(
			array(
				'dry_run' => $dry_run,
				'changed' => (object) $changed,
			)
		);
	}

	/**
	 * Do the missing parts of setup.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function run_setup( WP_REST_Request $request ): WP_REST_Response {
		$dry_run = (bool) $request->get_param( 'dry_run' );
		$changed = Setup::run( $dry_run );
		return new WP_REST_Response(
			array(
				'dry_run' => $dry_run,
				'changed' => $changed,
			) + Setup::state()
		);
	}

	/**
	 * What this plugin is and what it can do on a site.
	 *
	 * @return WP_REST_Response
	 */
	public function describe(): WP_REST_Response {
		$pick = static fn( array $rows ) => array_map(
			static fn( $id, $row ) => array( 'id' => (string) $id ) + ( is_array( $row ) ? array_diff_key( $row, array( 'words' => 1 ) ) : array( 'label' => $row ) ),
			array_keys( $rows ),
			$rows
		);
		$about = array(
			'name'              => 'WB Listora',
			'summary'           => __( 'A directory of businesses, places, property, jobs or events that visitors can search, review and add to.', 'wb-listora' ),
			'version'           => WB_LISTORA_VERSION,
			'pro'               => array(
				'active'  => false,
				'version' => null,
				'licence' => null,
			),
			'does'              => array( 'list', 'give-feedback' ),
			'demo_kinds'        => $pick( Demo_Content::kinds() ),
			'settings_sections' => $pick( Settings_Registry::sections() ),
			'needs'             => array(),
			'setup_complete'    => (bool) Admin::is_setup_complete(),
		);
		/**
		 * Filter what the plugin says about itself.
		 *
		 * @since 2.3.0
		 *
		 * @param array<string, mixed> $about The answer of manage/describe.
		 */
		return new WP_REST_Response( (array) apply_filters( 'wb_listora_describe', $about ) );
	}

	/**
	 * How much the site has: the totals the admin screens show, demo content included.
	 *
	 * @since 2.3.1
	 *
	 * @return WP_REST_Response
	 */
	public function overview(): WP_REST_Response {
		$listings = wp_count_posts( 'listora_listing' );
		$reviews  = Reviews_Model::status_counts();
		$totals   = array(
			'listings'         => (int) ( $listings->publish ?? 0 ),
			'listings_pending' => (int) ( $listings->pending ?? 0 ),
			'listings_expired' => (int) ( $listings->listora_expired ?? 0 ),
			'listings_draft'   => (int) ( $listings->draft ?? 0 ),
			'reviews'          => $reviews['approved'],
			'reviews_pending'  => $reviews['pending'],
			'claims_pending'   => Claims_Model::status_counts()['pending'],
			'leads'            => wb_listora_count_leads_since( '' ),
		);
		/**
		 * Filter the site totals. An add-on adds its own as name => whole number.
		 *
		 * @since 2.3.1
		 *
		 * @param array<string, int> $totals The answer of manage/overview.
		 */
		return new WP_REST_Response( array_map( 'intval', (array) apply_filters( 'wb_listora_site_overview', $totals ) ) );
	}

	/**
	 * Remove the demo content, as the button in Settings does.
	 *
	 * @return WP_REST_Response
	 */
	public function remove_demo(): WP_REST_Response {
		return new WP_REST_Response( array( 'removed' => \WBListora\Demo\Demo_Seeder::remove_all() ) + Demo_Content::state() );
	}
}
