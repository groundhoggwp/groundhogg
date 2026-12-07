<?php

use function Groundhogg\is_staging_environment;
use function Groundhogg\is_staging_host;

/**
 * Staging detection judges the site's own address, never the current request, so a cron or loopback request on a live
 * site can't switch its email to Log Only while the admin screens say all is well.
 */
class Staging_Environment_Tests extends GH_UnitTestCase {

	protected $server = [];

	protected $home_filter;

	protected static $sent = [];

	public function set_up() {
		parent::set_up();

		if ( wp_get_environment_type() !== 'production' ) {
			$this->markTestSkipped( 'The test site has to be a production environment.' );
		}

		foreach ( [ 'GROUNDHOGG_IS_STAGING', 'WP_STAGING', 'PANTHEON_ENVIRONMENT', 'KINSTA_ENV', 'WPENGINE_ENV' ] as $constant ) {
			if ( defined( $constant ) ) {
				$this->markTestSkipped( "$constant is defined on the test site." );
			}
		}

		$this->server = $_SERVER;
		self::$sent   = [];
	}

	public function tear_down() {
		$_SERVER = $this->server;

		if ( $this->home_filter ) {
			remove_filter( 'home_url', $this->home_filter );
			$this->home_filter = null;
		}

		remove_all_filters( 'groundhogg/is_staging_environment' );
		Groundhogg_Email_Services::register( 'log_only', 'Log Only', 'Groundhogg\log_only' );
		delete_option( 'gh_marketing_email_service' );
		delete_option( 'gh_allow_email_in_staging' );
		Groundhogg_Email_Services::set_current_message_type( null );

		parent::tear_down();
	}

	protected function site_at( string $url ) {

		if ( $this->home_filter ) {
			remove_filter( 'home_url', $this->home_filter );
		}

		$this->home_filter = function () use ( $url ) {
			return $url;
		};

		add_filter( 'home_url', $this->home_filter );
	}

	protected function request_from( string $host, string $ip ) {
		$_SERVER['HTTP_HOST']   = $host;
		$_SERVER['REMOTE_ADDR'] = $ip;

		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP'], $_SERVER['HTTP_X_REAL_IP'] );
	}

	/**
	 * The table from the issue: the request no longer matters, and production domains aren't caught by substrings
	 *
	 * @dataProvider live_sites_and_requests
	 */
	public function test_a_live_site_is_not_staging_whatever_the_request( string $home, string $request_host, string $ip ) {

		$this->site_at( $home );
		$this->request_from( $request_host, $ip );

		$this->assertFalse( is_staging_environment() );
	}

	public function live_sites_and_requests() {
		return [
			'normal request'                => [ 'https://mysalesday.io', 'mysalesday.io', '203.0.113.5' ],
			'loopback from ::1'             => [ 'https://mysalesday.io', 'mysalesday.io', '::1' ],
			'server cron to localhost'      => [ 'https://mysalesday.io', 'localhost', '127.0.0.1' ],
			'server cron to 127.0.0.1'      => [ 'https://mysalesday.io', '127.0.0.1', '127.0.0.1' ],
			'cron to localhost from ::1'    => [ 'https://mysalesday.io', 'localhost', '::1' ],
			'dev inside a word'             => [ 'https://mydev.com', 'mydev.com', '203.0.113.5' ],
			'the public .dev TLD'           => [ 'https://example.dev', 'example.dev', '203.0.113.5' ],
			'test inside a word'            => [ 'https://shop.testimonials.com', 'shop.testimonials.com', '1.2.3.4' ],
			'dev as the domain'             => [ 'https://dev.to', 'dev.to', '1.2.3.4' ],
			'www and dev as the domain'     => [ 'https://www.dev.to', 'www.dev.to', '1.2.3.4' ],
			'test as the domain'            => [ 'https://test.com', 'test.com', '1.2.3.4' ],
			'staging as the domain'         => [ 'https://staging.com', 'staging.com', '1.2.3.4' ],
			'staging inside a label'        => [ 'https://mystaging.example.com', 'mystaging.example.com', '1.2.3.4' ],
			'dev at the start of a word'    => [ 'https://devops-team.example.com', 'devops-team.example.com', '1.2.3.4' ],
			'staging in the path'           => [ 'https://example.com/staging', 'example.com', '1.2.3.4' ],
			'a private IP'                  => [ 'http://192.168.1.20', '192.168.1.20', '192.168.1.5' ],
		];
	}

	/**
	 * @dataProvider staging_sites
	 */
	public function test_a_site_at_a_local_or_staging_address_is_staging_whatever_the_request( string $home ) {

		$this->site_at( $home );
		$this->request_from( 'mysalesday.io', '203.0.113.5' );

		$this->assertTrue( is_staging_environment() );
	}

