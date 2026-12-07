<?php

use Groundhogg\Tracking;
use function Groundhogg\get_contactdata;
use function Groundhogg\set_utm_parameters;

/**
 * UTM parameters in the URL end up in the contact's utm_* meta, straight away for a known contact,
 * or through the groundhogg-utm cookie when a visitor submits a form later.
 *
 * @see Tracking::get_utm_from_request()
 * @see Tracking::parse_utm()
 * @see \Groundhogg\set_utm_parameters()
 */
class Tracking_Utm_Tests extends GH_UnitTestCase {

	protected $get;
	protected $cookies;

	public function set_up() {
		parent::set_up();

		$this->get     = $_GET;
		$this->cookies = $_COOKIE;
	}

	public function tear_down() {
		$_GET    = $this->get;
		$_COOKIE = $this->cookies;

		delete_option( 'gh_enable_gdpr' );
		delete_option( 'gh_consent_cookie_name' );
		delete_option( 'gh_consent_cookie_value' );
		delete_option( 'gh_disable_unnecessary_cookies' );

		parent::tear_down();
	}

	/**
	 * Set the query string the way WordPress hands it to plugins, slashed.
	 *
	 * @param array $query
	 */
	protected function visit( array $query ) {
		$_GET = wp_slash( $query );
	}

	/**
	 * A Tracking instance that records the UTM cookie instead of sending it, and without the
	 * constructor's hooks or the singleton's state.
	 *
	 * @return Tracking
	 */
	protected function tracking_spy() {
		return new class extends Tracking {

			public $utm_cookie = null;

			public function __construct() {
			}

			protected function set_utm_cookie( $utm ) {
				$this->utm_cookie = $utm;
			}
		};
	}

	public function test_only_the_given_utm_params_are_read() {
		$this->visit( [
			'utm_source'   => 'newsletter',
			'utm_campaign' => 'spring',
			'utm_medium'   => '',
			'page_id'      => '12',
		] );

		$this->assertSame( [
			'utm_source'   => 'newsletter',
			'utm_campaign' => 'spring',
		], $this->tracking_spy()->get_utm_from_request() );
	}

	public function test_an_array_param_is_dropped() {
		$this->visit( [
			'utm_source' => [ 'x' ],
			'utm_medium' => 'email',
		] );

		$this->assertSame( [ 'utm_medium' => 'email' ], $this->tracking_spy()->get_utm_from_request() );
	}

	public function test_values_are_unslashed_and_sanitized() {
		$this->visit( [
			'utm_source'   => '<script>alert(1)</script>news',
			'utm_campaign' => "spring's sale",
			'utm_term'     => '0',
		] );

		$this->assertSame( [
			'utm_source'   => 'news',
			'utm_campaign' => "spring's sale",
			'utm_term'     => '0',
		], $this->tracking_spy()->get_utm_from_request() );
	}

	public function test_no_utm_params_sets_nothing() {
		$this->visit( [ 'page_id' => '12' ] );

		$tracking = $this->tracking_spy();
		$tracking->parse_utm();

		$this->assertSame( [], $tracking->get_utm_from_request() );
		$this->assertNull( $tracking->utm_cookie );
	}

	public function test_a_visitor_gets_a_cookie_with_only_the_given_params() {
		$this->visit( [
			'utm_source'   => 'newsletter',
			'utm_campaign' => 'spring',
			'utm_content'  => [ 'x' ],
		] );

		$tracking = $this->tracking_spy();
		$tracking->parse_utm();

		$this->assertSame( [
			'utm_source'   => 'newsletter',
			'utm_campaign' => 'spring',
		], $tracking->utm_cookie );
	}

	public function test_no_cookie_without_consent_when_gdpr_is_on() {
		update_option( 'gh_enable_gdpr', 'on' );
		update_option( 'gh_consent_cookie_name', 'viewed_cookie_policy' );
		update_option( 'gh_consent_cookie_value', 'yes' );

		$this->visit( [ 'utm_source' => 'newsletter' ] );

		$tracking = $this->tracking_spy();
		$tracking->parse_utm();

		$this->assertNull( $tracking->utm_cookie );

		// Once cookies are accepted it is set
		$_COOKIE['viewed_cookie_policy'] = 'yes';

		$tracking->parse_utm();

		$this->assertSame( [ 'utm_source' => 'newsletter' ], $tracking->utm_cookie );
	}

