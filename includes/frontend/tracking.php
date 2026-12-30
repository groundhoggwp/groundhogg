<?php

namespace Groundhogg;

use Groundhogg\Classes\Activity;
use WP_User;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tracking
 *
 * Maintain information about the contact, events, funnels, etc...
 * Uses cookies.
 *
 * @since       File available since Release 0.9
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Includes
 */
class Tracking {

	/**
	 * This is a cookie that will be in the contact's browser
	 */
	const UTM_COOKIE = 'groundhogg-utm';
	const TRACKING_COOKIE = 'groundhogg-tracking';
	const LEAD_SOURCE_COOKIE = 'groundhogg-lead-source';
	const PAGE_VISITS_COOKIE = 'groundhogg-page-visits';
	const FORM_IMPRESSIONS_COOKIE = 'groundhogg-form-impressions';

	/**
	 * The UTM parameters that are saved to contact meta
	 */
	const UTM_KEYS = [
		'utm_campaign',
		'utm_content',
		'utm_source',
		'utm_medium',
		'utm_term',
	];

	/**
	 * Cookie expiry time in days
	 *
	 * @var int
	 */
	const COOKIE_EXPIRY = 14;

	/**
	 * Array representing the various elements of the tracking cookie.
	 *
	 * @var array
	 */
	protected $cookie = [];

	/**
	 * Arbitrary data
	 *
	 * @var array
	 */
	protected $data = [];

	/**
	 * @var string the referring url
	 */
	protected $lead_source = '';

	/**
	 * Holds any UTM params.
	 *
	 * @var string[]
	 */
	protected $utm = [];

	/**
	 * Two vars to tell which is the current action being taken by the contact
	 *
	 * @var bool
	 * @var bool
	 */
	private $doing_open = false;
	private $doing_click = false;
	private $doing_confirmation = false;

	/**
	 * @var bool|Event
	 */
	private $event;

