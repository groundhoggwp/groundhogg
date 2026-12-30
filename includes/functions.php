<?php /** @noinspection SqlNoDataSourceInspection */

namespace Groundhogg;

use Groundhogg\Admin\Funnels\Simulator;
use Groundhogg\Classes\Activity;
use Groundhogg\Classes\Page_Visit;
use Groundhogg\DB\Meta_DB;
use Groundhogg\DB\Query\Filters;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Form\Posted_Data;
use Groundhogg\Lib\Mobile\Mobile_Validator;
use Groundhogg\Queue\Event_Queue;
use Groundhogg\Queue\Process_Contact_Events;
use Groundhogg\Utils\DateTimeHelper;
use Groundhogg\Utils\Replacer;
use WP_Error;


// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds functional support for getting some options from constants instead
 *
 * @param $option_name string the name of the option
 *
 * @return void
 */
function add_constant_support( $option_name ) {

	$hook     = "pre_option_$option_name";
	$callback = __NAMESPACE__ . '\maybe_get_option_from_constant';

	if ( ! has_filter( $hook, $callback ) ) {
		add_filter( $hook, $callback, 10, 2 );
	}
}

/**
 * If an option has constant support
 *
 * @param $option_name string the id of the option
 *
 * @return bool|int
 */
function has_constant_support( $option_name ) {
	$hook     = "pre_option_$option_name";
	$callback = __NAMESPACE__ . '\maybe_get_option_from_constant';

	return has_filter( $hook, $callback );
}

/**
 * Given an option name, check if it's defined as a constant and if it is, return that value instead
 *
 * @param $value       false|null
 * @param $option_name string
 *
 * @return mixed
 */
function maybe_get_option_from_constant( $value, $option_name ) {
	$constant = strtoupper( $option_name );

	if ( defined( $constant ) ) {
		return constant( $constant );
	}

	return $value;
}

add_constant_support( 'gh_secret_key' );
add_constant_support( 'gh_secret_iv' );
add_constant_support( 'gh_inbound_secret' );
add_constant_support( 'gh_recaptcha_secret_key' );
add_constant_support( 'gh_recaptcha_site_key' );
add_constant_support( 'gh_click_tracking_delay' );
add_constant_support( 'gh_open_tracking_delay' );
add_constant_support( 'gh_managed_page_name_override' );

/**
 * If an email address is provided but a space is in place of a plus then swap out the space for a plus
 *
 * @param $str string
 */
function maybe_change_space_to_plus_in_email( $str ) {

	// No space, quit
	if ( strpos( $str, ' ' ) === false ) {
		return $str;
	}

	// replace the space with a plus and run is_email
	$maybe_email = str_replace( ' ', '+', $str );

	if ( is_email( $maybe_email ) ) {
		return $maybe_email;
	}

	return $str;
}


/**
 * Wrapper function
 *
 * @return false|Contact
 */
function get_current_contact() {
	return get_contactdata();
}

/**
 * Get a contact
 *
 * @param $contact_id_or_email mixed
 * @param $by_user_id
 *
 * @return false|Contact
 */
function get_contactdata( $contact_id_or_email = false, $by_user_id = false ) {

	// We already have a contact
	if ( is_a_contact( $contact_id_or_email ) ) {
		return $contact_id_or_email;
	}

	// This only finds contacts, while new Contact() creates or updates one from an array
	if ( is_array( $contact_id_or_email ) && ! empty( $contact_id_or_email ) ) {
		return false;
	}

	if ( empty( $contact_id_or_email ) ) {

		// From queue?
		if ( Event_Queue::is_processing() ) {
			return \Groundhogg\event_queue()->get_current_contact();
		}

		// From tracking?
		if ( $contact = tracking()->get_current_contact() ) {
			return $contact;
		}

		return false;
	}

	static $cache = [];

	$cache_key = is_numeric( $contact_id_or_email ) ? $contact_id_or_email . ':' . $by_user_id : $contact_id_or_email;

	if ( key_exists( $cache_key, $cache ) ) {
		return $cache[ $cache_key ];
	}

	$contact = new Contact( $contact_id_or_email, $by_user_id );

	if ( $contact->exists() ) {
		// Set the contact in the cache
		$cache[ $cache_key ] = $contact;

		return $contact;
	}

	return false;
}

/**
 * Check whether the current use is the given role.
 *
 * @param string $role
 *
 * @return bool
 */
function current_user_is( $role = 'subscriber' ) {
	if ( is_user_logged_in() ) {
		$user  = wp_get_current_user();
		$roles = ( array ) $user->roles;

		return in_array( $role, $roles );
	}

	return false;
}

/**
 * Internal URL builder.
 *
 * @param string $page
 * @param array  $args
 *
 * @return string
 */
function groundhogg_url( $page = '', $args = [] ) {
	return Plugin::$instance->admin->get_page( $page )->admin_url( $args );
}

/**
 * Easier url builder.
 *
 * @param array|string $page
 * @param array|string $args
 * @param string       $fragment
 *
 * @return string
 */
function admin_page_url( $page, $args = [], $fragment = '' ) {

	if ( is_array( $page ) ) {
		$url = admin_page_url( get_url_var( 'page' ), $page );

		if ( is_string( $args ) ) {
			$url .= '#' . $args;
		}
	} else {
		$args = wp_parse_args( $args, [ 'page' => $page ] );
		$url  = add_query_arg( $args, admin_url( 'admin.php' ) );

		if ( $fragment ) {
			$url .= '#' . $fragment;
		}
	}

	return $url;
}

/**
 * utm_source values from our older schemes, still in add-on plugin headers (Plugin URI, Author URI).
 * A link with one of these is re-tagged. Mirrors LEGACY_SOURCES in assets/js/admin/utm-links.js.
 */
const UTM_LEGACY_SOURCES = [ 'wp-plugins', 'plugin', 'admin-menu' ];

/**
 * Whether a URL points at groundhogg.io or one of its subdomains.
 *
 * @param string $url
 *
 * @return bool
 */
function is_groundhogg_io_url( $url ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );

	return $host === 'groundhogg.io' || str_ends_with( $host, '.groundhogg.io' );
}

/**
 * Whether this site is groundhogg.io itself, or one of its subdomains, which run Groundhogg too.
 * Their links to groundhogg.io are internal links, not visits from someone's install, so they aren't tagged.
 *
 * @return bool
 */
function is_groundhogg_io_site() {
	return is_groundhogg_io_url( home_url() ) || is_groundhogg_io_url( site_url() );
}

/**
 * Whether a URL points at this site's own host.
 *
 * @param string $url
 *
 * @return bool
 */
function is_own_site_url( $url ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );

	return $host && in_array( $host, [
			strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
		], true );
}

/**
 * Lower case, hyphenated value for a UTM parameter.
 *
 * @param string $value
 *
 * @return string
 */
function utm_slug( $value ) {
	return substr( trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' ), 0, 60 );
}

/**
 * The utm_campaign for links on the current admin screen.
 *
 * Groundhogg pages are named from page, tab and action (gh_funnels&action=edit → funnels-edit).
 * Other plugins' pages are never named, so their slugs don't reach groundhogg.io.
 * Mirrors screenCampaign() in assets/js/admin/utm-links.js, see docs/utm-links.md.
 *
 * @return string
 */
function utm_campaign_for_screen() {

	if ( ! is_admin() ) {
		return '';
	}

	if ( is_admin_groundhogg_page() ) {
		$page  = get_url_var( 'page' );
		$parts = [ $page === 'groundhogg' ? 'dashboard' : preg_replace( '/^gh_/', '', $page ) ];

		foreach ( [ 'tab', 'action' ] as $var ) {
			$value = get_url_var( $var );
			if ( $value && is_string( $value ) ) {
				$parts[] = $value;
			}
		}

		return utm_slug( implode( '-', $parts ) );
	}

	global $pagenow;

	$core_screens = [
		'plugins.php'        => 'plugins',
		'plugin-install.php' => 'plugin-install',
		'update-core.php'    => 'update-core',
		'index.php'          => 'wp-dashboard',
		'profile.php'        => 'profile',
		'users.php'          => 'users',
	];

	return $core_screens[ $pagenow ] ?? 'other-screen';
}

/**
 * The base UTM parameters, filtered.
 *
 * @param array  $params utm_* => value
 * @param string $url    the URL being tagged
 *
 * @return array
 */
function utm_params( $params, $url ) {

	// groundhogg.io runs Groundhogg too, and its links to itself are internal
	$params = is_groundhogg_io_site() ? [] : wp_parse_args( array_filter( $params ), [
		'utm_source' => 'groundhogg-plugin',
		'utm_medium' => 'wp-admin',
	] );

	/**
	 * Filter the UTM parameters added to links to groundhogg.io. Return an empty array to leave links untagged.
	 * The array is empty on groundhogg.io itself (and its subdomains).
	 *
	 * @param array  $params utm_* => value
	 * @param string $url    the URL being tagged
	 */
	return (array) apply_filters( 'groundhogg/utm_params', $params, $url );
}

/**
 * Add UTM parameters to a link to groundhogg.io, see docs/utm-links.md.
 *
 * Other hosts and this site's own links are returned unchanged, as are URLs that already carry someone else's
 * utm_source. Parameters already in the URL are kept, except an older scheme of ours, which is replaced.
 *
 * @param string $url
 * @param string $content  the placement, e.g. 'upgrade-button'
 * @param string $campaign the screen or feature, defaults to the current admin screen
 * @param string $medium   'wp-admin', 'email' or 'ai'
 *
 * @return string
 */
function utm_url( $url, $content = '', $campaign = '', $medium = 'wp-admin' ) {

	if ( ! is_groundhogg_io_url( $url ) || is_own_site_url( $url ) ) {
		return $url;
	}

	$original = $url;

	wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $existing );

	$source = $existing['utm_source'] ?? '';

	if ( in_array( $source, UTM_LEGACY_SOURCES, true ) ) {
		// the old campaign named the placement, e.g. the plugin-uri of an add-on's header
		$content  = $content ?: (string) ( $existing['utm_campaign'] ?? '' );
		$old_keys = preg_grep( '/^utm_/', array_keys( $existing ) );
		$url      = remove_query_arg( $old_keys, $url );
		$existing = array_diff_key( $existing, array_flip( $old_keys ) );
	} else if ( $source && $source !== 'groundhogg-plugin' ) {
		return $url;
	}

	$params = utm_params( [
		'utm_medium'   => utm_slug( $medium ),
		'utm_campaign' => utm_slug( $campaign ?: utm_campaign_for_screen() ),
		'utm_content'  => utm_slug( $content ),
	], $url );

	if ( empty( $params ) ) {
		// tagging is off, so an older scheme stays as it was too
		return $original;
	}

	$params = array_diff_key( array_filter( $params ), $existing );

	if ( empty( $params ) ) {
		return $url;
	}

	return add_query_arg( urlencode_deep( $params ), $url );
}

/**
 * Add UTM parameters to the links to groundhogg.io in some HTML, see utm_url().
 * Only href attributes are changed, so images from groundhogg.io keep their src.
 *
 * @param string $html
 * @param string $content  the placement
 * @param string $campaign the screen or feature, defaults to the current admin screen
 * @param string $medium   'wp-admin', 'email' or 'ai'
 *
 * @return string
 */
function utm_links_in_html( $html, $content = '', $campaign = '', $medium = 'wp-admin' ) {

	if ( ! is_string( $html ) || strpos( $html, 'groundhogg.io' ) === false ) {
		return $html;
	}

	return preg_replace_callback( '/(<a\s[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/i', function ( $matches ) use ( $content, $campaign, $medium ) {

		$url    = html_entity_decode( $matches[3], ENT_QUOTES );
		$tagged = utm_url( $url, $content, $campaign, $medium );

		if ( $tagged === $url ) {
			return $matches[0];
		}

		return $matches[1] . $matches[2] . esc_url( $tagged ) . $matches[2];
	}, $html );
}

function report_link( $content, $params ) {

	return html()->e( 'a', [
		'href' => admin_page_url( 'gh_reporting', $params )
	], $content );
}

/**
 * open the contacts page with specific filters
 *
 * @param string $text     the link text
 * @param array  $filters  the filters
 * @param bool   $showLink whether to show the link, typically you don't want to tlink if there is nothing to linnk to
 *
 * @return string
 */
function contact_filters_link( $text, $filters, $showLink = true ) {

	if ( ! $showLink ) {
		return $text;
	}

	return html()->e( 'a', [
		'target' => '_blank',
		'href'   => admin_page_url( 'gh_contacts', [
			'filters' => base64_json_encode( array_values( $filters ) )
		] )
	], $text );
}

/**
 * Removes evertything after the ? from the URL
 *
 * @param $url
 *
 * @return string
 */
function remove_query_string_from_url( $url ) {
	return preg_replace( '@\?.*@', '', $url );
}

/**
 * Provides a modal link URL
 *
 * @param $args
 *
 * @return string
 */
function modal_link_url( $args ) {

	$atts = wp_parse_args( $args, array(
		'title'              => 'Modal',
		'footer_button_text' => esc_html__( 'Save Changes', 'groundhogg' ),
		'source'             => '',
		'height'             => 500,
		'width'              => 500,
		'footer'             => 'true',
		'preventSave'        => 'true',
	) );

	enqueue_groundhogg_modal();

	return sprintf( "#source=%s&footer=%s&width=%d&height=%d&footertext=%s&preventSave=%s",
		urlencode( $atts['source'] ),
		esc_attr( $atts['footer'] ),
		intval( $atts['width'] ),
		intval( $atts['height'] ),
		urlencode( $atts['footer_button_text'] ),
		esc_attr( $atts['preventSave'] ) );
}

/**
 * Similar to wp_list_pluck in that we take the ID and the title and match them up.
 *
 * @param array  $data      array[]
 * @param string $id_col    string
 * @param string $title_col string
 *
 * @return array
 */
function parse_select2_results( $data = [], $id_col = 'ID', $title_col = 'title' ) {
	$ids     = wp_parse_id_list( wp_list_pluck( $data, $id_col ) );
	$names   = wp_list_pluck( $data, $title_col );
	$results = array_combine( $ids, $names );

	return $results;
}

/**
 * Get DB
 *
 * @param $table
 *
 * @return DB\DB|DB\Manager|DB\Meta_DB|DB\Tags
 */
function get_db( $table = '' ) {

	if ( empty( $table ) ) {
		return db();
	}

	return db()->get_db( $table );
}

/**
 * Get the db manager
 *
 * @return DB\Manager
 */
function db(): DB\Manager {
	return Plugin::$instance->dbs;
}

/**
 * @return string
 */
function last_db_error() {
	global $wpdb;

	return $wpdb->last_error;
}

/**
 * @return string
 */
function last_db_query() {
	global $wpdb;

	return $wpdb->last_query;
}

/**
 * Can the dbs be used?
 *
 * @return bool
 */
function are_dbs_initialised() {
	return Plugin::$instance->dbs->is_initialized();
}

/**
 * Emergency initialize the dbs.
 */
function emergency_init_dbs() {
	Plugin::$instance->dbs->init_dbs();
}

/**
 * Wrapper
 *
 * @param string $option
 *
 * @return bool
 */
function is_option_enabled( $option = '' ) {

	$option = get_option( $option );

	/**
	 * Whether the option is enabled or not.
	 *
	 * @param $enabled bool
	 * @param $option  string
	 */
	return apply_filters( 'groundhogg/is_option_enabled', ( ! is_array( $option ) && $option ) || ( is_array( $option ) && in_array( 'on', $option ) ), $option );
}

/**
 * The preferences of a user that replaced a setting of the whole site. The user's own choice, saved on their profile,
 * wins. If they haven't made one the site setting is the default, so a site that set it before keeps its behavior.
 *
 * @param string $key     the name of the user meta and of the site option it replaced
 * @param int    $user_id defaults to the current user
 *
 * @return bool
 */
function is_user_preference_enabled( $key, $user_id = 0 ) {

	$user_id = $user_id ?: get_current_user_id();
	$saved   = $user_id ? get_user_meta( $user_id, $key, true ) : '';

	if ( $saved === 'on' || $saved === 'off' ) {
		return $saved === 'on';
	}

	return is_option_enabled( $key );
}

/**
 * Shorthand;
 * When using as the wrapper for HTML::e() echo defaults to true
 *
 * @param  null|string|array  $tag  null if returning HTML class, string if shorthand for tag or HTML content, array for frag as well
 * @param  array  $atts  array of tag attributes
 * @param  string  $content  content if tag is not self-closing
 * @param  bool  $echo  whether to directly echo the content
 *
 * @return HTML|string|void
 */
function html( $tag = null, $atts = [], $content = '', $echo = true ) {

    if ( is_null( $tag ) ){
	    return Plugin::instance()->utils->html;
    }

    // frag shorthand
    if ( is_array( $tag ) ){
	    return html()->frag( $tag, $echo );
    }

    // will echo automatically
    if ( is_string( $tag ) ){

	    $tag = trim( $tag );

	    // frag shorthand, assume tag
	    if ( str_starts_with( $tag, '<' ) ) {
		    return html()->frag( $tag, $echo );
	    }

	    return html()->e( $tag, $atts, $content, null, $echo );
    }
}

/**
 * Shorthand
 *
 * @return Notices
 */
function notices() {
	return Plugin::instance()->notices;
}

/**
 * @return Replacements
 */
function replacements() {
	return Plugin::instance()->replacements;
}

/**
 * @return Settings
 */
function settings() {
	return Plugin::instance()->settings;
}

/**
 * @return Tracking
 */
function tracking() {
	return Plugin::instance()->tracking;
}

/**
 * @return Utils
 */
function utils() {
	return Plugin::instance()->utils;
}

function bulk_jobs() {
	return Plugin::instance()->bulk_jobs;
}

/**
 * @return Files
 */
function files() {
	return utils()->files;
}

/**
 * @return Event_Queue
 */
function event_queue() {
	return Plugin::instance()->event_queue;
}

/**
 * @return \Groundhogg\DB\Event_Queue
 */
function event_queue_db() {
	return get_db( 'event_queue' );
}

/**
 * Return if a value in an array isset and is not empty
 *
 * @param $array
 * @param $key
 *
 * @return bool
 */
function isset_not_empty( $array, $key = '' ) {

	if ( is_a( $array, Posted_Data::class ) ) {
		throw new \Exception( 'Don\'t use isset_not_empty with Posted_Data' );
	}

	if ( is_object( $array ) ) {
		return isset( $array->$key ) && ! empty( $array->$key );
	} else if ( is_array( $array ) ) {
		return isset( $array[ $key ] ) && ! empty( $array[ $key ] );
	}

	return false;
}

/**
 * Get a variable from the $_REQUEST global
 *
 * @param string $key
 * @param bool   $default
 * @param bool   $post_only
 *
 * @return mixed
 */
function get_request_var( $key = '', $default = false, $post_only = false ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- nonce verification happens upstream, this is just a helper function
	$global = $post_only ? $_POST : $_REQUEST;

	return wp_unslash( get_array_var( $global, $key, $default ) );
}

/**
 * Set the $_REQUEST param
 *
 * @param $key
 * @param $value
 */
function set_request_var( $key, $value ) {
	$_REQUEST[ $key ] = $value;
}

/**
 * Get a variable from the $_POST global
 *
 * @param string $key
 * @param bool   $default
 *
 * @return mixed
 */
function get_post_var( $key = '', $default = false ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- nonce verification happens upstream, this is just a helper function
	return wp_unslash( get_array_var( $_POST, $key, $default ) );
}

/**
 * Get a variable from the $_GET global
 *
 * @param string $key
 * @param bool   $default
 *
 * @return mixed
 */
function get_url_var( $key = '', $default = false ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- nonce verification happens upstream, this is just a helper function
	return wp_unslash( urldecode_deep( get_array_var( $_GET, $key, $default ) ) );
}

/**
 * Get a variable from the $_GET global
 *
 * @param string $key
 * @param bool   $default
 *
 * @return mixed
 */
function get_url_param( $key = '', $default = false ) {
	return get_url_var( $key, $default );
}

/**
 * Retrieve a URL param from the referrer
 *
 * @param $key string
 * @param $default mixed
 *
 * @return mixed
 */
function get_referrer_url_param($key = '', $default = false ) {

    $referrer = wpgh_get_referer();
    wp_parse_str( wp_parse_url( $referrer, PHP_URL_QUERY ), $query );

	return get_array_var( $query, $key, $default );
}

/**
 * base64 encode safe for url
 *
 * @param $stuff
 *
 * @return array|string|string[]
 */
function base64url_encode( $stuff ) {
	return rtrim( strtr( base64_encode( $stuff ), '+/', '-_' ), '=' );
}

/**
 * Encodes a string via json and base64, typically for a URL
 *
 * @param $query
 *
 * @return string
 */
function base64_json_encode( $query ) {
	return base64url_encode( wp_json_encode( $query ) );
}

/**
 * Base64 decode stuff from url
 *
 * @param $stuff
 *
 * @return false|string
 */
function base64url_decode( $stuff ) {
	$stuff = str_replace( [ '-', '_' ], [ '+', '/' ], $stuff );
	$stuff .= str_repeat( '=', ( 4 - strlen( $stuff ) % 4 ) % 4 );

	return base64_decode( $stuff, true );
}

/**
 * Given a string which is assumed to be base64 encoded json, decode it
 *
 * @param string $string
 *
 * @return mixed
 */
function base64_json_decode( string $string ) {
	return json_decode( base64url_decode( $string ), true );
}

/**
 * Utility function to serialize stuff and md5 it, useful for creating
 * keys based on prop values
 *
 * @param $stuff
 *
 * @return string
 */
function md5serialize( ...$stuff ) {

	if ( count( $stuff ) === 1 ) {
		$stuff = array_pop( $stuff );
	}

	return md5( maybe_serialize( $stuff ) );
}

/**
 * Helper function to generate a semi unique JOIN alias given a filter
 *
 * @param $filter
 * @param $prefix
 *
 * @return string
 */
function alias_from_filter( $filter ) {

	$type = $filter['type'];

	unset( $filter['type'] );
	unset( $filter['id'] );
	unset( $filter['count'] ); // not relevant to JOIN
	unset( $filter['count_compare'] ); // not relevant to JOIN
	ksort( $filter );

//	return $type . '_' . preg_replace( '/[^A-Za-z0-9_]+/', '_', multi_implode( '_', $filter ) );
	return $type . '_' . md5serialize( $filter );
}

/**
 * Get a db query from the URL.
 *
 * @param array $default       a default query if the given is empty
 * @param array $force         for the query to include the given
 * @param array $accepted_keys for the query to include the given
 *
 * @return array|string
 */
function get_request_query( $default = [], $force = [], $accepted_keys = [] ) {
	// phpcs:ignore WordPress.Security.NonceVerification -- nonce verification happens upstream, this is just a helper function
	$query = wp_unslash( $_GET );

	$ignore = apply_filters( 'groundhogg/get_request_query/ignore', [
		'page',
		'paged',
		'ids',
		'tab',
		'view',
		'action',
		'bulk_action',
		'_wpnonce',
		'submit',
		'operation'
	] );

	foreach ( $ignore as $key ) {
		unset( $query[ $key ] );
	}

	// The URL can filter a query, but not change what it selects or does. Any case, since DB::query() ignores it.
	$structural = [ 'operation', 'data', 'select', 'func', 'distinct', 'groupby', 'group_by' ];

	foreach ( array_keys( $query ) as $key ) {
		if ( in_array( strtolower( trim( (string) $key ) ), $structural, true ) ) {
			unset( $query[ $key ] );
		}
	}

	$query = urldecode_deep( $query );

	if ( $search = get_request_var( 's' ) ) {
		$query['search'] = sanitize_text_field( $search );
	}

	$query = array_merge( $query, $force );
	$query = wp_parse_args( $query, $default );

	if ( ! empty( $accepted_keys ) ) {
		$query = array_filter_by_keys( $query, $accepted_keys );
	}

	$handle_filters = function ( $maybe_filters ) {
		if ( is_string( $maybe_filters ) ) {
			$maybe_filters = base64_json_decode( $maybe_filters );
		}

		if ( ! is_array( $maybe_filters ) ) {
			return [];
		}

		return Filters::sanitize( $maybe_filters );
	};

	$query = array_apply_callbacks( $query, [
		'filters'         => $handle_filters,
		'include_filters' => $handle_filters,
		'exclude_filters' => $handle_filters,
	] );

	$query = sanitize_payload( $query );

	return array_filter( $query );
}

/**
 * Makes a query that came from a request safe to give to DB::query(), which updates or deletes the matching
 * rows instead of reading them when the query asks it to.
 *
 * @param array|string $query the query from the request, a query string is parsed first as DB::query() would
 *
 * @return array the query without the vars that choose the operation or carry the data to write
 */
function read_only_query( $query ) {

	$query = wp_parse_args( $query );

	unset( $query['operation'], $query['data'] );

	return $query;
}

/**
 * Ensures an array
 *
 * @param $array
 *
 * @return array
 */
function ensure_array( $array ) {
	if ( is_array( $array ) ) {
		return $array;
	}

	return [ $array ];
}

/**
 * Wrapper for validating tags...
 *
 * @param $maybe_tags
 *
 * @return array
 */
function validate_tags( $maybe_tags ) {
	return parse_tag_list( $maybe_tags, 'ID', current_user_can( 'add_tags' ) );
}

/**
 * Replacements Wrapper.
 *
 * @param string      $content
 * @param int|Contact $contact_id
 * @param string      $context what context the replacements are being used for. 'html' or 'plain'
 *
 * @return string
 */
function do_replacements( $content = '', $contact_id = 0, $context = 'html' ) {
	return Plugin::$instance->replacements->process( $content, $contact_id, $context );
}

/**
 * Replace merge tags in HTML that shortcodes are run on afterwards, so none of the values can become part of one.
 *
 * Every square bracket in a value is encoded, because a shortcode can be split over the values of two merge tags.
 * Only for HTML. In plain text, like a subject line, the encoded brackets would show.
 *
 * @param string      $content
 * @param int|Contact $contact_id
 *
 * @return string
 */
function do_replacements_before_shortcodes( $content = '', $contact_id = 0 ) {
	return Plugin::$instance->replacements->process_before_shortcodes( (string) $content, $contact_id );
}

/**
 * Replace merge tags in HTML someone else wrote, like post content, without letting them change its structure.
 *
 * Merge tags are only replaced inside a single run of text or a single attribute value,
 * and attribute values are escaped, see Html_Merge_Tags.
 *
 * WordPress runs shortcodes on post content after its blocks are rendered, so the values can't have brackets.
 *
 * @param string      $html
 * @param int|Contact $contact_id
 *
 * @return string
 */
function do_html_replacements( $html = '', $contact_id = 0 ) {
	return Html_Merge_Tags::replace( (string) $html, function ( $piece ) use ( $contact_id ) {
		return do_replacements_before_shortcodes( $piece, $contact_id );
	} );
}

/**
 * Pass plain as the context to do_replacements
 *
 * @param string $content
 * @param int    $contact_id
 *
 * @return string
 */
function do_replacements_plain_text( $content = '', $contact_id = 0 ) {
	return do_replacements( $content, $contact_id, 'plain' );
}

/**
 * Encrypt a string.
 *
 * @param $data
 *
 * @return bool|string
 */
function encrypt( $data ) {
	return Plugin::$instance->utils->encrypt_decrypt( $data, 'e' );
}

/**
 * If WordPress is executing a REST request
 *
 * @return bool
 */
function doing_rest() {
	return ( defined( 'REST_REQUEST' ) && REST_REQUEST );
}

/**
 * Decrypt a string
 *
 * @param $data
 *
 * @return bool|string
 */
function decrypt( $data ) {
	return Plugin::$instance->utils->encrypt_decrypt( $data, 'd' );
}

/**
 * Find an item in an array based on a predicate
 *
 * @param $array     array
 * @param $predicate callable
 *
 * @return mixed|false if item is not found return false
 */
function array_find( array $array, callable $predicate ) {

	foreach ( $array as $item ) {
		if ( call_user_func( $predicate, $item ) ) {
			return $item;
		}
	}

	return false;
}

/**
 * Find an item's index in an array based on a predicate
 *
 * @param $array     array
 * @param $predicate callable
 *
 * @return mixed|false if item is not found return false
 */
function index_of( array $array, callable $predicate ) {

	foreach ( $array as $key => $item ) {
		if ( call_user_func( $predicate, $item ) ) {
			return $key;
		}
	}

	return false;
}


function should_serialize( $value ) {
	return is_array( $value ) || is_object( $value );
}

/**
 * Provides a diff of values that are different when they have the same key
 *
 * @param array $array1
 * @param array $array2
 * @param bool  $strict
 *
 * @return array
 */
function keep_the_diff( array $array1, array $array2, bool $strict = false ) {

	$different = [];

	foreach ( $array1 as $key => $v1 ) {

		if ( ! isset( $array2[ $key ] ) ) {
			$different[ $key ] = $v1;
			continue;
		}

		$v2 = $array2[ $key ];

		$a = should_serialize( $v1 ) ? serialize( $v1 ) : $v1;
		$b = should_serialize( $v2 ) ? serialize( $v2 ) : $v2;

		if ( ( $strict && $a !== $b ) || ( ! $strict && $a != $b ) ) {
			$different[ $key ] = $v1;
		}
	}

	return $different;
}

function find_object( array $array, array $args ) {
	return array_find( $array, function ( object $object ) use ( $args ) {

		foreach ( $args as $key => $value ) {
			if ( get_array_var( $object, $key ) !== $value ) {
				return false;
			}
		}

		return true;
	} );
}

/**
 * Get a variable from an array or default if it doesn't exist.
 *
 * @param        $array
 * @param string $key
 * @param bool   $default
 *
 * @return mixed
 */
function get_array_var( $array, $key = '', $default = false ) {

	if ( is_a( $array, Posted_Data::class ) ) {
		throw new \Exception( 'Don\'t use isset_not_empty with Posted_Data' );
	}

	if ( isset_not_empty( $array, $key ) ) {
		if ( is_object( $array ) ) {
			return $array->$key;
		} else if ( is_array( $array ) ) {
			return $array[ $key ];
		}
	}

	return $default;
}

function get_sanitized_FILE( string $file_key ) {

    // phpcs:ignore WordPress.Security
    if ( ! isset( $_FILES[ $file_key ] ) ) {
        return false;
    }

	return [
		// phpcs:ignore WordPress.Security
		'name'     => sanitize_file_name( wp_unslash( $_FILES[$file_key]['name'] ?? '' ) ),
		// phpcs:ignore WordPress.Security
		'type'     => sanitize_mime_type( wp_unslash( $_FILES[$file_key]['type'] ?? '' ) ), // WP doesn’t have a core function for this, so you might validate manually
		// phpcs:ignore WordPress.Security
		'tmp_name' => $_FILES[$file_key]['tmp_name'] ?? '', // path — validate instead of sanitize
		// phpcs:ignore WordPress.Security
		'error'    => (int) $_FILES[$file_key]['error'] ?? 0,
		// phpcs:ignore WordPress.Security
		'size'     => (int) $_FILES[$file_key]['size'] ?? 0,
	];
}

/**
 * convert a key to words.
 *
 * @param $key
 *
 * @return string
 */
function key_to_words( $key ) {
	return ucwords( preg_replace( '/[-_]/', ' ', $key ) );
}

/**
 * Term parser helper.
 *
 * @param $term
 *
 * @return array
 */
function get_terms_for_select( $term ) {
	$terms   = get_terms( $term );
	$options = [];

	foreach ( $terms as $term ) {
		$options[ absint( $term->term_id ) ] = esc_html( $term->name );
	}

	return $options;
}

/**
 * @param $post_type string|array
 *
 * @return array
 */
function get_posts_for_select( $post_type ) {
	$posts = get_posts( array(
		'post_type'   => $post_type,
		'post_status' => 'publish',
		'numberposts' => - 1
	) );

	$options = [];

	foreach ( $posts as $i => $post ) {
		$options[ $post->ID ] = $post->post_title;
	}

	return $options;
}

/**
 * Convert words to a key
 *
 * @param $words
 *
 * @return string
 */
function words_to_key( $words ) {
	return sanitize_key( str_replace( ' ', '_', $words ) );
}

/**
 * Calc the percentage change
 *
 * @param     $oldValue
 * @param     $newValue
 * @param int $precision
 *
 * @return float|int
 */
function percentage_change( $oldValue, $newValue, int $precision = 0 ) {
	// Ensure the old value is not zero to avoid division by zero error
	if ( $oldValue == 0 ) {
		return 0;
	}

	// Calculate the difference between the new value and the old value
	$difference = $newValue - $oldValue;

	// Calculate the percentage change
	return percentage( $oldValue, $difference, $precision );
}

/**
 * Return the percentage to the second degree.
 *
 * @param     $denom int denominator
 * @param     $numer int numerator
 * @param int $precision
 *
 * @return float
 */
function percentage( $denom, $numer, int $precision = 2 ) {
	$denom = intval( $denom );
	$numer = intval( $numer );

	if ( ! $denom ) {
		return 0;
	}

	return round( ( $numer / $denom ) * 100, $precision );
}

/**
 * @param $num
 * @param $compare
 *
 * @return string
 */
function format_number_with_percentage( $num, $compare ) {

	if ( empty ( $num ) && empty( $compare ) ) {
		return '-';
	}

	return sprintf( '%s%% (%s)', _nf( percentage( $compare, $num ) ), _nf( $num ) );
}

function sort_by_string_in_array( $key ) {
	return function ( $a, $b ) use ( $key ) {
		return strnatcmp( get_array_var( $a, $key ), get_array_var( $b, $key ) );
	};
}

/**
 * If the JSON is your typical error response
 *
 * @param $json
 *
 * @return bool
 */
function is_json_error( $json ) {
	return isset_not_empty( $json, 'code' ) && isset_not_empty( $json, 'message' ) && get_array_var( $json, 'code' ) !== 'success';
}

/**
 * Convert JSON to a WP_Error
 *
 * @param $json
 *
 * @return bool|WP_Error
 */
function get_json_error( $json ) {
	if ( is_json_error( $json ) ) {
		return new WP_Error( get_array_var( $json, 'code' ), get_array_var( $json, 'message' ), get_array_var( $json, 'data' ) );
	}

	return false;
}

/**
 * Normalize multiple files.
 *
 * @param $files
 *
 * @return array
 */
function normalize_files( &$files ) {
	$_files       = [];
	$_files_count = count( $files['name'] );
	$_files_keys  = array_keys( $files );

	for ( $i = 0; $i < $_files_count; $i ++ ) {
		foreach ( $_files_keys as $key ) {
			$_files[ $i ][ $key ] = $files[ $key ][ $i ];
		}
	}

	return $_files;
}

/**
 * Dequeue Theme styles for compatibility
 */
function dequeue_theme_css_compat() {
	$theme_name = basename( get_stylesheet_directory() );

	// Dequeue Theme Support.
	wp_dequeue_style( $theme_name . '-style' );
	wp_dequeue_style( $theme_name );
	wp_dequeue_style( 'style' );

	$wp_styles  = wp_styles();
	$themes_uri = get_theme_root_uri();

	foreach ( $wp_styles->registered as $wp_style ) {
		if ( strpos( $wp_style->src, $themes_uri ) !== false || strpos( $wp_style->handle, $theme_name ) !== false ) {
			wp_dequeue_style( $wp_style->handle );
		}
	}

	$additional = [
		'fusion-dynamic-css'
	];

	foreach ( $additional as $style ) {
		wp_dequeue_style( $style );
	}
}

/**
 * Dequeue WooCommerce style for compatibility
 */
function dequeue_wc_css_compat() {
	global $wp_styles;
	$maybe_dequeue = $wp_styles->queue;
	foreach ( $maybe_dequeue as $style ) {
		if ( strpos( $style, 'woocommerce' ) !== false ) {
			wp_dequeue_style( $style );
		}
	}
}

/**
 * Enqueue any iframe compat scripts
 */
function iframe_compat() {
	wp_enqueue_style( 'groundhogg-admin-iframe' );
}

/**
 * Enqueues the modal scripts
 *
 * @since 1.0.5
 * @return Modal
 *
 */
function enqueue_groundhogg_modal() {
	return Modal::instance();
}

/**
 * Replace any other domain name with the one of the website.
 *
 * @param $string
 *
 * @return string|string[]|null
 */
function search_and_replace_domain( $string ) {
	return preg_replace( '#https?:\/\/[^\\/\s]+#', home_url(), $string );
}

/**
 * Convert array to HTML tag attributes
 *
 * @param $atts
 *
 * @return string
 */
function array_to_atts( $atts ) {
	$attributes = [];

	if ( ! is_array( $atts ) ) {
		return '';
	}

	foreach ( $atts as $key => $value ) {

		$key = strtolower( $key );

		switch ( $key ) {
			case 'value':
				$value = esc_attr( $value );
				break;
			case 'cellpadding':
			case 'cellspacing':
				$value = absint( $value );
				break;
			case 'width':
			case 'height':

				if ( str_ends_with( $value, '%' ) ) {
					$value = absint( substr( $value, 0, - 1 ) ) . '%';
				} else {
					$value = absint( $value );
				}
				break;
			case 'class':
				$value = esc_attr( trim( is_array( $value ) ? implode( ' ', $value ) : $value ) );
				break;
			case 'style':
				// array_to_css() returns strings as they are
				$value = esc_attr( array_to_css( $value ) );
				break;
			case 'href':
			case 'action':
			case 'src':
			case 'background':
				$value = strpos( $value, 'data:image/png;base64,' ) === false ? esc_url( $value ) : esc_attr( $value );
				break;
			default:

				if ( empty( $value ) ) {
					continue 2;
				}

				if ( is_array( $value ) ) {
					$value = implode( ' ', $value );
				}

				$value = esc_attr( $value );
				break;

		}

		$key = sanitize_key( $key );
		if ( in_array( $key, [ 'required', 'disabled', 'checked', 'readonly' ] ) ) {
			$attributes[] = $key;
		} else {
			$attributes[] = $key . '="' . $value . '"';
		}

	}

	return implode( ' ', $attributes );
}

/**
 * Converts Camel Case to Kebab Case
 *
 * @param $string
 *
 * @return string
 */
function camel_to_kebab( $string ) {

	$string = preg_replace_callback( '/([a-z])([A-Z])/', function ( $matches ) {
		return strtolower( $matches[1] ) . '-' . strtolower( $matches[2] );
	}, $string );

	return sanitize_key( $string );
}

/**
 * Convert array to CSS style attributes
 *
 * @param $atts
 *
 * @return string
 */
function array_to_css( $atts ) {

	if ( ! is_array( $atts ) ) {
		return $atts;
	}

	$css = '';
	foreach ( $atts as $key => $value ) {

		if ( is_null( $value ) ) {
			continue;
		}

		if ( is_array( $value ) ) {
			$value = implode( ' ', $value );
		}

		$attribute = camel_to_kebab( $key );

		switch ( $attribute ) {
			case 'use':
				continue 2;
			case 'height':
			case 'width':
			case 'font-size':
				$value = is_numeric( $value ) ? $value . 'px' : esc_attr( $value );
				break;
			case 'font-family':
				$value = esc_attr( str_replace( '"', '\'', $value ) );
				break;
			default:
				$value = esc_attr( $value );
				break;
		}

		$css .= $attribute . ':' . $value . ';';
	}

	return $css;
}

/**
 * Get a cookie value
 *
 * @param string $cookie
 * @param bool   $default
 *
 * @return mixed
 */
function get_cookie( $cookie = '', $default = false ) {
	return get_array_var( $_COOKIE, $cookie, $default );
}

/**
 * Set a cookie the WP way
 *
 * @param string $cookie
 * @param mixed  $value
 * @param int    $expiration
 *
 * @return bool
 */
function set_cookie( $cookie = '', $value = '', $expiration = HOUR_IN_SECONDS ) {

	// Can't send a cookie once output has started
	if ( headers_sent() ) {
		return false;
	}

	return setcookie( $cookie, $value, time() + $expiration, COOKIEPATH, COOKIE_DOMAIN );
}

/**
 * Delete a cookie
 *
 * @param string $cookie
 *
 * @return bool
 */
function delete_cookie( $cookie = '' ) {
	unset( $_COOKIE[ $cookie ] );

	// empty value and expiration one hour before
	return set_cookie( $cookie, '', - 3600 );
}

/**
 * Get the default from name
 *
 * @return string
 */
function get_default_from_name() {
	$from = get_option( 'gh_override_from_name' );

	if ( empty( $from ) ) {
		$from = get_bloginfo( 'name' );
	}

	return apply_filters( 'groundhogg/get_default_from_name', $from );
}

/**
 * The hostname with no www.
 *
 * @return string
 */
function get_hostname( $url = '' ) {
	$hostname = wp_parse_url( $url ?: home_url(), PHP_URL_HOST );

	if ( ! $hostname ) {
		return false;
	}

	if ( substr( $hostname, 0, 4 ) == 'www.' ) {
		$hostname = substr( $hostname, 4 );
	}

	return $hostname;
}

/**
 * Get the default from email
 *
 * @return string
 */
function get_default_from_email() {
	$from = get_option( 'gh_override_from_email' );

	if ( empty( $from ) ) {
		$from = get_bloginfo( 'admin_email' );
	}

	if ( empty( $from ) ) {
		$from = 'wordpress@' . get_hostname();
	}

	return apply_filters( 'groundhogg/get_default_from_email', $from );
}

/**
 * Get the return path email
 *
 * @return mixed|void
 */
function get_return_path_email() {
	$return = get_option( 'gh_bounce_inbox' );

	return apply_filters( 'groundhogg/get_return_path_email', $return );
}

/**
 * handle a wp_mail_failed event.
 *
 * @param $error WP_Error
 */
function listen_for_complaint_and_bounce_emails( $error ) {
	$data = (array) $error->get_error_data();

	if ( ! isset_not_empty( $data, 'orig_error_data' ) ) {
		return;
	}

	$code = $data['orig_error_code'];
	$data = $data['orig_error_data'];

	if ( $code === 'invalid_recipients' ) {

		/* handle bounces */
		$bounces = isset_not_empty( $data, 'bounces' ) ? $data['bounces'] : [];

		if ( ! empty( $bounces ) ) {
			foreach ( $bounces as $email ) {
				if ( $contact = get_contactdata( $email ) ) {
					$contact->change_marketing_preference( Preferences::HARD_BOUNCE );
				}
			}

		}

		$complaints = isset_not_empty( $data, 'complaints' ) ? $data['complaints'] : [];

		if ( ! empty( $complaints ) ) {
			foreach ( $complaints as $email ) {
				if ( $contact = get_contactdata( $email ) ) {
					$contact->change_marketing_preference( Preferences::COMPLAINED );
				}
			}
		}
	}
}

add_action( 'wp_mail_failed', __NAMESPACE__ . '\listen_for_complaint_and_bounce_emails' );

/**
 * Return the FULL URI from wp_get_referer for string comparisons
 *
 * @return string
 */
function wpgh_get_referer() {
	// phpcs:disable WordPress.Security.NonceVerification -- nonce verification happens upstream, this is just a helper function
	if ( ! isset( $_REQUEST['_wp_http_referer'] ) ) {
		return wp_get_referer();
	}

	$host    = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? get_hostname() ) );
	$referer = sanitize_text_field( wp_unslash( $_REQUEST['_wp_http_referer'] ) );

	return ( is_ssl() ? "https" : "http" ) . "://$host" . $referer;
	//phpcs:enable WordPress.Security.NonceVerification
}

/**
 * Recount the contacts per tag...
 *
 * @deprecated 3.2 no replacement
 */
function recount_tag_contacts_count() {
	_deprecated_function( 'recount_tag_contacts_count', '3.2.3' );
}

/**
 * Create a contact quickly from a user account.
 *
 * @param $user      \WP_User|int
 * @param $sync_meta bool whether to copy the meta data over.
 *
 * @return Contact|false|WP_Error the new contact, false on failure, or WP_Error on error
 */
function create_contact_from_user( $user = false, $sync_meta = false ) {

	if ( is_int( $user ) ) {
		$user = get_userdata( $user );
	} else if ( $user === false ) {
		$user = wp_get_current_user();
	}

	if ( ! is_a( $user, '\WP_User' ) ) {
		return false;
	}

	$contact = get_contactdata( $user->ID, true );

	// a contact that was already the user's, as opposed to one that only has the same email address
	$adopted = false;

	// If not available by user ID try by email
	if ( ! is_a_contact( $contact ) ) {

		$contact = get_contactdata( $user->user_email );

		/**
		 * Whether a contact that already has the new user's email address becomes that user's contact.
		 *
		 * WordPress doesn't know the email address of a user is theirs, since a registration can set the password
		 * without confirming it, and a user can change their own address through the REST API. A site like that can
		 * return false so that a visitor can't take over the record of whoever has the address they typed.
		 *
		 * @param bool     $adopt
		 * @param \WP_User $user
		 * @param Contact  $contact
		 */
		if ( is_a_contact( $contact ) ) {

			// no contact for this user, and nothing is done to one that isn't theirs
			if ( ! apply_filters( 'groundhogg/create_contact_from_user/adopt_existing_contact', true, $user, $contact ) ) {
				return false;
			}

			// it is another user's, who still exists
			if ( $contact->get_user_id() && $contact->get_user_id() !== $user->ID && get_userdata( $contact->get_user_id() ) ) {
				return false;
			}

			$adopted = true;
		}
	}

	if ( is_a_contact( $contact ) && $adopted ) {

		// The contact has a history that the user didn't write, so it keeps what it says about the person. What the user
		// has is filled in where the contact has nothing.
		$args = [ 'user_id' => $user->ID ];

		if ( ! $contact->get_first_name() ) {
			$args['first_name'] = $user->first_name ?: $user->display_name;
		}

		if ( ! $contact->get_last_name() ) {
			$args['last_name'] = $user->last_name;
		}

		$contact->update( $args );

	} else if ( is_a_contact( $contact ) ) {

		/**
		 * Setup the initial args..
		 */
		$args = array(
			'first_name' => $user->first_name,
			'last_name'  => $user->last_name,
			'email'      => $user->user_email,
			'user_id'    => $user->ID,
		);

		if ( empty( $args['first_name'] ) ) {
			$args['first_name'] = $user->display_name;
		}

		$contact->update( $args );

	} else {

		/**
		 * Setup the initial args..
		 */
		$args = array(
			'first_name'   => $user->first_name,
			'last_name'    => $user->last_name,
			'email'        => $user->user_email,
			'user_id'      => $user->ID,
			'optin_status' => Preferences::UNCONFIRMED
		);

		if ( empty( $args['first_name'] ) ) {
			$args['first_name'] = $user->display_name;
		}

		$contact = new Contact();

		$id = $contact->create( $args );

		if ( ! $id ) {
			return new \WP_Error( 'db_error', __( 'Could not create contact.', 'groundhogg' ) );
		}
	}

	// Save the login
	$contact->update_meta( 'user_login', $user->user_login );

	if ( $sync_meta ) {

		$user_meta = get_user_meta( $user->ID );

		// Note: $values will be an array as single is false
		foreach ( $user_meta as $key => $values ) {

			// Don't sync some keys
			if ( User_Syncing::is_meta_ignored( $key ) ) {
				continue;
			}

			// a contact that was adopted keeps what it already has
			if ( $adopted && $contact->get_meta( $key ) ) {
				continue;
			}

			$contact->update_meta( $key, array_shift( $values ) );
		}

	}

	// Update the locale of the contact, unless an adopted contact already has one
	if ( ! $adopted || ! $contact->get_meta( 'locale' ) ) {
		$contact->set_locale( $user->locale );
	}

	/**
	 * Runs after the contact is created from the create user function
	 *
	 * @param $contact Contact
	 * @param $user    \WP_User
	 */
	do_action( 'groundhogg/create_contact_from_user', $contact, $user );

	return $contact;
}

/**
 * Create a user from a contact
 *
 * @param        $contact       Contact
 * @param string $role          string
 * @param string $notifications string|bool
 *
 * @return int|false
 */
function create_user_from_contact( $contact, $role = 'subscriber', $notifications = 'both' ) {
	// Remove this action to avoid looping when creating a the user
	remove_action( 'user_register', __NAMESPACE__ . '\convert_user_to_contact_when_user_registered' );

	// Filter all the user args
	$new_user_args = apply_filters( 'groundhogg/create_user_from_contact/new_user_args', [
		'user_pass'     => wp_generate_password(),
		'user_email'    => $contact->get_email(),
		// Filter the user login
		'user_login'    => apply_filters( 'groundhogg/create_user_from_contact/user_login', $contact->get_email(), $contact ),
		'user_nicename' => $contact->get_full_name(),
		'display_name'  => $contact->get_full_name(),
		'first_name'    => $contact->get_first_name(),
		'last_name'     => $contact->get_last_name(),
		'role'          => $role,
		'locale'        => $contact->get_locale()
	], $contact );

	$user_id = wp_insert_user( $new_user_args );

	// May need this action, restore it.
	add_action( 'user_register', __NAMESPACE__ . '\convert_user_to_contact_when_user_registered' );

	// an existing user with the same email or login makes it an error, which is no user to link the contact to
	if ( ! $user_id || is_wp_error( $user_id ) ) {
		return false;
	}

	if ( $notifications ) {
		wp_send_new_user_notifications( $user_id, $notifications );
	}

	$contact->update( [ 'user_id' => $user_id ] );

	/**
	 * Runs after a user is successfully registered.
	 *
	 * @param $user_id int
	 * @param $contact Contact
	 */
	do_action( 'groundhogg/create_user_from_contact', $user_id, $contact );

	return $user_id;
}

/**
 * Provides a global hook not requiring the benchmark anymore.
 *
 * @param $userId int the Id of the user
 */
function convert_user_to_contact_when_user_registered( $userId ) {

	$user = get_userdata( $userId );

	if ( ! $user || is_wp_error( $user ) ) {
		return;
	}

	/**
	 * Whether the new user should be automatically converted to a contact or not
	 *
	 * @param $should  bool
	 * @param $user_id int
	 * @param $user    \WP_User
	 *
	 * @return bool
	 */
	if ( ! apply_filters( 'groundhogg/should_convert_user_to_contact_when_user_registered', ! is_option_enabled( 'gh_disable_user_sync' ), $userId, $user ) ) {
		return;
	}

	$contact = create_contact_from_user( $user, is_option_enabled( 'gh_sync_user_meta' ) );

	if ( ! $contact || is_wp_error( $contact ) ) {
		return;
	}

	// Do not run when in admin or QUEUE is processing
	if ( ! is_admin() && ! Event_Queue::is_processing() ) {

		/* register front end which is technically an optin */
		after_form_submit_handler( $contact );
	}

	/**
	 * Provide hook for the Account Created benchmark and other functionality
	 *
	 * @param $user    \WP_User
	 * @param $contact Contact
	 */
	do_action( 'groundhogg/contact_created_from_user', $user, $contact );
}

/**
 * Used for blocks...
 *
 * @return array
 */
function get_form_list() {

	$forms = get_db( 'steps' )->query( [
		'step_type'   => [ 'form_fill', 'web_form' ],
		'step_status' => [ '!=', 'archived' ],
	] );

	$form_options = array();

	foreach ( $forms as $form ) {
		$step = new Step( $form->ID );
		if ( $step->is_active() ) {
			$form_options[ $form->ID ] = $step->get_meta( 'form_name' ) ?: $step->get_step_title();
		}
	}

	return $form_options;
}


/**
 * Schedule a 1 off email notification
 *
 * @param int|Email          $email_id            the ID of the email to send
 * @param int|string|Contact $contact_id_or_email the ID of the contact to send to
 * @param int                $time                time time to send at, defaults to time()
 * @param array              $args                event args, made available to replacement codes via get_event_arg() while the event runs
 *
 * @return bool whether the scheduling was successful.
 */
function send_email_notification( $email_id, $contact_id_or_email, $time = 0, array $args = [] ) {

	$contact = is_a_contact( $contact_id_or_email ) ? $contact_id_or_email : get_contactdata( $contact_id_or_email );
	$email   = is_numeric( $email_id ) ? new Email( $email_id ) : $email_id;

	if ( ! $contact || ! $email ) {
		return false;
	}

	$time = $time ? ( is_string( $time ) ? strtotime( $time ) : $time ) : time();

	$event = [
		'time'       => $time,
		'funnel_id'  => 0,
		'step_id'    => $email->get_id(),
		'email_id'   => $email->get_id(),
		'contact_id' => $contact->get_id(),
		'event_type' => Event::EMAIL_NOTIFICATION,
		'priority'   => 5,
		'status'     => Event::WAITING,
	];

	if ( ! empty( $args ) ) {
		$event['args'] = $args;
	}

	if ( enqueue_event( $event ) ) {
		return true;
	}

	return false;
}


/**
 * Parse the headers and return things like from/to etc...
 *
 * @param $headers string|string[]
 *
 * @return array|false
 */
function parse_email_headers( $headers ) {
	$headers = is_array( $headers ) ? implode( PHP_EOL, $headers ) : $headers;
	if ( ! is_string( $headers ) ) {
		return false;
	}

	$parsed = imap_rfc822_parse_headers( $headers );

	if ( ! $parsed ) {
		return false;
	}

	$map = [];

	if ( $parsed->sender && ! is_array( $parsed->sender ) ) {
		$map['sender'] = sprintf( '%s@%s', $parsed->sender->mailbox, $parsed->sender->host );
		$map['from']   = $parsed->sender->personal;
	} else if ( is_array( $parsed->sender ) ) {
		$map['sender'] = sprintf( '%s@%s', $parsed->sender[0]->mailbox, $parsed->sender[0]->host );
		$map['from']   = $parsed->sender[0]->personal;
	}

	return $map;
}

/**
 * AWS Doesn't like special chars in the from name so we'll strip them out here.
 *
 * @param $name
 *
 * @return string
 */
function sanitize_from_name( $name ) {
	return sanitize_text_field( preg_replace( '/[^A-z0-9 ]/', '', $name ) );
}

/**
 * This function is for use by any form or eccom extensions which is essentially a copy of the PROCESS method in the submission handler.
 *
 * @param $contact        Contact
 * @param $submission_id  int|false the Submission record created for this fill, if the caller
 *                        has one — passed through to Tracking::form_filled() so an unverified
 *                        session (an existing contact matched by unverified email) can be scoped
 *                        to just its own submitted data. Callers with no Submission on hand (e.g.
 *                        3rd-party form integrations) can omit it; the session then defaults to
 *                        the safe/blocked state for the same code paths.
 */
function after_form_submit_handler( &$contact, $submission_id = false ) {

	if ( ! is_a_contact( $contact ) ) {
		return;
	}

	// If they re-opt-in we consider them unconfirmed
	if ( ! $contact->is_marketable() ) {

		// Opt-in status is already unconfirmed
		if ( $contact->optin_status_is( Preferences::UNCONFIRMED ) ) {
			// this will take care of double opt-in requirements
			$contact->reset_date_optin_status_changed();
		} else {
			$contact->change_marketing_preference( Preferences::UNCONFIRMED );
		}
	}

	/**
	 * Helper function.
	 *
	 * @param $contact       Contact
	 * @param $submission_id int|false
	 */
	do_action( 'groundhogg/after_form_submit', $contact, $submission_id );
}

add_action( 'groundhogg/after_form_submit', __NAMESPACE__ . '\extrapolate_location_after_signup', 9 );

// If we are able to extrapolate the location, we can fix the mobile number if provided
add_action( 'groundhogg/after_form_submit', __NAMESPACE__ . '\maybe_validate_and_update_mobile_number', 9 );

/**
 * Get the location of a contact record when they signup
 *
 * @param $contact Contact
 */
function extrapolate_location_after_signup( $contact ) {
	// Update their location based on the current IP address.
	if ( $contact->update_meta( 'ip_address', utils()->location->get_real_ip() ) ) {
		$contact->extrapolate_location();
	}
}

add_action( 'groundhogg/after_form_submit', __NAMESPACE__ . '\save_source_page_after_signup', 9 );

/**
 * Save the source page if one is not set already
 *
 * @param $contact Contact
 */
function save_source_page_after_signup( $contact ) {
	if ( ! $contact->get_meta( 'source_page' ) ) {
		$contact->update_meta( 'source_page', wpgh_get_referer() );
	}
}

add_action( 'groundhogg/after_form_submit', __NAMESPACE__ . '\save_lead_source_after_signup', 9 );

/**
 * Save the source page if one is not set already
 *
 * @param $contact Contact
 */
function set_utm_parameters( $contact ) {

	$utm = get_cookie( Tracking::UTM_COOKIE );

	if ( ! $utm || ! is_string( $utm ) ) {
		return;
	}

	// used once, so a later form submit can't write these over newer values from an email click
	delete_cookie( Tracking::UTM_COOKIE );

	// WordPress slashes $_COOKIE, which breaks the JSON
	$utm = json_decode( wp_unslash( $utm ), true );

	if ( empty( $utm ) || ! is_array( $utm ) ) {
		return;
	}

	// The visitor can write the cookie, so only the UTM fields are taken from it
	$utm = array_intersect_key( $utm, array_flip( Tracking::UTM_KEYS ) );

	// If there is a contact, update their UTM stats to the one provided by the campaign
	foreach ( $utm as $utm_var => $utm_val ) {
		if ( is_scalar( $utm_val ) && '' !== (string) $utm_val ) {
			$contact->update_meta(
				$utm_var,
				sanitize_text_field( $utm_val )
			);
		}
	}
}

add_action( 'groundhogg/after_form_submit', __NAMESPACE__ . '\set_utm_parameters', 9 );

/**
 * Save the leadsource if one is not set already
 *
 * @param $contact Contact
 */
function save_lead_source_after_signup( $contact ) {
	if ( ! $contact->get_meta( 'lead_source' ) ) {
		$contact->update_meta( 'lead_source', tracking()->get_leadsource() );
	}
}

add_action( 'groundhogg/after_form_submit', __NAMESPACE__ . '\track_page_visits_after_signup', 9 );

/**
 * Track any non-tracked page visits for a contact record when they first sign up
 *
 * Do not use to track page visits manually, use track_page_visit instead
 *
 * @param $contact Contact
 */
function track_page_visits_after_signup( $contact ) {

	// Track any non logged page visits for the new contact
	$pages_visited = get_cookie( Tracking::PAGE_VISITS_COOKIE );

	if ( empty( $pages_visited ) ) {
		return;
	}

	$pages_visited = json_decode( stripslashes( $pages_visited ), true );

	if ( empty( $pages_visited ) ) {
		return;
	}

	foreach ( $pages_visited as $visit ) {

		$url = get_array_var( $visit, 0 );

		if ( empty( $url ) ) {
			continue;
		}

		$times = get_array_var( $visit, 1 );

		foreach ( $times as $time ) {

			// was already tracked
			if ( $time[1] ) {
				continue;
			}

			track_page_visit( $url, $contact, [
				'timestamp'  => absint( $time[0] ),
				'ip_address' => get_current_ip_address(),
				'user_agent' => get_current_user_agent_id()
			] );
		}
	}


	// Delete the cookie and clear the results.
	delete_cookie( Tracking::PAGE_VISITS_COOKIE );
}

/**
 * Whether the given email address has the same hostname as the current site.
 *
 * @param $email
 *
 * @return bool
 */
function email_is_same_domain( $email ) {
	$email_domain = substr( $email, strrpos( $email, '@' ) + 1 );
	$site_domain  = home_url();
	$is_same      = strpos( $site_domain, $email_domain ) !== false;

	return apply_filters( 'groundhogg/email_is_same_domain', $is_same, $email, $site_domain );
}

/**
 * Send event failure notification.
 *
 * @depreacted 3.7.3.5
 * @see        Cleanup_Actions::notify_of_failed_events()
 *
 * @return void
 */
function send_event_failure_notification() {
	_deprecated_function( __FUNCTION__, '3.7.3.5' );
}

/**
 * Split a name into first and last.
 *
 * @param $name
 *
 * @return array
 */
function split_name( $name ) {

	if ( is_array( $name ) ) {
		$name = implode( ' ', $name );
	}

	// the last word is the last name, everything before it is the first name
	$parts      = preg_split( '/\s+/', trim( (string) $name ), - 1, PREG_SPLIT_NO_EMPTY );
	$last_name  = count( $parts ) > 1 ? array_pop( $parts ) : '';
	$first_name = implode( ' ', $parts );

	return array( $first_name, $last_name );
}

/**
 * Guess a person's name from an email address.
 *
 * Uses the local part (before the @) and splits it on common separators
 * (. _ - +) to produce a capitalized name. If there is no separator the
 * local part is returned unchanged.
 *
 * e.g. john.doe@example.com  => "John Doe"
 *      mynamelast@example.com => "mynamelast"
 *
 * @param string $email
 *
 * @return string
 */
function guess_name_from_email( $email ) {

	$email = trim( $email );

	// Grab the local part before the @
	$local = strpos( $email, '@' ) !== false ? substr( $email, 0, strpos( $email, '@' ) ) : $email;

	// Drop anything after a + (sub-addressing) and trailing digits
	$local = preg_replace( '/\+.*$/', '', $local );
	$local = preg_replace( '/\d+$/', '', $local );

	// No separator, return the local part as-is
	if ( ! preg_match( '/[._\-]/', $local ) ) {
		return $local;
	}

	$parts = preg_split( '/[._\-]+/', $local, - 1, PREG_SPLIT_NO_EMPTY );
	$parts = array_map( function ( $part ) {
		return function_exists( 'mb_convert_case' ) ? mb_convert_case( $part, MB_CASE_TITLE, 'UTF-8' ) : ucfirst( $part );
	}, $parts );

	return implode( ' ', $parts );
}

/**
 * Split on the last n occurrences of a delimiter
 *
 * @param $string
 * @param $delimiter
 *
 * @return array
 */
function split_last( $string, $delimiter, $n = 1 ) {
	// Initialize an array to store positions of the last N occurrences
	$positions = array();
	$offset    = 0;

	// Find the positions of the last N occurrences of the delimiter
	while ( $n > 0 ) {
		$pos = strrpos( $string, $delimiter, $offset );

		// If no more occurrences are found, break out of the loop
		if ( $pos === false ) {
			break;
		}

		// Store the position and update the offset to continue searching backwards
		$positions[] = $pos;
		$offset      = $pos - strlen( $string ) - 1;
		$n --;
	}

	// If we found fewer than N delimiters, return the whole string as a single part
	if ( count( $positions ) === 0 ) {
		return array( $string );
	}

	// Split the string based on the found positions
	$parts = array();
	$start = 0;

	// Iterate over the positions in reverse order to build parts from left to right
	foreach ( array_reverse( $positions ) as $pos ) {
		$parts[] = substr( $string, $start, $pos - $start );
		$start   = $pos + strlen( $delimiter );
	}

	// Add the remaining part after the last delimiter
	$parts[] = substr( $string, $start );

	return $parts;
}

/**
 * Detect the CSV delimiter of a CSV file.
 *
 * @param $file_path
 *
 * @return string
 */
function get_csv_delimiter( $file_path ) {

	$handle = fopen( $file_path, 'r' );

	if ( ! $handle ) {
		return ',';
	}

	$delimiters = [ "\t", ";", "|", "," ];
	$data_1     = [];
	$data_2     = [];
	$delimiter  = $delimiters[0];

	foreach ( $delimiters as $d ) {
		$data_1 = fgetcsv( $handle, 4096, $d, '"', '\\' );

		// an empty file
		if ( ! is_array( $data_1 ) ) {
			break;
		}

		if ( count( $data_1 ) > count( $data_2 ) ) {
			$delimiter = $d;
			$data_2    = $data_1;
		}

		rewind( $handle );
	}

	fclose( $handle );

	return $delimiter;

}

/**
 * Return the number of rows in a CSV file
 *
 * @param $file_path
 *
 * @return int
 */
function count_csv_rows( $file_path ) {

	if ( ! file_exists( $file_path ) ) {
		return 0;
	}

	$delimiter = get_csv_delimiter( $file_path ) ?: ',';
	$file      = new \SplFileObject( $file_path, 'r' );

	$rows = 0;

	// Count records, not lines: a quoted cell can hold line breaks
	while ( ! $file->eof() ) {
		if ( ! is_blank_csv_row( $file->fgetcsv( $delimiter, '"', '\\' ) ) ) {
			$rows ++;
		}
	}

	$file = null;

	return max( 0, $rows - 1 ); // -1 to account for the header row
}

/**
 * Whether a row read by fgetcsv() is empty, i.e. a blank line or the end of the file
 *
 * @param mixed $row
 *
 * @return bool
 */
function is_blank_csv_row( $row ) {
	return ! is_array( $row ) || $row === [ null ] || $row === [ '' ];
}

/**
 * Tidy a CSV's header row: drop the byte order mark Excel puts at the start of a "CSV UTF-8" file and trim each label
 *
 * @param mixed $headers the first row, from fgetcsv()
 *
 * @return array
 */
function clean_csv_headers( $headers ) {

	if ( ! is_array( $headers ) ) {
		return [];
	}

	if ( isset( $headers[0] ) && is_string( $headers[0] ) && strpos( $headers[0], "\xEF\xBB\xBF" ) === 0 ) {
		$headers[0] = substr( $headers[0], 3 );
	}

	return array_map( function ( $header ) {
		return trim( (string) $header );
	}, $headers );
}

/**
 * Get a list of items from a file path, if file does not exist of there are no items return an empty array.
 *
 * @param string $file_path   path to the CSV file
 * @param int    $rows        the number of rows to retrieve, a negative number will mean all rows
 * @param int    $offset      the offset to start
 * @param string $delimiter   the file delimiter, if false it will guess
 * @param bool   $associative whether to return the results as an associative array or regular array
 *
 * @return array
 */
function get_items_from_csv( string $file_path = '', int $rows = 0, int $offset = 0, string $delimiter = '', bool $associative = true ): array {

	if ( ! file_exists( $file_path ) ) {
		return [];
	}

	// If a delimiter is not provided, make a guess.
	if ( ! $delimiter ) {
		$delimiter = get_csv_delimiter( $file_path ) ?: ',';
	}

	$data = array();

	$file = new \SplFileObject( $file_path, 'r' );

	// Headers are always the first row
	$header       = clean_csv_headers( $file->fgetcsv( $delimiter, '"', '\\' ) );
	$header_count = count( $header );

	if ( ! $header_count ) {
		return [];
	}

	// Get all rows
	if ( ! $rows ) {
		$rows = 999999999;
	}

	// Advance the file pointer a record at a time, a quoted cell can hold line breaks
	while ( ! $file->eof() && $offset > 0 ) {
		if ( ! is_blank_csv_row( $file->fgetcsv( $delimiter, '"', '\\' ) ) ) {
			$offset --;
		}
	}

	while ( ! $file->eof() && count( $data ) < $rows ) {

		$row = $file->fgetcsv( $delimiter, '"', '\\' );

		if ( is_blank_csv_row( $row ) ) {
			continue;
		}

		if ( $associative ) {
			if ( count( $row ) > $header_count ) {

				$row = array_slice( $row, 0, $header_count );
			} else if ( count( $row ) < $header_count ) {

				$row = array_pad( $row, $header_count, '' );
			}

			$data[] = array_combine( $header, $row );
		} else {
			$data[] = $row;
		}
	}

	$file = null;

	return $data;
}

/**
 * Get the pretty name for the header in the export file
 *
 * @param string $header
 * @param string $type
 *
 * @return mixed|string
 */
function export_header_pretty_name( $header = '', $type = 'basic' ) {
	static $keys;

	if ( empty( $keys ) ) {
		$keys = get_exportable_fields();
	}

	$key = $header;

	if ( $type === 'pretty' ) {

		if ( isset_not_empty( $keys, $header ) ) {
			return $keys[ $header ];
		}

		$header = key_to_words( $header );
	}

	return apply_filters( 'groundhogg/export_header_name', $header, $key, $type );
}

/**
 * Get a list of mappable fields as well as extra fields
 *
 * @param array $extra
 *
 * @return array
 */
function get_exportable_fields( $extra = [] ) {

	$defaults = [
		'ID'                        => __( 'Contact ID', 'groundhogg' ),
		'full_name'                 => __( 'Full Name', 'groundhogg' ),
		'first_name'                => __( 'First Name', 'groundhogg' ),
		'last_name'                 => __( 'Last Name', 'groundhogg' ),
		'email'                     => __( 'Email Address', 'groundhogg' ),
		'optin_status'              => __( 'Opt-in Status', 'groundhogg' ),
		'user_id'                   => __( 'User Id', 'groundhogg' ),
		'owner_id'                  => __( 'Owner Id', 'groundhogg' ),
		'date_created'              => __( 'Date Created', 'groundhogg' ),
		'date_optin_status_changed' => __( 'Date Opt-in Status Changed', 'groundhogg' ),
		'birthday'                  => __( 'Birthday', 'groundhogg' ),
		'mobile_phone'              => __( 'Mobile Phone Number', 'groundhogg' ),
		'primary_phone'             => __( 'Primary Phone Number', 'groundhogg' ),
		'primary_phone_extension'   => __( 'Primary Phone Number Extension', 'groundhogg' ),
		'street_address_1'          => __( 'Street Address 1', 'groundhogg' ),
		'street_address_2'          => __( 'Street Address 2', 'groundhogg' ),
		'city'                      => __( 'City', 'groundhogg' ),
		'postal_zip'                => __( 'Postal/Zip', 'groundhogg' ),
		'region'                    => __( 'Province/State/Region', 'groundhogg' ),
		'country'                   => __( 'Country', 'groundhogg' ),

//		'company_name'              => __( 'Company Name', 'groundhogg' ),
//		'company_address'           => __( 'Full Company Address', 'groundhogg' ),
//		'company_phone'             => __( 'Company Phone Number', 'groundhogg' ),
//		'company_phone_extension'   => __( 'Company Phone Number Extension', 'groundhogg' ),
//		'job_title'                 => __( 'Job Title', 'groundhogg' ),

		'time_zone'              => __( 'Time Zone', 'groundhogg' ),
		'ip_address'             => __( 'IP Address', 'groundhogg' ),
		'lead_source'            => __( 'Lead Source', 'groundhogg' ),
		'source_page'            => __( 'Signup Page', 'groundhogg' ),
		'terms_agreement'        => __( 'Terms Agreement', 'groundhogg' ),
		'gdpr_consent'           => __( 'Data Processing Consent', 'groundhogg' ),
		'gdpr_consent_date'      => __( 'Data Processing Consent Data', 'groundhogg' ),
		'marketing_consent'      => __( 'Marketing Consent', 'groundhogg' ),
		'marketing_consent_date' => __( 'Marketing Consent Date', 'groundhogg' ),
		'notes'                  => __( 'Notes', 'groundhogg' ),
		'tags'                   => __( 'Tags', 'groundhogg' ),
		'utm_campaign'           => __( 'UTM Campaign', 'groundhogg' ),
		'utm_content'            => __( 'UTM Content', 'groundhogg' ),
		'utm_medium'             => __( 'UTM Medium', 'groundhogg' ),
		'utm_term'               => __( 'UTM Term', 'groundhogg' ),
		'utm_source'             => __( 'UTM Source', 'groundhogg' ),
		'unsub_date'             => __( 'Unsubscribe Date', 'groundhogg' ),
		'unsub_reason'           => __( 'Unsubscribe Reason', 'groundhogg' ),
		'unsub_feedback'         => __( 'Unsubscribe Feedback', 'groundhogg' ),
	];

	$fields = array_merge( $defaults, $extra );

	return apply_filters( 'groundhogg/exportable_fields', $fields );

}

/**
 * Nicely displays a variable
 *
 * @param $var
 * @param $echo
 *
 * @return mixed
 */
function display_var( $var, $echo = false ) {

	switch ( gettype( $var ) ) {
		case 'string':
			break;
		case 'integer':
			$var = _nf( $var );
			break;
		case 'boolean':
			$var = $var ? __( 'Yes', 'groundhogg' ) : __( 'No', 'groundhogg' );
			break;
		case 'array':
			$var = multi_implode( ', ', array_map( function ( $v ) {
				return display_var( $v );
			}, $var ) );
			break;
		case 'object':
			$var = display_var( get_object_vars( $var ) );
			break;
		case 'NULL':
		default:
			$var = '';
			break;
	}

	if ( $echo ) {
		echo esc_html( $var );
	}

	return $var;
}

/**
 * Export a field for the contact exporter
 *
 * @param Contact $contact
 * @param string  $field
 *
 * @return mixed
 */
function export_field( $contact, $field = '' ) {

	$return = '';

	switch ( $field ) {
		case 'full_name':
			$return = $contact->get_full_name();
			break;
		case 'notes':
			$return = wp_json_encode( $contact->get_notes() );
			break;
		case 'tags':
			$tags   = $contact->get_tags( true );
			$names  = array_map_to_method( $tags, 'get_name' );
			$return = implode( ',', $names );
			break;
		case 'unsub_date':
		case 'unsub_reason':
		case 'unsub_feedback':
			// not unsubscribed
			if ( ! $contact->optin_status_is( Preferences::UNSUBSCRIBED ) ) {
				break;
			}

			// get most recent activity
			$activity = new Activity( [
				'activity_type' => Activity::UNSUBSCRIBED,
				'contact_id'    => $contact->ID,
			] );

			// The activity does not exist
			if ( ! $activity->exists() ) {

				// Fallback
				if ( $field === 'unsub_date' ) {
					$return = $contact->date_optin_status_changed;
				}

				break;
			}

			switch ( $field ) {
				case 'unsub_date':
					$return = ( new DateTimeHelper( $activity->get_timestamp() ) )->ymdhis();
					break;
				case 'unsub_reason':
					$reason = $activity->get_meta( 'reason' );
					$return = get_array_var( get_unsub_reasons(), $reason, $reason );
					break;
				case 'unsub_feedback':
					$return = $activity->get_meta( 'feedback' );
					break;
			}

			break;
		default:

			$custom_field = Properties::instance()->get_field( $field );

			if ( $custom_field ) {
				$return = display_custom_field( $custom_field, $contact, false );
			} else if ( key_exists( $field, db()->contacts->get_columns() ) ) {
				$value  = $contact->$field;
				// numbers are exported as they are, display_var() would add a thousands separator to an ID
				$return = is_int( $value ) || is_float( $value ) ? (string) $value : display_var( $value );
			} else {
				// Read meta with get_meta(), a missing key is '' there but false as a property, which displays as "No"
				$return = display_var( $contact->get_meta( $field ) );
			}

			break;
	}

	/**
	 * Filter the exported data from a field in the contact record.
	 *
	 * @param $return  mixed
	 * @param $contact Contact
	 * @param $field   string
	 */
	return apply_filters( 'groundhogg/export_field', $return, $contact, $field );
}

/**
 * Get a list of mappable fields as well as extra fields
 *
 * @param array $extra
 *
 * @return array
 */
function get_mappable_fields( $extra = [] ) {

	$defaults = [
		__( 'Contact Info', 'groundhogg' )  => [
			'full_name'                 => __( 'Full Name', 'groundhogg' ),
			'first_name'                => __( 'First Name', 'groundhogg' ),
			'last_name'                 => __( 'Last Name', 'groundhogg' ),
			'email'                     => __( 'Email Address', 'groundhogg' ),
			'optin_status'              => __( 'Opt-in Status', 'groundhogg' ),
			'date_created'              => __( 'Date Created', 'groundhogg' ),
			'date_optin_status_changed' => __( 'Date Opt-in Status Changed', 'groundhogg' ),
			'birthday'                  => __( 'Birthday', 'groundhogg' ),
			'mobile_phone'              => __( 'Mobile Phone Number', 'groundhogg' ),
			'primary_phone'             => __( 'Primary Phone Number', 'groundhogg' ),
			'primary_phone_extension'   => __( 'Primary Phone Number Extension', 'groundhogg' ),
			'contact_id'                => __( 'Contact ID', 'groundhogg' ),
		],
		__( 'User', 'groundhogg' ) => [
			'user_id'    => __( 'User Id/Login', 'groundhogg' ),
			'user_email' => __( 'User Email', 'groundhogg' ),
		],
		__( 'Contact Owner', 'groundhogg' ) => [
			'owner_id'    => __( 'Owner Id/Login', 'groundhogg' ),
			'owner_email' => __( 'Owner Email', 'groundhogg' ),
		],
		__( 'CRM', 'groundhogg' )           => [
			'notes'     => __( 'Add To Notes', 'groundhogg' ),
			'tags'      => __( 'Apply Value as Tag', 'groundhogg' ),
			'meta'      => __( 'Add as Custom Meta', 'groundhogg' ),
			'copy_file' => __( 'Add as File', 'groundhogg' ),
		],
		__( 'Compliance', 'groundhogg' )    => [
			'terms_agreement'   => __( 'Terms Agreement', 'groundhogg' ),
			'gdpr_consent'      => __( 'Data Processing Consent', 'groundhogg' ),
			'marketing_consent' => __( 'Marketing Consent', 'groundhogg' ),
		],
		__( 'Address', 'groundhogg' )       => [
			'street_address_1' => __( 'Line 1', 'groundhogg' ),
			'street_address_2' => __( 'Line 2', 'groundhogg' ),
			'city'             => __( 'City', 'groundhogg' ),
			'postal_zip'       => __( 'Postal/Zip', 'groundhogg' ),
			'region'           => __( 'Province/State/Region', 'groundhogg' ),
			'country'          => __( 'Country', 'groundhogg' ),
			'time_zone'        => __( 'Time Zone', 'groundhogg' ),
			'ip_address'       => __( 'IP Address', 'groundhogg' ),
		],
		__( 'Tracking', 'groundhogg' )      => [
			'utm_campaign' => __( 'UTM Campaign', 'groundhogg' ),
			'utm_content'  => __( 'UTM Content', 'groundhogg' ),
			'utm_medium'   => __( 'UTM Medium', 'groundhogg' ),
			'utm_term'     => __( 'UTM Term', 'groundhogg' ),
			'utm_source'   => __( 'UTM Source', 'groundhogg' ),
			'lead_source'  => __( 'Lead Source', 'groundhogg' ),
			'source_page'  => __( 'Signup Page', 'groundhogg' ),
		],
	];

	$fields = array_merge( $defaults, $extra );

	return apply_filters( 'groundhogg/mappable_fields', $fields );
}

/**
 * Given an array that would be used for mapping fields, properly sanitize it
 *
 * @param $field_map
 *
 * @return array
 */
function sanitize_field_map( $field_map ) {

	// get mappable fields without the groups
	$mappable_fields = array_reduce( get_mappable_fields(), function ( $fields, $group ) {
		return array_merge( $fields, $group );
	}, [] );

	$new_map = [];

	foreach ( $field_map as $from => $to ) {

		// trying to map to a field that is not registered
		if ( ! key_exists( $to, $mappable_fields ) ) {
			continue;
		}

		$new_map[ sanitize_text_field( $from ) ] = $to;

	}

	return $new_map;
}

/**
 * Given a key, get the display name of that key
 *
 * @param string $key the key
 *
 * @return string
 */
function maybe_get_key_display_name( string $key ) {

	foreach ( get_mappable_fields() as $group ) {

		if ( isset( $group[ $key ] ) ) {
			return $group[ $key ];
		}
	}

	$field = Properties::instance()->get_field( $key );

	if ( $field ) {
		return $field['label'];
	}

	// return the key if not found
	return apply_filters( 'groundhogg/get_key_display_name', $key );
}

/**
 * If a string is provided, maybe map it to the appropriate boolean value
 *
 * @param $bool_or_string
 *
 * @return bool
 */
function maybe_string_to_bool( $bool_or_string ) {

	// bool already
	if ( is_bool( $bool_or_string ) ) {
		return $bool_or_string;
	}

	// not a string, check based on emptiness
	if ( ! is_string( $bool_or_string ) ) {
		return ! empty( $bool_or_string );
	}

	// empty string
	if ( empty( $bool_or_string ) ) {
		return false;
	}

	// lowercase it
	$string = strtolower( $bool_or_string );

	if ( in_array( $string, [ 'false', 'no' ] ) ) {
		return false;
	}

	return true;
}

/**
 * Update an existing contact with mapped data
 *
 * @throws \Exception
 *
 * @param $contact Contact|string|int
 * @param $fields  array
 * @param $map     array
 *
 * @return false|Contact
 */
function update_contact_with_map( $contact, array $fields, array $map = [], array $submission = [] ) {
	return generate_contact_with_map( $fields, $map, $submission, $contact );
}

/**
 * Generate a contact from given associative array and a field map.
 *
 * @throws \Exception
 *
 * @param  array       $fields     the raw data from the source
 * @param  array       $map        map of field_ids to contact keys
 * @param array        $submission settings for the submission
 * @param null|Contact $contact    an existing contact record to modify
 *
 * @return Contact|false
 */
function generate_contact_with_map( array $fields, array $map = [], array $submission = [], $contact = null ) {

	if ( empty( $map ) ) {
		$keys = array_keys( $fields );
		$map  = array_combine( $keys, $keys );
	}

	do_action_ref_array( 'groundhogg/generate_contact_with_map/before', [
		&$fields,
		&$map
	] );

	$data  = [];
	$meta  = [];
	$tags  = [];
	$notes = [];
	$files = [];
	$copy  = [];

	foreach ( $fields as $column => $value ) {

		// ignore if we are not mapping it.
		if ( ! key_exists( $column, $map ) ) {
			continue;
		}

		$value = wp_unslash( $value );

		$field = $map[ $column ];

		switch ( $field ) {
			default:

				/**
				 * Default filter for unknown contact fields
				 *
				 * @param $field  string the field in question
				 * @param $value  mixed the value to store
				 * @param &$data  array general contact information
				 * @param &$meta  array list of contact data
				 * @param &$tags  array list of tags to add to the contact
				 * @param &$notes array add notes to the contact
				 * @param &$files array files to upload to the contact record
				 */
				do_action_ref_array( 'groundhogg/generate_contact_with_map/default', [
					$field,
					$value,
					&$data,
					&$meta,
					&$tags,
					&$notes,
					&$files
				] );

				break;
			case 'contact_id':
				$data[ $field ] = absint( $value );
				break;
			case 'full_name':
				$parts              = split_name( $value );
				$data['first_name'] = sanitize_text_field( $parts[0] );
				$data['last_name']  = sanitize_text_field( $parts[1] );
				break;
			case 'first_name':
			case 'last_name':
				$data[ $field ] = sanitize_text_field( $value );
				break;
			case 'email':
				$data[ $field ] = sanitize_email( $value );
				break;
			case 'date_created':
			case 'date_optin_status_changed':

				try {
					$dateTime       = new DateTimeHelper( $value );
					$data[ $field ] = $dateTime->ymdhis();
				} catch ( \Exception $exception ) {
				}

				break;
			case 'optin_status':

				// Will default to unconfirmed
				if ( ! is_numeric( $value ) ) {
					$value = Preferences::string_to_preference( $value );
				}

				$data[ $field ] = absint( $value );
				break;
			case 'user_email':
			case 'owner_email':

				if ( ! is_email( $value ) ) {
					break;
				}

				$user = get_user_by( 'email', $value );

				// Make sure User exists
				if ( ! $user ) {
					break;
				}

				$swap = [
					'user_email'  => 'user_id',
					'owner_email' => 'owner_id'
				];

				// Check the mapped owner can actually own contacts.
				if ( $field !== 'owner_email' || user_can( $user, 'edit_contacts' ) ) {
					$data[ $swap[ $field ] ] = $user->ID;
				}

				break;
			case 'user_id':
			case 'owner_id':

				if ( is_email( $value ) ) {
					// Email Passed
					$by = 'email';
				} else if ( is_string( $value ) && ! is_numeric( $value ) ) {
					// Username passed
					$by = 'login';
				} else {
					// ID Passed
					$by    = 'id';
					$value = absint( $value );
				}

				$user = get_user_by( $by, $value );

				// Make sure User exists
				if ( $user ) {
					// Check the mapped owner can actually own contacts.
					if ( $field !== 'owner_id' || user_can( $user, 'edit_contacts' ) ) {
						$data[ $field ] = $user->ID;
					}
				}

				break;
			case 'mobile_phone':
			case 'primary_phone':
			case 'primary_phone_extension':
			case 'company_phone':
			case 'company_phone_extension':
			case 'street_address_1' :
			case 'street_address_2':
			case 'city':
			case 'postal_zip':
			case 'region':
			case 'company_name':
			case 'company_address':
			case 'job_title':
			case 'lead_source':
			case 'source_page':
			case 'utm_campaign':
			case 'utm_medium':
			case 'utm_content':
			case 'utm_term':
			case 'utm_source':
				$meta[ $field ] = sanitize_text_field( $value );
				break;
			// Only checks whether value is not empty.
			case 'terms_agreement':
			case 'gdpr_consent':
			case 'marketing_consent':
				$data[ $field ] = maybe_string_to_bool( $value );
				break;
			case 'country':
				if ( strlen( $value ) !== 2 ) {
					$countries = utils()->location->get_countries_list();
					$code      = array_search( $value, $countries );
					if ( $code ) {
						$value = $code;
					}
				}
				$meta[ $field ] = $value;
				break;
			case 'tags':
				$new_tags = array_trim( maybe_explode( $value ) );
				$tags     = array_merge( $tags, array_values( $new_tags ) );
				break;
			case 'meta':
				$key          = get_key_from_column_label( $column );
				$meta[ $key ] = sanitize_object_meta( $value, $key, 'contact' );
				break;
			case 'files':

				// Get from $_FILES. The value itself is request data, so a path in it is never used.
				// phpcs:disable WordPress.Security.NonceVerification -- handled upstream
				if ( isset_not_empty( $_FILES, $column ) ) {
					$files[ $column ] = wp_unslash( get_array_var( $_FILES, $column ) );
				}
				// phpcs:enable WordPress.Security.NonceVerification
				break;

			case 'copy_file':
				// URLs only, the value comes from a CSV, REST request or webhook and can't be trusted to name a file on this server
				if ( is_copyable_url( $value ) ) {
					$copy[] = $value;
					break;
				}
				// Maybe multiple files?
				if ( is_array( $value ) ) {
					foreach ( $value as $string ) {
						if ( is_copyable_url( $string ) ) {
							$copy[] = $string;
						}
					}
				}
				break;
			case 'notes':

				if ( is_array( $value ) ) {
					$notes = array_merge( $notes, $value );
					break;
				}

				if ( $json = json_decode( $value, true ) ) {
					$notes = array_merge( $notes, $json );
				} else {
					$notes[] = sanitize_textarea_field( $value );
				}

				break;
			case 'time_zone':
				$zones = utils()->location->get_time_zones();
				// valid timezone
				if ( key_exists( $value, $zones ) ) {
					$meta[ $field ] = $value;
				}
				break;
			case 'ip_address':
				$ip = filter_var( $value, FILTER_VALIDATE_IP );
				if ( $ip ) {
					$meta[ $field ] = $ip;
				}
				break;
			case 'birthday':

				if ( empty( $value ) ) {
					$meta['birthday'] = '';
					break;
				}

				if ( is_string( $value ) ) {
					$meta['birthday'] = Ymd( strtotime( $value ) );
					break;
				}

				if ( is_array( $value ) ) {
					$year  = absint( $value['year'] );
					$month = absint( $value['month'] );
					$day   = absint( $value['day'] );

					// not a complete birthday?
					if ( ! $year || ! $month || ! $day ) {
						break;
					}

					$meta['birthday'] = Ymd(
						mktime( 0, 0, 0, $month, $day, $year )
					);
				}

				break;
		}
	}

	// try and fetch an existing contact record
	$contact = $contact ? get_contactdata( $contact ) : null;

	/**
	 * Last chance to modify args, tags, meta, and other data before generating a contact record
	 *
	 * @param $contact Contact|null|false an existing contact record, if available
	 * @param &$data   array general contact information
	 * @param &$meta   array list of contact data
	 * @param &$tags   array list of tags to add to the contact
	 * @param &$notes  array add notes to the contact
	 * @param &$files  array files to upload to the contact record
	 */
	do_action_ref_array( 'groundhogg/generate_contact_with_map/args', [
		$contact,
		&$data,
		&$meta,
		&$tags,
		&$notes,
		&$files,
	] );

	$is_new = false;

	// one does not exist yet
	if ( ! is_a_contact( $contact ) ) {

		// an email was provided
		if ( isset_not_empty( $data, 'email' ) ) {

			// Get given email
			if ( ! is_email( $data['email'] ) ) {
				return false;
			}

			// Either get an existing contact with this email or created a new one
			$contact = new Contact( $data['email'] );

			if ( ! $contact->exists() ) {
				$contact = new Contact( [ 'email' => $data['email'] ] );
				$is_new  = true;
			}

		} else if ( isset_not_empty( $data, 'user_id' ) ) {

			// Get by given user id
			$contact = get_contactdata( $data['user_id'], true );

		} else if ( isset_not_empty( $data, 'contact_id' ) ) {

			// Get by given contact id
			$contact = get_contactdata( $data['contact_id'] );
			unset( $data['contact_id'] );

		} else if ( ! current_user_can( 'view_contacts' ) ) {

			// Is there an active contact record?
			$contact = get_contactdata();
		}
	}

	// Check again
	if ( ! is_a_contact( $contact ) || ! $contact->exists() ) {
		return false;
	}

	// Prevent sales reps from importing or making changes to existing contacts of which they are not assigned
	$can_edit = ! current_user_can( 'add_contacts' ) || current_user_can( 'edit_contact', $contact );

	/**
	 * Filter whether the contact can be changed.
	 * For anything that runs for a user who isn't logged in at the time, like an import in the background.
	 *
	 * @param bool    $can_edit whether the contact can be changed
	 * @param Contact $contact  the contact record
	 * @param bool    $is_new   whether the contact was just created
	 */
	if ( ! apply_filters( 'groundhogg/generate_contact_with_map/can_edit', $can_edit, $contact, $is_new ) ) {
		return false;
	}

	// Update contact info
	$contact->update( $data );

	// Add Tags
	if ( ! empty( $tags ) ) {
		// Tag names are rendered verbatim by the {tag_names} merge tag, and a new tag can be
		// created here from raw mapped input, so scrub them the same as any other untrusted value.
		$contact->apply_tag( Replacements::scrub_merge_tags( $tags ) );
	}

	// Add notes
	if ( ! empty( $notes ) ) {
		foreach ( $notes as $note ) {
			// Note content is untrusted (mapped from raw input) and Contact::add_note() runs
			// do_replacements() on it immediately, so scrub it first to prevent an immediate
			// merge-tag expansion (e.g. {user.user_pass}) from being baked into the stored note.
			$contact->add_note( Replacements::scrub_merge_tags( $note ), 'system' );
		}
	}

	// update meta data
	if ( ! empty( $meta ) ) {
		$contact->update_meta( $meta );
	}

	if ( ! empty( $files ) ) {
		foreach ( $files as $file ) {
			$contact->upload_file( $file );
		}
	}

	// copy files
	if ( ! empty( $copy ) ) {
		foreach ( $copy as $url ) {
			$contact->copy_file( $url );
		}
	}

	if ( ! empty( $submission ) ) {

		/**
		 * Filter the data for the submission,
		 * for example add a step_id from the webhook
		 *
		 * @param array   $data    the data for the submission
		 * @param Contact $contact the contact record
		 * @param array   $map     the field map
		 * @param array   $fields  the fields
		 */
		$submission = apply_filters( 'groundhogg/generate_contact_with_map/submission', wp_parse_args( $submission, [
			'type'       => 'update',
			'contact_id' => $contact->get_id(),
		] ), $contact, $map, $fields );

		// Sanitize the payload of fields, but only save mapped data
		$sanitized_payload = sanitize_payload( array_intersect_key( $fields, $map ) );
		$submissionObject  = new Submission();

		$submissionObject->create( $submission );
		$submissionObject->add_posted_data( $sanitized_payload );
	}

	/**
	 * After the contact is generated with the map
	 *
	 * @param $contact Contact the contact record
	 * @param $map     array the map of given data to contact data
	 * @param $fields  array the values of the given fields
	 */
	do_action( 'groundhogg/generate_contact_with_map/after', $contact, $map, $fields );

	return $contact;
}

if ( ! function_exists( 'get_key_from_column_label' ) ):

	/**
	 * Get a key from a column label
	 *
	 * @param $column
	 *
	 * @return string
	 */
	function get_key_from_column_label( $column ) {
		return words_to_key( $column );
	}

endif;

if ( ! function_exists( 'multi_implode' ) ):
	function multi_implode( $glue, $array ) {
		$ret = '';
//
		foreach ( $array as $item ) {
			if ( is_array( $item ) ) {
				$ret .= multi_implode( $glue, $item ) . $glue;
			} else {
				$ret .= $item . $glue;
			}
		}

		$ret = substr( $ret, 0, 0 - strlen( $glue ) );

		return $ret;
	}
endif;

/**
 * Get a time string representing when something should be completed.
 *
 * @param        $time
 *
 * @param string $date_prefix
 *
 * @return string
 */
function scheduled_time( $time, $date_prefix = 'on' ) {
	// convert to local time.
	$p_time = Plugin::$instance->utils->date_time->convert_to_local_time( $time );

	// Get the current time.
	$cur_time = (int) current_time( 'timestamp' );

	$time_diff = $p_time - $cur_time;

	if ( absint( $time_diff ) > DAY_IN_SECONDS ) {

		if ( $date_prefix ) {
			$time = sprintf( "%s %s", $date_prefix, date_i18n( get_date_time_format(), intval( $p_time ) ) );
		} else {
			$time = date_i18n( get_date_time_format(), intval( $p_time ) );
		}

	} else {
		/* translators: %s: time difference, like "3 hours" */
		$format = $time_diff <= 0 ? esc_html_x( "%s ago", 'status', 'groundhogg' ) : _x( "in %s", 'status', 'groundhogg' );
		$time   = sprintf( $format, human_time_diff( $p_time, $cur_time ) );
	}

	return $time;
}

/**
 * Get a time string representing when something should be completed.
 *
 * @param        $time
 *
 * @return string
 */
function time_ago( $time ) {

	if ( is_string( $time ) ) {
		$time = strtotime( $time );
	}

	// Get the current time.
	$cur_time = (int) current_time( 'timestamp' );

	$time_diff = $time - $cur_time;

	if ( absint( $time_diff ) > DAY_IN_SECONDS ) {
		$time = date_i18n( get_date_time_format(), intval( $time ) );
	} else {
		/* translators: %s: time difference, like "3 hours" */
		$format = $time_diff <= 0 ? _x( "%s ago", 'status', 'groundhogg' ) : _x( "in %s", 'status', 'groundhogg' );
		$time   = sprintf( $format, human_time_diff( $time, $cur_time ) );
	}

	return $time;
}

/**
 * Render html for a time column with an associated contact
 *
 * @param int          $time            the time to display
 * @param bool         $show_local_time whether to also show local time
 * @param bool|Contact $contact         the contact to get the local time from.
 * @param string       $date_prefix
 *
 * @return string
 */
function scheduled_time_column( $time = 0, $show_local_time = false, $contact = false, $date_prefix = 'on' ) {

	if ( is_string( $time ) ) {
		$time = strtotime( $time );
	}

	$s_time = scheduled_time( $time, $date_prefix );
	$l_time = Plugin::instance()->utils->date_time->convert_to_local_time( $time );

	$html = '<abbr title="' . date_i18n( get_date_time_format(), $l_time ) . '">' . $s_time . '</abbr>';

	if ( $show_local_time && is_a( $contact, 'Groundhogg\Contact' ) ) {
		$html .= sprintf( '<br><i>(%s %s)', date_i18n( get_option( 'time_format' ), $contact->get_local_time( $time ) ), __( 'local time', 'groundhogg' ) ) . '</i>';
	}

	return $html;
}

/**
 * Get products from the Groundhogg store.
 *
 * @param array $args
 *
 * @return mixed|string
 */
function get_store_products( $args = [] ) {
	return License_Manager::get_store_products( $args );
}

/**
 * Whether to show Groundhogg Branding. Compat with white label options.
 *
 * @return bool
 */
function show_groundhogg_branding() {
	return apply_filters( 'groundhogg/show_branding', true );
}

/**
 * Show a floating phil on the page!
 *
 * @return void;
 */
function floating_phil() {
	?><img style="position: fixed;bottom: -80px;right: -80px;transform: rotate(-20deg);" class="phil"
           src="<?php echo esc_url( GROUNDHOGG_ASSETS_URL . 'images/phil-340x340.png' ); ?>" width="340" height="340" alt="Phil"><?php
}

/**
 * Show the logo.
 *
 * @param string $color
 * @param int    $width
 *
 * @return string|bool
 */
function groundhogg_logo( $color = 'black', $width = 300, $echo = true ) {

	if ( is_white_labeled() ) {
		return '';
	}

	switch ( $color ) {
		default:
		case 'black':
			$link = 'groundhogg-logo-black.svg';
			break;
		case 'white':
			$link = 'groundhogg-logo-white.svg';
			break;
	}

	$img = html()->e( 'img', [
		'src'   => GROUNDHOGG_ASSETS_URL . 'images/' . $link,
		'width' => $width
	] );

	if ( $echo ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
		echo $img;

		return true;
	}

	return $img;
}

/**
 * Icon that goes in the header
 *
 * @return void
 */
function header_icon() {
	if ( is_white_labeled() ): ?>
		<?php html( 'span', [ 'class' => 'white-label-icon' ], esc_html( white_labeled_name() ) ) ?>
	<?php else: ?>
		<?php groundhogg_icon( 60 ) ?>
	<?php endif;
}

/**
 * Display the icon as an SVG
 *
 * @param int  $width the width of the icon
 * @param bool $echo  whether to echo or return the icon
 *
 * @return bool|string
 */
function groundhogg_icon( $width = 40, $echo = true ) {

	if ( is_white_labeled() ) {
		return false;
	}

	if ( ! $echo ) {
		ob_start();
	}

	?>
    <svg viewBox="38.053 7.279 310.877 351.102" xmlns="http://www.w3.org/2000/svg" style="width: <?php echo esc_attr( absint( $width ) ); ?>px">
        <path d="M 348.93 258.42 L 348.93 107.24 C 348.927 98.919 344.486 91.231 337.28 87.07 L 206.35 11.47 C 199.144 7.31 190.266 7.31 183.06 11.47 L 52.13 87.08 C 44.926 91.242 40.489 98.93 40.49 107.25 L 40.49 258.43 C 40.491 266.749 44.927 274.437 52.13 278.6 L 183.06 354.2 C 190.268 358.364 199.152 358.364 206.36 354.2 L 337.28 278.6 C 344.486 274.439 348.927 266.751 348.93 258.43 L 348.93 258.42"
              fill="#ff7b01"/>
        <path d="M 88.07 257.31 C 87.492 255.966 86.753 254.696 85.87 253.53 C 85.87 253.53 75.79 259.83 66.65 246.29 C 57.52 232.74 60.35 188.96 60.35 188.96 C 60.35 188.96 42.72 188.33 38.62 171.01 C 34.52 153.69 53.74 137.94 60.98 134.16 C 62.88 118.41 65.71 111.17 65.71 111.17 C 65.71 111.17 45.87 101.72 50.28 73.06 C 54.68 44.4 86.81 29.28 108.54 45.66 C 154.84 11.64 214.37 9.44 257.52 35.58 C 271.38 26.13 290.9 23.93 307.28 42.2 C 323.66 60.46 312.32 83.45 305.71 89.12 C 311.06 97 314.21 107.39 314.21 107.39 C 314.21 107.39 332.47 116.84 337.83 131.96 C 343.18 147.08 327.75 155.26 327.75 155.26 C 327.75 155.26 337.02 180.22 335.94 201.56 C 334.68 226.45 325.54 235.26 317.67 234.32 C 314.71 244.389 309.668 253.724 302.87 261.72 C 309.867 269.053 316.315 280.873 320.091 288.526 L 206.36 354.2 C 199.152 358.364 190.268 358.364 183.06 354.2 L 57.495 281.698 C 65.004 274.649 79.541 261.535 88.07 257.31 Z"
              fill="#fff"/>
        <path d="M 114.83 259.62 C 106.396 249.472 99.012 238.496 92.79 226.86 C 92.79 226.86 78.39 242.27 77.09 216.3 C 75.79 190.33 76.41 174.58 76.41 174.58 C 76.41 174.58 49.96 173.95 53.74 163.24 C 57.51 152.54 78.3 137.42 78.3 137.42 C 78.3 137.42 79.56 114.11 85.23 101.52 C 69.48 95.22 63.81 85.14 70.74 68.76 C 77.67 52.38 99.09 48.6 109.17 63.09 C 155.78 25.92 225.7 26.55 259.72 55.53 C 272.32 39.78 288.06 37.89 298.77 53.63 C 309.48 69.39 288.07 85.13 288.07 85.13 L 300.67 113.48 C 300.67 113.48 321.83 126.2 322.27 135.9 C 322.71 145.6 311.37 141.2 311.37 141.2 C 311.37 141.2 323.97 179.62 322.71 200.4 C 321.45 221.2 309.48 213.63 309.48 213.63 C 304.309 230.841 295.5 246.74 283.65 260.25 C 295.286 275.752 301.79 288.694 305.262 297.089 L 206.36 354.2 C 199.152 358.364 190.269 358.364 183.06 354.2 L 70.841 289.404 C 84.305 277.838 99.062 267.842 114.83 259.62 Z M 220.19 58.11 C 201.083 47.078 177.2 60.868 177.2 82.93 C 177.2 93.169 182.663 102.631 191.53 107.75 C 210.637 118.782 234.52 104.992 234.52 82.93 C 234.52 72.691 229.057 63.229 220.19 58.11 Z M 270.205 143.687 C 255.272 134.642 236.147 145.155 235.78 162.61 C 235.603 171.052 240.13 178.894 247.53 182.961 C 262.83 191.372 281.497 180.065 281.13 162.61 C 280.967 154.848 276.845 147.709 270.205 143.687 Z M 165.451 152.781 C 150.809 143.909 132.053 154.213 131.69 171.33 C 131.514 179.612 135.956 187.305 143.216 191.293 C 158.221 199.537 176.523 188.447 176.16 171.33 C 175.999 163.722 171.959 156.725 165.451 152.781 Z M 201.77 248.91 L 228.85 245.13 L 230.74 225.6 L 214.36 219.93 L 196.73 230.01 L 201.77 248.91 Z"
              fill="#cfa756"/>
        <path d="M 206.8 128.81 C 135.84 135.52 95.1 149.38 57.3 169.12 C 48.9 166.18 64.44 148.54 78.3 137.41 C 78.14 125.096 80.498 112.88 85.23 101.51 C 85.23 101.51 95.94 101.93 105.18 98.15 C 108.54 86.81 118.2 77.15 118.2 77.15 C 116.262 72.366 113.722 67.85 110.64 63.71 C 123.65 45.24 174.47 26.76 226.54 38.94 C 278.61 51.12 299.19 114.1 299.19 114.1 C 299.19 114.1 323.55 125.03 322.29 139.3 C 304.65 130.9 255.42 124.2 206.8 128.8 L 206.8 128.81 Z M 220.19 58.11 C 201.083 47.079 177.2 60.868 177.2 82.93 C 177.2 93.17 182.662 102.631 191.53 107.751 C 210.636 118.782 234.52 104.993 234.52 82.93 C 234.52 72.691 229.057 63.23 220.19 58.11 Z"
              fill="#ff7b01"/>
        <path d="M 265.93 176.4 C 256.207 176.393 250.138 165.864 255.005 157.448 C 259.149 150.281 268.951 148.972 274.83 154.8 C 274.55 154.147 274.23 153.513 273.87 152.9 C 266.83 140.71 249.25 140.71 242.22 152.9 C 235.18 165.08 243.98 180.3 258.04 180.3 C 262.54 180.307 266.882 178.647 270.23 175.64 C 268.852 176.144 267.397 176.401 265.93 176.4 Z M 179.34 172.26 C 179.34 176.88 178.13 181.42 175.81 185.43 C 174.745 187.283 173.463 189.002 171.99 190.55 C 161.95 201.72 150.55 201.68 151.4 201.16 C 152.24 200.64 154.18 199.6 156.36 198.38 C 145.826 199.77 135.496 194.653 130.22 185.43 C 120.09 167.88 132.75 145.93 153.02 145.93 C 167.56 145.93 179.346 157.72 179.34 172.26 Z M 169.68 162.64 C 162.28 149.81 143.76 149.81 136.35 162.64 C 128.95 175.47 138.2 191.51 153.02 191.51 C 158.58 191.51 163.6 189.14 167.12 185.36 C 157.869 190.043 147.017 182.956 147.586 172.602 C 148.156 162.249 159.72 156.394 168.402 162.065 C 168.994 162.452 169.555 162.885 170.08 163.36 L 169.68 162.64 Z M 262.86 189.12 C 258.1 189.66 247.57 186.73 242.15 181.5 C 239.802 179.565 237.823 177.22 236.31 174.58 C 226.65 157.85 238.72 136.93 258.04 136.93 C 277.362 136.928 289.441 157.843 279.781 174.578 C 279.781 174.578 279.78 174.579 279.78 174.58 C 275.375 182.309 267.176 187.095 258.28 187.13 C 261.1 188.21 264.46 188.93 262.86 189.12 Z M 107.78 86.48 C 109.552 83.571 111.719 80.922 114.22 78.61 C 112.64 74.87 107.15 64.09 95.42 60.61 C 81.13 56.36 69.94 76.25 76.31 88.21 C 81.69 98.33 97.28 96.59 103.5 95.57 C 104.558 92.377 105.995 89.322 107.78 86.47 L 107.78 86.48 Z M 126.5 72.77 C 127.85 73.54 119.9 77.71 112.99 88.8 C 108.905 95.066 105.597 101.805 103.14 108.87 C 102.66 110.03 101.69 107.85 101.91 103.67 C 98.55 104.993 95.056 105.948 91.49 106.52 C 89.107 113.495 87.294 120.652 86.07 127.92 C 87.315 127.228 88.565 126.545 89.82 125.87 C 129.34 104.72 157.02 97.97 175.36 95.04 C 166.72 74.14 181.98 50.18 205.53 50.18 C 228.121 50.181 243.845 72.627 236.13 93.86 C 257.59 96.28 276.8 101.22 291.13 106.38 C 286.61 95.31 275.04 72.48 251.42 55.59 C 218.21 31.84 157.78 38.02 127.86 58.1 C 124.296 60.485 120.904 63.118 117.71 65.98 C 119.067 68.538 120.176 71.22 121.02 73.99 C 123.82 72.69 125.92 72.44 126.5 72.77 Z M 66.27 99.22 C 52.37 84.16 61.63 57.13 79.4 50.57 C 90.29 46.55 101.24 48.54 109.52 55.62 C 131.59 37.31 163.95 26.87 194.27 27.02 C 214.45 27.12 238.24 32.08 259.61 46.86 C 262.135 43.148 265.652 40.22 269.76 38.41 C 280.78 33.29 301.86 39.82 306.63 59.19 C 310.05 73.06 300.35 82.96 295.25 87.07 C 299.78 95.328 303.569 103.972 306.57 112.9 C 308.21 113.73 309.67 114.53 310.94 115.3 C 332.31 127.92 331.54 139.25 327.42 143.62 C 326.49 144.62 323.32 146.49 318.09 148.88 C 320.29 155.05 322.91 164.13 325.61 177.35 C 332.56 211.33 321.75 228.57 313 222.91 C 309.179 237.85 301.237 251.415 290.08 262.06 C 299.415 270.914 306.701 281.645 311.487 293.494 L 300.048 300.1 C 292.317 284.891 283.237 274.756 279.26 270.72 C 272.07 275.42 266.11 277.32 264.09 276.45 C 258.69 274.14 268.99 273.37 285.97 248.14 C 302.96 222.91 303.47 201.54 303.47 201.54 C 303.47 201.54 309.66 208.5 311.97 207.47 C 314.29 206.43 318.67 195.37 311.97 169.37 C 306.91 149.71 301.41 139.62 299.03 135.87 C 294.84 134.91 289.88 133.97 284.08 133.16 C 285.13 136 281.18 136.51 278.25 134.36 C 276.705 133.334 275.039 132.505 273.29 131.89 C 265.226 131.138 257.137 130.691 249.04 130.55 C 244.85 132.08 240.98 133.92 238.87 133.59 C 236.97 133.29 237.31 131.77 237.95 130.49 C 228.6 130.58 218.29 130.97 206.95 131.79 C 194.85 132.64 183.54 133.95 172.97 135.56 C 175.11 138.41 174.62 141.57 172.97 141.57 C 171.63 141.57 168.1 138.51 161.31 137.52 C 152.998 139.042 144.74 140.843 136.55 142.92 C 130.8 146.52 129.91 150.09 127.4 149.55 C 125.64 149.17 125.36 147.5 125.53 145.89 C 112.376 149.67 99.46 154.231 86.85 159.55 C 85.98 165.07 84.45 176.45 83.38 193.05 C 81.84 217.25 83.64 231.92 94.19 213.39 C 105.78 241.19 116.28 259.07 139.24 273.11 C 142.28 274.96 132.93 277.59 117.64 267.44 C 99.723 275.954 86.84 285.974 78.473 293.811 L 67.014 287.194 C 78.339 275.482 91.455 265.595 105.9 257.92 C 99.887 252.079 94.418 245.702 89.56 238.87 C 85.18 245.82 71.54 248.4 69.48 220.34 C 68.48 206.58 69.13 192.32 70.07 181.37 C 60.67 180.37 56.24 178.68 52.76 175.81 C 44.49 169.01 45.32 155.31 70.66 137.51 C 71.04 131.93 72.4 120.37 77.32 105.97 C 73.075 104.805 69.244 102.465 66.27 99.22 Z M 282.37 47.87 C 275.18 47.1 270.61 50.93 268.36 53.59 C 276.224 60.357 283.142 68.15 288.93 76.76 C 303.84 67.26 292.63 48.96 282.37 47.86 L 282.37 47.87 Z M 300.91 121.23 C 280.11 110.55 254.27 104.86 231.12 102.9 C 218.62 118.94 194.37 119.43 181.15 104.37 C 161.99 107.01 136.65 112.81 111.19 125.61 C 83.88 139.34 61.92 154.17 60.99 163.35 C 70.51 157.55 96.93 144.13 152.89 132.05 C 222.01 117.11 282.57 123.35 315.8 133.71 C 314.87 129.91 309.89 125.84 300.91 121.23 Z M 228.31 82.75 C 228.31 78.75 227.26 74.82 225.26 71.35 C 216.49 56.17 194.57 56.17 185.8 71.35 C 177.03 86.55 188 105.53 205.53 105.53 C 218.111 105.53 228.31 95.331 228.31 82.75 Z M 250.45 233.72 C 243.75 246.08 232.17 265.9 212.87 267.44 C 193.57 268.99 179.07 254.28 159.58 230.37 C 153.92 223.42 162.68 224.9 164.98 225.48 C 171.632 227.125 178.468 227.905 185.32 227.8 C 198.2 227.4 209.52 215.7 213.64 215.7 C 217.76 215.7 226.51 221.62 231.92 221.62 C 237.32 221.62 252.25 217.76 255.34 216.47 C 258.44 215.19 257.14 221.37 250.45 233.72 Z M 225.73 226.84 C 220.53 225.3 217.05 222.59 214.73 222.98 C 212.42 223.37 202.57 229.93 202.57 229.93 C 202.57 229.93 205.47 242.28 207.2 243.06 C 208.94 243.83 220.33 242.67 221.5 241.9 C 222.65 241.12 225.35 234.17 225.73 226.84 Z M 127.4 302.45 C 125.929 306.131 123.771 312.52 121.732 318.789 L 112.797 313.629 C 122.433 299.766 129.957 296.067 127.4 302.45 Z M 263.32 312.23 C 260.783 307.495 263.381 305.072 272.838 315.812 L 266.875 319.255 C 265.588 316.623 264.338 314.137 263.32 312.24 L 263.32 312.23 Z M 213.64 209.78 C 206.26 211.08 201.37 207.08 198.54 202.62 C 189.54 201.75 185.28 198.37 184.55 194.34 C 183.52 188.67 193.56 182.24 209.78 180.69 C 228.26 178.93 235.26 184.29 235.26 189.19 C 235.26 192.51 232.88 196.43 225.62 199.25 C 224.16 204.71 220.2 208.62 213.64 209.78 Z"/>
        <path d="M 348.93 262.44 L 348.93 103.22 C 348.93 97.39 347.28 32.26 342.23 29.34 L 202.88 9.47 C 197.825 6.549 191.595 6.549 186.54 9.47 L 44.92 24.52 C 39.87 27.44 40.49 97.39 40.49 103.22 L 40.49 262.44 C 40.49 268.27 43.6 273.67 48.66 276.59 L 186.54 356.19 C 191.595 359.111 197.825 359.111 202.88 356.19 L 340.76 276.59 C 345.815 273.671 348.93 268.277 348.93 262.44 Z"
              fill="none"/>
    </svg>
	<?php

	if ( ! $echo ) {
		return ob_get_clean();
	}

	return true;

}

/**
 * Return form submission error html or echo it.
 *
 * @param bool $return
 *
 * @return bool|string
 */
function form_errors( $return = true ) {
	if ( Plugin::$instance->submission_handler->has_errors() ) {

		$errors   = Plugin::$instance->submission_handler->get_errors();
		$err_html = "";

		foreach ( $errors as $error ) {
			$err_html .= sprintf( '<li id="%s">%s</li>', $error->get_error_code(), $error->get_error_message() );
		}

		$err_html = sprintf( "<ul class='gh-form-errors'>%s</ul>", $err_html );
		$err_html = sprintf( "<div class='gh-message-wrapper gh-form-errors-wrapper'>%s</div>", $err_html );

		if ( $return ) {
			return $err_html;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- safely generated HTML
		echo $err_html;

		return true;
	}

	return false;
}

/**
 * Get the email templates
 *
 * @return array
 */
function get_email_templates() {
	$templates = apply_filters( 'groundhogg/templates/emails', [] );

	/**
	 * @var $email_templates array
	 */
	return $templates;
}

/**
 * Checks data to see if it matches anything in the blacklist.
 *
 * @param string $data
 *
 * @return bool
 */
function blacklist_check( $data = '' ) {

	if ( ! is_array( $data ) && ! is_object( $data ) ) {
		$mod_keys = trim( get_option( 'disallowed_keys' ) );
		if ( '' == $mod_keys ) {
			return false; // If moderation keys are empty
		}

		// Ensure HTML tags are not being used to bypass the blacklist.
		$data_no_html = wp_strip_all_tags( $data );

		$words = explode( "\n", $mod_keys );

		foreach ( (array) $words as $word ) {
			$word = trim( $word );

			// Skip empty lines
			if ( empty( $word ) ) {
				continue;
			}

			// Do some escaping magic so that '#' chars in the
			// spam words don't break things:
			$word = preg_quote( $word, '#' );

			$pattern = "#$word#i";

			if ( preg_match( $pattern, $data ) || preg_match( $pattern, $data_no_html ) ) {
				return true;
			}
		}

		return false;
	}

	foreach ( (array) $data as $datum ) {
		if ( blacklist_check( $datum ) ) {
			return true;
		}
	}

	return false;
}

/**
 * @return mixed|void
 */
function get_managed_page_name() {

    $name = 'gh';

    $option_override = get_option( 'gh_managed_page_name_override' );
    if ( ! empty( $option_override ) ) {
        $name = $option_override;
    }

	return apply_filters( 'groundhogg/managed_page_name', $name );
}

/**
 * Return the URL markeup for the managed page
 *
 * @param string $url
 *
 * @return string|void
 */
function managed_page_url( $url = '' ) {
	return trailingslashit( rtrim( home_url( get_managed_page_name() ), '/' ) . '/' . ltrim( $url, '/' ) );
}

/**
 * Setup the managed page
 */
function setup_managed_page() {
	$managed_page_name = get_managed_page_name();

	$query = new \WP_Query();
	$posts = $query->query( [
		'name'        => $managed_page_name,
		'post_type'   => 'page',
		'post_status' => 'publish'
	] );

	if ( empty( $posts ) ) {
		$post_id = wp_insert_post( [
			'post_title'   => __( 'Preference Center', 'groundhogg' ),
			'post_status'  => 'publish',
			'post_name'    => $managed_page_name,
			'post_type'    => 'page',
			'post_content' => "[preferences-center]"
		], true );

		if ( is_wp_error( $post_id ) ) {
			Plugin::$instance->notices->add( $post_id );
		}
	}
}

add_shortcode( 'preferences-center', __NAMESPACE__ . '\preferences_center_shortcode' );

function preferences_center_shortcode() {
	if ( ! current_user_can( 'view_contacts' ) ) {
		return sprintf( '<p>%s</p>', __( 'Oops! Something went wrong finding your email preferences. Please try again shortly or contact us.', 'groundhogg' ) );
	}

	ob_start();

	?>
    <p><b><?php esc_html_e( 'This message is only shown to administrators!', 'groundhogg' ); ?></b></p>
    <p><?php esc_html_e( 'Something is preventing the template for the preferences center to be displayed.', 'groundhogg' ); ?></p>
    <p><?php esc_html_e( 'Here are some things you can try:', 'groundhogg' ); ?></p>
    <ul>
        <li>
            <a href="<?php echo esc_url( admin_url( 'options-permalink.php' ) ); ?>"><?php esc_html_e( 'Re-save your permalinks.', 'groundhogg' ); ?></a>
        </li>
        <li>
            <a href="<?php echo esc_url( admin_page_url( 'gh_tools' ) ) ?>"><?php esc_html_e( 'Enable safe mode to check for a plugin conflict.', 'groundhogg' ); ?></a>
        </li>
        <li><?php esc_html_e( 'Try viewing this page in an incognito window.', 'groundhogg' ); ?></li>
        <li><?php esc_html_e( 'Clearing your cookies.', 'groundhogg' ); ?></li>
    </ul>
    <p><?php esc_html_e( 'If none of those options work, contact customer support.', 'groundhogg' ) ?></p>
	<?php

	return ob_get_clean();
}

/**
 * Add a managed rewrite rule
 *
 * @param string $regex
 * @param string $query
 * @param string $after
 */
function add_managed_rewrite_rule( $regex = '', $query = '', $after = 'top' ) {

	$managed_page_name = get_managed_page_name();

	if ( strpos( $query, 'index.php' ) === false ) {
		$ahead = sprintf( 'index.php?pagename=%s&', $managed_page_name );
		$query = $ahead . $query;
	}

	if ( ! str_starts_with( $regex, '^' . $managed_page_name ) ) {
		$regex = '^' . $managed_page_name . '/' . ltrim( $regex );
	}

	add_rewrite_rule( $regex, $query, $after );
}

/**
 * @return bool
 */
function is_managed_page() {
	return get_query_var( 'pagename' ) === get_managed_page_name();
}

/**
 * HTML for the no-index meta tag
 */
function no_index_tag() {
	?>
    <meta name="robots" content="noindex">
	<?php
}

/**
 * No-index the managed page if someone ends up here for whatever reason.
 */
function no_index_managed_page() {
	if ( ! is_managed_page() ) {
		return;
	}

	no_index_tag();
}

add_action( 'wp_head', __NAMESPACE__ . '\no_index_managed_page' );

/**
 * Add the new rewrite rules.
 */
function install_custom_rewrites() {
	setup_managed_page();

	Plugin::$instance->tracking->add_rewrite_rules();
	Plugin::$instance->rewrites->add_rewrite_rules();
	Plugin::$instance->preferences->add_rewrite_rules();

	do_action( 'groundhogg/install_custom_rewrites' );

	flush_rewrite_rules();
}

/**
 * Retrieve URL with nonce added to URL query.
 *
 * @since 2.0.4
 *
 * @param string     $name      Optional. Nonce name. Default '_wpnonce'.
 *
 * @param string     $actionurl URL to add nonce action.
 *
 * @param int|string $action    Optional. Nonce action name. Default -1.
 *
 * @return string
 */
function nonce_url_no_amp( $actionurl, $action = - 1, $name = '_wpnonce' ) {
	return add_query_arg( $name, wp_create_nonce( $action ), $actionurl );
}

/**
 * Remove &amp; from the url
 * Relevant for when links are provided in replacement codes.
 *
 * @param $url
 *
 * @return string|string[]
 */
function no_and_amp( $url ) {
	return preg_replace( "/(&amp;)([^=]*=[^&]*)/", "&$2", $url );
}

/**
 * Return a dashicon
 *
 * @param        $icon
 * @param string $wrap
 * @param array  $atts
 *
 * @return string
 */
function dashicon( $icon, $wrap = 'span', $atts = [], $echo = false ) {
	$atts = wp_parse_args( $atts, [
		'class' => ''
	] );

	$atts['class'] .= ' dashicons dashicons-' . $icon;

	$html = html()->e( $wrap, $atts, '', false );

	if ( $echo ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- safely generated HTML
		echo $html;
	}

	return $html;
}

/**
 * Output a dashicon
 *
 * @param        $icon
 * @param string $wrap
 * @param array  $atts
 */
function dashicon_e( $icon, $wrap = 'span', $atts = [] ) {
	dashicon( $icon, $wrap, $atts, true );
}

/**
 * Whether the given string is a replacement code
 *
 * Checks format ONLY, not whether the code callback is actually valid.
 *
 * @param string $code
 * @param bool   $exact
 *
 * @return false|int
 */
function is_replacement_code_format( string $code, $exact = true ) {
	$format = $exact ? "^{([^{}]+)}$" : "{([^{}]+)}";

	return preg_match( "/$format/", $code );
}

/**
 * Whether the current admin page is a groundhogg page.
 *
 * @return bool
 */
function is_admin_groundhogg_page() {
	$page = get_request_var( 'page' );

	return is_admin() && $page && is_string( $page ) && ( preg_match( '/^gh_/', $page ) || $page === 'groundhogg' );
}


if ( ! function_exists( __NAMESPACE__ . '\is_white_labeled' ) ) {

	/**
	 * Whether the Groundhogg is white labeled or not.
	 *
	 * @return bool
	 */
	function is_white_labeled() {
		return false; // todo make false
	}
}

if ( ! function_exists( __NAMESPACE__ . '\white_labeled_name' ) ) {

	/**
	 * Return replacement name form white label
	 *
	 * @return string
	 */
	function white_labeled_name() {
		return 'Groundhogg';  // TODO
	}
}

/**
 * Gets the main blog ID.
 *
 * @return int
 */
function get_main_blog_id() {
	if ( is_multisite() ) {
		return get_network()->site_id;
	}

	return false;
}

/**
 * Whether the current blog is the main blog.
 *
 * @return bool
 */
function is_main_blog() {
	if ( ! is_multisite() ) {
		return true;
	}

	return get_main_blog_id() === get_current_blog_id();
}

/**
 * Remote post json content
 * Glorified wp_remote_post wrapper
 *
 * @param string $url       Where are we going?
 * @param array  $body      The body of the request, as an array
 * @param string $method    POST, PATCH, DELETE, ETC...
 * @param array  $headers   headers to send with the request
 * @param bool   $as_array  whether to decode JSON into an array instead of an object
 * @param int    $cache_ttl if > 0, will cache the request in /wp-content/uploads/groundhogg/requests/.
 *                          If < 0 will force request and reset the cached request
 *
 * @return array|bool|WP_Error|object
 */
function remote_post_json( $url = '', $body = [], $method = 'POST', $headers = [], bool $as_array = false, int $cache_ttl = 0 ) {

	$method = strtoupper( $method );

	// if using FORM, maps to POST but no json encoding
	if ( ! in_array( $method, [ 'GET', 'FORM' ] ) && ! isset_not_empty( $headers, 'Content-type' ) ) {
		$headers['Content-type'] = sprintf( 'application/json; charset=%s', get_bloginfo( 'charset' ) );
	}

    // for some reason when body is false or null it breaks, just make it am empty array instead
    if ( is_null( $body ) || $body === false ){
        $body = [];
    }

	$args = [
		'method'     => $method,
		'headers'    => $headers,
		'body'       => $body,
		'sslverify'  => true,
		'user-agent' => 'Groundhogg/' . GROUNDHOGG_VERSION . '; ' . home_url()
	];

	switch ( $method ) {
		case 'POST':
		case 'PUT':
		case 'PATCH':
		case 'DELETE':
		    $args['body']        = wp_json_encode( $body );
		    $args['data_format'] = 'body';
			break;
	}

	// map FORM to POST
	if ( $method === 'FORM' ) {
		$method         = 'POST';
		$args['method'] = $method;
	}

	$cache_key = md5serialize( $url, $args );

	// if the ttl is greater than 0, we might want to cache this request
	// if there is no valid cache, then we'll clear any cached file, and proceed with the request
	if ( $cache_ttl !== 0 && $cache_key ) {

		$cached_file = files()->get_uploads_dir( 'requests', $cache_key . '.json' );

		if ( file_exists( $cached_file ) ) {

			// Positive TTL means use the cache if it hasn't expired.
			if ( $cache_ttl > 0 ) {

				$time = filemtime( $cached_file );

				if ( $time && $time > time() - $cache_ttl ) {

					$json = json_decode(
						files()->get_contents( $cached_file ),
						$as_array
					);

					if ( json_last_error() === JSON_ERROR_NONE ) {
						return $json;
					}
				}
			}

			// Invalid, expired, or explicitly invalidated with a negative TTL.
			wp_delete_file( $cached_file );
		}
	}

	if ( $method === 'GET' ) {
		$params = $args['body'];
		unset( $args['body'] ); // unneeded
		unset( $args['data_format'] ); // unneeded
		$response = wp_remote_get( add_query_arg( $params, $url ), $args );
	} else {
		$response = wp_remote_post( $url, $args );
	}

	if ( ! $response ) {
		return new WP_Error( 'unknown_error', sprintf( 'Failed to initialize remote %s.', $method ), $response );
	}

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$json = json_decode( wp_remote_retrieve_body( $response ), $as_array );

	if ( ! $json ) {
		return new WP_Error( 'unknown_error', sprintf( 'Failed to initialize remote %s.', $method ), wp_remote_retrieve_body( $response ) );
	}

	if ( is_json_error( $json ) ) {
		$error = get_json_error( $json );

		// The remote decides the code and message, and these can end up in admin notices and dialogs that are read
		// as HTML, so they're always plain text
		$error = new WP_Error(
			sanitize_text_field( (string) $error->get_error_code() ),
			sanitize_text_field( (string) $error->get_error_message() ),
			$error->get_error_data()
		);

		$data = (array) $error->get_error_data();

		$data['url']     = $url;
		$data['method']  = $method;
		$data['headers'] = $headers;
		$data['body']    = $body;

		$error->add_data( $data );

		return $error;
	}

	// We don't cache errors...
	if ( $cache_ttl !== 0 && $cache_key ) {
		files()->put( files()->get_uploads_dir( 'requests', $cache_key . '.json', true ), wp_json_encode( $json ) );
	}

	return $json;
}

/**
 * Returns the full format of dat time based on WP settings.
 *
 * @return string
 */
function get_date_time_format() {
	return sprintf( "%s %s", get_option( 'date_format' ), get_option( 'time_format' ) );
}

/**
 * Returns the full format of dat time based on WP settings.
 *
 * @return string
 */
function get_time_format() {
	return get_option( 'time_format' );
}

/**
 * @param $time
 *
 * @return string
 */
function format_date( $time ) {
	return date_i18n( get_date_time_format(), $time );
}

/**
 * Url to access protected files in the Groundhogg uploads folder.
 *
 * @param $path     string abspath to a file.
 * @param $download bool
 *
 * @return string
 */
function file_access_url( $path, $download = false ) {
	// Get the base path
	$base_uploads_folder = Plugin::instance()->utils->files->get_base_uploads_dir();
	$base_uploads_url    = Plugin::instance()->utils->files->get_base_uploads_url();

	// Remove the extra path info from the path
	if ( strpos( $path, $base_uploads_folder ) !== false ) {
		$path = str_replace( $base_uploads_folder, '', $path );
		// Remove the extra url info from the path
	} else if ( strpos( $path, $base_uploads_url ) !== false ) {
		$path = str_replace( $base_uploads_url, '', $path );
	}

	if ( current_user_can( 'download_files' ) && ! is_sending() ) {
		return action_url( 'download_file', [
			'page'      => 'gh_tools',
			'file_path' => ltrim( $path, '/' ),
			'download'  => $download
		] );
	}

	$url = managed_page_url( 'file-download/' . ltrim( $path, '/' ) );

	// WP Engine file download links do not work if forward slash is not present.
	$url = trailingslashit( $url );

	if ( $download ) {
		$url = add_query_arg( [ 'download' => true ], $url );
	}

	return $url;
}

/**
 * Triggers the API benchmark
 *
 * @param string $call_name   the name you wish to call
 * @param string|int|Contact $id_or_email id or email of the contact
 * @param bool   $by_user_id  whether the ID is the ID of a WP user
 */
function do_api_trigger( $call_name = '', $id_or_email = '', $by_user_id = false ) {
	do_action( 'groundhogg/steps/benchmarks/api', $call_name, $id_or_email, $by_user_id );
}

/**
 * Wrapper for the do_api_trigger function.
 *
 * @param string $call_name
 * @param string $id_or_email
 * @param bool   $by_user_id
 */
function do_api_benchmark( $call_name = '', $id_or_email = '', $by_user_id = false ) {
	do_api_trigger( $call_name, $id_or_email, $by_user_id );
}

/**
 * Better named alias for do_api_trigger
 *
 * @param string $call_name
 * @param string $id_or_email
 * @param false  $by_user_id
 */
function do_plugin_api_benchmark( $call_name = '', $id_or_email = '', $by_user_id = false ) {
	do_api_trigger( $call_name, $id_or_email, $by_user_id );
}

/**
 * Get the value of an option.
 *
 * @param string $option
 *
 * @return mixed|string
 */
function get_screen_option( $option = '' ) {
	$user          = get_current_user_id();
	$screen        = get_current_screen();
	$screen_option = $screen->get_option( $option, 'option' );
	$value         = get_user_meta( $user, $screen_option, true );

	if ( empty( $value ) || ( is_numeric( $value ) && $value < 1 ) ) {
		$value = $screen->get_option( $option, 'default' );
	}

	return $value;
}

if ( ! function_exists( __NAMESPACE__ . '\get_email_top_image_url' ) ):

	/**
	 * Return the theme logo URL.
	 *
	 * @return mixed
	 */
	function get_email_top_image_url() {
		$image = wp_get_attachment_image_src( get_theme_mod( 'custom_logo' ), 'full' );

		if ( ! $image ) {
			return 'https://via.placeholder.com/350x150';
		}

		return $image[0];
	}

endif;

/**
 * Gets the ids of the magic tags.
 *
 * @return int[]
 */
function get_magic_tag_ids() {
	return array_values( Plugin::$instance->tag_mapping->get_tag_map() );
}

/**
 * Get the attribute of an HTML tag from the tag.
 * NOTE: This currently does NOT support attributes which do not have values in quotes.
 * Todo Support 'magic' attributes
 *
 * @param $tag
 *
 * @return array|false
 */
function get_tag_attributes( $tag ) {
	if ( ! preg_match( '/<[^>]+>/', $tag, $matches ) ) {
		return false;
	}

	$tag = $matches[0];

	preg_match_all( "/([a-z\-]+)(=\"([^\"]+)\")/", $tag, $all_atts );

	$attributes = map_deep( $all_atts[1], 'sanitize_key' );
	$values     = $all_atts[3];
	$attributes = array_combine( $attributes, $values );

	if ( isset_not_empty( $attributes, 'style' ) ) {
		$attributes['style'] = parse_inline_styles( $attributes['style'] );
	}

	return $attributes;
}

/**
 * Gets the tag name given a tag
 *
 * @param $tag
 *
 * @return bool|mixed
 */
function get_tag_name( $tag ) {
	if ( ! preg_match( '/<[^>]+>/', $tag ) ) {
		return false;
	}
	preg_match( '/<([^\W]+)/', $tag, $matches );

	return $matches[1];
}

/**
 * Given a string of inline styles, parse it and return an array of [ attribute => value ]
 *
 * @param $style string
 *
 * @return array
 */
function parse_inline_styles( $style ) {
	$bits = explode( ';', $style );

	$css = [];

	foreach ( $bits as $bit ) {

		$rule              = explode( ':', $bit );
		$attribute         = sanitize_key( $rule[0] );
		$value             = trim( $rule[1] );
		$css[ $attribute ] = $value;
	}

	return $css;
}

/**
 * echo an action input, similar to wp_nonce_field
 *
 * @param string $action
 * @param bool   $echo
 *
 * @return bool|string
 */
function action_input( $action = '', $echo = true, $nonce = false ) {
	$input = html()->input( [ 'value' => $action, 'type' => 'hidden', 'name' => 'action' ] );

	if ( $nonce ) {
		$input .= wp_nonce_field( $action, '_wpnonce', true, false );
	}

	if ( $echo ) {
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
		echo $input;

		return true;
	}

	return $input;
}

/**
 * WPCS leave me alone
 *
 * @return string
 */
function get_request_uri() {
    return esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
}

/**
 * Return an actionable url
 *
 * @param       $action
 * @param array $args
 *
 * @return string
 */
function action_url( $action, $args = [] ) {
	$url_args = [
		'page'     => get_request_var( 'page' ),
		'tab'      => get_request_var( 'tab' ),
		'action'   => $action,
		'_wpnonce' => wp_create_nonce( $action )
	];

	$url_args = array_filter( array_merge( $url_args, $args ) );

	return add_query_arg( urlencode_deep( $url_args ), admin_url( 'admin.php' ) );
}

/**
 * Get the default country code of the site.
 *
 * @return string the cc code of the site. US is default
 */
function get_default_country_code() {

	static $cc;

	if ( $cc ) {
		return $cc;
	}

	// Is the CC already set?
	$cc = get_option( 'gh_default_country_code' );

	if ( $cc ) {
		return $cc;
	}

	// Get the IP of the logged in user
	if ( is_user_logged_in() && current_user_can( 'manage_options' ) ) {

		$cc = utils()->location->ip_info( null, 'countrycode' );

		if ( $cc ) {
			update_option( 'gh_default_country_code', $cc );

			return $cc;
		}

	}

	// Get the IP of the site wherever it's being hosted
	$parse_url = wp_parse_url( home_url(), PHP_URL_HOST );

	if ( $parse_url ) {
		$ip = gethostbyname( $parse_url );
		$cc = utils()->location->ip_info( $ip, 'countrycode' );

		if ( $cc ) {
			update_option( 'gh_default_country_code', $cc );

			return $cc;
		}
	}

	$cc = 'US';

	return $cc;
}

/**
 * @return Mobile_Validator
 */
function mobile_validator() {
	global $groundhogg_mobile_validator;

	if ( ! $groundhogg_mobile_validator instanceof Mobile_Validator ) {
		$groundhogg_mobile_validator = new Mobile_Validator();
	}

	return $groundhogg_mobile_validator;
}

/**
 * Validate a mobile number
 *
 * @param        $number       string
 * @param string $country_code the country code of the supposed contact
 * @param bool   $with_plus    whether to return with the + or not
 *
 * @return bool|string
 */
function validate_mobile_number( $number, $country_code = '', $with_plus = true ) {

	// Remove non-digits
	$number = preg_replace( "/[^0-9]/", "", $number );

	// Keep initial number
	$initial = $number;

	if ( ! $country_code ) {
		$country_code = get_default_country_code();
	}

	if ( ! number_has_country_code( $number ) ) {
		$number = \Groundhogg\mobile_validator()->normalize( $number, $country_code );

		// Try neighboring country
		if ( empty( $number ) ) {
			switch ( $country_code ) {
				case 'US':
					$number = \Groundhogg\mobile_validator()->normalize( $number, 'CA' );
					break;
				case 'CA':
					$number = \Groundhogg\mobile_validator()->normalize( $number, 'US' );
					break;
			}
		}
	}

	// Unable to validate number, could be because of a mismatch of country code to number
	if ( empty( $number ) ) {
		return $initial;
	}

	// Number may come from validator meaning it will be in array
	if ( is_array( $number ) ) {
		$number = $number[0];
	}

	// Add plus to string if not there
	if ( $with_plus ) {
		if ( strpos( $number, '+' ) === false ) {
			$number = '+' . $number;
		}
		// Remove plus from string
	} else {
		$number = str_replace( '+', '', $number );
	}

	return $number;
}

/**
 * Check if the number has a specific country code.
 *
 * @param string $number
 *
 * @return bool
 */
function number_has_country_code( $number = '' ) {
	if ( ! $number ) {
		return false;
	}

	$iso3166 = \Groundhogg\mobile_validator()->maybe_get_iso3166_by_phone( $number );

	// If found ISO than number has country code.
	return ! empty( $iso3166 );
}

/**
 * Runs a contact's mobile number though the validation function and updates it if it's different from the original
 * Run this after most contact creation opportunities
 *
 * @param $contact Contact
 *
 * @return void
 */
function maybe_validate_and_update_mobile_number( $contact ) {

	$contact = get_contactdata( $contact );

	if ( ! is_a_contact( $contact ) ) {
		return;
	}

	$to           = $contact->get_mobile_number();
	$country_code = $contact->get_meta( 'country' );

	if ( ! $to || ! $country_code ) {
		return;
	}

	// Is e164 format already
	if ( preg_match( '/^\+[1-9]\d{1,14}$/', $to ) ) {
		return;
	}

	$validated = validate_mobile_number( $to, $country_code );

	if ( $validated !== $to && $validated ) {
		$contact->update_meta( 'mobile_phone', $validated );
	}
}

// Webhooks, integrations
add_action( 'groundhogg/generate_contact_with_map/after', __NAMESPACE__ . '\maybe_validate_and_update_mobile_number', 99, 1 );
// Admin
add_action( 'groundhogg/admin/contact/save', __NAMESPACE__ . '\maybe_validate_and_update_mobile_number', 99, 1 );
// API
add_action( 'groundhogg/api/contact/created', __NAMESPACE__ . '\maybe_validate_and_update_mobile_number', 99, 1 );
add_action( 'groundhogg/api/contact/updated', __NAMESPACE__ . '\maybe_validate_and_update_mobile_number', 99, 1 );

/**
 * Get an error from an uploaded file.
 *
 * @param $file
 *
 * @return bool|WP_Error
 */
function get_upload_wp_error( $file ) {
	if ( ! is_array( $file ) ) {
		return new WP_Error( 'not_a_file', 'No file was provided.' );
	}

	// no Error
	if ( absint( $file['error'] ) === UPLOAD_ERR_OK ) {
		return false;
	}

	if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
		return new WP_Error( 'upload_error', 'File is not uploaded.' );
	}

	switch ( $file['error'] ) {
		case UPLOAD_ERR_INI_SIZE:
			$message = "The uploaded file exceeds the upload_max_filesize directive in php.ini";
			break;
		case UPLOAD_ERR_FORM_SIZE:
			$message = "The uploaded file exceeds the MAX_FILE_SIZE directive that was specified in the HTML form";
			break;
		case UPLOAD_ERR_PARTIAL:
			$message = "The uploaded file was only partially uploaded";
			break;
		case UPLOAD_ERR_NO_FILE:
			$message = "No file was uploaded";
			break;
		case UPLOAD_ERR_NO_TMP_DIR:
			$message = "Missing a temporary folder";
			break;
		case UPLOAD_ERR_CANT_WRITE:
			$message = "Failed to write file to disk";
			break;

		case UPLOAD_ERR_EXTENSION:
			$message = "File upload stopped by extension";
			break;
		default:
			$message = "Unknown upload error";
			break;
	}

	return new WP_Error( 'upload_error', $message, $file );
}

/**
 * Whether the guided setup is finished or not.
 *
 * @return mixed
 */
function guided_setup_finished() {

	if ( is_white_labeled() ) {
		return true;
	}

	return (bool) Plugin::$instance->settings->get_option( 'gh_guided_setup_finished', false );
}

/**
 * Convert a multi-dimensional array into a single-dimensional array.
 *
 * @param array $array The multi-dimensional array.
 *
 * @return array
 * @author Sean Cannon, LitmusBox.com | seanc@litmusbox.com
 */
function array_flatten( $array ) {
	if ( ! is_array( $array ) ) {
		return false;
	}
	$result = array();
	foreach ( $array as $key => $value ) {
		if ( is_array( $value ) ) {
			$result = array_merge( $result, array_flatten( $value ) );
		} else {
			$result[ $key ] = $value;
		}
	}

	return $result;
}

/**
 * Whether the SMS plugin is active. For backwards compatibility
 *
 * @return bool
 */
function is_sms_plugin_active() {
	return defined( 'GROUNDHOGG_SMS_VERSION' );
}

/**
 * Checks if Groundhogg pro features are installed.
 *
 * @return bool
 */
function is_pro_features_active() {
	return defined( 'GROUNDHOGG_PRO_VERSION' );
}

/**
 * Fetches the master license, if one is available
 *
 * @return string
 */
function get_master_license() {
	return License_Manager::get_master_license();
}

/**
 * Checks if the Groundhogg helper plugin is installed
 *
 * @return bool
 */
function is_helper_plugin_installed() {
	return defined( 'GROUNDHOGG_HELPER_VERSION' );
}

/**
 * If the current customer has access to premium features...
 *
 * Will return true if the `Groundhogg - Helper` is installed (has a plan license)
 * or if `Groundhogg - Advanced Features` is installed (probably has a license)
 *
 * @return bool
 */
function has_premium_features() {
	return defined( 'GROUNDHOGG_HELPER_VERSION' ) || defined( 'GROUNDHOGG_PRO_VERSION' ) || get_master_license() !== false || is_white_labeled();
}

add_action( 'admin_menu', function () {

	if ( ! current_user_can( 'edit_contacts' ) ) {
		return;
	}

	global $submenu;

	$groundhogg = get_array_var( $submenu, 'groundhogg' );

	if ( ! $groundhogg ) {
		return;
	}

	foreach ( $groundhogg as &$li ) {
		$li[4] = $li[2];
	}

	$submenu['groundhogg'] = $groundhogg;

}, 99999999 );

/**
 * Menu styles when plugin is not white labelled
 *
 * @return void
 */
function maybe_print_menu_styles() {

    $unread = notices()->count_unread();

	?>
    <style>

        <?php if ( $unread > 0 ): ?>
        .unread-notices::after {
            content: '<?php echo esc_attr( $unread ) ?>' !important;
        }

        <?php endif; ?>

        #wp-admin-bar-top-secondary #wp-admin-bar-groundhogg.groundhogg-admin-bar-menu .ab-item {
            display: flex;
            align-items: center;
            cursor: pointer;
            /*padding: 3px;*/
            /*box-sizing: border-box;*/
        }

        #adminmenu #toplevel_page_groundhogg a.gh_go_pro .dashicons {
            font-size: 18px;
            margin-right: 8px;
        }

        #adminmenu #toplevel_page_groundhogg a.gh_go_pro {
            color: #FFF;
            font-weight: bold;
            display: inline-block;
            width: calc(100% - 44px);
            background: #dc741b;
            border-radius: 3px;
        }

        #adminmenu #toplevel_page_groundhogg a.gh_go_pro:hover {
            background: #eb7c1e;
        }

        #adminmenu #toplevel_page_groundhogg li.gh_go_pro {
            text-align: center;
        }

        #adminmenu #toplevel_page_groundhogg li.gh_funnels:before,
        #adminmenu #toplevel_page_groundhogg li.gh_events:before,
        #adminmenu #toplevel_page_groundhogg li.gh_go_pro:before,
        #adminmenu #toplevel_page_groundhogg li.gh_contacts:before {
            background: #b4b9be;
            content: "";
            display: block;
            height: 1px;
            margin: 5px 0;
            width: 100%;
            opacity: .4;
        }

        #adminmenu #toplevel_page_groundhogg li.gh_go_pro:before {
            margin-bottom: 8px;
        }
    </style>
	<?php
}

add_action( 'admin_print_styles', __NAMESPACE__ . '\maybe_print_menu_styles' );

/**
 * Allow funnel files to be uploaded
 */
function allow_funnel_uploads() {
	add_filter( 'mime_types', __NAMESPACE__ . '\_allow_funnel_uploads' );
}

/**
 * Allow .funnel files to be uploaded
 *
 * @param $mimes
 *
 * @return mixed
 */
function _allow_funnel_uploads( $mimes ) {
	$mimes['funnel'] = 'text/plain';

	return $mimes;
}

/**
 * Check if all the items in the given array are in a dataset.
 *
 * @param $items   array
 * @param $dataset array
 *
 * @return bool
 */
function has_all( $items = [], $dataset = [] ) {
	if ( ! is_array( $items ) || ! is_array( $dataset ) ) {
		return false;
	}

	// if empty then automatically true
	if ( empty( $items ) ) {
		return true;
	}

	// If the count of intersect is the same as $items then all the items are in the dataset
	return count( array_intersect( $items, $dataset ) ) === count( $items );
}

/**
 * If WP CRON is not
 */
function fallback_disable_wp_cron() {
	if ( ! defined( 'DISABLE_WP_CRON' ) && is_option_enabled( 'gh_disable_wp_cron' ) ) {
		define( 'DISABLE_WP_CRON', true );
		define( 'GH_SHOW_DISABLE_WP_CRON_OPTION', true );
	}
}

// Before wp_cron is added.
add_action( 'init', __NAMESPACE__ . '\fallback_disable_wp_cron', 1 );

/**
 * Is the current hosting provider wpengine?
 *
 * @return bool
 */
function is_wpengine() {
	return defined( 'WPE_PLUGIN_BASE' );
}

/**
 * Renamed the function for better clarity
 *
 * @return bool|\WP_User
 */
function get_primary_user() {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- no dynamic content here
	_doing_it_wrong( 'get_primary_user', "Use <code>get_primary_owner</code> instead.", GROUNDHOGG_VERSION );

	return get_primary_owner();
}

/**
 * Get the primary user.
 *
 * @return bool|\WP_User
 */
function get_primary_owner() {

	static $user, $primary_user_id;

	if ( is_a( $user, '\WP_User' ) ) {
		return $user;
	}

	$primary_user_id = absint( get_option( 'gh_primary_user', 1 ) );

	if ( ! $primary_user_id ) {
		return false;
	}

	$user = get_userdata( $primary_user_id );

	/**
	 * Filter the primary owner
	 *
	 * @param $user \WP_User
	 */
	return apply_filters( 'groundhogg/primary_owner', $user );
}

/**
 * Get the ID of the default owner
 *
 * @return false|int
 */
function get_primary_owner_id() {

	$owner = get_primary_owner();

	if ( ! $owner || ! is_a( $owner, \WP_User::class ) ) {
		return false;
	}

	return $owner->ID;
}

/**
 * Whether experimental features are enabled.
 *
 * @return bool
 */
function use_experimental_features() {
	return is_option_enabled( 'gh_enable_experimental_features' );
}

/**
 * Return the micro seconds of micro time as a float.
 *
 * @return float
 */
function micro_seconds() {
	$secs = explode( ' ', microtime() );

	return floatval( $secs[0] );
}

/**
 * @param bool $formatted if true will add 'px' to end
 *
 * @return mixed|void
 */
function get_default_email_width( $formatted = false ) {
	$width = absint( apply_filters( 'groundhogg/email_template/width', get_option( 'get_default_email_width', 580 ) ) );
	$width = ! $formatted ? $width : $width . 'px';

	return $width;
}

/**
 * Ge the user's test email address
 *
 * @param int $user_id
 *
 * @return mixed|string
 */
function get_user_test_email( $user_id = 0 ) {
	if ( ! $user_id && is_user_logged_in() ) {
		$user_id = get_current_user_id();
	}

	$email = get_user_meta( $user_id, 'preferred_test_email', true );

	return is_email( $email ) ? $email : wp_get_current_user()->user_email;
}

/**
 * Update a user's preferred test email address.
 *
 * @param string $email
 * @param int    $user_id
 *
 * @return bool|int
 */
function set_user_test_email( $email = '', $user_id = 0 ) {
	if ( ! $user_id && is_user_logged_in() ) {
		$user_id = get_current_user_id();
	}

	if ( ! $user_id || ! is_email( $email ) ) {
		return false;
	}

	return update_user_meta( $user_id, 'preferred_test_email', $email );
}

/**
 * Whether the gh-cron file was installed
 *
 * @return bool
 */
function gh_cron_installed() {
	return file_exists( ABSPATH . 'gh-cron.php' );
}

/**
 * Install the GH cron file
 *
 * @return bool
 */
function install_gh_cron_file() {

	$gh_cron_php = files()->get_contents( GROUNDHOGG_PATH . 'gh-cron.txt' );
	$bytes       = files()->put_contents( ABSPATH . 'gh-cron.php', $gh_cron_php );

	return (bool) $bytes;
}

/**
 * Remove the gh-cron.php file.
 *
 * @return bool
 */
function uninstall_gh_cron_file() {
	return wp_delete_file( ABSPATH . 'gh-cron.php' );
}

/**
 * Get an event from the event history table by referencing its ID from the event queue
 *
 * @param $queued_id int
 *
 * @return bool|Event
 */
function get_event_by_queued_id( $queued_id ) {

	if ( ! $queued_id ) {
		return false;
	}

	$event = new Event( absint( $queued_id ), 'events', 'queued_id' );

	if ( ! $event->exists() ) {
		return false;
	}

	return $event;
}

/**
 * Get an event from the event history table by referencing its ID from the event queue
 *
 * @param $event_id int
 *
 * @return bool|Event
 */
function get_queued_event_by_id( $event_id ) {

	$event = new Event( absint( $event_id ), 'event_queue', 'ID' );

	if ( ! $event->exists() ) {
		return false;
	}

	return $event;
}

/**
 * Add an event to the event queue.
 *
 * @param $args
 *
 * @return bool|Event
 */
function enqueue_event( $args ) {

	$args = wp_parse_args( $args, [
		'time' => time(),
	] );

	$event_id = db()->event_queue->add( $args );

	if ( ! $event_id ) {
		return false;
	}

	return get_queued_event_by_id( $event_id );
}

/**
 * Generate a referer hash string
 *
 * @param $referer
 *
 * @return false|string
 */
function generate_referer_hash( $referer ) {
	return substr( md5( $referer ), 0, 20 );
}

/**
 * Converts a date to an int
 *
 * @param $date
 *
 * @return false|int
 */
function date_as_int( $date ) {
	return is_numeric( $date ) ? absint( $date ) : strtotime( $date );
}

/**
 * @param $time
 *
 * @return int
 */
function convert_to_local_time( $time ) {
	return Plugin::$instance->utils->date_time->convert_to_local_time( $time );
}

/**
 * @param $time
 *
 * @return int
 */
function convert_to_utc_0( $time ) {
	return Plugin::$instance->utils->date_time->convert_to_utc_0( $time );
}

/**
 * Retrieve an array of roles that have the view_contacts cap
 *
 * @return array|mixed
 */
function get_owner_roles() {

	static $roles;

	if ( ! empty( $roles ) ) {
		return $roles;
	}

	$roles = [];

	foreach ( wp_roles()->roles as $role_slug => $role ) {
		if ( isset_not_empty( $role['capabilities'], 'view_contacts' ) ) {
			$roles[] = $role_slug;
		}
	}

	if ( empty( $roles ) ) {
		return Main_Roles::get_owner_roles();
	}

	return $roles;
}

/**
 * Get an array of all the valid owners on the site
 *
 * @return \WP_User[]
 */
function get_owners() {

	static $users;

	if ( empty( $users ) ) {
		// Check option cache first
		$cached_users = get_option( 'gh_owners' );

		if ( is_array( $cached_users ) && ! empty( $cached_users ) ) {
			$users = array_filter( array_map( 'get_userdata', wp_parse_id_list( $cached_users ) ) );
		} else {
			$users = get_users( [ 'role__in' => get_owner_roles() ] );

			$user_ids = array_map( function ( $user ) {
				return $user->ID;
			}, $users );

			update_option( 'gh_owners', $user_ids );
		}
	}

    // if the current user is logged in and can view contacts, let's make them the first item so they show first in dropdowns
    if ( current_user_can('view_contacts') ) {
        $users = array_filter( $users, fn( $user ) => $user->ID !== get_current_user_id() );
        array_unshift( $users, wp_get_current_user() );
    }

	return apply_filters( 'groundhogg/owners', $users );
}

/**
 * If a given user has a team
 *
 * @param int|\WP_User $user
 *
 * @return bool
 */
function has_team( $user = 0 ) {
	return Main_Roles::is_sales_manager( $user ) && count( get_team_ids( $user ) ) > 0;
}

/**
 * Get the team list of users, there first item should be the user
 *
 * @param  int|\WP_User  $user
 *
 * @return \WP_User[] list of WP_User or empty array if no team
 */
function get_team( $user = 0 ) {
	return array_map( fn( $user_id ) => get_userdata( $user_id ), get_team_ids( $user ) );
}

/**
 * Get the list of assigned owners for a team lead
 * if no team is assigned for the user, return an empty array
 * if there is a team, return the list of IDs inclusive of the user
 * Unless filtered, the first item will allways be the users ID
 *
 * @param  int|\WP_User  $user
 *
 * @return int[]
 */
function get_team_ids( $user = 0 ){

	if ( is_a( $user, '\WP_User' ) ) {
		$user_id = $user->ID;
	} else if ( is_numeric( $user ) && $user ) {
		$user_id = absint( $user );
	} else {
		$user_id = get_current_user_id();
	}

    // must be at least a sales manager
    if ( ! Main_Roles::is_sales_manager( $user_id ) ) {
        return [];
    }

	$owner_ids = get_user_meta( $user_id, 'gh_sales_team_ids', true );

    // if no team is assigned, then should return empty so they can see all contacts
    if ( empty( $owner_ids ) ){
        return [];
    }

    // double check in case permissions change
    $owner_ids = array_filter( wp_parse_id_list( $owner_ids ), fn( $user_id ) => user_can( $user_id, 'view_contacts' ) );

    // make sure the user is part of their team
	array_unshift( $owner_ids, $user_id );

	/**
	 * Filter the sales team belonging to a specific sales manager
	 */
    return apply_filters( 'groundhogg/sales_team', $owner_ids );
}

/**
 * Check if an owner belongs to the team of a given user
 *
 * @param int $owner_id then owner to check
 * @param int $team_owner_id the team owner
 *
 * @return bool true, if the given user does not have a team OR if the given owner is in the team. false, if the owner is not in the team
 */
function owner_in_team( int $owner_id, int $team_owner_id = 0 ) {

    if ( ! $team_owner_id ){
	    $team_owner_id = get_current_user_id();
    }

    $team = get_team_ids( $team_owner_id );

    if ( empty( $team ) ){
        return true;
    }

	return in_array( $owner_id, $team );
}


/**
 * Shorthand for number formatting
 *
 * @param     $number
 * @param int $decimals
 *
 * @return string
 */
function _nf( $number, $decimals = 0 ) {
	return number_format_i18n( $number, $decimals );
}

/**
 * Whether Groundhogg is network active or not.
 *
 * @return bool
 */
function is_groundhogg_network_active() {
	if ( ! is_multisite() ) {
		return false;
	}

	$plugins = get_site_option( 'active_sitewide_plugins' );

	if ( isset( $plugins['groundhogg/groundhogg.php'] ) ) {
		return true;
	}

	return false;
}

/**
 * Do an action after a contact has been created or updated
 *
 * @param int|Contact|Email $contact
 * @param string            $hook
 *
 * @return bool
 */
function contact_action( $contact = 0, $hook = 'created' ) {

	if ( ! $contact ) {
		return false;
	} else if ( ! $contact instanceof Contact ) {
		$contact = get_contactdata( $contact );
	}

	do_action( "groundhogg/contact/{$hook}", $contact );

	return true;
}

/**
 * Whether the content has replacements in it.
 *
 * @param $content
 *
 * @return false|int
 */
function has_replacements( $content ) {
	return preg_match( Replacements::PATTERN, $content );
}

/**
 * @param $contact Contact|mixed
 *
 * @return bool
 */
function is_a_contact( $contact ): bool {
	return is_a( $contact, Contact::class );
}

/**
 * Whether the given user is a user
 *
 * @param $user
 *
 * @return bool
 */
function is_a_user( $user ): bool {
	return is_a( $user, \WP_User::class );
}

/**
 * Standardize the hasher
 *
 * @return mixed|PasswordHash
 */
function pass_hasher() {
	static $hasher;
	if ( $hasher ) {
		return $hasher;
	}

	if ( ! class_exists( '\PasswordHash' ) ) {
		require_once ABSPATH . WPINC . '/class-phpass.php';
	}

	$hasher = new \PasswordHash( 8, true );

	return $hasher;
}

/**
 * What a permissions key is hashed as. An auto_login key signs in as the contact's linked user,
 * so it is bound to the user the contact was linked to when the key was made. Linking the contact
 * to someone else later, however that happens, leaves the key unable to sign anyone in.
 *
 * @param string  $key
 * @param Contact $contact
 * @param string  $usage
 *
 * @return string
 */
function permissions_key_secret( $key, $contact, $usage ) {

	if ( $usage !== 'auto_login' ) {
		return $key;
	}

	return $key . '|' . $contact->get_user_id();
}

/**
 * The contact meta that revokes a contact's signed permissions keys. Its value is signed into every key, so changing it
 * breaks every key made before. See invalidate_contact_permissions_keys().
 */
const PERMISSIONS_KEYS_VERSION_META = 'permissions_keys_version';

/**
 * How many bytes of the signature a signed permissions key keeps, the same as the links that track an email
 */
const PERMISSIONS_KEY_SIGNATURE_LENGTH = 16;

/**
 * Whether a permissions key is stored in the permissions_keys table, or signed and not stored at all.
 *
 * Most keys are signed: the key carries its expiry and a signature over the contact, what it's for, when it expires and
 * the contact's email address, so a key costs nothing to make and nothing is written for keys nobody uses, which is most
 * of them. Every marketing email carries one in its List-Unsubscribe header.
 *
 * Two kinds are still stored:
 * - auto_login, because it signs someone in. A signature can be made by anyone who can read the site's secret from the
 *   database, a stored hash can't be turned back into a key.
 * - keys deleted after use, because a signature can't remember it was used.
 *
 * @param string $usage
 * @param bool   $delete_after_use
 *
 * @return bool
 */
function permissions_key_is_stored( $usage, $delete_after_use = false ) {
	return $usage === 'auto_login' || $delete_after_use;
}

/**
 * What a signed permissions key signs. The contact's email address is in it, so changing the address breaks the keys
 * sent to the old one, and so is the contact's keys version, so invalidate_contact_permissions_keys() can break the rest.
 *
 * @param Contact $contact
 * @param string  $usage
 * @param int     $expires unix time
 *
 * @return string
 */
function signed_permissions_key_payload( $contact, $usage, $expires ) {
	return implode( '|', [
		'pk',
		$contact->get_id(),
		sanitize_key( $usage ),
		$expires,
		strtolower( $contact->get_email() ),
		(string) $contact->get_meta( PERMISSIONS_KEYS_VERSION_META ),
	] );
}

/**
 * Make a signed permissions key. It is the expiry in base 36 followed by 32 hex characters of signature, only letters
 * and numbers, so it fits anywhere a stored key did, like the path of the one-click unsubscribe URL.
 *
 * @param Contact $contact
 * @param string  $usage
 * @param int     $expires unix time
 *
 * @return string
 */
function signed_permissions_key( $contact, $usage, $expires ) {
	return base_convert( (string) $expires, 10, 36 ) . bin2hex( compute_signature( signed_permissions_key_payload( $contact, $usage, $expires ), PERMISSIONS_KEY_SIGNATURE_LENGTH ) );
}

/**
 * Check a signed permissions key
 *
 * @param string  $key
 * @param Contact $contact
 * @param string  $usage
 *
 * @return bool|null null when the key isn't a signed key at all, so it can be looked for in the table
 */
function check_signed_permissions_key( $key, $contact, $usage ) {

	if ( ! preg_match( '/^([0-9a-z]{1,12})([0-9a-f]{' . ( PERMISSIONS_KEY_SIGNATURE_LENGTH * 2 ) . '})$/', $key, $matches ) ) {
		return null;
	}

	// Stored kinds are never signed, so a signature for one is not accepted
	if ( permissions_key_is_stored( $usage ) ) {
		return false;
	}

	$expires = (int) base_convert( $matches[1], 36, 10 );

	if ( $expires <= time() ) {
		return false;
	}

	$expected = bin2hex( compute_signature( signed_permissions_key_payload( $contact, $usage, $expires ), PERMISSIONS_KEY_SIGNATURE_LENGTH ) );

	return hash_equals( $expected, $matches[2] );
}

/**
 * Generate a key which can be used to perform high level operations that requires a level of authentication
 * For example change email preferences or auto-login.
 *
 * Most keys are signed and not stored, see permissions_key_is_stored().
 *
 * @param bool      $contact          Contact
 * @param string    $usage            what they key should be used for
 * @param float|int $expiration       the time at which the key expires
 * @param bool      $delete_after_use whether to delete the key once it's been used
 *
 * @return bool
 */
function generate_permissions_key( $contact = false, $usage = 'preferences', $expiration = WEEK_IN_SECONDS, $delete_after_use = false ) {

	$contact = $contact ?: get_contactdata();

	if ( ! is_a_contact( $contact ) ) {
		return false;
	}

	if ( ! permissions_key_is_stored( $usage, $delete_after_use ) ) {

		$key = signed_permissions_key( $contact, $usage, time() + $expiration );

		add_redaction( $key );

		return $key;
	}

	// Cache key is a combo of the contact ID and the usage case, and the linked user an auto_login key is bound to
	$cache_key = $contact->get_id() . ':' . $usage . ':' . $expiration;

	if ( $usage === 'auto_login' ) {
		$cache_key .= ':' . $contact->get_user_id();
	}

	// If a key was already created for the given contact within the current runtime
	$key = wp_cache_get( $cache_key, 'permissions_keys', false, $found );

	// use it instead of creating a new one
	if ( $found ) {

		// The redactor is reset for every event, so a key served from the cache has to be registered again
		add_redaction( $key );

		return $key;
	}

	$key = wp_generate_password( 20, false );

	add_redaction( $key );

	// Generate the permissions_key
	get_db( 'permissions_keys' )->add( [
		'contact_id'       => $contact->get_id(),
		'usage_type'       => sanitize_key( $usage ),
		'permissions_key'  => pass_hasher()->HashPassword( permissions_key_secret( $key, $contact, $usage ) ),
		'delete_after_use' => $delete_after_use,
		'expiration_date'  => Ymd_His( time() + $expiration )
	] );

	// set the key for the given contact in the cache
	wp_cache_set( $cache_key, $key, 'permissions_keys', MINUTE_IN_SECONDS );

	return $key;
}

/**
 * Invalidate the permissions keys for a specific contact
 *
 * Signed keys aren't stored, so they are broken by changing the contact's keys version instead. That breaks the signed
 * keys of every usage, not only the one given.
 *
 * @param Contact $contact
 * @param         $usage
 *
 * @return bool
 */
function invalidate_contact_permissions_keys( Contact $contact, string $usage = '' ) {

	if ( empty( $usage ) || ! permissions_key_is_stored( $usage ) ) {
		$contact->update_meta( PERMISSIONS_KEYS_VERSION_META, wp_generate_password( 8, false ) );
	}

	$query = [
		'contact_id' => $contact->get_id()
	];

	if ( ! empty( $usage ) ) {
		$query['usage_type'] = $usage;
	}

	return get_db( 'permissions_keys' )->delete( $query );
}

/**
 * If the user_id or email address is changed, invalidate existing permissions keys for that contact.
 *
 * @param int     $id
 * @param array   $updated
 * @param Contact $contact
 * @param array   $old
 *
 * @return void
 */
function maybe_invalidate_permissions_keys_when_contact_updated( $id, $updated, $contact, $old ) {

	// All permissions keys
	if ( isset( $updated['email'] ) && $updated['email'] !== $old['email'] ) {
		invalidate_contact_permissions_keys( $contact );

		return;
	}

	// If the user_id was updated, only invalidate permissions keys for auto login
	if ( isset( $updated['user_id'] ) && $updated['user_id'] !== $old['user_id'] ) {
		invalidate_contact_permissions_keys( $contact, 'auto_login' );
	}
}

add_action( 'groundhogg/contact/post_update', __NAMESPACE__ . '\maybe_invalidate_permissions_keys_when_contact_updated', 10, 4 );

/**
 * Check the validity of a permissions key
 *
 * @param        $key     string
 * @param string $usage   string
 * @param bool   $contact Contact
 *
 * @return bool
 */
function check_permissions_key( $key, $contact = false, $usage = 'preferences' ) {

	$contact = $contact ?: get_contactdata();

	if ( ! is_a_contact( $contact ) || empty( $key ) || ! is_string( $key ) ) {
		return false;
	}

	$signed = check_signed_permissions_key( $key, $contact, $usage );

	if ( $signed !== null ) {
		return $signed;
	}

	// Stored keys, and keys made before keys were signed
	$keys = get_db( 'permissions_keys' )->query( [
		'where' => [
			[ 'contact_id', '=', $contact->get_id() ],
			[ 'usage_type', '=', $usage ],
			[ 'expiration_date', '>', date( 'Y-m-d H:i:s' ) ],
		]
	] );

	if ( empty( $keys ) ) {
		return false;
	}

	$secret = permissions_key_secret( $key, $contact, $usage );

	foreach ( $keys as $permissions_key ) {
		if ( pass_hasher()->CheckPassword( $secret, $permissions_key->permissions_key ) ) {

			// Maybe delete after
			if ( $permissions_key->delete_after_use ) {
				get_db( 'permissions_keys' )->delete( $permissions_key->ID );
			}

			return true;
		}
	}

	return false;
}

/**
 * Wrapper for `permissions_key_url()` which will give a permissions key link
 * if an email is sending or the current logged-in user and the tracking cookie of the contact match up
 *
 *
 * @param $url
 * @param $contact
 * @param $usage
 * @param $expiration
 * @param $delete_after_use
 *
 * @return mixed|string
 */
function maybe_permissions_key_url( $url, $contact, $usage = 'preferences', $expiration = WEEK_IN_SECONDS, $delete_after_use = false ) {

	// Outside of sending, the key is only for the visitor's own contact, not for any contact being rendered
	if ( is_sending() || ( current_contact_and_logged_in_user_match() && is_a_contact( $contact ) && $contact->get_id() === get_contactdata()->get_id() ) ) {

		Email_Logger::email_is_sensitive();

		return permissions_key_url( $url, $contact, $usage, $expiration, $delete_after_use );
	}

	return $url;
}

/**
 * Adds params to the url for failsafe tracking if for whatever reason the tracking links aren't working.
 *
 * @param string  $url
 * @param Contact $contact
 *
 * @return string
 */
function add_failsafe_tracking_params( string $url, Contact $contact ) {

	$params = [
		'gi' => base64url_encode( encrypt( $contact->get_email() ) )
	];

	if ( the_email() && is_sending() && the_email()->get_event() && the_email()->get_event()->exists() ) {
		$params['ge'] = dechex( the_email()->get_event()->get_id() );
	} else if ( Event_Queue::is_processing() ) {
		$params['ge'] = dechex( \Groundhogg\event_queue()->get_current_event()->get_id() );
	}

	return add_query_arg( $params, $url );
}

/**
 * Generate a URL with the permissions key on it.
 *
 * @param string    $url              the url to append the key to
 * @param Contact   $contact          the contact the key is to be created for
 * @param string    $usage            the usage type for the key
 * @param float|int $expiration       the expiration time of the key in seconds, defaults to a week since the common use is for the preferences center.
 * @param bool      $delete_after_use whether the key should be delete after it is used.
 *
 * @return string
 */
function permissions_key_url( $url, $contact, $usage = 'preferences', $expiration = WEEK_IN_SECONDS, $delete_after_use = false ) {
	return add_query_arg( [
		'pk' => generate_permissions_key( $contact, $usage, $expiration, $delete_after_use ),
	], $url );
}

/**
 * Generate a confirmation URL
 *
 * @param $contact
 *
 * @return mixed|void
 */
function confirmation_url( $contact ) {
	$url = managed_page_url( 'preferences/confirm/' );

	// create permissions url
	$url = permissions_key_url( $url, $contact, 'preferences' );

	$url = add_failsafe_tracking_params( $url, $contact );

	return apply_filters( 'groundhogg/confirmation_url', $url, $contact );
}

/**
 * Generate an unsubscribe URL
 *
 * @param $contact
 *
 * @return mixed|void
 */
function unsubscribe_url( $contact ) {
	$url = managed_page_url( is_option_enabled( 'gh_enable_one_click_unsubscribe' ) ? 'preferences/unsubscribe' : 'preferences/manage' );

	// create permissions url
	$url = permissions_key_url( $url, $contact, 'preferences' );

	$url = add_failsafe_tracking_params( $url, $contact );

	return apply_filters( 'groundhogg/unsubscribe_url', $url, $contact );
}

/**
 * @param $usage
 *
 * @return bool|mixed
 */
function get_permissions_key_cookie( $usage ) {
	$cookie = 'gh-permissions-key';

	if ( $usage ) {
		$cookie .= '-' . $usage;
	}

	return get_cookie( $cookie );
}

/**
 * @param $key
 * @param $usage
 *
 * @return void
 */
function set_permissions_key_cookie( $key, $usage = '' ) {

	$cookie = 'gh-permissions-key';

	if ( $usage ) {
		$cookie .= '-' . $usage;
	}

	set_cookie( $cookie, $key, HOUR_IN_SECONDS );
}

/**
 * Get the permissions key
 * if one is not available return false
 * Will set the permissions key cookie if the key is found in the URL
 *
 * @return string|false
 */
function get_permissions_key( $usage = '', $set_cookie = false ) {

	// Try to get from URL
	$permissions_key = get_url_var( 'pk' );

	if ( $permissions_key ) {

		// if we also want to set it as the cookie
		if ( $set_cookie ) {
			set_permissions_key_cookie( $permissions_key, $usage );
		}

		return $permissions_key;
	}

	// Try to get from cookies
	return get_permissions_key_cookie( $usage );
}

/**
 * Same as preg_quote but not some characters
 *
 * @param       $str
 * @param array $except
 * @param null  $delim
 *
 * @return mixed|string
 */
function preg_quote_except( $str, $except = [], $delim = null ) {
	$str = preg_quote( $str, $delim );

	if ( empty( $except ) ) {
		return $str;
	}

	for ( $i = 0; $i < count( $except ); $i ++ ) {
		$from[] = '\\' . $except[ $i ];
		$to[]   = $except[ $i ];
	}

	return str_replace( $from, $to, $str );
}

/**
 * Get the regex for URLs to ignore tracking
 *
 * @param array $exclusions
 *
 * @return false|string
 */
function get_url_exclusions_regex( $exclusions = [] ) {
	static $exclusions_regex;

	if ( ! $exclusions_regex ) {

		$exclusions = get_option( 'gh_url_tracking_exclusions' );

		if ( ! is_array( $exclusions ) ) {
			$exclusions = explode( PHP_EOL, $exclusions );
		}

		if ( empty( $exclusions ) ) {
			return false;
		}

		$exclusions = array_map( function ( $exclusion ) {
			return preg_quote_except( trim( $exclusion ), [ '$', '^' ] );
		}, array_filter( $exclusions ) );

		$exclusions_regex = implode( '|', $exclusions );
	}

	return ! empty( $exclusions_regex ) ? "@$exclusions_regex@" : false;
}

/**
 * Check whether a specific URL is to be excluded from click tracking.
 *
 * @param       $url
 *
 * @param array $exclusions
 *
 * @return false|int
 */
function is_url_excluded_from_tracking( $url, $exclusions = [] ) {

	$exclusions_regex = get_url_exclusions_regex( $exclusions );

	$matched = $exclusions_regex !== false ? preg_match( $exclusions_regex, $url ) : false;

	return apply_filters( 'groundhogg/is_url_excluded_from_tracking', $matched, $url, $exclusions_regex );
}

/**
 * Whether the tracking precedence option is enabled.
 *
 * @return mixed|void
 */
function is_ignore_user_tracking_precedence_enabled() {
	return apply_filters( 'groundhogg/tracking/ignore_user_precedence', is_option_enabled( 'gh_ignore_user_precedence' ) );
}

/**
 * Check if a contact and a user match
 *
 * @param $contact Contact|int
 * @param $user    \WP_User|int
 *
 * @return bool
 */
function contact_and_user_match( $contact = false, $user = false ) {

	$contact = get_contactdata( $contact );

	if ( ! is_a_contact( $contact ) ) {
		return false;
	}

	if ( is_int( $user ) ) {
		$user = get_userdata( $user );
	} else if ( ! $user ) {
		$user = wp_get_current_user();
	}

	if ( ! is_a_user( $user ) ) {
		return false;
	}

	return $contact->get_email() === $user->user_email;
}

/**
 * Whether the current user matches the current contact with the same email address.
 *
 * @return bool
 */
function current_contact_and_logged_in_user_match() {

	if ( ! is_user_logged_in() || ! get_contactdata() ) {
		return false;
	}

	return contact_and_user_match( get_contactdata(), wp_get_current_user() );
}

/**
 * Whether the current request is allowed to link a contact record to the given WP user.
 *
 * A linked contact is what the auto-login route signs in as, so this is an account-level
 * permission and not just a contact one. Allowed when unlinking, when there is no logged-in
 * user (cron, CLI, registration hooks), when linking to yourself, or when you can edit that user.
 *
 * @param int $user_id
 *
 * @return bool
 */
function can_link_contact_to_user( $user_id ) {

	$user_id = absint( $user_id );

	// Unlinking
	if ( ! $user_id ) {
		return true;
	}

	if ( ! get_userdata( $user_id ) ) {
		return false;
	}

	$can = ! is_user_logged_in()
	       || get_current_user_id() === $user_id
	       || current_user_can( 'edit_user', $user_id );

	return (bool) apply_filters( 'groundhogg/contact/can_link_to_user', $can, $user_id );
}

/**
 * Fix nested P tags caused by formatted replacements.
 *
 * @param $content
 *
 * @return string|string[]|null
 */
function fix_nested_p( $content ) {

	$patterns = [
		'@(<p[^>]*>)([^>]*)(<p[^>]*>)@m', // double opening P tags
		'@(<\/p[^>]*>)([^>]*)(<\/p[^>]*>)@m', // double closing P tags
		'@(<p[^>]*>)(<div[^>]*>)@m', // opening p with opening div
		'@(<\/div[^>]*>)(<\/p[^>]*>)@m', // closing div with closing p
	];

	$replacements = [
		'$1$2',
		'$2$3',
		'$2',
		'$1',
	];

	return preg_replace( $patterns, $replacements, $content );
}

/**
 * Retrieve the ID of the current user agent being used
 *
 * @return int|false
 */
function get_current_user_agent_id() {

	$ua = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );

	if ( empty( $ua ) ) {
		return false;
	}

	$hashed_ua = hex2bin( hash( 'sha256', $ua ) );
	$ua_id     = get_db( 'user_agents' )->get_column_by( 'ID', 'user_agent_hash', $hashed_ua );

	if ( $ua_id ) {
		return absint( $ua_id );
	}

	return get_db( 'user_agents' )->add( [
		'user_agent'      => $ua,
		'user_agent_hash' => $hashed_ua
	] );
}

/**
 * Track a page visit
 *
 * @param       $ref     string a URL
 * @param       $contact Contact
 * @param array $override
 */
function track_page_visit( $ref, $contact, $override = [] ) {
	$path     = sanitize_text_field( wp_parse_url( $ref, PHP_URL_PATH ) );
	$query    = sanitize_text_field( wp_parse_url( $ref, PHP_URL_QUERY ) );
	$fragment = sanitize_text_field( wp_parse_url( $ref, PHP_URL_FRAGMENT ) );

	$visit = db()->page_visits->add( array_merge( [
		'contact_id' => $contact->get_id(),
		'path'       => $path,
		'query'      => $query,
		'fragment'   => $fragment,
	], $override ) );

	$visit = new Page_Visit( $visit );

	if ( ! $visit->exists() ) {
		return false;
	}

	/**
	 * Runs when a page visit is tracked
	 *
	 * @param $visit   Page_Visit
	 * @param $contact Contact
	 */
	do_action( 'groundhogg/tracking/page_visit', $visit, $contact );

	return $visit;
}

/**
 * Track activity that happens on site caused by a human.
 * Use the tracking cookie to populate the main arguments.
 *
 * @param $type
 * @param $details
 *
 * @return Activity|False
 */
function track_live_activity( $type, $details = [], $value = 0 ) {

	if ( tracking()->get_current_event() ) {
		return track_event_activity( tracking()->get_current_event(), $type, $details, [
			'value'      => $value,
			'ip_address' => get_current_ip_address(),
			'user_agent' => get_current_user_agent_id()
		] );
	}

	// Use tracked contact
	$contact = get_contactdata();

	// If there is not one available, skip
	if ( ! is_a_contact( $contact ) ) {
		return false;
	}

	$args = [
		'value'      => $value,
		'ip_address' => get_current_ip_address(),
		'user_agent' => get_current_user_agent_id()
	];

	$args = apply_filters( 'groundhogg/track_live_activity/args', $args, $contact );

	return track_activity( $contact, $type, $args, $details );
}


/**
 * Log an activity conducted by the contact while they are performing actions on the site.
 * Uses the cookie details for reporting.
 *
 * @param string             $type    string, an activity identifier
 * @param array              $args    the details for the activity
 * @param array              $details details about that activity
 * @param Contact|string|int $contact the contact to track
 *
 * @return Activity|False
 */
function track_activity( $contact, $type = '', $args = [], $details = [] ) {

	$contact = get_contactdata( $contact );

	// If there is not one available, skip
	if ( ! is_a_contact( $contact ) ) {
		return false;
	}

	// use tracking cookies to generate information for the activity log
	$defaults = [
		'activity_type' => $type,
		'timestamp'     => time(),
		'contact_id'    => $contact->get_id(),
	];

	// Merge overrides with args
	$args = wp_parse_args( $args, $defaults );

	$args = apply_filters( 'groundhogg/track_activity/args', $args, $contact );

	// Add the activity to the DB
	$id = get_db( 'activity' )->add( $args );

	if ( ! $id ) {
		return false;
	}

	$activity = new Activity( $id );

	// Add any details to the activity meta
	foreach ( $details as $detail_key => $value ) {
		$activity->update_meta( $detail_key, $value );
	}

	track_activity_actions( $activity );

	return $activity;
}

/**
 * Track activity associated with a specific event
 *
 * @param Event  $event
 * @param string $type
 * @param array  $details
 * @param array  $args
 *
 * @return Activity|False
 */
function track_event_activity( Event $event, string $type = '', array $details = [], array $args = [] ) {

	$contact = $event->get_contact();

	// If there is not one available, skip
	if ( ! is_a_contact( $contact ) ) {
		return false;
	}

	$args = wp_parse_args( $args, [
		'event_id'  => $event->ID,
		'funnel_id' => $event->funnel_id,
		'step_id'   => $event->step_id,
		'email_id'  => $event->email_id,
	] );

	// clear cached broadcast stats whenever new activity is tracked
	if ( $event->is_broadcast_event() ) {
		$event->get_step()->clear_cached_report_data();
	}

	return track_activity( $contact, $type, $args, $details );
}

/**
 * do actions when activity is tracked
 *
 * @param Activity $activity
 *
 * @return void
 */
function track_activity_actions( $activity ) {

	/**
	 * Fires after some activity is tracked
	 *
	 * @param $activity Activity
	 * @param $contact  Contact
	 */
	do_action( 'groundhogg/track_activity', $activity, $activity->get_contact() );
	do_action( "groundhogg/track_activity/{$activity->activity_type}", $activity, $activity->get_contact() );
}


/**
 * Return json response for meta picker.
 */
function handle_ajax_user_meta_picker() {

	if ( ! current_user_can( 'list_users' ) || ! wp_verify_nonce( get_post_var( 'nonce' ), 'meta-picker' ) ) {
		wp_send_json_error();
	}

	$search = sanitize_text_field( get_post_var( 'term' ) );
    $cache_key = 'ump/' . $search;
	$keys = wp_cache_get( $cache_key, 'groundhogg/pickers', false, $found );

	if ( ! $found ) {
		global $wpdb;

		$keys = $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE `meta_key` RLIKE %s ORDER BY meta_key ASC", $search )
		);

        wp_cache_set( $cache_key, $keys, 'groundhogg/pickers', HOUR_IN_SECONDS );
	}

	$response = array_map( function ( $key ) {
		return [
			'id'    => $key,
			'label' => $key,
			'value' => $key
		];
	}, $keys );

	/**
	 * Filter the json response for the meta key picker
	 *
	 * @param $response array[]
	 * @param $search   string
	 */
	$response = apply_filters( 'groundhogg/handle_ajax_meta_picker', $response, $search );

	wp_send_json( $response );
}

add_action( 'wp_ajax_user_meta_picker', __NAMESPACE__ . '\handle_ajax_user_meta_picker' );

/**
 * Return json response for meta picker.
 */
function handle_ajax_meta_picker() {

	if ( ! current_user_can( 'edit_contacts' ) || ! wp_verify_nonce( get_post_var( 'nonce' ), 'meta-picker' ) ) {
		wp_send_json_error();
	}

	$search = sanitize_text_field( get_post_var( 'term' ) );
	$cache_key = 'cmp/' . $search;
	$keys = wp_cache_get( $cache_key, 'groundhogg/pickers', false, $found );

    if ( ! $found ) {
	    $table = db()->contactmeta;

	    global $wpdb;

	    $keys = $wpdb->get_col(
		    $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$table->get_table_name()} WHERE `meta_key` RLIKE %s ORDER BY meta_key ASC", $search )
	    );

        wp_cache_set( $cache_key, $keys, 'groundhogg/pickers', HOUR_IN_SECONDS );
    }

	$response = array_map( function ( $key ) {
		return [
			'id'    => $key,
			'label' => $key,
			'value' => $key
		];
	}, $keys );

	/**
	 * Filter the json response for the meta key picker
	 *
	 * @param $response array[]
	 * @param $search   string
	 */
	$response = apply_filters( 'groundhogg/handle_ajax_meta_picker', $response, $search );

	wp_send_json( $response );
}

add_action( 'wp_ajax_gh_meta_picker', __NAMESPACE__ . '\handle_ajax_meta_picker' );

/**
 * Return json response for meta picker.
 */
function handle_ajax_meta_value_picker() {

	if ( ! current_user_can( 'edit_contacts' ) || ! wp_verify_nonce( get_post_var( 'nonce' ), 'meta-picker' ) ) {
		wp_send_json_error();
	}

	$search   = sanitize_text_field( get_post_var( 'term' ) );
	$meta_key = sanitize_text_field( get_post_var( 'meta_key' ) );

	$cache_key = 'cmp/' . $meta_key . '/' . $search;
	$keys = wp_cache_get( $cache_key, 'groundhogg/pickers', false, $found );

    if ( ! $found ){
	    $table = db()->contactmeta;

	    global $wpdb;

	    $keys = $wpdb->get_col(
		    $wpdb->prepare( "SELECT DISTINCT meta_value FROM {$table->get_table_name()} WHERE `meta_key` = %s AND `meta_value` RLIKE %s ORDER BY meta_value ASC", $meta_key, $search )
	    );

        wp_cache_set( $cache_key, $keys, 'groundhogg/pickers', HOUR_IN_SECONDS );
    }

	$response = array_map( function ( $key ) {
		return [
			'id'    => $key,
			'label' => $key,
			'value' => $key
		];
	}, $keys );

	/**
	 * Filter the json response for the meta key picker
	 *
	 * @param $response array[]
	 * @param $search   string
	 */
	$response = apply_filters( 'groundhogg/handle_ajax_meta_value_picker', $response, $search );

	wp_send_json( $response );
}

add_action( 'wp_ajax_gh_meta_value_picker', __NAMESPACE__ . '\handle_ajax_meta_value_picker' );

/**
 * Current time or time provided
 *
 * @param $time
 *
 * @return false|int|mixed
 */
function get_time( $time ) {
	return is_string( $time ) ? ( strtotime( $time ) ?: time() ) : ( $time ?: time() );
}

/**
 * Quick formatting function for Y-m-d H:i:s date time.
 *
 * @param false $time
 *
 * @return false|string
 */
function Ymd_His( $time = false, $local = false ) {
	$date = new \DateTime();

	if ( $local ) {
		$date->setTimezone( wp_timezone() );
	}

	$date->setTimestamp( get_time( $time ) );

	return $date->format( 'Y-m-d H:i:s' );
}

/**
 * Quick formatting function for H:i:s time.
 *
 * @param false $time
 *
 * @return false|string
 */
function His( $time = false ) {
	return date( 'H:i:s', get_time( $time ) );
}

/**
 * Quick formatting function for Y-m-d date.
 *
 * @param false $time
 *
 * @return false|string
 */
function Ymd( $time = false, $local = false ) {
	$date = new \DateTime();

	if ( $local ) {
		$date->setTimezone( wp_timezone() );
	}

	$date->setTimestamp( get_time( $time ) );

	return $date->format( 'Y-m-d' );
}

/**
 * Find which plugin has wp_mail defined.
 *
 * @return string|false
 */
function extrapolate_wp_mail_plugin() {

	try {
		$reflFunc = new \ReflectionFunction( 'wp_mail' );
		$defined  = wp_normalize_path( $reflFunc->getFileName() );
	} catch ( \ReflectionException $e ) {
		return false;
	}

	$active_plugins = get_option( 'active_plugins', [] );

	foreach ( $active_plugins as $active_plugin ) {

		$plugin_dir = WP_PLUGIN_DIR . '/' . dirname( $active_plugin ) . '/';

		if ( strpos( $defined, $plugin_dir ) !== false ) {
			return $active_plugin;
		}
	}

	// No active plugins are the cause, that means a plugin is probably including pluggable.php explicitly somewhere...
	// BAD JuJu guys...

	// todo, find out which plugin includes pluggable before it's supposed to.

	return $defined;
}

/**
 * Doing gh-cron.php
 *
 * @return bool
 */
function gh_doing_cron() {
	return defined( 'DOING_GH_CRON' ) && DOING_GH_CRON;
}

/**
 * Tracks pings to the wp-cron.php file
 */
function track_wp_cron_ping() {
	if ( wp_doing_cron() && ! gh_doing_cron() ) {
		update_option( 'wp_cron_last_ping', time() );
	}
}

add_action( 'wp_loaded', __NAMESPACE__ . '\track_wp_cron_ping' );

/**
 * Tracks the pings of the gh-cron.php.
 */
function track_gh_cron_ping() {
	if ( gh_doing_cron() ) {
		update_option( 'gh_cron_last_ping', time() );
	}
}

add_action( 'groundhogg/event_queue/before_process', __NAMESPACE__ . '\track_gh_cron_ping', 9 );

/**
 * Whether the queue is processing every single minute
 * Let's use a 90 second grace period though, instead of 60 seconds to try and avoid a race condition
 *
 * @return mixed|void
 */
function is_event_queue_processing() {
	$gh_cron_setup = time() - get_option( 'gh_cron_last_ping' ) <= 90;

	return apply_filters( 'groundhogg/cron_is_working', $gh_cron_setup );
}

/**
 * Takes a string or int and returns a mysql friendly date
 *
 * @param $date string|int
 *
 * @return string|false
 */
function convert_to_mysql_date( $date ) {
	if ( ! is_int( $date ) && ! is_string( $date ) ) {
		return false;
	}

	return is_int( $date ) ? date( 'Y-m-d H:i:s', $date ) : date( 'Y-m-d H:i:s', strtotime( $date ) );
}

/**
 * Map a function to the value of attr in an array or an object
 *
 * @param &$arr array|object
 * @param $key  string
 * @param $func callable
 */
function map_func_to_attr( &$arr, $key, $func ) {
	if ( isset_not_empty( $arr, $key ) ) {
		if ( is_array( $arr ) ) {
			$arr[ $key ] = call_user_func( $func, $arr[ $key ] );
		} else if ( is_object( $arr ) ) {
			$arr->$key = call_user_func( $func, $arr->$key );
		}
	}
}

/**
 * Neutralize anything that looks like a registered WP shortcode in a value (or, recursively, in
 * every string in an array), WITHOUT deleting it, so the original text stays visible but can't be
 * parsed as a shortcode by a later do_shortcode() call. Uses WP's own get_shortcode_regex() so
 * only strings that would actually be recognized as a currently-registered shortcode are touched.
 *
 * In HTML context the brackets are HTML-entity encoded (renders identically, no longer parses as
 * a shortcode delimiter); with $html false the match is stripped instead, since there's no HTML
 * entity fallback in a plain-text context.
 *
 * Shared by Replacements::escape_shortcodes() (for merge-tag output — see includes/replacements.php)
 * and anywhere else untrusted input reaches a do_shortcode() call outside that pipeline, e.g. the
 * sticky/echoed value of a public form field after a failed validation (Input::get_value(), which
 * reflects raw, un-sanitized $_POST back into the page and then runs do_shortcode() on the
 * rendered field — see includes/form/fields/input.php and field.php).
 *
 * Loops to a fixed point rather than a single pass, the same way and for the same reason as
 * Replacements::scrub_merge_tags(): a single pass only touches the innermost match, and can leave
 * an outer bracket pair — with nothing live left inside it — that becomes a brand new match on
 * the very next scan.
 *
 * It only sees one value. When several values are printed in the same HTML, use encode_brackets().
 *
 * @param mixed $value
 * @param bool  $html
 *
 * @return mixed
 */
function escape_shortcodes( $value, $html = true ) {

	if ( is_array( $value ) ) {
		return array_map( function ( $v ) use ( $html ) {
			return escape_shortcodes( $v, $html );
		}, $value );
	}

	if ( ! is_string( $value ) || ! str_contains( $value, '[' ) ) {
		return $value;
	}

	$pattern = '/' . get_shortcode_regex() . '/s';

	if ( ! preg_match( $pattern, $value ) ) {
		return $value;
	}

	do {
		$previous = $value;

		if ( ! $html ) {
			$value = preg_replace( $pattern, '', $value );
		} else {
			$value = preg_replace_callback( $pattern, function ( $matches ) {
				return str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], $matches[0] );
			}, $value );
		}
	} while ( $value !== $previous );

	return $value;
}

/**
 * Encode every square bracket in a value, or in every string in an array, for HTML that shortcodes are run on.
 *
 * Unlike escape_shortcodes() this also covers a shortcode split over two values, like "[gallery x" and "hello ]".
 *
 * @param mixed $value
 *
 * @return mixed
 */
function encode_brackets( $value ) {

	if ( is_array( $value ) ) {
		return array_map( __NAMESPACE__ . '\encode_brackets', $value );
	}

	return is_string( $value ) ? str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], $value ) : $value;
}

/**
 * Like maybe_unserialize(), but never creates an object, for data that's only ever arrays and scalars.
 *
 * @param mixed $value
 *
 * @return mixed
 */
function maybe_unserialize_data( $value ) {
	return is_serialized( $value ) ? @unserialize( trim( $value ), [ 'allowed_classes' => false ] ) : $value;
}

/**
 * Handle sanitization of contact meta is most likely situations.
 *
 * @param mixed  $meta_value
 * @param string $meta_key
 * @param string $object_type
 *
 * @return string
 */
function sanitize_object_meta( $meta_value, $meta_key = '', $object_type = '' ) {

	$original_meta_value = $meta_value;

    $property = Properties::instance()->get_field( $meta_key );

    if ( $property ){
        $meta_value = sanitize_custom_field( $meta_value, $property );
    } else if ( is_string( $meta_value ) && strpos( $meta_value, PHP_EOL ) !== false ) {
		$meta_value = sanitize_textarea_field( $meta_value );
	} else if ( is_string( $meta_value ) ) {
		$meta_value = sanitize_text_field( $meta_value );
	} else if ( is_array( $meta_value ) ) {
		$meta_value = sanitize_payload( $meta_value );
	} else if ( is_numeric( $meta_value ) ) {

		// No sanitization needed
		if ( is_int( $meta_value ) || is_float( $meta_value ) ) {
			return $meta_value;
		}

		// Filter to a float, removes training 0s by default
		return filter_var( $meta_value, FILTER_VALIDATE_FLOAT );
	}

	/**
	 * Filter the object meta
	 *
	 * @param mixed  $meta_value
	 * @param string $meta_key
	 * @param string $object_type
	 * @param mixed  $original_meta_value
	 */
	return apply_filters( 'groundhogg/sanitize_object_meta', $meta_value, $meta_key, $object_type, $original_meta_value );
}

/**
 * Given an arbitrary payload, do our best to sanitize it
 *
 * @param mixed $payload
 *
 * @return mixed
 */
function sanitize_payload( $payload ) {

	return map_deep( $payload, function ( $param ) {

		// booleans
		if ( is_bool( $param ) ) {
			return $param;
		}

		// Might be a float
		// Might be int
		// if first digit is 0, treat as string, but only if it's several digits
		if ( is_numeric( $param ) && ! ( strlen( $param ) > 1 && str_starts_with( $param, '0' ) ) ) {

			// No sanitization needed
			if ( is_int( $param ) || is_float( $param ) ) {
				return $param;
			}

			// Filter to a float, removes training 0s by default
			return filter_var( $param, FILTER_VALIDATE_FLOAT );
		}

		// Textarea fields
		if ( is_string( $param ) && str_contains( $param, PHP_EOL ) ) {
			return sanitize_textarea_field( $param );
		}

		// Everything else
		return sanitize_text_field( $param );
	} );
}

/**
 * Include only allowed keys in the URL
 *
 * @param array $query
 *
 * @return array
 */
function sanitize_query_url_params( array $query ) {

	$query = array_apply_callbacks( $query, [
		'include'         => 'wp_parse_id_list',
		'includes'        => 'wp_parse_id_list',
		'exclude'         => 'wp_parse_id_list',
		'excludes'        => 'wp_parse_id_list',
		'limit'           => 'absint',
		'offset'          => 'absint',
		'page'            => 'absint',
		'paged'           => 'absint',
		'filters'         => [ Filters::class, 'sanitize' ],
		'include_filters' => [ Filters::class, 'sanitize' ],
		'exclude_filters' => [ Filters::class, 'sanitize' ]
	] );

	return sanitize_payload( $query );
}

/**
 * Check if the email address is in use
 * You can pass a contact record to double check against the current contact as well.
 *
 * @param string       $email_address
 * @param bool|Contact $current_contact
 *
 * @return bool
 */
function is_email_address_in_use( $email_address, $current_contact = false ) {

	$contact = get_contactdata( $email_address );

	// If there is no contact record
	if ( ! is_a_contact( $contact ) ) {
		return false;
		// If there is a contact but it's the same as the one we are passing...
	} else if ( is_a_contact( $current_contact ) && $contact->get_id() === $current_contact->get_id() ) {
		return false;
		// Otherwise
	} else {
		return true;
	}
}

/**
 * Get CSV file info
 *
 * @param $file_path string
 *
 * @return array|bool
 */
function get_csv_file_info( $file_path ) {

	if ( ! file_exists( $file_path ) ) {
		return false;
	}

	return [
		'file_name' => basename( $file_path ),
		'file_path' => $file_path,
		'file_url'  => file_access_url( basename( dirname( $file_path ) ) . '/' . basename( $file_path ), true ),
		'timestamp' => filemtime( $file_path ),
		'rows'      => count( file( $file_path, FILE_SKIP_EMPTY_LINES ) ) - 1,
	];
}

/**
 * Parse list of Ids into classes
 *
 * @param $list
 * @param $class
 *
 * @return array
 */
function id_list_to_class( $list, $class ) {
	return array_map( function ( $id ) use ( &$class ) {
		return new $class( $id );
	}, wp_parse_id_list( $list ) );
}

/**
 * Same as array_map, but passes both the key AND the value
 *
 * @param $array    array
 * @param $callback callable
 *
 * @return array
 */
function array_map_with_keys( array $array, callable $callback ): array {
	foreach ( $array as $i => &$v ) {
		$v = call_user_func( $callback, $v, $i );
	}

	return $array;
}

/**
 * Same as array_map, but modifies the key instead of the value
 *
 * @param $array    array
 * @param $callback callable
 *
 * @return array
 */
function array_map_keys( array $array, callable $callback ): array {

	$new_array = [];

	foreach ( $array as $i => $v ) {
		$i               = call_user_func( $callback, $i, $v );
		$new_array[ $i ] = $v;
	}

	return $new_array;
}

/**
 * Returns unqiue items based on a predicate
 *
 * @param $array    array
 * @param $callback callable
 *
 * @return array
 */
function array_unique_cb( $array, $callback ) {

	$seen = [];

	return array_filter( $array, function ( $item ) use ( &$seen, $callback ) {

		$__item = call_user_func( $callback, $item );

		if ( in_array( $__item, $seen ) ) {
			return false;
		}

		$seen[] = $__item;

		return true;
	} );
}

/**
 * Filters out elements from that match the predicate from the original array
 * Does not preserve keys
 *
 * @param $array     array
 * @param $predicate callable
 *
 * @return array the filtered array
 */
function array_filter_splice( &$array, $predicate ) {
	$new_array = [];

	$filtered = array_filter( $array, function ( $item ) use ( $predicate, &$new_array ) {

		// Item matched predicate, remove from original
		if ( call_user_func( $predicate, $item ) ) {
			return true;
		}

		$new_array[] = $item;

		return false;
	} );

	// Set the original array to the array with elements filtered out
	$array = $new_array;

	return $filtered;
}

/**
 * Filter an array such that we only keep specific keys
 *
 * @param array $associative_array
 * @param array $keys_to_keep
 *
 * @return array
 */
function array_filter_by_keys( array $associative_array, array $keys_to_keep ) {
	return array_filter(
		$associative_array,
		function ( $key ) use ( $keys_to_keep ) {
			return in_array( $key, $keys_to_keep, true );
		},
		ARRAY_FILTER_USE_KEY
	);
}

/**
 * Given an array and a list of keys, extract those keys from the array and return them, as a new array
 *
 * @param $array
 * @param $keys
 *
 * @return array
 */
function array_splice_keys( &$array, $keys ) {

    $new = [];

	foreach ( $keys as $key ) {
        if ( isset( $array[ $key ] ) ) {
            $new[ $key ] = $array[ $key ];
            unset( $array[ $key ] );
        }
    }

    return $new;
}

/**
 * Given an associative array apply a list of callbacks provided by the callbacks array
 *
 * @param array      $array     the items
 * @param callable[] $callbacks callbacks to apply to the items
 * @param bool       $strict    whether to remove items that are not in the callbacks set
 *
 * @return array
 */
function array_apply_callbacks( array $array, array $callbacks, bool $strict = false ) {

	if ( $strict ) {
		$array = array_intersect_key( $array, $callbacks );
	}

	foreach ( $array as $key => &$value ) {
		if ( ! isset( $callbacks[ $key ] ) ) {
			continue;
		}

		$value = call_user_func( $callbacks[ $key ], $value );
	}

	return $array;
}

/**
 * Checks if at least one of the elements in the array matches some predicate
 *
 * @param array    $array
 * @param callable $predicate
 *
 * @return bool
 */
function array_any( $array, $predicate ) {
	foreach ( $array as $element ) {
		if ( call_user_func( $predicate, $element ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Checks if all the elements in the array match some predicate
 *
 * @param array    $array
 * @param callable $predicate
 *
 * @return bool
 */
function array_all( $array, $predicate ) {
	foreach ( $array as $element ) {
		if ( ! call_user_func( $predicate, $element ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Sorts elements given a specific order of items within the array
 * If there are elements in $array not in $order, those elements are removed
 * !!! does not preserve keys !!!
 *
 * @param  array  $array the array to sort
 * @param  array  $order the item order
 *
 * @return array
 */
function array_order_sort( array $array, array $order ): array {

	$order_map = array_flip( $order );

	// filter out values not in $order
	$array = array_filter( $array, function ( $item ) use ( $order_map ) {
		return isset( $order_map[ $item ] );
	});

	usort( $array, function ( $a, $b ) use ( $order_map ) {
		return $order_map[ $a ] <=> $order_map[ $b ];
	});

	return array_values( $array );
}
/**
 * Is something empty
 *
 * @param $something
 *
 * @return bool
 */
function is_empty( $something ) {
	return empty( $something );
}

/**
 * Is something not empty
 *
 * @param $something
 *
 * @return bool
 */
function is_not_empty( $something ) {
	return ! is_empty( $something );
}

/**
 * Check if all the elements in an array are empty
 *
 * @param $array
 *
 * @return bool
 */
function array_all_empty( $array ) {
	return array_all( $array, __NAMESPACE__ . '\is_empty' );
}

/**
 * Check if all of the elements in the array are not empty
 *
 * @param $array
 *
 * @return bool
 */
function array_all_not_empty( $array ) {
	return array_all( $array, __NAMESPACE__ . '\is_not_empty' );
}

/**
 * Sanitize any type email header
 *
 * @param $header_value
 * @param $header_type
 *
 * @return string
 */
function sanitize_email_header( $header_value, $header_type ): string {
	switch ( $header_type ) {
		case 'from':
			// If only the email is provided
			if ( is_email( $header_value ) ) {
				$header_value = has_replacements( $header_value ) ? sanitize_text_field( $header_value ) : sanitize_email( $header_value );
			} else if ( preg_match( '/([^<]+) <([^>]+)>/', $header_value, $matches ) ) {
				$email_address = has_replacements( $matches[2] ) ? sanitize_text_field( $matches[2] ) : sanitize_email( $matches[2] );
				$name          = sanitize_text_field( $matches[1] );
				$header_value  = sprintf( '%s <%s>', $name, $email_address );
			} else {
				$header_value = '';
			}
			break;
		case 'bcc':
		case 'cc':
		case 'return-path':
		case 'reply-to':
			$emails       = explode( ',', $header_value );
			$emails       = map_deep( $emails, 'trim' );
			$emails       = map_deep( $emails, function ( $email ) {
				if ( has_replacements( $email ) ) {
					return sanitize_text_field( $email );
				} else {
					return sanitize_email( $email );
				}
			} );
			$emails       = implode( ',', array_filter( $emails ) );
			$header_value = $emails;
			break;

		case 'in-reply-to':

			if ( preg_match( '/^<([^>]+)>$/', $header_value, $matches ) ) {
				$header_value = sprintf( '<%s>', is_email( $matches[1] ) ? sanitize_email( $matches[1] ) : sanitize_text_field( $matches[1] ) );
			} else {
				$header_value = sprintf( '<%s>', is_email( $header_value ) ? sanitize_email( $header_value ) : sanitize_text_field( $header_value ) );
			}

			break;
		default:
			$header_value = sanitize_text_field( $header_value );
			break;
	}

	return $header_value;
}


/**
 * Uninstall Groundhogg
 *
 * Deletes
 * - All DB tables
 * - All Options/Transients
 * - All Meta
 * - All Cron Jobs
 * - Any installed files
 */
function uninstall_groundhogg() {

	global $wpdb;

	//Delete DBS
	Plugin::$instance->dbs->drop_dbs();

	//Remove Roles & Caps
	Plugin::$instance->roles->remove_roles_and_caps();

	//Remove all files
	Plugin::$instance->utils->files->delete_all_files();

	/** Cleanup Cron Events */
	wp_clear_scheduled_hook( Event_Queue::WP_CRON_HOOK );
	wp_clear_scheduled_hook( Bounce_Checker::ACTION );
	wp_clear_scheduled_hook( 'groundhogg/sending_service/verify_domain' );
	wp_clear_scheduled_hook( 'groundhogg/purge_email_logs' );
	wp_clear_scheduled_hook( 'groundhogg/purge_page_visits' );
	wp_clear_scheduled_hook( 'groundhogg/aws/remove_old_logs' );
	wp_clear_scheduled_hook( 'groundhogg/birthday' );
	wp_clear_scheduled_hook( 'groundhogg/telemetry' );
	wp_clear_scheduled_hook( 'groundhogg/telemetry/snapshot_soon' );
	wp_clear_scheduled_hook( 'groundhogg/telemetry/milestones' );
	wp_clear_scheduled_hook( 'groundhogg/check_bounces' );
	wp_clear_scheduled_hook( 'groundhogg/purge_expired_permissions_keys' );
	wp_clear_scheduled_hook( 'groundhogg/cleanup' );

	//delete api keys from user_meta
	delete_metadata( 'user', 0, 'wpgh_user_public_key', '', true );
	delete_metadata( 'user', 0, 'wpgh_user_secret_key', '', true );

	// Remove any transients and options we've left behind
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'gh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'wpgh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'wp_gh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'transient_wpgh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_gh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_site_transient_wpgh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_site_transient_gh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_timeout_wpgh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_transient_timeout_gh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_site_transient_timeout_wpgh_%'" );
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '_site_transient_timeout_gh_%'" );

	uninstall_gh_cron_file();
    uninstall_safe_mode_plugin();

	do_action( 'groundhogg/uninstall' );
}

/**
 * Get the field label
 *
 * @param string $field
 *
 * @return mixed|void
 */
function get_default_field_label( $field = '' ) {

	switch ( $field ) {
		default:
			$label = "";
			break;
		case 'first_name':
			$label = _x( 'First Name', 'field_label', 'groundhogg' );
			break;
		case 'last_name':
			$label = _x( 'Last Name', 'field_label', 'groundhogg' );
			break;
		case 'full_name':
			$label = _x( 'Full Name', 'field_label', 'groundhogg' );
			break;
		case 'email':
			$label = _x( 'Email Address', 'field_label', 'groundhogg' );
			break;
		case 'primary_phone':
			$label = _x( 'Phone Number', 'field_label', 'groundhogg' );
			break;
		case 'mobile_phone':
			$label = _x( 'Mobile Phone Number', 'field_label', 'groundhogg' );
			break;
		case 'gdpr_consent':
			/* translators: %s: site/brand name */
			$label = sprintf( _x( "I agree to %s's storage and processing of my personal data.", 'field_label', 'groundhogg' ), get_bloginfo() );
			break;
		case 'marketing_consent':
			/* translators: %s: site/brand name */
			$label = sprintf( _x( "I agree to receive marketing offers and updates from %s.", 'field_label', 'groundhogg' ), get_bloginfo() );
			break;
		case 'terms_agreement':
			/* translators: %s: site/brand name */
			$label = sprintf( _x( "I agree to terms and conditions of %s.", 'field_label', 'groundhogg' ), get_bloginfo() );
			break;
	}

	return apply_filters( 'groundhogg/default_field_label', $label, $field );
}

/**
 * Map items in an array to a specific class
 *
 * @param $array
 * @param $class
 *
 * @return mixed[]
 */
function array_map_to_class( array &$array, string $class ) {
	foreach ( $array as &$mixed ) {

		if ( is_a( $mixed, $class ) ) {
			continue;
		}

		$mixed = new $class( $mixed );
	}

	return $array;
}

/**
 * Map items in an array to a specific class
 *
 * @param $array
 * @param $class
 *
 * @return mixed[]
 */
function map_to_class( array $array, string $class ) {
	foreach ( $array as &$mixed ) {

		if ( is_a( $mixed, $class ) ) {
			continue;
		}

		$mixed = new $class( $mixed );
	}

	return $array;
}

/**
 * @param $array
 *
 * @depreacted use `as_contacts()` instead
 *
 * @return Contact[]
 */
function array_map_to_contacts( array &$array ) {
	return array_map_to_class( $array, Contact::class );
}

/**
 * @param $array
 *
 * @return Contact[]
 */
function as_contacts( array $array ) {
	return map_to_class( $array, Contact::class );
}

/**
 * @param $array
 *
 * @depreacted use `as_steps()` instead
 *
 * @return Step[]
 */
function array_map_to_step( array &$array ) {
	return array_map_to_class( $array, Step::class );
}

/**
 * @param $array
 *
 * @return Step[]
 */
function as_steps( array $array ) {
	return map_to_class( $array, Step::class );
}

/**
 * @param $array
 *
 * @return Event_Queue_Item[]
 */
function as_event_queue_items( array $array ) {
	return map_to_class( $array, Event_Queue_Item::class );
}

function as_class( array $array, string $class ) {
	return map_to_class( $array, $class );
}

/**
 * @param $array
 *
 * @return Event[]
 */
function as_events( array $array ) {
	return map_to_class( $array, Event::class );
}

/**
 * Get a list of active steps
 *
 * @param $type
 *
 * @return Step[]
 */
function get_active_steps( $type ) {
	$steps = get_db( 'steps' )->query( [
		'step_type'   => $type,
		'step_status' => 'active'
	] );

	array_map_to_step( $steps );

	return $steps;
}

/**
 * Get objects as ID list
 *
 * @param $array
 *
 * @return array
 */
function get_object_ids( $array ) {
	return array_map( function ( $object ) {
		return $object->get_id();
	}, $array );
}

/**
 * Adds actions to disable emojis
 *
 * @return void
 */
function add_disable_emojis_action() {
	add_action( 'init', __NAMESPACE__ . '\disable_emojis' );
	add_action( 'admin_init', __NAMESPACE__ . '\disable_emojis' );
}

/**
 * Disables emojis
 *
 * @credit Ryan Hellyer https://en-ca.wordpress.org/plugins/disable-emojis/
 *
 * @return void
 */
function disable_emojis() {
	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'admin_print_styles', 'print_emoji_styles' );
	remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
	add_filter( 'tiny_mce_plugins', __NAMESPACE__ . '\disable_emojis_tinymce' );
	add_filter( 'wp_resource_hints', __NAMESPACE__ . '\disable_emojis_remove_dns_prefetch', 10, 2 );
}

/**
 * Filter function used to remove the tinymce emoji plugin.
 *
 * @credit Ryan Hellyer https://en-ca.wordpress.org/plugins/disable-emojis/
 *
 * @param array $plugins
 *
 * @return   array             Difference betwen the two arrays
 */
function disable_emojis_tinymce( $plugins ) {
	if ( is_array( $plugins ) ) {
		return array_diff( $plugins, array( 'wpemoji' ) );
	}

	return array();
}

/**
 * Remove emoji CDN hostname from DNS prefetching hints.
 *
 * @credit Ryan Hellyer https://en-ca.wordpress.org/plugins/disable-emojis/
 *
 * @param array  $urls          URLs to print for resource hints.
 * @param string $relation_type The relation type the URLs are printed for.
 *
 * @return array                 Difference betwen the two arrays.
 */
function disable_emojis_remove_dns_prefetch( $urls, $relation_type ) {

	if ( 'dns-prefetch' == $relation_type ) {

		// Strip out any URLs referencing the WordPress.org emoji location
		$emoji_svg_url_bit = 'https://s.w.org/images/core/emoji/';
		foreach ( $urls as $key => $url ) {
			if ( strpos( $url, $emoji_svg_url_bit ) !== false ) {
				unset( $urls[ $key ] );
			}
		}

	}

	return $urls;
}

/**
 * Creates a relationship between two objects
 *
 * @param $parent   Base_Object
 * @param $child    Base_Object
 *
 * @return bool
 */
function create_object_relationship( $parent, $child ) {
	return (bool) get_db( 'object_relationships' )->add( [
		'primary_object_id'     => $parent->get_id(),
		'primary_object_type'   => $parent->_get_object_type(),
		'secondary_object_id'   => $child->get_id(),
		'secondary_object_type' => $child->_get_object_type(),
	] );
}

/**
 * Delete a relationship between two objects
 *
 * @param Base_Object $parent
 * @param Base_Object $child
 *
 * @return bool
 */
function delete_object_relationship( $parent, $child ) {
	return get_db( 'object_relationships' )->delete( [
		'primary_object_id'     => $parent->get_id(),
		'primary_object_type'   => $parent->_get_object_type(),
		'secondary_object_id'   => $child->get_id(),
		'secondary_object_type' => $child->_get_object_type(),
	] );
}


/**
 * Delete a relationship between two objects
 *
 * @param Base_Object $parent
 * @param Base_Object $child
 *
 * @return bool
 */
function has_object_relationship( $parent, $child ) {
	return get_db( 'object_relationships' )->exists( [
		'primary_object_id'     => $parent->get_id(),
		'primary_object_type'   => $parent->_get_object_type(),
		'secondary_object_id'   => $child->get_id(),
		'secondary_object_type' => $child->_get_object_type(),
	] );
}

/**
 * Get relationships for an object
 *
 * @param Base_Object $object
 * @param bool        $is_parent
 */
function get_object_relationships( $object, $is_parent = true ) {
	return get_db( 'object_relationships' )->query( [
		$is_parent ? 'primary_object_id' : 'secondary_object_id'     => $object->get_id(),
		$is_parent ? 'primary_object_type' : 'secondary_object_type' => $object->_get_object_type(),
	] );
}

/**
 * Before should always be greater than the after
 *
 * @param $before
 * @param $after
 *
 * @return void
 */
function maybe_swap_dates( &$before, &$after ) {
	// If after is > than before, swap them
	if ( $after > $before ) {
		$temp   = $before;
		$before = $after;
		$after  = $temp;
	}
}

/**
 * Create an Object extending Base_Object given very little information
 *
 * @param $object      mixed
 * @param $object_type string
 */
function create_object_from_type( $object, $object_type ) {

	$table = Plugin::instance()->dbs->get_object_db_by_object_type( $object_type );

	// no table found, could be that an add-on was deactivated.
	if ( ! $table ) {
		return null;
	}

	return $table->create_object( $object );
}

/**
 * Whether this site provides templates, if so then the gh/v4/emails READ and gh/v4/funnels READ will be public
 *
 * @return bool
 */
function is_template_site() {
	return apply_filters( 'groundhogg/is_template_site', defined( 'IS_GROUNDHOGG_TEMPLATE_SITE' ) && IS_GROUNDHOGG_TEMPLATE_SITE );
}

/**
 * Enqueue any step type registration assets
 */
function enqueue_step_type_assets() {
	do_action( 'groundhogg_enqueue_step_type_assets' );
}

/**
 * Enqueue assets for scheduling broadcasts
 */
function enqueue_broadcast_assets() {
	wp_enqueue_script( 'groundhogg-admin-send-broadcast' );
	wp_enqueue_style( 'groundhogg-admin-element' );
	enqueue_filter_assets();
	do_action( 'groundhogg_enqueue_broadcast_assets' );
}

/**
 * Enqueue assets for the broadcast calendar
 */
function enqueue_broadcast_calendar_assets() {
	enqueue_broadcast_assets();
	wp_enqueue_script( 'groundhogg-admin-broadcast-calendar' );
	do_action( 'groundhogg_enqueue_broadcast_calendar_assets' );
}

/**
 * What the email editor's footer block shows: the business name and address, the phone, privacy policy and terms
 * links, and the unsubscribe line. Also used to write footer blocks without the editor, see Email_Block_Renderer.
 *
 * @return array business_name, address, links (tel, privacy, terms: HTML or false), unsubscribe
 */
function get_email_editor_footer() {

	$tel            = get_option( 'gh_phone' );
	$terms          = get_option( 'gh_terms' );
	$privacy_policy = get_option( 'gh_privacy_policy' ) ?: get_privacy_policy_url();

	return [
		'business_name' => get_option( 'gh_business_name', get_bloginfo() ),
		'address'       => do_replacements( '{business_address}' ),
		'links'         => [
			'tel'     => $tel ? html()->e( 'a', [ 'href' => 'tel:' . $tel ], $tel ) : false,
			'privacy' => $privacy_policy ? html()->e( 'a', [ 'href' => $privacy_policy ], esc_html__( 'Privacy Policy', 'groundhogg' ) ) : false,
			'terms'   => $terms ? html()->e( 'a', [ 'href' => $terms ], __( 'Terms', 'groundhogg' ) ) : false,
		],
		/* translators: %s: the unsubscribe link */
		'unsubscribe'   => sprintf( __( 'Don\'t want these emails? %s.', 'groundhogg' ), html()->e( 'a', [
			'href' => '#unsubscribe_link#'
		], __( 'Unsubscribe', 'groundhogg' ) ) ),
	];
}

/**
 * Enqueue the new block editor
 */
function enqueue_email_block_editor_assets( $extra = [] ) {

	wp_enqueue_style( 'groundhogg-email-block-editor' );
	wp_enqueue_script( 'groundhogg-email-block-editor' );

	enqueue_filter_assets();

	wp_enqueue_editor();
	wp_enqueue_media();
	wp_enqueue_code_editor( [
		'type' => 'text/html'
	] );

	wp_enqueue_script( 'htmlhint' );
	wp_enqueue_script( 'csslint' );

	$post_types = array_map( function ( $post_type ) {

		/**
		 * @var $post_type \WP_Post_Type
		 */
		$taxonomies = get_object_taxonomies( $post_type->name, 'objects' );

		$taxonomies = array_map( function ( $tax ) {
			return [
				'label'        => $tax->label,
				'name'         => $tax->name,
				'rest_base'    => $tax->rest_base,
				'show_in_rest' => $tax->show_in_rest,
				'public'       => $tax->public
			];
		}, $taxonomies );

		return [
			'name'         => $post_type->name,
			'labels'       => $post_type->labels,
			'taxonomies'   => $taxonomies,
			'show_in_rest' => $post_type->show_in_rest,
			'rest_base'    => $post_type->rest_base
		];

	}, get_post_types( [ 'public' => true ], false ) );

	$block_defaults = get_option( 'gh_email_editor_block_defaults' );
	if ( ! is_array( $block_defaults ) ) {
		$block_defaults = [
			'version' => '1.0'
		];
	}

	$localized = array_merge( [
		'footer'        => get_email_editor_footer(),
		'colorPalette'  => get_option( 'gh_email_editor_color_palette', [] ),
		'globalFonts'   => get_option( 'gh_email_editor_global_fonts', [] ),
		'builtInFonts'  => \Groundhogg\Abilities\Emails\Email_Block_Style::FONTS,
		'fontWeights'   => \Groundhogg\Abilities\Emails\Email_Block_Style::FONT_WEIGHTS,
		'customFonts'   => Email_Fonts::get(),
		'canManageFonts' => current_user_can( 'manage_options' ),
		'siteFonts'     => current_user_can( 'manage_options' ) ? Email_Fonts::site_fonts_for_editor() : [],
		'globalSocials' => get_option( 'gh_email_editor_global_social_accounts', [] ),
		'blockDefaults' => $block_defaults,
		'imageSizes'    => array_values( get_intermediate_image_sizes() ),
		'assets'        => [
			'logo' => has_custom_logo() ? wp_get_attachment_image_src( get_theme_mod( 'custom_logo' ), 'full' ) : false,
		],
		'post_types'     => $post_types,
		// the multilingual plugin's slug for each language, so post pickers and previews list the posts in the
		// email's language: a language version's, or the site's default for any other email
		'languageSlugs'  => Multilingual::get_language_slugs(),
		'languageRest'   => Multilingual::is_active() ? Multilingual::get_language_rest_roots() : [],
		'defaultLocale'  => Multilingual::is_active() ? Multilingual::get_default_locale() : '',
		'senderProfiles' => get_sender_profiles(),
		// whether there's an inbox to send replies to, for the setting of an email that does
		'inboxActive'    => \Groundhogg\Classes\Inbox::is_active(),
	], $extra );

	wp_add_inline_script( 'groundhogg-email-block-editor', 'const _BlockEditor = ' . wp_json_encode( $localized ), 'before' );
    // preload global blocks
    $globalBlocksQuery = new Table_Query( 'emails' );
    $globalBlocksQuery->where( 'message_type', 'global_block' );
    $blocks = $globalBlocksQuery->get_objects( Email::class );
	wp_add_inline_script( 'groundhogg-email-block-editor', 'Groundhogg.stores.emails.itemsFetched(' . wp_json_encode( $blocks ) . ');', 'before' );

	do_action( 'groundhogg/enqueue_email_block_editor_assets' );
}

/**
 * Enqueue any step type registration assets
 */
function enqueue_filter_assets() {

	static $called;

	if ( $called ) {
		return;
	}

	// call only once?
	$called = true;

	wp_enqueue_script( 'groundhogg-admin-filter-contacts' );
	wp_enqueue_style( 'groundhogg-admin-filters' );

	$localeDropdown = wp_dropdown_languages( [
		'name'                  => 'filter_locale',
		'id'                    => 'filter-locale',
		'multiple'              => true,
		'echo'                  => false,
		'explicit_option_en_us' => true,
	] );

	wp_add_inline_script( 'groundhogg-admin-filter-contacts', "const GroundhoggLocalDropdown = `$localeDropdown`" );

	do_action( 'groundhogg_enqueue_filter_assets' );
}

/**
 * Get the original link from the referer_hash
 *
 * @param $hash
 *
 * @return false|string
 */
function get_referer_from_referer_hash( $hash ) {
	return get_db( 'activity' )->get_column_by( 'referer', 'referer_hash', $hash );
}

/**
 * Changes the contact query vars in a query pre version 2.5 to a filters query so that
 * the filters show in the new contact filtering search
 *
 * The search query pre 2.5 is all an AND clauses
 *
 * @param $query
 *
 * @return array|false
 */
function get_filters_from_old_query_vars( $query = [] ) {

	$filters = [ [] ];

	$common_query_filters = [
		'first_name',
		'last_name',
		'email',
	];

	// First Name | Last Name | Email
	foreach ( $common_query_filters as $common_query_filter ) {
		if ( isset_not_empty( $query, $common_query_filter ) ) {
			$filters[0][] = [
				'type'    => $common_query_filter,
				'compare' => get_array_var( $query, $common_query_filter . '_compare', 'contains' ),
				'value'   => $query[ $common_query_filter ]
			];
		}
	}

	// Optin Status
	if ( isset_not_empty( $query, 'optin_status' ) ) {
		$filters[0][] = [
			'type'    => 'optin_status',
			'compare' => 'in',
			'value'   => wp_parse_id_list( $query['optin_status'] )
		];
	}

	// Optin Status
	if ( isset_not_empty( $query, 'optin_status_exclude' ) ) {
		$filters[0][] = [
			'type'    => 'optin_status',
			'compare' => 'not_in',
			'value'   => wp_parse_id_list( $query['optin_status_exclude'] )
		];
	}

	// Contact owner
	if ( isset_not_empty( $query, 'owner' ) ) {
		$filters[0][] = [
			'type'    => 'owner',
			'compare' => 'in',
			'value'   => wp_parse_id_list( $query['owner'] )
		];
	}

	// Tags
	if ( isset_not_empty( $query, 'tags_include' ) ) {
		$filters[0][] = [
			'type'     => 'tags',
			'compare'  => 'includes',
			'compare2' => isset_not_empty( $query, 'tags_include_needs_all' ) ? 'any' : 'all',
			'tags'     => wp_parse_id_list( $query['tags_include'] )
		];
	}

	// Tags
	if ( isset_not_empty( $query, 'tags_exclude' ) ) {
		$filters[0][] = [
			'type'     => 'tags',
			'compare'  => 'excludes',
			'compare2' => isset_not_empty( $query, 'tags_excludes_needs_all' ) ? 'any' : 'all',
			'tags'     => wp_parse_id_list( $query['tags_exclude'] ),
		];
	}

	if ( isset_not_empty( $query, 'date_query' ) ) {

		$date_query = $query['date_query'];

		$compare = false;
		// between
		if ( isset_not_empty( $date_query, 'after' ) && isset_not_empty( $date_query, 'before' ) ) {
			$compare = 'between';
		} else if ( isset_not_empty( $date_query, 'after' ) ) {
			$compare = 'after';
		} else if ( isset_not_empty( $date_query, 'before' ) ) {
			$compare = 'before';
		}

		$filters[0][] = [
			'type'       => 'date_created',
			'date_range' => $compare,
			'after'      => get_array_var( $date_query, 'after' ),
			'before'     => get_array_var( $date_query, 'before' )
		];
	}

	if ( isset_not_empty( $query, 'date_before' ) || isset_not_empty( $query, 'date_after' ) ) {

		$compare = 'between';
		// between
		if ( isset_not_empty( $query, 'date_before' ) && isset_not_empty( $query, 'date_after' ) ) {
			$compare = 'between';
		} else if ( isset_not_empty( $query, 'date_after' ) ) {
			$compare = 'after';
		} else if ( isset_not_empty( $query, 'date_before' ) ) {
			$compare = 'before';
		}

		$filters[0][] = [
			'type'       => 'date_created',
			'date_range' => $compare,
			'after'      => get_array_var( $query, 'date_after' ),
			'before'     => get_array_var( $query, 'date_before' )
		];
	}

	if ( isset_not_empty( $query, 'report' ) ) {

		$events_query = wp_parse_args( $query['report'], [
			'event_type' => Event::FUNNEL,
			'status'     => 'complete',
		] );

		$map = [
			'step'   => 'step_id',
			'funnel' => 'funnel_id',
			'start'  => 'after',
			'end'    => 'before',
			'type'   => 'event_type',
		];

		foreach ( $map as $old_key => $new_key ) {
			if ( $val = get_array_var( $events_query, $old_key ) ) {
				$events_query[ $new_key ] = $val;
			}
		}

		switch ( absint( $events_query['event_type'] ) ) {
			default:
			case Event::FUNNEL:
				$filters[0][] = [
					'type'       => 'funnel_history',
					'status'     => $events_query['status'],
					'funnel_id'  => absint( get_array_var( $events_query, 'funnel_id' ) ),
					'step_id'    => absint( get_array_var( $events_query, 'step_id' ) ),
					'date_range' => 'between',
					'after'      => Ymd_His( absint( get_array_var( $events_query, 'after' ) ) ),
					'before'     => Ymd_His( absint( get_array_var( $events_query, 'before' ) ) )
				];

				break;

			case Event::BROADCAST:

				$broadcast_id = absint( get_array_var( $events_query, 'step_id' ) );
				$broadcast    = new Broadcast( $broadcast_id );

				if ( $broadcast->exists() ) {
					$filters[0][] = [
						'type'         => 'broadcast_received',
						'status'       => $broadcast->is_sent() ? 'complete' : 'waiting',
						'broadcast_id' => $broadcast_id,
					];
				}

				break;
			case Event::EMAIL_NOTIFICATION:
				break;
		}
	}

	if ( isset_not_empty( $query, 'activity' ) ) {

		$activity_query = wp_parse_args( $query['activity'], [
			'activity_type' => ''
		] );

		$map = [
			'step'   => 'step_id',
			'funnel' => 'funnel_id',
			'start'  => 'after',
			'end'    => 'before',
		];

		foreach ( $map as $old_key => $new_key ) {
			if ( $val = get_array_var( $activity_query, $old_key ) ) {
				$activity_query[ $new_key ] = $val;
			}
		}

		switch ( $activity_query['activity_type'] ) {
			default:
				break;
			case Activity::SMS_CLICKED:
				$filters[0][] = [
					'type'         => 'broadcast_link_clicked',
					'broadcast_id' => absint( $activity_query['step_id'] ),
					'link'         => get_array_var( $activity_query, 'referer', get_referer_from_referer_hash( get_array_var( $activity_query, 'referer_hash' ) ) ),
				];
				break;
			case Activity::EMAIL_CLICKED:
				if ( get_array_var( $activity_query, 'funnel_id' ) == Broadcast::FUNNEL_ID ) {
					$filters[0][] = [
						'type'         => 'broadcast_link_clicked',
						'broadcast_id' => absint( $activity_query['step_id'] ),
						'link'         => get_array_var( $activity_query, 'referer', get_referer_from_referer_hash( get_array_var( $activity_query, 'referer_hash' ) ) ),
					];
				} else {
					$filters[0][] = [
						'type'          => 'email_link_clicked',
						'count_compare' => 'greater_than_or_equal_to',
						'count'         => 1,
						'email_id'      => absint( $activity_query['email_id'] ),
						'link'          => get_array_var( $activity_query, 'referer', get_referer_from_referer_hash( get_array_var( $activity_query, 'referer_hash' ) ) ),
						'after'         => Ymd_His( absint( get_array_var( $activity_query, 'after' ) ) ),
						'before'        => Ymd_His( absint( get_array_var( $activity_query, 'before' ) ) ),
						'date_range'    => 'between',
					];
				}
				break;
			case Activity::EMAIL_OPENED:

				if ( get_array_var( $activity_query, 'funnel_id' ) == Broadcast::FUNNEL_ID ) {

					$filters[0][] = [
						'type'         => 'broadcast_opened',
						'broadcast_id' => absint( $activity_query['step_id'] )
					];

				} else {
					$filters[0][] = [
						'type'          => 'email_opened',
						'count_compare' => 'greater_than_or_equal_to',
						'count'         => 1,
						'email_id'      => absint( get_array_var( $activity_query, 'email_id' ) ),
						'after'         => Ymd_His( absint( get_array_var( $activity_query, 'after' ) ) ),
						'before'        => Ymd_His( absint( get_array_var( $activity_query, 'before' ) ) ),
						'date_range'    => 'between',
					];
				}

				break;
		}

	}

	// Meta
	$meta_compare_map = [
		'='          => 'equals',
		'!='         => 'not_equals',
		'>'          => 'greater_than',
		'gt'         => 'greater_than',
		'<'          => 'less_than',
		'lt'         => 'less_than',
		'>='         => 'greater_than_or_equal_to',
		'gt_eq'      => 'greater_than_or_equal_to',
		'<='         => 'less_than_or_equal_to',
		'lt_eq'      => 'less_than_or_equal_to',
		'REGEXP'     => 'contains',
		'NOT REGEXP' => 'not_contains',
		'EXISTS'     => 'not_empty',
		'NOT EXISTS' => 'empty',
	];

	// Meta Key
	if ( isset_not_empty( $query, 'meta_key' ) ) {
		$filters[0][] = [
			'type'    => 'meta',
			'meta'    => $query['meta_key'],
			'compare' => get_array_var( $meta_compare_map, get_array_var( $query, 'meta_compare' ), 'equals' ),
			'value'   => get_array_var( $query, 'meta_value' )
		];
	}

	$filters = apply_filters( 'groundhogg/get_filters_from_old_query_vars', $filters, $query );

	// Filters is an array[] so wrap in another array
	return ! empty( $filters[0] ) ? $filters : [];
}

/**
 * Whether the admin bar widget is enabled or not.
 *
 * @return mixed|void
 */
function is_admin_bar_widget_disabled() {
	return apply_filters( 'groundhogg/is_admin_bar_widget_disabled', is_user_preference_enabled( 'gh_is_admin_bar_widget_disabled' ) );
}

/**
 * Implodes a string list surrounded by quotes, useful for SQL queries.
 * Also uses esc_sql, so don't forget to not double escape.
 *
 * @param $items
 *
 * @return string
 */
function implode_in_quotes( $items ) {
	return implode( ',', array_map( function ( $item ) {
		$item = esc_sql( $item );

		return "'$item'";
	}, $items ) );
}

/**
 * Same as implode in quotes but will handle integers differently
 * Also uses esc_sql, so don't forget to not double escape.
 *
 * @param $items
 *
 * @return string
 */
function maybe_implode_in_quotes( $items ) {
	return implode( ',', array_map( function ( $i ) {
		$i = esc_sql( $i );

		if ( is_numeric( $i ) ) {
			return intval( $i );
		} else if ( is_string( $i ) ) {
			return "'{$i}'";
		}

		return $i;
	}, $items ) );
}

/**
 * Explodes a string, but returns an array if the given is an array already
 *
 * @param string|array $string
 * @param string       $separator
 *
 * @return array
 */
function maybe_explode( $string, string $separator = ',' ) {

	if ( is_array( $string ) ) {
		return $string;
	}

	return explode( $separator, $string );
}

/**
 * Trim all elements in an array
 *
 * @param array $array
 *
 * @return array
 */
function array_trim( array $array ) {
	return array_map( 'trim', $array );
}

/**
 * Get the current visitors IP address
 *
 * @return string
 */
function get_current_ip_address() {
	return utils()->location->get_real_ip();
}

/**
 * Collapse long strings into shorter ones by replacing the middle with "..."
 *
 * @param     $str
 * @param int $size
 *
 * @return mixed|string
 */
function collapse_string( $str, $size = 30 ) {

	if ( strlen( $str ) <= $size ) {
		return $str;
	}

	$before = ( $size / 2 ) - 1;
	$after  = ( $size / 2 ) - 2;

	return sprintf( '%s...%s', substr( $str, 0, $before ), substr( $str, - $after, $after ) );
}

/**
 * Is a consent plugin that supports the WP Consent API managing consent on this site?
 *
 * The API says everything is allowed when nothing is managing consent, so this is only true when the API is installed
 * and a consent plugin has declared a consent type, otherwise the consent cookie setting still decides.
 *
 * @return bool
 */
function is_wp_consent_api_active() {
	// wp_get_consent_type() is '' when no consent plugin has set a type (older versions of the API gave false)
	return function_exists( 'wp_has_consent' )
	       && function_exists( 'wp_get_consent_type' )
	       && ! empty( wp_get_consent_type() );
}

/**
 * The WP Consent API category that tracking cookies are checked against
 *
 * @return string
 */
function get_wp_consent_api_category() {

	/**
	 * Filter the WP Consent API category visitors must allow before tracking cookies are set.
	 *
	 * @param string $category functional, preferences, statistics, statistics-anonymous or marketing
	 */
	return apply_filters( 'groundhogg/consent_category', 'marketing' );
}

/**
 * Has the current visitor accepted cookies
 *
 * @return bool|mixed|void
 */
function has_accepted_cookies() {

	// GDPR features are not enabled, so consent is implicit
	if ( ! Plugin::$instance->preferences->is_gdpr_enabled() ) {
		return apply_filters( 'groundhogg/has_accepted_cookies', true );
	}

	// A consent plugin is reporting consent through the WP Consent API
	if ( is_wp_consent_api_active() ) {
		return apply_filters( 'groundhogg/has_accepted_cookies', (bool) wp_has_consent( get_wp_consent_api_category() ) );
	}

	$cookie_name  = get_option( 'gh_consent_cookie_name' );
	$cookie_value = get_option( 'gh_consent_cookie_value' );

	return apply_filters( 'groundhogg/has_accepted_cookies', get_cookie( $cookie_name ) == $cookie_value );
}

/**
 * Calls a method of each on each item
 *
 * @param $array  mixed[]
 * @param $method callable
 *
 * @return array|false[]
 */
function array_map_to_method( $array, $method ) {
	return array_map( function ( $item ) use ( $method ) {

		if ( method_exists( $item, $method ) ) {
			return call_user_func( [ $item, $method ] );
		}

		return false;
	}, $array );
}

/**
 * Take a list of stuff that may or may not be tag Ids
 * and return a list of those Ids or tag objects
 *
 * Things which can be passed
 *
 * Tag[]
 * int[]
 * string[]: ['16', '22', '96']
 * string[]: ['my-tag', 'another-tag', 'third-tag']
 * string[]: ['My Tag', 'Another Tag', 'Third Tag']
 * Tag
 * int
 * string: '16,22,96,41'
 * string: 'my-tag',
 * string: 'My tag'
 *
 * @param mixed  $maybe_tags stuff that might be tags
 * @param string $as         accepts ID | slug | name
 * @param bool   $create     whether to create a new tag if the given one does not exist.
 *
 * @return mixed[]
 */
function parse_tag_list( $maybe_tags, $as = 'ID', $create = true ) {

	// Some falsy value? Return false
	if ( empty( $maybe_tags ) ) {
		return [];
	}

	if ( is_array( $maybe_tags ) ) {

		$tags = array_map( function ( $maybe_tag ) use ( $create ) {

			if ( empty( $maybe_tag ) ) {
				return false;
			}

			if ( is_a( $maybe_tag, Tag::class ) ) {
				return $maybe_tag;
			}

			if ( is_numeric( $maybe_tag ) ) {
				return new Tag( $maybe_tag );
			}

			if ( is_string( $maybe_tag ) ) {

				$slug = sanitize_title( $maybe_tag );

				// This will create a new tag if it doesn't exist already :)
				if ( $create ) {
					return new Tag( [
						'tag_name' => $maybe_tag,
						'tag_slug' => $slug
					] );
				}

				return new Tag( $slug, 'tag_slug' );
			}

			return false;

		}, $maybe_tags );

	} else if ( is_a( $maybe_tags, Tag::class ) ) {
		$tags = [ $maybe_tags ];
	} else if ( is_numeric( $maybe_tags ) ) {
		$tags = [ new Tag( $maybe_tags ) ];
	} else if ( is_string( $maybe_tags ) ) {
		// it's a comma separated list
		if ( str_contains( $maybe_tags, ',' ) ) {
			$tags = parse_tag_list( maybe_explode( $maybe_tags ), 'tags' );
		} else {

			// if create is true, use the query and create method, otherwise use the slug
			$tags = [
				$create ? new Tag( [
					'tag_name' => $maybe_tags,
					'tag_slug' => sanitize_title( $maybe_tags )
				] ) : new Tag( sanitize_title( $maybe_tags ), 'tag_slug' )
			];
		}

	} else {
		// Return an empty array instead...
		return [];
	}

	$tags = array_filter( $tags, function ( $tag ) {
		return is_a( $tag, Tag::class ) && $tag->exists();
	} );

	switch ( $as ) {
		case 'ID':
			return array_map_to_method( $tags, 'get_id' );
		case 'slug':
			return array_map_to_method( $tags, 'get_slug' );
		case 'name':
			return array_map_to_method( $tags, 'get_name' );
		default:
		case 'tags':
		case 'object':
			return $tags;
	}
}

/**
 * Add a new log entry
 *
 * @param        $event
 * @param string $name
 * @param string $value
 *
 * @return void
 */
function log( $event, $name = '', $value = '' ) {
	get_db( 'logs' )->add( [
		'event' => sanitize_key( $event ),
		'name'  => sanitize_text_field( $name ),
		'value' => sanitize_text_field( $value )
	] );
}

/**
 * Whether WP FUsion is active or not
 *
 * @return bool
 */
function is_wp_fusion_active() {
	return defined( 'WP_FUSION_VERSION' );
}

/**
 * Get the hostname of an email address
 *
 * @param $email string
 *
 * @return false|mixed|string
 */
function get_email_address_hostname( $email ) {

	if ( ! is_email( $email ) ) {
		return false;
	}

	$parts = explode( '@', $email );

	return $parts[1];
}

/**
 * List of free email providers
 *
 * @return array|mixed
 */
function get_free_email_providers() {
	static $providers = [];

	// initialize providers
	if ( empty( $providers ) ) {
		$providers = json_decode( files()->get( GROUNDHOGG_ASSETS_PATH . 'lib/free-email-providers.json' ), true );

		/**
         * Allow adding additional free providers
         *
		 * @param $providers array
		 */
        $providers = apply_filters( 'groundhogg/free_email_providers', $providers );
	}

    return $providers;
}

/**
 * If the given email is from a free inbox provider
 *
 * @param $email string
 */
function is_free_email_provider( $email ) {

	if ( ! is_email( $email ) ) {
		return false;
	}

	/**
	 * Filter whether a given email is free or not
     *
     * @param bool $is_free whether the email was already marked as free
     * @param string $email the full email address being checked
     * @param string $hostname the parsed hostname of the email address
	 */
	return apply_filters( 'groundhogg/is_free_email_provider', in_array( get_email_address_hostname( $email ), get_free_email_providers() ), $email, get_email_address_hostname( $email ) );
}

/**
 * Filter object array based on exists
 *
 * @param $array
 *
 * @return array
 */
function filter_object_exists( $array ) {
	return array_filter( $array, function ( $obj ) {
		return method_exists( $obj, 'exists' ) && $obj->exists();
	} );
}

add_action( 'delete_user_form', __NAMESPACE__ . '\select_contact_owner_to_reassign', 10, 2 );

/**
 * Show a dropdown to reassign any contacts or other assigned objects to the new user
 *
 * @param $current_user \WP_User
 * @param $all_ids      int[]
 *
 * @return void
 */
function select_contact_owner_to_reassign( $current_user, $all_ids ) {

	$num_related_contacts = get_db( 'contacts' )->count( [
		'users_include' => $all_ids
	] );

	if ( $num_related_contacts > 0 ):

		?>
        <fieldset>
            <p>
                <legend><?php esc_html_e( 'Also delete contact records related to these users?', 'groundhogg' ); ?></legend>
            </p>
            <p><?php html( html()->checkbox( [
			        /* translators: %s: the number of contacts */
			        'label' => esc_html( sprintf( _n( 'Delete %s related contact record', 'Delete %s related contact records', $num_related_contacts, 'groundhogg' ), number_format_i18n( $num_related_contacts ) ) ),
					'name'  => 'delete_related_contact_records'
		        ] ) ) ?></p>
        </fieldset>
	<?php
	endif;


	$has_owned_content = get_db( 'contacts' )->count( [
			'owner' => $all_ids
		] ) > 0 || get_db( 'funnels' )->count( [
			'author' => $all_ids
		] ) > 0 || get_db( 'emails' )->count( [
			'author' => $all_ids
		] ) > 0;

	$has_owned_content = apply_filters( 'groundhogg/user_has_crm_content', $has_owned_content );

	if ( $has_owned_content ):

		?>
        <fieldset>
            <p>
                <legend><?php echo esc_html( _n( 'Who should CRM data owned by this user be reassigned to?', 'Who should CRM data owned by these users be reassigned to?', count( $all_ids ), 'groundhogg' ) ); ?></legend>
            </p>
            <p><?php html( html()->dropdown_owners( [
					'name'        => 'reassign_groundhogg_owner',
					'option_none' => false,
					'exclude'     => $all_ids
				] ) ) ?></p>
        </fieldset>
	<?php

	endif;

}

add_action( 'delete_user', __NAMESPACE__ . '\do_reassignments_when_user_deleted', 10, 2 );

/**
 * Reassign any deleted owner content to the new owner
 *
 * @param $id
 * @param $reassign
 *
 * @return void
 */
function do_reassignments_when_user_deleted( $id, $reassign ) {

	// We're not in the admin screen
	if ( ! is_admin() ) {
		return;
	}

	$delete_contact_records = get_request_var( 'delete_related_contact_records' );
	$new_owner              = absint( get_request_var( 'reassign_groundhogg_owner' ) );

	// Delete the related contact record if required
	if ( $delete_contact_records ) {
		$contact = get_contactdata( $id, true );

		if ( $contact && $contact->exists() ) {
			$contact->delete();
		}
	}

	// if a new owner was provided and the delete user was an owner
	if ( $new_owner && user_can( $id, 'view_contacts' ) && user_can( $new_owner, 'view_contacts' ) ) {

		/**
		 * Notify other plugins of owner re-assignment
		 *
		 * @param $user_id   int the ID of the deleted user
		 * @param $new_owner int the ID of the new owner
		 */
		do_action( 'groundhogg/owner_deleted', $id, $new_owner );
	}
}

/**
 * Minify html content
 *
 * @param $content
 *
 * @return string
 */
function minify_html( $content ) {
	$search = array(
		'/\>[^\S ]+/s',     // strip whitespaces after tags, except space
		'/[^\S ]+\</s',     // strip whitespaces before tags, except space
		'/(\s)+/s',         // shorten multiple whitespace sequences
		'/<!--(.|\s)*?-->/', // Remove HTML comments,
		'/\>\s+\</m' // Remove HTML comments,
	);

	$replace = array(
		'>',
		'<',
		'\\1',
		'',
		'><',
	);

	return preg_replace( $search, $replace, $content );
}

/**
 * Whether Google Recaptcha is enabled
 *
 * @return bool
 */
function is_recaptcha_enabled() {
	return is_option_enabled( 'gh_recaptcha_site_key' ) && is_option_enabled( 'gh_recaptcha_secret_key' );
}

/**
 * Whether Google Recaptcha is enabled
 *
 * @return bool
 */
function is_turnstile_enabled() {
	return is_option_enabled( 'gh_turnstile_site_key' ) && is_option_enabled( 'gh_turnstile_secret_key' );
}

/**
 * Whether a file can be copied because the file exists or it's a downloadable URL of the same hostname
 *
 * @param $file string
 *
 * @return bool
 */
function is_copyable_file( $file ) {

	// the file exists on the server
	if ( file_exists( $file ) ) {
		// no streams allowed here, only absolute paths
		return ! str_contains( $file, '://' );
	}

	// if a url was provided using https:// check that the file is hosted locally first
	return get_hostname( $file ) === get_hostname();
}

/**
 * Whether a value is a URL to a file hosted on this site, and so can be copied to a contact.
 * Unlike is_copyable_file() a path on the server is never accepted.
 *
 * @param $url mixed
 *
 * @return bool
 */
function is_copyable_url( $url ) {

	if ( ! is_string( $url ) || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), [ 'http', 'https' ], true ) ) {
		return false;
	}

	return get_hostname( $url ) === get_hostname();
}

/**
 * Process events in the event queue
 * Pass a contact to only process evenAts for a specific contact
 *
 * @param $contacts Contact|Contact[]
 *
 * @return bool|WP_Error[]
 */
function process_events( $contacts = [] ) {

	if ( empty( $contacts ) ) {
		return false;
	}

	// Event queue is already in progress
	if ( Event_Queue::is_processing() ) {
		return true;
	}

	$process = new Process_Contact_Events( $contacts );

	return $process->has_errors() ? $process->get_errors() : true;
}

/**
 * Backwards compat for encrypted ID vs slug
 *
 * @param $data
 *
 * @return int|mixed
 */
function maybe_url_decrypt_id( $data ) {
	return absint( decrypt( urldecode( $data ) ) ) ?: $data;
}

function iframe_js() {
	?>
    <script>
      if (window.self !== window.top) {
        document.querySelector('html').classList.add('iframed')
      }
    </script>
	<?php
}

add_action( 'admin_head', __NAMESPACE__ . '\iframe_js', 9 );

/**
 * Whether the current locale is english or not
 *
 * @return bool
 */
function site_locale_is_english() {
	return in_array( get_locale(), [
		'en',
		'en-us',
		'en_US',
		'en-au',
		'en_AU',
		'en-ca',
		'en_CA',
		'en-gb',
		'en_GB',
	] );
}

/**
 * Whether custom step names should be forced instead of created based on settings
 *
 * @return bool
 */
function force_custom_step_names() {
	return is_option_enabled( 'gh_force_custom_step_names' ) || ! site_locale_is_english();
}

/**
 * Wrap text in <b> tag
 *
 * @param $content
 *
 * @return string
 */
function bold_it( $content ) {
	return html()->e( 'b', [], $content, false );
}

/**
 * Wrap text in <code> tag
 *
 * @param $content
 *
 * @return string
 */
function code_it( $content ) {
	return html()->e( 'code', [], $content, false );
}

/**
 * Wrap text in <pre> tag
 *
 * @param $content
 *
 * @return string
 */
function pre_it( $content ) {
	return html()->e( 'pre', [], $content, false );
}

function array_bold( $array ) {
	return array_map( function ( $item ) {
		return bold_it( $item );
	}, $array );
}

function array_code( $array ) {
	return array_map( function ( $item ) {
		return code_it( $item );
	}, $array );
}

function andList( $array ) {
	if ( empty( $array ) ) {
		return '';
	}

	// a list that was filtered has gaps in its keys, and the first and last item are what's wanted
	$array = array_values( $array );

	if ( count( $array ) === 1 ) {
		return $array[0];
	}

	/* translators: 1: all items in a list except the last, 2: the last item; used when joining with "and" */
	return sprintf( esc_html_x( '%1$s and %2$s', 'and preceding the last item in a list', 'groundhogg' ),
		implode( ', ', array_slice( $array, 0, - 1 ) ), $array[ count( $array ) - 1 ] );
}

function orList( $array ) {
	if ( empty( $array ) ) {
		return '';
	}
	if ( count( $array ) === 1 ) {
		return $array[0];
	}

	/* translators: 1: all items in a list except the last, 2: the last item; used when joining with "or" */
	return sprintf( esc_html_x( '%1$s or %2$s', 'or preceding the last item in a list', 'groundhogg' ),
		implode( ', ', array_slice( $array, 0, - 1 ) ), $array[ count( $array ) - 1 ] );
}

/**
 * Returns the current user's timezone
 *
 * @return \DateTimeZone
 */
function get_user_timezone() {

	$tz = utils()->location->ip_info( null, 'time_zone' );

	if ( $tz ) {
		return new \DateTimeZone( $tz );
	}

	return wp_timezone();
}

/**
 * Add the ordinal suffix to a number;
 *
 * @param $num
 *
 * @return string
 */
function ordinal_suffix( $num ) {
	$num = intval( $num );
	$num = $num % 100; // protect against large numbers
	if ( $num < 11 || $num > 13 ) {
		switch ( $num % 10 ) {
			case 1:
				return $num . 'st';
			case 2:
				return $num . 'nd';
			case 3:
				return $num . 'rd';
		}
	}

	return $num . 'th';
}

/**
 * If funnel events go missing, this will restore them
 *
 * @return void
 */
function restore_missing_funnel_events() {
	global $wpdb;

	$events_table = \Groundhogg\get_db( 'events' );
	$last_30_days = strtotime( '30 days ago' );

	$SQL = "SELECT contact_id,funnel_id FROM $events_table->table_name 
WHERE event_type = 1 AND time > $last_30_days AND status = 'complete' GROUP BY contact_id, funnel_id";

	$results = $wpdb->get_results( $SQL );

	foreach ( $results as $record ) {

		// Get most recent event for the given funnel
		$_event = $events_table->query( [
			'contact_id' => $record->contact_id,
			'funnel_id'  => $record->funnel_id,
			'event_type' => \Groundhogg\Event::FUNNEL,
			'limit'      => 1,
			'orderby'    => 'time',
			'order'      => 'DESC'
		] );

		$event = new \Groundhogg\Event( $_event[0]->ID );

		// if the event does not exist
		// If the event did not complete
		// If the event does not have an associated step
		// If the step does not exist
		if ( ! $event->exists()
		     || ! $event->is_complete()
		     || ! $event->get_step()
		     || ! $event->get_step()->exists()
		) {
			continue;
		}

		// Do nothing if there is a pending waiting event
		if ( event_queue_db()->exists( [
			'contact_id' => $event->get_contact_id(),
			'funnel_id'  => $event->get_funnel_id(),
			'event_type' => Event::FUNNEL,
			'status'     => Event::WAITING
		] ) ) {
			continue;
		}

		$event->get_step()->run_after( $event->get_contact(), $event );
	}
}


/**
 * Get the scree Id of a given gh page
 *
 * @param $page
 *
 * @return string
 */
function get_gh_page_screen_id( $page = '' ) {
	$pagename = sanitize_title( white_labeled_name() );

	return "{$pagename}_page_{$page}";

}

/**
 * Is the current screen a specific Groundhogg page
 *
 * @param $page
 *
 * @return bool
 */
function current_screen_is_gh_page( $page = '' ) {
	return get_current_screen() && get_gh_page_screen_id( $page ) === get_current_screen()->id;
}

/**
 * generic function for fetching last changed in cache group
 *
 * @param $group
 *
 * @return false|mixed|string
 */
function cache_get_last_changed( $group ) {
	if ( function_exists( 'wp_cache_get_last_changed' ) ) {
		return wp_cache_get_last_changed( $group );
	}

	$last_changed = wp_cache_get( 'last_changed', $group );

	if ( ! $last_changed ) {
		$last_changed = microtime();
		wp_cache_set( 'last_changed', $last_changed, $group );
	}

	return $last_changed;
}

/**
 * Allows expiring of cache results
 *
 * @param $group
 *
 * @return void
 */
function cache_set_last_changed( $group ) {
	wp_cache_set( 'last_changed', microtime(), $group );
}

/**
 * Deletes any pending events for a given step type for the current contact
 *
 * @return false|int
 */
function clear_pending_events_by_step_type( $type, $contact = false ) {

	$contact = get_contactdata( $contact );

	if ( ! is_a_contact( $contact ) ) {
		return false;
	}

	$steps = get_db( 'steps' )->query( [
		'step_type' => $type
	] );

	if ( empty( $steps ) ) {
		return false;
	}

	$query = new Table_Query( 'event_queue' );
	$join  = $query->addJoin( 'LEFT', 'steps' );
	$join->onColumn( 'ID', 'step_id' );

	$query->where()
	      ->equals( "{$join->alias}.step_type", $type )
//          ->equals( "$join->alias.step_status", 'active' )
          ->equals( 'event_type', Event::FUNNEL )
	      ->equals( 'status', Event::WAITING )
	      ->equals( 'contact_id', $contact->get_id() );

	return $query->delete();
}

/**
 * Whether the given data is base64 encoded or not
 *
 * @param $data
 *
 * @return bool
 */
function is_base64_encoded( $data ) {
	return base64_decode( $data, true ) !== false;
}

/**
 * The best approximate date this site started using Groundhogg
 *
 * @return \DateTimeInterface
 */
function date_started_using_groundhogg() {

	$oldestContacts = db()->contacts->query( [
		'limit'   => 1,
		'orderby' => 'date_created',
		'order'   => 'ASC'
	] );

	if ( empty( $oldestContacts ) ) {
		return new DateTimeHelper();
	}

	return new DateTimeHelper( $oldestContacts[0]->date_created );
}

/**
 * The number of emails sent between a specific time frame
 *
 * @param \DateTimeInterface $from
 * @param \DateTimeInterface $to
 *
 * @return void
 */
function num_emails_sent( \DateTimeInterface $from, \DateTimeInterface $to ) {

	global $wpdb;

	$events_table = get_db( 'events' )->get_table_name();
	$steps_table  = get_db( 'steps' )->get_table_name();

	return $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM $events_table e 
                LEFT JOIN $steps_table s ON e.step_id = s.ID 
                WHERE e.status = %s AND ( s.step_type = %s OR e.event_type = %d OR e.event_type = %d)
                AND e.time >= %d AND e.time <= %d"
		, 'complete', 'send_email', Event::BROADCAST, Event::EMAIL_NOTIFICATION,
		$from->getTimestamp(), $to->getTimestamp() )
	);
}

/**
 * Tells us whether this site qualifies for review your funnel
 *
 * @return bool
 */
function qualifies_for_review_your_funnel() {

	$one_month_ago = new DateTimeHelper( '1 month ago' );

	$conditions = [
		// has at least 3 active funnels
		get_db( 'funnels' )->count( [ 'status' => 'active' ] ) >= 3,

		// using for at least 30 days
		date_started_using_groundhogg() < $one_month_ago,

		// has sent at least 1000 emails in the last month
		num_emails_sent( $one_month_ago, new DateTimeHelper( 'now' ) ) >= 1000,

		// Is a paid customer
		has_premium_features()
	];

	return ! in_array( false, $conditions );
}

/**
 * Parses a list into number and non-numeric items
 *
 * @param $list     array|string
 * @param $sanitize callable
 *
 * @return array|int[]
 */
function parse_maybe_numeric_list( $list, $sanitize = 'sanitize_text_field' ) {
	$list = wp_parse_list( $list );

	return array_map( function ( $item ) use ( $sanitize ) {
		return is_numeric( $item ) ? absint( $item ) : call_user_func( $sanitize, $item );
	}, $list );
}

/**
 * Programmatically create a task and associate it with the relevant object
 *
 * @param $args   array
 * @param $object Base_Object|Contact
 *
 * @return void
 */
function create_task( $args, $object ) {

}

/**
 * If the contact is viewing the email in the browser
 *
 * @return bool
 */
function is_browser_view() {
	return defined( 'GROUNDHOGG_IS_BROWSER_VIEW' ) && GROUNDHOGG_IS_BROWSER_VIEW;
}

/**
 * Flagger
 *
 * @param  string  $flag
 * @param $set
 *
 * @return false|mixed
 */
function flagged( string $flag, $set = null ) {
	static $flags = [];

	if ( $set !== null ) {
		$flags[ $flag ] = (bool) $set;
	}

	return $flags[ $flag ] ?? false;
}

/**
 * If an email is actually sending to the contact
 * This is used as a flag for generating replacements which may contain sensitive information
 *
 * @param bool|null $sending
 *
 * @return bool
 */
function is_sending( $sending = null ) {

	static $_sending;

	if ( $sending === null ) {
		return $_sending;
	}

	$_sending = $sending;

	return $_sending;
}

/**
 * Switch to a language, both WordPress' locale and the multilingual plugin's language, so text, posts and links are in
 * it. Undo it with restore_lang() whenever it returns true.
 *
 * @see Multilingual::switch_language()
 *
 * @param string $locale a WordPress locale, like fr_FR
 *
 * @return bool
 */
function switch_lang( $locale ): bool {
	return Multilingual::switch_language( $locale );
}

/**
 * Go back to the language before the last switch_lang()
 *
 * @see Multilingual::restore_language()
 *
 * @return bool
 */
function restore_lang(): bool {
	return Multilingual::restore_language();
}

/**
 * Makes swapping array keys easy...
 *
 * @param array $array
 * @param array $key_map
 *
 * @return array
 */
function swap_array_keys( array $array = [], array $key_map = [] ) {

	foreach ( $key_map as $old => $new ) {
		if ( isset( $array[ $old ] ) ) {
			$array[ $new ] = $array[ $old ];
		}
	}

	return $array;
}

/**
 * Main tabs in the contact profile that can be selected to open by default
 *
 * @return mixed|void
 */
function get_valid_contact_tabs() {
	return apply_filters( 'groundhogg/get_valid_contact_tabs', [
		'activity' => __( 'Activity Timeline', 'groundhogg' ),
		'notes'    => __( 'Notes', 'groundhogg' ),
		'tasks'    => __( 'Tasks', 'groundhogg' ),
		'files'    => __( 'Files', 'groundhogg' ),
		'messages' => __( 'Messages', 'groundhogg' ),
	] );
}

/**
 * The default tab to show in the contact record
 *
 * @return false|mixed|string
 */
function get_default_contact_tab() {

	if ( get_url_var( '_tab' ) ) {
		$tab = get_url_var( '_tab' );
	} else {
		$tab = get_user_meta( get_current_user_id(), 'gh_default_contact_tab', true );

		if ( empty( $tab ) ) {
			$tab = get_option( 'gh_default_contact_tab' ) ?: 'activity';
		}
	}

	return key_exists( $tab, get_valid_contact_tabs() ) ? $tab : 'activity';
}

/**
 * Standard admin ajax nonce function
 *
 * @return false|int
 */
function verify_admin_ajax_nonce() {
	return check_ajax_referer( 'admin_ajax', 'gh_admin_ajax_nonce', false );
}

/**
 * Returns the name for the day of the week given an int
 *
 * @param $number int
 *
 * @return bool|mixed
 */
function day_of_week( $number = 0 ) {
	return get_array_var( [
		'Sunday',
		'Monday',
		'Tuesday',
		'Wednesday',
		'Thursday',
		'Friday',
		'Saturday',
	], absint( $number ) );
}

/**
 * Set or get a thing...
 *
 * @param $key
 * @param $set_thing
 *
 * @return mixed|null
 */
function the_thing( $key, $set_thing = null ) {
	static $things = [];

	if ( $set_thing ) {
		$things[ $key ] = $set_thing;
	}

	return $things[ $key ] ?? null;
}

/**
 * Check referrers and maybe setup things during rest API and ajax requests from the referrer
 *
 * @return void
 */
function maybe_init_things_from_referrer() {

	if ( ! doing_rest() && ! wp_doing_ajax() ) {
		return;
	}

	$params = [];
	wp_parse_str( wp_parse_url( wp_get_referer(), PHP_URL_QUERY ), $params );

	$page   = $params['page'] ?? null;
	$action = $params['action'] ?? null;

	// if the action isn't edit we don't have to do anything
	if ( $action !== 'edit' ) {
		return;
	}

	if ( $page === 'gh_funnels' && isset( $params['funnel'] ) ) {
		$funnel = new Funnel( $params['funnel'] );
		if ( $funnel->exists() && current_user_can( 'edit_funnel', $funnel ) ) {
			the_funnel( $funnel );
		}
	}

	if ( $page === 'gh_emails' && isset( $params['email'] ) ) {
		$email = new Email( $params['email'] );
		if ( $email->exists() && current_user_can( 'edit_email', $email ) ) {
			the_email( $email );
		}
	}

	if ( $page === 'gh_contacts' && isset( $params['contact'] ) ) {
		$contact = get_contactdata( $params['contact'] );
		if ( $contact && current_user_can( 'view_contact', $contact ) ) {
			the_thing( 'contact', $contact );
		}
	}
}

add_action( 'admin_init', __NAMESPACE__ . '\maybe_init_things_from_referrer' );
add_action( 'rest_api_init', __NAMESPACE__ . '\maybe_init_things_from_referrer' );

/**
 * Sets/gets the email, for use with email templates
 *
 * @param null|Email $set_email
 *
 * @return Email|null
 */
function the_email( $set_email = null ) {
	return the_thing( 'email', $set_email );
}

/**
 * Sets/gets the event to use
 *
 * @param Event|null $set_event
 *
 * @return Event|null
 */
function the_event( $set_event = null ) {
	return the_thing( 'event', $set_event );
}

/**
 * Sets/gets the flow
 *
 * @param Funnel|null $set_flow
 *
 * @return Funnel|null
 */
function the_funnel( $set_flow = null ) {
	return the_thing( 'funnel', $set_flow );
}

/**
 * Convert hex to RGB
 * https://stackoverflow.com/questions/12228644/how-to-detect-light-colors-with-php
 *
 * @param $hexCode
 *
 * @return float|int
 */
function HEXToRGB( $hexCode ) {
	if ( $hexCode[0] == '#' ) {
		$hexCode = substr( $hexCode, 1 );
	}

	if ( strlen( $hexCode ) == 3 ) {
		$hexCode = $hexCode[0] . $hexCode[0] . $hexCode[1] . $hexCode[1] . $hexCode[2] . $hexCode[2];
	}

	$r = hexdec( $hexCode[0] . $hexCode[1] );
	$g = hexdec( $hexCode[2] . $hexCode[3] );
	$b = hexdec( $hexCode[4] . $hexCode[5] );

	return $b + ( $g << 0x8 ) + ( $r << 0x10 );
}

/**
 * Convert RGD to HSL
 * https://stackoverflow.com/questions/12228644/how-to-detect-light-colors-with-php
 *
 * @param $RGB
 *
 * @return object
 */
function RGBToHSL( $RGB ) {
	$r = 0xFF & ( $RGB >> 0x10 );
	$g = 0xFF & ( $RGB >> 0x8 );
	$b = 0xFF & $RGB;

	$r = ( (float) $r ) / 255.0;
	$g = ( (float) $g ) / 255.0;
	$b = ( (float) $b ) / 255.0;

	$maxC = max( $r, $g, $b );
	$minC = min( $r, $g, $b );

	$l = ( $maxC + $minC ) / 2.0;

	if ( $maxC == $minC ) {
		$s = 0;
		$h = 0;
	} else {
		if ( $l < .5 ) {
			$s = ( $maxC - $minC ) / ( $maxC + $minC );
		} else {
			$s = ( $maxC - $minC ) / ( 2.0 - $maxC - $minC );
		}
		if ( $r == $maxC ) {
			$h = ( $g - $b ) / ( $maxC - $minC );
		}
		if ( $g == $maxC ) {
			$h = 2.0 + ( $b - $r ) / ( $maxC - $minC );
		}
		if ( $b == $maxC ) {
			$h = 4.0 + ( $r - $g ) / ( $maxC - $minC );
		}

		$h = $h / 6.0;
	}

	$h = (int) round( 255.0 * $h );
	$s = (int) round( 255.0 * $s );
	$l = (int) round( 255.0 * $l );

	return (object) array( 'hue' => $h, 'saturation' => $s, 'lightness' => $l );
}

/**
 * Test the lightness of a hex color
 *
 * @param $hex
 * @param $compare
 *
 * @return bool
 */
function hex_is_lighter_than( $hex, $compare ) {
	$rgb = HEXToRGB( $hex );
	$hsl = RGBToHSL( $rgb );

	return $hsl->lightness > $compare;
}

/**
 * Downloads given json as JSON file
 *
 * @param $json mixed something json encodable
 * @param $name string name fo the file to export
 */
function download_json( $json, $name ) {

	status_header( 200 );
	nocache_headers();

	$export_string = wp_json_encode( $json );

	$export_name = strtolower( preg_replace( '/[^A-z0-9]/', '-', $name ) );

	header( "Content-type: text/plain" );
	header( "Content-disposition: attachment; filename=" . $export_name . ".json" );
	$file = fopen( 'php://output', 'w' );
	fputs( $file, $export_string );
	fclose( $file );
	exit();

}

/**
 * Regex that matches JSON
 *
 * @return string
 */
function get_json_regex() {
	return '(?(DEFINE)'
	       . '(?\'json\'(?>\s*(?&object)\s*|\s*(?&array)\s*))'
	       . '(?\'object\'(?>\{\s*(?>(?&pair)(?>\s*,\s*(?&pair))*)?\s*\}))'
	       . '(?\'pair\'(?>(?&STRING)\s*:\s*(?&value)))'
	       . '(?\'array\'(?>\[\s*(?>(?&value)(?>\s*,\s*(?&value))*)?\s*\]))'
	       . '(?\'value\'(?>true|false|null|(?&STRING)|(?&NUMBER)|(?&object)|(?&array)))'
	       . '(?\'STRING\'(?>"(?>\\\\(?>["\/\\\\bfnrt]|u[a-fA-F0-9]{4})|[^\\\\"\0-\x1F\x7F]+)*"))'
	       . '(?\'NUMBER\'(?>-?(?>0|[1-9][0-9]*)(?>\.[0-9]+)?(?>[eE][+-]?[0-9]+)?))'
	       . ')';
}

/**
 * Convert HTML to markdown
 *
 * @param      $string
 * @param bool $clean_up
 * @param bool $tidy_up
 * @param bool $decode   whether the text comes back as UTF-8 characters, like é rather than &eacute;. &lt; and &gt;
 *                       stay as they are either way, so text can't become a tag. False for the entities as they are.
 *
 * @return string
 *
 * @credit https://gist.github.com/gaffling/94eca5d545b1781a2ea34324b1cf7a6c
 */
function html2markdown( $string, $clean_up = true, $tidy_up = true, $decode = true ) {

	if ( empty( $string ) ) {
		return '';
	}

	// INI
	$markdown = $string;
	// USE ONLY THE BODY OF A WEBPAGE
	if ( $clean_up == true ) {
		// CORRECT THE HTML - or use https://www.barattalo.it/html-fixer/
		$dom = new \DOMDocument(); // FIX ENCODING https://stackoverflow.com/a/8218649

		// DOMDocument reads HTML as ISO-8859-1, so every character outside ASCII goes in as a numeric entity, which it
		// reads as that character whatever the script, emoji included. Only encoded, nothing is decoded before it's read.
		if ( function_exists( 'mb_encode_numericentity' ) ) {
			$markdown = mb_encode_numericentity( $markdown, [ 0x80, 0x10FFFF, 0, 0x1FFFFF ], 'UTF-8' );
		} else if ( function_exists( 'iconv' ) ) {
			$decoded = htmlspecialchars_decode( iconv( 'UTF-8', 'ISO-8859-1', htmlentities( $markdown, ENT_COMPAT, 'UTF-8' ) ), ENT_QUOTES );
			if ( ! empty( $decoded ) ) {
				$markdown = $decoded;
			}
		}

		@$dom->loadHTML( $markdown );

		$markdown = $dom->saveHTML();
		// preg_match() IS NOT SO NICE, BUT WORKS FOR ME
		preg_match( "/<body[^>]*>(.*?)<\/body>/is", $markdown, $matches );
		$markdown = $matches[1];
		$markdown = str_replace( array( "\r", "\n", "\t", '  ' ), array( '', '', '', ' ' ), $markdown );
	}
	// GET RID OF ATTRIBUTES! PARTICULARLY USEFUL WHEN CONVERTING GARBAGE WYSIWYG CODE TO MARKDOWN
	if ( $tidy_up == true ) {
		$elements = implode( '|', [
			'table',
			'tr',
			'th',
			'td',
			'ul',
			'ol',
			'li',
			'p',
			'blockquote',
			'strong',
			'b',
			'br',
			'em',
			'i',
			'hr',
			'h1',
			'h2',
			'h3',
			'h4',
			'h5',
			'h6'
		] );

		$markdown = preg_replace( "/<($elements) [^>]*?>/", "<$1>", $markdown );
	}
	// REPLACE SIMPLE TAGS WITH MARKDOWN EQUIVALENT
	$regexMap = array(
		'p'        => '',
		'\/p'      => PHP_EOL,
		'span'     => '',
		'span.*?'  => '',
		'\/span'   => '',
		'div'      => '',
		'div.*?'   => '',
		'\/div'    => '',
		'h1'       => '# ',
		'h2'       => '## ',
		'h3'       => '### ',
		'h4'       => '#### ',
		'h5'       => '##### ',
		'h6'       => '###### ',
		'\/h\d'    => PHP_EOL,
		'br'       => '  ' . PHP_EOL,
		'br\/'     => '  ' . PHP_EOL,
		'br\s\/'   => '  ' . PHP_EOL,
		'hr'       => PHP_EOL . '---' . PHP_EOL . PHP_EOL,
		'hr.*?'    => PHP_EOL . '---' . PHP_EOL . PHP_EOL,
		'strong'   => '**',
		'\/strong' => '**',
		'b'        => '**',
		'\/b'      => '**',
		'em'       => '_',
		'\/em'     => '_',
		'i'        => '_',
		'\/i'      => '_',
	);
	foreach ( $regexMap as $el => $replacement ) {
		$markdown = preg_replace( "/\<$el\>/i", $replacement, $markdown );
	}

	// IMAGES
	if ( preg_match_all( '/<img.*src="([^\s"]*?)".*?\/?>/i', $markdown, $matches ) ) {
		foreach ( $matches[0] as $i => $img_markup ) {
			$url = $matches[1][ $i ];
			$alt = '';
			if ( preg_match( '/alt="([^"]*?)"/i', $img_markup, $alt_match ) ) {
				$alt = $alt_match[1];
			}
			if ( $alt == '' and preg_match( '/title="([^"]*?)"/i', $img_markup, $alt_match ) ) {
				$alt = $alt_match[1];
			}
			$img_markdown = '![' . $alt . '](' . $url . ')';
			$markdown     = str_replace( $img_markup, $img_markdown, $markdown );
		}
	}
	// LINKS
	if ( preg_match_all( '/<a.*?href="([^\s"]*?)".*?>(.*?)?<\/a>/is', $markdown, $matches ) ) {
		foreach ( $matches[0] as $i => $a_markup ) {
			$href       = $matches[1][ $i ];
			$text       = $matches[2][ $i ];
			$a_markdown = '[' . $text . '](' . $href . ')';
			$markdown   = str_replace( $a_markup, $a_markdown, $markdown );
		}
	}
	// UNORDERED LISTS
	if ( preg_match_all( '/<ul>(.*?)<\/ul>/is', $markdown, $ul_matches ) ) {
		$markdown = preg_replace( '/<ul>|<\/ul>/i', '', $markdown );
		foreach ( $ul_matches[0] as $ul ) {
			if ( preg_match_all( '/[\t ]?<li>(.*?)<\/li>/is', $ul, $list_items_ul ) ) {
				foreach ( $list_items_ul[0] as $i => $ulli_markup ) {
					$ulli_inner    = trim( $list_items_ul[1][ $i ] );
					$ulli_markdown = ' * ' . $ulli_inner . PHP_EOL;
					$markdown      = str_replace( $ulli_markup, $ulli_markdown, $markdown );
				}
			}
		}
	}
	// ORDERED LISTS
	if ( preg_match_all( '/<ol>(.*?)<\/ol>/is', $markdown, $ol_matches ) ) {
		$markdown = preg_replace( '/<ol>|<\/ol>/i', '', $markdown );
		foreach ( $ol_matches[0] as $ol ) {
			if ( preg_match_all( '/[\t ]?<li>(.*?)<\/li>/is', $ol, $list_items_ol ) ) {
				foreach ( $list_items_ol[0] as $i => $olli_markup ) {
					$olli_inner    = trim( $list_items_ol[1][ $i ] );
					$olli_markdown = ' ' . ( $i + 1 ) . '. ' . $olli_inner . PHP_EOL;
					$markdown      = str_replace( $olli_markup, $olli_markdown, $markdown );
				}
			}
		}
	}
	// TABLE
	if ( preg_match_all( '/<table>(.*?)<\/table>/s', $markdown, $matches ) ) {
		$markdown = preg_replace( '/<table>|<\/table>/', '', $markdown );
		foreach ( $matches[0] as $table ) {
			if ( preg_match_all( '/<tr>(.*?)<\/tr>/s', $table, $table_items ) ) {
				foreach ( $table_items[0] as $i => $tr_markup ) {
					if ( preg_match_all( '/.*?<(th|td)>(.*?)<\/(th|td)>.*?/s', $tr_markup, $tr_items ) ) {
						$colums = count( $tr_items[1] );
						foreach ( $tr_items[0] as $i => $tr_markup ) {
							$td_inner    = $tr_items[2][ $i ];
							$td_markdown = $td_inner;
							if ( $colums != ( $i + 1 ) ) {
								$td_markdown = '|' . $td_inner . '|';
							}
							$markdown = str_replace( $tr_markup, $td_markdown, $markdown );
						}
					}
				}
			}
		}
		$head     = PHP_EOL . '|' . str_repeat( '---|', $colums ) . PHP_EOL;
		$markdown = preg_replace( '/<\/tr>/', '|' . $head, $markdown, 1 );
		$markdown = preg_replace( '/<\/tr>/', '|' . PHP_EOL, $markdown );
	}
	// BLOCKQUOTES
	if ( preg_match_all( '/<blockquote>(.*?)<\/blockquote>/is', $markdown, $matches ) ) {
		$blockquote_markdown = '';
		foreach ( $matches[1] as $i => $inner_html ) {
			$blockquote_markup   = $matches[ $i ];
			$blockquote_markdown = '';
			$lines               = explode( PHP_EOL, $inner_html );
			foreach ( $lines as $line ) {
				$blockquote_markdown .= '> ' . $line . PHP_EOL;
			}
			$markdown = str_replace( $blockquote_markup, $blockquote_markdown, $markdown );
		}
	}

	if ( $decode ) {
		$markdown = decode_entities_but_markup( $markdown );
	}

	return trim( $markdown );
}

/**
 * Text with its HTML entities as UTF-8 characters, once, except &lt; and &gt;: those stay, so text like "<b>" doesn't
 * become a tag when the plain text is stripped of tags later
 *
 * @param string $text
 *
 * @return string
 */
function decode_entities_but_markup( string $text ): string {

	// every way of writing < and >, kept as &lt; and &gt;
	$text = preg_replace( [ '/&(lt|#0*60|#x0*3c);/i', '/&(gt|#0*62|#x0*3e);/i' ], [ "\x01lt\x01", "\x01gt\x01" ], $text );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	return str_replace( [ "\x01lt\x01", "\x01gt\x01" ], [ '&lt;', '&gt;' ], $text );
}

/**
 * HTML as the plain text version of an email: the text, with links and images as Markdown links and images
 *
 * Bold, italics, strikethrough and code are just their words and headings are just paragraphs, because once that's
 * Markdown it can't be told apart from text like __init__ or "# of items" to take it out again. Links and images stay
 * Markdown, which can, and are made readable when the email is sent, once the merge tags in their urls are replaced,
 * see markdown_to_plain_text(). What isn't shown, like styles, scripts and comments, is left out.
 *
 * The editor makes the same from HTML, see __extractPlainText() in email-block-editor.js.
 *
 * @see Email_Plain_Text
 *
 * @param string $html a whole document or a fragment, like a block's HTML
 *
 * @return string
 */
function html2plaintext( $html ): string {
	return Email_Plain_Text::from_html( (string) $html );
}

/**
 * The plain text version of an email, which has links and images in Markdown, as text that reads well as it is
 *
 * The editor and html2plaintext() keep links and images as Markdown, because the urls can be merge tags until the
 * email is sent. Someone reading the plain text would see the syntax, and a client that takes the inbox preview from
 * the plain text shows it.
 *
 * - Images are left out. A linked image becomes its link, named by its alt text, unless the alt text says nothing.
 * - Links become "text (url)", or just the url when the text is the url, or just the text when there's no url.
 * - Line breaks lose the spaces that made them, entities are decoded (except &lt; and &gt;, see
 *   decode_entities_but_markup()), and there's never more than one blank line in a row.
 * - A < that could start a tag is encoded, so the text can't become markup where it's shown as HTML.
 *
 * Nothing else is taken for Markdown, so underscores, asterisks and #s in the text stay. Plain text saved before
 * 4.14 had its bold, italics and headings in Markdown too, see Rebuild_Email_Plain_Text for how that's rebuilt.
 *
 * If a pattern fails, like on a line too long for PCRE, that step leaves the text as it was rather than lose it.
 *
 * @param string $text
 *
 * @return string
 */
function markdown_to_plain_text( string $text ): string {

	if ( $text === '' ) {
		return '';
	}

	// a preg_*() that failed gives null, and the text it was given is kept
	$safe = function ( $result, $text ) {
		return is_string( $result ) ? $result : $text;
	};

	$text = str_replace( [ "\r\n", "\r" ], "\n", $text );

	// a url, which can have parentheses in it, like tel:1%20(855)%20988-4552. Possessive, so a long one, like an
	// image's data: uri, doesn't use up the PCRE stack
	$url_re = '((?:[^()\s]++|\([^()\s]*+\))*+)';

	// alt text that doesn't say what's there, like the editor's default, or that it's a logo, which is decoration
	$no_alt = function ( $alt ) {
		$alt = strtolower( trim( $alt ) );

		return $alt === '' || in_array( $alt, [ 'image', 'img', 'photo', 'picture' ], true ) || preg_match( '/\blogo\b/', $alt );
	};

	// linked images
	$text = $safe( preg_replace_callback( "/\[!\[([^\]]*)\]\($url_re\)\]\($url_re\)/", function ( $m ) use ( $no_alt ) {

		$alt  = trim( $m[1] );
		$link = trim( $m[3] );

		if ( $no_alt( $alt ) || $link === '' || $link === '#' ) {
			return '';
		}

		return $alt . ' (' . $link . ')';
	}, $text ), $text );

	// images
	$text = $safe( preg_replace( "/!\[[^\]]*\]\($url_re\)/", '', $text ), $text );

	// links, keeping the space around the text, so it can't join what's around the link
	$text = $safe( preg_replace_callback( "/\[([^\[\]]*)\]\($url_re\)/", function ( $m ) {

		preg_match( '/^(\s*)(.*?)(\s*)$/s', $m[1], $parts );

		list( , $before, $label, $after ) = $parts;

		$url = trim( $m[2] );

		// a link to somewhere on the same page, or with a scheme that's no use to someone reading, like javascript:
		if ( $url === '' || $url[0] === '#' || ( preg_match( '@^([a-z][a-z0-9+.-]*):@i', $url, $scheme ) && ! in_array( strtolower( $scheme[1] ), [ 'http', 'https', 'mailto', 'tel', 'sms' ], true ) ) ) {
			$url = '';
		}

		if ( $label === '' ) {
			return $url === '' ? $before . $after : '';
		}

		if ( $url === '' ) {
			return $before . $label . $after;
		}

		// the text is the address already, like an email address, a phone number or the url, without a mailto:'s ?subject=
		$bare = rawurldecode( preg_replace( [ '~^(mailto:|tel:|sms:|https?://)~i', '~^([^?]+@[^?]+)\?.*$~' ], [ '', '$1' ], $url ) );
		$is   = function ( $a, $b ) {
			return strtolower( untrailingslashit( $a ) ) === strtolower( untrailingslashit( $b ) );
		};

		if ( $is( $label, $url ) || $is( $label, $bare ) ) {
			return $before . ( preg_match( '@^(mailto|tel|sms):@i', $url ) ? $label : $url ) . $after;
		}

		// a phone number written differently than in its link
		if ( preg_match( '@^(tel|sms):@i', $url ) && preg_replace( '/\D/', '', $label ) === preg_replace( '/\D/', '', $bare ) ) {
			return $before . $label . $after;
		}

		return $before . $label . ' (' . $url . ')' . $after;
	}, $text ), $text );

	$text = rtrim( decode_entities_but_markup( $text ) );

	// the spaces of markdown line breaks, and any others at the end of a line. These are Unicode, so the \xA0 byte of
	// a non-breaking space in UTF-8 isn't taken for a space by itself, which would leave half a character.
	$text = $safe( preg_replace( '/\h+$/mu', '', $text ), $text );

	// what a left out image or link leaves at the start of a line: the space before it, or the | between it and
	// the next link in a menu or social links. An indented list item keeps its indent.
	$text = $safe( preg_replace( '/^\h*(?:\|\h*)+/mu', '', $text ), $text );
	$text = $safe( preg_replace( '/(?:\h*\|)+$/mu', '', $text ), $text );
	$text = $safe( preg_replace( '/\|(?:\h*\|)+/u', '|', $text ), $text );
	$text = $safe( preg_replace( '/^\h++(?![-*+>]|\d+\.)/mu', '', $text ), $text );

	// what the images that were left out leave behind
	$text = $safe( preg_replace( "/\n{3,}/", "\n\n", $text ), $text );

	// a < that could start a tag or a comment, like "<img" or "</p" or "<!--", which a link's text that was trimmed
	// could have joined to what came after it. A < before a space or a number is left as it reads.
	$text = $safe( preg_replace( '@<(?=[a-z/!?])@i', '&lt;', $text ), $text );

	return trim( $text );
}

/**
 * Convert a small subset of Markdown to HTML.
 *
 * Supports:
 * - Headings: # through ######
 * - Paragraphs
 * - Links: [text](url)
 * - Images: ![alt](url)
 * - Bold: **text** or __text__
 * - Italic: *text* or _text_
 * - Unordered lists: - item or * item
 * - Ordered lists: 1. item
 */
function markdown2html( string $markdown, bool $br = false ): string {

	$markdown = str_replace( [ "\r\n", "\r" ], "\n", trim( $markdown ) );

	$lines = explode( "\n", $markdown );
	$html  = [];

	$in_ul = false;
	$in_ol = false;

	foreach ( $lines as $line ) {

		$line = trim( $line );

		if ( $line === '' ) {

			if ( $in_ul ) {
				$html[] = '</ul>';
				$in_ul = false;
                continue;
			}

			if ( $in_ol ) {
				$html[] = '</ol>';
				$in_ol = false;
                continue;
			}

			continue;
		}

		$line = markdown2html_inline_formatting( $line );

		if ( preg_match( '/^[-*]\s+(.*)$/', $line, $matches ) ) {

			if ( $in_ol ) {
				$html[] = '</ol>';
				$in_ol = false;
			}

			if ( ! $in_ul ) {
				$html[] = '<ul class="list-disc">';
				$in_ul = true;
			}

			$html[] = '<li>' . $matches[1] . '</li>';
			continue;
		}

		if ( preg_match( '/^\d+\.\s+(.*)$/', $line, $matches ) ) {

			if ( $in_ul ) {
				$html[] = '</ul>';
				$in_ul = false;
			}

			if ( ! $in_ol ) {
				$html[] = '<ol>';
				$in_ol = true;
			}

			$html[] = '<li>' . $matches[1] . '</li>';
			continue;
		}

		if ( $in_ul ) {
			$html[] = '</ul>';
			$in_ul = false;
		}

		if ( $in_ol ) {
			$html[] = '</ol>';
			$in_ol = false;
		}

		if ( preg_match( '/^(#{1,6})\s+(.*)$/', $line, $matches ) ) {
			$level = strlen( $matches[1] );
			$html[] = sprintf( '<h%d>%s</h%d>', $level, $matches[2], $level );
			continue;
		}

        if ( str_contains( $line, '<img' ) ){
	        $html[] = '<div>' . $line . '</div>';
            continue;
        }

		$html[] = $br ?  $line . '<br>' : '<p>' . $line . '</p>';
	}

	if ( $in_ul ) {
		$html[] = '</ul>';
	}

	if ( $in_ol ) {
		$html[] = '</ol>';
	}

	return implode( "\n", $html );
}

/**
 * Handle inline Markdown formatting.
 */
function markdown2html_inline_formatting( string $text ): string {

	// Escape first so raw HTML does not pass through.
//	$text = esc_html( $text );

	// Images: ![alt](url)
	$text = preg_replace_callback(
		'/!\[(.*?)\]\((.*?)\)/',
		function ( $matches ) {
			return sprintf(
				'<img src="%s" alt="%s">',
				esc_url( $matches[2] ),
				esc_attr( $matches[1] )
			);
		},
		$text
	);

	// Links: [text](url)
	$text = preg_replace_callback(
		'/(?<!!)\[(.*?)\]\((.*?)\)/',
		function ( $matches ) {
			return sprintf(
				'<a href="%s">%s</a>',
				esc_url( $matches[2] ),
				$matches[1]
			);
		},
		$text
	);

	// Inline code: `code`
	$text = preg_replace_callback(
		'/`([^`]+)`/',
		function ( $matches ) {
			return '<code>' . esc_html( html_entity_decode( $matches[1] ) ) . '</code>';
		},
		$text
	);

	// Bold: **text** or __text__
	$text = preg_replace(
		'/\*\*(.+?)\*\*|__(.+?)__/',
		'<strong>$1$2</strong>',
		$text
	);

	// Italic: *text* or _text_
	$text = preg_replace(
		'/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)|(?<!_)_(?!_)(.+?)(?<!_)_(?!_)/',
		'<em>$1$2</em>',
		$text
	);

	return $text;
}

/**
 * Returns a string representing Good Fiar or Poor given specific thresholds
 *
 * @param int $number
 * @param int $great
 * @param int $good
 * @param int $fair
 * @param int $poor
 *
 * @return string good|fair|poor|bad
 */
function is_good_fair_or_poor( $number, $great, $good, $fair, $poor ) {

	if ( $number >= $great ) {
		return 'great';
	}

	if ( $number >= $good ) {
		return 'good';
	}

	if ( $number >= $fair ) {
		return 'fair';
	}

	if ( $number >= $poor ) {
		return 'poor';
	}

	return 'bad';
}

/**
 * Get the pretty name of a role
 *
 * @param $role string
 *
 * @return string
 */
function get_role_display_name( $role ) {
	return translate_user_role( wp_roles()->roles[ $role ]['name'] );
}

/**
 * Generate a unique string to serve as a claim
 *
 * @return false|string
 */
function generate_claim() {
	$claim_id = md5( uniqid( microtime() ) );

	return substr( $claim_id, 0, 20 );
}

/**
 * Get the list of common unsub reasons
 *
 * @return mixed|null
 */
function get_unsub_reasons() {
	return apply_filters( 'groundhogg/admin/unsubscribe_reasons', [
		'not_subscribed'  => _x( 'Doesn\'t know why they\'re subscribed', 'admin unsubscribe reason', 'groundhogg' ),
		'not_interested'  => _x( 'Not interested', 'admin unsubscribe reason', 'groundhogg' ),
		'irrelevant'      => _x( 'Irrelevant content', 'admin unsubscribe reason', 'groundhogg' ),
		'too_often'       => _x( 'Too many emails', 'admin unsubscribe reason', 'groundhogg' ),
		'too_complicated' => _x( 'Too complicated', 'admin unsubscribe reason', 'groundhogg' ),
		'repetitive'      => _x( 'Too Repetitive', 'admin unsubscribe reason', 'groundhogg' ),
		'spam'            => _x( 'Spamming', 'admin unsubscribe reason', 'groundhogg' ),
		'one_click'       => _x( 'One-click', 'admin unsubscribe reason', 'groundhogg' ),
		'other'           => _x( 'Other', 'admin unsubscribe reason', 'groundhogg' ),
	] );
}

/**
 * Filter a list of users by capabilities
 *
 * @param $users \WP_User[]|int[]
 * @param $cap   string|array
 *
 * @return \WP_User[]|int[]
 */
function filter_by_cap( $users, $cap ) {
	$caps = maybe_explode( $cap );

	return array_filter( $users, function ( $user ) use ( $caps ) {
		foreach ( $caps as $cap ) {
			if ( ! user_can( $user, $cap ) ) {
				return false;
			}
		}

		return true;
	} );
}

add_action( 'wp_ajax_gh_plugin_feedback', __NAMESPACE__ . '\ajax_send_plugin_feedback' );

/**
 * Send feedback to the Groundhogg API
 *
 * @return void
 */
function ajax_send_plugin_feedback() {

	if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'view_contacts' ) ) {
		return;
	}

	$user   = wp_get_current_user();
	$result = remote_post_json( 'https://groundhogg.io/wp-json/gh/v4/webhooks/2232-listen-for-product-feedback?token=j5qxFis', [
		'subject' => sanitize_text_field( get_post_var( 'subject' ) ),
		'message' => sanitize_textarea_field( get_post_var( 'message' ) ),
		'email'   => $user->user_email,
		'name'    => $user->display_name
	] );

	if ( is_wp_error( $result ) ) {
		wp_send_json_error( $result );
	}

	wp_send_json_success();
}

/**
 * Alias for add_filter_use_once
 *
 * @param string   $filter
 * @param callable $callback
 * @param int      $priority
 * @param int      $args
 *
 * @return bool
 */
function add_self_removing_filter( string $filter, callable $callback, int $priority = 10, int $args = 1 ) {
	_deprecated_function( __FUNCTION__, '4.2', __NAMESPACE__ . '\add_filter_use_once' );

	return add_filter_use_once( $filter, $callback, $priority, $args );
}

/**
 * Add a filter that removes itself after being called once
 *
 * @param string   $filter
 * @param callable $callback
 * @param int      $priority
 * @param int      $args
 *
 * @return bool
 */
function add_filter_use_once( string $filter, callable $callback, int $priority = 10, int $args = 1 ) {

	$callbackWrapper = function ( ...$args ) use ( &$callbackWrapper, $filter, $callback, $priority ) {
		$result = call_user_func_array( $callback, $args );
		remove_filter( $filter, $callbackWrapper, $priority );

		return $result;
	};

	return add_filter( $filter, $callbackWrapper, $priority, $args );
}

/**
 * Adds an action, and then removes itself after being used once.
 *
 * @param string   $hook_name
 * @param callable $callback
 * @param int      $priority
 * @param int      $accepted_args
 *
 * @return void
 */
function add_action_use_once( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$wrapper = null;

	$wrapper = function ( ...$args ) use ( &$wrapper, $hook_name, $callback, $priority, $accepted_args ) {
		// Remove itself
		remove_action( $hook_name, $wrapper, $priority );

		// Call original callback
		return call_user_func_array( $callback, $args );
	};

	add_action( $hook_name, $wrapper, $priority, $accepted_args );
}

/**
 * Allows the adding of event arguments before an event is added to the event queue
 *
 * @param $args
 *
 * @return bool
 */
function add_event_args( $args = [] ) {

    // special handling for the simulator
    if ( Simulator::is_simulating() ){
        Simulator::set_event_args( $args );
        return true;
    }

	if ( ! \Groundhogg\event_queue()::is_processing() ) {
		return false;
	}

	$event = \Groundhogg\event_queue()->get_current_event();

	return $event->set_args( $args );
}

/**
 * Get an argument from the event args
 *
 * @param string $arg     the argument to retrieve
 * @param mixed  $default what to return if not found or empty
 *
 * @return bool|mixed false if the event queue is not running, otherwise the found arg or the given default
 */
function get_event_arg( string $arg, $default = false ) {

	// special handling for the simulator
	if ( Simulator::is_simulating() ){
		return Simulator::get_event_arg( $arg, $default );
	}

	if ( ! \Groundhogg\event_queue()::is_processing() ) {
		return false;
	}

	$event = \Groundhogg\event_queue()->get_current_event();

	// make sure the event exists...
	if ( ! $event || ! $event->exists() ) {
		return $default;
	}

	return $event->get_arg( $arg, $default );
}

/**
 * Ensures the given value is in a set of pre-defined options
 * Otherwise, return the first option of the set as the default.
 * If the set is empty, return false.,mn
 *
 * @param       $value
 * @param array $options
 *
 * @return false|mixed
 */
function one_of( $value, array $options ) {

	if ( empty( $options ) ) {
		return false;
	}

	if ( ! in_array( $value, $options ) ) {
		return $options[0];
	}

	return $value;
}

function int_to_letters( $num ) {
	$result = '';
	while ( $num >= 0 ) {
		$remainder = $num % 26;
		$result    = chr( 65 + $remainder ) . $result;
		$num       = intval( $num / 26 ) - 1;
	}

	return $result;
}

/**
 * Do a search and replace in a file
 *
 * @param $file_path
 * @param $search
 * @param $replace
 *
 * @return bool
 */
function search_and_replace_in_file( $file_path, $search, $replace ) {
	if ( ! file_exists( $file_path ) ) {
		return false; // File not found
	}

	// Read file content
	$content = files()->get_contents( $file_path );

	// Replace occurrences
	$updated_content = str_replace( $search, $replace, $content );

	// Write back to file
	return files()->put_contents( $file_path, $updated_content ) !== false;
}

/**
 * Count the number of lines in a piece of text
 *
 * @param $text
 *
 * @return int
 */
function count_newlines( $text ) {
	return count( explode( "\n", $text ) );
}

/**
 * Safely syncs user IDs based on email address equality
 *
 * @throws \Exception
 *
 * @param $user_id    int sync based on a specific user ID
 * @param $contact_id int sync based on a specific contact ID
 *
 * @return bool|int|\mysqli_result|null
 */
function safe_user_id_sync( int $user_id = 0, int $contact_id = 0 ) {

	$query = new Table_Query( 'contacts' );

	if ( $user_id || $contact_id ) {
		$subWhere = $query->where()->subWhere();

		if ( $contact_id ) {
			$subWhere->equals( 'ID', $contact_id );
		}

		if ( $user_id ) {
			$subWhere->equals( 'user_id', $user_id );
		}
	}

	// Set all IDs to 0
	$query->update( [
		'user_id' => 0
	] );

	$query->where()->clear();

	$join = $query->addJoin( 'LEFT', $query->db->users );
	$join->onColumn( "$join->alias.user_email", "$query->alias.email" );

	// this is so we can update from the value of the ID column in the wp_users table
	$query->add_safe_column( "$join->alias.ID" );

	if ( $user_id || $contact_id ) {
		$subWhere = $query->where()->subWhere();
		if ( $user_id ) {
			$subWhere->equals( "$join->alias.ID", $user_id );
		}

		if ( $contact_id ) {
			$subWhere->equals( "$query->alias.ID", $contact_id );
		}
	}

	// Update the user_id col from the ID in the table
	return $query->update( [
		'user_id' => "$join->alias.ID"
	] );
}

/**
 * Get the redactor
 *
 * @param $reset
 *
 * @return Replacer|mixed
 */
function redactor( $reset = false ) {

	static $instance;

	if ( ! $instance || $reset ) {
		$instance = new Replacer();
	}

	return $instance;
}

// automatically reset the redactor whenever a new event is starting to get processed
add_action( 'groundhogg/event/run/before', fn() => redactor( true ) );
add_action( 'retrieve_password_key', fn( $user_login, $key ) => add_redaction( $key ), 10, 2 );

/**
 * Returns the replacement for redaction of the provided value in any format
 *
 * @param mixed $value
 *
 * @return mixed
 */
function get_redaction_replacement( $value ) {
	return map_deep( $value, fn( $item ) => preg_replace( '/[^\s]/u', '█', $value ) );
}

/**
 * Adds a redaction to the redactor so when redact() is used, it's redacted
 *
 * @param string $text
 *
 * @return void
 */
function add_redaction( string $text ) {

	// we also need to cleverly handle newlines, because "\n" can become <br/> or <p>...</p> and that will cause the exact match to not work :/
	// I think a cleaver way to handle this would be to split the newlines, and simply redact each single line separately
	$lines = array_trim( explode( PHP_EOL, $text ) );
	foreach ( $lines as $line ) {
		redactor()->add( $line, get_redaction_replacement( $line ) );
	}
}

/**
 * Given a string, process any redactions
 *
 * @param string $text
 *
 * @return string
 */
function redact( string $text ) {
	return redactor()->replace( $text );
}

/**
 * Creates the redaction record for the meta in question
 *
 * @param Meta_DB $table
 * @param int     $object_id
 * @param string  $meta_key
 * @param int     $ttl
 *
 * @return int the row ID of the newly created meta record
 */
function schedule_meta_redaction( Meta_DB $table, int $object_id, string $meta_key, int $ttl ) {

	// delete any already schedule redactions for this key value pair
	$table->delete( [
		'meta_key'                  => "_redact_$meta_key",
		$table->get_object_id_col() => $object_id,
	] );

	return $table->insert( [
		'meta_key'                  => "_redact_$meta_key",
		'meta_value'                => time() + $ttl,
		$table->get_object_id_col() => $object_id,
	] );
}

/**
 * Given a table, update the various entries to be redacted based on the _redact_ timestamp
 * It will also delete the _redact_ keys
 *
 * @param $table
 *
 * @return void
 */
function redact_meta_table( $table ) {

	$table      = db()->get_db( $table );
	$table_name = $table->table_name;
	$id_col     = $table->get_object_id_col();

	// maybe we check if there are redactions to do first?
	$query = new Table_Query( $table );
	$query->setSelect( 'meta_id' )->setLimit( 1 )->where()->startsWith( 'meta_key', '_redact_' );
	$exists = $query->get_results();

    // there are no redactions found
	if ( empty( $exists ) ) {
		return;
	}

	$time = time();

	global $wpdb;

	$mysql_version = $wpdb->db_version(); // e.g., "5.7.42" or "8.0.36"

	if ( version_compare( $mysql_version, '8.0.4', '>=' ) ) {
		// Use REGEXP_REPLACE
		// do redactions
		$sql = <<<SQL
            UPDATE {$table_name} AS meta
            JOIN {$table_name} AS expires
              ON meta.$id_col = expires.$id_col
              AND expires.meta_key = CONCAT('_redact_', meta.meta_key)
            SET meta.meta_value = REGEXP_REPLACE(meta.meta_value, '[^[:space:]]', '█')
            WHERE expires.meta_value REGEXP '^[0-9]+$'
            AND CAST(expires.meta_value AS UNSIGNED) < {$time};
        SQL;
	} else {
		// Use REPEAT(█, CHAR_LENGTH(...))
		$sql = <<<SQL
            UPDATE {$table_name} AS meta
            JOIN {$table_name} AS expires
              ON meta.$id_col = expires.$id_col
              AND expires.meta_key = CONCAT('_redact_', meta.meta_key)
            SET meta.meta_value = REPEAT('█', CHAR_LENGTH(meta.meta_value))
            WHERE expires.meta_value REGEXP '^[0-9]+$'
            AND CAST(expires.meta_value AS UNSIGNED) < {$time};
        SQL;
	}

	$wpdb->query( $sql );

	// delete leftover _redact_ entries
	$wpdb->query( "
        DELETE FROM {$table_name}
        WHERE meta_key LIKE '_redact_%'
          AND meta_value < {$time}
    " );

	$table->cache_set_last_changed();
}

/**
 * Get a value from an object or array using dot notation instead of direct key access
 *
 * @param $data array|object
 * @param $path string
 * @param $default mixed
 *
 * @return mixed|null
 */
function get_by_dotn($data, $path, $default = null) {
	if ($data === null || $path === '') {
		return $default;
	}

	$keys = explode('.', $path);

	foreach ($keys as $key) {
		// convert purely numeric keys to int for array index access
		if (ctype_digit($key)) {
			$key = (int) $key;
		}

		if (is_array($data) && array_key_exists($key, $data)) {
			$data = $data[$key];
		} elseif (is_object($data) && (isset($data->$key) || property_exists($data, $key))) {
			$data = $data->$key;
		} else {
			return $default;
		}
	}

	return $data;
}

/**
 * Best-effort detection of staging / dev environments
 *
 * Only the site itself is judged (constants, the environment type and the site's own address), never the current
 * request. Cron, loopback, CLI and admin requests must all get the same answer, otherwise a live site's queued email
 * can be logged instead of sent while the admin screens show nothing wrong.
 *
 * @return bool
 */
function is_staging_environment() {

	// --- 0. Manual override (always respect this) ---
	if ( defined( 'GROUNDHOGG_IS_STAGING' ) ) {
		return (bool) GROUNDHOGG_IS_STAGING;
	}

	/**
	 * Filter whether the site is treated as a staging site, in which case marketing and transactional emails are logged
	 * instead of sent unless outgoing email in staging is allowed. The GROUNDHOGG_IS_STAGING constant overrides this.
	 *
	 * @param bool $is_staging whether a staging environment was detected
	 */
	return (bool) apply_filters( 'groundhogg/is_staging_environment', detect_staging_environment() );
}

/**
 * The detection part of is_staging_environment(), without the constant or the filter
 *
 * @return bool
 */
function detect_staging_environment() {

	// --- 1. WordPress environment (definitive if set correctly) ---
	if ( function_exists( 'wp_get_environment_type' ) ) {
		$env = wp_get_environment_type();

		// not 'local': Local writes it into wp-config.php, and a site built there and moved live can keep it
		if ( in_array( $env, [ 'staging', 'development' ], true ) ) {
			return true;
		}
	}

	// --- 2. Known hosting/platform signals (definitive) ---
	if ( defined( 'WP_STAGING' ) && WP_STAGING ) {
		return true;
	}

	if ( defined( 'PANTHEON_ENVIRONMENT' ) && PANTHEON_ENVIRONMENT !== 'live' ) {
		return true;
	}

	if ( defined( 'KINSTA_ENV' ) && KINSTA_ENV !== 'production' ) {
		return true;
	}

	if ( defined( 'WPENGINE_ENV' ) && WPENGINE_ENV !== 'production' ) {
		return true;
	}

	// --- 3. The site's own address, which is the same for every request ---
	return is_staging_host( wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/**
 * Whether a host name looks like a local or staging site
 *
 * Whole labels are matched, never substrings, so mydev.com, testimonials.com and the public .dev TLD don't count.
 *
 * - localhost, or a loopback IP (127.x.x.x, ::1)
 * - a top-level domain reserved for local use: .local, .localhost or .test
 * - a staging subdomain: one of staging, dev, development, test, sandbox or preview (optionally numbered, like
 *   staging2) as a label of the subdomain or a hyphenated part of one. So staging.example.com, client.staging.agency.com
 *   and shop-staging.example.com count, but mystaging.example.com doesn't. Only labels before the last two are
 *   looked at, so domains like dev.to or test.com don't count. On a two part TLD like .co.uk that makes test.co.uk
 *   count, which the constant or the filter can override.
 *
 * @param string $host a host name, without the scheme or port
 *
 * @return bool
 */
function is_staging_host( $host ) {

	// [::1] => ::1, and drop the trailing dot of a fully qualified name
	$host = rtrim( trim( strtolower( trim( (string) $host ) ), '[]' ), '.' );

	if ( $host === '' ) {
		return false;
	}

	if ( $host === 'localhost' ) {
		return true;
	}

	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return str_starts_with( $host, '127.' ) || inet_pton( $host ) === inet_pton( '::1' );
	}

	$labels = explode( '.', $host );

	// .dev is a public TLD, so it isn't one of these
	if ( in_array( end( $labels ), [ 'local', 'localhost', 'test' ], true ) ) {
		return true;
	}

	if ( $labels[0] === 'www' ) {
		array_shift( $labels );
	}

	// the subdomain, without the domain and the TLD
	foreach ( array_slice( $labels, 0, - 2 ) as $label ) {
		foreach ( explode( '-', $label ) as $part ) {
			if ( preg_match( '/^(staging|development|dev|test|sandbox|preview)\d*$/', $part ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Whether this is a demo or a throwaway test site: one of our own demo sites, or a sandbox service like InstaWP,
 * TasteWP or WordPress Playground. Telemetry reports these as their own environment, apart from production and staging.
 *
 * Goes by the site's own address, not the request's, so it also works in cron.
 *
 * @return bool
 */
function is_demo_environment() {

	// --- 0. Manual override (always respect this) ---
	if ( defined( 'GROUNDHOGG_IS_DEMO' ) ) {
		return (bool) GROUNDHOGG_IS_DEMO;
	}

	// --- 1. WordPress Playground runs PHP compiled to WebAssembly, in the browser ---
	if ( ( $_SERVER['SERVER_SOFTWARE'] ?? '' ) === 'PHP.wasm' ) { // phpcs:ignore WordPress.Security -- compared, not saved or shown
		return true;
	}

	// --- 2. Known demo and sandbox hosts ---
	$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

	/**
	 * Filter the hosts of demo and sandbox sites. A site whose address ends with one of these is a demo.
	 *
	 * @param string[] $suffixes
	 */
	$suffixes = apply_filters( 'groundhogg/demo_host_suffixes', [
		'.groundhogg-demo.com',      // our own demo sites
		'.instawp.xyz',              // InstaWP, and the other suffixes it offers
		'.instawp.link',
		'.instawp.co',
		'tastewp.com',               // TasteWP, e.g. name.s2-tastewp.com
		'playground.wordpress.net',  // WordPress Playground
	] );

	foreach ( (array) $suffixes as $suffix ) {
		if ( $host && is_string( $suffix ) && $suffix !== '' && str_ends_with( $host, strtolower( $suffix ) ) ) {
			return true;
		}
	}

	// --- 3. InstaWP on a domain of its own, like our demo sites, found by the must-use plugins it installs ---
	return is_instawp_site();
}

/**
 * Whether the site is on InstaWP, whatever its address: InstaWP installs must-use plugins named 0-iwp-*.php, with
 * InstaWP as the author.
 *
 * @return bool
 */
function is_instawp_site() {

	if ( ! defined( 'WPMU_PLUGIN_DIR' ) || ! is_dir( WPMU_PLUGIN_DIR ) ) {
		return false;
	}

	if ( ! empty( glob( trailingslashit( WPMU_PLUGIN_DIR ) . '0-iwp-*.php' ) ) ) {
		return true;
	}

	// renamed, so go by the author in their headers
	if ( ! function_exists( 'get_mu_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	foreach ( get_mu_plugins() as $plugin ) {
		if ( strcasecmp( trim( $plugin['Author'] ?? '' ), 'InstaWP' ) === 0 ) {
			return true;
		}
	}

	return false;
}

/**
 * Run something as a user, and put the current user back afterwards, even if it throws.
 *
 * What a user is allowed to see is decided by the current user, including what is redacted for a user who can't see the
 * personal information of contacts, so anything built for a user in the background, like an email, has to be built as them.
 *
 * @param int      $user_id
 * @param callable $callback
 *
 * @return mixed whatever the callback returns
 */
function run_as_user( int $user_id, callable $callback ) {

	$previous = get_current_user_id();

	wp_set_current_user( $user_id );

	try {
		return call_user_func( $callback );
	} finally {
		wp_set_current_user( $previous );
	}
}

/**
 * Computes a signature based on the auth salt in raw binary data
 *
 * @param  string  $data
 * @param  int  $length
 *
 * @return string
 */
function compute_signature( string $data, int $length = 0, string $secret = '' ){

    if ( empty( $secret ) ){
        $secret = Utils::get_secret_key();
    }

	$signature = hash_hmac( 'sha256', $data, $secret, true );
    return $length > 0 ? substr( $signature, 0, $length ) : $signature;
}

/**
 * Check a signature
 *
 * @param  string  $data
 * @param  string  $signature
 * @param  int  $length optional, only compare the first n bytes of the expected and given
 *
 * @return bool
 */
function check_signature( string $data, string $signature, int $length = 0 ) {

	$secrets = [
		Utils::get_secret_key(),
        @hex2bin( Utils::get_secret_key() ), // whoops
		wp_salt( 'auth' ), // backwards compatability
	];

	foreach ( $secrets as $secret ) {

		$expected = compute_signature( $data, $length, $secret );

		if ( strlen( $signature ) !== strlen( $expected ) ) {
			continue;
		}

		if ( hash_equals( $expected, $signature ) ) {
			return true;
		}
	}

	return false;
}

/**
 * List public campaigns
 *
 * @param  array  $args
 *
 * @return array
 */
function list_campaigns_archive( array $args ) {

	$args = wp_parse_args( $args, [
		'page'     => 1,
		'per_page' => 10,
		'search'   => '',
	] );

	$per_page     = max( 1, min( 100, $args['per_page'] ) );
	$current_page = $args['page'];

	$assetsQuery = new Table_Query( 'object_relationships' );
	$assetsQuery->setSelect( [ 'COUNT(primary_object_id)', 'total' ], [ 'secondary_object_id', 'campaign_id' ] )->setGroupby( 'secondary_object_id' )
	            ->where()
	            ->equals( 'primary_object_type', 'broadcast' )
	            ->equals( 'secondary_object_type', 'campaign' );

	$campaignsQuery = new Table_Query( 'campaigns' );

	$join = $campaignsQuery->addJoin( 'LEFT', [ $assetsQuery, 'assets' ] );
	$join->onColumn( 'campaign_id' );

	$campaignsQuery->add_safe_column( "$campaignsQuery->alias.*" );

	$campaignsQuery
		->setSelect( "$campaignsQuery->alias.*", "$join->alias.total" )
		->setLimit( $per_page )
		->setOffset( ( $current_page - 1 ) * $per_page )
		->setOrderby( [ $join->alias . '.total', 'DESC' ] )
		->setFoundRows( true )
		->where()
		->greaterThan( $join->alias . '.total', 0 )
		->equals( 'visibility', 'public' );

	if ( $args['search'] ) {
		$campaignsQuery->where()->subWhere()
		               ->contains( 'name', $args['search'] )
		               ->contains( 'description', $args['search'] );
	}

	/**
	 * Allow modifying the campaigns query, perhaps to restrict what can appear in the archive.
	 *
	 * @param $query Table_Query
	 */
	do_action_ref_array( 'groundhogg/archive/campaigns_query', [ &$campaignsQuery ] );

	$items       = $campaignsQuery->get_objects();
	$total_items = $campaignsQuery->get_found_rows();

	$total_pages = ceil( $total_items / $per_page );

	return [
		'items'       => $items,
		'total_items' => $total_items,
		'total_pages' => $total_pages,
	];
}

/**
 * List public broadcasts given a specific campaign
 *
 * @param  array  $args
 *
 * @return array
 */
function list_broadcasts_archive( array $args ) {

	$args = wp_parse_args( $args, [
		'page'     => 1,
		'per_page' => 10,
		'search'   => '',
        'campaign' => null
	] );

    if ( $args['campaign'] === null ){
        throw new \Exception( 'Missing campaign ID' );
    }

    $campaign = $args['campaign'];

    if ( ! is_a( $campaign, Campaign::class ) ){
	    $campaign = new Campaign( $campaign );
    }

    // a campaign that's hidden is there for the people that manage campaigns, like the archive page lets them in
    if ( ! $campaign->exists() || ( ! $campaign->is_public() && ! current_user_can( 'manage_campaigns' ) ) ){
        throw new \Exception( 'Campaign is not public' );
    }

	$per_page     = max( 1, min( 100, $args['per_page'] ) );
	$current_page = $args['page'];
	$search       = $args['search'];

	$broadcastQuery = new Table_Query( 'broadcasts' );
	$broadcastQuery
		->setLimit( $per_page )
		->setOffset( ( $current_page - 1 ) * $per_page )
		->setFoundRows( true )
		->setOrderby( [ 'send_time', 'DESC' ] )
		->where()
		->equals( 'object_type', 'email' )
		->equals( 'status', 'sent' );

	$broadcastQuery->parseFilters( [
		[
			[
				'type'      => 'campaigns',
				'campaigns' => [ $campaign->get_id() ]
			]
		]
	] );

	if ( $search ) {
		$join = $broadcastQuery->addJoin( 'LEFT', 'emails' );
		$join->onColumn( 'ID', 'object_id' );
		$broadcastQuery->where()->subWhere()
		               ->contains( "$join->alias.subject", $search )
		               ->contains( "$join->alias.plain_text", $search );
	}

	/**
	 * Allow modifying the broadcast query, perhaps to restrict what can appear in the archive.
	 *
	 * @param $query Table_Query
	 */
	do_action_ref_array( 'groundhogg/archive/broadcast_query', [ &$broadcastQuery ] );

	$items       = $broadcastQuery->get_objects();
	$total_items = $broadcastQuery->get_found_rows();
	$total_pages = ceil( $total_items / $per_page );

    return [
        'items'       => $items,
        'total_items' => $total_items,
        'total_pages' => $total_pages,
    ];
}

/**
 * Get the current page context.
 *
 * @return array
 */
function get_page_context(): array {

	$context = [
		'type'      => 'unknown',
		'id'        => 0,
		'title'     => '',
		'url'       => home_url(),
		'post_type' => '',
		'taxonomy'  => '',
		'term_id'   => 0,
		'term'      => '',
		'author_id' => 0,
		'search'    => '',
		'paged'     => max( 1, get_query_var( 'paged' ) ),
	];

	if ( is_singular() ) {

		$post = get_queried_object();

		$context['type'] = 'singular';

		// The queried object can be missing even when the conditional tag is true, like when a plugin changes the main query
		if ( $post instanceof \WP_Post ) {
			$context['id']        = $post->ID;
			$context['title']     = get_the_title( $post );
			$context['url']       = get_permalink( $post );
			$context['post_type'] = $post->post_type;
		}

	} elseif ( is_post_type_archive() ) {

		$context['type']      = 'post_type_archive';
		$context['post_type'] = get_query_var( 'post_type' );

	} elseif ( is_tax() || is_category() || is_tag() ) {

		$term = get_queried_object();

		$context['type'] = 'taxonomy';

		if ( $term instanceof \WP_Term ) {
			$context['taxonomy'] = $term->taxonomy;
			$context['term_id']  = $term->term_id;
			$context['term']     = $term->name;
		}

	} elseif ( is_author() ) {

		$author = get_queried_object();

		$context['type'] = 'author';

		if ( $author instanceof \WP_User ) {
			$context['author_id'] = $author->ID;
			$context['title']     = $author->display_name;
		}

	} elseif ( is_search() ) {

		$context['type']   = 'search';
		$context['search'] = get_search_query();

	} elseif ( is_home() ) {

		$context['type'] = 'home';

	} elseif ( is_front_page() ) {

		$context['type'] = 'front_page';

	} elseif ( is_date() ) {

		$context['type'] = 'date';

	} elseif ( is_404() ) {

		$context['type'] = '404';

	} elseif ( is_archive() ) {

		$context['type'] = 'archive';
	}

	return $context;
}

/**
 * Returns a list of sender profiles...
 * - Includes the "Contact Owner"
 * - Includes profiles generated from user's with the view_contacts capability
 * - Includes custom profiles
 * - includes the default sender profile
 *
 * @return array[]
 */
function get_sender_profiles() {

	static $profiles = [];

    if ( ! empty( $profiles ) ){
        return $profiles;
    }

	$profiles['default'] = [
		'from_avatar' => get_avatar_url( wp_get_current_user()->ID, [ 'size' => 40 ] ),
		'from_name'   => get_default_from_name(),
		'from_email'  => get_default_from_email(),
		'from_header' => get_default_from_name() . ' <' . get_default_from_email() . '>',
		'display'     => get_default_from_name() . ' <' . get_default_from_email() . '>',
	];

	$profiles['owner'] = [
		'from_avatar' => get_avatar_url( 'foo@bar.com', [ 'size' => 40 ] ),
		'from_name'   => "{owner_name}",
		'from_email'  => "{owner_email}",
		'from_header' => "{owner_name} <{owner_email}>",
		'display'     => __( 'The Contact Owner', 'groundhogg' ),
	];

	$owners = get_owners();

	foreach ( $owners as $user ) {

		$user_from_name  = get_user_meta( $user->ID, 'gh_from_name', true ) ?: $user->display_name;
		$user_from_email = get_user_meta( $user->ID, 'gh_from_email', true ) ?: $user->user_email;

		$profiles[ "user-$user->ID" ] = [
			'from_avatar' => get_avatar_url( $user->ID, [ 'size' => 40 ] ),
			'from_name'   => $user_from_name,
			'from_email'  => $user_from_email,
			'from_header' => $user_from_name . ' <' . $user_from_email . '>',
			'display'     => $user_from_name . ' <' . $user_from_email . '>',
		];
	}

    $custom_profiles = get_option( 'gh_custom_sender_profiles' );

    if ( ! empty( $custom_profiles ) ){

        try {
	        $custom_profiles = json_decode( $custom_profiles, true );

	        foreach ( $custom_profiles as $profile ){
		        [ $profile_name, $profile_email, $profile_id ] = $profile;

		        $profiles[ "custom-$profile_id" ] = [
			        'from_avatar' => get_avatar_url( $profile_email, [ 'size' => 40 ] ),
			        'from_name'   => $profile_name,
			        'from_email'  => $profile_email,
			        'from_header' => $profile_name . ' <' .$profile_email . '>',
			        'display'     => $profile_name . ' <' .$profile_email . '>*',
		        ];
	        }
        } catch ( \Throwable $e ) {
            // ignore if malformed or something...
        }
    }

	/**
	 * Allow filtering of the sender profiles
	 *
	 * @param  array  $profiles
	 */
	return apply_filters( 'groundhogg/sender_profiles', $profiles );
}
