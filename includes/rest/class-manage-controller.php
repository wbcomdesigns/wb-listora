<?php
/**
 * REST: the product as a whole, for AI tools and scripts.
 *
 * Administrators only. The website and the app keep using their own routes.
 *
 * @package WBListora\REST
 * @since 2.2.2
 */

namespace WBListora\REST;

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
							'description' => __( 'Only show what would change.', 'wb-listora' ),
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
		$changed = Settings_Registry::update( (array) $request->get_param( 'settings' ), $dry_run );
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
}
