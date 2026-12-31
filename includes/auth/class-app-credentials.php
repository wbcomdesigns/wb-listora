<?php
/**
 * Trade a member's ordinary WordPress login for an Application Password
 * (core only mints one for a caller that already has one, or via wp-admin).
 *
 * Not a second auth system: `wp_authenticate()` runs every `authenticate`
 * filter (security plugins, 2FA). The authorize flow stays the app's default;
 * if the site wants more than a password this answers 409 and sends the
 * member through it. SECURITY: a real password makes this a brute-force
 * oracle, so it is TLS-gated, rate-limited per IP AND per username before any
 * credential is read (failures only), uniform in its failure message (no
 * account enumeration), owner-switchable, and never logs the password.
 *
 * @package WBListora\Auth
 */

namespace WBListora\Auth;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_User;

/**
 * The credentials-for-app-password exchange.
 *
 * @since 1.4.0
 */
class App_Credentials {

	/**
	 * Failed attempts allowed for one typed login before lockout.
	 */
	const MAX_FAILURES = 5;

	/**
	 * Failed attempts allowed for one address before lockout: more, because members share addresses.
	 */
	const MAX_IP_FAILURES = 30;

	/**
	 * Failure-count window (and lockout length) in seconds.
	 */
	const FAILURE_WINDOW = 900;

	/**
	 * Error codes that mean "those credentials were wrong".
	 *
	 * Anything else from `wp_authenticate()` means the site rejected the
	 * sign-in for its OWN reason — a second factor, a security plugin — which
	 * is a different answer and gets a different status. Collapsed so the
	 * response cannot answer "does this account exist?".
	 */
	const CREDENTIAL_FAILURE_CODES = array(
		'invalid_username',
		'invalid_email',
		'incorrect_password',
		'authentication_failed',
	);

	/**
	 * Stop auth cookies for the rest of a request an application password signed in, so an app key (through
	 * core's own /wp/v2/users/me password change, say) never becomes a website session. Named, at the last
	 * priority, so no other filter or temporary stop takes it off.
	 *
	 * @return bool Always false.
	 */
	public static function block_auth_cookies(): bool {
		return false;
	}

