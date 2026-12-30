<?php

namespace Groundhogg;

use Groundhogg\Admin\Funnels\Simulator;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Queue\Event_Queue;
use Groundhogg\Utils\DateTimeHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replacements
 *
 * The inspiration for this class came from EDD_Email_Tags by easy digital downloads.
 * But ours is better because it allows for dynamic arguments passed with the replacements code.
 *
 * @since       File available since Release 0.1
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Includes
 */
class Replacements implements \JsonSerializable {

	/**
	 * Array of replacement codes and their callback functions
	 *
	 * @var array
	 */
	public $replacement_codes = [];

	/**
	 * Groups to which codes can be assigned
	 *
	 * @var array
	 */
	public $replacement_code_groups = [];

	/**
	 * The contact ID
	 *
	 * @var int
	 */
	protected $contact_id;

	/**
	 * @var Contact
	 */
	protected $current_contact;

	/**
	 * True when the current process() call is rendering content synchronously for the current
	 * request's own browser (no explicit contact/ID was passed, and no automation send is in
	 * progress), using an ambient tracked contact that has never been independently verified.
	 * do_replacement() consults this to restrict contact-derived codes to only the data this
	 * same browser has itself submitted — see Tracking::is_current_contact_verified().
	 *
	 * @var bool
	 */
	protected $unverified_ambient_context = false;

	/**
	 * Replacements constructor.
	 */
	public function __construct() {

		add_action( 'init', [ $this, 'setup_defaults' ] );

		// Todo: add additional hooks that might trigger a cache invalidation
		add_action( 'groundhogg/contact/post_update', [ $this, 'invalidate_replacements_cache' ] );
		add_action( 'groundhogg/api/contact/updated', [ $this, 'invalidate_replacements_cache' ] );
		// New post is published
		add_action( 'new_to_publish', [ $this, 'invalidate_replacements_cache' ] );
		add_action( 'draft_to_publish', [ $this, 'invalidate_replacements_cache' ] );
		add_action( 'future_to_publish', [ $this, 'invalidate_replacements_cache' ] );
		// When post is saved (todo might not need)
		add_action( 'save_post', [ $this, 'invalidate_replacements_cache' ] );
	}

	/**
	 * Get the codes that appear on the frontent
	 *
	 * @return array
	 */
	public function get_codes_for_frontend() {
		return array_map( function ( $replacement ) {

			unset( $replacement['hidden'] );
			unset( $replacement['callback'] );
			unset( $replacement['callback_plain'] );

			return $replacement;
		}, array_filter( $this->replacement_codes, function ( $replacement ) {
			return ! $replacement['hidden'];
		} ) );
	}