	public function test_no_cookie_when_unnecessary_cookies_are_disabled() {
		update_option( 'gh_disable_unnecessary_cookies', 'on' );

		$this->visit( [ 'utm_source' => 'newsletter' ] );

		$tracking = $this->tracking_spy();
		$tracking->parse_utm();

		$this->assertNull( $tracking->utm_cookie );
	}

	public function test_a_known_contact_gets_the_meta() {
		$contact_id = self::factory()->contacts->create();

		$this->visit( [
			'utm_source'   => 'newsletter',
			'utm_campaign' => 'spring',
			'utm_term'     => [ 'x' ],
		] );

		$tracking = $this->tracking_spy();
		$tracking->add_tracking_cookie_param( 'contact_id', $contact_id );
		$tracking->parse_utm();

		$contact = get_contactdata( $contact_id );

		$this->assertSame( 'newsletter', $contact->get_meta( 'utm_source' ) );
		$this->assertSame( 'spring', $contact->get_meta( 'utm_campaign' ) );
		$this->assertEmpty( $contact->get_meta( 'utm_term' ) );

		// The meta is saved directly, no cookie needed
		$this->assertNull( $tracking->utm_cookie );
	}

	/**
	 * The visitor lands with UTM params, then submits a form on a later request. WordPress slashes
	 * $_COOKIE like $_GET, so the JSON comes back with its quotes escaped.
	 */
	public function test_a_visitor_who_submits_a_form_later_gets_the_meta() {
		$this->visit( [
			'utm_source'   => 'newsletter',
			'utm_campaign' => 'spring',
		] );

		$tracking = $this->tracking_spy();
		$tracking->parse_utm();

		$_COOKIE[ Tracking::UTM_COOKIE ] = wp_slash( wp_json_encode( $tracking->utm_cookie ) );

		$contact = get_contactdata( self::factory()->contacts->create() );

		set_utm_parameters( $contact );

		$this->assertSame( 'newsletter', $contact->get_meta( 'utm_source' ) );
		$this->assertSame( 'spring', $contact->get_meta( 'utm_campaign' ) );

		// used once
		$this->assertArrayNotHasKey( Tracking::UTM_COOKIE, $_COOKIE );
	}

	/**
	 * The visitor can write the cookie, so it must not be a way to set any other meta on the contact
	 */
	public function test_only_utm_fields_are_taken_from_the_cookie() {

		$_COOKIE[ Tracking::UTM_COOKIE ] = wp_slash( wp_json_encode( [
			'utm_source'   => 'newsletter',
			'gdpr_consent' => 'yes',
			'birthday'     => '2000-01-01',
			'utm_medium'   => [ 'x' ],
		] ) );

		$contact = get_contactdata( self::factory()->contacts->create() );

		set_utm_parameters( $contact );

		$this->assertSame( 'newsletter', $contact->get_meta( 'utm_source' ) );
		$this->assertEmpty( $contact->get_meta( 'gdpr_consent' ) );
		$this->assertEmpty( $contact->get_meta( 'birthday' ) );
		$this->assertEmpty( $contact->get_meta( 'utm_medium' ) );
	}

	/**
	 * A cookie from an earlier visit must not overwrite newer values the contact got from an email click
	 */
	public function test_a_known_contact_clears_an_older_cookie() {

		$_COOKIE[ Tracking::UTM_COOKIE ] = wp_slash( wp_json_encode( [ 'utm_source' => 'older' ] ) );

		$contact_id = self::factory()->contacts->create();

		$this->visit( [ 'utm_source' => 'newer' ] );

		$tracking = $this->tracking_spy();
		$tracking->add_tracking_cookie_param( 'contact_id', $contact_id );
		$tracking->parse_utm();

		$this->assertArrayNotHasKey( Tracking::UTM_COOKIE, $_COOKIE );

		// a form submit afterwards
		$contact = get_contactdata( $contact_id );
		set_utm_parameters( $contact );

		$this->assertSame( 'newer', $contact->get_meta( 'utm_source' ) );
	}
}
