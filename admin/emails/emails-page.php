<?php

namespace Groundhogg\Admin\Emails;

use Groundhogg;
use Groundhogg\Admin\Admin_Page;
use Groundhogg\Campaign;
use Groundhogg\Email;
use Groundhogg\Funnel;
use Groundhogg\Mcp\Build_With_AI;
use Groundhogg_Email_Services;
use WP_Error;
use function Groundhogg\check_lock;
use function Groundhogg\get_db;
use function Groundhogg\get_post_var;
use function Groundhogg\get_sender_profiles;
use function Groundhogg\verify_admin_ajax_nonce;
use function Groundhogg\get_request_var;
use function Groundhogg\get_url_var;
use function Groundhogg\html;
use function Groundhogg\map_to_class;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * View Emails
 *
 * Allow the user to view & edit the emails
 * Contains add, save, delete, etc for the admin functions...
 *
 * @since       File available since Release 0.1
 * @subpackage  Admin/Emails
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Admin
 */
class Emails_Page extends Admin_Page {

	protected function get_current_action() {

		$action = parent::get_current_action();

		if ( $action == 'view' && get_db( 'emails' )->is_empty() ) {
			$action = 'add';
		}

		return $action;
	}

	protected function add_additional_actions() {
		Groundhogg\add_disable_emojis_action();

		if ( $this->is_current_page() && in_array( $this->get_current_action(), [ 'add', 'edit' ] ) ) {
			add_action( 'in_admin_header', array( $this, 'prevent_notices' ) );
		}
	}

	public function admin_title( $admin_title, $title ) {
		switch ( $this->get_current_action() ) {
			case 'add':
				$admin_title = sprintf( "%s &lsaquo; %s", esc_html__( 'Add' , 'groundhogg' ), $admin_title );
				break;
			case 'edit':
				$email_id = Groundhogg\get_request_var( 'email' );

				if ( ! $email_id ) {
					wp_die( esc_html__( 'Invalid Email Id.', 'groundhogg' ) );
				}

				$email       = new Email( absint( $email_id ) );
				$admin_title = sprintf( "%s &lsaquo; %s &lsaquo; %s", esc_html( $email->get_title() ), esc_html__( 'Edit' , 'groundhogg' ), $admin_title );
				break;
		}

		return $admin_title;
	}

	public function get_slug() {
		return 'gh_emails';
	}

	public function get_name() {
		return _x( 'Emails', 'page_title', 'groundhogg' );
	}

	public function get_cap() {
		return 'edit_emails';
	}

	public function get_item_type() {
		return 'email';
	}

	public function get_priority() {
		return 60;
	}

	public function scripts() {

		if ( $this->current_action_is( [ 'edit', 'add' ] ) ) {

			$email_id = absint( Groundhogg\get_request_var( 'email' ) );
			$email    = new Email( $email_id );
			$email->enable_test_mode();

			if ( ! $email->exists() ) {
				$email->title = 'My new email';

				// before the editor, which draws the card among the templates
				Build_With_AI::enqueue( 'email' );
			} else {

				// "Edit with AI", first in the blocks panel, see Blocks() in email-block-editor.js
				Build_With_AI::enqueue( 'edit-email', [
					'id'    => $email->get_id(),
					'title' => $email->get_title(),
				] );
			}

			Groundhogg\enqueue_email_block_editor_assets( [
				'email_id' => $email_id,
				'email'    => $email
			] );

            Groundhogg\enqueue_broadcast_assets();

			Groundhogg\use_edit_lock( $email );
		}

		if ( $this->current_action_is( 'view' ) ) {
			wp_enqueue_script( 'groundhogg-admin-components' );

			$this->enqueue_table_filters( [
				'stringColumns' => [
					'title'   => 'Title',
					'subject' => 'Subject',
					'content' => 'Content',
				],
				'selectColumns' => [
					'message_type' => [
						'Message Type',
						[
							Groundhogg_Email_Services::MARKETING     => Groundhogg_Email_Services::message_type_labels(Groundhogg_Email_Services::MARKETING),
							Groundhogg_Email_Services::TRANSACTIONAL => Groundhogg_Email_Services::message_type_labels(Groundhogg_Email_Services::TRANSACTIONAL),
						]
					]
				],
				// the columns the list links to, like the sender under an email's title
				'columnVars'    => [
					'from_profile' => function ( $profiles ) {
						return [
							'type'     => 'from_profile',
							'profiles' => array_map( 'sanitize_text_field', array_filter( (array) $profiles, 'is_scalar' ) ),
						];
					},
					// the sender filter replaced the from user filter
					'from_user'    => function ( $users ) {
						return self::sender_filter_for_users( $users );
					},
					'author'       => function ( $users ) {
						return [ 'type' => 'author', 'users' => wp_parse_id_list( $users ) ];
					},
					'related'      => [ self::class, 'related_campaign_filter' ],
				],
				// old links and bookmarks with the from user filter show the sender filter
				'legacyFilters' => [
					'from_user' => function ( $filter ) {
						return self::sender_filter_for_users( $filter['users'] ?? [] );
					},
				],
			] );

			wp_enqueue_script( 'groundhogg-admin-filter-emails' );
			wp_enqueue_script( 'groundhogg-admin-emails-list' );

			// the bulk edit's sender picker
			wp_localize_script( 'groundhogg-admin-emails-list', 'GroundhoggEmailsList', [
				'senders' => $this->get_sender_options(),
			] );

			// the quick edit and bulk edit
			wp_enqueue_style( 'groundhogg-admin-sidebar-editor' );
		}

		remove_editor_styles();

		wp_enqueue_style( 'groundhogg-admin' );
	}

