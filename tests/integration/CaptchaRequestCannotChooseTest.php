<?php
/**
 * The request cannot pick or skip the CAPTCHA check: the configured provider always
 * runs, and only a real application-password login bypasses it.
 *
 * @package WBListora\Tests
 */

use WBListora\Captcha;

/**
 * @group listora
 */
class CaptchaRequestCannotChooseTest extends WP_UnitTestCase {

	/** @var array<string,mixed> Last siteverify response body to return. */
	private $answer = array( 'success' => false );

	public function set_up() {
		parent::set_up();
		$this->use_provider( 'recaptcha_v3' );
		add_filter(
			'pre_http_request',
			function () {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( $this->answer ),
				);
			}
		);
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		unset( $_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['wp_application_password_used'] );
		parent::tear_down();
	}

	private function use_provider( string $provider ): void {
		update_option(
			'wb_listora_settings',
			array(
				'captcha_provider'   => $provider,
				'captcha_site_key'   => 'site123',
				'captcha_secret_key' => 'secret123',
			)
		);
		wb_listora_get_setting( null, null, true );
	}

	public function test_an_unknown_provider_in_the_request_still_runs_the_configured_check() {
		$this->assertWPError( Captcha::verify( 'x', 'x' ) );
		$this->assertWPError( Captcha::verify( 'x', 'none' ) );
	}

	public function test_naming_v2_on_a_v3_site_keeps_the_score_check() {
		$this->answer = array(
			'success' => true,
			'score'   => 0.1,
		);
		$this->assertWPError( Captcha::verify( 'tok', 'recaptcha_v2' ) );
	}

	public function test_a_bare_basic_header_does_not_skip_the_check() {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode( 'junk:junk' );
		$this->assertWPError( Captcha::verify( 'tok', '' ) );
	}

	public function test_a_real_application_password_login_skips_it() {
		$GLOBALS['wp_application_password_used'] = 'uuid';
		$this->assertTrue( Captcha::verify( '', '' ) );
	}

	public function test_a_passing_token_passes() {
		$this->answer = array(
			'success' => true,
			'score'   => 0.9,
		);
		$this->assertTrue( Captcha::verify( 'tok', 'whatever' ) );
	}

	public function test_a_stored_value_that_is_no_provider_means_no_captcha() {
		$this->use_provider( 'zzbogus' );
		$this->assertSame( 'none', Captcha::get_provider() );
		$this->assertFalse( Captcha::is_enabled() );
		$this->assertTrue( Captcha::verify( '', '' ) ); // The form shows no widget, so it must not demand a token.

		$this->use_provider( 'cloudflare_turnstile' );
		$this->assertSame( 'cloudflare_turnstile', Captcha::get_provider() );
		$this->assertWPError( Captcha::verify( '', '' ) );
	}
}