	/**
	 * Is the credentials exchange available on this site?
	 *
	 * Owner switch, default ON. An owner running 2FA will want every member on
	 * the interactive flow, and turning this off is how they say so.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		// The app itself must be on (Pro active, licence valid): the same rule the app-config advertises.
		$on = App_Connect::app_enabled() && (bool) get_option( 'wb_listora_app_password_login', true );

		/**
		 * Filter whether members may exchange a WordPress password for an
		 * Application Password.
		 *
		 * @since 1.4.0
		 *
		 * @param bool $on Whether the exchange is available.
		 */
		return (bool) apply_filters( 'wb_listora_app_password_login_enabled', $on );
	}

	/**
	 * Exchange credentials for an Application Password.
	 *
	 * @param string $username Username or email.
	 * @param string $password The member's account password.
	 * @param string $app_name Label shown in the member's profile.
	 * @param string $app_id   Stable per-install id; `App_Connect`'s pruner
	 *                         keys reconnect-replacement on it.
	 * @return array{user_login: string, password: string, app_id: string}|WP_Error
	 */
	public static function exchange( $username, $password, $app_name, $app_id ) {
		if ( ! self::is_enabled() ) {
			// Name the real cause: a missing Pro or licence is not the owner's switch.
			$reason = App_Connect::off_reason();
			return new WP_Error(
				'wb_listora_app_passwords_off',
				match ( $reason ) {
					/* translators: %s: product name */
					'pro_inactive'     => sprintf( __( 'App sign-in needs %s Pro, which is not active on this site. Ask the site owner.', 'wb-listora' ), wb_listora_brand_name() ),
					/* translators: %s: product name */
					'licence_inactive' => sprintf( __( 'App sign-in needs an active %s Pro license on this site. Ask the site owner.', 'wb-listora' ), wb_listora_brand_name() ),
					default            => __( 'This site has turned off app sign-in. Ask the site owner to enable it.', 'wb-listora' ),
				},
				array(
					'status' => 403,
					'reason' => '' !== $reason ? $reason : 'switched_off',
				)
			);
		}

		// Core refuses to issue Application Passwords without TLS, and so must
		// we: this request carries the real account password. A local dev
		// environment is the documented exception, and it is core's own.
		if ( ! wp_is_application_passwords_available() ) {
			return new WP_Error(
				'wb_listora_app_passwords_off',
				__( 'This site cannot issue app passwords. It needs a secure (https) connection.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		// The password field takes the account password only, as wp-login.php does. On a REST
		// request core would also accept an application password here, so a leaked, revocable
		// app credential could be exchanged for a fresh one that outlives its revoke.
		add_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
		// Only the typed password may pass here: a browser's login cookie never mints an app password.
		$cookie = remove_filter( 'authenticate', 'wp_authenticate_cookie', 30 );
		try {
			$user = wp_authenticate( $username, $password );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
			if ( $cookie ) {
				add_filter( 'authenticate', 'wp_authenticate_cookie', 30, 3 );
			}
		}

		if ( is_wp_error( $user ) ) {
			return self::translate_auth_error( $user );
		}

		if ( ! $user instanceof WP_User ) {
			return self::login_failed();
		}

		// `wp_authenticate()` does not log anyone in, but a site's own filters
		// may have primed a session. The app is a stateless client; the
		// credential it gets back IS the session.
		wp_clear_auth_cookie();

		// A suspended or role-less member must not walk away with a fresh working credential; a member whose account
		// only waits to be deleted signs in, because the app is where they cancel it.
		$block = \WBListora\Core\Member_Suspension::block_details( (int) $user->ID );
		if ( null !== $block && 'listora_account_paused' !== $block['code'] ) {
			return new WP_Error( $block['code'], $block['message'], array( 'status' => 403 ) );
		}

		// A password is one factor. A member who set up a second one goes through core's authorize screen, where
		// their two-factor plugin runs; minting here would walk them past it. Not a failed attempt: the password was right.
		if ( self::requires_interactive( $user ) ) {
			return self::second_factor_error();
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error(
				'wb_listora_app_passwords_off',
				__( 'App sign-in is not available for this account.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		// This door is ours, so the mint replaces the install's older rows:
		// App_Connect::forget_older_installs() acts only on a marked mint.
		App_Connect::note_own_connect( (int) $user->ID, (string) $app_id );
		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => $app_name,
				'app_id' => $app_id,
			)
		);

		if ( is_wp_error( $created ) ) {
			return new WP_Error(
				'wb_listora_app_passwords_off',
				__( 'This site could not issue an app password. Ask the site owner to check their settings.', 'wb-listora' ),
				array( 'status' => 403 )
			);
		}

		/**
		 * Fires after a member exchanges their password for an app credential.
		 *
		 * The credential itself is deliberately NOT passed: a listener that
		 * logged it would undo the reason this class is careful.
		 *
		 * @since 1.4.0
		 *
		 * @param int    $user_id  Member who signed in.
		 * @param string $app_id   Stable per-install id.
		 * @param string $app_name Label stored on the credential.
		 */
		do_action( 'wb_listora_app_credential_issued', $user->ID, $app_id, $app_name );

		return array(
			'user_login' => $user->user_login,
			'password'   => $created[0],
			'app_id'     => $app_id,
		);
	}

	/**
	 * Is this bucket (ip:… or user:…) currently locked out?
	 *
	 * @param string $bucket Bucket key.
	 * @return bool
	 */
	public static function is_locked_out( $bucket ) {
		return self::lockout_remaining( $bucket ) > 0;
	}

	/**
	 * Seconds until a locked-out bucket may try again; 0 when not locked out.
	 *
	 * @since 2.0.0
	 *
	 * @param string $bucket Bucket key (e.g. "ip:1.2.3.4" or "typed:alice").
	 * @return int
	 */
	public static function lockout_remaining( $bucket ) {
		$data = get_transient( self::failure_key( $bucket ) );
		$max  = str_starts_with( $bucket, 'ip:' ) ? self::MAX_IP_FAILURES : self::MAX_FAILURES;
		if ( ! is_array( $data ) || (int) ( $data['count'] ?? 0 ) < $max ) {
			return 0;
		}
		return max( 0, self::FAILURE_WINDOW - ( time() - (int) ( $data['start'] ?? 0 ) ) );
	}

	/**
	 * Count a rejected CREDENTIAL against a bucket.
	 *
	 * Only wrong passwords count — a 2FA hand-off or a disabled switch are
	 * both "your password was fine", and counting those would lock out members
	 * who did nothing wrong.
	 *
	 * @param string $bucket Bucket key.
	 * @return void
	 */
	public static function record_failure( $bucket ) {
		$key  = self::failure_key( $bucket );
		$data = get_transient( $key );

		$start = is_array( $data ) && isset( $data['start'] ) ? (int) $data['start'] : 0;

		if ( ! is_array( $data ) || ( time() - $start ) >= self::FAILURE_WINDOW ) {
			$data = array(
				'count' => 0,
				'start' => time(),
			);
		}

		$data['count'] = ( isset( $data['count'] ) ? (int) $data['count'] : 0 ) + 1;

		// ponytail: read-then-write, so a concurrent burst can pass the limit unless the site has a persistent object cache;
		// upgrade to an atomic counter (wp_cache_incr / one SQL increment) if that ever matters.
		set_transient( $key, $data, self::FAILURE_WINDOW );
	}

	/**
	 * An honest member who mistyped twice should not carry those failures.
	 *
	 * @param string $bucket Bucket key.
	 * @return void
	 */
	public static function clear_failures( $bucket ) {
		delete_transient( self::failure_key( $bucket ) );
	}

	/**
	 * Transient key for a bucket's failure counter.
	 *
	 * @param string $bucket Bucket key.
	 * @return string
	 */
	private static function failure_key( $bucket ) {
		return 'wb_listora_apw_fail_' . md5( $bucket );
	}

	/**
	 * Decide what a failed `wp_authenticate()` actually means.
	 *
	 * A wrong password and "this site wants a second factor" are different
	 * answers and must not collapse into one: reporting a 2FA block as a bad
	 * password sends the member round a failing loop; reporting it as success
	 * walks them past a factor the owner configured. Known credential codes
	 * become a uniform 401; everything else becomes a 409 telling the app to
	 * hand off to the interactive flow, which CAN complete a second step.
	 *
	 * @param WP_Error $error The error `wp_authenticate()` returned.
	 * @return WP_Error
	 */
	private static function translate_auth_error( WP_Error $error ) {
		foreach ( $error->get_error_codes() as $code ) {
			if ( in_array( $code, self::CREDENTIAL_FAILURE_CODES, true ) ) {
				// Uniform on purpose: `invalid_username` vs
				// `incorrect_password` is exactly the oracle that answers
				// "does this account exist?".
				return self::login_failed();
			}
		}

		return self::second_factor_error();
	}

	/**
	 * The one answer for a wrong login or password: telling them apart says whether an account exists.
	 *
	 * @since 2.3.1
	 *
	 * @return WP_Error
	 */
	public static function login_failed() {
		return new WP_Error(
			'wb_listora_login_failed',
			__( 'The username or password you entered is incorrect.', 'wb-listora' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * The 409 that sends the member to the website sign-in, which can complete a second step.
	 *
	 * @return WP_Error
	 */
	private static function second_factor_error() {
		return new WP_Error(
			'wb_listora_second_factor',
			__( 'This site needs another step to sign you in. Use the WordPress approval screen instead.', 'wb-listora' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Does this member sign in with a second factor? BuddyNext, Two Factor, Wordfence Login Security and WP 2FA are read
	 * through their own APIs; any other plugin answers through the filter.
	 *
	 * @since 2.3.1
	 *
	 * @param WP_User $user The member whose password was right.
	 * @return bool
	 */
	private static function requires_interactive( WP_User $user ) {
		$owner  = (string) ( App_Connect::bridge_info()['owner'] ?? '' );
		$wanted = self::second_factor_wanted( $user );
		// BuddyNext answered, for this member, that they have no second factor.
		$bn_confirmed_none = is_callable( array( '\BuddyNext\Auth\TwoFactorService', 'is_enabled' ) ) && ! $wanted;
		// Fails closed: staff accounts, and a site where another plugin owns sign-in and cannot be asked.
		$needs = user_can( $user, 'manage_options' ) || user_can( $user, 'edit_others_posts' )
			|| ( 'wb-listora' !== $owner && ! ( 'buddynext' === $owner && $bn_confirmed_none ) )
			|| $wanted;

		/**
		 * Filter whether a member must sign in through the website (core's authorize screen) instead of the
		 * app's password form, e.g. because another plugin gives them a second factor.
		 *
		 * @since 2.3.1
		 *
		 * @param bool    $needs Whether the member has a second factor.
		 * @param WP_User $user  The member.
		 */
		return (bool) apply_filters( 'wb_listora_app_password_requires_interactive', $needs, $user );
	}

	/**
	 * Does a two-factor plugin on this site want a second step from this member, set up or required by role?
	 *
	 * Asked of every member, whoever owns the app bridge. Known: BuddyNext, Two Factor, Wordfence Login Security,
	 * WP 2FA, Solid Security, All-In-One Security, Shield, miniOrange and Loginizer (the last two site-wide). For any
	 * other plugin the owner uses the `wb_listora_app_password_requires_interactive` filter or turns password sign-in off. A plugin that
	 * throws when asked counts as yes.
	 *
	 * @since 2.3.1
	 *
	 * @param WP_User $user The member.
	 * @return bool
	 */
	private static function second_factor_wanted( WP_User $user ) {
		$id     = (int) $user->ID;
		// A plugin whose class is here but whose method is not (a version we do not know) is asked in vain: yes.
		$call   = static fn( array $cb, ...$args ): bool => class_exists( ltrim( $cb[0], '\\' ) ) && ( ! is_callable( $cb ) || (bool) call_user_func( $cb, ...$args ) );
		$checks = array(
			static fn(): bool => $call( array( '\BuddyNext\Auth\TwoFactorService', 'is_enabled' ), $id )
				|| $call( array( '\BuddyNext\Auth\TwoFactorService', 'is_required_for' ), $user ),
			static fn(): bool => $call( array( 'Two_Factor_Core', 'is_user_using_two_factor' ), $id ),
			static function () use ( $user ): bool {
				if ( ! class_exists( '\WordfenceLS\Controller_Users' ) ) {
					return false;
				}
				$shared = array( '\WordfenceLS\Controller_Users', 'shared' );
				if ( ! is_callable( $shared ) ) {
					return true;
				}
				$wf       = $shared();
				$active   = array( $wf, 'has_2fa_active' );
				$required = array( $wf, 'requires_2fa' );
				// Set up, or required for one of the member's roles and not set up yet; a version that cannot say counts as yes.
				return ! is_callable( $active ) || $active( $user )
					|| ! is_callable( $required ) || $required( $user );
			},
			static fn(): bool => $call( array( '\WP2FA\Admin\Helpers\User_Helper', 'is_user_using_two_factor' ), $id )
				|| $call( array( '\WP2FA\Admin\Helpers\User_Helper', 'is_enforced' ), $id, true ),
			static function () use ( $id ): bool {
				$instance = array( 'ITSEC_Two_Factor', 'get_instance' );
				if ( ! is_callable( $instance ) ) {
					return false;
				}
				$solid = $instance();
				return (bool) $solid->is_user_using_two_factor( $id ) || (bool) $solid->user_requires_two_factor( $id );
			},
			static function () use ( $id ): bool {
				$tfa = $GLOBALS['simba_two_factor_authentication'] ?? null; // All-In-One Security and Simba's own plugin.
				if ( ! is_object( $tfa ) ) {
					return false;
				}
				$on       = array( $tfa, 'is_activated_for_user' );
				$by       = array( $tfa, 'is_activated_by_user' );
				$required = array( $tfa, 'is_required_for_user' );
				// A version without these methods cannot say: yes.
				if ( ! is_callable( $on ) || ! is_callable( $by ) || ! is_callable( $required ) ) {
					return true;
				}
				return $on( $id ) && ( $by( $id ) || $required( $id ) );
			},
			static function () use ( $user ): bool {
				if ( ! function_exists( 'shield_security_get_plugin' ) ) {
					return false;
				}
				// @phpstan-ignore-next-line Shield is optional; its function is unknown to the analyser.
				return (bool) shield_security_get_plugin()->getController()->comps->mfa->isSubjectToLoginIntent( $user );
			},
			// No per-member answer from these two: two-factor switched on for the site counts.
			static fn(): bool => defined( 'MO2F_VERSION' )
				&& ( 1 === (int) get_site_option( 'mo2f_activate_plugin', 1 ) || 1 === (int) get_site_option( 'mo2f_allow_user_optin' ) ),
			static fn(): bool => defined( 'LOGINIZER_VERSION' )
				&& array() !== array_filter( array_intersect_key( (array) get_option( 'loginizer_2fa', array() ), array_flip( array( '2fa_app', '2fa_email', '2fa_email_force', '2fa_passkey', 'question' ) ) ) ),
		);
		foreach ( $checks as $check ) {
			try {
				if ( $check() ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}
		return false;
	}
}
