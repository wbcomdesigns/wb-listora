<?php
/**
 * REST routes for what the admin screens do and no other route covered.
 *
 * Each route calls the function its screen calls.
 *
 * @package WBListora\REST
 * @since 2.3.0
 */

namespace WBListora\REST;

use WBListora\Admin\Email_Templates_Page;
use WBListora\Admin\Listing_Columns;
use WBListora\Admin\Menu_Prompt;
use WBListora\Admin\Taxonomy_Fields;
use WBListora\Core\Page_Registry;
use WBListora\ImportExport\CSV_Exporter;
use WBListora\ImportExport\CSV_Importer;
use WBListora\ImportExport\GeoJSON_Importer;
use WBListora\ImportExport\JSON_Importer;
use WBListora\ImportExport\Background_Import;
use WBListora\ImportExport\Migration_Base;
use WBListora\Search\Search_Indexer;
use WBListora\Workflow\Email_Log;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * More routes under listora/v1/manage. Administrators only.
 */
class Admin_Actions_Controller {

	private const TAXONOMIES = array(
		'category'         => 'listora_listing_cat',
		'tag'              => 'listora_listing_tag',
		'location'         => 'listora_listing_location',
		'feature'          => 'listora_listing_feature',
		'service_category' => 'listora_service_cat',
	);

