<?php

namespace Groundhogg\Admin\Contacts;

use Groundhogg\Admin\Admin_Page;
use Groundhogg\Admin\Contacts\Tables\Contact_Table_Columns;
use Groundhogg\AI\AI;
use Groundhogg\AI\Jobs\Contact_Summary;
use Groundhogg\Contact;
use Groundhogg\DB\Query\Filters;
use Groundhogg\Pii;
use Groundhogg\Plugin;
use Groundhogg\Preferences;
use Groundhogg\Properties;
use Groundhogg\Saved_Searches;
use WP_Error;
use function Groundhogg\admin_page_url;
use function Groundhogg\base64_json_decode;
use function Groundhogg\contact_and_user_match;
use function Groundhogg\dashicon;
use function Groundhogg\enqueue_filter_assets;
use function Groundhogg\get_array_var;
use function Groundhogg\get_contactdata;
use function Groundhogg\get_db;
use function Groundhogg\get_default_contact_tab;
use function Groundhogg\get_filters_from_old_query_vars;
use function Groundhogg\get_post_var;
use function Groundhogg\get_request_query;
use function Groundhogg\get_request_var;
use function Groundhogg\get_sanitized_FILE;
use function Groundhogg\get_unsub_reasons;
use function Groundhogg\get_url_var;
use function Groundhogg\set_request_var;
use function Groundhogg\utils;
use function Groundhogg\verify_admin_ajax_nonce;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page gh_contacts
 *
 * This class registers the page with the admin menu, contains the private scripts to add contacts,
 * delete contacts, and manage contacts in the admin area
 *
 * There are several hooks you can use to add your own functionality to manage a contact in the default admin view.
 * The most relevant will likely be the following...
 *
 * add_action( 'wpgh_admin_update_contact_after', 'my_save_function' ); ($id)
 *
 * When saving custom information or doing something else. Runs after the admin saves a contact via the admin screen.
 *
 * @since       File available since Release 0.1
 * @subpackage  Admin/Contacts
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Admin
 */
class Contacts_Page extends Admin_Page {

	protected function add_additional_actions() {
		if ( $this->get_current_action() === 'view' ) {
			new Contact_Table_Columns();
		}

		if ( $this->get_current_action() === 'edit' ) {
			new Info_Cards();
		}
	}

	protected function add_ajax_actions() {

		new Contact_Table_Columns();
		new Info_Cards();

		add_action( 'wp_ajax_groundhogg_contact_upload_file', [ $this, 'ajax_upload_file' ] );
		add_action( 'wp_ajax_groundhogg_edit_contact', [ $this, 'ajax_edit_contact' ] );
		add_action( 'wp_ajax_groundhogg_contact_table_row', [ $this, 'ajax_contact_table_row' ] );
	}

	/**
	 * Get the page slug
	 *
	 * @return string
	 */
	public function get_slug() {
		return 'gh_contacts';
	}

	/**
	 * Get the menu name
	 *
	 * @return string
	 */
	public function get_name() {
		return esc_html_x( 'Contacts', 'page_title', 'groundhogg' );
	}

	/**
	 * The required minimum capability required to load the page
	 *
	 * @return string
	 */
	public function get_cap() {
		return 'view_contacts';

	}

	public function get_priority() {
		return 10;
	}

	/**
	 * Get the item type for this page
	 *
	 * @return mixed
	 */
	public function get_item_type() {
		return 'contact';
	}