	/**
	 * WPGH_Tracking constructor.
	 *
	 *
	 * Look at the current URL and depending on that setup the vars and enqueue the appropriate elements if any
	 */
	public function __construct() {

		// Actions which build the tracking cookie.
		add_action( 'wp_login', [ $this, 'wp_login' ], 10, 2 );
//		add_action( 'wp_logout', [ $this, 'wp_logout' ], 10, 2 );

		add_action( 'after_setup_theme', [ $this, 'deconstruct_tracking_cookie' ], 1 );
		add_action( 'init', [ $this, 'add_rewrite_rules' ] );

		if ( ! is_admin() ) {
			add_action( 'init', [ $this, 'parse_utm' ] );
		}

		add_filter( 'request', [ $this, 'parse_request' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );

		add_action( 'template_redirect', [ $this, 'fix_tracking_ssl' ] );
		add_action( 'template_redirect', [ $this, 'template_redirect' ] );
		add_action( 'template_redirect', [ $this, 'handle_failsafe_tracking' ] );

		add_action( 'groundhogg/after_form_submit', [ $this, 'form_filled' ], 10, 2 );

		add_action( 'groundhogg/preferences/erase_profile', [ $this, 'remove_tracking_cookie' ] );

	}

	/**
	 * Remove any cookies.
	 */
	public function remove_tracking_cookie() {
		delete_cookie( self::TRACKING_COOKIE );
		delete_cookie( self::LEAD_SOURCE_COOKIE );
	}

	/**
	 * Adds the rewrite rules for tracking.
	 */
	public function add_rewrite_rules() {

		// Hardened routes with signature
		add_managed_rewrite_rule(
			'c/((?:[^/]+)\.(?:[^/]+))/?$',
			'subpage=tracking&tracking_via=email&tracking_action=click&tracking_payload=$matches[1]'
		);

		add_managed_rewrite_rule(
			'o/((?:[^/]+)\.(?:[^/]+))/?$',
			'subpage=tracking&tracking_via=email&tracking_action=open&tracking_payload=$matches[1]'
		);

		### LEGACY SUPPORT ###
		// Shortened for clicks
		add_managed_rewrite_rule(
			'c/([^/]*)/([^/]*)/(.+)$',
			'subpage=tracking&tracking_via=email&tracking_action=click&contact_id=$matches[1]&event_id=$matches[2]&target_url=$matches[3]'
		);

		// Shortened for opens
		add_managed_rewrite_rule(
			'o/([^/]*)/([^/]*)/?$',
			'subpage=tracking&tracking_via=email&tracking_action=open&contact_id=$matches[1]&event_id=$matches[2]'
		);

		// With Ref attribute
		add_managed_rewrite_rule(
			'tracking/([^/]*)/([^/]*)/([^/]*)/([^/]*)/([^/]*)/(.+)$',
			'subpage=tracking&tracking_via=$matches[1]&tracking_action=$matches[2]&contact_id=$matches[3]&event_id=$matches[4]&email_id=$matches[5]&target_url=$matches[6]'
		);

		// No Ref attribute
		add_managed_rewrite_rule(
			'tracking/([^/]*)/([^/]*)/([^/]*)/([^/]*)/([^/]*)/?$',
			'subpage=tracking&tracking_via=$matches[1]&tracking_action=$matches[2]&contact_id=$matches[3]&event_id=$matches[4]&email_id=$matches[5]'
		);

		// Long tracking structure.
		// With Ref attribute
		add_managed_rewrite_rule(
			'tracking/([^/]*)/([^/]*)/u/([^/]*)/e/([^/]*)/i/([^/]*)/ref/(.+)$',
			'subpage=tracking&tracking_via=$matches[1]&tracking_action=$matches[2]&contact_id=$matches[3]&event_id=$matches[4]&email_id=$matches[5]&target_url=$matches[6]'
		);

		// Long tracking structure.
		// No Ref attribute
		add_managed_rewrite_rule(
			'tracking/([^/]*)/([^/]*)/u/([^/]*)/e/([^/]*)/i/([^/]*)/?$',
			'subpage=tracking&tracking_via=$matches[1]&tracking_action=$matches[2]&contact_id=$matches[3]&event_id=$matches[4]&email_id=$matches[5]'
		);
	}

	/**
	 * Add the query vars.
	 *
	 * @param $vars
	 *
	 * @return array
	 */
	public function add_query_vars( $vars ) {
		// Tracking vars
		$vars[] = 'subpage';
		$vars[] = 'tracking_via';
		$vars[] = 'tracking_action';
		$vars[] = 'contact_id';
		$vars[] = 'event_id';
		$vars[] = 'email_id';
		$vars[] = 'target_url';
		$vars[] = 'tracking_payload';

		return $vars;
	}

	/**
	 * Parse the Ids from hex to int.
	 *
	 * @param $vars array
	 *
	 * @return array
	 */
	public function parse_request( $vars ) {
		if ( get_array_var( $vars, 'subpage' ) === 'tracking' ) {
			$this->map_query_var( $vars, 'contact_id', 'hexdec' );
			$this->map_query_var( $vars, 'event_id', 'hexdec' );
			$this->map_query_var( $vars, 'email_id', 'hexdec' );

			//Decode & Decode
			$this->map_query_var( $vars, 'target_url', 'urldecode' );
			$this->map_query_var( $vars, 'target_url', 'Groundhogg\base64url_decode' );
		}

		return $vars;
	}

	/**
	 * @param $array
	 * @param $key
	 * @param $func
	 */
	public function map_query_var( &$array, $key, callable $func ) {
		if ( ! function_exists( $func ) ) {
			return;
		}

		if ( isset_not_empty( $array, $key ) ) {
			$array[ $key ] = call_user_func( $func, $array[ $key ] );
		}
	}

	/**
	 * Bails during tracking stuff and outputs relevant headers
	 */
	protected function bail() {

		if ( $this->doing_click ) {
			$this->redirect_to_target();
		}

		if ( $this->doing_open ) {
			$this->output_tracking_image();
		}

		$tracking_action = get_query_var( 'tracking_action' );

		switch ( $tracking_action ) {
			case 'open':

				$this->output_tracking_image();

				break;
			case 'click':

				$this->redirect_to_target();

				break;
		}

		wp_die( esc_html__( 'This link is currently unavailable.', 'groundhogg' ) );
	}

	/**
	 * Parses params for `ge` and `identity` to set the tracking cookie
	 *
	 * @return void
	 */
	public function handle_failsafe_tracking() {

		// `identity` is the email address or id encrypted with the secret
		if ( $identity = get_url_var( 'gi' ) ) {
			$id_or_email = decrypt( base64url_decode( $identity ) );

			if ( ! $id_or_email ) {
				return;
			}

			$contact = get_contactdata( $id_or_email );

			if ( is_a_contact( $contact ) ) {
				$this->add_tracking_cookie_param( 'contact_id', $contact->get_id() );
				// Only Groundhogg itself could have produced a string that decrypts to a real
				// contact with this site's own secret key — as trustworthy a proof of identity
				// as the signed tracking links below.
				$this->add_tracking_cookie_param( 'verified', true );

				// `id` is the event ID in hexadecimal
				if ( $event_id = get_url_var( 'ge' ) ) {
					$event_id = absint( hexdec( $event_id ) );

					$event = get_event_by_queued_id( $event_id );

					// Make sure the event matches the identity
					if ( $event && $event->exists() && $event->get_contact_id() === $contact->get_id() ) {
						$this->add_tracking_cookie_param( 'event_id', $event->get_id() );
					}
				}

				$this->build_tracking_cookie();
			}
		}
	}

	public static $use_safe_redirect = false;

	/**
	 * Show when a link is invalid
	 *
	 * @return void
	 */
	public function invalid_link_screen() {
		wp_die( esc_html__( 'This link is currently unavailable.', 'groundhogg' ), esc_html__( 'Invalid Link', 'groundhogg' ), [
			'response' => 404,
			// translators: %s: the blog name
			'link_text' => sprintf( esc_html__( 'Return to %s', 'groundhogg' ), esc_html( get_bloginfo( 'name', 'display' ) ) ),
			'link_url'  => esc_url( home_url() )
		] );
	}

	/**
	 * Do a tracking redirect during the template_redirect hook
	 */
	public function template_redirect() {
		if ( ! is_managed_page() ) {
			return;
		}

		$subpage = get_query_var( 'subpage' );

		if ( $subpage !== 'tracking' ) {
			return;
		}

		$tracking_via     = get_query_var( 'tracking_via' );
		$tracking_action  = get_query_var( 'tracking_action' );
		$tracking_payload = get_query_var( 'tracking_payload' );

		// Set below for the branches that actually verify the contact_id/event_id they end up
		// with — either a cryptographic signature, or (the signature-changed fallback, and the
		// legacy click format, which never had a signature) confirming the exact link is one that
		// the regenerated email makes for that contact and event. It has to be a link the email
		// made, its text being in the content proves nothing: {first} is in the content too. Left
		// false for the legacy 'open' pixel format below, which reads contact_id/event_id straight
		// from the query string with no verification of any kind — not proof of identity, just
		// correlation an attacker could as easily guess.
		$verified_by_signature = false;

		try {

			if ( ! empty( $tracking_payload ) ){

				$payload_parts = explode( '.', $tracking_payload );
				$encoded_payload   = $payload_parts[0];
				$encoded_signature = $payload_parts[1];

				$id_payload = base64url_decode( $encoded_payload );
				$signature  = base64url_decode( $encoded_signature );
				$link_parts = explode( '|', $id_payload ); // url | contact | event
				$event_id   = absint( hexdec( array_pop( $link_parts ) ) );
				$contact_id = absint( hexdec( array_pop( $link_parts ) ) );
				// in case the url contains `|` we re-implode and start from the back
				$target_url = implode( '|', $link_parts );

				// signature check failed,
				if ( ! check_signature( $id_payload, $signature, 16 ) ){

					// todo check against the email log?

					// let's check the payload against the links of the generated content
					// in the event the signature changes, we can test against the actual links
					$event = get_event_by_queued_id( $event_id );

					if ( ! $event || ! $event->exists() ){
						$this->invalid_link_screen();
						return;
					}

					$email = $event->get_email();
					$email->set_contact( $contact_id );
					$email->set_event( $event );
					$email->build();

					if ( ! $email->has_tracking_payload( $id_payload ) ){
						$this->invalid_link_screen();
						return;
					}

				}

				set_query_var( 'target_url', $target_url );
				set_query_var( 'contact_id', $contact_id );
				set_query_var( 'event_id', $event_id );

				$verified_by_signature = true;

			}
			else if ( $tracking_action === 'click' ) { // legacy tracking link

				// todo check against the email log?

				// if we have a legacy tracking link, let's check against the links of the content
				$contact_id = absint( get_query_var( 'contact_id' ) );
				$event_id   = absint( get_query_var( 'event_id' ) );
				$target_url = get_query_var( 'target_url' );

				$event = get_event_by_queued_id( $event_id );

				if ( ! $event || ! $event->exists() ){
					$this->invalid_link_screen();
					return;
				}

				$email = $event->get_email();
				$email->set_contact( $contact_id );
				$email->set_event( $event );
				// make sure using the legacy tracking link format
				$email->use_legacy_tracking_links();

				$email->build();

				// rebuild the payload from the provided data
				$payload = implode( '|', [
					$target_url,
					dechex( $contact_id ),
					dechex( $event_id ),
				] );

				if ( ! $email->has_tracking_payload( $payload ) ){
					$this->invalid_link_screen();
					return;
				}

				$verified_by_signature = true;
			}
			else if ( $tracking_action === 'open' ) { // legacy open
				$contact_id = absint( get_query_var( 'contact_id' ) );
				$event_id   = absint( get_query_var( 'event_id' ) );
			}
			else {
				return;
			}

		} catch ( \Throwable $e ){
			$this->invalid_link_screen();
		}

		$contact = get_contactdata( $contact_id );

		// Contact does not exist
		if ( ! is_a_contact( $contact ) ) {
			$this->bail();
		}

		$event = get_event_by_queued_id( $event_id );

		// Event does not exist
		if ( ! $event || ! $event->exists() ) {
			$this->bail();
		}

		// Event and contact ID do not match
		if ( $event->get_contact_id() !== $contact->get_id() ) {
			$this->bail();
		}

		// Add the tracking cookie params.
		$this->add_tracking_cookie_param( 'contact_id', $contact_id );
		$this->add_tracking_cookie_param( 'event_id', $event->get_id() );
		$this->add_tracking_cookie_param( 'source', $tracking_via );
		$this->add_tracking_cookie_param( 'action', $tracking_action );

		if ( $verified_by_signature ) {
			$this->add_tracking_cookie_param( 'verified', true );
		}

		switch ( $tracking_via ) {
			case 'email':
				switch ( $tracking_action ) {
					case 'open':
						$this->doing_open = true;
						$this->email_opened();
						break;
					case 'click':
						$this->doing_click = true;

						$this->build_tracking_cookie();
						$this->email_link_clicked();
						break;
				}

				break;
		}

		die();
	}

	/**
	 * Add a param to te tracking cookie.
	 *
	 * @param $key
	 * @param $value
	 */
	public function add_tracking_cookie_param( $key, $value ) {
		$this->cookie[ $key ] = $value;
	}

	/**
	 * Remove a param from the tracking cookie.
	 *
	 * @param $key
	 *
	 * @return void
	 */
	public function remove_tracking_cookie_param( $key ) {
		unset( $this->cookie[ $key ] );
	}

	/**
	 * Whether the contact ID associated with the tracking cookie is the same as the logged in user.
	 *
	 * @return bool
	 */
	public function tracking_cookie_matches_logged_in_user() {
		$tracking_id_value  = absint( $this->get_tracking_cookie_param( 'contact_id' ) );
		$logged_in_id_value = false;

		// Get from the user if logged in and the ID is not available.
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
			$contact = $this->get_current_contact();

			if ( ! $contact ) {
				return false;
			}

			$logged_in_id_value = $contact->get_id();
		}

		return $logged_in_id_value === $tracking_id_value;
	}

