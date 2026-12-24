<?php
/**
 * Setup state, and the parts of setup that need no decision.
 *
 * The steps are the dashboard's Getting Started list, so both always agree. What needs the
 * owner's choice (types, place, map, payments) is reported, never guessed.
 *
 * @package WBListora\Core
 * @since 2.3.0
 */

namespace WBListora\Core;

use WBListora\Admin\Admin;
use WBListora\Admin\Setup_Wizard;

defined( 'ABSPATH' ) || exit;

/**
 * Used by the manage/setup REST route.
 */
class Setup {

	/**
	 * What is done, what is not, and where to do it.
	 *
	 * @return array{complete: bool, steps: array<int, array<string, mixed>>, can_fix: string[]}
	 */
	public static function state(): array {
		$can_fix = array_merge( ...array_values( array_column( self::fixes(), 'missing' ) ) );
		$steps   = array();
		foreach ( Admin::get_onboarding_checklist() as $item ) {
			$steps[] = array(
				'label' => $item['label'],
				'done'  => $item['done'],
				'where' => '' !== $item['url'] ? $item['url'] : admin_url( 'admin.php?page=listora' ),
			);
		}
		return array(
			'complete' => ! $can_fix,
			'steps'    => $steps,
			'can_fix'  => $can_fix,
		);
	}

	/**
	 * Do every missing part that needs no decision. What is there already is left as it is.
	 *
	 * @param bool $dry_run Only say what would be done.
	 * @return string[] What was, or would be, done.
	 */
	public static function run( bool $dry_run = false ): array {
		$done = array();
		foreach ( self::fixes() as $fix ) {
			if ( ! $fix['missing'] ) {
				continue;
			}
			if ( ! $dry_run ) {
				$fix['run']();
			}
			$done = array_merge( $done, $fix['missing'] );
		}
		return $done;
	}

	/**
	 * Run first-time setup work while no other request of this site does.
	 *
	 * A database lock, so nothing is stored and a request that dies lets go of it. The others wait, so the
	 * work must look again at what exists: what this request had read before is dropped here.
	 *
	 * @since 2.3.0
	 *
	 * @param callable $work    The work; it may call this again.
	 * @param string[] $options Options the work reads.
	 * @return bool False when another request was still busy after 10 seconds; the work did not run.
	 */
	public static function one_at_a_time( callable $work, array $options ): bool {
		global $wpdb;

		$lock = 'wb_listora_' . md5( $wpdb->dbname . $wpdb->prefix );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock has no WordPress API.
		// '0' is a timeout. NULL: this database has no locks, go on without.
		if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $lock ) ) ) {
			return false;
		}

		try {
			wp_cache_delete_multiple( array_merge( array( 'alloptions', 'notoptions' ), $options ), 'options' );
			wp_cache_delete( 'last_changed', 'posts' ); // Or a search for a page answers from before the wait.
			$work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $lock ) );
		}
		// phpcs:enable
		return true;
	}

	/**
	 * The parts, in the order they run.
	 *
	 * @return array<string, array{missing: string[], run: callable}>
	 */
	private static function fixes(): array {
		$created = (array) get_option( Page_Registry::OPTION_CREATED, array() );
		$pages   = array();
		foreach ( array_intersect_key( Page_Registry::all(), array_flip( array( 'directory', 'submission', 'dashboard' ) ) ) as $key => $page ) {
			// A page the owner deleted stays deleted; Settings > General > Pages makes it again.
			if ( ! Page_Registry::get_id( $key ) && ! isset( $created[ $key ] ) ) {
				/* translators: %s: page title */
				$pages[] = sprintf( __( 'Page: %s', 'wb-listora' ), $page['default_title'] );
			}
		}

		$roles = array();
		foreach ( Capabilities::missing_roles() as $role ) {
			/* translators: %s: role name */
			$roles[] = sprintf( __( 'Permissions of the role %s', 'wb-listora' ), translate_user_role( $role ) );
		}

		$fixes = array(
			'pages'    => array(
				'missing' => $pages,
				'run'     => array( \WBListora\Activator::class, 'ensure_essential_pages' ),
			),
			'roles'    => array(
				'missing' => $roles,
				'run'     => static fn() => ( new Capabilities() )->add_caps(),
			),
			'defaults' => array(
				'missing' => Admin::is_setup_complete() ? array() : array( __( 'Standard map and email settings, and setup marked as finished', 'wb-listora' ) ),
				'run'     => static fn() => Setup_Wizard::finalize_setup( array() ),
			),
		);

		/**
		 * Filter the parts of setup that can be done without a decision of the owner.
		 *
		 * @since 2.3.0
		 *
		 * @param array<string, array{missing: string[], run: callable}> $fixes Names of what is missing, and what makes them.
		 */
		return (array) apply_filters( 'wb_listora_setup_fixes', $fixes );
	}
}