	/**
	 * Add help tab at top of screen
	 *
	 * @return mixed|void
	 */
	public function help() {
	}

	/**
	 * Get the title of the current page
	 */
	function get_title() {
		switch ( $this->get_current_action() ) {
			case 'add':
				return _x( 'Add Email', 'page_title', 'groundhogg' );
			case 'edit':
				return _x( 'Edit Email', 'page_title', 'groundhogg' );
			case 'view':
			default:
				return _x( 'Emails', 'page_title', 'groundhogg' );
		}
	}

	/**
	 *
	 *
	 * @return array|array[]
	 */
	protected function get_title_actions() {

		$broadcast_args = [ 'action' => 'add', 'type' => 'email' ];

		if ( $email = Groundhogg\get_request_var( 'email' ) ) {
			$broadcast_args['email'] = absint( $email );
		}

		return [
			[
				'link'   => $this->admin_url( [ 'action' => 'add' ] ),
				'action' => esc_html__( 'Add New', 'groundhogg' ),
				'target' => '_self',
			],
			[
				'link'   => Groundhogg\admin_page_url( 'gh_broadcasts', $broadcast_args ),
				'action' => esc_html__( 'Broadcast', 'groundhogg' ),
				'target' => '_self',
			],
		];
	}

	public function process_add_campaigns() {
		if ( ! current_user_can( 'manage_campaigns' ) ) {
			$this->wp_die_no_access();
		}

		$campaigns = wp_parse_id_list( get_post_var( 'bulk_campaigns' ) );
		$campaigns = map_to_class( $campaigns, Campaign::class );
		foreach ( $this->get_items() as $id ) {
			$email = new Email( $id );
			foreach ( $campaigns as $campaign ) {
				$email->create_relationship( $campaign );
			}

		}

		$this->add_notice( 'updated', __( 'Email campaigns updated!', 'groundhogg' ) );

		return false;
	}

	public function process_remove_campaigns() {
		if ( ! current_user_can( 'manage_campaigns' ) ) {
			$this->wp_die_no_access();
		}

		$campaigns = wp_parse_id_list( get_post_var( 'bulk_campaigns' ) );
		$campaigns = map_to_class( $campaigns, Campaign::class );
		foreach ( $this->get_items() as $id ) {
			$email = new Email( $id );
			foreach ( $campaigns as $campaign ) {
				$email->delete_relationship( $campaign );
			}
		}

		$this->add_notice( 'updated', __( 'Email campaigns updated!', 'groundhogg' ) );

		return false;
	}