	/**
	 * Get a param from the tracking cookie.
	 *
	 * @param      $key
	 * @param bool $default
	 *
	 * @return bool|mixed
	 */
	public function get_tracking_cookie_param( $key, $default = false ) {
		if ( isset_not_empty( $this->cookie, $key ) ) {
			return $this->cookie[ $key ];
		}

		return $default;
	}

	/**
	 * @return string
	 */
	public function get_leadsource() {
		return sanitize_text_field( get_cookie( self::LEAD_SOURCE_COOKIE ) );
	}

	/**
	 * Get the contact which is currently being tracked.
	 *
	 * @return Contact|false
	 */
	public function get_current_contact() {

		$user_id    = function_exists( 'is_user_logged_in' ) && is_user_logged_in() ? wp_get_current_user()->ID : null;
		$contact_id = $this->get_tracking_cookie_param( 'contact_id', null );

		// If both are well-defined, use based on precedence setting
		if ( $user_id && $contact_id ) {
			return is_ignore_user_tracking_precedence_enabled() ? get_contactdata( $contact_id ) : get_contactdata( $user_id, true );
		}

		if ( $contact_id ) {
			return get_contactdata( $contact_id );
		}

		if ( $user_id ) {
			return get_contactdata( $user_id, true );
		}

		return false;
	}