	/**
	 * Setup the default replacement codes
	 */
	public function setup_defaults() {

		$groups = [
			'contact'    => __( 'Contact Info', 'groundhogg' ),
			'crm'        => __( 'CRM', 'groundhogg' ),
			'address'    => __( 'Address', 'groundhogg' ),
			'user'       => __( 'WP User', 'groundhogg' ),
			'owner'      => __( 'Contact Owner', 'groundhogg' ),
			'activity'   => __( 'Activity', 'groundhogg' ),
			'site'       => __( 'Site', 'groundhogg' ),
			'post'       => __( 'Post', 'groundhogg' ),
			'compliance' => __( 'Compliance', 'groundhogg' ),
			'email'      => __( 'Email', 'groundhogg' ),
			'other'      => __( 'Other', 'groundhogg' ),
			'formatting' => __( 'Formatting', 'groundhogg' ),
			'conditionals' => __( 'Conditionals', 'groundhogg' ),
		];

		$replacement_groups = apply_filters( 'groundhogg/replacements/default_groups', $groups );

		foreach ( $replacement_groups as $group => $name ) {
			$this->add_group( $group, $name );
		}

		$replacements = [
			[
				'code'        => 'id',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_id' ],
				'name'        => __( 'Contact ID', 'groundhogg' ),
				'description' => _x( 'The contact\'s ID number.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'first',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_first_name' ],
				'name'        => __( 'First Name', 'groundhogg' ),
				'description' => _x( 'The contact\'s first name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'first_name',
				'callback'    => [ $this, 'replacement_first_name' ],
				'description' => _x( 'The contact\'s first name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'first_initial',
				'callback'    => [ $this, 'replacement_first_initial' ],
				'description' => _x( 'The first letter of the contact\'s first name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'last',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_last_name' ],
				'name'        => __( 'Last Name', 'groundhogg' ),
				'description' => _x( 'The contact\'s last name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'last_name',
				'callback'    => [ $this, 'replacement_last_name' ],
				'description' => _x( 'The contact\'s last name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'last_initial',
				'callback'    => [ $this, 'replacement_last_initial' ],
				'description' => _x( 'The first letter of the contact\'s last name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'full_name',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_full_name' ],
				'name'        => __( 'Full Name', 'groundhogg' ),
				'description' => _x( 'The contact\'s full name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'username',
				'group'       => 'user',
				'callback'    => [ $this, 'replacement_username' ],
				'name'        => __( 'User Name', 'groundhogg' ),
				'description' => _x( 'The contact\'s user record user name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'email',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_email' ],
				'name'        => __( 'Email Address', 'groundhogg' ),
				'description' => _x( 'The contact\'s email address.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'phone',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_phone' ],
				'name'        => __( 'Primary Phone', 'groundhogg' ),
				'description' => _x( 'The contact\'s phone number.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'phone_ext',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_phone_ext' ],
				'name'        => __( 'Primary Phone (with extension)', 'groundhogg' ),
				'description' => _x( 'The contact\'s phone number with the extension if available.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'mobile_phone',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_mobile_phone' ],
				'name'        => __( 'Mobile Phone', 'groundhogg' ),
				'description' => _x( 'The contact\'s mobile phone number.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'line1',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_line1' ],
				'name'        => __( 'Line 1', 'groundhogg' ),
				'description' => _x( 'The contact\'s street address.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'line2',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_line2' ],
				'name'        => __( 'Line 2', 'groundhogg' ),
				'description' => _x( 'The contact\'s street address.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'city',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_city' ],
				'name'        => __( 'City', 'groundhogg' ),
				'description' => _x( 'The contact\'s city.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'state',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_state' ],
				'name'        => __( 'State', 'groundhogg' ),
				'description' => _x( 'The contact\'s state.', 'replacement', 'groundhogg' ),

			],
			[
				'code'        => 'zip_code',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_zip' ],
				'name'        => __( 'Zip Code', 'groundhogg' ),
				'description' => _x( 'The contact\'s zip code.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'country',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_country' ],
				'name'        => __( 'Country', 'groundhogg' ),
				'description' => _x( 'The contact\'s country.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'country_code',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_country_code' ],
				'name'        => __( 'Country Code', 'groundhogg' ),
				'description' => _x( 'The contact\'s country code.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'address',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_address' ],
				'name'        => __( 'Full Address', 'groundhogg' ),
				'description' => _x( 'The contact\'s full address.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'ip_address',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_ip_address' ],
				'name'        => __( 'IP Address', 'groundhogg' ),
				'description' => _x( 'The contact\'s IP address.', 'replacement', 'groundhogg' ),

			],
			[
				'code'        => 'time_zone',
				'group'       => 'address',
				'callback'    => [ $this, 'replacement_time_zone' ],
				'name'        => __( 'Time Zone', 'groundhogg' ),
				'description' => _x( 'The contact\'s time zone.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'birthday',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_birthday' ],
				'name'        => __( 'Birthday', 'groundhogg' ),
				'description' => _x( 'The contact\'s birthday.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'upcoming_birthday',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_upcoming_birthday' ],
				'name'        => __( 'Upcoming Birthday', 'groundhogg' ),
				'description' => _x( 'The contact\'s next birthday.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'website',
				'group'       => 'contact',
				'callback'    => [ $this, 'replacement_website' ],
				'name'        => __( 'Website', 'groundhogg' ),
				'description' => _x( 'The contact\'s website as parsed from their email address.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'tag_names',
				'group'       => 'crm',
				'callback'    => [ $this, 'tag_names' ],
				'name'        => __( 'Tag Names', 'groundhogg' ),
				'description' => _x( 'List of tags applied to the contact.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'meta',
				'group'        => 'crm',
				'default_args' => 'meta_key',
				'callback'     => [ $this, 'replacement_meta' ],
				'name'         => __( 'Meta Data', 'groundhogg' ),
				'description'  => _x( 'Any meta data related to the contact. Usage: {meta.attribute}', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'profile_picture',
				'group'        => 'crm',
				'default_args' => '300',
				'callback'     => [ $this, 'replacement_profile_picture' ],
				'name'         => __( 'Profile Picture', 'groundhogg' ),
				'description'  => _x( 'The contact\'s profile picture.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'optin_status',
				'group'       => 'crm',
				'callback'    => [ $this, 'replacement_optin_status' ],
				'name'        => __( 'Opt-in Status', 'groundhogg' ),
				'description' => _x( 'The contact\'s opt-in status.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'user',
				'group'        => 'user',
				'default_args' => 'attribute',
				'callback'     => [ $this, 'replacement_user' ],
				'name'         => __( 'User Data', 'groundhogg' ),
				'description'  => _x( 'Any data related to the contact\'s linked user record. Usage: {user.attribute}', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'business_name',
				'group'       => 'site',
				'callback'    => [ $this, 'replacement_business_name' ],
				'name'        => __( 'Name', 'groundhogg' ),
				'description' => _x( 'The business name as defined in the settings.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'business_phone',
				'group'       => 'site',
				'callback'    => [ $this, 'replacement_business_phone' ],
				'name'        => __( 'Phone', 'groundhogg' ),
				'description' => _x( 'The business phone number as defined in the settings.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'business_address',
				'group'       => 'site',
				'callback'    => [ $this, 'replacement_business_address' ],
				'name'        => __( 'Address', 'groundhogg' ),
				'description' => _x( 'The business address as defined in the settings.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'site_url',
				'group'       => 'site',
				'callback'    => [ $this, 'site_url' ],
				'name'        => __( 'URL', 'groundhogg' ),
				'description' => _x( 'The site url.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'owner_first_name',
				'group'       => 'owner',
				'callback'    => [ $this, 'replacement_owner_first_name' ],
				'name'        => __( 'First Name', 'groundhogg' ),
				'description' => _x( 'The contact owner\'s name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'owner_last_name',
				'group'       => 'owner',
				'callback'    => [ $this, 'replacement_owner_last_name' ],
				'name'        => __( 'Last Name', 'groundhogg' ),
				'description' => _x( 'The contact owner\'s name.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'owner_email',
				'group'       => 'owner',
				'callback'    => [ $this, 'replacement_owner_email' ],
				'name'        => __( 'Email', 'groundhogg' ),
				'description' => _x( 'The contact owner\'s email address.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'owner_phone',
				'group'       => 'owner',
				'callback'    => [ $this, 'replacement_owner_phone' ],
				'name'        => __( 'Phone', 'groundhogg' ),
				'description' => _x( 'The contact owner\'s phone number.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'owner_signature',
				'group'       => 'owner',
				'callback'    => [ $this, 'replacement_owner_signature' ],
				'name'        => __( 'Email Signature', 'groundhogg' ),
				'description' => _x( 'The contact owner\'s signature.', 'replacement', 'groundhogg' ),
				'nested'      => true,
			],
			[
				'code'         => 'owner',
				'group'        => 'owner',
				'default_args' => 'attribute',
				'callback'     => [ $this, 'replacement_owner' ],
				'name'         => __( 'Owner Data', 'groundhogg' ),
				'description'  => _x( 'Any data related to the contact\'s linked owner. Usage: {owner.attribute}', 'replacement', 'groundhogg' ),
			],
			[
				'code'           => 'confirmation_link',
				'group'          => 'compliance',
				'callback'       => [ $this, 'replacement_confirmation_link' ],
				'callback_plain' => [ $this, 'replacement_confirmation_link_plain_text' ],
				'name'           => __( 'Confirmation Link', 'groundhogg' ),
				'description'    => _x( 'A link to confirm the email address of a contact.', 'replacement', 'groundhogg' ),
				'nested'         => true,
			],
			[
				'code'        => 'confirmation_url',
				'group'       => 'compliance',
				'callback'    => [ $this, 'replacement_confirmation_link_raw' ],
				'name'        => __( 'Confirmation URL', 'groundhogg' ),
				'description' => _x( 'The bare URL to confirm the email address of a contact - use this when you need just the URL, e.g. for a button or a link href.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'unsubscribe_url',
				'group'       => 'compliance',
				'callback'    => [ $this, 'replacement_unsubscribe_link' ],
				'name'        => __( 'Unsubscribe URL', 'groundhogg' ),
				'description' => _x( 'The bare URL that will unsubscribe the contact.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'auto_login_url',
				'group'       => 'site',
				'callback'    => [ $this, 'replacement_auto_login_link' ],
				'name'        => __( 'Auto-Login URL', 'groundhogg' ),
				'description' => _x( 'Automatically login the contact if they have a user account.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'date',
				'group'        => 'site',
				'default_args' => 'Y-m-d|now',
				'callback'     => [ $this, 'replacement_date' ],
				'name'         => __( 'Date', 'groundhogg' ),
				'description'  => _x( 'Insert a dynamic date based on the site\'s timezone. Usage {date.format|time}. Example: {date.Y-m-d|+2 days}', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'local_date',
				'group'        => 'site',
				'default_args' => 'Y-m-d|now',
				'callback'     => [ $this, 'replacement_local_date' ],
				'name'         => __( 'Local Date', 'groundhogg' ),
				'description'  => _x( 'Same as {date} but will display in local time of the contact instead of the site.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'form_submission',
				'group'        => 'activity',
				'default_args' => 'layout="stacked" fields="all"',
				'callback'     => [ $this, 'replacement_form_submission' ],
				'name'         => __( 'Form Submission', 'groundhogg' ),
				'description'  => _x( 'All the responses from the most recent form submission.', 'replacement', 'groundhogg' ),
			],
			[
				'code'           => 'files',
				'group'          => 'crm',
				'callback'       => [ $this, 'replacement_files' ],
				'callback_plain' => [ $this, 'replacement_files_plain_text' ],
				'name'           => __( 'Files List', 'groundhogg' ),
				'description'    => _x( 'Insert all the files in a contact\'s file box.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'GET',
				'group'        => 'other',
				'callback'     => [ $this, 'replacement_get_params' ],
				'name'         => __( '$_GET', 'groundhogg' ),
				'default_args' => 'url_param',
				'description'  => _x( 'Retrieve something from the URL query string. Only works on the frontend.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'groundhogg_day_quote',
				'group'       => 'other',
				'name'        => __( 'Groundhog Day Quote', 'groundhogg' ),
				'callback'    => [ $this, 'get_random_groundhogday_quote' ],
				'description' => _x( 'Inserts a random quote from the movie Groundhog Day featuring Bill Murray!', 'replacement', 'groundhogg' ),
			],
			[
				'code'           => 'posts',
				'default_args'   => 'layout=grid number=5 featured excerpt',
				'group'          => 'post',
				'callback'       => [ $this, 'posts' ],
				'callback_plain' => [ $this, 'posts_plain' ],
				'name'           => __( 'Recent Posts', 'groundhogg' ),
				'description'    => _x( 'Show links posts in your email.', 'replacement', 'groundhogg' ),
				'nested'         => true,
			],
			[
				'code'        => 'post_title',
				'group'       => 'post',
				'callback'    => [ $this, 'post_title' ],
				'name'        => __( 'Post Title', 'groundhogg' ),
				'description' => _x( 'Return the title of a single recent post.', 'replacement', 'groundhogg' ),
				'nested'      => true,
			],
			[
				'code'        => 'post_excerpt',
				'group'       => 'post',
				'callback'    => [ $this, 'post_excerpt' ],
				'name'        => __( 'Post Excerpt', 'groundhogg' ),
				'description' => _x( 'Return the excerpt of a single recent post.', 'replacement', 'groundhogg' ),
				'nested'      => true,
			],
			[
				'code'        => 'post_content',
				'group'       => 'post',
				'callback'    => [ $this, 'post_content' ],
				'name'        => __( 'Post Content', 'groundhogg' ),
				'description' => _x( 'Return the content of a single recent post.', 'replacement', 'groundhogg' ),
				'nested'      => true,
			],
			[
				'code'           => 'post_featured_image',
				'group'          => 'post',
				'callback'       => [ $this, 'post_featured_image' ],
				'callback_plain' => [ $this, 'post_featured_image_plain_text' ],
				'name'           => __( 'Post Featured Image', 'groundhogg' ),
				'description'    => _x( 'Return the featured image of a single recent post.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'post_featured_image_url',
				'group'       => 'post',
				'callback'    => [ $this, 'post_featured_image_url' ],
				'name'        => __( 'Post Featured Image URL', 'groundhogg' ),
				'description' => _x( 'Return the featured image URL of a single recent post.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'post_url',
				'group'       => 'post',
				'callback'    => [ $this, 'post_url' ],
				'name'        => __( 'Post URL', 'groundhogg' ),
				'description' => _x( 'The URL of a single recent post.', 'replacement', 'groundhogg' ),
			],
			[
				'code'        => 'view_in_browser_url',
				'group'       => 'email',
				'callback'    => [ $this, 'view_in_browser_link' ],
				'name'        => __( 'View in browser URL', 'groundhogg' ),
				'description' => _x( 'The bare URL to view the email in the browser', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'andList',
				'group'        => 'formatting',
				'default_args' => 'meta_key',
				'callback'     => [ $this, 'replacement_andList' ],
				'name'         => __( 'And List', 'groundhogg' ),
				'description'  => _x( 'Formats a custom field like checkboxes as a grammatically correct list using and.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'orList',
				'group'        => 'formatting',
				'default_args' => 'meta_key',
				'callback'     => [ $this, 'replacement_orList' ],
				'name'         => __( 'Or List', 'groundhogg' ),
				'description'  => _x( 'Formats a custom field like checkboxes as a grammatically correct list using or.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'ol',
				'group'        => 'formatting',
				'default_args' => 'meta_key',
				'callback'     => [ $this, 'replacement_ol' ],
				'name'         => __( 'Ordered List', 'groundhogg' ),
				'description'  => _x( 'Formats a custom field like checkboxes as an ordered list.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'ul',
				'group'        => 'formatting',
				'default_args' => 'meta_key',
				'callback'     => [ $this, 'replacement_ul' ],
				'name'         => __( 'Unordered List', 'groundhogg' ),
				'description'  => _x( 'Formats a custom field like checkboxes as an unordered list.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'substr',
				'group'        => 'formatting',
				'default_args' => '{replacement}',
				'callback'     => [ $this, 'replacement_substring' ],
				'name'         => __( 'Sub string', 'groundhogg' ),
				'description'  => _x( 'Returns a substring of the inner replacement code.', 'replacement', 'groundhogg' ),
			],
			[
				'code'         => 'this_email',
				'callback'     => [ $this, 'replacement_this_email' ],
			],
			[
				'code'         => 'this_flow',
				'callback'     => [ $this, 'replacement_this_flow' ],
			],
			[
				'group'        => 'formatting',
				'default_args' => 'text',
				'name'         => __( 'Redact Text', 'groundhogg' ),
				'description'  => _x( 'Redacts included text from any logging.', 'replacement', 'groundhogg' ),
				'code'         => 'redact',
				'callback'     => [ $this, 'replacement_redact' ],
			],
			[
				'group'        => 'formatting',
				'default_args' => 'text',
				'name'         => __( 'urlencode', 'groundhogg' ),
				'description'  => _x( 'Encodes text for use in URL params.', 'replacement', 'groundhogg' ),
				'code'         => 'urlencode',
				'callback'     => [ $this, 'replacement_urlencode' ],
			],
			[
				'group'        => 'conditionals',
				'default_args' => 'text',
				'name'         => __( 'HTML context', 'groundhogg' ),
				'description'  => _x( 'Content that will only appear in HTML email context.', 'replacement', 'groundhogg' ),
				'code'         => 'html_context',
				'callback'     => [ $this, 'replacement_html_context' ],
				'callback_plain'     => '__return_empty_string',
			],
			[
				'group'        => 'conditionals',
				'default_args' => 'text',
				'name'         => __( 'Plain-text context',  'groundhogg' ),
				'description'  => _x( 'Content that will only appear in plain-text email context.', 'replacement', 'groundhogg' ),
				'code'         => 'plain_context',
				'callback'     => '__return_empty_string',
                'callback_plain' => [ $this, 'replacement_plain_context' ],
			],
		];

		$replacements = apply_filters( 'groundhogg/replacements/defaults', $replacements );

		foreach ( $replacements as $replacement ) {
			$this->add(
				get_array_var( $replacement, 'code', '' ),
				get_array_var( $replacement, 'callback', '' ),
				get_array_var( $replacement, 'description', '' ),
				get_array_var( $replacement, 'name' ),
				get_array_var( $replacement, 'group' ),
				get_array_var( $replacement, 'default_args' ),
				get_array_var( $replacement, 'callback_plain' ),
				get_array_var( $replacement, 'nested', false )
			);
		}

		// Back-compat: these codes returned a bare URL despite being named
		// "_link" (only {confirmation_link} itself returns an actual <a> tag).
		// Renamed to the correct "_url" name above; the old code is kept
		// working under its original name for existing saved content, but
		// hidden from the picker so new content uses the correct name.
		foreach ( [
			'confirmation_link_raw' => 'confirmation_url',
			'unsubscribe_link'      => 'unsubscribe_url',
			'auto_login_link'       => 'auto_login_url',
			'view_in_browser_link'  => 'view_in_browser_url',
			'post_link'             => 'post_url',
		] as $legacy_code => $current_code ) {
			$this->add( $legacy_code, $this->replacement_codes[ $current_code ]['callback'] );
			$this->make_hidden( $legacy_code );
		}

		do_action( 'groundhogg/replacements/init', $this );
	}

	/**
	 * Add a replacement code
	 *
	 * @param string   $code           the code
	 * @param callable $callback       the callback function
	 * @param string   $description    string description of the code
	 * @param string   $name           the display name of the replacement for the dropdown
	 * @param string   $group          the group where it should be displayed
	 * @param string   $default_args   the default args that should be inserted when selected
	 * @param callable $plain_callback callback for when rendering plain text replacements
	 * @param bool     $nested         whether this code's return value is allowed to contain
	 *                                 further merge tags that should also be expanded. Leave
	 *                                 false (the default) unless the value is something an admin
	 *                                 deliberately stores as reusable templated content (a custom
	 *                                 field, post content, a signature, etc.) — everything else
	 *                                 gets its return value escaped instead, so untrusted/stored
	 *                                 data can never be re-interpreted as a tag.
	 *
	 * @return bool
	 */
	function add( $code, $callback, $description = '', $name = '', $group = 'other', $default_args = '', $plain_callback = '', $nested = false ) {

		if ( ! $code || ! is_callable( $callback ) ) {
			return false;
		}

		if ( is_callable( $callback ) ) {

			// If the plain callback is not callable
			// Set it to a version that gives the HTML as plain text, like the editor does, see html2plaintext()
			if ( ! is_callable( $plain_callback ) ) {
				$plain_callback = function ( ...$args ) use ( $callback ) {

					$content = $callback( ...$args );

					// contains HTML
					if ( wp_strip_all_tags( $content ) !== $content ) {
						$content = html2plaintext( $content );
					}

					return $content;
				};
			}

			$this->replacement_codes[ $code ] = [
				'code'           => $code,
				'callback'       => $callback,
				'callback_plain' => $plain_callback,
				'name'           => $name ?: $code,
				'group'          => $group,
				'description'    => $description,
				'insert'         => ! empty( $default_args ) ? sprintf( '{%s.%s}', $code, $default_args ) : sprintf( '{%s}', $code ),
				'hidden'         => false,
				'nested'         => (bool) $nested,
			];

			return true;
		}

		return false;

	}

	/**
	 * Hide a replacement code from view
	 * Useful for making replacement codes backwards compatible without showing it in the UI
	 *
	 * @param $id
	 */
	function make_hidden( $id ) {
		$this->replacement_codes[ $id ]['hidden'] = true;
	}

	/**
	 * Register a new group
	 *
	 * @param $group
	 * @param $name
	 */
	public function add_group( $group, $name ) {
		$this->replacement_code_groups[ $group ] = $name;
	}

	/**
	 * Remove a replacement code
	 *
	 * @since 1.9
	 *
	 * @param string $code to remove
	 *
	 */
	public function remove( $code ) {
		unset( $this->replacement_codes[ $code ] );
	}

	/**
	 * Remove a replacement code group
	 *
	 * @param $group
	 */
	public function remove_group( $group ) {
		unset( $this->replacement_code_groups[ $group ] );
	}

	/**
	 * See if the replacement code exists already
	 *
	 * @param $code
	 *
	 * @return bool
	 */
	function has_replacement( $code ) {

        $parsed = $this->parse_code( $code );

        return array_key_exists( $parsed['code'], $this->replacement_codes );
	}

	/**
	 * Returns a list of all replacement codes
	 *
	 * @since 1.9
	 *
	 * @return array
	 */
	public function get_replacements() {
		return $this->replacement_codes;
	}

	protected $context = 'html';

	/**
	 * Get the replacements context
	 *
	 * @return string
	 */
	public function get_context() {
		return $this->context;
	}

	/**
	 * If the context is HTML
	 *
	 * @return bool
	 */
	public function context_is_html() {
		return $this->get_context() === 'html';
	}

	/**
	 * If the context is plain text
	 *
	 * @return bool
	 */
	public function context_is_plain() {
		return $this->get_context() === 'plain';
	}

	/**
	 * Whether shortcodes are run on the result, see process_before_shortcodes()
	 *
	 * @var bool
	 */
	protected $before_shortcodes = false;

	/**
	 * Same as process(), for HTML that shortcodes are run on afterwards.
	 *
	 * Kept out of process() so that merge tags which call do_replacements() themselves don't turn it off.
	 *
	 * @param string           $content
	 * @param int|bool|Contact $contact_id_or_email
	 *
	 * @return string
	 */
	public function process_before_shortcodes( string $content, $contact_id_or_email = false ) {

		$previous                = $this->before_shortcodes;
		$this->before_shortcodes = true;

		try {
			return $this->process( $content, $contact_id_or_email );
		} finally {
			$this->before_shortcodes = $previous;
		}
	}

	/**
	 * Process the codes based on the given contact ID
	 *
	 * @param string           $content
	 *
	 * @param int|bool|Contact $contact_id_or_email ID of the contact
	 * @param string           $context             what context the replacements are in
	 *
	 * @return string
	 */
	public function process( string $content, $contact_id_or_email = false, $context = 'html' ) {

		$this->context = $context;

		// Ambient resolution — no explicit contact/ID passed, and no queued automation send in
		// progress — means this is being rendered synchronously for the current request's own
		// browser, using whatever contact the tracking cookie currently claims. An explicit
		// contact/ID (a broadcast, a funnel email step, anything targeting a specific contact by
		// business logic) is never gated: that content is always going out a different channel
		// (SMTP) to that contact's own inbox, not back to whoever triggered this render.
		$is_ambient = empty( $contact_id_or_email ) && ! Event_Queue::is_processing();

		if ( is_a_contact( $contact_id_or_email ) ) {
			$contact = $contact_id_or_email;
		} else {
			$contact = get_contactdata( $contact_id_or_email );
		}

		$this->unverified_ambient_context = $is_ambient
			&& $contact && $contact->exists()
			&& ! tracking()->is_current_contact_verified();

		if ( $contact && $contact->exists() ) {
			$this->contact_id      = $contact->get_id();
			$this->current_contact = $contact;
		} else {
			$this->contact_id      = 0;
			$this->current_contact = new Contact;
		}

		return $this->tackle_replacements( $content );
	}

	const PATTERN = '/{([A-Za-z_0-9][^{}\n]+)}/';

	/**
	 * Strip anything that looks like a merge tag out of a value (or, recursively, out of
	 * every string in an array of values). Intended for sanitizing untrusted input (e.g.
	 * public form submissions) before it is persisted as contact data/meta, so it can
	 * never later be re-expanded by tackle_replacements() when the value is displayed
	 * back to a contact via a merge tag of its own (2nd-order injection).
	 *
	 * Loops to a fixed point rather than a single preg_replace pass: PATTERN can't match across
	 * embedded braces, so a single pass on "{user{user.data}.data}" removes only the inner
	 * "{user.data}" and leaves the surrounding "{user" + ".data}" concatenated back into a brand
	 * new, complete "{user.data}" tag. Repeating until nothing changes closes that reconstruction.
	 *
	 * @param mixed $value
	 *
	 * @return mixed
	 */
	public static function scrub_merge_tags( $value ) {

		if ( is_array( $value ) ) {
			return array_map( [ __CLASS__, 'scrub_merge_tags' ], $value );
		}

		if ( ! is_string( $value ) ) {
			return $value;
		}

		do {
			$previous = $value;
			$value    = preg_replace( self::PATTERN, '', $value );
		} while ( $value !== $previous );

		return $value;
	}

	/**
	 * Neutralize anything that looks like a merge tag in a value (or, recursively, in every
	 * string in an array), WITHOUT deleting it, so the original text stays visible to the
	 * reader but can never be picked up as a tag by the next recursive tackle_replacements()
	 * pass. This is the escaping counterpart to scrub_merge_tags().
	 *
	 * This is do_replacement()'s default treatment of a replacement code's return value: a
	 * code's output is data, not a template, unless the code is explicitly registered with
	 * 'nested' => true (see Replacements::add()) — reserved for the small set of codes whose
	 * value is trusted, admin-authored templated content that isn't also a common target for
	 * untrusted input (post content, signatures, the confirmation link text). Custom fields
	 * ({meta.x} and the bare-field-name shorthand) are deliberately NOT in that set even though
	 * an admin could put a merge tag in one on purpose — custom fields are also exactly what
	 * public-facing forms write to, so treating them as safe-to-recurse would let attacker-
	 * controlled input regain the same 2nd-order injection this whole mechanism exists to stop.
	 * Everything else gets escaped here so stored/untrusted data (a note, a tag name, a form
	 * answer, arbitrary usermeta, …) can never be re-interpreted as a tag just because it
	 * happens to contain "{...}".
	 *
	 * In an HTML context the braces are HTML-entity encoded, which renders identically but no
	 * longer matches PATTERN. In a plain-text context (e.g. SMS) entities would show up as
	 * literal garbage text, and an invisible zero-width-space trick would force GSM7 SMS
	 * encoding into UCS-2 (halving the segment size), so we just scrub instead.
	 *
	 * @param mixed $value
	 *
	 * @return mixed
	 */
	public function escape_merge_tags( $value ) {

		if ( is_array( $value ) ) {
			return array_map( [ $this, 'escape_merge_tags' ], $value );
		}

		if ( ! is_string( $value ) || ! preg_match( self::PATTERN, $value ) ) {
			return $value;
		}

		if ( ! $this->context_is_html() ) {
			return self::scrub_merge_tags( $value );
		}

		// Loop to a fixed point for the same reason scrub_merge_tags() does: a single pass on
		// e.g. "{user{user.data}.data}" only encodes the inner "{user.data}" match, leaving an
		// outer "{user&#123;user.data&#125;.data}" shell whose braces are, once again, a brand
		// new complete tag with nothing embedded in it — repeat until there's nothing left to encode.
		do {
			$previous = $value;
			$value    = preg_replace_callback( self::PATTERN, function ( $matches ) {
				return '&#123;' . $matches[1] . '&#125;';
			}, $value );
		} while ( $value !== $previous );

		return $value;
	}

	/**
	 * Neutralize anything that looks like a registered WP shortcode in a value (or, recursively,
	 * in every string in an array), WITHOUT deleting it.
	 *
	 * Email::get_merged_content() runs do_replacements() and then do_shortcode() over the same
	 * string (see includes/classes/email.php): merge tags are expanded first, and only afterward
	 * is the whole result passed to do_shortcode(). Shortcodes in an email are meant to be
	 * whatever the admin placed in the template via the editor — but do_shortcode() can't tell
	 * the difference between that and a "[shortcode]"-shaped string that arrived via an expanded
	 * merge tag (a note, a custom field, a tag name, a form answer, …), and would happily execute
	 * ANY shortcode registered anywhere on the site (not just Groundhogg's own), not merely
	 * re-run Groundhogg's own tag syntax. So this is applied alongside escape_merge_tags() for
	 * the same non-'nested' replacement codes in do_replacement() — see the comment there.
	 *
	 * Uses WP's own get_shortcode_regex() so only strings that would actually be recognized as a
	 * currently-registered shortcode are touched (avoids false positives on incidental brackets).
	 *
	 * Delegates to the shared \Groundhogg\escape_shortcodes() (includes/functions.php), which is
	 * also used outside this class wherever untrusted input reaches a do_shortcode() call.
	 *
	 * When shortcodes are run on the result, every bracket is encoded instead, because a shortcode
	 * can be split over the values of two merge tags.
	 *
	 * @param mixed $value
	 *
	 * @return mixed
	 */
	public function escape_shortcodes( $value ) {

		if ( $this->before_shortcodes && $this->context_is_html() ) {
			return encode_brackets( $value );
		}

		return \Groundhogg\escape_shortcodes( $value, $this->context_is_html() );
	}

	/**
	 * Recursive function to tackle nested replacement codes until no more replacements are found.
	 *
	 * @param string $content
	 *
	 * @return mixed
	 */
	public function tackle_replacements( string $content ) {

		if ( ! preg_match( self::PATTERN, $content ) ) {
			return $content;
		}

		$content = preg_replace_callback( self::PATTERN . 's', [
			$this,
			'do_replacement'
		], $content );

        // keep doing passes until no more to do
        return $this->tackle_replacements( $content );
	}

	/**
	 * @return Contact
	 */
	public function get_current_contact() {
		return $this->current_contact;
	}

	/**
	 * @param string $code
	 *
	 * @return array
	 */
	protected function parse_code( $code = '' ) {

		$default = "";
		$arg     = false;

		//Support Default Arguments.
		if ( strpos( $code, '::' ) > 0 ) {
			$parts   = explode( '::', $code, 2 );
			$code    = $parts[0];
			$default = $parts[1];
		}

		/* make sure that if it's a dynamic code to remove anything after the period */
		if ( strpos( $code, '.' ) > 0 ) {
			$parts = explode( '.', $code, 2 );
			$code  = $parts[0];
			$arg   = $parts[1];
		}

		return [
			'code'    => $code,
			'arg'     => $arg,
			'default' => $default
		];
	}

	private $code_stack = [];

	/**
	 * If we did a code
	 *
	 * @param $code
	 *
	 * @return bool
	 */
	private function did_code( $code ) {
		if ( isset( $this->code_stack[ $code ] ) && $this->code_stack[ $code ] ) {
			return true;
		}

		$this->add_code_to_stack( $code );

		return false;
	}

	/**
	 * Add a code to the stack to prevent recursive replacements
	 *
	 * @param $code
	 *
	 * @return void
	 */
	private function add_code_to_stack( $code ) {
		$this->code_stack[ $code ] = true;
	}

	/**
	 * Remove the code from the stack when finished.
	 *
	 * @param $code
	 *
	 * @return void
	 */
	private function remove_code_to_stack( $code ) {
		unset( $this->code_stack[ $code ] );
	}

	/**
	 * Codes whose value is also a plausible field a public form could submit directly (the
	 * contact's own core profile fields), used to resolve a safe fallback for an unverified
	 * ambient session via get_unverified_submission_value(). Maps code => the SUBMISSION META
	 * KEY to look up — not always the same string as the code itself; e.g. {line1}/{state}/
	 * {zip_code} read contact meta 'street_address_1'/'region'/'postal_zip' (see
	 * replacement_line1()/replacement_state()/replacement_zip()), and {phone}/{phone_ext} read
	 * 'primary_phone'/'primary_phone_extension' (Contact::get_phone_number()/
	 * get_phone_extension()) — a submitted form field is stored under that same real key (see
	 * Form_v2::submit()), so the lookup has to match it, not the merge-tag's own name.
	 * {first}/{last} are legacy aliases of {first_name}/{last_name} and must resolve to the same
	 * key for the same reason. 'meta' and 'full_name' are handled specially by the call site
	 * (meta's lookup key is its $arg; full_name composes from first_name + last_name rather than
	 * ever being a literal submitted key) — both still listed here so they're recognized as
	 * scopable at all.
	 *
	 * Deliberately NOT here: anything without a submission-shaped analog ({tag_names}, {notes},
	 * {user.*}, {owner.*}, {files}, …) — those are simply withheld when unverified, not resolved
	 * from a fallback, because there isn't a safe scoped version of them.
	 *
	 * @return array<string, string>
	 */
	protected function submission_scopable_codes() {
		return apply_filters( 'groundhogg/replacements/submission_scopable_codes', [
			'first'        => 'first_name',
			'first_name'   => 'first_name',
			'last'         => 'last_name',
			'last_name'    => 'last_name',
			'full_name'    => 'full_name',
			'email'        => 'email',
			'phone'        => 'primary_phone',
			'phone_ext'    => 'primary_phone_extension',
			'mobile_phone' => 'mobile_phone',
			'line1'        => 'street_address_1',
			'line2'        => 'street_address_2',
			'city'         => 'city',
			'state'        => 'region',
			'zip_code'     => 'postal_zip',
			'country'      => 'country',
			'country_code' => 'country',
			'birthday'     => 'birthday',
			'time_zone'    => 'time_zone',
			// The value here is irrelevant for all five — do_replacement() special-cases them
			// to use $arg (the custom field key) as the lookup key instead, same as {meta.x}
			// itself, since andList/orList/ol/ul are just formatted wrappers around
			// replacement_meta() (see replacement_andList() etc.).
			'meta'         => 'meta',
			'andList'      => 'meta',
			'orList'       => 'meta',
			'ol'           => 'meta',
			'ul'           => 'meta',
		] );
	}

	/**
	 * Codes that don't read anything specific to the ambient contact at all, so gating them
	 * behind verification serves no purpose — either they operate on literal text/arguments the
	 * template author wrote (substr/redact/urlencode/html_context/plain_context/GET), or they
	 * read something that isn't per-contact data in the first place (a WP post, an admin-
	 * configured site-wide setting shown to every visitor, today's date, a static quote). These
	 * run their real callback normally in an unverified ambient context, same as
	 * self_scoping_codes() but for a different reason (nothing to scope, rather than scoping
	 * itself internally).
	 *
	 * Deliberately NOT here despite looking similarly "generic": {view_in_browser_url} and
	 * {owner_signature}/{confirmation_link}/{auto_login_url}/{unsubscribe_url} carry a signed,
	 * per-contact permissions token or expose real personal data — exempting those would hand an
	 * unverified session a working credential or someone else's data, not just skip a no-op check.
	 *
	 * @return string[]
	 */
	protected function contact_independent_codes() {
		return apply_filters( 'groundhogg/replacements/contact_independent_codes', [
			'GET',
			'redact',
			'urlencode',
			'html_context',
			'plain_context',
			'substr',
			'date',
			'groundhogg_day_quote',
			'business_name',
			'business_phone',
			'business_address',
			'site_url',
			'posts',
			'post_title',
			'post_excerpt',
			'post_content',
			'post_featured_image',
			'post_featured_image_url',
			'post_url',
		] );
	}

	/**
	 * Codes that DO read real, per-contact data (unlike contact_independent_codes() — this
	 * genuinely varies contact to contact, e.g. by which staff member owns the record) but are
	 * judged low-sensitivity enough to allow anyway: the owner is a staff member, not the
	 * contact, and their name is routinely public elsewhere on the site already (a team page,
	 * every email signature they send). "Who is this contact's rep" isn't private information
	 * worth degrading legitimate personalization ("You're meeting with {owner_first_name}") to
	 * protect.
	 *
	 * Deliberately narrow — NOT {owner_email}/{owner_phone} (directly reachable contact info for
	 * the rep; leaking it enables spamming/harassing them, not just naming them) or
	 * {owner_signature}/{owner.*} (signature is 'nested' and can carry more than a name; the
	 * generic {owner.<attr>} is an unrestricted property read, the same class of risk as
	 * {user.<key>}).
	 *
	 * @return string[]
	 */
	protected function low_sensitivity_codes() {
		return apply_filters( 'groundhogg/replacements/low_sensitivity_codes', [
			'owner_first_name',
			'owner_last_name',
		] );
	}

	/**
	 * Codes that scope themselves to the current session's own submissions internally (see
	 * replacement_form_submission()) and so should run their real callback normally even in an
	 * unverified ambient context, rather than being withheld or routed through the generic
	 * key-lookup fallback.
	 *
	 * @return string[]
	 */
	protected function self_scoping_codes() {
		return apply_filters( 'groundhogg/replacements/self_scoping_codes', [
			'form_submission',
		] );
	}

	/**
	 * Codes with a value that doesn't depend on the current email, event or flow, so what's cached for a contact can be
	 * used in all of their emails.
	 *
	 * Any other code is cached for the current email and event only, see get_event_scope(). That's the default because an
	 * add-on's code might use the event, like its args, and core can't tell. An add-on can add its codes that don't.
	 *
	 * Deliberately NOT here:
	 * - {unsubscribe_url}, {confirmation_url} and {confirmation_link}, which have the ID of the event in the link
	 * - {files} and {auto_login_url}, which only have a permissions key in the link while sending
	 * - {redact}, which has to add the text to the redactor again for every event
	 * - the {post_*} codes, which are in the language that the email is built in
	 * - 'nested' codes, like {owner_signature}, which can have any other code in them
	 *
	 * @return string[]
	 */
	protected function event_independent_codes() {
		return apply_filters( 'groundhogg/replacements/event_independent_codes', [
			'id',
			'first',
			'first_name',
			'first_initial',
			'last',
			'last_name',
			'last_initial',
			'full_name',
			'username',
			'email',
			'phone',
			'phone_ext',
			'mobile_phone',
			'line1',
			'line2',
			'city',
			'state',
			'zip_code',
			'country',
			'country_code',
			'address',
			'ip_address',
			'time_zone',
			'birthday',
			'upcoming_birthday',
			'website',
			'tag_names',
			'meta',
			'andList',
			'orList',
			'ol',
			'ul',
			'profile_picture',
			'optin_status',
			'user',
			'owner',
			'owner_first_name',
			'owner_last_name',
			'owner_email',
			'owner_phone',
			'business_name',
			'business_phone',
			'business_address',
			'site_url',
			'date',
			'local_date',
			'GET',
			'groundhogg_day_quote',
			'substr',
			'urlencode',
			'html_context',
			'plain_context',
		] );
	}

	/**
	 * Identifies the email, event and flow that codes are currently being replaced for.
	 *
	 * More than one email for the same contact can be built in the same process, and with a persistent object cache in
	 * different ones, so this is in the cache key of any code that's not in event_independent_codes().
	 *
	 * @return string
	 */
	protected function get_event_scope() {

		// The args are what get_event_arg() reads, and can change while the event runs. The queued ID tells an event in
		// the history table from one in the queue with the same ID.
		$identify = function ( $event ) {
			return $event instanceof Event ? [ $event->get_id(), $event->get_queued_id(), $event->args ] : false;
		};

		$email = the_email();
		$flow  = the_funnel();

		return md5serialize( [
			(bool) is_sending(),
			$email ? $email->get_id() : false,
			$email ? $identify( $email->get_event() ) : false,
			Event_Queue::is_processing() ? $identify( event_queue()->get_current_event() ) : false,
			Simulator::is_simulating() ? Simulator::get_event_args() : false,
			$flow ? $flow->get_id() : false,
		] );
	}

	/**
	 * For an unverified ambient session, look up a field's value among the Submissions this same
	 * browser has itself made (Tracking::get_current_session_submission_ids()) rather than the
	 * real contact record. Looks up the SUBMISSION'S OWN raw meta (get_all_meta()) — not
	 * get_answers(), which relabels keys for display and would not match a plain field/meta key.
	 *
	 * 'full_name' is composed from the same submission's own first_name/last_name rather than
	 * ever being a literal submitted key (nothing ever submits "full_name" directly).
	 *
	 * @param string $key
	 *
	 * @return string
	 */
	protected function get_unverified_submission_value( string $key ) {

		if ( empty( $key ) ) {
			return '';
		}

		if ( $key === 'full_name' ) {
			$first = $this->get_unverified_submission_value( 'first_name' );
			$last  = $this->get_unverified_submission_value( 'last_name' );

			return trim( "$first $last" );
		}

		foreach ( array_reverse( tracking()->get_current_session_submission_ids() ) as $submission_id ) {

			$submission = new Submission( $submission_id );

			if ( ! $submission->exists() || $submission->get_contact_id() !== $this->contact_id ) {
				continue;
			}

			$meta = $submission->get_all_meta();

			if ( array_key_exists( $key, $meta ) && ! is_array( $meta[ $key ] ) && ! is_object( $meta[ $key ] ) ) {
				return $meta[ $key ];
			}
		}

		return '';
	}

	/**
	 * Process the given replacement code
	 *
	 * @param $m
	 *
	 * @return mixed
	 */
	private function do_replacement( $m ) {
		// Get tag
		$code = $m[1];

		$parts = $this->parse_code( $code );

		$arg     = $parts['arg'];
		$code    = $parts['code'];
		$default = $parts['default'];

		// The code exists and is set
		if ( $this->has_replacement( $code ) ) {

			$html_callback  = $this->replacement_codes[ $code ]['callback'];
			$plain_callback = $this->replacement_codes[ $code ]['callback_plain'];

			$cache_key = implode( ':', [
				// if there is no defined plain callback we should reference the html version
				$this->get_context(),
				$this->contact_id ?: 'anon',
				// A verified and an unverified render of the same contact_id/code must never
				// share a cache entry — the unverified branch below returns a deliberately
				// restricted value, and a persistent object cache backend could otherwise leak
				// a fully-resolved value cached during a verified/automation render into a later
				// unverified/ambient one for the same contact.
				$this->unverified_ambient_context ? 'unverified' : 'verified',
				// brackets are encoded differently
				$this->before_shortcodes ? 'before_shortcodes' : '',
				// the contact's next email can't use a link or data that's from this one
				in_array( $code, $this->event_independent_codes(), true ) ? '' : $this->get_event_scope(),
				md5serialize( $parts ),
				cache_get_last_changed( 'groundhogg/replacements' )
			] );

			$cache_value = wp_cache_get( $cache_key, 'groundhogg/replacements', false, $found );

			if ( $found ) {
				return $cache_value;
			}

			// An unverified ambient session — an existing contact matched by a submitted email
			// that was never independently proven — may only ever see data it has itself
			// submitted, never the real contact record. 'form_submission' scopes its own query
			// internally (see replacement_form_submission()) and always runs normally, as does
			// anything in contact_independent_codes() (nothing contact-specific to protect there
			// in the first place) or low_sensitivity_codes() (real per-contact data, but judged
			// low-risk enough to allow); a small set of core-profile-shaped codes have a safe,
			// submission-scoped fallback; anything else is withheld outright rather than calling
			// the real callback at all.
			if ( $this->unverified_ambient_context
			     && ! in_array( $code, $this->self_scoping_codes(), true )
			     && ! in_array( $code, $this->contact_independent_codes(), true )
			     && ! in_array( $code, $this->low_sensitivity_codes(), true ) ) {

				$scopable = $this->submission_scopable_codes();

				if ( ! isset( $scopable[ $code ] ) ) {
					return $default;
				}

				// meta/andList/orList/ol/ul's own lookup key is their $arg (the custom field
				// name), not the map's placeholder value for them — see submission_scopable_codes().
				$meta_like  = [ 'meta', 'andList', 'orList', 'ol', 'ul' ];
				$lookup_key = in_array( $code, $meta_like, true ) ? $arg : $scopable[ $code ];
				$text       = $this->get_unverified_submission_value( $lookup_key );

				if ( empty( $text ) ) {
					$text = $default;
				}

				$text = $this->escape_merge_tags( $text );
				$text = $this->escape_shortcodes( $text );

				wp_cache_set( $cache_key, $text, 'groundhogg/replacements' );

				return $text;
			}

			$callback = $this->context_is_html() ? $html_callback : $plain_callback;

			if ( $arg ) {
				$text = call_user_func( $callback, $arg, $this->contact_id, $code );
			} else {
				$text = call_user_func( $callback, $this->contact_id, $code );
			}

			if ( empty( $text ) ) {
				$text = $default;
			}

			// Did we already do this code during the current process?
			// if we didn't it'll get added to the stack within Replacements::did_code().
			if ( $this->did_code( $cache_key ) ) {
				return '';
			}

			// A replacement's return value is data, not a template, by default: it must not be
			// picked up as a tag by the next pass (this is what stops e.g. a note or form answer
			// containing "{user.user_pass}" from being expanded when it's displayed back). Only
			// codes explicitly registered with 'nested' => true get to recurse — deliberately a
			// short, curated list (post content, signatures, the confirmation link text), and
			// deliberately excluding custom fields ({meta.x}/bare shorthand), since those are
			// also exactly what public-facing forms write to; see Replacements::add().
			if ( ! empty( $this->replacement_codes[ $code ]['nested'] ) ) {
				$text = $this->tackle_replacements( $text );
			} else {
				$text = $this->escape_merge_tags( $text );
				$text = $this->escape_shortcodes( $text );
			}

			/**
			 * Filter the return value of a given replacement code
			 *
			 * @param string $text the return value of the replacement code
			 */
			$value = apply_filters( "groundhogg/replacements/{$code}", $text );

			wp_cache_set( $cache_key, $value, 'groundhogg/replacements' );

			$this->remove_code_to_stack( $cache_key );

			return $value;
		}

		// Try to access contact fields directly
		$field     = str_starts_with( $code, '_' ) ? substr( $code, 1 ) : $code;
		$cache_key = implode( ':', [
			// values are escaped for the context
			$this->get_context(),
			$this->contact_id ?: 'anon',
			// See the identical note in the registered-code branch above: verified and
			// unverified renders must never share a cache entry.
			$this->unverified_ambient_context ? 'unverified' : 'verified',
			$this->before_shortcodes ? 'before_shortcodes' : '',
			md5serialize( $field, $default ),
			cache_get_last_changed( 'groundhogg/replacements' )
		] );

		$cache_value = wp_cache_get( $cache_key, 'groundhogg/replacements', false, $found );

		if ( $found ) {
			return $cache_value;
		}

		// Same data as {meta.<field>} (a custom field, by bare-name shorthand), so it gets the
		// same unverified-ambient treatment: only what this session has itself submitted.
		if ( $this->unverified_ambient_context ) {

			$text = $this->get_unverified_submission_value( $field );

			if ( empty( $text ) ) {
				$text = $default;
			}

			$text = $this->escape_merge_tags( $text );
			$text = $this->escape_shortcodes( $text );

			wp_cache_set( $cache_key, $text, 'groundhogg/replacements' );

			return $text;
		}

		if ( $property = Properties::instance()->get_field( $field ) ) {
			$text = display_custom_field( $property, $this->current_contact, false );
		} else if ( $field === 'ID' ) {
			$text = $this->get_current_contact()->get_id();
		} else if ( $field === '' || property_exists( $this->get_current_contact(), $field ) ) {
			// Never read the contact's own properties by name. They're internal, and some are objects,
			// like $owner, a WP_User with the owner's password hash.
			$text = '';
		} else {
			$text = $this->get_current_contact()->get_meta( $field );
		}

		if ( is_object( $text ) ) {
			$text = '';
		} else if ( is_array( $text ) ) {
			$text = wp_json_encode( $text );
		}

		if ( ! $text ) {
			$text = $default;
		}


		// Did we already do this code during the current process?
		// if we didn't it'll get added to the stack within Replacements::did_code().
		if ( $this->did_code( $cache_key ) ) {
			return '';
		}

		// This is the bare-field-name shorthand for a custom field (same data as {meta.<field>}),
		// so it's treated the same way: escaped by default, same as the 'meta' code.
		$text = $this->escape_merge_tags( $text );
		$text = $this->escape_shortcodes( $text );

		wp_cache_set( $cache_key, $text, 'groundhogg/replacements' );

		$this->remove_code_to_stack( $cache_key );

		return $text;
	}

	/**
	 * Invalidate the replacements cache by setting the last changed
	 * - when contact is updated
	 *
	 * @return void
	 */
	public function invalidate_replacements_cache() {
		cache_set_last_changed( 'groundhogg/replacements' );
	}

	public function replacements_in_footer() {
		?>
        <div id="footer-replacement-codes" class="hidden">
			<?php $this->get_table(); ?>
        </div>
		<?php
	}

	public function get_table() {

		foreach ( $this->replacement_code_groups as $group => $name ):

			$codes = array_filter( $this->get_replacements(), function ( $code ) use ( $group ) {
				return $code['group'] === $group;
			} );

			?>
            <h3 class="replacements-group"><?php echo esc_html( $name ) ?></h3>
            <table class="wp-list-table widefat fixed striped replacements-table">
                <thead>
                <tr>
                    <th><?php esc_html_e( 'Name', 'groundhogg' ); ?></th>
                    <th><?php esc_html_e( 'Code', 'groundhogg' ); ?></th>
                    <th><?php esc_html_e( 'Description', 'groundhogg' ); ?></th>
                </tr>
                </thead>
                <tbody>

				<?php foreach ( $codes as $code => $replacement ):

					if ( $replacement['hidden'] ) {
						continue;
					}

					?>
                    <tr>
                        <td><?php echo esc_html( get_array_var( $replacement, 'name' ) ); ?></td>
                        <td>
                            <input class="replacement-selector code"
                                   type="text"
                                   style="border: none;outline: none;background: transparent;width: 100%;"
                                   onfocus="this.select();"
                                   value="<?php echo esc_attr( get_array_var( $replacement, 'insert', '{' . $code . '}' ) ) ?>"
                                   readonly>
                        </td>
                        <td>
                            <span class="description"><?php echo esc_html( $replacement['description'] ); ?></span>
                        </td>
                    </tr>
				<?php endforeach; ?>
                </tbody>
            </table>
		<?php
		endforeach;
	}

	public function show_replacements_button( $short = false ) {

		wp_enqueue_script( 'groundhogg-admin-replacements' );

        if ( ! flagged( 'replacements_table_added_to_footer' ) ){
            add_action( 'admin_footer', [ $this, 'replacements_in_footer' ] );
            flagged( 'replacements_table_added_to_footer', true );
        }

		html( html()->modal_link( array(
			'title'              => esc_html__( 'Replacements', 'groundhogg' ),
			'text'               => $short
				? '<span style="vertical-align: middle" class="dashicons dashicons-admin-users"></span>'
				: '<span style="vertical-align: middle" class="dashicons dashicons-admin-users"></span>&nbsp;' . esc_html_x( 'Insert Replacement', 'replacement', 'groundhogg' ),
			'footer_button_text' => esc_html__( 'Insert', 'groundhogg' ),
			'id'                 => 'replacements',
			'class'              => 'button button-secondary no-padding replacements replacements-button',
			'source'             => 'footer-replacement-codes',
			'height'             => 900,
			'width'              => 700,
		) ) );

	}

	public function show_replacements_dropdown( $echo = true ) {
		wp_enqueue_script( 'groundhogg-admin-replacements' );

		$options = [];

		/**
		 * Build the categorized replacements list.
		 */
		foreach ( $this->replacement_code_groups as $group => $name ) {
			$options[ $name ] = array_map_with_keys( array_map_keys( array_filter( $this->replacement_codes, function ( $atts ) use ( $group ) {
				return $atts['group'] === $group && ! $atts['hidden'];
			} ), function ( $code, $atts ) {
				return get_array_var( $atts, 'insert', '{' . $code . '}' );
			} ), function ( $atts, $code ) {
				return $atts['name'];
			} );
		}

		$return = html()->e( 'div', [
			'class' => 'replacements-dropdown-wrap'
		], [
			'<span style="vertical-align: middle" class="dashicons dashicons-admin-users"></span>',
			html()->dropdown( [
				'option_none' => _x( 'Insert Replacement', 'replacement', 'groundhogg' ),
				'name'        => 'replacement_code',
				'id'          => 'replacement-code',
				'class'       => 'replacement-code-dropdown',
				'options'     => $options
			] )
		] );

		if ( $echo ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
			echo $return;

			return true;
		}

		return $return;
	}

	function replacement_birthday() {

		$birthday = $this->get_current_contact()->get_meta( 'birthday' );

		if ( ! $birthday ) {
			return '';
		}

		try {
			$birthday = new DateTimeHelper( $birthday );
		} catch ( \Exception $exception ) {
			return '';
		}

		return $birthday->ymd();
	}

	/**
	 * The upcoming birthday of the contact
	 *
	 * @return string
	 */
	function replacement_upcoming_birthday() {

		$birthday = $this->get_current_contact()->get_meta( 'birthday' );

		if ( ! $birthday ) {
			return '';
		}

		try {
			$birthday = new DateTimeHelper( $birthday );
		} catch ( \Exception $exception ) {
			return '';
		}

		$birthday->setToCurrentYear();

		if ( $birthday->isPast() ) {
			$birthday->modify( '+1 year' );
		}

		return $birthday->ymd();
	}


	/**
	 * The contact's website
	 *
	 * @return string
	 */
	function replacement_website() {

		$contact = $this->get_current_contact();

		if ( is_free_email_provider( $contact->get_email() ) ) {
			return '';
		}

		return 'https://' . get_email_address_hostname( $this->get_current_contact()->get_email() );
	}

	/**
	 * Generic handler function for arbitrary meta data
	 *
	 * @param string   $arg               generally the meta key and other specific formatting
	 * @param callable $get_meta_callback a callback function to retrieve the value from the root key
	 *
	 * @return mixed
	 */
	public static function handle_meta_replacement( $arg, callable $get_meta_callback ) {

		if ( empty( $arg ) ) {
			return '';
		}

		$parts  = explode( '|', $arg );
		$format = get_array_var( $parts, 1 );

		// support for serialized objects
		$nested_keys = explode( '.', get_array_var( $parts, 0 ) );
		$root_key    = array_shift( $nested_keys );

		$value = call_user_func( $get_meta_callback, $root_key );

		while ( ! empty( $nested_keys ) && is_iterable( $value ) ) {
			$key   = array_shift( $nested_keys );
			$value = $value[ $key ] ?? '';
		}

		switch ( $format ) {
			default:
				return print_r( $value, true );
			case 'csv':
				return is_array( $value ) ? implode( ', ', $value ) : print_r( $value, true );
			case 'ol':
			case 'ul':
				return html()->e( $format, [], array_map( function ( $item ) {
					return html()->e( 'li', [], $item );
				}, is_array( $value ) ? $value : array_map( 'trim', explode( ',', $value ) ) ) );
			case 'andList':
				return is_array( $value ) ? andList( $value ) : $value;
			case 'orList':
				return is_array( $value ) ? orList( $value ) : $value;
		}
	}

	/**
	 * Return the contact meta
	 *
	 * usage is {meta.meta_key}
	 * or for serialized date you can do {meta.some_array.key}
	 *
	 * Additionally add a format function like {meta.some_array|ol}
	 *
	 * @param $contact_id int
	 * @param $arg        string the meta key
	 *
	 * @return mixed|string
	 */
	function replacement_meta( $arg, $contact_id ) {
		return self::handle_meta_replacement( $arg, [ $this->get_current_contact(), 'get_meta' ] );
	}

	/**
	 * Return the profile_picture
	 *
	 * @param $contact_id int
	 * @param $arg        string the meta key
	 *
	 * @return mixed|string
	 */
	function replacement_profile_picture( $arg, $contact_id ) {

		$size = absint( $arg );

		if ( empty( $contact_id ) ) {
			$size = 300;
		}

		$size = min( $size, 1000 );
		$size = max( $size, 20 );

		return $this->get_current_contact()->get_profile_picture( $size );
	}

	/**
	 * The pretty name of the optin status
	 *
	 * @param $contact_id
	 *
	 * @return string
	 */
	function replacement_optin_status( $contact_id ) {
		return Preferences::get_preference_pretty_name( $this->get_current_contact()->get_optin_status() );
	}

	/**
	 * Returns comma separated tags
	 *
	 * @param $contact_id
	 *
	 * @return string
	 */
	function tag_names( $contact_id ) {

		$tag_ids = $this->get_current_contact()->get_tags();
		$tags    = array_map( [ $this, 'get_contact_tag_names' ], $tag_ids );

		// Not registered as 'nested', so do_replacement() escapes this return value by default.
		return implode( ',', $tags );
	}

	/**
	 * Returns tag name of the contact
	 *
	 * @param $tag_id
	 *
	 * @return string
	 */
	function get_contact_tag_names( $tag_id ) {
		$tag = new Tag( $tag_id );

		return $tag->get_name();
	}

	/**
	 * Determine whether a WP_User property or usermeta key is permitted in {user.<key>} /
	 * {owner.<attr>} output.
	 *
	 * This used to be a deny list, which is fundamentally unsound for a generic "read any key"
	 * accessor: it only ever blocks key NAMES someone thought to list. It missed 'data' — WP_User's
	 * own public $data property, the raw wp_users row as a stdClass — which isn't sensitive-sounding
	 * by name but hands back user_pass/user_activation_key wholesale (and gets print_r()'d into the
	 * output by handle_meta_replacement(), disclosing them). An allow list of specific, known-safe
	 * fields is the only version of this that's actually safe by construction: anything not
	 * explicitly named here is withheld, whatever it turns out to contain.
	 *
	 * @param string $key
	 *
	 * @return bool
	 */
	protected function is_allowed_user_key( $key ) {

		$allowed_keys = apply_filters( 'groundhogg/replacements/user/allowed_keys', [
			'ID',
			'user_login',
			'user_nicename',
			'user_email',
			'user_url',
			'user_registered',
			'display_name',
			'first_name',
			'last_name',
			'nickname',
			'description',
			'locale',
		] );

		return in_array( $key, $allowed_keys, true );
	}

	/**
	 * Return the contact meta
	 *
	 * @param $contact_id int
	 * @param $arg        string the meta key
	 *
	 * @return mixed
	 */
	function replacement_user( $arg, $contact_id ) {
		if ( ! $this->get_current_contact()->get_user_id() ) {
			return '';
		}

		return self::handle_meta_replacement( $arg, function ( $key ) {

			if ( ! $this->is_allowed_user_key( $key ) ) {
				return '';
			}

			$rep = $this->get_current_contact()->get_userdata()->$key;

			// Try to get from meta
			if ( ! $rep ) {
				$rep = get_user_meta( $this->get_current_contact()->get_user_id(), $key, true );
			}

			// Never disclose a whole object/array (e.g. WP_User::$data, the raw wp_users row) —
			// handle_meta_replacement() would print_r() it, dumping every property verbatim.
			if ( is_object( $rep ) || is_array( $rep ) ) {
				return '';
			}

			return $rep;
		} );
	}

	/**
	 * Get something from $_GET
	 *
	 * @param $key
	 *
	 * @return mixed
	 */
	public function replacement_get_params( $key ) {
		return esc_html( get_url_var( $key ) );
	}


	/**
	 * Return back the ID of the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the first name
	 */
	function replacement_id( $contact_id ) {
		return $contact_id;
	}

	/**
	 * Return back the first name ot the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the first name
	 */
	function replacement_first_name( $contact_id ) {
		return $this->get_current_contact()->get_first_name();
	}

	/**
	 * The contacts first initial
	 *
	 * @return false|string
	 */
	function replacement_first_initial() {
		$name = $this->get_current_contact()->get_first_name();
		if ( empty( $name ) ) {
			return '';
		}

		return substr( $name, 0, 1 );
	}

	/**
	 * Return back the last name ot the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the last name
	 */
	function replacement_last_name( $contact_id ) {
		return $this->get_current_contact()->get_last_name();
	}

	/**
	 * The contacts last initial
	 *
	 * @return false|string
	 */
	function replacement_last_initial() {
		$name = $this->get_current_contact()->get_last_name();
		if ( empty( $name ) ) {
			return '';
		}

		return substr( $name, 0, 1 );
	}

	/**
	 * Return back the full name ot the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the last name
	 */
	function replacement_full_name( $contact_id ) {
		return $this->get_current_contact()->get_full_name();
	}

	/**
	 * Return the username of the contact if one exists.
	 *
	 * @param $contact_id int the contact's id
	 *
	 * @return string
	 */
	function replacement_username( $contact_id ) {
		return $this->get_current_contact()->get_userdata() ? $this->get_current_contact()->get_userdata()->user_login : $this->get_current_contact()->get_email();
	}

	/**
	 * Return back the email of the contact.
	 *
	 * @param $contact_id int the contact ID
	 *
	 * @return string the email
	 */
	function replacement_email( $contact_id ) {
		return $this->get_current_contact()->get_email();
	}

	/**
	 * Return back the phone # ot the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the first name
	 */
	function replacement_mobile_phone( $contact_id ) {
		return $this->get_current_contact()->get_mobile_number();
	}

	/**
	 * Return back the phone # ot the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the first name
	 */
	function replacement_phone( $contact_id ) {
		return $this->get_current_contact()->get_phone_number();
	}

	/**
	 * Return back the phone # ext the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the first name
	 */
	function replacement_phone_ext( $contact_id ) {

		$ext = $this->get_current_contact()->get_phone_extension();

		if ( $ext ) {
			return sprintf( "%s ext. %s", $this->current_contact->get_phone_number(), $this->current_contact->get_phone_extension() );
		} else {
			return $this->current_contact->get_phone_number();
		}
	}

	function replacement_line1() {
		return $this->get_current_contact()->get_meta( 'street_address_1' );
	}

	function replacement_line2() {
		return $this->get_current_contact()->get_meta( 'street_address_2' );
	}

	function replacement_city() {
		return $this->get_current_contact()->get_meta( 'city' );
	}

	function replacement_state() {
		return $this->get_current_contact()->get_meta( 'region' );
	}

	function replacement_zip() {
		return $this->get_current_contact()->get_meta( 'postal_zip' );
	}

	function replacement_country_code() {
		return $this->get_current_contact()->get_meta( 'country' );
	}

	/**
	 * Full country name if country is set,
	 * otherwise the empty string
	 *
	 * @return string
	 */
	function replacement_country() {

		$country_code = $this->get_current_contact()->get_meta( 'country' );

		if ( empty( $country_code ) ) {
			return '';
		}

		return utils()->location->get_countries_list( $country_code );
	}

	function replacement_ip_address() {
		return $this->get_current_contact()->get_meta( 'ip_address' );
	}

	function replacement_time_zone() {
		return $this->get_current_contact()->get_meta( 'time_zone' );
	}

	/**
	 * Return back the address of the contact.
	 *
	 * @param $contact_id int the contact_id
	 *
	 * @return string the first name
	 */
	function replacement_address( $contact_id ) {
		$address = implode( ', ', $this->get_current_contact()->get_address() );

		return $address;
	}

	/**
	 * Get the contact notes
	 *
	 * @param $contact_id
	 *
	 * @return mixed
	 */
	function replacement_notes( $contact_id ) {
		$notes = $this->get_current_contact()->get_all_notes();

		$return = "";

		foreach ( $notes as $note ) {
			$return .= sprintf( "\n\n===== %s =====", (new DateTimeHelper($note->timestamp))->i18n() );
			$return .= sprintf( "\n\n%s", $note->content );
		}

		return $return;
	}

	/**
	 * Return back the email address of the contact owner.
	 *
	 * @param $contact_id int the contact ID
	 *
	 * @return string the owner's email
	 */
	function replacement_owner_email( $contact_id ) {
		$user = $this->get_current_contact()->get_ownerdata();

		if ( ! $user ) {
			return get_default_from_email();
		}

		return $user->user_email;
	}

	/**
	 * Return back the first name of the contact owner.
	 *
	 * @param $contact_id int the contact
	 *
	 * @return string the owner's name
	 */
	function replacement_owner_first_name( $contact_id ) {
		$user = $this->get_current_contact()->get_ownerdata();

		if ( ! $user ) {
			// return admin details
			$user = get_primary_owner();

			if ( ! $user ) {
				return '';
			}
		}

		return $user->first_name;
	}

	/**
	 * Return back the first name of the contact owner.
	 *
	 * @param $contact_id int the contact
	 *
	 * @return string the owner's name
	 */
	function replacement_owner_last_name( $contact_id ) {
		$user = $this->get_current_contact()->get_ownerdata();

		if ( ! $user ) {
			//return admin details
			$user = get_primary_owner();

			if ( ! $user ) {
				return '';
			}
		}

		return $user->last_name;
	}

	/**
	 * Return the owner's phone #
	 *
	 * @param $contact_id
	 *
	 * @return mixed|string
	 */
	function replacement_owner_phone( $contact_id ) {
		$user = $this->get_current_contact()->get_ownerdata();

		if ( ! $user || ! $user->phone ) {
			return $this->replacement_business_phone();
		}

		return $user->phone;
	}

	/**
	 * Return the owner's signature
	 *
	 * @param int $user_id
	 * @param int $contact_id
	 *
	 * @return mixed|string
	 */
	function replacement_owner_signature( $user_id = 0, $contact_id = 0 ) {

		$user_id    = absint( $user_id );
		$contact_id = absint( $contact_id );

		// If a specific user ID was passed
		if ( $user_id > 0 && $contact_id > 0 ) {
			$user = get_userdata( $user_id );
		} else {
			// Use contact's actual owner...
			$user = $this->get_current_contact()->get_ownerdata();
		}

		// a contact without an owner, or a user that has been deleted
		if ( ! $user ) {
			return '';
		}

		return wpautop( $user->signature );
	}

	/**
	 * Return the owner's signature
	 *
	 * @param mixed $attr the attribute to fetch...
	 * @param int   $contact_id
	 *
	 * @return mixed|string
	 */
	function replacement_owner( $attr, $contact_id = 0 ) {

		$user = $this->get_current_contact()->get_ownerdata();

		if ( ! $user ) {
			return false;
		}

		// Same unrestricted-property-read risk as {user.<key>} (the owner is still just a
		// WP_User), so route through the same allow-list.
		if ( ! $this->is_allowed_user_key( $attr ) ) {
			return '';
		}

		$rep = $user->$attr;

		if ( is_object( $rep ) || is_array( $rep ) ) {
			return '';
		}

		return $rep;
	}

	/**
	 * Return a confirmation link for the contact
	 * This just gets the Opt-in Page link for now.
	 *
	 * @param $redirect_to string
	 *
	 * @return string the optin link
	 */
	function replacement_confirmation_link( $redirect_to ) {

		$link_text = apply_filters( 'groundhogg/replacements/confirmation_text', Plugin::$instance->settings->get_option( 'confirmation_text', __( 'Confirm your email.', 'groundhogg' ) ) );
		$link_url  = $this->replacement_confirmation_link_raw( $redirect_to );

		return "<a href=\"" . esc_url( $link_url ) . "\" target=\"_blank\">" . $link_text . "</a>";
	}

	/**
	 * Return a confirmation link for the contact
	 * This just gets the Opt-in Page link for now.
	 *
	 * @param $redirect_to string
	 *
	 * @return string the optin link
	 */
	function replacement_confirmation_link_plain_text( $redirect_to ) {

		$link_text = apply_filters( 'groundhogg/replacements/confirmation_text', Plugin::$instance->settings->get_option( 'confirmation_text', __( 'Confirm your email.', 'groundhogg' ) ) );
		$link_url  = $this->replacement_confirmation_link_raw( $redirect_to );

		return sprintf( "[%s](%s)", $link_text, $link_url );
	}

	/**
	 * Return a raw confirmation link for the contact that can be placed in a button.
	 * This just gets the Opt-in Page link for now.
	 *
	 * @param string $redirect_to
	 *
	 * @return string the optin link
	 */
	function replacement_confirmation_link_raw( $redirect_to = '' ) {

		$link_url = confirmation_url( $this->get_current_contact() );

		$redirect_to = is_string( $redirect_to ) ? esc_url_raw( no_and_amp( $redirect_to ) ) : false;

		if ( $redirect_to && is_string( $redirect_to ) ) {
			$link_url = add_query_arg( [
				'redirect_to' => urlencode( $redirect_to )
			], $link_url );
		}

		return $link_url;
	}

	/**
	 * Auto login the user
	 *
	 * @param $redirect_to
	 *
	 * @return string|void
	 */
	function replacement_auto_login_link( $redirect_to ) {

		$link_url    = managed_page_url( 'auto-login' );
		$redirect_to = is_string( $redirect_to ) ? esc_url_raw( no_and_amp( $redirect_to ) ) : false;

		if ( ! $this->get_current_contact()->get_userdata() ) {
			return $redirect_to;
		}

		// A key that signs in as a user is only ever minted while Email::send() is building an email for
		// that same contact, which is also what forces the email to go to the user's own address. Anywhere
		// else (notes, pages, previews, composed emails with other recipients) the key would be readable
		// by whoever can see that content, and composed emails never set the_email() at all.
		$email = the_email();

		if ( is_sending() && $email && is_a_contact( $email->contact ) && $email->contact->get_id() === $this->get_current_contact()->get_id() ) {
			// Temporarily force the email to be sent to the user's email address instead
			$email->contact->email = $email->contact->get_userdata()->user_email;

			$link_url = maybe_permissions_key_url( $link_url, $this->get_current_contact(), 'auto_login', DAY_IN_SECONDS, true );
		}

		if ( $redirect_to && is_string( $redirect_to ) ) {
			$link_url = add_query_arg( [
				'redirect_to' => urlencode( $redirect_to )
			], $link_url );
		}

		return $link_url;
	}

	/**
	 * Merge in the unsubscribe link
	 *
	 * @return string|void
	 */
	function replacement_unsubscribe_link() {
		return unsubscribe_url( $this->get_current_contact() );
	}

	/**
	 * @return string
	 */
	function site_url() {
		return home_url();
	}


	/**
	 * Flag to modify the date replacement to output in the local time of the contact
	 *
	 * @var bool
	 */
	protected $date_display_in_contacts_local_time = false;

	/**
	 * Return a formatted date in local time.
	 *
	 * @param $time_string
	 *
	 * @return string
	 */
	function replacement_date( $time_string ) {

		$parts = preg_split( "/\||;/", $time_string );

		if ( count( $parts ) === 1 ) {
			$format = get_date_time_format();
			$when   = $parts[0];
		} else {
			$format = $parts[0];
			$when   = $parts[1];
		}

		try {
			$dateTime = new \DateTime( $when, wp_timezone() );
		} catch ( \Exception $e ) {

			// Swap the variables
			$temp   = $when;
			$when   = $format;
			$format = $temp;

			try {
				$dateTime = new \DateTime( $when, wp_timezone() );
			} catch ( \Exception $e ) {
				return '';
			}
		}

		if ( $this->date_display_in_contacts_local_time ) {
			$dateTime->setTimezone( $this->get_current_contact()->get_time_zone( false ) );
		}

		return $dateTime->format( $format );
	}

	/**
	 * Return a formatted date in contact's local time.
	 *
	 * @param $time_string
	 *
	 * @return string
	 */
	function replacement_local_date( $time_string ) {
		$this->date_display_in_contacts_local_time = true;
		$date                                      = $this->replacement_date( $time_string );
		$this->date_display_in_contacts_local_time = false;

		return $date;
	}


	/**
	 * Return the business name
	 *
	 * @return string
	 */
	function replacement_business_name() {
		return Plugin::$instance->settings->get_option( 'business_name' );
	}

	/**
	 * Return eh business phone #
	 *
	 * @return string
	 */
	function replacement_business_phone() {
		return Plugin::$instance->settings->get_option( 'phone' );
	}

	/**
	 * Return the business address
	 *
	 * @return array|string
	 */
	function replacement_business_address() {
		$address_keys = [
			'street_address_1',
			'street_address_2',
			'city',
			'region',
			'zip_or_postal',
			'country',
		];

		$address = [];

		foreach ( $address_keys as $key ) {

			$val = Plugin::$instance->settings->get_option( $key );
			if ( ! empty( $val ) ) {
				$address[ $key ] = $val;
			}
		}

		return implode( ', ', $address );
	}

	/**
	 * Get a file download link from a contact record.
	 *
	 * @param $key        string|int the key for the file
	 * @param $contact_id int
	 *
	 * @return string
	 */
	function replacement_files( $key = '', $contact_id = null ) {
		// Backwards compat
		if ( ! $contact_id ) {
			$contact_id = $key;
			$key        = false;
		}

		$files = $this->get_current_contact()->get_files();

		if ( empty( $files ) ) {
			return __( 'No files found.', 'groundhogg' );
		}

		$html = '';

		foreach ( $files as $i => $file ) {
			$html .= '<li><a href="' . esc_url( maybe_permissions_key_url( $file['url'], $this->get_current_contact(), 'download_files' ) ) . '">' . esc_html( $file['name'] ) . '</a></li>';
		}

		return sprintf( '<ul>%s</ul>', $html );
	}

	/**
	 * Get a file download link from a contact record.
	 *
	 * @param $key        string|int the key for the file
	 * @param $contact_id int
	 *
	 * @return string
	 */
	function replacement_files_plain_text( $key = '', $contact_id = null ) {
		// Backwards compat
		if ( ! $contact_id ) {
			$contact_id = $key;
			$key        = false;
		}

		$files = $this->get_current_contact()->get_files();

		if ( empty( $files ) ) {
			return __( 'No files found.', 'groundhogg' );
		}

		$html = [];

		foreach ( $files as $i => $file ) {
			$html[] = sprintf( '- [%s](%s)', esc_html( $file['name'] ), maybe_permissions_key_url( $file['url'], $this->get_current_contact(), 'download_files' ) );
		}

		return implode( PHP_EOL, $html );
	}

	/**
	 * Return a random quote from the movie groundhog day staring bill murray.
	 * Also the movie of which branding is based upon.
	 *
	 * @return mixed
	 */
	function get_random_groundhogday_quote() {
		$quotes = array();

		$quotes[] = "I'm not going to live by their rules anymore!";
		$quotes[] = "When Chekhov saw the long winter, he saw a winter bleak and dark and bereft of hope. Yet we know that winter is just another step in the cycle of life. But standing here among the people of Punxsutawney and basking in the warmth of their hearths and hearts, I couldn't imagine a better fate than a long and lustrous winter.";
		$quotes[] = "Hi, three cheeseburgers, two large fries, two milkshakes, and one large coke.";
		$quotes[] = "It's the same thing every day, Clean up your room, stand up straight, pick up your feet, take it like a man, be nice to your sister, don't mix beer and wine ever, Oh yeah, don't drive on the railroad tracks.";
		$quotes[] = "I'm a god, I'm not the God. I don't think.";
		$quotes[] = "Don't drive angry! Don't drive angry!";
		$quotes[] = "I'm betting he's going to swerve first.";
		$quotes[] = "You want a prediction about the weather? You're asking the wrong Phil. I'm going to give you a prediction about this winter. It's going to be cold, it's going to be dark, and it's going to last you for the rest of your lives!";
		$quotes[] = "We mustn't keep our audience waiting.";
		$quotes[] = "Okay campers, rise and shine, and don't forget your booties cause its cold out there...it's cold out there every day.";
		$quotes[] = "I peg you as a glass half empty kinda guy.";
		$quotes[] = "Well, what if there is no tomorrow? There wasn't one today.";
		$quotes[] = "Did he actually refer to himself as \"the talent\"?";
		$quotes[] = "Did you sleep well Mr. Connors?";

		$quotes = apply_filters( 'add_movie_quotes', $quotes );

		$quote = wp_rand( 0, count( $quotes ) - 1 );

		return $quotes[ $quote ];
	}

	/**
	 * Parse atts for replacement codes
	 *
	 * @param $text
	 *
	 * @return array
	 */
	function parse_atts( $text, $defaults = [] ) {

		if ( is_array( $text ) ) {
			return $text;
		}

		$_atts = shortcode_parse_atts( $text );

		if ( empty( $_atts ) ) {
			return [];
		}

		$atts = $defaults;

		foreach ( $_atts as $key => $value ) {

			// fix flags
			if ( is_numeric( $key ) ) {
				$atts[ $value ] = true;
				continue;
			}

			$atts[ $key ] = $value;
		}

		return wp_parse_args( $atts, $defaults );
	}

	/**
	 * Output a part about a post
	 *
	 * @param string $args
	 * @param string $which
	 *
	 * @return string
	 */
	function single_post( $args, $which = '' ) {

		$props = $this->parse_atts( $args );
		$props = wp_parse_args( $props, [
			'id'             => '',
			'thumbnail_size' => 'large',
		] );

		$props['number'] = 1;
		$query           = $this->create_post_query( $props );

		if ( ! $query->have_posts() ) {
			return '';
		}

		$query->the_post();

		switch ( $which ) {
			default:
			case 'title':
				// post_title is registered 'nested', so do_replacement() does not escape it. Decoding
				// entities turns a Contributor's entity-encoded title (which wp_filter_kses leaves intact)
				// into live markup, so strip tags from the decoded value and re-escape it.
				$content = esc_html( wp_strip_all_tags( html_entity_decode( get_the_title(), ENT_QUOTES ) ) );
				break;
			case 'content':
				$content = get_the_content();

				/**
				 * Filters the post content.
				 *
				 * @since 0.71
				 *
				 * @param string $content Content of the current post.
				 *
				 */
				$content = apply_filters( 'the_content', $content );
				$content = str_replace( ']]>', ']]&gt;', $content );
				break;
			case 'excerpt':

				add_filter( 'excerpt_more', [ $this, 'post_excerpt_ellipses' ] );

				$content = get_the_excerpt();

				remove_filter( 'excerpt_more', [ $this, 'post_excerpt_ellipses' ] );

				break;
			case 'thumbnail':
			case 'featured_image':

				if ( ! has_post_thumbnail() ) {
					return '';
				}

				return html()->e( 'a', [
					'href' => get_the_permalink()
				], get_the_post_thumbnail( null, $props['thumbnail_size'] ) );
			case 'featured_image_url':
			case 'thumbnail_url':

				if ( ! has_post_thumbnail() ) {
					return '';
				}

				$content = get_the_post_thumbnail_url( null, $props['thumbnail_size'] );
				break;
			case 'url':
			case 'link':
				$content = get_the_permalink();
				break;
		}

		$query->reset_postdata();

		return $content;
	}

	/**
	 * Output a title from a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_title( $args, $contact_id = null ) {
		return $this->single_post( $args, 'title' );
	}

	/**
	 * Output the excerpt from a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_excerpt( $args, $contact_id = null ) {
		return $this->single_post( $args, 'excerpt' );
	}

	/**
	 * Output a title from a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_featured_image( $args, $contact_id = null ) {
		return $this->single_post( $args, 'featured_image' );
	}

	/**
	 * Output a title from a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_featured_image_plain_text( $args, $contact_id = null ) {
		return sprintf( '[![%1$s](%2$s)](%3$s)', __( 'Post Featured Image', 'groundhogg' ), $this->single_post( $args, 'featured_image_url' ), $this->single_post( $args, 'url' ) );
	}

	/**
	 * Output a title from a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_featured_image_url( $args, $contact_id = null ) {
		return $this->single_post( $args, 'featured_image_url' );
	}

	/**
	 * Output the content from a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_content( $args, $contact_id = null ) {
		return $this->single_post( $args, 'content' );
	}

	/**
	 * Output a url for a recent post
	 *
	 * @param $args
	 * @param $contact_id
	 *
	 * @return string
	 */
	function post_url( $args, $contact_id = null ) {
		return $this->single_post( $args, 'url' );
	}

	function post_excerpt_ellipses( $more ) {
		return '&hellip;';
	}

	/**
	 * handle posts dynamic block
	 *
	 * @param mixed    $args
	 * @param int|null $contact_id
	 *
	 * @return string
	 */
	public function posts_plain( $args, $contact_id = null ) {

		$props = $this->parse_atts( $args );

		return $this->posts( array_merge( $props, [
			'layout' => 'plain'
		] ), $contact_id );
	}

	/**
	 * Create a post query from the props given
	 *
	 * @param array $props the replacement props
	 *
	 * @return \WP_Query
	 */
	public function create_post_query( $props = [] ) {

		$props = wp_parse_args( $props, [
			'id'         => '',
			'number'     => 5,
			'offset'     => 0,
			'post_type'  => 'post',
			'category'   => '',
			'tag'        => '',
			'orderby'    => 'date',
			'order'      => 'DESC',
            // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_key'   => '',
			// phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value' => '',
			'meta_compare' => '',
			'within'     => '',
			'include'    => [],
			'exclude'    => [],
		] );

		$query_vars = [
			'post_status'    => 'publish',
			'posts_per_page' => $props['number'],
			'offset'         => $props['offset'],
			'post_type'      => $props['post_type'],
			'category'       => $props['category'],
			'tag'            => $props['tag'],
			'orderby'        => $props['orderby'],
			'order'          => $props['order'],
			// phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_key'       => $props['meta_key'],
			// phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'     => $props['meta_value'],
			'meta_compare'   => $props['meta_compare'],
			// picked in the email's language, swapped for their translations in a language version
			'post__in'       => Multilingual::translate_ids( $props['include'], is_string( $props['post_type'] ) ? $props['post_type'] : 'any' ),
			'post__not_in'   => Multilingual::translate_ids( $props['exclude'], is_string( $props['post_type'] ) ? $props['post_type'] : 'any' ),
			'no_found_rows'  => true,
		];

		if ( isset_not_empty( $props, 'within' ) ) {
			$days = absint( $props['within'] );
			if ( $days ) {
				$query_vars['date_query'] = [
					'after' => $days . ' days ago'
				];
			}
		}

		$query_id = $props['id'];

		if ( $query_id ) {

			/**
			 * Filter post query variables
			 *
			 * @param $query   array the query args
			 * @param $contact Contact the current contact
			 */
			$query_vars = apply_filters( "groundhogg/posts/query/{$query_id}", $query_vars, $this->current_contact );
		}

		if ( $query_id ) {

			$filter_query = function ( $query ) use ( $query_id, $query_vars ) {
				/**
				 * Allow for modification of the query
				 */
				do_action_ref_array( "groundhogg/posts/wp_query/{$query_id}", [
					&$query,
					$query_vars,
					$this->current_contact,
				] );
			};

			add_action( 'pre_get_posts', $filter_query );
		}

		// after the posts block's own filter, which sets the picked posts
		add_action( 'pre_get_posts', [ Multilingual::class, 'picked_posts_in_any_language' ], 99 );

		$query = new \WP_Query( $query_vars );

		remove_action( 'pre_get_posts', [ Multilingual::class, 'picked_posts_in_any_language' ], 99 );

		if ( $query_id ) {
			remove_action( 'pre_get_posts', $filter_query );
		}

		return $query;
	}

	/**
	 * Display posts!
	 *
	 * @param mixed    $args
	 * @param int|null $contact_id
	 *
	 * @return string
	 */
	function posts( $args, $contact_id = null ) {

        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- ALL GENERATED, GEEZ

		$props = $this->parse_atts( $args );

		$props = wp_parse_args( $props, [
			'id'                 => '',
			'layout'             => 'ul',
			'featured'           => false,
			'excerpt'            => false,
			'thumbnail'          => true,
			'thumbnail_size'     => 'thumbnail',
			'thumbnail_position' => 'above',
			'columns'            => 2,
			'gap'                => 20,
			'cardStyle'          => [],
			'headingStyle'       => [],
			'excerptStyle'       => [],
		] );

		$query = $this->create_post_query( $props );

		if ( ! $query->have_posts() ) {
			return '';
		}

		/**
		 * Hook to maybe add some filters for the output of the core WP functions
		 *
		 * @param array $props
		 */
		do_action( 'groundhogg/posts/before_render', $props );

		add_filter( 'excerpt_more', [ $this, 'post_excerpt_ellipses' ] );

		// layout is also used as an element name, so only the known layouts get through
		if ( ! in_array( $props['layout'], [ 'ul', 'ol', 'and', 'or', 'plain', 'grid', 'cards', 'h1', 'h2', 'h3', 'h4', 'h5' ], true ) ) {
			$props['layout'] = 'ul';
		}

        // force plain layout if not supported
		if ( $this->context_is_plain() && ! in_array( $props['layout'], [ 'and', 'or', 'plain' ] ) ) {
			$props['layout'] = 'plain';
		}

		switch ( $props['layout'] ) {
            case 'and':
			case 'or':

                $posts = $query->get_posts();

                $callback = $this->context_is_plain()
				    ? fn ( $post ) => sprintf( '- [%s](%s)', html_entity_decode( get_the_title( $post ) ), get_permalink( $post ) )
                    : fn ( $post ) => html()->a( get_permalink( $post ), get_the_title( $post ) );

                $posts   = array_map( $callback, $posts );
				$content = $props['layout'] === 'and' ? andList($posts) : orList($posts);

                break;
			default:
			case 'ul':
			case 'ol':

				$posts = $query->get_posts();

				$content = html()->e( $props['layout'] ?? 'ul', [], array_map( function ( $post ) use ( $props ) {
					return html()->e( 'li', [
						'style' => $props['headingStyle']
					], html()->e( 'a', [
						'href'  => get_permalink( $post ),
						'style' => [ 'color' => 'inherit' ]
					], get_the_title( $post ) ) );
				}, $posts ) );

				break;
			case 'grid':
			case 'cards':

				add_filter( 'post_thumbnail_html', __NAMESPACE__ . '\remove_thumbnail_dimensions' );

				$rows = [];

				$columnTable = sprintf( '<table class="email-columns %s responsive" role="presentation" width="100%%" style="width: 100%%; table-layout: fixed" cellpadding="0" cellspacing="0">', $props['layout'] );
				$columnGap   = sprintf( '<td class="email-columns-cell gap" style="width: %1$dpx;height: %1$dpx;line-height: 1;font-size: %1$dpx;" width="%1$d" height="%1$d">%2$s</td>', $props['gap'], str_repeat( '&nbsp;', 3 ) );

				$thumbnail = function ( $thumbnail_size ) {

					$post_thumbnail_id = get_post_thumbnail_id();
					$alt               = trim( wp_strip_all_tags( get_post_meta( $post_thumbnail_id, '_wp_attachment_image_alt', true ) ) );

					return html()->e( 'img', [
						'src'   => get_the_post_thumbnail_url( null, $thumbnail_size ),
						'alt'   => $alt,
						'class' => 'post-thumbnail ' . $thumbnail_size . ' ',
						'width' => '100%',
						'style' => [
							'vertical-align' => 'bottom'
						]
					] );
				};

				$render_post = function ( $thumbnail_size = 'thumbnail', $width = false ) use ( $props, $thumbnail ) {

					$card_style = wp_parse_args( $props['cardStyle'], [
						'borderStyle'     => 'none',
						'backgroundColor' => '#FFF',
						'padding'         => [ 'top' => 20, 'right' => 20, 'bottom' => 20, 'left' => 20 ]
					] );

					// read the sides explicitly, extract() would let the props overwrite this closure's variables
					$padding = is_array( $card_style['padding'] ) ? $card_style['padding'] : [];
					unset( $card_style['padding'] );

					$content_padding = implode( 'px ', array_map( function ( $side ) use ( $padding ) {
						return absint( $padding[ $side ] ?? 0 );
					}, [ 'top', 'right', 'bottom', 'left' ] ) ) . 'px';

					if ( ! $width ) {
						$width = percentage( $props['columns'], 1 ) . '%';
					}

					return html()->e( 'td', [
						'class' => [
							'email-columns-cell',
							$props['layout'] === 'grid' ? 'post' : 'post-card',
							has_post_thumbnail() ? 'has-thumbnail' : ''
						],
						'width' => $width,
						'style' => array_merge( [
							'width'          => $width,
//							'background-color' => '#FFFFFF',
							'vertical-align' => 'top',
						], $card_style )
					], [
						has_post_thumbnail() && $props['thumbnail'] ? html()->e( 'div', [
							'class' => 'featured-image-wrap'
						], html()->e( 'a', [
							'href' => get_the_permalink(),
						], $thumbnail( $thumbnail_size ) ) ) : '',
						html()->e( 'table', [
							'class'       => 'card-content',
							'cellpadding' => 0,
							'cellspacing' => 0,
						], [
							html()->e( 'tr', [], html()->e( 'td', [
								'style' => [
									'padding' => $props['layout'] === 'cards' ? $content_padding : '20px 0'
								]
							], [
								html()->e( 'h2', [
									'style' => array_merge( [
										'margin-top' => '0'
									], $props['headingStyle'] )
								], html()->e( 'a', [
									'href'  => get_the_permalink(),
									'style' => [ 'color' => 'inherit' ]
								], get_the_title() ) ),
								$props['excerpt'] ? html()->e( 'p', [
									'class' => 'post-excerpt',
									'style' => $props['excerptStyle']
								], get_the_excerpt() ) : ''
							] ) )
						] ),
					] );
				};

				if ( $query->have_posts() ) {

					$rendered_posts = [];

					while ( $query->have_posts() ):

						$query->the_post();

						// First post is featured
						if ( $props['featured'] && empty( $rendered_posts ) ) {
							$rendered_posts[] = $render_post( 'large', '100%' );
						} else {
							$rendered_posts[] = $render_post( absint( $props['columns'] ) === 1 ? 'large' : $props['thumbnail_size'] );
						}


					endwhile;

					if ( $props['featured'] ) {
						$post   = array_shift( $rendered_posts );
						$rows[] = $columnTable;

						$rows[] = html()->e( 'tr', [
							'class' => 'email-columns-row',
						], $post );

						// Only add gap if more posts
						if ( ! empty( $rendered_posts ) ) {
							$rows[] = html()->e( 'tr', [
								'class' => 'email-columns-row',
							], $columnGap );
						}

						$rows[] = '</table>';
					}

					if ( ! empty( $rendered_posts ) ) {

						$rows[] = $columnTable;

						while ( ! empty( $rendered_posts ) ) {

							$posts   = array_splice( $rendered_posts, 0, absint( $props['columns'] ) );
							$columns = implode( $columnGap, $posts );

							$rows[] = html()->e( 'tr', [
								'class' => 'email-columns-row',
							], $columns );

							// Only add gap if more posts
							if ( ! empty( $rendered_posts ) ) {
								$rows[] = html()->e( 'tr', [
									'class' => 'email-columns-row',
								], $columnGap );
							}
						}

						$rows[] = '</table>';
					}
				}

				$content = implode( '', $rows );

				$query->reset_postdata();

				remove_filter( 'post_thumbnail_html', __NAMESPACE__ . '\remove_thumbnail_dimensions' );

				break;

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':

				$tag = $props['layout'];

				$columnGap = sprintf( '<td class="email-columns-cell gap" style="width: %1$dpx;height: %1$dpx" width="%1$d" height="%1$d">%2$s</td>', $props['gap'], '&nbsp;' );

				ob_start();

				?>
                <table class="email-columns posts-table responsive" width="100%" style="width:100%">
					<?php while ( $query->have_posts() ):
						$query->the_post();

						$heading = html()->e( $tag, [
							'style' => $props['headingStyle']
						], html()->e( 'a', [
							'href'  => get_the_permalink(),
							'style' => [ 'color' => 'inherit' ],
						], get_the_title() ) );

						$excerpt = $props['excerpt'] ? html()->e( 'p', [
							'class' => 'post-excerpt',
							'style' => $props['excerptStyle']
						], get_the_excerpt() ) : '';

						$thumbnail_size    = $props['thumbnail_size'];
						$post_thumbnail_id = get_post_thumbnail_id();
						$alt               = trim( wp_strip_all_tags( get_post_meta( $post_thumbnail_id, '_wp_attachment_image_alt', true ) ) );

						$thumbnail = html()->e( 'a', [
							'href' => get_the_permalink()
						], html()->e( 'img', [
							'src'   => get_the_post_thumbnail_url( null, $thumbnail_size ),
							'alt'   => $alt,
							'class' => 'post-thumbnail ' . $thumbnail_size . ' ',
							'style' => [
								'vertical-align' => 'bottom'
							]
						] ) );

						?>
                        <tr class="email-columns-row">
                            <td class="post email-columns-cell post">
                                <table class="email-columns responsive post-table" width="100%" style="width:100%">
                                    <tr class="email-columns-row">
										<?php if ( $props['thumbnail'] && $props['thumbnail_position'] === 'left' ): ?>
                                            <td class="email-columns-cell one-half thumbnail" width="45%"
                                                style="width: 45%">
												<?php
                                                echo $thumbnail ?>
                                            </td>
											<?php echo $columnGap ?>
										<?php endif; ?>
                                        <td class="email-columns-cell post-details">
											<?php if ( $props['thumbnail'] && $props['thumbnail_position'] === 'above' ):
												echo $thumbnail;
											endif;

											echo $heading;

											if ( $props['thumbnail'] && $props['thumbnail_position'] === 'below' ):
												echo $thumbnail;
											endif;

											echo $excerpt
											?>
                                        </td>
										<?php if ( $props['thumbnail'] && $props['thumbnail_position'] === 'right' ): ?>
											<?php echo $columnGap ?>
                                            <td class="email-columns-cell one-half thumbnail" width="45%"
                                                style="width: 45%">
												<?php echo $thumbnail ?>
                                            </td>
										<?php endif; ?>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <tr class="email-columns-row">
							<?php echo $columnGap ?>
                        </tr>
					<?php endwhile; ?>
                </table>
				<?php

				$content = ob_get_clean();

				$query->reset_postdata();

				break;
			case 'plain':
				$posts   = $query->get_posts();
				$content = implode( "\n", array_map( function ( $post ) use ( $props ) {
					return sprintf( '- [%s](%s)', html_entity_decode( get_the_title( $post ) ), get_permalink( $post ) );
				}, $posts ) );

				break;
		}

		/**
		 * Hook to remove filters for the output of the core WP functions
		 *
		 * @param array $props
		 */
		do_action( 'groundhogg/posts/after_render', $props );

		remove_filter( 'excerpt_more', [ $this, 'post_excerpt_ellipses' ] );

		return $content;

		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Output the responses of a form submission in a structured format
	 *
	 * @param $args
	 *
	 * @return string|void
	 */
	public function replacement_form_submission( $args ) {

		$props = $this->parse_atts( $args, [
			'layout' => 'stacked',
			'form'   => '',
			'fields' => 'all',
			'hidden' => false,
			'type'   => 'form',
		] );

		if ( get_event_arg( 'submission_id' ) && empty( $props['form'] ) ) {
			// If there is a submission for the current event
			$submission = new Submission( absint( get_event_arg( 'submission_id' ) ) );
		} else {
			// do a query instead
			$query = new Table_Query( 'submissions' );
			$query->setLimit( 1 )
			      ->setOrderby( [ 'date_created', 'DESC' ] )
			      ->where()
			      ->equals( 'contact_id', $this->get_current_contact()->get_id() )
			      ->equals( 'type', $props['type'] );

			// An unverified ambient session (an existing contact matched by unverified email)
			// may only see submissions it has itself made this session — otherwise "most recent
			// submission for this contact" would leak whatever the real contact told a
			// completely different, legitimate form, to whoever is currently impersonating them.
			if ( $this->unverified_ambient_context ) {

				$submission_ids = tracking()->get_current_session_submission_ids();

				if ( empty( $submission_ids ) ) {
					return '';
				}

				$query->where()->in( 'id', $submission_ids );
			}

			if ( in_array( $props['form'], [ 'last', 'newest', 'recent' ] ) || empty( $props['form'] ) ) {

				// get the most recent form submission

			} else if ( in_array( $props['form'], [ 'first', 'oldest' ] ) ) {

				// get the first form submission
				$query->setOrderby( [ 'date_created', 'ASC' ] );

			} else if ( absint( $props['form'] ) > 0 ) {

				// get the most recent submission for a specific form
				$query->where()->equals( 'form_id', absint( $props['form'] ) );
			}

			$submissions = $query->get_objects();

			if ( empty( $submissions ) ) {
				return '';
			}

			$submission = $submissions[0];
		}

		// Not registered as 'nested', so do_replacement() escapes this return value by default.
		$answers = $submission->get_answers( $props['hidden'] );

		switch ( $props['layout'] ) {
			case 'table':

				return html()->e( 'table', [], array_map( function ( $answer ) {
					return html()->e( 'tr', [], [
						html()->e( 'th', [], $answer['label'] ),
						html()->e( 'td', [], $answer['value'] ),
					] );
				}, $answers ) );

			case 'beside':
				return implode( '', array_map( function ( $answer ) {
					return html()->e( 'p', [], bold_it( $answer['label'] ) . ': ' . $answer['value'] );
				}, $answers ) );
			case 'stacked':
			case 'below':
				return implode( '', array_map( function ( $answer ) {
					return html()->e( 'p', [], bold_it( $answer['label'] ) . '<br/>' . $answer['value'] );
				}, $answers ) );
			default:
			case 'normal':

				return implode( '', array_map( function ( $answer ) {

					return implode( '', [
						html()->e( 'p', [], bold_it( $answer['label'] ) ),
						html()->e( 'p', [], $answer['value'] )
					] );

				}, $answers ) );
		}
	}

	/**
	 * Show a view in browser link
	 *
	 * @return false|string
	 */
	public function view_in_browser_link() {

		$email = the_email();

		if ( ! $email || ! $email->exists() ) {
			return false;
		}

		return $email->browser_view_link();
	}

	/**
	 * Format a custom field as a grammatically correct list containing And
	 *
	 * @return false|string
	 */
	public function replacement_andList( $arg, $contact_id ) {
		return $this->replacement_meta( "$arg|andList", $contact_id );
	}


	/**
	 * Format a custom field as a grammatically correct list containing Or
	 *
	 * @return false|string
	 */
	public function replacement_orList( $arg, $contact_id ) {
		return $this->replacement_meta( "$arg|orList", $contact_id );
	}

	/**
	 * Format a custom field as an ordered list <ol>
	 *
	 * @return false|string
	 */
	public function replacement_ol( $arg, $contact_id ) {
		return $this->replacement_meta( "$arg|ol", $contact_id );
	}

	/**
	 * Format a custom field as an unordered list <ul>
	 *
	 * @return false|string
	 */
	public function replacement_ul( $arg, $contact_id ) {
		return $this->replacement_meta( "$arg|ul", $contact_id );
	}

	/**
	 * Substring format of inner replacement code
	 *
	 * @param $arg
	 *
	 * @return false|string
	 */
	public function replacement_substring( $arg ) {
		$args = split_last( $arg, ',', 2 );

		if ( empty( $args[0] ) ) {
			return '';
		}

		$string = $args[0];
		$start  = $args[1] ?? 0;
		$end    = $args[2] ?? strlen( $string );

		return substr( $string, $start, $end );
	}

	/**
     * Get the replacement for the current email
     *
	 * @throws \Exception
	 *
	 * @param $key
	 *
	 * @return bool|mixed|string
	 */
    public function replacement_this_email( $key = '' ) {

        if ( empty( $key ) || ! is_string( $key ) ) {
            return '';
        }

        $email = the_email();
        if ( ! $email || ! $email->exists() ) {
            return '';
        }

        $replacements = $email->get_meta( 'replacements' );
        return get_array_var( $replacements, $key, '' );
    }

	/**
	 * Get the replacement for the current email
	 *
	 * @throws \Exception
	 *
	 * @param $key
	 *
	 * @return bool|mixed|string
	 */
	public function replacement_this_flow( $key = '' ) {

		if ( empty( $key ) || ! is_string( $key ) ) {
			return '';
		}

		$flow = the_funnel();

		if ( ! $flow || ! $flow->exists() ) {
			return '';
		}

		$replacements = $flow->get_meta( 'replacements' );
		return get_array_var( $replacements, $key, '' );
	}

	/**
     * Accepts text and adds that text to the current redactor
     *
	 * @param $text
	 *
	 * @return string
	 */
	public function replacement_redact( $text = '') {

        if ( ! is_string( $text ) ){
            return '';
        }

        add_redaction( $text );

        return $text;
    }

    public function replacement_urlencode( $text = '') {
	    if ( ! is_string( $text ) ) {
		    return '';
	    }

        return urlencode( $text );
    }

	public function replacement_html_context( $text = '') {
		if ( ! is_string( $text ) ) {
			return '';
		}

        if ( $this->context_is_html() ){
            return $text;
        }

		return '';
	}

	public function replacement_plain_context( $text = '') {
		if ( ! is_string( $text ) ) {
			return '';
		}

		if ( $this->context_is_plain() ){
			return $text;
		}

		return '';
	}

	/**
	 * We don't want this to be serialized
	 *
	 * @return mixed
	 */
	#[\ReturnTypeWillChange]
	public function jsonSerialize() {
		return false;
	}
}
