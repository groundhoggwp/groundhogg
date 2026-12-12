<?php

namespace Groundhogg\Admin\Funnels;

use Groundhogg\Abilities\Funnels\Flow_Changes;
use Groundhogg\Abilities\Funnels\Flow_Operations;
use Groundhogg\Abilities\Funnels\Get_Flow;
use Groundhogg\Admin\Admin_Page;
use Groundhogg\Campaign;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Funnel;
use Groundhogg\Library;
use Groundhogg\Mcp\Build_With_AI;
use Groundhogg\Plugin;
use Groundhogg\Step;
use WP_Error;
use function Groundhogg\action_url;
use function Groundhogg\add_disable_emojis_action;
use function Groundhogg\admin_page_url;
use function Groundhogg\array_apply_callbacks;
use function Groundhogg\array_find;
use function Groundhogg\array_map_keys;
use function Groundhogg\check_lock;
use function Groundhogg\db;
use function Groundhogg\download_json;
use function Groundhogg\enqueue_email_block_editor_assets;
use function Groundhogg\enqueue_groundhogg_modal;
use function Groundhogg\get_contactdata;
use function Groundhogg\get_array_var;
use function Groundhogg\get_db;
use function Groundhogg\get_post_var;
use function Groundhogg\get_request_var;
use function Groundhogg\get_sanitized_FILE;
use function Groundhogg\get_upload_wp_error;
use function Groundhogg\get_url_var;
use function Groundhogg\html;
use function Groundhogg\is_option_enabled;
use function Groundhogg\is_pro_features_active;
use function Groundhogg\isset_not_empty;
use function Groundhogg\map_to_class;
use function Groundhogg\notices;
use function Groundhogg\one_of;
use function Groundhogg\use_edit_lock;
use function Groundhogg\verify_admin_ajax_nonce;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * View Funnels
 *
 * Allow the user to view & edit the funnels
 *
 * @since       0.1
 * @subpackage  Includes/Funnels
 * @copyright   Copyright (c) 2018, Adrian Tobey
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @package     groundhogg
 */
class Funnels_Page extends Admin_Page {

	protected function get_current_action() {
		$action = parent::get_current_action();

		if ( $action === 'view' && db()->funnels->is_empty() ) {
			$action = 'add';
		}

		return $action;
	}

	protected function add_ajax_actions() {
		add_action( 'wp_ajax_gh_save_funnel_via_ajax', [ $this, 'ajax_save_funnel' ] );
		add_action( 'wp_ajax_gh_flow_operations', [ $this, 'ajax_flow_operations' ] );
		add_action( 'wp_ajax_gh_flow_action', [ $this, 'ajax_flow_action' ] );
		add_action( 'wp_ajax_gh_flow_simulate', [ $this, 'ajax_simulate' ] );
		add_action( 'wp_ajax_groundhogg_flow_quick_edit', [ $this, 'ajax_flow_quick_edit' ] );
		add_action( 'wp_ajax_groundhogg_save_flow_quick_edit', [ $this, 'ajax_save_flow_quick_edit' ] );

		add_action( 'wp_ajax_gh_funnel_editor_full_screen_preference', [
			$this,
			'update_user_full_screen_preference'
		] );
	}

	/**
	 * The flow that a quick edit opens or saves, or an error when it can't be quick edited
	 *
	 * @return Funnel|WP_Error
	 */
	protected function get_quick_edit_flow() {

		$funnel = new Funnel( absint( get_post_var( 'flow' ) ) );

		if ( ! $funnel->exists() ) {
			return new WP_Error( 'not_found', __( 'That flow no longer exists.', 'groundhogg' ) );
		}

		$lock_holder = check_lock( $funnel );

		// someone has it open in the flow editor, which would save over the changes
		if ( $lock_holder ) {
			/* translators: %s: a user's display name */
			return new WP_Error( 'locked', sprintf( __( '%s is editing this flow right now.', 'groundhogg' ), get_userdata( $lock_holder )->display_name ) );
		}

		return $funnel;
	}

	/**
	 * What the quick edit beside the flows table shows for a flow
	 *
	 * @param Funnel $funnel
	 *
	 * @return array
	 */
	protected function get_quick_edit_item( Funnel $funnel ) {

		if ( ! class_exists( Funnels_Table::class ) ) {
			include_once __DIR__ . '/funnels-table.php';
		}

		return [
			'ID'          => $funnel->get_id(),
			'title'       => $funnel->get_title(),
			'status'      => $funnel->get_status(),
			'description' => (string) $funnel->get_meta( 'description' ),
			'campaigns'   => $this->get_campaign_options( $funnel ),
			'edit_url'    => $funnel->admin_link(),
			'report_url'  => admin_page_url( 'gh_reporting', [
				'tab'    => 'funnels',
				'funnel' => $funnel->get_id(),
			] ),
			'export_url'  => $funnel->export_url(),
			'row'         => ( new Funnels_Table() )->get_row_html( $funnel ),
		];
	}

	/**
	 * Load a flow into the quick edit beside the table
	 *
	 * @return void
	 */
	public function ajax_flow_quick_edit() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnel = $this->get_quick_edit_flow();

		if ( is_wp_error( $funnel ) ) {
			wp_send_json_error( [ 'message' => $funnel->get_error_message() ] );
		}