	/**
	 * Set the current contact
	 *
	 * @param $contact Contact
	 *
	 * @return bool
	 */
	public function set_current_contact( $contact ) {

		if ( ! is_a_contact( $contact ) ) {
			return false;
		}

		$this->start_tracking( $contact );

		return true;
	}

	/**
	 * @return int
	 */
	public function get_current_contact_id() {
		$id = absint( $this->get_tracking_cookie_param( 'contact_id' ) );

		// Get from the user if logged in and the ID is not available.
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {

			$contact = $this->get_current_contact();

			if ( $contact ) {
				$id = $contact->get_id();
			}
		}

		return $id;
	}

	/**
	 * @param $name
	 * @param $value
	 */
	public function __set( $name, $value ) {
		$this->data[ $name ] = $value;
	}

	/**
	 * @param $name
	 *
	 * @return mixed
	 */
	public function __get( $name ) {
		return get_array_var( $this->data, $name );
	}

	/**
	 * @return int
	 */
	public function get_current_event_id() {
		return absint( $this->get_tracking_cookie_param( 'event_id' ) );
	}

	/**
	 * Get the contact which is currently being tracked.
	 *
	 * @return Event|false
	 */
	public function get_current_event() {

		$id = absint( $this->get_tracking_cookie_param( 'event_id' ) );

		if ( $this->event && $this->event->get_id() === $id ) {
			return $this->event;
		}

		// The cookie stores the event `ID`, email link clicks convert the link's `queued_id` before setting it
		$event = new Event( $id );

		if ( ! $event->exists() ) {
			return false;
		}

		$this->event = $event;

		return $event;
	}

	/**
	 * @return bool|int
	 */
	public function get_current_step_id() {

		if ( ! $this->get_current_event() ) {
			return false;
		}

		return $this->get_current_event()->get_step_id();
	}

	/**
	 * @return bool|int
	 */
	public function get_current_funnel_id() {

		if ( ! $this->get_current_event() ) {
			return false;
		}

		return $this->get_current_event()->get_funnel_id();
	}

	/**
	 * @return int
	 */
	public function get_current_email_id() {
		if ( ! $this->get_current_event() ) {
			return false;
		}

		return $this->get_current_event()->get_email_id();
	}