	/**
	 * Get the scripts in there
	 */
	public function scripts() {

		$filter_query = [
			'filters'         => [],
			'exclude_filters' => []
		];

		if ( $filters = get_url_var( 'filters' ) ) {
			$filter_query['filters'] = is_string( $filters ) ? ( base64_json_decode( $filters ) ?: [] ) : $filters;
		}

		if ( $exclude_filters = get_url_var( 'exclude_filters', [] ) ) {
			$filter_query['exclude_filters'] = is_string( $exclude_filters ) ? ( base64_json_decode( $exclude_filters ) ?: [] ) : $exclude_filters;
		}

		if ( $saved_search = get_url_var( 'saved_search' ) ) {

			$saved_search = Saved_Searches::instance()->get( $saved_search );
			$query        = get_array_var( $saved_search, 'query', [] );

			// If the search does not have filters we need to migrate it, legacy search
			if ( ! isset( $query['filters'] ) && ! isset( $query['exclude_filters'] ) ) {
				$query = [
					'filters' => get_filters_from_old_query_vars( $query )
				];
			}

			if ( isset( $query['filters'] ) ) {
				$filter_query['filters'] = $query['filters'];
			}

			if ( isset( $query['exclude_filters'] ) ) {
				$filter_query['exclude_filters'] = $query['exclude_filters'];
			}
		}

		if ( empty( $filter_query['filters'] ) && empty( $filter_query['exclude_filters'] ) ) {
			$filter_query['filters'] = get_filters_from_old_query_vars( get_request_query() );
		}

		$filter_query['filters']         = Filters::sanitize( $filter_query['filters'] );
		$filter_query['exclude_filters'] = Filters::sanitize( $filter_query['exclude_filters'] );
		$search_query                    = get_request_query();

		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_style( 'groundhogg-admin-element' );
		wp_enqueue_script( 'groundhogg-admin-components' );

		switch ( $this->get_current_action() ) {
			default:
			case 'bulk_edit':

				enqueue_filter_assets();

				wp_enqueue_script( 'groundhogg-admin-bulk-edit-contacts' );

				unset( $search_query['number'] );

				wp_localize_script( 'groundhogg-admin-bulk-edit-contacts', 'BulkEdit', [
					'meta_exclusions'              => $this->get_meta_key_exclusions(),
					'gh_contact_custom_properties' => Properties::instance()->get_all(),
					'query'                        => $search_query,
					'filter_query'                 => $filter_query,
					'countries'                    => utils()->location->get_countries_list(),
					'time_zones'                   => utils()->location->get_time_zones(),
					'language_dropdown'            => wp_dropdown_languages( [
						'id'                          => 'locale',
						'name'                        => 'locale',
						'selected'                    => '',
						'echo'                        => false,
						'show_available_translations' => true,
						'show_option_site_default'    => false,
						'show_option_en_us'           => true,
						'explicit_option_en_us'       => true,
					] )
				] );

				break;
			case 'edit':
				wp_enqueue_editor();
				wp_enqueue_media();

				$contact = get_contactdata( get_url_var( 'contact' ) );

				if ( ! $contact ) {
                    /* translators: %d: the contact ID */
					$this->add_notice( new WP_Error( 'error', sprintf( esc_html__( 'Contact with ID %d does not exist' , 'groundhogg' ), get_url_var( 'contact' ) ) ) );
					?>
                    <script>window.open(<?php echo wp_json_encode( admin_page_url( 'gh_contacts' ) ); ?>, '_self')</script>
					<?php
					die();
				}

				wp_enqueue_style( 'groundhogg-admin-contact-editor' );
				wp_enqueue_style( 'groundhogg-admin-contact-info-cards' );
				wp_enqueue_style( 'buttons' );
				wp_enqueue_style( 'media-views' );
				wp_enqueue_script( 'postbox' );
				wp_enqueue_script( 'groundhogg-admin-contact-editor' );
				wp_enqueue_script( 'groundhogg-admin-contact-info-cards' );

				// the summarize button, when the site's AI can do it, see Groundhogg\AI\Jobs\Contact_Summary
				if ( AI::is_supported() ) {
					wp_enqueue_script( 'groundhogg-ai' );
				}

				wp_localize_script( 'groundhogg-admin-contact-editor', 'ContactEditor', [
					'contact_id'                   => $contact->get_id(),
					'aiSummary'                    => Contact_Summary::get_saved( $contact ),
					'contact'                      => $contact,
					'default_tab'                  => get_default_contact_tab(),
					'meta_exclusions'              => $this->get_meta_key_exclusions(),
					'gh_contact_custom_properties' => Properties::instance()->get_all(),
					'reserved_field_names'         => Properties::reserved_names(),
					'marketable'                   => $contact->is_marketable(),
					'unsubReasons'                 => get_unsub_reasons(),
					'i18n'                         => [
						'marketable_reason' => esc_html( Plugin::instance()->preferences->get_optin_status_text( $contact ) )
					],
				] );

				do_action( 'groundhogg/admin/contacts/edit/scripts' );

				break;
			case 'view':

				wp_enqueue_style( 'groundhogg-admin-contact-inline' );
				enqueue_filter_assets();

				// Advanced Search
				wp_enqueue_script( 'groundhogg-admin-contact-search' );
				wp_localize_script( 'groundhogg-admin-contact-search', 'ContactSearch', [
					'url'           => admin_page_url( 'gh_contacts' ),
					'query'         => $search_query,
					'filter_query'  => $filter_query,
					'currentSearch' => $saved_search,
					'searches'      => array_values( Saved_Searches::instance()->get_all() ),
					'presets'       => Contact_Table_Columns::get_presets()
				] );
				break;
		}
	}