		wp_send_json_success( $this->get_quick_edit_item( $funnel ) );
	}

	/**
	 * Save a flow from the quick edit beside the table: its title, status, description and campaigns
	 *
	 * @return void
	 */
	public function ajax_save_flow_quick_edit() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnel = $this->get_quick_edit_flow();

		if ( is_wp_error( $funnel ) ) {
			wp_send_json_error( [ 'message' => $funnel->get_error_message() ] );
		}

		$title = sanitize_text_field( get_post_var( 'title' ) );

		if ( empty( $title ) ) {
			wp_send_json_error( [ 'message' => __( 'The flow needs a title.', 'groundhogg' ) ] );
		}

		$data = [
			'title' => $title,
		];

		// archived flows are restored from the table, not here
		$status = get_post_var( 'status' );

		if ( $funnel->get_status() !== 'archived' && in_array( $status, [ 'active', 'inactive' ], true ) ) {
			$data['status'] = $status;
		}

		$funnel->update( $data );
		$funnel->update_meta( 'description', sanitize_textarea_field( get_post_var( 'description' ) ) );

		$this->set_campaigns( $funnel, wp_parse_id_list( get_post_var( 'campaigns', [] ) ) );

		wp_send_json_success( $this->get_quick_edit_item( new Funnel( $funnel->get_id() ) ) );
	}

	public function ajax_simulate() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_funnels' ) ) {
			wp_send_json_error();
		}

		$step_id    = absint( get_post_var( 'from' ) );
		$contact_id = absint( get_post_var( 'contact' ) );
		$dry        = filter_var( get_post_var( 'dry' ), FILTER_VALIDATE_BOOLEAN );
		$contact    = get_contactdata( $contact_id ?: false );
		$step       = new Step( $step_id );

		Simulator::simulate( $step, $contact, $dry );
	}

	/**
	 * Whether the editor should appear full screen or not
	 *
	 * @return void
	 */
	function update_user_full_screen_preference() {

		if ( ! verify_admin_ajax_nonce() || ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$is_full_screen = filter_var( get_post_var( 'full_screen', false ), FILTER_VALIDATE_BOOLEAN );
		update_user_meta( get_current_user_id(), 'gh_funnel_editor_full_screen', $is_full_screen );

		wp_send_json( $is_full_screen );
	}

	public function admin_title( $admin_title, $title ) {
		switch ( $this->get_current_action() ) {
			case 'add':
				$admin_title = sprintf( "%s &lsaquo; %s", esc_html__( 'Add', 'groundhogg' ), $admin_title );
				break;
			case 'edit':
				$funnel_id = get_request_var( 'funnel' );
				$funnel    = new Funnel( absint( $funnel_id ) );

				if ( $funnel->exists() ) {
					$admin_title = sprintf( "%s &lsaquo; %s &lsaquo; %s", esc_html( $funnel->get_title() ), esc_html__( 'Edit', 'groundhogg' ), $admin_title );
				}

				break;
		}

		return $admin_title;
	}

	/**
	 * Get the current screen title based on the action
	 */
	public function get_title() {
		switch ( $this->get_current_action() ) {
			case 'add':
				return _x( 'Add Flow', 'page_title', 'groundhogg' );
			case 'edit':
				return _x( 'Edit Flow', 'page_title', 'groundhogg' );
			case 'view':
			default:
				return _x( 'Flows', 'page_title', 'groundhogg' );
		}
	}

	protected function get_title_actions() {

		if ( $this->get_current_action() === 'add' ) {
			return [
				[
					'link'   => action_url( 'start_from_scratch' ),
					'action' => esc_html__( 'Start from scratch', 'groundhogg' ),
					'target' => '_self',
				]
			];
		}

		return [
			[
				'link'   => $this->admin_url( [ 'action' => 'add' ] ),
				'action' => esc_html__( 'Add New', 'groundhogg' ),
				'target' => '_self',
			]
		];
	}

	/**
	 * Redirect to the add screen if no funnels are present.
	 */
	public function redirect_to_add() {
		if ( get_db( 'funnels' )->count() == 0 ) {
			wp_safe_redirect( $this->admin_url( [ 'action' => 'add' ] ) );
			exit;
		}
	}

	protected function add_additional_actions() {

		add_disable_emojis_action();

		if ( $this->is_current_page() && $this->get_current_action() === 'edit' ) {
			add_action( 'in_admin_header', array( $this, 'prevent_notices' ) );
			/* just need to enqueue it... */
			enqueue_groundhogg_modal();
		}

		add_action( "groundhogg/admin/gh_funnels/before", function () {
			if ( get_db( 'funnels' )->exists( [ 'status' => 'inactive' ] ) && ! get_db( 'funnels' )->exists( [ 'status' => 'active' ] ) ) {
				notices()->add( 'no_active_funnels', sprintf( '%s %s', esc_html__( 'You have no active flows.', 'groundhogg' ), html()->e( 'a', [
					'href' => admin_url( 'admin.php?page=gh_funnels&status=inactive' ),
				], esc_html__( 'Activate a flow!', 'groundhogg' ) ) ), 'warning' );
			}
		} );
	}

	public function get_slug() {
		return 'gh_funnels';
	}

	public function get_name() {
		return _x( 'Flows', 'page_title', 'groundhogg' );
	}

	public function get_cap() {
		return 'edit_funnels';
	}

	public function get_item_type() {
		return 'funnel';
	}

	public function get_priority() {
		return 50;
	}

	/**
	 * enqueue editor scripts
	 */
	public function scripts() {

		switch ( $this->get_current_action() ) {
			case 'edit':

				$funnel = new Funnel( absint( get_url_var( 'funnel' ) ) );

				if ( ! $funnel->exists() ) {
					return;
				}

				wp_enqueue_editor();

				wp_enqueue_style( 'editor-buttons' );
				wp_enqueue_style( 'jquery-ui' );

				wp_enqueue_script( 'wplink' );

				wp_enqueue_script( 'jquery-ui-sortable' );
				wp_enqueue_script( 'jquery-ui-draggable' );

				wp_enqueue_style( 'groundhogg-admin-funnel-editor' );
				wp_enqueue_script( 'groundhogg-admin-funnel-editor' );

				$data = array_merge( $funnel->get_as_array(), [
					'id'                  => absint( get_request_var( 'funnel' ) ),
					'save_text'           => esc_html__( 'Update', 'groundhogg' ),
					'export_url'          => $funnel->export_url(),
					'is_active'           => $funnel->is_active(),
					'funnelTourDismissed' => notices()->is_dismissed( 'funnel-tour' ),
					'scratchFunnelURL'    => action_url( 'start_from_scratch' ),
					'is_editor'           => true,
					'pending_deletes'     => $this->get_pending_deletes( $funnel ),
					'step_references'     => $this->get_step_references( $funnel ),
					// the editor draws the canvas from these, see flow-canvas.js
					'canvas'              => $funnel->while_editing( function () use ( $funnel ) {
						return $funnel->get_canvas_data();
					} ),
					'debug'               => WP_DEBUG,
					'islands'             => (object) $funnel->while_editing( function () use ( $funnel ) {
						return $funnel->get_settings_islands();
					} ),
					'revision'            => $funnel->while_editing( function () use ( $funnel ) {
						return Get_Flow::revision( $funnel );
					} ),
					'step_picker'         => $this->get_step_picker(),
				] );

				wp_add_inline_script( 'groundhogg-admin-funnel-editor', "var Funnel = " . wp_json_encode( $data ), 'before' );

				wp_enqueue_script( 'groundhogg-admin-replacements' );
				wp_enqueue_script( 'groundhogg-admin-funnel-steps' );
				wp_enqueue_style( 'groundhogg-admin-reporting' );

				// "Edit with AI", first in the add step panel, see StepPicker() in funnel-editor.js
				Build_With_AI::enqueue( 'edit-flow', [
					'id'    => $funnel->get_id(),
					'title' => $funnel->get_title(),
				] );

				add_filter( 'admin_body_class', function ( $class ) {

					$is_full_screen = get_user_meta( get_current_user_id(), 'gh_funnel_editor_full_screen', true );

					if ( $is_full_screen ) {
						$class .= ' gh-full-screen';
					}

					return $class;
				} );

				enqueue_email_block_editor_assets();

				// only one person can edit a flow at a time
				use_edit_lock( $funnel, false );

				do_action( 'groundhogg/admin/funnels/editor_scripts', $funnel );

				break;
			case 'add':
				wp_enqueue_style( 'groundhogg-admin-element' );
                wp_enqueue_script( 'groundhogg-admin-data' ); // needed for createState
				Build_With_AI::enqueue( 'flow' );
				break;
			case 'view':
				$this->enqueue_table_filters( [
					'stringColumns' => [
						'title' => 'Title',
					],
					'dateColumns'   => [
						'date_created' => 'Date Created',
						'last_updated' => 'Last Updated',
					],
					// the columns the list links to, the author and campaigns
					'columnVars'    => [
						'author'  => function ( $users ) {
							return [ 'type' => 'author', 'users' => wp_parse_id_list( $users ) ];
						},
						'related' => [ self::class, 'related_campaign_filter' ],
					],
				] );

				$query = new Table_Query( 'funnels' );
				$query->setSelect( 'DISTINCT author' );
				$results = wp_parse_id_list( wp_list_pluck( $query->get_results(), 'author' ) );

				wp_enqueue_script( 'groundhogg-admin-filter-funnels' );
				wp_add_inline_script( 'groundhogg-admin-filter-funnels', "Groundhogg.authors = " . wp_json_encode( $results ) );

				// the quick edit
				wp_enqueue_style( 'groundhogg-admin-sidebar-editor' );
				wp_enqueue_script( 'groundhogg-admin-flows-list' );

				break;
		}

		wp_enqueue_style( 'groundhogg-admin' );
	}

	public function help() {
	}

	public function process_add_campaigns() {
		if ( ! current_user_can( 'manage_campaigns' ) ) {
			$this->wp_die_no_access();
		}

		$campaigns = wp_parse_id_list( get_post_var( 'bulk_campaigns' ) );
		$campaigns = map_to_class( $campaigns, Campaign::class );
		foreach ( $this->get_items() as $id ) {
			$flow = new Funnel( $id );
			foreach ( $campaigns as $campaign ) {
				$flow->create_relationship( $campaign );
			}

		}

		$this->add_notice( 'updated', __( 'Flow campaigns updated!', 'groundhogg' ) );

		return false;
	}

	public function process_remove_campaigns() {
		if ( ! current_user_can( 'manage_campaigns' ) ) {
			$this->wp_die_no_access();
		}

		$campaigns = wp_parse_id_list( get_post_var( 'bulk_campaigns' ) );
		$campaigns = map_to_class( $campaigns, Campaign::class );
		foreach ( $this->get_items() as $id ) {
			$flow = new Funnel( $id );
			foreach ( $campaigns as $campaign ) {
				$flow->delete_relationship( $campaign );
			}
		}

		$this->add_notice( 'updated', __( 'Flow campaigns updated!', 'groundhogg' ) );

		return false;
	}

	public function process_delete() {
		if ( ! current_user_can( 'delete_funnels' ) ) {
			$this->wp_die_no_access();
		}

		foreach ( $this->get_items() as $id ) {
			$funnel = new Funnel( $id );

			if ( ! $funnel->exists() || check_lock( $funnel ) ) {
				continue;
			}

			$funnel->delete();
		}

		$this->add_notice(
			esc_attr( 'deleted' ),
			/* translators: %d: the number of flows deleted */
			sprintf( _nx( 'Deleted %d flow', 'Deleted %d flows', count( $this->get_items() ), 'notice', 'groundhogg' ), count( $this->get_items() ) ),
			'success'
		);

		return false;
	}

	/**
	 * Update the current funnels to a specific status
	 *
	 * @param $status
	 *
	 * @return int
	 */
	public function update_funnels_status( $status ) {

		if ( ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$updated = 0;

		foreach ( $this->get_items() as $id ) {
			$funnel = new Funnel( $id );

			if ( ! $funnel->exists() || check_lock( $funnel ) ) {
				continue;
			}

			if ( $funnel->update( [
				'status' => $status
			] ) ) {
				$updated ++;
			}
		}

		return $updated;
	}

	/**
	 * Restore a funnel
	 *
	 * @return void
	 */
	public function process_restore() {
		$updated = $this->update_funnels_status( 'inactive' );

		$this->add_notice(
			esc_attr( 'restored' ),
			/* translators: %d: the number of flows restored */
			sprintf( _nx( 'Restored %d flow', 'Restored %d flows', $updated, 'notice', 'groundhogg' ), $updated ),
			'success'
		);
	}

	/**
	 * Archive a funnel
	 *
	 * @return void
	 */
	public function process_archive() {
		$updated = $this->update_funnels_status( 'archived' );

		$this->add_notice(
			esc_attr( 'archived' ),
			/* translators: %d: the number of flows archived */
			sprintf( _nx( 'Archived %d flow', 'Archived %d flows', $updated, 'notice', 'groundhogg' ), $updated ),
			'success'
		);
	}

	/**
	 * Deactivate a funnel
	 *
	 * @return void
	 */
	public function process_deactivate() {
		$updated = $this->update_funnels_status( 'inactive' );

		$this->add_notice(
			esc_attr( 'deactivated' ),
			/* translators: %d: the number of flows deactivated */
			sprintf( _nx( 'Deactivated %d flow', 'Deactivated %d flows', $updated, 'notice', 'groundhogg' ), $updated ),
			'success'
		);
	}

	/**
	 * Activate a funnel
	 *
	 * @return void
	 */
	public function process_activate() {
		$updated = $this->update_funnels_status( 'active' );

		$this->add_notice(
			esc_attr( 'activated' ),
			/* translators: %d: the number of flows activated */
			sprintf( _nx( 'Activated %d flow', 'Activated %d flows', $updated, 'notice', 'groundhogg' ), $updated ),
			'success'
		);
	}

	/**
	 * Duplicate a funnel
	 *
	 * @return false|string
	 */
	public function process_duplicate() {

		if ( ! current_user_can( 'add_funnels' ) ) {
			$this->wp_die_no_access();
		}

		foreach ( $this->get_items() as $id ) {

			$funnel = new Funnel( $id );

			if ( ! $funnel->exists() ) {
				continue;
			}

			$json = $funnel->export();

			$new_funnel = new Funnel();
			$id         = $new_funnel->import( $json );

			$new_funnel->update( [
				/* translators: %s: the asset title being copied */
				'title' => sprintf( __( 'Copy of %s', 'groundhogg' ), $funnel->get_title() ),
			] );

			return $this->admin_url( [ 'action' => 'edit', 'funnel' => $id, 'from' => 'add' ] );
		}

		return false;
	}

	/**
	 * Export a list of funnels
	 *
	 * @return void
	 */
	public function process_export() {

		if ( ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnels = [];

		foreach ( $this->get_items() as $item ) {
			$funnel    = new Funnel( $item );
			$funnels[] = $funnel->export();
		}

		download_json( $funnels, 'funnels' );
	}

	/**
	 * Create a new funnel without using a template
	 *
	 * @return string
	 */
	public function process_start_from_scratch() {
		if ( ! current_user_can( 'add_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnel = new Funnel();
		$funnel->create( [
			'title'  => 'My new flow',
			'author' => get_current_user_id(),
			'status' => 'inactive',
		] );

		return add_query_arg( 'from', 'add', $funnel->admin_link() );
	}

	/**
	 * Process add action for the funnel.
	 *
	 * @return string|WP_Error
	 */
	public function process_add() {

		if ( ! current_user_can( 'add_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnel_id = false;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked upstream
		if ( isset( $_POST['funnel_template'] ) ) {

			$template_id = get_post_var( 'funnel_template' );
			$library     = new Library();
			$template    = $library->get_funnel_template( $template_id );
			$funnel_id   = $this->import_funnel( $template );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked upstream
		} else if ( isset( $_POST['funnel_id'] ) ) {

			$from_funnel = absint( get_post_var( 'funnel_id' ) );
			$from_funnel = new Funnel( $from_funnel );

			$json      = $from_funnel->export();
			$funnel_id = $this->import_funnel( $json );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked upstream
		} else if ( isset( $_FILES['funnel_template'] ) ) {

			$file  = get_sanitized_FILE( 'funnel_template' );
			$error = get_upload_wp_error( $file );

			if ( is_wp_error( $error ) ) {
				return $error;
			}

			$validate = wp_check_filetype( $file['name'], [
				'funnel' => 'text/plain',
				'json'   => 'application/json',
			] );

			if ( ! in_array( $validate['ext'], [ 'json', 'funnel' ] ) ) {
				return new WP_Error( 'invalid_template', esc_html__( 'Please upload a valid flow template.', 'groundhogg' ) );
			}

			$json = file_get_contents( $file['tmp_name'] );
			$json = json_decode( $json );

			if ( ! $json ) {
				return new WP_Error( 'invalid_json', 'Funnel template has invalid JSON.' );
			}

			// Importing multiple funnels
			if ( is_array( $json ) ) {

				foreach ( $json as $funnel ) {
					$this->import_funnel( $funnel );
				}

				/* translators: %d: the number of flows imported */
				$this->add_notice( 'imported', sprintf( esc_html__( 'Imported %d flows', 'groundhogg' ), count( $json ) ) );

				return admin_page_url( 'gh_funnels', [ 'view' => 'inactive' ] );
			}

			$funnel_id = $this->import_funnel( $json );

		} elseif ( $json = get_post_var( 'funnel_json' ) ) {

			$json = json_decode( $json );

			if ( ! $json ) {
				return new WP_Error( 'invalid_json', 'Invalid JSON provided.' );
			}

			// Importing multiple funnels
			if ( is_array( $json ) ) {

				foreach ( $json as $funnel ) {
					$this->import_funnel( $funnel );
				}

				/* translators: %d: the number of flows imported */
				$this->add_notice( 'imported', sprintf( esc_html__( 'Imported %d flows', 'groundhogg' ), count( $json ) ) );

				return admin_page_url( 'gh_funnels', [ 'view' => 'inactive' ] );
			}

			$funnel_id = $this->import_funnel( $json );
		}

		if ( is_wp_error( $funnel_id ) ) {
			return $funnel_id;
		}

		if ( empty( $funnel_id ) ) {
			return new WP_Error( 'error', esc_html__( 'Could not create flow.', 'groundhogg' ) );
		}

		return admin_page_url( 'gh_funnels', [
			'action' => 'edit',
			'funnel' => $funnel_id,
			'from'   => 'add'
		] );

	}

	/**
	 * Deconstructs the given array and builds a full funnel.
	 *
	 * @param $import array|string
	 *
	 * @return bool|int whether the import was successful or the ID
	 */
	protected function import_funnel( $import = array() ) {

		if ( ! current_user_can( 'import_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnel = new Funnel();

		return $funnel->import( $import );
	}

	/**
	 * Save the funnel via ajax...
	 */
	public function ajax_save_funnel() {
		if ( ! wp_doing_ajax() ) {
			return;
		}

		if ( ! $this->verify_action() ) {
			wp_send_json_error();
		}

		// someone else is editing the flow
		$locked_by = check_lock( $this->get_current_funnel() );

		if ( $locked_by ) {
			wp_send_json_error( new \WP_Error( 'flow_locked', sprintf(
			/* translators: %s: the name of the user editing the flow */
				__( '%s is editing this flow, so your changes can\'t be saved.', 'groundhogg' ),
				get_userdata( $locked_by )->display_name
			) ) );
		}

		$result = $this->process_edit();

		$funnel = $this->get_current_funnel();

		if ( ! $funnel->exists() ) {
			wp_send_json_error();
		}

		$response = $this->get_editor_state( $funnel );

		if ( is_wp_error( $result ) ) {
			$response['err'] = $result->get_error_messages();
		}

		if ( $this->has_errors() ) {
			$response['err'] = $this->get_last_error()->get_error_message();
		}

		$this->send_ajax_response( $response );

	}

	/**
	 * Apply operations from the flow editor, in groundhogg/edit-flow's format, see Flow_Operations.
	 * The editor changes its step store first and sends the operations in the background, see flow-store.js.
	 *
	 * Posts `funnel`, `operations` as JSON, and `revision`, the revision the editor last saw.
	 * Responds with the IDs of the steps added by their local ids, and the editor's state, see get_editor_state().
	 * When refused, responds with the error's `code` and `message`, and the `state` to go back to.
	 */
	public function ajax_flow_operations() {

		if ( ! verify_admin_ajax_nonce() ) {
			wp_send_json_error( [ 'code' => 'invalid_nonce', 'message' => __( 'Your session expired, reload the page.', 'groundhogg' ) ] );
		}

		$funnel = new Funnel( absint( get_post_var( 'funnel' ) ) );

		if ( ! $funnel->exists() || ! current_user_can( 'edit_funnel', $funnel->get_id() ) ) {
			wp_send_json_error( [ 'code' => 'not_allowed', 'message' => __( 'You can\'t edit this flow.', 'groundhogg' ) ] );
		}

		$refuse = function ( WP_Error $error ) use ( $funnel ) {
			wp_send_json_error( [
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'state'   => $this->get_editor_state( $funnel ),
			] );
		};

		// someone else is editing the flow
		$locked_by = check_lock( $funnel );

		if ( $locked_by ) {
			$refuse( new WP_Error( 'flow_locked', sprintf(
			/* translators: %s: the name of the user editing the flow */
				__( '%s is editing this flow, so your changes can\'t be saved.', 'groundhogg' ),
				get_userdata( $locked_by )->display_name
			) ) );
		}

		// changed since the editor last saw it, like in another tab
		$revision = $funnel->while_editing( function () use ( $funnel ) {
			return Get_Flow::revision( $funnel );
		} );

		if ( get_post_var( 'revision' ) && get_post_var( 'revision' ) !== $revision ) {
			$refuse( new WP_Error( 'flow_changed', __( 'The flow was changed somewhere else, like in another tab. It\'s been reloaded.', 'groundhogg' ) ) );
		}

		$operations = json_decode( get_post_var( 'operations', '[]' ), true );

		if ( ! is_array( $operations ) || empty( $operations ) ) {
			$refuse( new WP_Error( 'no_operations', __( 'Nothing to save.', 'groundhogg' ) ) );
		}

		$editor = new Flow_Operations( $funnel, true );
		$added  = $editor->apply_all_or_nothing( $operations );

		if ( is_wp_error( $added ) ) {
			$refuse( $added );
		}

		/**
		 * Runs after the funnel as been updated.
		 */
		do_action( 'groundhogg/admin/funnel/updated', $funnel );

		wp_send_json_success( array_merge( [
			'ids' => Flow_Operations::get_added_ids( $added ),
		], $this->get_editor_state( $funnel, $editor->get_touched() ) ) );
	}

	/**
	 * Publish, activate, deactivate, or revert the flow from the editor, which the abilities do too, see Flow_Changes.
	 *
	 * Posts `funnel`, `flow_action`, and `deleted_steps`, what to do with contacts waiting at deleted steps, like
	 * the abilities take them: [ { step, action: cancel|move, to } ].
	 * Responds with the editor's state, see get_editor_state(), or when refused the error's `code` and `message`.
	 */
	public function ajax_flow_action() {

		if ( ! verify_admin_ajax_nonce() ) {
			wp_send_json_error( [ 'code' => 'invalid_nonce', 'message' => __( 'Your session expired, reload the page.', 'groundhogg' ) ] );
		}

		$funnel = new Funnel( absint( get_post_var( 'funnel' ) ) );

		if ( ! $funnel->exists() || ! current_user_can( 'edit_funnel', $funnel->get_id() ) ) {
			wp_send_json_error( [ 'code' => 'not_allowed', 'message' => __( 'You can\'t edit this flow.', 'groundhogg' ) ] );
		}

		$refuse = function ( WP_Error $error ) {
			wp_send_json_error( [
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			] );
		};

		$unlocked = Flow_Changes::check_lock( $funnel );

		if ( is_wp_error( $unlocked ) ) {
			$refuse( $unlocked );
		}

		$choices = $funnel->while_editing( function () use ( $funnel ) {
			return Flow_Changes::get_choices( $funnel, (array) json_decode( get_post_var( 'deleted_steps', '[]' ), true ) );
		} );

		if ( is_wp_error( $choices ) ) {
			$refuse( $choices );
		}

		switch ( get_post_var( 'flow_action' ) ) {

			case 'publish':

				if ( ! $funnel->is_active() ) {
					$refuse( new WP_Error( 'not_active', __( 'Only active flows have changes to publish.', 'groundhogg' ) ) );
				}

				Flow_Changes::publish( $funnel, $choices );

				break;

			case 'activate':

				// steps deleted while inactive can't be published, so their contacts are handled and they're removed now
				Flow_Changes::remove_deleted_steps( $funnel, $choices );

				$funnel->update( [
					'status'       => 'active',
					'last_updated' => current_time( 'mysql' ),
				] );

				break;

			case 'deactivate':

				// unpublished changes are discarded, like the editor always has
				$funnel->uncommit();

				$funnel->update( [
					'status'       => 'inactive',
					'last_updated' => current_time( 'mysql' ),
				] );

				break;

			case 'revert':
				$funnel->uncommit();
				break;

			default:
				$refuse( new WP_Error( 'invalid_action', __( 'That\'s not something the flow can do.', 'groundhogg' ) ) );
		}

		/**
		 * Runs after the funnel as been updated.
		 */
		do_action( 'groundhogg/admin/funnel/updated', $funnel );

		wp_send_json_success( $this->get_editor_state( $funnel ) );
	}

	/**
	 * What the editor redraws the flow from after a save, see funnel-editor.js
	 *
	 * @param Funnel     $funnel
	 * @param int[]|null $island_ids the steps whose settings panels changed, or all of them
	 *
	 * @return array
	 */
	public function get_editor_state( Funnel $funnel, ?array $island_ids = null ) {

		return $funnel->while_editing( function () use ( $funnel, $island_ids ) {

			return [
				// the editor draws the canvas from these, see flow-canvas.js
				'canvas'          => $funnel->get_canvas_data(),
				// and the step types' parts of the settings panels
				'islands'         => (object) $funnel->get_settings_islands( $island_ids ),
				// encoded while editing, so the steps are the draft
				'funnel'          => json_decode( wp_json_encode( $funnel ), true ),
				'pending_deletes' => $this->get_pending_deletes( $funnel ),
				'step_references' => $this->get_step_references( $funnel ),
				// whether there's anything to publish, for the Publish Changes button
				'has_changes'     => $funnel->has_changes(),
				// changes when the steps do, the editor sends it back to catch changes made somewhere else
				'revision'        => Get_Flow::revision( $funnel ),
			];
		} );
	}

	/**
	 * Deleted steps that contacts are still waiting at, and the actions those contacts could be moved to
	 *
	 * @param Funnel $funnel
	 *
	 * @return array
	 */
	protected function get_pending_deletes( Funnel $funnel ) {

		$targets = $funnel->get_move_targets();
		$steps   = [];

		foreach ( $funnel->get_deleted_steps() as $step ) {

			$contacts = $funnel->count_pending_events( $step );

			if ( ! $contacts ) {
				continue;
			}

			// suggest the next action in the same branch, deleted steps keep their old order while the step that
			// took their place is renumbered to it, so that's the first remaining one with the same order or later
			$next = array_find( $targets, function ( Step $target ) use ( $step ) {
				return $target->branch === $step->branch && $target->get_order() >= $step->get_order();
			} );

			$steps[] = [
				'ID'       => $step->get_id(),
				'title'    => $step->get_title(),
				'contacts' => $contacts,
				'next'     => $next ? $next->get_id() : 0,
			];
		}

		return [
			'steps'   => $steps,
			'targets' => array_map( function ( Step $target ) {
				return [
					'ID'    => $target->get_id(),
					'title' => $target->get_title(),
				];
			}, $targets ),
		];
	}

	/**
	 * The step types the editor's add steps panel shows, triggers then actions then logic, by sub group
	 * Their icons are in Groundhogg.rawStepTypes
	 *
	 * @return array
	 */
	protected function get_step_picker() {

		$step_manager = Plugin::instance()->step_manager;

		$sub_groups = [];

		foreach ( $step_manager->sub_groups as $id => $name ) {
			$sub_groups[] = [
				'id'   => $id,
				'name' => wp_specialchars_decode( $name, ENT_QUOTES ),
			];
		}

		$types = [];

		foreach ( array_merge( $step_manager->get_benchmarks(), $step_manager->get_actions(), $step_manager->get_logic() ) as $step ) {

			if ( $step->is_legacy() && ! is_option_enabled( 'gh_show_legacy_steps' ) ) {
				continue;
			}

			// names and descriptions are mostly escaped already, the editor escapes them
			$types[] = [
				'type'        => $step->get_type(),
				'name'        => wp_specialchars_decode( $step->get_name(), ENT_QUOTES ),
				'description' => wp_specialchars_decode( $step->get_description(), ENT_QUOTES ),
				'group'       => $step->get_group(),
				'sub_group'   => $step->get_sub_group(),
				'premium'     => $step->is_premium() && ! is_pro_features_active(),
			];
		}

		return [
			'sub_groups' => $sub_groups,
			'types'      => $types,
		];
	}

	/**
	 * Which steps point at which, so the editor can stop steps that are used from being deleted
	 *
	 * @param Funnel $funnel
	 *
	 * @return array step ID => [ [ 'ID' => int, 'title' => string ], ... ] the steps pointing at it
	 */
	protected function get_step_references( Funnel $funnel ) {

		$map = $funnel->while_editing( function () use ( $funnel ) {
			return $funnel->get_step_references_map();
		} );

		return array_map( function ( $ids ) use ( $funnel ) {
			return array_map( function ( $id ) use ( $funnel ) {
				$step  = new Step( $id );
				$title = wp_strip_all_tags( $step->get_title() );

				if ( $step->get_funnel_id() !== $funnel->get_id() ) {
					/* translators: 1: the step, 2: the flow it's in */
					$title = sprintf( __( '%1$s (in %2$s)', 'groundhogg' ), $title, $step->get_funnel()->get_title() );
				}

				return [
					'ID'    => $id,
					'title' => $title,
				];
			}, $ids );
		}, $map );
	}

	/**
	 * What to do with contacts waiting at deleted steps, as chosen in the editor
	 *
	 * @return array
	 */
	protected function get_deleted_step_choices() {

		$choices = json_decode( get_post_var( '_deleted_steps' ), true );

		if ( ! is_array( $choices ) ) {
			return [];
		}

		$choices = array_map_keys( $choices, 'absint' );

		return array_map( function ( $choice ) {

			$result = [
				'action' => one_of( get_array_var( $choice, 'action' ), [ 'cancel', 'move' ] ),
				'to'     => absint( get_array_var( $choice, 'to' ) ),
			];

			$time = Flow_Changes::parse_run_time( get_array_var( $choice, 'date' ), get_array_var( $choice, 'time' ) );

			if ( $result['action'] === 'move' && $time && ! is_wp_error( $time ) ) {
				$result['time'] = $time;
			}

			return $result;
		}, array_filter( $choices, 'is_array' ) );
	}

	/**
	 * @return Funnel
	 */
	public function get_current_funnel() {
		return new Funnel( absint( get_request_var( 'funnel' ) ) );
	}

	/**
	 * Save the funnel
	 */
	public function process_edit() {

		if ( ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		$funnel_id = absint( get_request_var( 'funnel' ) );
		$funnel    = new Funnel( $funnel_id );

		if ( ! $funnel->exists() ) {
			wp_send_json_error();
		}

		// restore the prev state of the steps...
		// Undo/redo, the editor posts a snapshot of the steps from after an earlier quiet save. Deleted steps come back
		// by updating their row, which is why Step::delete() is a soft delete until the undo history is cleared
		if ( get_post_var( '_restore' ) ) {
			$funnel->restore( json_decode( get_post_var( '_restore' ), true ) ?: [] );

			return true;
		}

		if ( get_post_var( '_delete_step' ) ) {

			$step_id = absint( get_post_var( '_delete_step' ) );
			$step    = new Step( $step_id );

			if ( ! $step->exists() ) {
				wp_send_json_error();
			}

			// the steps in its branches are deleted too
			$can_delete = $funnel->while_editing( function () use ( $funnel, $step ) {
				return $funnel->can_delete_steps( array_merge( [ $step->get_id() ], $step->get_descendant_ids() ) );
			} );

			// the editor checks first, but other steps may have changed since, nothing else is saved so the step comes back
			if ( is_wp_error( $can_delete ) ) {
				return $can_delete;
			}

			// soft delete, it can still be undone, and contacts waiting at it are handled on Update or Activate
			$step->delete();
		}

		if ( get_post_var( '_lock_step' ) ) {
			$step_id = absint( get_post_var( '_lock_step' ) );
			// update directly to avoid the changes/commit feature
			db()->steps->update( $step_id, [ 'is_locked' => 1 ] );
		}

		if ( get_post_var( '_unlock_step' ) ) {
			$step_id = absint( get_post_var( '_unlock_step' ) );
			// update directly to avoid the changes/commit feature
			db()->steps->update( $step_id, [ 'is_locked' => 0 ] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked upstream
		if ( count( $_POST, COUNT_RECURSIVE ) >= intval( ini_get( 'max_input_vars' ) ) ) {
			return new WP_Error( 'post_too_big', _x( 'Your [max_input_vars] is too small for your funnel! You may experience odd behaviour and your funnel may not save correctly. Please <a target="_blank" href="http://www.google.com/search?q=increase+max_input_vars+php">increase your [max_input_vars] to at least double the current size.</a>.', 'notice', 'groundhogg' ) );
		}

		//get all the steps in the funnel.
		$step_ids = get_post_var( 'step_ids' );
		Step::increment_step_order( 0 );

		if ( empty( $step_ids ) ) {
			return new WP_Error( 'no_steps', 'Please add automation first.' );
		}

		$metaUpdates = get_post_var( 'metaUpdates' );
		$metaUpdates = json_decode( $metaUpdates, true ) ?: [];
		$metaUpdates = array_map_keys( $metaUpdates, 'absint' );

		$step = null;

		foreach ( $step_ids as $order => $stepId ) {

			// maybe creating a step
			if ( ! is_numeric( $stepId ) ) {

				$step_data = json_decode( $stepId, true );

				if ( ! $step_data ) {
					continue;
				}

				// we're copying another step
				if ( isset( $step_data['duplicate'] ) ) {

					$step_to_copy = new Step( absint( $step_data['duplicate'] ) );

					if ( ! $step_to_copy->exists() ) {
						continue;
					}

					$new = $step_to_copy->duplicate( [
						'step_status' => 'inactive', // must be inactive to start,
						'step_order'  => Step::increment_step_order(),
					] );

					continue;
				}

				// we're copying another step
				if ( isset( $step_data['copy'] ) ) {

					$step_to_copy = new Step( absint( $step_data['copy'] ) );

					if ( ! $step_to_copy->exists() ) {
						continue;
					}

					$new = $step_to_copy->duplicate( [
						'funnel_id'   => $funnel_id,
						'step_status' => 'inactive', // must be inactive to start,
						'step_order'  => Step::increment_step_order(),
						'branch'      => sanitize_key( $step_data['branch'] ),
					] );

					continue;
				}

				$step_data = array_apply_callbacks( $step_data, [
					'step_type' => function ( $value ) {
						return one_of( $value, Plugin::instance()->step_manager->get_types() );
					},
					'branch'    => 'sanitize_key',
				] );

				// type is not registered
				if ( ! Plugin::instance()->step_manager->type_is_registered( $step_data['step_type'] ) ) {
					continue;
				}

				$element = Plugin::instance()->step_manager->get_element( $step_data['step_type'] );

				$step = new Step();

				$step->create( [
					'funnel_id'   => $funnel_id,
					'step_title'  => $element->get_name(),
					'step_type'   => $element->get_type(),
					'step_group'  => $element->get_group(),
					'step_order'  => Step::increment_step_order(),
					'step_status' => 'inactive', // all steps added are by default inactive
					'branch'      => $step_data['branch']
				] );

				$schema = $element->get_settings_schema();

				foreach ( $schema as $setting => $setting_schema ) {
					if ( isset( $setting_schema['initial'] ) ) {
						$step->update_meta( $setting, $setting_schema['initial'] );
					}
				}

				continue;
			}

			$stepId = absint( $stepId );
			$step   = new Step( $stepId );

			if ( isset_not_empty( $metaUpdates, $stepId ) ) {
				$step->update_meta( $metaUpdates[ $stepId ] );
			}

			$step->save();
		}

		$funnel->set_step_levels();

		// activate the funnel
		if ( get_post_var( '_activate' ) ) {

			// steps deleted while inactive can't be committed, so handle their contacts and remove them now
			$funnel->resolve_deleted_step_events( $this->get_deleted_step_choices() );
			$funnel->remove_deleted_steps();

			$args['status']       = 'active';
			$args['last_updated'] = current_time( 'mysql' );
		}

		// deactivate the funnel
		if ( get_post_var( '_deactivate' ) ) {

			// changes were not committed, so let's delete them
			if ( ! get_post_var( '_commit' ) ) {
				$funnel->uncommit();
			}

			$args['status']       = 'inactive';
			$args['last_updated'] = current_time( 'mysql' );
		}

		// deleted uncommited changes
		if ( get_post_var( '_uncommit' ) ) {
			$funnel->uncommit();
		}

		if ( get_post_var( '_commit' ) && $funnel->is_active() ) {
			$args['last_updated'] = current_time( 'mysql' );
			$funnel->commit( $this->get_deleted_step_choices() );
		}

		$args['title'] = sanitize_text_field( get_post_var( 'funnel_title' ) );

		$funnel->update( $args );

		/**
		 * Runs after the funnel as been updated.
		 */
		do_action( 'groundhogg/admin/funnel/updated', $funnel );

		return true;

	}

	public function edit() {
		if ( ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		include __DIR__ . '/funnel-editor.php';
	}

	public function add() {
		if ( ! current_user_can( 'add_funnels' ) ) {
			$this->wp_die_no_access();
		}

		include __DIR__ . '/add-funnel.php';
	}

	public function view() {
		if ( ! class_exists( 'Funnels_Table' ) ) {
			include __DIR__ . '/funnels-table.php';
		}

		$funnels_table = new Funnels_Table();

		$funnels_table->views();

		$this->table_filters();
		$this->search_form();

		?>
        <form method="post" class="wp-clearfix">
			<?php $funnels_table->prepare_items(); ?>
			<?php $funnels_table->display(); ?>
        </form>
		<?php
	}

	public function add_to_funnel() {
		if ( ! current_user_can( 'edit_funnels' ) ) {
			$this->wp_die_no_access();
		}

		include __DIR__ . '/add-to-funnel.php';
	}

	public function page() {
		if ( $this->get_current_action() === 'edit' ) {
			$this->edit();

			return;
		}

		parent::page();
	}
}