	/**
	 * For some reason emails are being sent out with http instead of https...
	 * Redirect to ssl if https is in the url.
	 */
	public function fix_tracking_ssl() {
		$site = get_option( 'siteurl' );
		if ( strpos( $site, 'https://' ) !== false && ! is_ssl() ) {

			$host        = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) );
			$request_uri = get_request_uri();

			$actual_link = "https://$host$request_uri";
			wp_safe_redirect( $actual_link );
			die();
		}
	}

	/**
	 * If the tracking cookie exists, deconstruct it into parts
	 */
	public function deconstruct_tracking_cookie() {

		$enc_cookie = get_cookie( self::TRACKING_COOKIE );

		if ( ! $enc_cookie ) {
			return;
		}

		$dec_cookie   = decrypt( $enc_cookie );
		$cookie_vars  = json_decode( $dec_cookie, true );
		$cookie_vars  = apply_filters( 'groundhogg/tracking/get_cookie_vars', $cookie_vars );
		$this->cookie = $cookie_vars;

//		var_dump( $this->cookie );
	}

	/**
	 * Get the cookie value
	 *
	 * @return bool|string
	 */
	public function get_tracking_cookie_value() {
		$cookie_vars = apply_filters( 'groundhogg/tracking/set_cookie_vars', $this->cookie );
		$cookie      = wp_json_encode( $cookie_vars );
		$cookie      = encrypt( $cookie );

		return $cookie;
	}

	/**
	 * Get the cookie expiry
	 *
	 * @return mixed|null
	 */
	public function get_tracking_cookie_expiry() {
		return apply_filters( 'groundhogg/tracking/cookie_expiry', self::COOKIE_EXPIRY * DAY_IN_SECONDS );

	}

	/**
	 * Build a tracking cookie based on the available information.
	 */
	public function build_tracking_cookie() {
		return set_cookie( self::TRACKING_COOKIE, $this->get_tracking_cookie_value(), $this->get_tracking_cookie_expiry() );
	}

	/**
	 * If we want to start tracking a new contact we can overwrite any current cookie
	 * or just start with a new cookie by calling this function.
	 *
	 * @param       $contact Contact
	 * @param null  $deprecated
	 * @param array $more
	 */
	public function start_tracking( $contact, $deprecated = null, $more = [] ) {

		if ( ! is_a_contact( $contact ) ) {
			return;
		}

		// Already tracking this contact
		if ( $this->get_current_contact_id() === $contact->get_id() ) {
			return;
		}

		// Remove previous contact
		$this->cookie = [];

		$this->add_tracking_cookie_param( 'contact_id', $contact->get_id() );

		foreach ( $more as $key => $value ) {
			$this->add_tracking_cookie_param( $key, $value );
		}

		// Rebuild the cookie.
		$this->build_tracking_cookie();
	}

	/**
	 * Setup the tracking cookie vars for when a user logs in.
	 *
	 * @param $user_login string
	 * @param $user       WP_User
	 */
	public function wp_login( $user_login, $user ) {
		$this->add_tracking_cookie_param( 'user_login', $user_login );
		$this->add_tracking_cookie_param( 'user_id', $user->ID );
		$this->add_tracking_cookie_param( 'source', 'login' );

		$contact = get_contactdata( $user->user_email );

		if ( $contact ) {
			$this->add_tracking_cookie_param( 'contact_id', $contact->get_id() );
		}

		$this->build_tracking_cookie();
	}

	/**
	 * The UTM parameters in the current request's query string.
	 *
	 * Only the known utm_* keys with plain, non-empty values are kept, sanitized.
	 *
	 * @return string[] e.g. [ 'utm_source' => 'newsletter', 'utm_campaign' => 'spring' ]
	 */
	public function get_utm_from_request() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, sanitized below
		$utm = array_intersect_key( wp_unslash( $_GET ), array_flip( self::UTM_KEYS ) );

		// Only plain values, an array like ?utm_source[]=x is dropped
		$utm = array_filter( $utm, 'is_scalar' );
		$utm = array_map( 'sanitize_text_field', $utm );

		// Only the ones that are there
		return array_filter( $utm, function ( $value ) {
			return $value !== '';
		} );
	}

	/**
	 * IF the URL contains UTM variables save them to meta.
	 *
	 * For a known contact the meta is updated straight away, otherwise the UTM parameters are kept
	 * in a cookie until the visitor submits a form.
	 *
	 * @see set_utm_parameters()
	 *
	 * @return void
	 */
	public function parse_utm() {

		$utm = $this->get_utm_from_request();

		if ( empty( $utm ) ) {
			return;
		}

		$contact = $this->get_current_contact();

		if ( $contact ) {

			// If there is a contact, update their UTM stats to the one provided by the campaign
			foreach ( $utm as $utm_var => $utm_val ) {
				$contact->update_meta( $utm_var, $utm_val );
			}

			// a cookie from an earlier visit is older than these, and would overwrite them when a form is submitted
			if ( get_cookie( self::UTM_COOKIE ) ) {
				delete_cookie( self::UTM_COOKIE );
			}

			return;
		}

		if ( ! is_option_enabled( 'gh_disable_unnecessary_cookies' ) && has_accepted_cookies() ) {
			// Save the UTM stuff as a cookie for future use.
			$this->set_utm_cookie( $utm );
		}
	}

	/**
	 * Save the UTM parameters in a cookie, read back by set_utm_parameters() when a form is submitted.
	 *
	 * @param string[] $utm
	 *
	 * @return void
	 */
	protected function set_utm_cookie( $utm ) {
		set_cookie( self::UTM_COOKIE, wp_json_encode( $utm ), DAY_IN_SECONDS );
	}

	/**
	 * Output the tracking image for the browser
	 */
	protected function output_tracking_image() {
		/* thanks for coming! */

		status_header( 200 );
		header( 'Content-Type: image/png' );
		echo esc_html( base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABAQMAAAAl21bKAAAAA1BMVEUAAACnej3aAAAAAXRSTlMAQObYZgAAAApJREFUCNdjYAAAAAIAAeIhvDMAAAAASUVORK5CYII=' ) );
		die;
	}

	/**
	 * Temp cache the redirect URL here
	 *
	 * @var string
	 */
	protected $target_url;

	/**
	 * Allows getting the target URL at any point
	 *
	 * @return mixed|void
	 */
	protected function get_target_url() {

		if ( $this->target_url ) {
			return $this->target_url;
		}

		$target_url = get_query_var( 'target_url' );

		// Clean the URL, wonky encoding sometimes...
		$target_url = str_replace( '&#038;', '&', $target_url );

		if ( empty( $target_url ) ) {
			$target_url = '/';
		}

		// Edge case where there is no target page but there are UTM params or some other query string.
		if ( str_starts_with( $target_url, '?' ) ) {
			$target_url = '/' . $target_url; // Prepend slash to send to homepage
		}

		$this->target_url = apply_filters( 'groundhogg/tracking/target_url', $target_url );

		return $this->target_url;
	}

	/**
	 * Redirects to the target URL
	 */
	protected function redirect_to_target() {

		$target_url = $this->match_request_host( $this->get_target_url() );

		if ( is_option_enabled( 'gh_use_js_cookie_method' ) ) {

			include_once GROUNDHOGG_PATH . 'templates/managed-page.php';

            managed_page_head( esc_html__( 'Processing your request...', 'groundhogg' ), 'tracking_redirect' );

			?>
            <script>
              ( () => {

                const state = <?php echo wp_json_encode( [
					'target'       => $target_url,
					'cookie-value' => $this->get_tracking_cookie_value(),
					'expiry'       => $this->get_tracking_cookie_expiry(),
				] ); ?>;

                document.cookie = [
                  `<?php echo esc_attr( self::TRACKING_COOKIE ) ?>=${encodeURIComponent( state['cookie-value'] )}`,
                  `Max-Age=${state.expiry}`,
                  'path=/',
                  'SameSite=Lax',
                  ...( location.protocol === 'https:' ? [ 'Secure' ] : [] ),
                ].join( '; ' );

                requestAnimationFrame( () => {
                  window.location.replace( state.target );
                } );

              } )();
            </script>
            <div class="box">
                <h2 class="loading-dots"><?php esc_html_e( 'Just a moment', 'groundhogg' ); ?></h2>
                <p><?php esc_html_e( 'We’re securely processing your request and will redirect you automatically.', 'groundhogg' ); ?></p>
                <p><?php esc_html_e( 'Not redirected?', 'groundhogg' ); ?> <?php html()->a( $target_url, esc_html__( 'Click here!', 'groundhogg' ), [], true ); ?></p>
            </div>
			<?php

			managed_page_footer_simple();

			exit;
		}

		// safe redirects only
		if ( self::$use_safe_redirect ){
			wp_safe_redirect( $target_url, $this->redirect_http_status_code() );
			exit;
		}

		// phpcs:ignore WordPress.Security.SafeRedirect -- user-defined redirect
		wp_redirect( $target_url, $this->redirect_http_status_code() );
		exit;
	}

	/**
	 * The tracking cookie is only sent back to the host it was set on. When a site answers on both
	 * example.com and www.example.com, a tracking link opened on one that redirects to the other loses
	 * the cookie, and whatever is waiting on the cookie (a Link Click trigger, for example) can't tell
	 * who the visitor is. So when the target is the www/non-www twin of the host the visitor is already
	 * on, keep them on that host.
	 *
	 * Only the www/non-www swap is ever made, so no other host can be introduced through the request.
	 *
	 * @param string $url the redirect target
	 *
	 * @return string
	 */
	public function match_request_host( string $url ): string {

		/**
		 * Filter whether the redirect target host is matched to the host of the current request.
		 *
		 * @param bool   $match
		 * @param string $url
		 */
		if ( ! apply_filters( 'groundhogg/tracking/match_request_host', true, $url ) ) {
			return $url;
		}

		$target_host = wp_parse_url( $url, PHP_URL_HOST );

		// relative urls are already on the current host, and credentials in the url aren't ours to rewrite around
		if ( ! $target_host || wp_parse_url( $url, PHP_URL_USER ) ) {
			return $url;
		}

		$request_host = wp_parse_url( 'http://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ), PHP_URL_HOST );

		if ( ! $request_host ) {
			return $url;
		}

		$target_host  = strtolower( $target_host );
		$request_host = strtolower( $request_host );

		if ( $target_host === $request_host ) {
			return $url;
		}

		// not the same site, leave it alone
		if ( preg_replace( '/^www\./', '', $target_host ) !== preg_replace( '/^www\./', '', $request_host ) ) {
			return $url;
		}

		// only the host changes, the scheme, port, path and query stay as they were
		return preg_replace( '@^([a-z][a-z0-9+.\-]*://|//)([^/?#:]+)@i', '${1}' . $request_host, $url, 1 );
	}

	/**
	 * Clears cached report data when a new click or open happens.
	 *
	 * @param Event $event
	 *
	 * @return bool|mixed
	 */
	public function maybe_clear_cached_broadcast_report_data( Event $event ) {
		if ( ! $event->is_broadcast_event() ) {
			return false;
		}

		return $event->get_step()->clear_cached_report_data();
	}

	/**
	 * Whether a URL is the one of an image that tracks opens, see Email::get_open_tracking_src()
	 *
	 * Only what comes after the managed page is looked at, because an email can be older than the current domain or name
	 * of the managed page, and the image can be behind the proxy of an email client.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	public static function is_open_tracking_url( string $url ): bool {

		// o/<payload>.<signature>, and the payload has to be one of an open since anyone can have a file in a folder named o
		if ( preg_match( '@/o/([\w-]+)\.[\w-]+/?$@', $url, $matches ) ) {
			return (bool) preg_match( '/^o\|[0-9a-f]+\|[0-9a-f]+$/i', (string) base64url_decode( $matches[1] ) );
		}

		// legacy, o/<contact>/<event> and before that tracking/email/open/...
		return (bool) preg_match( '@/o/[0-9a-f]+/[0-9a-f]+/?$|/tracking/email/open/@i', $url );
	}

	/**
	 * Stop the images that track opens from loading in the HTML of an email that was sent.
	 *
	 * Use this for any email that is shown to someone other than the contact, like the ones in the email log, otherwise
	 * reading it is recorded as an open by the contact.
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	public static function remove_open_tracking_images( string $html ): string {

		if ( stripos( $html, '<img' ) === false ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( 'img' ) ) {

			$src = $processor->get_attribute( 'src' );

			if ( is_string( $src ) && self::is_open_tracking_url( trim( $src ) ) ) {
				$processor->remove_attribute( 'src' );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * When an email is opened this function will be called at the INIT stage
	 */
	public function email_opened() {

		$event = $this->get_current_event();

		if ( ! $event || ! $event->exists() ) {
			$this->bail();
		}

		$open_delay = absint( get_option( 'gh_open_tracking_delay' ) );

		// if diff between current time and sent time is suspicious we should assume bot?
		if ( $open_delay && $event->is_broadcast_event() && time() - $event->get_time() < $open_delay ) {
			$this->bail();
		}

		$args = [
			'event_id'      => $event->get_id(),
			'activity_type' => Activity::EMAIL_OPENED,
		];

		// We've already tracked an open for this event
		if ( ! get_db( 'activity' )->exists( $args ) ) {

			$activity = track_event_activity( $event, Activity::EMAIL_OPENED, [], [
				'ip_address' => get_current_ip_address(),
				'user_agent' => get_current_user_agent_id()
			] );

			if ( $activity ) {

				/**
				 * When an email is opened and the tracking image is loaded
				 *
				 * @param Tracking $tracking
				 * @param Activity $activity
				 */
				do_action( 'groundhogg/tracking/email/opened', $this, $activity, $event );
			}

		}

		/* only fire if actually doing an open as this may be called by the email_link_clicked method */
		if ( $this->doing_open ) {
			$this->output_tracking_image();
		}
	}

	/**
	 * The redirect http status code to use
	 * 301, 302, 307, 308
	 *
	 * @return int
	 */
	protected function redirect_http_status_code() {
		return apply_filters( 'groundhogg/tracking/redirect_http_status_code', 307 );
	}

	/**
	 * When tracking a link click redirect the user to the destination after performing the necessary tracking
	 */
	protected function email_link_clicked() {

		$event = $this->get_current_event();

		/**
		 * @since 2.1
		 *
		 * If the event is not found, don't show an error
		 * Just keep moving them to the desired page.
		 *
		 * Event Ids can go missing for a variety of reason, it's unreasonable to assume the data wil remain integral
		 * always.
		 */
		if ( ! $event || ! $event->exists() ) {
			$this->bail();

			return;
		}

		$click_delay = absint( get_option( 'gh_click_tracking_delay' ) );

		// if diff between current time and sent time is suspicious we should assume bot?
		if ( $click_delay && time() - $event->get_time() < $click_delay ) {
			$this->bail();
			return;
		}

		/* track every click as an open */
		$this->email_opened();

		$target   = esc_url_raw( $this->get_target_url() );
		$activity = track_event_activity( $event, Activity::EMAIL_CLICKED, [], [
			'referer'      => $target,
			'referer_hash' => generate_referer_hash( $target ),
			'ip_address'   => get_current_ip_address(),
			'user_agent'   => get_current_user_agent_id()
		] );

		if ( ! $activity ) {
			// Tracking not available.
			wp_die( esc_html__( 'Oops... This link is currently unavailable.', 'groundhogg' ) );
		}

		/**
		 * When an email tracking link is clicked
		 *
		 * @param Tracking $tracking
		 * @param Activity $activity
		 */
		do_action( 'groundhogg/tracking/email/click', $this, $activity, $event );

		$this->redirect_to_target();
	}

	/**
	 * Max number of submission IDs to remember for an unverified session (see form_filled()).
	 */
	const MAX_SESSION_SUBMISSIONS = 10;

	/**
	 * Whether the currently tracked contact (if any) has been independently verified — this
	 * browser proved it via a signed link (click tracking, confirmation, unsubscribe, etc., all
	 * of which pass 'verified' => true to start_tracking()), or via a linked WP login.
	 *
	 * False for a contact matched purely by a submitted, unverified email address — including one
	 * created by this same request. A newly-created contact has nothing on it yet, but a
	 * background action (a benchmark, an integration, a business rule) can attach data to it a
	 * moment later that the anonymous submitter has no claim to see, so "just created it" is not
	 * treated as proof of identity either. Used by Replacements to decide whether the full contact
	 * record may be read, or only the data this session has itself submitted (see
	 * get_current_session_submission_ids()).
	 *
	 * @return bool
	 */
	public function is_current_contact_verified() {

		// A visitor authenticated as the contact's own linked WP user has already proven their
		// identity through WordPress's own login, regardless of what the tracking cookie (which
		// might not even be the source of the current contact resolution — see
		// get_current_contact()) separately claims.
		if ( is_user_logged_in() ) {
			$contact = $this->get_current_contact();

			if ( $contact && $contact->get_user_id() && $contact->get_user_id() === get_current_user_id() ) {
				return true;
			}
		}

		return (bool) $this->get_tracking_cookie_param( 'verified', false );
	}

	/**
	 * The Submission IDs this unverified session has itself created, most recent last. Empty for
	 * a verified session (irrelevant — full record access is already allowed) or a session with
	 * no tracked contact at all.
	 *
	 * @return int[]
	 */
	public function get_current_session_submission_ids() {
		return array_map( 'absint', (array) $this->get_tracking_cookie_param( 'submission_ids', [] ) );
	}

	/**
	 * Sets the cookie upon a form fill.
	 *
	 * A submitted email is not proof of identity, whether it matched an existing contact or just
	 * created one — a newly-created contact still has no history yet, but something else (a
	 * benchmark, an integration, an admin) can add to it moments later, and this submitter has no
	 * more claim to that than anyone else. So unless this browser was already verified as this
	 * exact contact from an earlier, independently-proven interaction, the session is marked
	 * unverified and scoped to only the submissions it has itself made — see
	 * is_current_contact_verified() / get_current_session_submission_ids(), and how Replacements
	 * consults them.
	 *
	 * @param $contact        Contact
	 * @param $submission_id  int|false the Submission record created for this fill, if any
	 */
	public function form_filled( $contact, $submission_id = false ) {

		if ( ! is_a_contact( $contact ) ) {
			return;
		}

		$same_contact_already_tracked = $this->get_current_contact_id() === $contact->get_id();
		$already_verified             = $same_contact_already_tracked && $this->is_current_contact_verified();

		if ( $already_verified ) {
			return;
		}

		// Matched an existing contact, or just created a new one, via an unverified, self-reported email.
		$submission_ids = $this->get_current_session_submission_ids();

		if ( $submission_id ) {
			$submission_ids = array_unique( array_merge( $submission_ids, [ absint( $submission_id ) ] ) );
			$submission_ids = array_values( array_slice( $submission_ids, - self::MAX_SESSION_SUBMISSIONS ) );
		}

		if ( $same_contact_already_tracked ) {
			// start_tracking() no-ops when already tracking this exact contact, which would
			// otherwise silently drop this submission from the session's list. Update directly.
			$this->add_tracking_cookie_param( 'verified', false );
			$this->add_tracking_cookie_param( 'submission_ids', $submission_ids );
			$this->build_tracking_cookie();

			return;
		}

		$this->start_tracking( $contact, '', [
			'verified'       => false,
			'submission_ids' => $submission_ids,
		] );
	}
}