	/**
	 * What the screen of each taxonomy lets an owner set, besides name, address, text and parent.
	 */
	private const LOOK = array(
		'category' => array( 'icon', 'image', 'color' ),
		'feature'  => array( 'icon' ),
	);

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$text     = static fn( string $description, array $more = array() ) => array(
			'type'        => 'string',
			'description' => $description,
		) + $more;
		$number   = static fn( string $description, array $more = array() ) => $more + array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		);
		$required = array( 'required' => true );
		$dry_run  = array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => __( 'Only say what would happen.', 'wb-listora' ),
		);
		$taxonomy = $text(
			__( 'Which list: category, tag, location, feature or service_category.', 'wb-listora' ),
			$required + array( 'enum' => array_keys( self::TAXONOMIES ) )
		);
		$term     = array(
			'taxonomy'    => $taxonomy,
			'name'        => $text( __( 'Name.', 'wb-listora' ), array( 'minLength' => 1 ) ),
			'slug'        => $text( __( 'Last part of its address. Empty: made from the name.', 'wb-listora' ) ),
			'description' => $text( __( 'Text about it.', 'wb-listora' ) ),
			'parent'      => $number( __( 'Id of the one it belongs under. 0 is none.', 'wb-listora' ), array( 'minimum' => 0 ) ),
			'icon'        => $text( __( 'Lucide icon name, such as utensils. Categories and features only. Empty removes it.', 'wb-listora' ) ),
			'color'       => $text( __( 'Colour such as #0f766e. Categories only. Empty removes it.', 'wb-listora' ), array( 'pattern' => '^(#([A-Fa-f0-9]{3}){1,2})?$' ) ),
			'image'       => $number( __( 'Media id of the picture. Categories only. 0 removes it.', 'wb-listora' ), array( 'minimum' => 0 ) ),
		);
		$new_term = $term;

		$new_term['name']['required'] = true;

		$this->route( '/listings/(?P<id>[\d]+)/verify-email', 'POST', 'verify_email' );
		$this->route( '/listings/(?P<id>[\d]+)/restore', 'POST', 'restore_listing' );
		$this->route( '/listings/(?P<id>[\d]+)/author', 'PUT', 'set_author', array( 'user_id' => $number( __( 'Member id of the new owner.', 'wb-listora' ), $required ) ) );
		$this->route(
			'/renewal-reminders',
			'POST',
			'send_reminders',
			array(
				'ids' => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'integer' ),
					'minItems'    => 1,
					'maxItems'    => 100,
					'required'    => true,
					'description' => __( 'Listing ids, up to 100. Each owner gets an email.', 'wb-listora' ),
				),
			)
		);
		$this->route( '/email-log/(?P<id>[\d]+)/resend', 'POST', 'resend_email' );
		$this->route( '/email-templates', 'GET', 'get_templates' );
		$this->route(
			'/email-templates/(?P<event>[a-z0-9_]+)',
			'PUT',
			'update_template',
			array(
				'subject' => $text( __( 'Subject. Empty goes back to the default.', 'wb-listora' ) ),
				'body'    => $text( __( 'Text of the email, HTML allowed. Empty goes back to the default.', 'wb-listora' ) ),
			)
		);
		$this->route( '/email-templates/(?P<event>[a-z0-9_]+)', 'DELETE', 'reset_template' );
		$this->route( '/reindex', 'POST', 'reindex' );
		$this->route( '/pages', 'POST', 'create_page', array( 'page' => $text( __( 'Which page, by its key.', 'wb-listora' ), $required + array( 'enum' => Page_Registry::keys() ) ) ) );
		$this->route( '/menu', 'POST', 'add_to_menu' );
		$this->route( '/migrations', 'GET', 'get_migrations' );
		$this->route(
			'/migrations',
			'POST',
			'run_migration',
			array(
				'source'  => $text( __( 'Where the listings come from, by the id in list-migrations.', 'wb-listora' ), $required ),
				'dry_run' => $dry_run,
			)
		);
		$this->route( '/migrations/(?P<run_id>[A-Za-z0-9]+)', 'GET', 'get_migration' );
		$this->route(
			'/export/listings',
			'GET',
			'export_listings',
			array(
				'page'         => $number( __( 'Page of 500 listings. The column names are on page 1.', 'wb-listora' ), array( 'default' => 1 ) ),
				'type'         => $text( __( 'Slug of a listing type. Empty: all.', 'wb-listora' ), array( 'default' => '' ) ),
				'status'       => $text( __( 'Status, such as publish, pending or any.', 'wb-listora' ), array( 'default' => 'publish' ) ),
				'category'     => $number( __( 'Category id. 0: all.', 'wb-listora' ), array( 'minimum' => 0, 'default' => 0 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
				'date_from'    => $text( __( 'Only listings after this day, YYYY-MM-DD.', 'wb-listora' ), array( 'default' => '' ) ),
				'date_to'      => $text( __( 'Only listings before this day, YYYY-MM-DD.', 'wb-listora' ), array( 'default' => '' ) ),
				'include_meta' => array(
					'type'        => 'boolean',
					'default'     => true,
					'description' => __( 'Also the fields of the listing types, such as phone and address.', 'wb-listora' ),
				),
			)
		);
		$this->route(
			'/import/listings',
			'POST',
			'import_listings',
			array(
				'format'    => $text( __( 'What the content is.', 'wb-listora' ), $required + array( 'enum' => array( 'csv', 'json', 'geojson' ) ) ),
				'content'   => $text(
					__( 'The text of the file. A CSV starts with a row of column names.', 'wb-listora' ),
					$required + array(
						'minLength' => 1,
						'maxLength' => 2000000,
					)
				),
				'type_slug' => $text( __( 'Slug of the listing type for the new listings.', 'wb-listora' ), $required ),
				'mapping'   => array(
					'type'                 => 'object',
					'additionalProperties' => array( 'type' => 'string' ),
					'description'          => __( 'CSV only: column number from 0 => field, such as {"0":"title","1":"description"}.', 'wb-listora' ),
				),
				'dry_run'   => $dry_run,
			)
		);
		$this->route(
			'/terms',
			'GET',
			'get_terms',
			array(
				'taxonomy' => $taxonomy,
				'search'   => $text( __( 'Words to look for in the names.', 'wb-listora' ), array( 'default' => '' ) ),
				'page'     => $number( __( 'Page of results, from 1.', 'wb-listora' ), array( 'default' => 1 ) ),
				'per_page' => $number( __( 'Results per page.', 'wb-listora' ), array( 'default' => 50, 'maximum' => 100 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one row per line.
			)
		);
		$this->route( '/terms', 'POST', 'save_term', $new_term );
		$this->route( '/terms/(?P<id>[\d]+)', 'PUT', 'save_term', $term );
		$this->route( '/terms/(?P<id>[\d]+)', 'DELETE', 'delete_term', array( 'taxonomy' => $taxonomy ) );
	}

	/**
	 * Register one route.
	 *
	 * @param string                              $path     Path after /manage.
	 * @param string                              $method   HTTP method.
	 * @param string                              $callback Method of this class.
	 * @param array<string, array<string, mixed>> $args     Arguments.
	 * @return void
	 */
	private function route( string $path, string $method, string $callback, array $args = array() ): void {
		register_rest_route(
			WB_LISTORA_REST_NAMESPACE,
			'/manage' . $path,
			array(
				array(
					'methods'             => 'PUT' === $method ? WP_REST_Server::EDITABLE : $method,
					'callback'            => fn( WP_REST_Request $request ) => rest_ensure_response( $this->$callback( $request ) ),
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'args'                => $args,
				),
			)
		);
	}

	/**
	 * The listing a request names.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $status  Status it must have, '' for any but the bin.
	 * @return \WP_Post|WP_Error
	 */
	private static function listing( WP_REST_Request $request, string $status = '' ) {
		$post = get_post( (int) $request->get_param( 'id' ) );
		if ( ! $post || 'listora_listing' !== $post->post_type || ( 'trash' === $post->post_status && 'trash' !== $status ) ) {
			return new WP_Error( 'listora_listing_not_found', __( 'Listing not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		if ( '' !== $status && $status !== $post->post_status ) {
			return new WP_Error(
				'listora_wrong_status',
				'trash' === $status ? __( 'This listing is not in the bin.', 'wb-listora' ) : __( 'This listing is not waiting for its email check.', 'wb-listora' ),
				array( 'status' => 409 )
			);
		}
		return $post;
	}

	/**
	 * Accept a listing without its email check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function verify_email( WP_REST_Request $request ) {
		$post = self::listing( $request, 'pending_verification' );
		return is_wp_error( $post ) ? $post : array(
			'id'     => $post->ID,
			'status' => Listing_Columns::mark_verified( $post->ID ),
		);
	}

	/**
	 * Take a listing out of the bin.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function restore_listing( WP_REST_Request $request ) {
		$post = self::listing( $request, 'trash' );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! wp_untrash_post( $post->ID ) ) {
			return new WP_Error( 'listora_not_restored', __( 'The site did not restore this listing.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		return array(
			'id'     => $post->ID,
			'status' => (string) get_post_status( $post->ID ),
		);
	}

	/**
	 * Give a listing another owner.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function set_author( WP_REST_Request $request ) {
		$post = self::listing( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$user_id = (int) $request->get_param( 'user_id' );
		if ( ! is_user_member_of_blog( $user_id ) ) {
			return new WP_Error( 'listora_member_not_found', __( 'Member not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		$saved = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_author' => $user_id,
			),
			true
		);
		return is_wp_error( $saved ) ? $saved : array(
			'id'      => $post->ID,
			'user_id' => (int) get_post_field( 'post_author', $post->ID ),
			'status'  => (string) get_post_status( $post->ID ),
		);
	}

	/**
	 * Send renewal reminders. One wrong id stops all of them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function send_reminders( WP_REST_Request $request ) {
		$ids   = array_values( array_unique( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) );
		$wrong = array_filter( $ids, static fn( int $id ) => 'listora_listing' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) );
		if ( $wrong ) {
			/* translators: %s: comma-separated ids */
			return new WP_Error( 'listora_listing_not_found', sprintf( __( 'Nothing was sent. These are not listings: %s.', 'wb-listora' ), implode( ', ', $wrong ) ), array( 'status' => 404 ) );
		}
		array_map( array( Listing_Columns::class, 'remind' ), $ids );
		return array( 'reminded' => count( $ids ) );
	}

	/**
	 * Send an email from the log again.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function resend_email( WP_REST_Request $request ) {
		$id  = (int) $request->get_param( 'id' );
		$row = Email_Log::get( $id );
		if ( ! $row ) {
			return new WP_Error( 'listora_email_not_found', __( 'This email is not in the log.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		if ( ! Email_Log::resend( $id ) ) {
			return new WP_Error( 'listora_email_not_sent', '' === (string) $row['body'] ? __( 'The text of this email was not kept, so it cannot be sent again.', 'wb-listora' ) : __( 'The site could not send this email. The log says why.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		return array(
			'sent'      => true,
			'recipient' => (string) $row['recipient'],
		);
	}

	/**
	 * One email as the API shows it.
	 *
	 * @param string               $event Event key.
	 * @param array<string, mixed> $row   Its row in the event map.
	 * @return array<string, mixed>
	 */
	private static function template( string $event, array $row ): array {
		return array(
			'event'        => $event,
			'label'        => (string) $row['label'],
			'description'  => (string) $row['desc'],
			'to'           => (string) $row['to'],
			'placeholders' => array_map( static fn( $name ) => '{' . $name . '}', array_values( $row['placeholders'] ) ),
			'customized'   => Email_Templates_Page::is_customized( $event ),
			'subject'      => Email_Templates_Page::get_override( $event, 'subject' ),
			'body'         => Email_Templates_Page::get_override( $event, 'body' ),
		);
	}

	/**
	 * The emails and the owner's own texts.
	 *
	 * @return array<string, mixed>
	 */
	private function get_templates(): array {
		$map = Email_Templates_Page::get_event_map();
		return array(
			'templates' => array_map( array( self::class, 'template' ), array_map( 'strval', array_keys( $map ) ), array_values( $map ) ),
			'total'     => count( $map ),
		);
	}

	/**
	 * Change the text of one email.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function update_template( WP_REST_Request $request ) {
		$changes = array_filter(
			array(
				'subject' => $request->get_param( 'subject' ),
				'body'    => $request->get_param( 'body' ),
			),
			'is_string'
		);
		if ( ! $changes ) {
			return new WP_Error( 'listora_nothing_to_change', __( 'Send a subject, a body or both.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		return $this->save_template( (string) $request->get_param( 'event' ), $changes );
	}

	/**
	 * Take one email back to its default text.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function reset_template( WP_REST_Request $request ) {
		return $this->save_template(
			(string) $request->get_param( 'event' ),
			array(
				'subject' => '',
				'body'    => '',
			)
		);
	}

	/**
	 * Save the text of one email.
	 *
	 * @param string                $event   Event key.
	 * @param array<string, string> $changes Subject, body or both.
	 * @return array<string, mixed>|WP_Error
	 */
	private function save_template( string $event, array $changes ) {
		$map = Email_Templates_Page::get_event_map();
		if ( ! isset( $map[ $event ] ) ) {
			return new WP_Error( 'listora_unknown_email', __( 'There is no such email. The keys are in get-email-templates.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		Email_Templates_Page::set_override( $event, $changes );
		return self::template( $event, $map[ $event ] );
	}

	/**
	 * Rebuild the search index in the background.
	 *
	 * @return array<string, mixed>
	 */
	private function reindex(): array {
		Search_Indexer::schedule_full_reindex();
		return array( 'scheduled' => true );
	}

	/**
	 * Create a missing page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function create_page( WP_REST_Request $request ) {
		$key     = (string) $request->get_param( 'page' );
		$page_id = Page_Registry::get_id( $key );
		if ( $page_id > 0 ) {
			/* translators: %d: page id */
			return new WP_Error( 'listora_page_exists', sprintf( __( 'This page exists already: id %d.', 'wb-listora' ), $page_id ), array( 'status' => 409 ) );
		}
		$page_id = Page_Registry::create( $key );
		if ( ! $page_id ) {
			return new WP_Error( 'listora_page_not_created', __( 'The site did not create the page.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		return array(
			'id'  => $page_id,
			'url' => (string) get_permalink( $page_id ),
		);
	}

	/**
	 * Put the pages no menu has yet into the site menu.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function add_to_menu() {
		if ( ! Menu_Prompt::target_menu_ids() ) {
			return new WP_Error( 'listora_no_menu', __( 'This site has no classic menu to add pages to. A block theme keeps its menu in the site editor.', 'wb-listora' ), array( 'status' => 409 ) );
		}
		return array( 'added' => Menu_Prompt::add_pages() );
	}

	/**
	 * The directory plugins listings can be moved from.
	 *
	 * @return array<string, mixed>
	 */
	private function get_migrations(): array {
		$sources = array();
		foreach ( Migration_Base::get_migrators() as $migrator ) {
			$sources[] = array(
				'id'    => $migrator->get_source_slug(),
				'name'  => $migrator->get_source_name(),
				'found' => (bool) $migrator->detect(),
			);
		}
		return array( 'sources' => $sources );
	}

	/**
	 * Move the listings of another directory plugin.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function run_migration( WP_REST_Request $request ) {
		return Migration_Base::run_source( (string) $request->get_param( 'source' ), (bool) $request->get_param( 'dry_run' ) );
	}

	/**
	 * How far a migration is.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function get_migration( WP_REST_Request $request ) {
		$run = Background_Import::get_progress( (string) $request->get_param( 'run_id' ) );
		if ( ! $run || 'migration' !== $run['kind'] ) {
			return new WP_Error( 'listora_migration_not_found', __( 'Migration not found.', 'wb-listora' ), array( 'status' => 404 ) );
		}
		return $run;
	}

	/**
	 * One page of the listings export.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function export_listings( WP_REST_Request $request ): array {
		return CSV_Exporter::page( array_diff_key( $request->get_params(), array( 'page' => 1 ) ), (int) $request->get_param( 'page' ) );
	}

	/**
	 * Import listings from text.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function import_listings( WP_REST_Request $request ) {
		$format  = (string) $request->get_param( 'format' );
		$type    = (string) $request->get_param( 'type_slug' );
		$dry_run = (bool) $request->get_param( 'dry_run' );
		$mapping = (array) $request->get_param( 'mapping' );
		if ( ! \WBListora\Core\Listing_Type_Registry::instance()->get( $type ) ) {
			return new WP_Error( 'listora_type_not_found', __( 'There is no such listing type.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		if ( 'csv' === $format ) {
			$fields = CSV_Importer::get_mappable_fields( $type );
			$wrong  = array_diff( $mapping, array_map( 'strval', array_keys( $fields ) ) );
			if ( ! $mapping || $wrong || array_filter( array_keys( $mapping ), static fn( $column ) => ! rest_is_integer( $column ) || $column < 0 ) ) {
				/* translators: %s: comma-separated field names */
				return new WP_Error( 'listora_import_invalid_mapping', sprintf( __( 'Nothing was imported. Send mapping as column number => field. The fields are: %s.', 'wb-listora' ), implode( ', ', array_keys( $fields ) ) ), array( 'status' => 400 ) );
			}
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = wp_tempnam( 'listora-import' );
		if ( false === file_put_contents( $file, (string) $request->get_param( 'content' ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file outside uploads, removed below.
			return new WP_Error( 'listora_import_unwritable', __( 'The site could not write a temporary file.', 'wb-listora' ), array( 'status' => 500 ) );
		}
		try {
			if ( 'csv' === $format ) {
				$result = CSV_Importer::import( $file, $type, $mapping, $dry_run );
			} else {
				$result = 'json' === $format ? JSON_Importer::import( $file, $type, $dry_run ) : GeoJSON_Importer::import( $file, $type, $dry_run );
			}
		} finally {
			wp_delete_file( $file );
		}
		return array(
			'imported' => (int) $result['imported'],
			'errors'   => (int) $result['errors'],
			'skipped'  => (int) $result['skipped'],
			'messages' => array_values( (array) $result['messages'] ),
			'dry_run'  => $dry_run,
		);
	}

	/**
	 * One category, tag, location or feature as the API shows it.
	 *
	 * @param \WP_Term $term Term.
	 * @param string   $kind Key of TAXONOMIES.
	 * @return array<string, mixed>
	 */
	private static function term( \WP_Term $term, string $kind ): array {
		$link = get_term_link( $term );
		$data = array(
			'id'          => $term->term_id,
			'name'        => wb_listora_decode_text( $term->name ),
			'slug'        => $term->slug,
			'description' => $term->description,
			'parent'      => $term->parent,
			'count'       => $term->count,
			'url'         => is_wp_error( $link ) ? '' : $link,
		);
		foreach ( self::LOOK[ $kind ] ?? array() as $part ) {
			$value         = get_term_meta( $term->term_id, '_listora_' . $part, true );
			$data[ $part ] = 'image' === $part ? (int) $value : (string) $value;
		}
		return $data;
	}

	/**
	 * List the categories, tags, locations or features.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function get_terms( WP_REST_Request $request ) {
		$kind     = (string) $request->get_param( 'taxonomy' );
		$per_page = (int) $request->get_param( 'per_page' );
		$query    = array(
			'taxonomy'   => self::TAXONOMIES[ $kind ],
			'hide_empty' => false,
			'search'     => (string) $request->get_param( 'search' ),
		);
		$total    = wp_count_terms( $query );
		$terms    = get_terms(
			$query + array(
				'number' => $per_page,
				'offset' => ( (int) $request->get_param( 'page' ) - 1 ) * $per_page,
			)
		);
		if ( is_wp_error( $terms ) || is_wp_error( $total ) ) {
			return is_wp_error( $terms ) ? $terms : $total;
		}
		$search = (string) $request->get_param( 'search' );
		return array(
			'more_url' => admin_url( 'edit-tags.php?post_type=listora_listing&taxonomy=' . self::TAXONOMIES[ $kind ] . ( '' === $search ? '' : '&s=' . rawurlencode( $search ) ) ),
			'terms'    => array_map( static fn( \WP_Term $term ) => self::term( $term, $kind ), array_values( $terms ) ),
			'total'    => (int) $total,
			'pages'    => (int) ceil( (int) $total / $per_page ),
		);
	}

	/**
	 * Create or change a category, tag, location or feature.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function save_term( WP_REST_Request $request ) {
		$kind     = (string) $request->get_param( 'taxonomy' );
		$taxonomy = self::TAXONOMIES[ $kind ];
		$id       = (int) $request->get_param( 'id' );
		$look     = array_filter( array_intersect_key( $request->get_params(), array_flip( array( 'icon', 'color', 'image' ) ) ), static fn( $value ) => null !== $value );
		$fields   = array_filter( array_intersect_key( $request->get_params(), array_flip( array( 'name', 'slug', 'description', 'parent' ) ) ), static fn( $value ) => null !== $value );

		if ( null !== $request->get_param( 'id' ) && ! get_term( $id, $taxonomy ) instanceof \WP_Term ) {
			return self::no_term();
		}
		$wrong = array_diff( array_keys( $look ), self::LOOK[ $kind ] ?? array() );
		if ( ! empty( $fields['parent'] ) && ! is_taxonomy_hierarchical( $taxonomy ) ) {
			$wrong[] = 'parent';
		}
		if ( $wrong ) {
			/* translators: 1: comma-separated inputs, 2: kind, such as "tag" */
			return new WP_Error( 'listora_term_input', sprintf( __( 'Nothing was saved. %1$s cannot be set for: %2$s.', 'wb-listora' ), implode( ', ', $wrong ), $kind ), array( 'status' => 400 ) );
		}
		if ( ! empty( $look['image'] ) && ! wp_attachment_is_image( (int) $look['image'] ) ) {
			return new WP_Error( 'listora_term_input', __( 'Nothing was saved. The image must be the media id of a picture.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		if ( ! empty( $fields['parent'] ) && ( (int) $fields['parent'] === $id || ! get_term( (int) $fields['parent'], $taxonomy ) instanceof \WP_Term ) ) {
			return new WP_Error( 'listora_term_input', __( 'Nothing was saved. There is no such parent.', 'wb-listora' ), array( 'status' => 400 ) );
		}
		if ( isset( $fields['name'] ) ) {
			$fields['name'] = wb_listora_clean_line( $fields['name'] );
			if ( '' === $fields['name'] ) {
				return new WP_Error( 'listora_term_input', __( 'Nothing was saved. Send a name.', 'wb-listora' ), array( 'status' => 400 ) );
			}
		}

		$fields = wp_slash( $fields );
		$saved  = $id ? wp_update_term( $id, $taxonomy, $fields ) : wp_insert_term( $fields['name'], $taxonomy, $fields );
		if ( is_wp_error( $saved ) ) {
			return new WP_Error( 'listora_term_not_saved', $saved->get_error_message(), array( 'status' => 'term_exists' === $saved->get_error_code() ? 409 : 400 ) );
		}
		Taxonomy_Fields::save_look( (int) $saved['term_id'], $look );
		$term = get_term( (int) $saved['term_id'], $taxonomy );
		return $term instanceof \WP_Term ? self::term( $term, $kind ) : self::no_term();
	}

	/**
	 * Delete a category, tag, location or feature. The listings stay.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>|WP_Error
	 */
	private function delete_term( WP_REST_Request $request ) {
		$deleted = wp_delete_term( (int) $request->get_param( 'id' ), self::TAXONOMIES[ (string) $request->get_param( 'taxonomy' ) ] );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		return $deleted ? array( 'deleted' => true ) : self::no_term();
	}

	/**
	 * The answer for an id that is not in the list asked for.
	 *
	 * @return WP_Error
	 */
	private static function no_term(): WP_Error {
		return new WP_Error( 'listora_term_not_found', __( 'There is no such item in this list.', 'wb-listora' ), array( 'status' => 404 ) );
	}
}
