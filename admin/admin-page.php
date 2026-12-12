<?php

namespace Groundhogg\Admin;

use Groundhogg\DB\Query\Filters;
use Groundhogg\Plugin;
use Groundhogg\Pointers;
use Groundhogg\Supports_Errors;

use function Groundhogg\admin_page_url;
use function Groundhogg\base64_json_decode;
use function Groundhogg\base64_json_encode;
use function Groundhogg\create_object_from_type;
use function Groundhogg\dashicon_e;
use function Groundhogg\ensure_array;
use function Groundhogg\get_request_query;
use function Groundhogg\get_request_var;
use function Groundhogg\get_url_var;
use function Groundhogg\header_icon;
use function Groundhogg\html;
use function Groundhogg\is_white_labeled;
use function Groundhogg\isset_not_empty;

/**
 * Abstract Admin Page
 *
 * This is a base class for all admin pages
 *
 * @since       File available since Release 0.1
 * @subpackage  Admin
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Admin
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Admin_Page extends Supports_Errors {
	protected $screen_id;

	/**
	 * Page constructor.
	 */
	public function __construct() {

		$priority = apply_filters( 'groundhogg/admin/menu_priority', $this->get_priority(), $this );

		add_action( 'admin_menu', [ $this, 'register' ], $priority );

		if ( wp_doing_ajax() ) {
			$this->add_ajax_actions();
		}

		if ( $this->is_current_page() ) {

			$this->maybe_redirect_to_guided_setup();

			add_action( 'admin_enqueue_scripts', [ $this, 'scripts' ] );
			add_action( 'admin_enqueue_scripts', [ $this, 'script_action' ] ); // added for easier addons
			add_action( 'admin_enqueue_scripts', [ $this, 'register_pointers' ] );
			add_filter( 'admin_title', [ $this, 'admin_title' ], 10, 2 );

			add_filter( 'set-screen-option', [ $this, 'set_screen_options' ], 10, 3 );
			add_filter( "set_screen_option_{$this->get_slug()}_per_page", [
				$this,
				'set_screen_option_per_page',
			], 10, 3 );

			add_action( 'admin_init', [ $this, 'process_action' ] );

			$this->add_additional_actions();
		}
	}

	/**
	 * Redirect to the guided setup after installation
	 *
	 * @return void
	 */
	public function maybe_redirect_to_guided_setup() {

		if ( ! get_option( 'gh_force_to_setup' ) || ! current_user_can( 'manage_options' ) || is_white_labeled() ) {
			return;
		}

		// we only do it once.
		delete_option( 'gh_force_to_setup' );

		wp_safe_redirect( admin_page_url( 'gh_guided_setup' ) );
		exit;
	}

	/**
	 * Prevent notices from other plugins appearing on the edit funnel screen as the break the format.
	 */
	public function prevent_notices() {
		remove_all_actions( 'network_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
		remove_all_actions( 'admin_notices' );
	}

	/**
	 * Modify the tab title...
	 *
	 * @param $admin_title string
	 * @param $title       string
	 *
	 * @return mixed string
	 */
	public function admin_title( $admin_title, $title ) {
		return $admin_title;
	}

	/**
	 * Get the parent slug
	 *
	 * @return string
	 */
	protected function get_parent_slug() {
		return 'groundhogg';
	}

	/**
	 * Add Ajax actions...
	 *
	 * @return mixed
	 */
	abstract protected function add_ajax_actions();

	/**
	 * Adds additional actions.
	 *
	 * @return mixed
	 */
	abstract protected function add_additional_actions();

	/**
	 * Get the menu order between 1 - 99
	 *
	 * @return int
	 */
	public function get_priority() {
		return 10;
	}

	/**
	 * Get the page slug
	 *
	 * @return string
	 */
	abstract public function get_slug();

	/**
	 * Get the menu name
	 *
	 * @return string
	 */
	abstract public function get_name();

	/**
	 * The required minimum capability required to load the page
	 *
	 * @return string
	 */
	abstract public function get_cap();

	/**
	 * Get the item type for this page
	 *
	 * @return mixed
	 */
	abstract public function get_item_type();

	/**
	 * Adds an S
	 *
	 * @return string
	 */
	public function get_item_type_plural() {
		return $this->get_item_type() . 's';
	}

	/**
	 * Whether this page is the current page
	 *
	 * @return bool
	 */
	public function is_current_page() {
		// Return basic check to see if we are on the current page doing a normal request
		if ( ! wp_doing_ajax() ) {
			return get_request_var( 'page' ) === $this->get_slug();
		}

		return false;
	}

	/**
	 * Enqueue any scripts
	 */
	abstract public function scripts();

	public function script_action() {

		// we just gunna start using this everywhere
		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_style( 'groundhogg-admin-element' );

        if ( ! is_white_labeled() ){
	        wp_enqueue_script( 'groundhogg-admin-remote-notifications' );
        }

		/**
		 * To enqueue relates scripts for this page
		 *
		 * @param $page   Admin_Page the current page
		 * @param $action string the current action
		 */
		do_action( "groundhogg/admin/{$this->get_slug()}/scripts", $this, $this->get_current_action() );

		/**
		 * To enqueue related scripts for this page and specific action
		 *
		 * @param $page   Admin_Page
		 * @param $action string the current action
		 */
		do_action( "groundhogg/admin/{$this->get_slug()}/{$this->get_current_action()}/scripts", $this, $this->get_current_action() );
	}

	/**
	 * Register the page
	 */
	public function register() {

		$page = add_submenu_page(
			$this->get_parent_slug(),
			$this->get_name(),
			$this->get_name(),
			$this->get_cap(),
			$this->get_slug(),
			[ $this, 'page' ]
		);

		$this->screen_id = $page;

		add_action( 'load-' . $page, [ $this, 'help' ] );
		add_action( 'load-' . $page, [ $this, 'screen_options' ] );
	}

	/**
	 * Add some screen options
	 */
	public function screen_options() {

		$args = [
			'label'   => esc_html__( 'Per page', 'groundhogg' ),
			'default' => 20,
			'option' => $this->get_slug() . '_per_page',
		];


		if ( $this->get_current_action() === 'view' ) {
			add_screen_option( 'per_page', $args );
		}
	}

	/**
	 * @param $keep
	 * @param $option
	 * @param $value
	 *
	 * @return mixed
	 */
	public function set_screen_options( $keep, $option, $value ) {

		if ( $this->get_slug() . '_per_page' === $option ) {
			return $value;
		}

		return $keep;
	}

	/**
	 * Save screen option per page
	 *
	 * @param $keep
	 * @param $option
	 * @param $value
	 *
	 * @return mixed|void
	 */
	public function set_screen_option_per_page( $keep, $option, $value ) {
		return absint( $value );
	}

	/**
	 * Add any help items
	 *
	 * @return mixed
	 */
	abstract public function help();

	/**
	 * @return void
	 */
	public function register_pointers() {
		new Pointers( $this->get_pointers() );
	}

	/**
	 * @return array
	 */
	protected function get_pointers() {
		$pointers = [];

		if ( method_exists( $this, 'get_pointers_' . $this->get_current_action() ) ) {
			$pointers = call_user_func( [ $this, 'get_pointers_' . $this->get_current_action() ] );
		}

		return apply_filters( "groundhogg/admin/{$this->get_slug()}/{$this->get_current_action()}/pointers", $pointers );
	}

	/**
	 * Get the affected items on this page
	 *
	 * @return array|bool
	 */
	protected function get_items() {
		$items = get_request_var( $this->get_item_type(), null );

		if ( ! $items ) {
			return false;
		}

		return ensure_array( $items );
	}

	/**
	 * Put an object in exactly these campaigns, like the REST API does when it's given campaigns
	 *
	 * @param \Groundhogg\Base_Object $object
	 * @param int[]                   $campaign_ids
	 *
	 * @return void
	 */
	protected function set_campaigns( $object, array $campaign_ids ) {

		$campaign_ids = wp_parse_id_list( $campaign_ids );
		$has          = array_map( function ( $campaign ) {
			return $campaign->get_id();
		}, $object->get_related_objects( 'campaign' ) );

		foreach ( array_diff( $campaign_ids, $has ) as $campaign_id ) {
			$campaign = new \Groundhogg\Campaign( $campaign_id );

			if ( $campaign->exists() ) {
				$object->create_relationship( $campaign );
			}
		}

		foreach ( array_diff( $has, $campaign_ids ) as $campaign_id ) {
			$object->delete_relationship( new \Groundhogg\Campaign( $campaign_id ) );
		}
	}

	/**
	 * The campaigns an object is in, for a quick edit's campaign picker
	 *
	 * @param \Groundhogg\Base_Object $object
	 *
	 * @return array[] [ id, text ]
	 */
	protected function get_campaign_options( $object ): array {
		return array_values( array_map( function ( $campaign ) {
			return [
				'id'   => $campaign->get_id(),
				'text' => $campaign->get_name(),
			];
		}, $object->get_related_objects( 'campaign' ) ) );
	}

	/**
	 * @param $action
	 *
	 * @return bool
	 */
	protected function current_action_is( $action ) {

		// Support array
		if ( is_array( $action ) ) {
			return in_array( $this->get_current_action(), $action );
		}

		return $this->get_current_action() === $action;
	}

	/**
	 * Get the current action
	 *
	 * @return bool|string
	 */
	protected function get_current_action() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- handled upstream
		if ( ! empty( $_REQUEST['filter_action'] ) ) {
			return false;
		}

		if ( isset( $_REQUEST['action'] ) && $_REQUEST['action'] != - 1 ) {
			return sanitize_text_field( get_request_var( 'action' ) );
		}

		if ( isset( $_REQUEST['action2'] ) && $_REQUEST['action2'] != - 1 ) {
			return sanitize_text_field( get_request_var( 'action2' ) );
		}

		return 'view';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Get the previous action
	 *
	 * @return mixed
	 */
	protected function get_previous_action() {
		$action = get_transient( 'gh_last_action' );

		delete_transient( 'gh_last_action' );

		return $action;
	}

	/**
	 * Get the screen title
	 */
	protected function get_title() {
		return $this->get_name();
	}

	/**
	 * @return mixed
	 */
	public function get_screen_id() {
		return $this->screen_id;
	}

	/**
	 * Verify that the current user can perform the action
	 *
	 * @return bool
	 */
	protected function verify_action() {
		if ( ! get_request_var( '_wpnonce' ) || ! current_user_can( $this->get_cap() ) ) {
			return false;
		}

		$nonce = get_request_var( '_wpnonce' );

		$checks = [
			wp_verify_nonce( $nonce ),
			wp_verify_nonce( $nonce, $this->get_current_action() ),
			wp_verify_nonce( $nonce, sprintf( 'bulk-%s', $this->get_item_type_plural() ) ),
		];

		return in_array( true, $checks );
	}

	/**
	 * Whether a method named by the request (from the action or the tab) may be called to display the page.
	 *
	 * page() dispatches to a method named by $_REQUEST['action'], and process_action() is the only place that
	 * checks the nonce. Without this guard, ?action=process_delete reached Contacts_Page::process_delete()
	 * from page() with no nonce at all (CSRF). Handlers, AJAX callbacks and the page's own plumbing are never
	 * views, so they are refused here. PHP method names are case-insensitive, so the checks are too.
	 *
	 * @param string $method
	 *
	 * @return bool
	 */
	protected function is_view_method( $method ) {

		if ( ! is_string( $method ) || $method === '' || ! method_exists( $this, $method ) ) {
			return false;
		}

		$method = strtolower( $method );

		if ( $method === 'view' ) {
			return true;
		}

		if ( str_starts_with( $method, 'process_' )
		     || str_ends_with( $method, '_process' )
		     || str_starts_with( $method, 'ajax_' )
		     || str_starts_with( $method, '__' ) ) {
			return false;
		}

		// page(), process_action(), scripts(), register() and the rest of the base classes aren't views
		if ( method_exists( Admin_Page::class, $method ) || method_exists( Tabbed_Admin_Page::class, $method ) ) {
			return false;
		}

		// Views are public, non-static and take no arguments. Anything else is a helper, like
		// Funnels_Page::update_funnels_status( $status ), and must not run from ?action= without a nonce.
		// Optional parameters count too: import_funnel( $import = [] ) would create an empty flow.
		try {
			$ref = new \ReflectionMethod( $this, $method );
		} catch ( \ReflectionException $e ) {
			return false;
		}

		if ( ! $ref->isPublic() || $ref->isStatic() || $ref->getNumberOfParameters() > 0 ) {
			return false;
		}

		return true;
	}

	/**
	 * Die if no access
	 */
	protected function wp_die_no_access() {

		if ( wp_doing_ajax() ) {
			wp_send_json_error( esc_html__( 'Invalid permissions.', 'groundhogg' ) );
		}

		wp_die( esc_html__( 'Invalid permissions.', 'groundhogg' ), 'No Access!' );
	}

	/**
	 * Output a search form
	 *
	 * @param        $title
	 * @param string $name
	 */
	protected function search_form( $title = false, $name = 's' ) {

		if ( $title === false ) {
			/* translators: %s: plural of an object type being searched */
			$title = sprintf( __( 'Search %s', 'groundhogg' ), $this->get_name() );
		}

		if ( method_exists( $this, 'get_current_tab' ) ) {
			?>
            <div style="margin-top: 10px"></div><?php
		}

		?>
        <form method="get" class="search-form">
	        <?php html()->hidden_GET_inputs( true ); ?>

	        <?php if ( $this->has_table_filters ) { $this->table_filters_input(); } ?>
            <label class="screen-reader-text" for="gh-post-search-input"><?php echo esc_html( $title ); ?>:</label>
            <div style="float: right" class="gh-input-group space-below-10">
                <input type="search" id="gh-post-search-input" name="<?php echo esc_attr( $name ) ?>"
                       value="<?php echo esc_attr( get_request_var( $name ) ); ?>">
                <button type="submit" id="search-submit" class="gh-button primary small">
		            <?php esc_html_e( 'Search', 'groundhogg' ); ?>
                </button>
            </div>
        </form>
		<?php
	}

	/**
	 * Output the hidden input the table filters write into, unless hidden_GET_inputs() already output one.
	 * A previous search submits an empty include_filters, so the check must be on presence, not on a truthy value,
	 * otherwise there are two inputs with the same name and the empty one wins on submit.
	 */
	protected function table_filters_input() {

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checking presence
		if ( isset( $_GET['include_filters'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
		echo html()->input( [
			'type' => 'hidden',
			'name' => 'include_filters',
		] );
	}

	protected function filters_search_form() {
		?>
        <form method="get" class="search-form">
	        <?php html()->hidden_GET_inputs( true ); ?>
	        <?php $this->table_filters_input(); ?>
            <input type="hidden" name="page" value="<?php echo esc_attr( get_request_var( 'page' ) ); ?>">
            <div style="float: right" class="gh-input-group space-below-10">
                <button type="submit" id="search-submit"
                        class="gh-button primary small"><?php esc_html_e( 'Search', 'groundhogg' ); ?></button>
            </div>
        </form>
		<?php
	}

	/**
	 * Whether this page has table filters
	 *
	 * @var bool
	 */
	protected $has_table_filters = false;

	protected function table_filters() {

		$this->has_table_filters = true;

		?>
        <div class="wp-clearfix"></div>
        <div id="table-filters"></div>
		<?php
	}

	/**
	 * Enqueue the table filters
	 *
	 * Besides the filters the JS registers itself, $config can have:
	 * - stringColumns, numberColumns: [ column => label ]
	 * - selectColumns: [ column => [ label, [ value => label ] ] ]
	 * - dateColumns, futureDateColumns, pastDateColumns: [ column => label ]
	 * - columnVars: [ var => callable( $value, array $query ) ], see get_column_var_filters()
	 * - legacyFilters: [ type => callable( array $filter ) ], the filter that replaced a filter of that type
	 *
	 * @param array $config
	 *
	 * @return void
	 */
	protected function enqueue_table_filters( $config = [] ) {

		$this->has_table_filters = true;

		$filters = get_url_var( 'include_filters', base64_json_encode( [] ) );
		$filters = Filters::sanitize( base64_json_decode( $filters ) ?: [] );

		wp_enqueue_style( 'groundhogg-admin-filters' );
		wp_enqueue_script( 'groundhogg-admin-filters' );

		$configDefaults = [
			'id'      => 'table-filters',
			'name'    => $this->get_name(),
			'group'   => 'table',
			'filters' => $filters,
		];

		$config  = array_merge( $configDefaults, $config );
		$filters = $config['filters'];

		// a filter that was replaced by another, from an old link or bookmark, shows as the new one
		$legacy_filters  = $config['legacyFilters'] ?? [];
		$replaced_legacy = false;

		unset( $config['legacyFilters'] );

		if ( ! empty( $legacy_filters ) ) {
			$filters = array_map( function ( $group ) use ( $legacy_filters, &$replaced_legacy ) {
				return array_map( function ( $filter ) use ( $legacy_filters, &$replaced_legacy ) {

					$type = $filter['type'] ?? '';

					if ( ! isset( $legacy_filters[ $type ] ) || ! is_callable( $legacy_filters[ $type ] ) ) {
						return $filter;
					}

					$replaced_legacy = true;

					return call_user_func( $legacy_filters[ $type ], $filter );
				}, $group );
			}, $filters );

			$filters = Filters::sanitize( $filters );
		}

		// a link to the table filtered by a column, like from_profile=default, shows that as a filter
		[ $column_filters, $column_vars ] = $this->get_column_var_filters( $config );

		if ( ! empty( $column_filters ) ) {
			$column_filters = Filters::sanitize( $column_filters );

			// the column filters apply to every OR group
			$filters = empty( $filters ) ? [ $column_filters ] : array_map( function ( $group ) use ( $column_filters ) {
				return array_merge( $group, $column_filters );
			}, $filters );
		}

		$config['filters'] = $filters;
		// the JS takes these out of the search form, the filters have them now
		$config['columnVars'] = $column_vars;
		// the search form submits the filters as they are here, not as they were in the URL
		$config['rewriteFilters'] = ! empty( $column_vars ) || $replaced_legacy;

		wp_add_inline_script( 'groundhogg-admin-filters', 'var GroundhoggTableFilters = ' . wp_json_encode( $config ), 'before' );
	}

	/**
	 * The table filters for the column vars in the URL, like ?from_profile=default
	 *
	 * The table applies a column var itself, but without this it doesn't show in the table filters, and the search
	 * form keeps it even after the filter is taken off.
	 *
	 * A var is translated by the callable for it in $config['columnVars'], called with the var's value and the
	 * request query. It returns the filter, an empty array when another var's filter covers it (like step_id with
	 * funnel_id), or null to leave the var as it is. The columns of stringColumns, numberColumns and selectColumns are
	 * translated to their own filter when the value is one value.
	 *
	 * @param array $config the table filters config
	 *
	 * @return array [ filters, the vars they're from ]
	 */
	protected function get_column_var_filters( array $config ): array {

		$query       = get_request_query();
		$translators = $config['columnVars'] ?? [];

		$equals = function ( $column ) {
			return function ( $value ) use ( $column ) {
				return is_scalar( $value ) ? [ 'type' => $column, 'compare' => 'equals', 'value' => (string) $value ] : null;
			};
		};

		foreach ( array_keys( array_merge( $config['stringColumns'] ?? [], $config['numberColumns'] ?? [] ) ) as $column ) {
			$translators += [ $column => $equals( $column ) ];
		}

		foreach ( array_keys( $config['selectColumns'] ?? [] ) as $column ) {
			$translators += [
				$column => function ( $value ) use ( $column ) {
					return is_scalar( $value ) ? [ 'type' => $column, 'value' => (string) $value ] : null;
				}
			];
		}

		$filters = [];
		$vars    = [];

		foreach ( $translators as $var => $translate ) {

			if ( ! isset( $query[ $var ] ) || $query[ $var ] === '' || ! is_callable( $translate ) ) {
				continue;
			}

			$filter = call_user_func( $translate, $query[ $var ], $query );

			if ( ! is_array( $filter ) ) {
				continue;
			}

			$vars[] = $var;

			if ( ! empty( $filter ) ) {
				$filters[] = $filter;
			}
		}

		return [ $filters, $vars ];
	}

	/**
	 * Translates ?related[ID]=1&related[type]=campaign, which the campaigns column links to, to the campaigns filter
	 *
	 * @param mixed $related
	 *
	 * @return array|null
	 */
	public static function related_campaign_filter( $related ) {

		if ( ! is_array( $related ) || ( $related['type'] ?? '' ) !== 'campaign' || ! absint( $related['ID'] ?? 0 ) ) {
			return null;
		}

		return [
			'type'      => 'campaigns',
			'campaigns' => [ absint( $related['ID'] ) ],
		];
	}

	/**
	 * Process the given action
	 */
	public function process_action() {

		if ( ! $this->get_current_action() || ! $this->verify_action() ) {
			return;
		}

		$base_url = remove_query_arg( [ '_wpnonce', 'action', 'process_queue' ], wp_get_referer() );

		$func = sprintf( 'process_%s', $this->get_current_action() );

		$exitCode = null;

		$action_or_filter = "groundhogg/admin/{$this->get_slug()}/process/{$this->get_current_action()}";

		if ( method_exists( $this, $func ) ) {
			$exitCode = call_user_func( [ $this, $func ] );
		} else if ( has_filter( $action_or_filter ) ) {
			$exitCode = apply_filters( $action_or_filter, $exitCode );
		}

		set_transient( 'groundhogg_last_action', $this->get_current_action(), 30 );

		if ( is_wp_error( $exitCode ) ) {
			$this->add_notice( $exitCode );

			return;
		}

		if ( is_string( $exitCode ) && esc_url_raw( $exitCode ) ) {
			wp_redirect( $exitCode );
			exit();
		}

		// Return to self if true response.
		if ( $exitCode === true ) {
			return;
		}

		// IF NULL return to main table
		$items = $this->get_items();

		if ( ! empty( $items ) ) {
			$base_url = add_query_arg( 'ids', urlencode( implode( ',', $this->get_items() ) ), $base_url );
		}

		wp_safe_redirect( $base_url );
		die();
	}

	public function process_remove_relationship() {

		$primary_object_type   = get_request_var( 'primary_object_type' );
		$primary_object_id     = absint( get_request_var( 'primary_object_id' ) );
		$secondary_object_type = get_request_var( 'secondary_object_type' );
		$secondary_object_id   = absint( get_request_var( 'secondary_object_id' ) );

		$primary_object   = create_object_from_type( $primary_object_id, $primary_object_type );
		$secondary_object = create_object_from_type( $secondary_object_id, $secondary_object_type );

		if ( ! current_user_can( "edit_$primary_object_type", $primary_object ) ) {
			$this->wp_die_no_access();
		}

		$primary_object->delete_relationship( $secondary_object );

		$this->add_notice( 'success', esc_html__( 'Relationship removed', 'groundhogg' ) );

		return $primary_object->admin_link();
	}

	/**
	 * Get an array of links => titles for page title actions
	 *
	 * @return array[]
	 */
	protected function get_title_actions() {
		return [
			[
				'link'   => $this->admin_url( [ 'action' => 'add' ] ),
				'action' => esc_html__( 'Add New', 'groundhogg' ),
				'target' => '_self',
			],
		];
	}

	/**
	 * Output the title actions
	 */
	protected function do_title_actions() {
		$actions = apply_filters( "groundhogg/admin/{$this->get_slug()}/{$this->get_current_action()}/title_actions", $this->get_title_actions() );

		foreach ( $actions as $action ):

			$action = wp_parse_args( $action, [
				'link'    => admin_url(),
				'action'  => esc_html__( 'Add New', 'groundhogg' ),
				'target'  => '_self',
				'id'      => '',
				'classes' => '',
			] );

			html( 'a', [
				'class'  => 'page-title-action aria-button-if-js gh-button secondary' . $action['classes'],
				'target' => $action['target'],
				'href'   => $action['link'],
				'id'     => $action['id'],
			], $action['action'] );

		endforeach;

	}

	/**
	 * Output the basic view.
	 *
	 * @return mixed
	 */
	abstract public function view();


	/**
	 * Display the title and dependent action include the appropriate page content
	 */
	public function page() {

		do_action( "groundhogg/admin/{$this->get_slug()}/before" );

		?>
        <div id="<?php echo esc_attr( $this->get_slug() . '-header' ); ?>" class="gh-header admin-page-header is-sticky no-padding display-flex flex-start" style="margin-left:-20px;padding-right: 20px">
			<?php header_icon(); ?>
            <h1><?php echo esc_html( $this->get_title() ); ?></h1>
	        <?php html()->license_nags(); ?>
	        <?php html()->review_nag_button(); ?>
            <?php html()->notifications_button(); ?>
			<?php $this->do_title_actions(); ?>
        </div>
        <script>
          const pageHeader = document.getElementById('<?php echo esc_attr( $this->get_slug() . '-header' ) ?>')
          const parent = pageHeader.parentElement // Get the parent element

          if (parent) {
            parent.prepend(pageHeader) // Move the element to the first child position
          }
        </script>
        <div class="wrap">
            <div id="notices">
				<?php Plugin::instance()->notices->notices(); ?>
            </div>
            <hr class="wp-header-end">
			<?php

			if ( $this->is_view_method( $this->get_current_action() ) ) {
				call_user_func( [ $this, $this->get_current_action() ] );
			} else if ( has_action( "groundhogg/admin/{$this->get_slug()}/display/{$this->get_current_action()}" ) ) {
				do_action( "groundhogg/admin/{$this->get_slug()}/display/{$this->get_current_action()}", $this );
			} else {
				call_user_func( [ $this, 'view' ] );
			}

			?>
        </div>
		<?php

		do_action( "groundhogg/admin/{$this->get_slug()}/after" );
	}

	/**
	 * Get the admin url with the given query string.
	 *
	 * @param string|array $query
	 *
	 * @return string
	 */
	public function admin_url( $query = [] ) {
		$base = add_query_arg( [ 'page' => $this->get_slug() ], admin_url( 'admin.php' ) );

		if ( empty( $query ) ) {
			return $base;
		}

		$url = $base;

		if ( is_array( $query ) ) {
			$url = add_query_arg( $query, $base );
		}

		if ( is_string( $query ) ) {
			$url = $base . '&' . $query;
		}

		return $url;
	}

	/**
	 * Adds an admin notice
	 *
	 * @param string $code
	 * @param string $message
	 * @param string $type
	 * @param bool   $cap
	 */
	protected function add_notice( $code = '', $message = '', $type = 'success', $cap = false ) {
		if ( ! $cap ) {
			$cap = $this->get_cap();
		}

		Plugin::instance()->notices->add( $code, $message, $type, $cap );
	}

	/**
	 * Removes an admin notice
	 *
	 * @param string $code
	 */
	protected function remove_notice( $code = '' ) {
		Plugin::instance()->notices->remove( $code );
	}

	/**
	 * Output any notices...
	 */
	protected function notices() {
		Plugin::instance()->notices->notices();
	}

	/**
	 * Send any response data to the given ajax request
	 *
	 * @param array $data
	 *
	 * @return bool|void
	 */
	protected function send_ajax_response( $data = [] ) {
		if ( ! wp_doing_ajax() ) {
			return;
		}

		if ( ! is_array( $data ) ) {
			$data = (array) $data;
		}

		//		ob_start();

		wp_send_json_success( $data );
	}

	/**
	 * Default process view
	 */
	public function process_view() {
		$paged = get_request_var( 'paged', 1 );

		return add_query_arg( 'paged', $paged, wp_get_referer() );
	}
}