	/**
	 * Restore trashed email
	 *
	 * @return false
	 */
	public function process_restore() {
		if ( ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		foreach ( $this->get_items() as $id ) {
			$email = new Email( $id );
			if ( $email->exists() ) {
				$email->update( [ 'status' => 'draft' ] );
			}
		}

		$this->add_notice(
			esc_attr( 'restored' ),
			sprintf( "%s %d %s",
				__( 'Restored' , 'groundhogg' ),
				count( $this->get_items() ),
				__( 'Emails', 'groundhogg' ) ),
			'success'
		);

		return false;
	}

	/**
	 * Duplicate an email
	 *
	 * @return string|WP_Error
	 */
	public function process_duplicate() {
		if ( ! current_user_can( 'add_emails' ) ) {
			$this->wp_die_no_access();
		}

		$email_id = absint( get_url_var( 'email' ) );

		$email = new Email( $email_id );

		if ( ! $email->exists() ) {
			return new WP_Error( 'error', 'Email does not exist.' );
		}

		$new = $email->duplicate();

		if ( ! $new->exists() ) {
			return new WP_Error( 'error', 'Failed to duplicate email' );
		}

		return $new->admin_link();
	}

	/**
	 * Empty trashed emails
	 *
	 * @return false
	 */
	public function process_empty_trash() {

		if ( ! current_user_can( 'delete_emails' ) ) {
			$this->wp_die_no_access();
		}

		$emails = get_db( 'emails' )->query( [ 'status' => 'trash' ] );

		foreach ( $emails as $email ) {
			$email = new Email( $email );
			if ( $email->exists() ) {
				$email->delete();
			}
		}

		$this->add_notice(
			esc_attr( 'deleted' ),
			sprintf( "%s %d %s",
				__( 'Deleted' , 'groundhogg' ),
				count( $emails ),
				__( 'Emails', 'groundhogg' ) ),
			'success'
		);

		return false;
	}

	/**
	 * Delete an email
	 *
	 * @return false|WP_Error
	 */
	public function process_delete() {
		if ( ! current_user_can( 'delete_emails' ) ) {
			$this->wp_die_no_access();
		}

		foreach ( $this->get_items() as $id ) {
			$email = new Email( $id );
			if ( $email->exists() && ! Groundhogg\check_lock( $email ) ) {
				$email->delete();
			}
		}

		$this->add_notice(
			esc_attr( 'deleted' ),
            /* translators: %d: the number of emails that were deleted */
			sprintf( _nx( 'Deleted %d email', 'Deleted %d emails', count( $this->get_items() ), 'notice', 'groundhogg' ), count( $this->get_items() ) ),
			'success'
		);

		return false;
	}

	/**
	 * Move an email to the trash
	 *
	 * @return false
	 */
	public function process_trash() {
		if ( ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		foreach ( $this->get_items() as $id ) {
			$email = new Email( $id );
			if ( $email->exists() && ! Groundhogg\check_lock( $email ) ) {
				$email->update( [ 'status' => 'trash' ] );
			}
		}

		$this->add_notice(
			esc_attr( 'trashed' ),
			sprintf( "%s %d %s",
				__( 'Trashed' , 'groundhogg' ),
				count( $this->get_items() ),
				__( 'Emails', 'groundhogg' ) ),
			'success'
		);

		return false;
	}

	/**
	 *  Export an email as json
	 */
	public function process_export() {

		if ( ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		$email = new Email( absint( get_url_var( 'email' ) ) );

		if ( ! $email->exists() ) {
			return new WP_Error( 'error', 'Email could not be exported.' );
		}

		Groundhogg\download_json( $email, $email->get_title() );
	}

	protected function search_form( $title = false, $name = 's' ) {

		?>
        <form method="get" class="search-form">
			<?php html()->hidden_GET_inputs( true ); ?>

			<?php $this->table_filters_input(); ?>

            <label class="screen-reader-text" for="gh-post-search-input"><?php esc_html_e( 'Search', 'groundhogg' ); ?>:</label>

            <div style="float: right" class="gh-input-group space-below-10">
                <input type="search" id="gh-post-search-input" name="s"
                       value="<?php echo esc_attr( get_request_var( 's' ) ); ?>">
				<?php

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
				echo html()->dropdown( [
					'options'           => [
						'title'   => esc_html__( 'Title', 'groundhogg' ),
						'subject' => esc_html__( 'Subject', 'groundhogg' ),
						'content' => esc_html__( 'Content', 'groundhogg' ),
					],
					'option_none'       => esc_html__( 'Everywhere', 'groundhogg' ),
					'option_none_value' => '',
					'name'              => 'search_columns',
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
					'selected'          => get_request_var( 'search_columns' )
				] );

				?>
                <button type="submit" id="search-submit"
                        class="gh-button primary small"><?php esc_html_e( 'Search', 'groundhogg' ); ?></button>
            </div>
        </form>
		<?php
	}

	/**
	 * Table
	 *
	 * @return mixed|void
	 */
	public function view() {

		if ( ! class_exists( 'Emails_Table' ) ) {
			include __DIR__ . '/emails-table.php';
		}

		$emails_table = new Emails_Table();

		$emails_table->views();
		$this->table_filters();

		$this->search_form();

		?>
        <form method="post">
			<?php $emails_table->prepare_items(); ?>
			<?php $emails_table->display(); ?>
        </form>
		<?php
	}

	/**
	 * Output HTML necessary for the new block editor
	 */
	public function block_editor() {
		if ( ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		include __DIR__ . '/block-editor.php';
	}

	/**
	 * Output HTML for the page
	 */
	public function page() {

		if ( $this->current_action_is( 'edit' ) || $this->current_action_is( 'add' ) ) {
			$this->block_editor();

			return;
		}

		parent::page();
	}

	/**
	 * @deprecated now using block editor
	 */
	public function edit() {
		if ( ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		$this->block_editor();
	}

	/**
	 * @deprecated now using block editor
	 */
	public function add() {
		if ( ! current_user_can( 'add_emails' ) ) {
			$this->wp_die_no_access();
		}

		$this->block_editor();
	}

	protected function add_ajax_actions() {
		add_action( 'wp_ajax_groundhogg_email_quick_edit', [ $this, 'ajax_email_quick_edit' ] );
		add_action( 'wp_ajax_groundhogg_save_email_quick_edit', [ $this, 'ajax_save_email_quick_edit' ] );
		add_action( 'wp_ajax_groundhogg_save_email_bulk_edit', [ $this, 'ajax_save_email_bulk_edit' ] );
	}

	/**
	 * The sender profiles, for the quick edit's and bulk edit's sender pickers
	 *
	 * @return array[] [ value, text ]
	 */
	protected function get_sender_options(): array {

		$senders = [];

		foreach ( get_sender_profiles() as $key => $profile ) {
			$senders[] = [
				'value' => $key,
				'text'  => $profile['display'],
			];
		}

		return $senders;
	}

	/**
	 * The sender filter for the users of the old from user filter: each user's own profile, and the contact owner for 0
	 *
	 * @param mixed $users user IDs
	 *
	 * @return array the from_profile filter
	 */
	public static function sender_filter_for_users( $users ): array {
		return [
			'type'     => 'from_profile',
			'profiles' => array_map( function ( $user_id ) {
				return $user_id ? "user-$user_id" : 'owner';
			}, wp_parse_id_list( $users ) ),
		];
	}

	/**
	 * Save the bulk edit beside the emails table: change the sender and type of the picked emails, and add them to
	 * or take them out of campaigns. What's left empty isn't changed.
	 *
	 * @return void
	 */
	public function ajax_save_email_bulk_edit() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		$from_profile = sanitize_text_field( get_post_var( 'from_profile' ) );
		$from_profile = isset( get_sender_profiles()[ $from_profile ] ) ? $from_profile : '';

		$message_type = get_post_var( 'message_type' );
		$message_type = in_array( $message_type, [ Groundhogg_Email_Services::MARKETING, Groundhogg_Email_Services::TRANSACTIONAL ], true ) ? $message_type : '';

		$add_campaigns = array_filter( map_to_class( wp_parse_id_list( get_post_var( 'add_campaigns' ) ), Campaign::class ), function ( Campaign $campaign ) {
			return $campaign->exists();
		} );

		$remove_campaigns = map_to_class( wp_parse_id_list( get_post_var( 'remove_campaigns' ) ), Campaign::class );

		if ( ! $from_profile && ! $message_type && empty( $add_campaigns ) && empty( $remove_campaigns ) ) {
			wp_send_json_error( [ 'message' => __( 'Pick something to change.', 'groundhogg' ) ] );
		}

		if ( ! class_exists( Emails_Table::class ) ) {
			include_once __DIR__ . '/emails-table.php';
		}

		$table   = new Emails_Table();
		$updated = 0;
		$skipped = [];
		$rows    = [];

		foreach ( wp_parse_id_list( get_post_var( 'emails' ) ) as $id ) {

			$email = new Email( $id );

			// global blocks are put in other emails, they aren't sent on their own
			if ( ! $email->exists() || $email->get_message_type() === 'global_block' ) {
				continue;
			}

			// someone has it open in the email editor, which would save over the changes
			if ( check_lock( $email ) ) {
				$skipped[] = $email->get_title();
				continue;
			}

			$data = [];

			if ( $from_profile ) {
				$data['from_profile'] = $from_profile;
			}

			// a version's type is its email's
			if ( $message_type && ! $email->get_parent_id() ) {
				$data['message_type'] = $message_type;
			}

			if ( ! empty( $data ) ) {
				$data['last_updated'] = current_time( 'mysql' );
				$email->update( $data );
			}

			foreach ( $add_campaigns as $campaign ) {
				$email->create_relationship( $campaign );
			}

			foreach ( $remove_campaigns as $campaign ) {
				$email->delete_relationship( $campaign );
			}

			$updated ++;
			$rows[ $email->get_id() ] = $table->get_row_html( new Email( $email->get_id() ) );
		}

		wp_send_json_success( [
			'updated' => $updated,
			'skipped' => $skipped,
			'rows'    => $rows,
		] );
	}

	/**
	 * The email that a quick edit opens or saves, or an error when it can't be quick edited
	 *
	 * @return Email|WP_Error
	 */
	protected function get_quick_edit_email() {

		$email = new Email( absint( get_post_var( 'email' ) ) );

		if ( ! $email->exists() ) {
			return new WP_Error( 'not_found', __( 'That email no longer exists.', 'groundhogg' ) );
		}

		$lock_holder = check_lock( $email );

		// someone has it open in the email editor, which would save over the changes
		if ( $lock_holder ) {
			/* translators: %s: a user's display name */
			return new WP_Error( 'locked', sprintf( __( '%s is editing this email right now.', 'groundhogg' ), get_userdata( $lock_holder )->display_name ) );
		}

		return $email;
	}

	/**
	 * What the quick edit beside the emails table shows for an email
	 *
	 * @param Email $email
	 *
	 * @return array
	 */
	protected function get_quick_edit_item( Email $email ) {

		if ( ! class_exists( Emails_Table::class ) ) {
			include_once __DIR__ . '/emails-table.php';
		}

		$senders = $this->get_sender_options();

		return [
			'ID'           => $email->get_id(),
			'title'        => $email->get_title(),
			'status'       => $email->is_draft() ? 'draft' : 'ready',
			// global blocks are put in other emails, they aren't sent on their own
			'is_block'     => $email->get_message_type() === 'global_block',
			'subject'      => $email->get_subject_line(),
			'pre_header'   => $email->get_pre_header(),
			'from_profile' => $email->from_profile ?: 'default',
			'message_type' => $email->get_message_type() === Groundhogg_Email_Services::TRANSACTIONAL ? Groundhogg_Email_Services::TRANSACTIONAL : Groundhogg_Email_Services::MARKETING,
			'campaigns'    => $this->get_campaign_options( $email ),
			'senders'      => $senders,
			'edit_url'     => $email->admin_link(),
			'row'          => ( new Emails_Table() )->get_row_html( $email ),
		];
	}

	/**
	 * Load an email into the quick edit beside the table
	 *
	 * @return void
	 */
	public function ajax_email_quick_edit() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		$email = $this->get_quick_edit_email();

		if ( is_wp_error( $email ) ) {
			wp_send_json_error( [ 'message' => $email->get_error_message() ] );
		}

		wp_send_json_success( $this->get_quick_edit_item( $email ) );
	}

	/**
	 * Save an email from the quick edit beside the table: its title, status, subject line, preview text, sender, type
	 * and campaigns
	 *
	 * @return void
	 */
	public function ajax_save_email_quick_edit() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_emails' ) ) {
			$this->wp_die_no_access();
		}

		$email = $this->get_quick_edit_email();

		if ( is_wp_error( $email ) ) {
			wp_send_json_error( [ 'message' => $email->get_error_message() ] );
		}

		$title = sanitize_text_field( get_post_var( 'title' ) );

		if ( empty( $title ) ) {
			wp_send_json_error( [ 'message' => __( 'The email needs a title.', 'groundhogg' ) ] );
		}

		$data = [
			'title'        => $title,
			'status'       => get_post_var( 'status' ) === 'ready' ? 'ready' : 'draft',
			'last_updated' => current_time( 'mysql' ),
		];

		// global blocks are put in other emails, they don't have these
		if ( $email->get_message_type() !== 'global_block' ) {

			$data['subject']    = sanitize_text_field( get_post_var( 'subject' ) );
			$data['pre_header'] = sanitize_text_field( get_post_var( 'pre_header' ) );

			$from_profile = sanitize_text_field( get_post_var( 'from_profile' ) );

			if ( isset( get_sender_profiles()[ $from_profile ] ) ) {
				$data['from_profile'] = $from_profile;
			}

			$message_type = get_post_var( 'message_type' );

			// a version's type is its email's
			if ( ! $email->get_parent_id() && in_array( $message_type, [ Groundhogg_Email_Services::MARKETING, Groundhogg_Email_Services::TRANSACTIONAL ], true ) ) {
				$data['message_type'] = $message_type;
			}

			$this->set_campaigns( $email, wp_parse_id_list( get_post_var( 'campaigns', [] ) ) );
		}

		$email->update( $data );

		wp_send_json_success( $this->get_quick_edit_item( new Email( $email->get_id() ) ) );
	}
}