	public function staging_sites() {
		return [
			'localhost'               => [ 'http://localhost' ],
			'localhost with a port'   => [ 'http://localhost:8080' ],
			'127.0.0.1'               => [ 'http://127.0.0.1' ],
			'another 127 address'     => [ 'http://127.0.1.1/wp' ],
			'IPv6 loopback'           => [ 'http://[::1]:8080' ],
			'.local'                  => [ 'https://mysite.local' ],
			'.test'                   => [ 'https://mysite.test' ],
			'.localhost'              => [ 'https://mysite.localhost' ],
			'staging subdomain'       => [ 'https://staging.example.com' ],
			'numbered staging'        => [ 'https://staging2.example.com' ],
			'dev subdomain'           => [ 'https://dev.example.com' ],
			'development subdomain'   => [ 'https://development.example.com' ],
			'test subdomain'          => [ 'https://test.example.com' ],
			'sandbox subdomain'       => [ 'https://sandbox.example.com' ],
			'preview subdomain'       => [ 'https://preview.example.com' ],
			'www before staging'      => [ 'https://www.staging.example.com' ],
			'upper case'              => [ 'https://STAGING.Example.com' ],
			'staging on a two part TLD' => [ 'https://staging.example.co.uk' ],
			'client on an agency staging domain' => [ 'https://client.staging.agency.com' ],
			'client on an agency dev domain'     => [ 'https://client.dev.agency.com' ],
			'staging after a hyphen'             => [ 'https://shop-staging.example.com' ],
			'dev after a hyphen'                 => [ 'https://site-dev.example.com' ],
			'staging before a hyphen'            => [ 'https://staging-area.example.com' ],
			'numbered after a hyphen'            => [ 'https://shop-staging2.example.com' ],
		];
	}

	public function test_host_matching_edge_cases() {
		$this->assertTrue( is_staging_host( '0:0:0:0:0:0:0:1' ) );
		$this->assertTrue( is_staging_host( '[::1]' ) );
		$this->assertTrue( is_staging_host( 'staging.example.com.' ) );
		$this->assertTrue( is_staging_host( 'mysite.local.' ) );

		$this->assertFalse( is_staging_host( '' ) );
		$this->assertFalse( is_staging_host( null ) );
		$this->assertFalse( is_staging_host( '203.0.113.5' ) );
		$this->assertFalse( is_staging_host( '2001:db8::1' ) );
		$this->assertFalse( is_staging_host( 'example.localdomain.com' ) );
	}

	public function test_the_filter_can_override_detection() {

		$this->site_at( 'https://staging.example.com' );

		add_filter( 'groundhogg/is_staging_environment', '__return_false' );

		$this->assertFalse( is_staging_environment() );

		remove_all_filters( 'groundhogg/is_staging_environment' );

		$this->site_at( 'https://mysalesday.io' );

		add_filter( 'groundhogg/is_staging_environment', '__return_true' );

		$this->assertTrue( is_staging_environment() );
	}

	public static function fake_service( $to ) {
		self::$sent[] = 'service';

		return true;
	}

	public static function fake_log_only( $to ) {
		self::$sent[] = 'log_only';

		return true;
	}

	/**
	 * Stand-ins for the site's email service and for Log Only, to see which one an email went to
	 */
	protected function use_fake_services() {
		Groundhogg_Email_Services::register( 'gh_test_staging_service', 'Test Service', [ __CLASS__, 'fake_service' ] );
		Groundhogg_Email_Services::register( 'log_only', 'Log Only', [ __CLASS__, 'fake_log_only' ] );
		update_option( 'gh_marketing_email_service', 'gh_test_staging_service' );
	}

	public function test_a_live_site_sends_marketing_email_from_a_loopback_cron_request() {

		$this->use_fake_services();

		$this->site_at( 'https://mysalesday.io' );
		$this->request_from( 'localhost', '::1' );

		Groundhogg_Email_Services::send_marketing( 'someone@example.com', 'Subject', 'Message' );

		$this->assertSame( [ 'service' ], self::$sent );
	}

	public function test_a_staging_site_logs_marketing_email_instead_of_sending_it() {

		$this->use_fake_services();

		$this->site_at( 'https://staging.mysalesday.io' );
		$this->request_from( 'mysalesday.io', '203.0.113.5' );

		Groundhogg_Email_Services::send_marketing( 'someone@example.com', 'Subject', 'Message' );

		// unless outgoing email in staging is allowed
		update_option( 'gh_allow_email_in_staging', 'on' );

		Groundhogg_Email_Services::send_marketing( 'someone@example.com', 'Subject', 'Message' );

		$this->assertSame( [ 'log_only', 'service' ], self::$sent );
	}
}
