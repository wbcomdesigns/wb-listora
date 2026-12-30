<?php
/**
 * Verify: a request signed in with an application password never gets website login cookies.
 *
 * Core's own POST /wp/v2/users/me re-issues the login cookie when the password changes (wp_update_user()), so
 * without the guard an app key became a browser session that skips the website's second step. Real HTTP
 * (loopback), because Basic auth only exists over a real request.
 *
 * Usage: wp eval-file bin/verify-app-key-no-cookie.php
 *
 * @package WBListora
 */

defined( 'ABSPATH' ) || exit( 1 );

$wbl_login = 'wbl_ak_' . wp_generate_password( 6, false, false );
$wbl_id    = wp_insert_user(
	array(
		'user_login' => $wbl_login,
		'user_pass'  => 'Ak!' . wp_generate_password( 16, false, false ),
		'user_email' => $wbl_login . '@example.test',
		'role'       => 'subscriber',
	)
);
$wbl_key   = WP_Application_Passwords::create_new_application_password( $wbl_id, array( 'name' => 'verify device' ) );
$wbl_r     = wp_remote_post(
	rest_url( 'wp/v2/users/me' ),
	array(
		'timeout'   => 30,
		'sslverify' => false,
		'headers'   => array( 'Authorization' => 'Basic ' . base64_encode( $wbl_login . ':' . $wbl_key[0] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the Basic auth header.
		'body'      => array( 'password' => 'Ak!' . wp_generate_password( 16, false, false ) ),
	)
);
$wbl_code  = (int) wp_remote_retrieve_response_code( $wbl_r );
$wbl_auth  = array_filter(
	array_map( static fn( $c ) => $c->name, (array) wp_remote_retrieve_cookies( $wbl_r ) ),
	static fn( $n ) => str_starts_with( $n, 'wordpress_' ) && ! str_starts_with( $n, 'wordpress_test_cookie' )
);
$wbl_fail  = 0;

$wbl_ok    = 200 === $wbl_code;
$wbl_fail += $wbl_ok ? 0 : 1;
echo ( $wbl_ok ? '  PASS' : '  FAIL' ) . "  the app-key request changed the password ({$wbl_code})\n";
$wbl_ok    = array() === $wbl_auth;
$wbl_fail += $wbl_ok ? 0 : 1;
echo ( $wbl_ok ? '  PASS' : '  FAIL' ) . '  no website login cookie came back' . ( $wbl_ok ? '' : ': ' . implode( ', ', $wbl_auth ) ) . "\n";

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $wbl_id );
exit( $wbl_fail ? 1 : 0 );