	public function admin_title( $admin_title, $title ) {

		switch ( $this->get_current_action() ) {
			case 'add':
				$admin_title = sprintf( "%s &lsaquo; %s", esc_html__( 'Add' , 'groundhogg' ), $admin_title );
				break;
			case 'edit':
				$contact_id = get_request_var( 'contact' );
				$contact    = get_contactdata( absint( $contact_id ) );

				if ( $contact ) {
					$admin_title = sprintf( "%s &lsaquo; %s &lsaquo; %s", esc_html( Pii::contact_name( $contact ) ), esc_html__( 'Edit' , 'groundhogg' ), $admin_title );
				}

				break;
		}

		return $admin_title;
	}

	/* help bar */

	public function help() {

	}

	/**
	 * Get the screen title
	 */
	public function get_title() {
		switch ( $this->get_current_action() ) {
			case 'add':
				return _x( 'Add Contact', 'page_title', 'groundhogg' );
			case 'edit':
				$contacts = $this->get_items();
				$contact  = get_contactdata( array_shift( $contacts ) ); //todo check
				if ( $contact ) {
					/* translators: 1: contact's full name */
					return sprintf( _x( 'Editing %s', 'page_title', 'groundhogg' ), Pii::contact_name( $contact ) );
				} else {
					return _x( 'Oops!', 'page_title', 'groundhogg' );
				}
			case 'form':

                // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( key_exists( 'contact', $_GET ) ) {
					$contacts = $this->get_items();
					$contact  = get_contactdata( array_shift( $contacts ) ); // todo check

                    /* translators: %s: contact's full name */
					return sprintf( _x( 'Submit Form For %s', 'page_title', 'groundhogg' ), Pii::contact_name( $contact ) );
				} else {
					return _x( 'Submit Form', 'page_title', 'groundhogg' );
				}
			case 'bulk_edit':
				return esc_html__( 'Bulk Edit Contacts', 'groundhogg' );
			case 'view':
			default:
				return _x( 'Contacts', 'page_title', 'groundhogg' );
		}
	}

	protected function get_title_actions() {

		if ( $this->get_current_action() == 'bulk_edit' ) {
			return [];
		}

		$actions = [];

		if ( current_user_can( 'add_contacts' ) ) {
			$actions[] = [
				'link'   => $this->admin_url( [ 'action' => 'add' ] ),
				'action' => dashicon( 'plus-alt2' ) . esc_html__( 'Add New', 'groundhogg' ),
				'target' => '_self',
				'id'     => 'quick-add',
			];
		}

		if ( current_user_can( 'import_contacts' ) ) {
			$actions[] = [
				'link'   => admin_page_url( 'gh_tools', [ 'tab' => 'import', 'action' => 'add' ] ),
				'action' => dashicon( 'upload' ) . esc_html__( 'Import', 'groundhogg' ),
				'target' => '_self',
				'id'     => 'import_contacts'
			];
		}

		return $actions;
	}

	/**
	 * Create a contact via the admin area
	 */
	public function process_add() {
		if ( ! current_user_can( 'add_contacts' ) ) {
			$this->wp_die_no_access();
		}

		do_action( 'groundhogg/admin/contacts/add/before' );

        // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$_POST = wp_unslash( $_POST );

		if ( ! get_request_var( 'email' ) ) {
			return new WP_Error( 'no_email', esc_html__( "Please enter a valid email address.", 'groundhogg' ) );
		}

		$args['first_name'] = sanitize_text_field( get_post_var( 'first_name' ) );
		$args['last_name']  = sanitize_text_field( get_post_var( 'last_name' ) );
		$args['owner_id']   = absint( get_post_var( 'owner_id', get_current_user_id() ) );

		$email = sanitize_email( get_post_var( 'email' ) );

		if ( ! get_db( 'contacts' )->exists( $email ) ) {
			$args['email'] = $email;
		} else if ( Pii::is_restricted() ) {
			// saying the address is taken would confirm it's on the list
			return new WP_Error( 'email_exists', esc_html__( 'A contact could not be created with this email address.', 'groundhogg' ) );
		} else {
            /* translators: %s: a contact's email address */
			return new WP_Error( 'email_exists', sprintf( _x( 'Sorry, the email %s already belongs to another contact.', 'page_title', 'groundhogg' ), esc_html( $email ) ) );
		}

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', esc_html__( "Please enter a valid email address.", 'groundhogg' ) );
		}

		$contact = new Contact( $args );

		if ( ! $contact->exists() ) {
			return new WP_Error( 'db_error', esc_html__( 'Could not add contact.', 'groundhogg' ) );
		}

		$contact->update_meta( 'mobile_phone', sanitize_text_field( get_post_var( 'mobile_phone' ) ) );
		$contact->update_meta( 'primary_phone', sanitize_text_field( get_post_var( 'primary_phone' ) ) );
		$contact->update_meta( 'primary_phone_extension', sanitize_text_field( get_post_var( 'primary_phone_extension' ) ) );
		$contact->add_note( get_post_var( 'notes' ) );


		if ( get_request_var( 'tags' ) ) {
			$contact->add_tag( get_post_var( 'tags' ) );
		}

		/**
		 * After the contact is created via the admin!
		 */
		do_action( 'groundhogg/admin/contacts/add/after', $contact );

		$this->add_notice( 'created', _x( "Contact created!", 'notice', 'groundhogg' ), 'success' );

		return $this->admin_url( [ 'action' => 'edit', 'contact' => $contact->get_id() ] );
	}

	/**
	 * Excludes these contact meta fields from the meta field editor
	 *
	 * @return mixed|null
	 */
	public function get_meta_key_exclusions() {
		return apply_filters( 'groundhogg/admin/contacts/exclude_meta_list', [
			// shown above the tags, see Groundhogg\AI\Jobs\Contact_Summary
			'ai_summary',
			'alternate_emails',
			'alternate_phones',
			'birthday',
			'birthday_month',
			'birthday_day',
			'birthday_year',
			'lead_source',
			'source_page',
			'page_source',
			'terms_agreement',
			'terms_agreement_date',
			'gdpr_consent',
			'gdpr_consent_date',
			'marketing_consent',
			'marketing_consent_date',
			'mobile_phone',
			'primary_phone',
			'primary_phone_extension',
			'street_address_1',
			'street_address_2',
			'time_zone',
			'times_logged_in',
			'user_login',
			'city',
			'postal_zip',
			'region',
			'country',
			'notes',
			'files',
			'ip_address',
			'last_optin',
			'last_sent',
			'country_name',
			'region_code',
			'locale',
			// see invalidate_contact_permissions_keys()
			\Groundhogg\PERMISSIONS_KEYS_VERSION_META,

//			Moved to companies addon
//			'company_name',
//			'company_address',
//			'company_department',
//			'company_phone',
//			'company_phone_extension',
//			'job_title',
		] );
	}

	/**
	 * Uploads a file to the contact record
	 *
	 * @return void
	 */
	public function ajax_upload_file() {

		if ( ! current_user_can( 'edit_contacts' ) || ! verify_admin_ajax_nonce() ) {
			return;
		}

		$id      = absint( get_post_var( 'contact' ) );
		$contact = get_contactdata( $id );

		if ( ! current_user_can( 'edit_contact', $contact ) ) {
			return;
		}

		$file = get_sanitized_FILE( 'file-upload' );

        if ( ! $file ) {
            wp_send_json_error();
        }

		if ( ! get_array_var( $file, 'error' ) ) {
			$e = $contact->upload_file( $file );

			if ( is_wp_error( $e ) ) {
				wp_send_json_error( $e );
			}
		}

		wp_send_json_success( [
			'files' => $contact->get_files()
		] );
	}

	/**
	 * Update the contact via ajax for backwards compatibility with custom extensions
	 */
	public function ajax_edit_contact() {

		if ( ! current_user_can( 'edit_contacts' ) || ! verify_admin_ajax_nonce() ) {
			$this->wp_die_no_access();
		}

		$id = absint( get_request_var( 'contact' ) );

		$this->process_edit();

		$contact = new Contact( $id );

		ob_start();

		include __DIR__ . '/parts/details-card.php';

		$details = ob_get_clean();

		wp_send_json_success( [
			'contact' => $contact,
			'details' => $details,
		] );
	}

	/**
	 * Update the contact via the admin screen
	 */
	public function process_edit() {

		$id = absint( get_request_var( 'contact' ) );

		if ( ! $id ) {
			return new WP_Error( 'no_contact_id', esc_html__( 'Contact id not found.', 'groundhogg' ) );
		}

		$contact = get_contactdata( $id );

		if ( ! current_user_can( 'edit_contact', $contact ) ) {
			$this->wp_die_no_access();
		}

		$args = [];

		// The form shows a user who can't view contact PII a disabled, redacted copy of it, so what isn't posted is not
		// a blank to save. Their form leaves the PII alone.
		$restricted = Pii::is_restricted();

		if ( ! $restricted ) {

			$email = sanitize_email( get_request_var( 'email' ) );

			//check if it's the current email address.
			if ( $contact->get_email() !== $email ) {
				if ( ! Plugin::$instance->dbs->get_db( 'contacts' )->exists( $email ) ) {
					$args['email'] = $email;
				} else {
                    /* translators: %s: a contact's email address */
					$this->add_notice( new WP_Error( 'email_exists', sprintf( _x( 'Sorry, the email %s already belongs to another contact.', 'notice', 'groundhogg' ), $email ) ) );
				}
			}

			$args['first_name'] = sanitize_text_field( get_request_var( 'first_name' ) );
			$args['last_name']  = sanitize_text_field( get_request_var( 'last_name' ) );
		}

		$args['owner_id']     = absint( get_request_var( 'owner_id' ) );
		$args['user_id']      = absint( get_request_var( 'user', $contact->get_user_id() ) );
		$args['optin_status'] = Preferences::sanitize( get_request_var( 'optin_status' ), $contact->get_optin_status() );

		$contact->update( $args );

		$basic_text_fields = [
			'mobile_phone',
			'primary_phone',
			'primary_phone_extension',
			'street_address_1',
			'street_address_2',
			'city',
			'postal_zip',
			'region',
			'country',
			'lead_source',
			'source_page',
			'ip_address',
			'time_zone',
			'locale',
		];

		$basic_text_fields = apply_filters( 'groundhogg/contact/update/basic_fields', $basic_text_fields, $contact );

		foreach ( $basic_text_fields as $field ) {

			if ( $restricted && Pii::is_pii_meta_key( $field ) ) {
				continue;
			}

			if ( get_request_var( $field, false, true ) ) {
				$contact->update_meta( $field, sanitize_text_field( get_request_var( $field, false, true ) ) );
			} else {
				$contact->delete_meta( $field );
			}
		}

		$birthday_parts = map_deep( get_request_var( 'birthday', [] ), 'absint' );

		// Ignore 0 values.
		if ( ! $restricted && ! empty( $birthday_parts ) && array_sum( $birthday_parts ) > 0 ) {
			// Birthday
			$parts = [
				'year',
				'month',
				'day',
			];

			$birthday = [];

			foreach ( $parts as $key ) {
				$date       = get_array_var( $birthday_parts, $key );
				$birthday[] = $date;
			}

			// If is valid date
			if ( checkdate( $birthday[1], $birthday[2], $birthday[0] ) ) {
				$contact->update_meta( 'birthday', sprintf( '%04d-%02d-%02d', $birthday[0], $birthday[1], $birthday[2] ));
			} else {
				$this->add_notice( new WP_Error( 'invalid_date', esc_html__( 'The birthday date provided is not a valid date.' , 'groundhogg' ) ) );
			}
		}

		do_action( 'groundhogg/admin/contact/save', $contact->get_id(), $contact );

		if ( ! wp_doing_ajax() ) {
			$this->add_notice( 'update', _x( "Contact updated!", 'notice', 'groundhogg' ), 'success' );
		}

		return true;
	}

	/**
	 * Link the contact to the user with the same email address, when someone chooses to
	 *
	 * @return string
	 */
	public function process_link_user() {

		if ( ! current_user_can( 'edit_users' ) ) {
			$this->wp_die_no_access();
		}

		$contact = new Contact( absint( get_url_var( 'contact' ) ) );

		if ( ! $contact->exists() || ! current_user_can( 'edit_contact', $contact ) ) {
			$this->wp_die_no_access();
		}

		$user = $contact->user_id ? false : get_user_by( 'email', $contact->get_email() );

		if ( ! $user ) {
			return $contact->admin_link();
		}

		// whether it is allowed is decided where the link is made, which drops it for a user they can't edit
		$contact->update( [ 'user_id' => $user->ID ] );

		if ( ( new Contact( $contact->get_id() ) )->get_user_id() === $user->ID ) {
			$this->add_notice( 'success', __( 'User linked!', 'groundhogg' ) );
		} else {
			$this->add_notice( 'failed', __( 'That user could not be linked.', 'groundhogg' ), 'error' );
		}

		return $contact->admin_link();
	}

	/**
	 * Unlink a user from the contact record but only if they don't match
	 *
	 * @return string
	 */
	public function process_unlink_user() {

		if ( ! current_user_can( 'edit_users' ) ) {
			$this->wp_die_no_access();
		}

		$contact = new Contact( absint( get_url_var( 'contact' ) ) );

		if ( ! $contact->user_id || contact_and_user_match( $contact, $contact->user ) ) {
			return $contact->admin_link();
		}

		// Set the user_id to 0
		$contact->update( [ 'user_id' => 0 ] );

		$this->add_notice( 'success', 'User unlinked!' );

		return $contact->admin_link();
	}

	/**
	 * Delete a bunch of contacts
	 *
	 * @return false|WP_Error
	 */
	public function process_delete() {
		if ( ! current_user_can( 'delete_contacts' ) ) {
			$this->wp_die_no_access();
		}

		foreach ( $this->get_items() as $id ) {

			if ( ! current_user_can( 'delete_contact', $id ) ) {
				$this->wp_die_no_access();
			}

			if ( ! get_db( 'contacts' )->delete( $id ) ) {
				return new WP_Error( 'unable_to_delete_contact', "Something went wrong while deleting the contact." );
			}
		}

		$this->add_notice(
			esc_attr( 'deleted' ),
            /* translators: %d: the number of deleted contacts */
			sprintf( _nx( 'Deleted %d contact.', 'Deleted %d contacts.', count( $this->get_items() ), 'notice', 'groundhogg' ), count( $this->get_items() ) ),
			'success'
		);

		return false;
	}

	/**
	 * Update the status of a contact
	 *
	 * @return false|string
	 */
	public function process_status_change() {
		if ( ! current_user_can( 'edit_contacts' ) ) {
			$this->wp_die_no_access();
		}

		$status = absint( get_request_var( 'status' ) );

		foreach ( $this->get_items() as $id ) {
			$contact = get_contactdata( $id );

			if ( ! current_user_can( 'edit_contact', $contact ) ) {
				$this->wp_die_no_access();
			}

			// Don't re-subscribe contacts already confirmed
			if ( $contact->get_optin_status() === Preferences::CONFIRMED && $status === Preferences::UNCONFIRMED ) {
				continue;
			}

			$contact->change_marketing_preference( $status );

			if ( $status === Preferences::SPAM ) {
				$ip_address = $contact->get_meta( 'ip_address' );

				if ( $ip_address ) {
					$blacklist = get_option( 'disallowed_keys' );
					$blacklist .= "\n" . $ip_address;
					$blacklist = sanitize_textarea_field( $blacklist );
					update_option( 'disallowed_keys', $blacklist );
				}
			}

			do_action( "groundhogg/admin/contacts/{$status}", $contact );
		}

		$this->add_notice(
			esc_attr( 'status-updated' ),
            /* translators: 1: the number of contacts, 2: the opt-in status they were moved to */
			sprintf( _nx( 'Marked %1$d contact as %2$s.', 'Marked %1$d contacts as %2$s.', count( $this->get_items() ), 'notice', 'groundhogg' ), count( $this->get_items() ), Preferences::get_preference_pretty_name( $status ) ),
			'success'
		);

		if ( count( $this->get_items() ) === 1 ) {
			return $this->admin_url( [ 'action' => 'edit', 'contact' => $id ] );
		}

		return false;
	}

	/**
	 * Process spam bulk action
	 *
	 * @return false|string
	 */
	public function process_spam() {
		set_request_var( 'status', Preferences::SPAM );

		return $this->process_status_change();
	}

	/**
	 * Process re-subscribe bulk action
	 *
	 * @return false|string
	 */
	public function process_resubscribe() {
		set_request_var( 'status', Preferences::UNCONFIRMED );

		return $this->process_status_change();
	}

	/**
	 * Save the contact during inline edit
	 */
	public function ajax_contact_table_row() {

		if ( ! wp_doing_ajax() ) {
			return;
		}

		if ( ! current_user_can( 'view_contacts' ) || ! verify_admin_ajax_nonce() ) {
			$this->wp_die_no_access();
		}

		$contact = get_contactdata( get_post_var( 'contact' ) );

		if ( ! current_user_can( 'view_contact', $contact ) ) {
			wp_send_json_error();
		}

		$contactTable = new Tables\Contacts_Table;

		ob_start();

		$contactTable->single_row( $contact );

		$row = ob_get_clean();

		wp_send_json_success( [
			'row' => $row
		] );
	}

	/**
	 * Remove a file from the contact file box
	 */
	public function process_remove_file() {
		if ( ! current_user_can( 'edit_contacts' ) ) {
			$this->wp_die_no_access();
		}

        $file_name = sanitize_file_name( get_request_var( 'file' ) );
		$contact   = get_contactdata( absint( get_url_var( 'contact' ) ) );

		if ( ! $contact ) {
			return new WP_Error( 'error', 'The given contact does not exist.' );
		}

		if ( ! current_user_can( 'edit_contact', $contact ) ) {
			$this->wp_die_no_access();
		}

		$folders = $contact->get_uploads_folder();
		$path    = $folders['path'];

		$file_path = wp_normalize_path( $path . DIRECTORY_SEPARATOR . $file_name );

		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'error', 'The requested file does not exist.' );
		}

		wp_delete_file( $file_path );

		$this->add_notice( 'success', esc_html__( 'File deleted.', 'groundhogg' ) );

		// Return to contact edit screen.
		return admin_page_url( 'gh_contacts', [ 'action' => 'edit', 'contact' => $contact->get_id() ] );

	}

	/**
	 * Display the contact table
	 */
	public function view() {
		if ( ! current_user_can( 'view_contacts' ) ) {
			$this->wp_die_no_access();
		}

		$contacts_table = new Tables\Contacts_Table();

//		include __DIR__ . '/advanced-search.php';

		$contacts_table->views();

		include __DIR__ . '/parts/quick-search.php';

		?>
        <form method="post" id="contacts-table-form">
			<?php
			$contacts_table->prepare_items();
			$contacts_table->display();
			?>
        </form>
		<?php
	}

	function bulk_edit() {
		if ( ! current_user_can( 'edit_contacts' ) ) {
			$this->wp_die_no_access();
		}

		?>
        <div id="bulk-edit"></div><?php
	}

	function process___export() {
		if ( ! current_user_can( 'export_contacts' ) ) {
			$this->wp_die_no_access();
		}

		if ( empty( $this->get_items() ) ) {
			return new WP_Error( 'none-selected', 'You must select at least one contact to export.' );
		}

		return admin_page_url( 'gh_tools', [
			'tab'    => 'export',
			'action' => 'choose_columns',
			'query'  => [
				'include' => implode( ',', $this->get_items() )
			]
		] );
	}

	function process___bulk_edit() {
		if ( ! current_user_can( 'edit_contacts' ) ) {
			$this->wp_die_no_access();
		}

		if ( empty( $this->get_items() ) ) {
			return new WP_Error( 'no_items', 'You must select at least one contact to edit.' );
		}

		return admin_page_url( 'gh_contacts', [
			'action'  => 'bulk_edit',
			'include' => implode( ',', $this->get_items() )
		] );
	}

	/**
	 * Display the edit screen
	 */
	function edit() {

		if ( ! current_user_can( 'view_contacts' ) ) {
			$this->wp_die_no_access();
		}

		include __DIR__ . '/parts/edit.php';
	}

	/**
	 * Display the add screen
	 */
	function add() {
		if ( ! current_user_can( 'add_contacts' ) ) {
			$this->wp_die_no_access();
		}
		include __DIR__ . '/parts/add-contact.php';
	}

	public function form() {
		if ( ! current_user_can( 'edit_contacts' ) ) {
			$this->wp_die_no_access();
		}
		include __DIR__ . '/parts/form-admin-submit.php';
	}
}
