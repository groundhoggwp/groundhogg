<?php

namespace Groundhogg\Admin\Settings;

use Groundhogg\Admin\Admin_Page;
use Groundhogg\Admin\Card_Sections;
use Groundhogg\Admin\User\Admin_User;
use Groundhogg\Api\V3\Base;
use Groundhogg\Api\V4\Base_Api;
use Groundhogg\Extension;
use Groundhogg\Extension_Upgrader;
use Groundhogg\HTML;
use Groundhogg\License_Manager;
use Groundhogg\Mailhawk;
use Groundhogg\Plugin;
use Groundhogg\Tag_Mapping;
use Groundhogg_Email_Services;
use WP_Error;
use function Groundhogg\action_input;
use function Groundhogg\admin_page_url;
use function Groundhogg\array_any;
use function Groundhogg\get_array_var;
use function Groundhogg\get_hostname;
use function Groundhogg\get_master_license;
use function Groundhogg\get_post_var;
use function Groundhogg\get_request_var;
use function Groundhogg\get_url_var;
use function Groundhogg\get_valid_contact_tabs;
use function Groundhogg\has_constant_support;
use function Groundhogg\header_icon;
use function Groundhogg\html;
use function Groundhogg\is_option_enabled;
use function Groundhogg\is_staging_environment;
use function Groundhogg\is_white_labeled;
use function Groundhogg\isset_not_empty;
use function Groundhogg\kses_e;
use function Groundhogg\managed_page_url;
use function Groundhogg\maybe_get_option_from_constant;
use function Groundhogg\notices;
use function Groundhogg\white_labeled_name;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin Settings
 *
 * This  is your fairly typical settings page.
 * It's a BIT of a mess, but I digress.
 *
 * @since       File available since Release 0.1
 * @subpackage  Admin/Settings
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Admin
 */
class Settings_Page extends Admin_Page {

	protected function add_ajax_actions() {
		// installs MailHawk from the email settings
		Mailhawk::instance();
	}

	// UNUSED FUNCTIONS

	public function help() {
	}

	public function scripts() {
		wp_enqueue_script( 'groundhogg-admin-data' );
		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_style( 'groundhogg-admin-element' );
//		wp_enqueue_style( 'groundhogg-admin-extensions' );

		if ( get_url_var( 'tab' ) === 'email' ) {
			wp_enqueue_script( 'groundhogg-admin-form-fields-editor' );

			$fields = [
				'gh_custom_profile_fields'    => get_option( 'gh_custom_profile_fields', [] ),
				'gh_custom_preference_fields' => get_option( 'gh_custom_preference_fields', [] )
			];

			wp_add_inline_script( 'groundhogg-admin-form-fields-editor', "const CustomFields = " . wp_json_encode( $fields ), 'before' );
		}
	}

	/**
	 * Settings_Page constructor.
	 */
	public function __construct() {
		$this->add_additional_actions();
		parent::__construct();
	}

	protected function add_additional_actions() {
		add_action( 'admin_init', array( $this, 'init_defaults' ) );
		add_action( 'admin_init', array( $this, 'register_sections' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( "groundhogg/admin/settings/api_tab/after_form", [ $this, 'application_passwords' ], 5 );
		add_action( "groundhogg/admin/settings/api_tab/after_form", [ $this, 'api_routes' ], 10 );
		add_action( "groundhogg/admin/settings/api_tab/after_form", [ $this, 'api_keys_table' ], 15 );
		add_action( "groundhogg/admin/settings/api_tab/after_form", [ $this, "api_sections_open" ], 1 );
		add_action( "groundhogg/admin/settings/api_tab/after_form", [ $this, "api_sections_close" ], 99 );
		add_filter( 'groundhogg/command_palette/commands', [ $this, 'command_palette_commands' ] );

		Incoming_Messages::init();
	}

	public function get_slug() {
		return 'gh_settings';
	}

	public function get_name() {
		return _x( 'Settings', 'page_title', 'groundhogg' );
	}

	public function get_title() {
		/* translators: %s: the plugin/brand name */
		return sprintf( esc_html__( "%s Settings", 'groundhogg' ), esc_html( white_labeled_name() ) );
	}

	/**
	 * The page is open to anyone who can use Groundhogg, for the Me tab, every other tab needs a cap of its own
	 *
	 * @see Settings_Page::tab_cap()
	 *
	 * @return string
	 */
	public function get_cap() {
		return 'view_contacts';
	}

	/**
	 * The capability needed to see a tab, tabs that don't name one are for administrators
	 *
	 * @param array|null $tab
	 *
	 * @return string
	 */
	private function tab_cap( $tab ) {
		return get_array_var( $tab, 'cap' ) ?: 'manage_options';
	}

	/**
	 * Anyone else than an administrator can only save their own settings from this page
	 */
	public function process_action() {

		if ( ! current_user_can( 'manage_options' ) && $this->get_current_action() !== 'save_me' ) {
			return;
		}

		parent::process_action();
	}

	public function get_item_type() {
		return null;
	}

	public function get_priority() {
		return 110;
	}

	protected function get_title_actions() {
		return [];
	}

	/**
	 * A list of the settings tabs
	 *
	 * @var array
	 */
	private $tabs;

	/**
	 * A list of tab sections
	 *
	 * @var array
	 */
	private $sections;

	/**
	 * A list of all the settings
	 *
	 * @var array
	 */
	private $settings;


	/**
	 * Init the default settings & sections.
	 */
	public function init_defaults() {
		$this->tabs     = $this->get_default_tabs();
		$this->sections = $this->get_default_sections();
		$this->settings = $this->get_default_settings();

		do_action( 'groundhogg/admin/settings/init_defaults', $this );
	}

	public function screen_options() {
	}

	/**
	 * The application password that was just generated, shown once and never stored
	 *
	 * @var array|null
	 */
	private $new_application_password = null;

	/**
	 * Build the value for a Basic auth header from a username and an application password
	 *
	 * WordPress ignores the spaces in application passwords, so they are stripped from the token.
	 *
	 * @param string $username
	 * @param string $password
	 *
	 * @return string
	 */
	public static function basic_auth_token( string $username, string $password ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- building an auth header, not obfuscating
		return base64_encode( $username . ':' . preg_replace( '/[^a-z\d]/i', '', $password ) );
	}

	/**
	 * Display the application password generator, the recommended way of authenticating with the REST API
	 */
	public function application_passwords() {

		$new      = $this->new_application_password;
		$user_id  = get_current_user_id();
		$base_url = rest_url( Base_Api::NAME_SPACE );

		?>
		<?php Card_Sections::section_start(
			__( 'Application Passwords', 'groundhogg' ),
			__( 'Application passwords are the best way to connect external applications to the REST API. They use standard Basic authentication, can be revoked individually, and never expose your real WordPress password.', 'groundhogg' ),
			'<span class="pill green">' . esc_html__( 'Recommended', 'groundhogg' ) . '</span>'
		); ?>
        <div class="gh-settings-section-intro">
		<?php

		if ( ! wp_is_application_passwords_available() ) {
			?>
            <div class="notice notice-warning inline" style="max-width: 900px;">
                <p><?php esc_html_e( 'Application passwords are not available on this site. WordPress requires a secure (HTTPS) connection to use them, and they may have been disabled by another plugin.', 'groundhogg' ); ?></p>
            </div>
			<?php
			echo '</div>';
			Card_Sections::section_end();

			return;
		}

		if ( $new ):
			$header = 'Authorization: Basic ' . $new['token'];
			?>
            <div class="gh-panel outlined" style="max-width: 900px; margin-bottom: 20px;">
                <div class="inside">
                    <p style="margin-top: 0;">
                        <b><?php
							/* translators: %s: the username the application password belongs to */
							echo esc_html( sprintf( __( 'Application password created for %s.', 'groundhogg' ), $new['username'] ) ); ?></b>
						<?php esc_html_e( 'Copy it now, it will not be shown again.', 'groundhogg' ); ?>
                    </p>
					<?php

					html()->start_form_table();

					html()->start_row();
					html()->th( esc_html__( 'Authentication token', 'groundhogg' ) );
					html()->td( [
						html()->input( [
							'class'    => 'code input large-text',
							'readonly' => true,
							'value'    => $new['token'],
							'onfocus'  => 'this.select()'
						] ),
						html()->description( esc_html__( 'The username and application password encoded for Basic authentication. Use this for services that ask for an API key or token instead of a username and password.', 'groundhogg' ) ),
					] );
					html()->end_row();

					html()->start_row();
					html()->th( esc_html__( 'Authorization header', 'groundhogg' ) );
					html()->td( [
						html()->input( [
							'class'    => 'code input large-text',
							'readonly' => true,
							'value'    => $header,
							'onfocus'  => 'this.select()'
						] ),
					] );
					html()->end_row();

					html()->start_row();
					html()->th( esc_html__( 'Username', 'groundhogg' ) );
					html()->td( html()->input( [
						'class'    => 'code input regular-text',
						'readonly' => true,
						'value'    => $new['username'],
						'onfocus'  => 'this.select()'
					] ) );
					html()->end_row();

					html()->start_row();
					html()->th( esc_html__( 'Application password', 'groundhogg' ) );
					html()->td( [
						html()->input( [
							'class'    => 'code input regular-text',
							'readonly' => true,
							'value'    => $new['password'],
							'onfocus'  => 'this.select()'
						] ),
						html()->description( esc_html__( 'For services that ask for a username and password.', 'groundhogg' ) ),
					] );
					html()->end_row();

					html()->end_form_table();

					?>
                    <p class="description"><?php esc_html_e( 'Example request:', 'groundhogg' ); ?></p>
                    <pre style="overflow-x: auto;"><?php echo esc_html( sprintf( 'curl -H "%s" %s', $header, $base_url ) ); ?></pre>
                </div>
            </div>
		<?php endif; ?>

        <form id="application-password-generate-form" method="post"
              action="<?php echo esc_url( admin_url( 'admin.php?page=gh_settings&tab=api_tab' ) ); ?>">
			<?php action_input( 'create_application_password', true, true ); ?>
            <div class="gh-input-group">
				<?php html( [
					html()->input( [
						'name'        => 'application_password_name',
						'id'          => 'application_password_name',
						'placeholder' => esc_attr__( 'Application name, e.g. Zapier', 'groundhogg' ),
						'required'    => true,
					] ),
					html()->dropdown_owners( [
						'option_none' => false,
						'name'        => 'user_id',
						'id'          => 'application_password_user_id',
						'selected'    => $user_id,
					] ),
					html()->button( [
						'class' => 'gh-button primary',
						'text'  => esc_html__( 'Generate application password', 'groundhogg' ),
						'type'  => 'submit',
					] )
				] ); ?>
            </div>
        </form>
        <p class="description" style="max-width: 900px;">
			<?php
			printf(
			/* translators: %s: link to the user profile */
				esc_html__( 'To see or revoke existing application passwords, visit the %s.', 'groundhogg' ),
				'<a href="' . esc_url( admin_url( 'profile.php#application-passwords-section' ) ) . '">' . esc_html__( 'application passwords section of your profile', 'groundhogg' ) . '</a>'
			); ?>
        </p>
        </div>
		<?php

		Card_Sections::section_end();
	}

	/**
	 * Generate an application password for a user and keep it in memory so it can be shown once
	 *
	 * @return true|WP_Error
	 */
	public function process_create_application_password() {

		if ( ! current_user_can( 'manage_options' ) ) {
			$this->wp_die_no_access();
		}

		$user_id = absint( get_post_var( 'user_id', get_current_user_id() ) );
		$name    = sanitize_text_field( get_post_var( 'application_password_name' ) );

		if ( empty( $name ) ) {
			return new WP_Error( 'error', __( 'Please provide a name for the application.', 'groundhogg' ) );
		}

		$user = get_userdata( $user_id );

		if ( ! $user || ! current_user_can( 'edit_user', $user_id ) ) {
			return new WP_Error( 'error', __( 'You are not allowed to create application passwords for this user.', 'groundhogg' ) );
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error( 'error', __( 'Application passwords are not available for this user.', 'groundhogg' ) );
		}

		foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $existing ) {
			if ( strcasecmp( $existing['name'], $name ) === 0 ) {
				return new WP_Error( 'error', __( 'An application password with that name already exists for this user.', 'groundhogg' ) );
			}
		}

		$created = \WP_Application_Passwords::create_new_application_password( $user_id, [ 'name' => $name ] );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		[ $password ] = $created;

		$this->new_application_password = [
			'username' => $user->user_login,
			'password' => $password,
			'token'    => self::basic_auth_token( $user->user_login, $password ),
		];

		$this->add_notice( 'success', __( 'Application password created!', 'groundhogg' ) );

		return true;
	}

	/**
	 * The cards of the API tab share a container, so they are spaced like the cards of the other tabs
	 */
	public function api_sections_open() {
		echo '<div class="gh-settings-sections">';
	}

	public function api_sections_close() {
		echo '</div>';
	}

	/**
	 * Display the API routes
	 */
	public function api_routes() {

		Card_Sections::section_start( __( 'REST API', 'groundhogg' ) );

		Card_Sections::row( __( 'API v4 Route', 'groundhogg' ), '', function () {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
			echo html()->input( [
				'class'    => 'code input regular-text',
				'readonly' => true,
				'value'    => rest_url( Base_Api::NAME_SPACE ),
				'onfocus'  => 'this.select()'
			] );
		}, html()->e( 'a', [
			'href' => admin_page_url( 'gh_tools', [ 'tab' => 'api' ] )
		], esc_html__( 'Test out the API in the new REST API Playground.', 'groundhogg' ) ) );

		Card_Sections::row( __( 'API v3 Route', 'groundhogg' ), '', function () {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated HTML
			echo html()->input( [
				'class'    => 'code input regular-text',
				'readonly' => true,
				'value'    => rest_url( Base::NAME_SPACE ),
				'onfocus'  => 'this.select()'
			] );
		} );

		Card_Sections::section_end();
	}

	/**
	 * display the API keys table
	 */
	public function api_keys_table() {
		$api_keys_table = new API_Keys_Table();
		$api_keys_table->prepare_items();

		Card_Sections::section_start(
			__( 'API Keys', 'groundhogg' ),
			'',
			'<span class="pill red">' . esc_html__( 'Deprecated', 'groundhogg' ) . '</span>'
		);

		?>
        <div class="gh-settings-section-intro">
            <div class="notice notice-warning inline" style="max-width: 900px; margin-top: 0;">
                <p><?php esc_html_e( 'API keys are deprecated. Existing keys continue to work, but new integrations should use an application password instead.', 'groundhogg' ); ?></p>
            </div>

            <form id="api-key-generate-form" method="post"
                  action="<?php echo esc_url( admin_url( 'admin.php?page=gh_settings&tab=api_tab' ) ); ?>">
				<?php action_input( 'create_api_key', true, true ); ?>
                <div class="gh-input-group">
					<?php html( [
						html()->dropdown_owners( [
							'option_none' => esc_html__( 'Select a user', 'groundhogg' ),
							'name'        => 'user_id',
							'id'          => 'user_id'
						] ),
						html()->button( [
							'class' => 'gh-button primary',
							'text'  => esc_html__( 'Generate new API key', 'groundhogg' ),
							'type'  => 'submit',
						] )
					] );

					?>
                </div>
            </form>

            <div style="max-width: 900px;"><?php
				$api_keys_table->display();
				?></div>
        </div>
		<?php

		Card_Sections::section_end();
	}

	public function view_extensions() {

        License_Manager::missing_licenses_notice();

        License_Manager::expired_licenses_notice();

		License_Manager::add_license_form();

        License_Manager::manage_licenses();
	}

	/**
	 * The profile settings of the current user, the same ones as on their WordPress profile
	 */
	public function view_me() {

		$user = wp_get_current_user();

		?>
        <form method="POST" enctype="multipart/form-data"
              action="<?php echo esc_url( admin_page_url( $this->get_slug(), [ 'tab' => 'me' ] ) ); ?>">
			<?php action_input( 'save_me', true, true ); ?>
			<?php Admin_User::instance()->fields_table( $user ); ?>
			<?php html( 'p', [], html()->button( [
				'text'  => esc_html__( 'Save Changes', 'groundhogg' ),
				'class' => 'gh-button primary',
				'type'  => 'submit',
				'id'    => 'primary-submit'
			] ) ); ?>
        </form>
		<?php
	}

	/**
	 * Save the profile settings of the current user
	 *
	 * @return true
	 */
	public function process_save_me() {

		if ( ! current_user_can( 'view_contacts' ) ) {
			$this->wp_die_no_access();
		}

		Admin_User::instance()->save_fields( get_current_user_id() );

		$this->add_notice( 'success', esc_html__( 'Your settings have been saved.', 'groundhogg' ) );

		return true;
	}

	/**
	 * When we submit the form but to the page not to options.php
	 */
	public function process_view() {

		if ( ! current_user_can( 'manage_options' ) ) {
			$this->wp_die_no_access();
		}
	}

	/**
	 * Generate a new api key
	 */
	public function process_create_api_key() {

		// No access
		if ( ! is_super_admin() ) {
			$this->wp_die_no_access();
		}

		$user_id = absint( get_post_var( 'user_id' ) );

		$has_key = get_user_meta( $user_id, 'wpgh_user_secret_key', true );

		if ( ! empty( $has_key ) ) {
			return new WP_Error( 'error', 'An API key has already been issued for this user.' );
		}

		if ( API_Keys_Table::generate_api_key( $user_id ) ) {
			$this->add_notice( 'success', 'API key created!' );

			return true;
		}

		return new WP_Error( 'error', 'Unable to generate API key.' );
	}

	/**
	 * Generate a new api key
	 */
	public function process_reissue_api_key() {

		// No access
		if ( ! is_super_admin() ) {
			$this->wp_die_no_access();
		}

		$user_id = absint( get_request_var( 'user_id' ) );

		if ( API_Keys_Table::generate_api_key( $user_id ) ) {
			$this->add_notice( 'success', 'New API key created!' );

			return true;
		}

		return new WP_Error( 'error', 'Unable to generate new API key.' );
	}

	/**
	 * Revoke an existing api key
	 */
	public function process_revoke_api_key() {

		if ( ! is_super_admin() ) {
			$this->wp_die_no_access();
		}

		$user_id = absint( get_request_var( 'user_id' ) );

		delete_user_meta( $user_id, 'wpgh_user_public_key' );
		delete_user_meta( $user_id, 'wpgh_user_secret_key' );

		$this->add_notice( 'success', 'API key revoked!' );

		return true;
	}

	/**
	 * Add the default settings sections
	 */
	public function register_sections() {

		do_action( 'wpgh_settings_pre_register_sections', $this );

		foreach ( $this->sections as $id => $section ) {

			$has_callback = isset( $section['callback'] ) && is_callable( $section['callback'] );

			// filter out sections with no settings or callback.
			if ( ! $has_callback && ! array_any( $this->settings, function ( $setting ) use ( $id ) {
					return get_array_var( $setting, 'section' ) === $id;
				} ) ) {
				continue;
			}

			$callback = array();

			if ( $has_callback ) {
				$callback = $section['callback'];
			}

			add_settings_section( 'gh_' . $section['id'], $section['title'], $callback, 'gh_' . $section['tab'] );
		}

	}

	/**
	 * Returns a list of tabs
	 *
	 * @return array
	 */
	private function get_default_tabs() {
		$tabs = [
			'general'      => array(
				'id'    => 'general',
				'title' => _x( 'General', 'settings_tabs', 'groundhogg' )
			),
			'marketing'    => array(
				'id'    => 'marketing',
				'title' => _x( 'Compliance', 'settings_tabs', 'groundhogg' )
			),
			'email'        => array(
				'id'    => 'email',
				'title' => _x( 'Email', 'settings_tabs', 'groundhogg' )
			),
			'tags'         => [
				'id'    => 'tags',
				'title' => _x( 'Tags', 'settings_tabs', 'groundhogg' )
			],
			'api_tab'      => array(
				'id'    => 'api_tab',
				'title' => _x( 'API', 'settings_tabs', 'groundhogg' )
			),
			'integrations' => array(
				'id'    => 'integrations',
				'title' => _x( 'Integrations', 'settings_tabs', 'groundhogg' )
			),
			'misc'         => array(
				'id'    => 'misc',
				'title' => _x( 'Misc', 'settings_tabs', 'groundhogg' )
			),
			'me'           => array(
				'id'    => 'me',
				'title' => _x( 'Me', 'settings_tabs', 'groundhogg' ),
				'cap'   => 'view_contacts'
			),
		];

		if ( ! is_white_labeled() || ! is_multisite() || is_main_site() ) {
			$tabs['extensions'] = [
				'id'    => 'extensions',
				'title' => _x( 'Licenses', 'settings_tabs', 'groundhogg' ),
				'cap'   => 'manage_gh_licenses'
			];
		}

		return apply_filters( 'groundhogg/admin/settings/tabs', $tabs );
	}

	/**
	 * Returns a list of all the default sections
	 *
	 * @return array
	 */
	private function get_default_sections() {

		$sections = [
			'business_info'         => [
				'id'    => 'business_info',
				'title' => _x( 'Business Settings', 'settings_sections', 'groundhogg' ),
				'tab'   => 'general'
			],
			'general_other'         => [
				'id'    => 'general_other',
				'title' => _x( 'Other', 'settings_sections', 'groundhogg' ),
				'tab'   => 'general'
			],
//			'misc_info'             => [
//				'id'    => 'misc_info',
//				'title' => _x( 'Misc Settings', 'settings_sections', 'groundhogg' ),
//				'tab'   => 'misc'
//			],
			'interface'             => [
				'id'    => 'interface',
				'title' => _x( 'Interface', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'features'              => [
				'id'    => 'features',
				'title' => _x( 'Features', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'performance'           => [
				'id'    => 'performance',
				'title' => _x( 'Performance', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'developer'             => [
				'id'    => 'developer',
				'title' => _x( 'Developers', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'page_tracking'         => [
				'id'    => 'page_tracking',
				'title' => _x( 'Site Activity Tracking', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'wp_cron'               => [
				'id'    => 'wp_cron',
				'title' => _x( 'WP Cron', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc',
			],
			'affiliate'             => [
				'id'    => 'affiliate',
				'title' => _x( 'Affiliate Section', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'wordpress'             => [
				'id'    => 'wordpress',
				'title' => _x( 'WordPress', 'settings_sections', 'groundhogg' ),
				'tab'   => 'integrations'
			],
			'recaptcha'               => [
				'id'    => 'recaptcha',
				'title' => _x( 'Google reCAPTCHA', 'settings_sections', 'groundhogg' ),
				'tab'   => 'integrations'
			],
			'turnstile'               => [
				'id'    => 'turnstile',
				'title' => _x( 'Cloudflare Turnstile', 'settings_sections', 'groundhogg' ),
				'tab'   => 'integrations'
			],
			'event_notices'         => [
				'id'    => 'event_notices',
				'title' => _x( 'Event Notices', 'settings_sections', 'groundhogg' ),
				'tab'   => 'misc'
			],
			'danger_zone'           => [
				'id'     => 'danger_zone',
				'title'  => _x( 'Danger Zone', 'settings_sections', 'groundhogg' ),
				'tab'    => 'misc',
				'danger' => true,
			],
			'double_optin'          => [
				'id'    => 'double_optin',
				'title' => _x( 'Double Opt-in', 'settings_sections', 'groundhogg' ),
				'tab'   => 'marketing'
			],
			'gdpr'                  => [
				'id'    => 'gdpr',
				'title' => _x( 'GDPR', 'settings_sections', 'groundhogg' ),
				'tab'   => 'marketing'
			],
			'policies'              => [
				'id'    => 'policies',
				'title' => _x( 'Policies', 'settings_sections', 'groundhogg' ),
				'tab'   => 'marketing'
			],
			'cookies'               => [
				'id'    => 'cookies',
				'title' => _x( 'Cookies', 'settings_sections', 'groundhogg' ),
				'tab'   => 'marketing'
			],
			'compliance'            => [
				'id'    => 'compliance',
				'title' => _x( 'Compliance', 'settings_sections', 'groundhogg' ),
				'tab'   => 'marketing'
			],
//			'sendwp'            => [
//				'id'       => 'sendwp',
//				'title'    => _x( 'SendWP', 'settings_sections', 'groundhogg' ),
//				'tab'      => 'email',
//				'callback' => [ SendWp::instance(), 'settings_connect_ui' ],
//			],
			'mailhawk'              => [
				'id'       => 'mailhawk',
				'title'    => _x( 'Send Email with MailHawk', 'settings_sections', 'groundhogg' ),
				'tab'      => 'email',
				'badge'    => Mailhawk::is_connected() ? '' : '<span class="pill green">' . esc_html__( 'Recommended', 'groundhogg' ) . '</span>',
				'callback' => [ Mailhawk::instance(), 'settings_connect_ui' ],
			],
			'outgoing_email_config' => [
				'id'    => 'outgoing_email_config',
				'title' => _x( 'Outgoing Email', 'settings_sections', 'groundhogg' ),
				'tab'   => 'email',
				'callback' => function () {

					if ( is_staging_environment() && ! is_option_enabled( 'gh_allow_email_in_staging' ) ){
						?>
                        <div class="">
                            <span class="pill yellow">
                                <?php kses_e( "<b>Marketing</b> and <b>Transactional</b> emails are <b>NOT</b> being sent because the site is detected in staging mode. To allow all email, enable the <b>Allow Outgoing Email In Staging</b> setting below.", 'groundhogg' ); ?>
                            </span>
                        </div>
						<?php
					}
				},
			],
			'overrides'             => [
				'id'    => 'overrides',
				'title' => _x( 'Sender Profiles', 'settings_sections', 'groundhogg' ),
				'tab'   => 'email',
                'callback' => function () {

                    $localized = [
                        'from_name' => __( 'From Name', 'groundhogg' ),
                        'from_email' => __( 'From Email', 'groundhogg' ),
                    ];

                    ?><script>
                    ((localized) => {
                      window.addEventListener('load', () => {
                        const hiddenInput = document.querySelector( '#gh_custom_sender_profiles' )

                        hiddenInput.insertAdjacentElement( 'beforebegin', MakeEl.InputRepeater({
                          id: 'gh_custom_sender_profiles_repeater',
                          rows: hiddenInput.value ? JSON.parse( hiddenInput.value ) : [],
                          cells: [
                            props => MakeEl.Input({ placeholder: localized.from_name, ...props}),
                            props => MakeEl.Input({ placeholder: localized.from_email, ...props}),
                            props => MakeEl.Input({ type: 'hidden', ...props}),
                          ],
                          fillRow: () => [ '', '', crypto.randomUUID().replaceAll('-', '').slice(0, 8) ],
                          onChange: ( rows ) => {
                            hiddenInput.value = JSON.stringify( rows )
                          }
                        }))

                      })
                    })( <?php echo wp_json_encode( $localized ); ?> )
                    </script><?php
                }
			],
			'footer'                => [
				'id'    => 'footer',
				'title' => _x( 'Footer', 'settings_sections', 'groundhogg' ),
				'tab'   => 'email'
			],
			'tracking'              => [
				'id'    => 'tracking',
				'title' => _x( 'Tracking', 'settings_sections', 'groundhogg' ),
				'tab'   => 'email',
			],
			'unsubscribe'           => [
				'id'    => 'unsubscribe',
				'title' => _x( 'Unsubscribe Settings', 'settings_sections', 'groundhogg' ),
				'tab'   => 'email'
			],
			'preferences_center'    => [
				'id'       => 'preferences_center',
				'title'    => _x( 'Preferences Center', 'settings_sections', 'groundhogg' ),
				'tab'      => 'email',
				'callback' => function () {

					Card_Sections::row( __( 'Personal Details Form', 'groundhogg' ), '', function () {
						?>
                        <div style="max-width: 400px">
                            <div id="gh_custom_profile_fields"></div>
                        </div>
						<?php
					}, sprintf(
					/* translators: 1: open <a>, 2: closing </a> */
						esc_html__( 'Show additional profile fields in the %1$spreferences center%2$s. Delete all fields to show the default form.', 'groundhogg' ),
						'<a href="' . esc_url( managed_page_url( '/preferences/profile/' ) ) . '">',
						'</a>'
					) );

					if ( defined( 'GROUNDHOGG_ADVANCED_PREFERENCES_VERSION' ) ) {
						Card_Sections::row( __( 'Preferences Form', 'groundhogg' ), '', function () {
							?>
                            <div style="max-width: 400px">
                                <div id="gh_custom_preference_fields"></div>
                            </div>
							<?php
						}, sprintf(
						/* translators: 1: open <a>, 2: closing </a> */
							esc_html__( 'Show additional fields on the %1$semail preferences screen%2$s.', 'groundhogg' ),
							'<a href="' . esc_url( managed_page_url( '/preferences/manage/' ) ) . '" target="_blank">',
							'</a>'
						) );
					}

				}
			],
			'email_logging'         => [
				'id'       => 'email_logging',
				'title'    => _x( 'Email Logging', 'settings_sections', 'groundhogg' ),
				'tab'      => 'email',
				'callback' => function () {
					?>
                    <div id="email-logging"></div><?php
				}
			],
			'bounces'               => [
				'id'       => 'bounces',
				'title'    => _x( 'Email Bounces', 'settings_sections', 'groundhogg' ),
				'tab'      => 'email',
				'callback' => [ Plugin::$instance->bounce_checker, 'test_connection_ui' ],
			],
			'optin_status_tags'     => [
				'id'       => 'optin_status_tags',
				'title'    => _x( 'Opt-in Status Tags', 'settings_sections', 'groundhogg' ),
				'tab'      => 'tags',
				'callback' => [ Plugin::$instance->tag_mapping, 'reset_tags_ui' ],
			],
		];

		// If SMTP or WP Mail is not in use, hide the bounce settings. We don't need them.
		if ( ! Groundhogg_Email_Services::service_in_use( 'wp_mail' ) && ! Groundhogg_Email_Services::service_in_use( 'smtp' ) ) {
			unset( $sections['bounces'] );
		}

		if ( ! Tag_Mapping::enabled() ) {
			unset( $sections['optin_status_tags'] );
		}

		if ( is_white_labeled() ) {
			unset( $sections['affiliate'] );
		}

		if ( Mailhawk::is_disabled() ) {
			unset( $sections['mailhawk'] );
		}

		return apply_filters( 'groundhogg/admin/settings/sections', $sections );
	}

	private function get_default_settings() {

		$settings = [
			'gh_business_name'                       => [
				'id'      => 'gh_business_name',
				'section' => 'business_info',
				'label'   => _x( 'Business Name', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Your business name as it appears in the email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_business_name',
					'name'        => 'gh_business_name',
					'placeholder' => get_bloginfo( 'name' )
				],
			],
			'gh_street_address_1'                    => [
				'id'      => 'gh_street_address_1',
				'section' => 'business_info',
				'label'   => _x( 'Street Address 1', 'settings', 'groundhogg' ),
				'desc'    => _x( 'As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_street_address_1',
					'name'        => 'gh_street_address_1',
					'placeholder' => '123 Any St.'
				],
			],
			'gh_street_address_2'                    => [
				'id'      => 'gh_street_address_2',
				'section' => 'business_info',
				'label'   => _x( 'Street Address 2', 'settings', 'groundhogg' ),
				'desc'    => _x( '(Optional) As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_street_address_2',
					'name'        => 'gh_street_address_2',
					'placeholder' => __( 'Unit 42' , 'groundhogg' )
				],
			],
			'gh_city'                                => [
				'id'      => 'gh_city',
				'section' => 'business_info',
				'label'   => __( 'City' , 'groundhogg' ),
				'desc'    => _x( 'As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_city',
					'name'        => 'gh_city',
					'placeholder' => __( 'Toronto' , 'groundhogg' )
				],
			],
			'gh_zip_or_postal'                       => [
				'id'      => 'gh_zip_or_postal',
				'section' => 'business_info',
				'label'   => _x( 'Postal/Zip Code', 'settings', 'groundhogg' ),
				'desc'    => _x( 'As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_zip_or_postal',
					'name'        => 'gh_zip_or_postal',
					'placeholder' => 'A1A 1A1'
				],
			],
			'gh_region'                              => [
				'id'      => 'gh_region',
				'section' => 'business_info',
				'label'   => _x( 'State/Province/Region', 'settings', 'groundhogg' ),
				'desc'    => _x( 'As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_region',
					'name'        => 'gh_region',
					'placeholder' => 'Ontario'
				],
			],
			'gh_country'                             => [
				'id'      => 'gh_country',
				'section' => 'business_info',
				'label'   => __( 'Country' , 'groundhogg' ),
				'desc'    => _x( 'As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'id'          => 'gh_country',
					'name'        => 'gh_country',
					'placeholder' => 'Canada'
				],
			],
			'gh_phone'                               => [
				'id'      => 'gh_phone',
				'section' => 'business_info',
				'label'   => __( 'Phone' , 'groundhogg' ),
				'desc'    => _x( 'As it should appear in your email footer.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'tel',
					'id'          => 'gh_phone',
					'name'        => 'gh_phone',
					'placeholder' => '+1 (555) 555-555'
				],
			],
			'gh_primary_user'                        => [
				'id'      => 'gh_primary_user',
				'section' => 'general_other',
				'label'   => __( 'Default Contact Owner', 'groundhogg' ),
				'desc'    => _x( 'The primary contact owner which will be automatically assigned to contacts if another is not specified.', 'settings', 'groundhogg' ),
				'type'    => 'dropdown_owners',
				'atts'    => [
					'id'   => 'gh_primary_user',
					'name' => 'gh_primary_user',
				],
			],
			'gh_disable_user_sync'                   => [
				'id'      => 'gh_disable_user_sync',
				'section' => 'wordpress',
				'label'   => __( 'Disable User Syncing', 'groundhogg' ),
				'desc'    => _x( 'Disable the automatic syncing of WordPress users and contacts.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable' , 'groundhogg' ),
					'name'  => 'gh_disable_user_sync',
					'id'    => 'gh_disable_user_sync',
					'value' => 'on',
				],
			],
			'gh_sync_user_meta'                      => [
				'id'      => 'gh_sync_user_meta',
				'section' => 'wordpress',
				'label'   => __( 'Sync User Meta', 'groundhogg' ),
				'desc'    => _x( 'When enabled all user meta will be synced in real time with contact meta if automatic user syncing is enabled.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_sync_user_meta',
					'id'    => 'gh_sync_user_meta',
					'value' => 'on',
				],
			],
			'gh_uninstall_on_delete'                 => [
				'id'      => 'gh_uninstall_on_delete',
				'section' => 'danger_zone',
				/* translators: %s: the plugin/brand name */
				'label'   => sprintf( _x( 'Delete %s data', 'settings', 'groundhogg' ), white_labeled_name() ),
				'desc'    => _x( 'Delete all information when uninstalling. This cannot be undone.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					//keep brackets for backwards compat
					'name'  => 'gh_uninstall_on_delete[]',
					'id'    => 'gh_uninstall_on_delete',
					'value' => 'on',
				],
			],
			'gh_opted_in_stats_collection'           => [
				'id'      => 'gh_opted_in_stats_collection',
				'section' => 'danger_zone',
				'label'   => _x( 'Share usage data', 'settings', 'groundhogg' ),
				// what's sent depends on whether schema 2 telemetry is on, see Telemetry::is_v2()
				'desc'    => \Groundhogg\Telemetry::is_v2()
					/* translators: %1$s: the plugin/brand name */
					? sprintf( _x( 'Help us make %1$s better. Once a week, sends counts of your contacts, emails and automation, which features, flow steps and plugins you use, whether email and cron are working, and the versions of %1$s, WordPress and PHP, plus when you first reach each step of getting started, like your first flow or email. Your email address is sent once, when you turn this on. Never your contacts, what\'s in your emails, or your site\'s address.', 'settings', 'groundhogg' ), white_labeled_name() )
					/* translators: %1$s: the plugin/brand name */
					: sprintf( _x( 'Help us make %1$s better. Once a week, sends the number of active flows, new contacts and broadcasts, which add-ons are installed, and the versions of %1$s, WordPress and PHP, along with your email address. Never your contacts or what\'s in your emails.', 'settings', 'groundhogg' ), white_labeled_name() ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_opted_in_stats_collection',
					'id'    => 'gh_opted_in_stats_collection',
					'value' => 'on',
				],
			],
			'gh_allow_unrestricted_file_access'      => [
				'id'      => 'gh_allow_unrestricted_file_access',
				'section' => 'danger_zone',
				'label'   => _x( 'Allow unrestricted access to contact file uploads.', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will allow anyone with a file access link to view uploads regardless of whether they are logged in.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Allow' , 'groundhogg' ),
					'name'  => 'gh_allow_unrestricted_file_access',
					'id'    => 'gh_allow_unrestricted_file_access',
					'value' => 'on',
				],
			],
			'gh_enable_experimental_features'        => [
				'id'      => 'gh_enable_experimental_features',
				'section' => 'developer',
				'label'   => _x( 'Enable experimental features.', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc'    => sprintf( _x( 'This will enabled experimental features in %s and various extensions.', 'settings', 'groundhogg' ), white_labeled_name() ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_enable_experimental_features',
					'id'    => 'gh_enable_experimental_features',
					'value' => 'on',
				],
			],
			'gh_get_beta_versions'                   => [
				'id'      => 'gh_get_beta_versions',
				'section' => 'developer',
				'label'   => _x( 'Get updates for beta versions of extensions!', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will show automatic updates or extensions which may have experimental features.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_get_beta_versions',
					'id'    => 'gh_get_beta_versions',
					'value' => 'on',
				],
			],
			'gh_affiliate_id'                        => [
				'id'      => 'gh_affiliate_id',
				'section' => 'affiliate',
				'label'   => _x( 'Affiliate ID', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Please enter your affiliate ID you received from Groundhogg.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type' => 'number',
					'id'   => 'gh_affiliate_id',
					'name' => 'gh_affiliate_id',
				],
			],
			'gh_affiliate_link_in_email'             => [
				'id'      => 'gh_affiliate_link_in_email',
				'section' => 'affiliate',
				'label'   => _x( 'Affiliate Link in emails', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This settings adds affiliate link in every email you send using Groundhogg.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable', 'groundhogg' ),
					'name'  => 'gh_affiliate_link_in_email',
					'id'    => 'gh_affiliate_link_in_email',
				],
			],
			'gh_send_notifications_on_event_failure' => [
				'id'      => 'gh_send_notifications_on_event_failure',
				'section' => 'event_notices',
				'label'   => _x( 'Event Failure Notifications', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will let you know if something goes wrong in a flow so you can fix it.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_send_notifications_on_event_failure',
					'id'    => 'gh_send_notifications_on_event_failure',
					'value' => 'on',
				],
			],
			'gh_event_failure_notification_email'    => [
				'id'      => 'gh_event_failure_notification_email',
				'section' => 'event_notices',
				'label'   => _x( 'Event Failure Notification Email', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The email which you would like to send failure notifications to.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'email',
					'id'          => 'gh_event_failure_notification_email',
					'name'        => 'gh_event_failure_notification_email',
					'placeholder' => get_option( 'admin_email' )
				],
			],
			'gh_ignore_event_errors'                 => [
				'id'      => 'gh_ignore_event_errors',
				'section' => 'event_notices',
				'label'   => _x( 'Ignore Failed Events', 'settings', 'groundhogg' ),
				'desc'    => _x( 'A list of error codes you wish to ignore in the event failure report. Enter one per line. For example, <code>wp_mail_failed</code>.', 'settings', 'groundhogg' ),
				'type'    => 'textarea',
			],
			'gh_script_debug'                        => [
				'id'      => 'gh_script_debug',
				'section' => 'developer',
				'label'   => _x( 'Enable script debug mode', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will attempt to load full JS files instead of minified JS files for debugging.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_script_debug',
					'id'    => 'gh_script_debug',
					'value' => 'on',
				],
			],
			'gh_use_object_cache'                    => [
				'id'      => 'gh_use_object_cache',
				'section' => 'performance',
				'label'   => _x( 'Enable Object Caching', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Use the WordPress core object caching system to improve performance. This may cause strange behaviour on some hosts.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_use_object_cache',
					'id'    => 'gh_use_object_cache',
					'value' => 'on',
				],
			],
			'gh_disable_geolocation_services' => [
				'id'      => 'gh_disable_geolocation_services',
				'section' => 'features',
				'label'   => _x( 'Disable geolocation services', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc'    => sprintf( _x( 'By default, %s will attempt to determine the contact\'s country of origin and timezone based on their IP address.', 'settings', 'groundhogg' ), white_labeled_name() ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable', 'groundhogg' ),
					'name'  => 'gh_disable_geolocation_services',
					'id'    => 'gh_disable_geolocation_services',
					'value' => 'on',
				],
			],
			'gh_ignore_user_precedence'              => [
				'id'      => 'gh_ignore_user_precedence',
				'section' => 'page_tracking',
				'label'   => _x( 'Disable logged in user tracking precedence', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc'    => sprintf( _x( 'By default, %s will always show info of a logged in user before referencing information from tracking links or forms. You can disable this behaviour with this option.', 'settings', 'groundhogg' ), white_labeled_name() ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable' , 'groundhogg' ),
					'name'  => 'gh_ignore_user_precedence',
					'id'    => 'gh_ignore_user_precedence',
					'value' => 'on',
				],
			],
			'gh_disable_page_tracking'               => [
				'id'      => 'gh_disable_page_tracking',
				'section' => 'page_tracking',
				'label'   => _x( 'Disable frontend page tracking', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The journey of your contacts on the frontend of your site, and form impressions, will no longer be tracked.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable' , 'groundhogg' ),
					'value' => 'on',
				],
			],
			'gh_show_legacy_steps'                  => [
				'id'      => 'gh_show_legacy_steps',
				'section' => 'interface',
				'label'   => _x( 'Enable Legacy Flow Steps', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will allow supported legacy steps to be added in the flow editor.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Show', 'groundhogg' ),
					'name'  => 'gh_show_legacy_steps',
					'id'    => 'gh_show_legacy_steps',
					'value' => 'on',
				],
			],
			'gh_force_custom_step_names'             => [
				'id'      => 'gh_force_custom_step_names',
				'section' => 'interface',
				'label'   => _x( 'Enable Custom Step Titles', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will ensure all step titles can be customized.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable', 'groundhogg' ),
					'name'  => 'gh_force_custom_step_names',
					'id'    => 'gh_force_custom_step_names',
					'value' => 'on',
				],
			],
			'gh_privacy_policy'                      => [
				'id'      => 'gh_privacy_policy',
				'section' => 'policies',
				'label'   => __( 'Privacy Policy' , 'groundhogg' ),
				'desc'    => _x( 'Link to your privacy policy.', 'settings', 'groundhogg' ),
				'type'    => 'link_picker',
				'atts'    => [
					'name' => 'gh_privacy_policy',
					'id'   => 'gh_privacy_policy',
				],
			],
			'gh_terms'                               => [
				'id'      => 'gh_terms',
				'section' => 'policies',
				'label' => _x( 'Terms & Conditions (Terms of Service)', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Link to your terms & conditions.', 'settings', 'groundhogg' ),
				'type'    => 'link_picker',
				'atts'    => [
					'name' => 'gh_terms',
					'id'   => 'gh_terms',
				],
			],
			'gh_strict_confirmation'                 => [
				'id'      => 'gh_strict_confirmation',
				'section' => 'double_optin',
				'label'   => _x( 'Only send to confirmed emails.', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will stop emails being sent to contacts who do not have confirmed emails outside of the below grace period.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					//keep brackets for backwards compat
					'name'  => 'gh_strict_confirmation[]',
					'id'    => 'gh_strict_confirmation',
					'value' => 'on',
				],
			],
			'gh_confirmation_grace_period'           => [
				'id'      => 'gh_confirmation_grace_period',
				'section' => 'double_optin',
				'label'   => _x( 'Email confirmation grace period', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The number of days for which you can send an email to a contact after they are created but their email has not been confirmed. The default is 14 days.', 'settings', 'groundhogg' ),
				'type'    => 'number',
				'atts'    => [
					'id'          => 'gh_confirmation_grace_period',
					'name'        => 'gh_confirmation_grace_period',
					'placeholder' => '14'
				],

			],
			'gh_enable_gdpr'                         => [
				'id'      => 'gh_enable_gdpr',
				'section' => 'gdpr',
				'label'   => _x( 'Enable GDPR features', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will add a consent box to your forms as well as a "Delete Everything" Button to your email preferences page.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					//keep brackets for backwards compat
					'name'  => 'gh_enable_gdpr[]',
					'id'    => 'gh_enable_gdpr',
					'value' => 'on',
				],
			],
			'gh_strict_gdpr'                         => [
				'id'      => 'gh_strict_gdpr',
				'section' => 'gdpr',
				'label'   => _x( 'Do not send email without consent', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will prevent your system from sending emails to contacts for which you do not have explicit consent. Only works if GDPR features are enabled.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					//keep brackets for backwards compat
					'name'  => 'gh_strict_gdpr[]',
					'id'    => 'gh_strict_gdpr',
					'value' => 'on',
				],
			],
			'gh_disable_unnecessary_cookies'         => [
				'id'      => 'gh_disable_unnecessary_cookies',
				'section' => 'cookies',
				'label'   => _x( 'Disable unnecessary cookies', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This will prevent the <code>groundhogg-lead-source</code>, <code>groundhogg-page-visits</code>, and <code>groundhogg-form-impressions</code> cookies from being set.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable' , 'groundhogg' ),
					'name'  => 'gh_disable_unnecessary_cookies',
					'id'    => 'gh_disable_unnecessary_cookies',
					'value' => 'on',
				],
			],
			'gh_consent_cookie_name'                 => [
				'id'      => 'gh_consent_cookie_name',
				'section' => 'cookies',
				'label'   => _x( 'Consent cookie name', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The name of the cookie that records consent to allow cookies. This is provided by a third party plugin. This has no effect unless GDPR features are enabled, and it is ignored when your consent plugin reports consent through the WP Consent API.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'placeholder' => 'viewed_cookie_policy',
					'name'        => 'gh_consent_cookie_name',
					'id'          => 'gh_consent_cookie_name',
				],
			],
			'gh_consent_cookie_value'                => [
				'id'      => 'gh_consent_cookie_value',
				'section' => 'cookies',
				'label'   => _x( 'Consent cookie value', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The value of the consent cookie indicating acceptance to use cookies. This is provided by a third party plugin. This has no effect unless GDPR features are enabled, and it is ignored when your consent plugin reports consent through the WP Consent API.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'placeholder' => 'yes',
					'name'        => 'gh_consent_cookie_value',
					'id'          => 'gh_consent_cookie_value',
				],
			],
			'gh_recaptcha_site_key'                  => [
				'id'      => 'gh_recaptcha_site_key',
				'section' => 'recaptcha',
				'label'   => _x( 'Site Key', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This is the key which faces the users on the front-end', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'name' => 'gh_recaptcha_site_key',
					'id'   => 'gh_recaptcha_site_key',
				],
			],
			'gh_recaptcha_secret_key'                => [
				'id'      => 'gh_recaptcha_secret_key',
				'section' => 'recaptcha',
				'label'   => _x( 'Secret Key', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Never ever ever share this with anyone!', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'name' => 'gh_recaptcha_secret_key',
					'id'   => 'gh_recaptcha_secret_key',
                    'type' => 'password'
				],
			],
			'gh_recaptcha_version'                   => [
				'id'      => 'gh_recaptcha_version',
				'section' => 'recaptcha',
				'label'   => _x( 'Version', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Which version of reCAPTCHA you want to use.', 'settings', 'groundhogg' ),
				'type'    => 'dropdown',
				'atts'    => [
					'name'        => 'gh_recaptcha_version',
					'id'          => 'gh_recaptcha_version',
					'options'     => [
						'v2' => 'V2',
						'v3' => 'V3'
					],
					'option_none' => false
				],
			],
			'gh_recaptcha_v3_score_threshold'        => [
				'id'      => 'gh_recaptcha_v3_score_threshold',
				'section' => 'recaptcha',
				'label'   => _x( 'v3 Score Threshold', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The score threshold to block form submissions. <code>0.5</code> by default.', 'settings', 'groundhogg' ),
				'type'    => 'number',
				'atts'    => [
					'name'        => 'gh_recaptcha_v3_score_threshold',
					'id'          => 'gh_recaptcha_v3_score_threshold',
					'min'         => 0,
					'max'         => 1,
					'step'        => '0.1',
					'placeholder' => '0.5'
				],
			],
            'gh_turnstile_site_key'                  => [
				'id'      => 'gh_turnstile_site_key',
				'section' => 'turnstile',
				'label'   => _x( 'Site Key', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This is the key which faces the users on the front-end', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'name' => 'gh_turnstile_site_key',
					'id'   => 'gh_turnstile_site_key',
				],
			],
			'gh_turnstile_secret_key'                => [
				'id'      => 'gh_turnstile_secret_key',
				'section' => 'turnstile',
				'label'   => _x( 'Secret Key', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Never ever ever share this with anyone!', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'name' => 'gh_turnstile_secret_key',
					'id'   => 'gh_turnstile_secret_key',
                    'type' => 'password'
				],
			],
			'gh_imap_inbox_address'                  => [
				'id'      => 'gh_imap_inbox_address',
				'section' => 'imap',
				'label'   => _x( 'IMAP Inbox', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This is the inbox which emails and replies will be sent to.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'email',
					'name'        => 'gh_imap_inbox_address',
					'id'          => 'gh_imap_inbox_address',
					'placeholder' => 'replies@' . get_hostname(),
				],
			],
			'gh_imap_inbox_password'                 => [
				'id'      => 'gh_imap_inbox_password',
				'section' => 'imap',
				'type'    => 'input',
				'label'   => _x( 'IMAP Inbox Password', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This password to access the inbox.', 'settings', 'groundhogg' ),
				'atts'    => [
					'type' => 'password',
					'name' => 'gh_imap_inbox_password',
					'id'   => 'gh_imap_inbox_password',
				],
			],
			'gh_imap_inbox_host'                     => [
				'id'      => 'gh_imap_inbox_host',
				'section' => 'imap',
				'label'   => _x( 'Mail Server', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This is the domain your email inbox is hosted. Most likely mail.yourdomain.com', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'text',
					'name'        => 'gh_imap_inbox_host',
					'id'          => 'gh_imap_inbox_host',
					'placeholder' => 'mail.' . get_hostname(),
				],
			],
			'gh_imap_inbox_port'                     => [
				'id'      => 'gh_imap_inbox_port',
				'section' => 'imap',
				'label'   => _x( 'IMAP Port', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Most IMAP ports are 993.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'number',
					'name'        => 'gh_imap_inbox_port',
					'id'          => 'gh_imap_inbox_port',
					'placeholder' => 993,
				],
			],
			'gh_bounce_inbox'                        => [
				'id'      => 'gh_bounce_inbox',
				'section' => 'bounces',
				'label'   => _x( 'Bounce Inbox', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This is the inbox which emails will be sent to.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'email',
					'name'        => 'gh_bounce_inbox',
					'id'          => 'gh_bounce_inbox',
					'placeholder' => 'bounce@' . get_hostname(),
				],
			],
			'gh_bounce_inbox_password'               => [
				'id'      => 'gh_bounce_inbox_password',
				'section' => 'bounces',
				'type'    => 'input',
				'label'   => _x( 'Bounce Inbox Password', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This password to access the inbox.', 'settings', 'groundhogg' ),
				'atts'    => [
					'type' => 'password',
					'name' => 'gh_bounce_inbox_password',
					'id'   => 'gh_bounce_inbox_password',
				],
			],
			'gh_bounce_inbox_host'                   => [
				'id'      => 'gh_bounce_inbox_host',
				'section' => 'bounces',
				'label'   => _x( 'Mail Server', 'settings', 'groundhogg' ),
				'desc'    => _x( 'This is the domain your email inbox is hosted. Most likely mail.yourdomain.com', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'text',
					'name'        => 'gh_bounce_inbox_host',
					'id'          => 'gh_bounce_inbox_host',
					'placeholder' => 'mail.' . get_hostname(),
				],
			],
			'gh_bounce_inbox_port'                   => [
				'id'      => 'gh_bounce_inbox_port',
				'section' => 'bounces',
				'label'   => _x( 'IMAP Port', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The bounce checker requires an IMAP connection. Most IMAP ports are 993.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'number',
					'name'        => 'gh_bounce_inbox_port',
					'id'          => 'gh_bounce_inbox_port',
					'placeholder' => 993,
				],
			],
			'gh_override_from_name'                  => [
				'id'      => 'gh_override_from_name',
				'section' => 'overrides',
				'label'   => _x( 'Default From Name', 'settings', 'groundhogg' ),
				'desc'    => _x( 'If no <b>From Name</b> is available default to this.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'name'        => 'gh_override_from_name',
					'id'          => 'gh_override_from_name',
					'placeholder' => Plugin::$instance->settings->get_option( 'gh_business_name' ),
				],
			],
			'gh_override_from_email'                 => [
				'id'      => 'gh_override_from_email',
				'section' => 'overrides',
				'label'   => _x( 'Default From Email', 'settings', 'groundhogg' ),
				'desc'    => _x( 'If no <b>From Email Address</b> is available default to this.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'email',
					'name'        => 'gh_override_from_email',
					'id'          => 'gh_override_from_email',
					'placeholder' => Plugin::$instance->settings->get_option( 'admin_email' ),
				],
			],
			'gh_custom_sender_profiles' => [
				'section' => 'overrides',
				'label'   => _x( 'Custom Sender Profiles', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Create additional "from name" and "from email address" combinations that can be used to send email templates. Usage of custom profiles will be indicated with a <code>*</code>.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type' => 'hidden'
				]
			],
			'gh_email_footer_alignment'              => [
				'id'      => 'gh_email_footer_alignment',
				'section' => 'footer',
				'label'   => _x( 'Email Footer Alignment', 'settings', 'groundhogg' ),
				'desc'    => _x( 'The alignment of the email footer in all emails.', 'settings', 'groundhogg' ),
				'type'    => 'dropdown',
				'atts'    => [
					'name'        => 'gh_email_footer_alignment',
					'id'          => 'gh_email_footer_alignment',
					'options'     => [
						'left'   => __( 'Left' , 'groundhogg' ),
						'center' => __( 'Center' , 'groundhogg' ),
					],
					'option_none' => false,
				],
			],
			'gh_custom_email_footer_text'            => [
				'id'      => 'gh_custom_email_footer_text',
				'section' => 'footer',
				'label'   => _x( 'Custom Footer Text', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Text that will appear before the footer in every email. Accepts HTML and plain text.', 'settings', 'groundhogg' ),
				'type'    => 'editor',
				'args'    => [ 'sanitize_callback' => 'wp_kses_post' ],
				'atts'    => [ 'replacements_button' => true ],
			],
			'gh_enable_tag_mapping'                  => [
				'id'      => 'gh_enable_tag_mapping',
				'section' => 'interface',
				'label'   => _x( 'Enable Legacy Tag Mapping', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Tag mapping for opt-in status and user roles was originally introduced as a stop-gap measure. There are now much better methods of filtering contacts based on opt-in status and user role.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_enable_tag_mapping',
					'id'    => 'gh_enable_tag_mapping',
					'value' => 'on',
				],
			],
			'gh_confirmed_tag'                       => [
				'id'      => 'gh_confirmed_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Confirmed Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All confirmed contacts will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_confirmed_tag',
					'id'    => 'gh_confirmed_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_unconfirmed_tag'                     => [
				'id'      => 'gh_unconfirmed_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Unconfirmed Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All unconfirmed contacts will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_unconfirmed_tag',
					'id'    => 'gh_unconfirmed_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_unsubscribed_tag'                    => [
				'id'      => 'gh_unsubscribed_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Unsubscribed Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All unsubscribed contacts will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_unsubscribed_tag',
					'id'    => 'gh_unsubscribed_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_spammed_tag'                         => [
				'id'      => 'gh_spammed_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Spam Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which are marked as spam will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_spammed_tag',
					'id'    => 'gh_spammed_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_bounced_tag'                         => [
				'id'      => 'gh_bounced_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Bounced Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which have bounced will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_bounced_tag',
					'id'    => 'gh_bounced_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_complained_tag'                      => [
				'id'      => 'gh_complained_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Complained Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which have complained will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_complained_tag',
					'id'    => 'gh_complained_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_monthly_tag'                         => [
				'id'      => 'gh_monthly_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Subscribed Monthly Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which have requested monthly emails will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_monthly_tag',
					'id'    => 'gh_monthly_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_weekly_tag'                          => [
				'id'      => 'gh_weekly_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Subscribed Weekly Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which have requested weekly emails will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_weekly_tag',
					'id'    => 'gh_weekly_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_marketable_tag'                      => [
				'id'      => 'gh_marketable_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Marketable Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which are considered marketable will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_marketable_tag',
					'id'    => 'gh_marketable_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_non_marketable_tag'                  => [
				'id'      => 'gh_non_marketable_tag',
				'section' => 'optin_status_tags',
				'label'   => _x( 'Non Marketable Tag', 'settings', 'groundhogg' ),
				'desc'    => _x( 'All contacts which are considered unmarketable will have this tag.', 'settings', 'groundhogg' ),
				'type'    => 'tag_picker',
				'atts'    => [
					'name'  => 'gh_non_marketable_tag',
					'id'    => 'gh_non_marketable_tag',
					'class' => 'gh-single-tag-picker'
				],
			],
			'gh_open_tracking_delay'                 => [
				'section' => 'tracking',
				'label'   => _x( 'Open Tracking Delay', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Opens that happen within the delay period (in seconds) after an email is sent will be ignored. <br/>Recommended value <code>60</code> seconds. <br/>Set to <code>0</code> or leave empty for no delay.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'     => 'number',
					'class'    => 'input',
					'disabled' => defined( 'GH_OPEN_TRACKING_DELAY' )
				]
			],
			'gh_click_tracking_delay'                => [
				'section' => 'tracking',
				'label'   => _x( 'Click Tracking Delay', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Clicks that are tracked within the delay period (in seconds) after an email is sent will be ignored. <br/>Recommended value <code>90</code> seconds. <br/>Set to <code>0</code> or leave empty for no delay.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'     => 'number',
					'class'    => 'input',
					'disabled' => defined( 'GH_CLICK_TRACKING_DELAY' )
				]
			],
			'gh_disable_open_tracking'               => [
				'id'      => 'gh_disable_open_tracking',
				'section' => 'tracking',
				'label'   => _x( 'Disable Email Open Tracking', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Disable all email open tracking.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable' , 'groundhogg' ),
					'name'  => 'gh_disable_open_tracking',
					'id'    => 'gh_disable_open_tracking',
					'value' => 'on',
				],
			],
			'gh_disable_click_tracking'              => [
				'id'      => 'gh_disable_click_tracking',
				'section' => 'tracking',
				'label'   => _x( 'Disable Email Link Click Tracking', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Disable all link click tracking in emails.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Disable' , 'groundhogg' ),
					'name'  => 'gh_disable_click_tracking',
					'id'    => 'gh_disable_click_tracking',
					'value' => 'on',
				],
			],
			'gh_use_js_cookie_method'              => [
				'section' => 'tracking',
				'label'   => _x( 'Use Tracking Redirect Page', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Sets the tracking cookie using a temporary redirect page during tracking link clicks. Enable this if your host or CDN prevents tracking cookies from being set during redirects.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'value' => 'on',
				],
			],
			'gh_url_tracking_exclusions'             => [
				'id'      => 'gh_url_tracking_exclusions',
				'section' => 'tracking',
				'label'   => _x( 'Tracking URL Exclusions', 'settings', 'groundhogg' ),
				'desc' => sprintf(
				/* translators: 1: open <code>, 2: closing </code>, 3: site url */
					esc_html_x( 'URLs containing these strings will not be tracked. For example, adding %1$s/my-page/%2$s would exclude %1$s%3$s/my-page/download/%2$s. You can also enter full URLs and URLs of other domains such as %1$shttps://wordpress.org%2$s. To match an exact path use %1$s$%2$s at the end of the path.',
						'settings', 'groundhogg' ),
					'<code>',
					'</code>',
					site_url()
				),
				'type'    => 'textarea',
				'atts'    => [
					'name' => 'gh_url_tracking_exclusions',
					'id'   => 'gh_url_tracking_exclusions',
				],
			],
			'gh_allow_email_in_staging'                          => [
				'id'      => 'gh_allow_email_in_staging',
				'section' => 'outgoing_email_config',
				'label'   => _x( 'Allow Outgoing Email In Staging', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc'    => is_option_enabled( 'gh_allow_email_in_staging' )
                    ? _x( 'All email is currently enabled! To prevent marketing and transactional emails from being sent, disable this setting.', 'settings', 'groundhogg' )
                    : _x( 'A staging environment has been detected, so all email other than standard WordPress email is in <b>Log Only</b> mode. To send it instead, enable this setting.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Allow' , 'groundhogg' ),
					'name'  => 'gh_allow_email_in_staging',
					'id'    => 'gh_allow_email_in_staging',
					'value' => 'on',
				],
			],
			'gh_wordpress_email_service'             => [
				'id'      => 'gh_wordpress_email_service',
				'section' => 'outgoing_email_config',
				'label'   => _x( 'WordPress Email', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Choose which installed service should handle core WordPress email. This service will apply to <b>all WordPress email</b> and email from third party plugins like <b>WooCommerce</b>.</p><p class="description"><code>WordPress Default</code> is whichever email service WordPress is using at the moment. This could be your server\'s email or a third party SMTP plugin.', 'settings', 'groundhogg' ),
				'type'    => 'button_toggle',
				'atts'    => [
					'name'    => 'gh_wordpress_email_service',
					'id'      => 'gh_wordpress_email_service',
					'options' => Groundhogg_Email_Services::dropdown()
				],
			],
			'gh_transactional_email_service'         => [
				'id'      => 'gh_transactional_email_service',
				'section' => 'outgoing_email_config',
				'label'   => _x( 'Transactional Email', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc' => sprintf( _x( 'Choose which installed service should handle transactional email from %1$s. This service will apply to %1$s emails which have their <code>message type</code> set to <b>Transactional</b>, admin notifications and other %1$s notifications.',
					'settings', 'groundhogg' ), esc_html( white_labeled_name() ) ),
				'type'    => 'button_toggle',
				'atts'    => [
					'name'    => 'gh_transactional_email_service',
					'id'      => 'gh_transactional_email_service',
					'options' => Groundhogg_Email_Services::dropdown(),
				],
			],
			'gh_marketing_email_service'             => [
				'id'      => 'gh_marketing_email_service',
				'section' => 'outgoing_email_config',
				'label'   => _x( 'Marketing Email', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc'    => sprintf( _x( 'Choose which installed service should handle marketing email from %1$s. This service will only apply to %1$s emails which have their <code>message type</code> set to <b>Marketing</b>.', 'settings', 'groundhogg' ), white_labeled_name() ),
				'type'    => 'button_toggle',
				'atts'    => [
					'name'    => 'gh_marketing_email_service',
					'id'      => 'gh_marketing_email_service',
					'options' => Groundhogg_Email_Services::dropdown(),
				],
			],
            'gh_log_emails'                          => [
				'id'      => 'gh_log_emails',
				'section' => 'email_logging',
				'label'   => _x( 'Enable Email Logging', 'settings', 'groundhogg' ),
				/* translators: %s: the plugin/brand name */
				'desc'    => sprintf( _x( 'This will have %s save all emails sent to the database for a period of time. Useful for debugging or verifying someone received an email.', 'settings', 'groundhogg' ), white_labeled_name() ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_log_emails',
					'id'    => 'gh_log_emails',
					'value' => 'on',
				],
			],
			'gh_email_log_retention'                 => [
				'id'      => 'gh_email_log_retention',
				'section' => 'email_logging',
				'label'   => _x( 'Email Log Retention', 'settings', 'groundhogg' ),
				/* translators: %d: the number of retention days */
				'desc'    => sprintf( _x( 'The number of days to retain logged emails. Logs older then <code>%d</code> days will be deleted.', 'settings', 'groundhogg' ), get_option( 'gh_email_log_retention' ) ?: 14 ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'number',
					'min'         => 0,
					'class'       => 'input',
					'name'        => 'gh_email_log_retention',
					'id'          => 'gh_email_log_retention',
					'placeholder' => 14,
				],
			],
			'gh_enable_one_click_unsubscribe'        => [
				'id'      => 'gh_enable_one_click_unsubscribe',
				'section' => 'unsubscribe',
				'label'   => _x( 'Enable Instant Unsubscribe (No confirmation)', 'settings', 'groundhogg' ),
				'desc'    => _x( 'When contacts click the unsubscribe link in emails they will be instantly unsubscribed instead of having to confirm. This is not recommended because inbox bots could follow the link and unsubscribe contacts accidentally.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ) . ' <i>(' . __( 'Not recommended', 'groundhogg' ) . ')</i>',
					'name'  => 'gh_enable_one_click_unsubscribe',
					'id'    => 'gh_enable_one_click_unsubscribe',
					'value' => 'on',
				],
			],
			'gh_unsubscribe_email'                   => [
				'id'      => 'gh_unsubscribe_email',
				'section' => 'unsubscribe',
				'label'   => _x( 'Send Unsubscribe Email Notifications to...', 'settings', 'groundhogg' ),
				'desc'    => _x( 'Outlook, iCloud, Yahoo, and other inboxes will send unsubscribes email notifications to this email address.', 'settings', 'groundhogg' ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'email',
					'name'        => 'gh_unsubscribe_email',
					'id'          => 'gh_unsubscribe_email',
					'placeholder' => get_bloginfo( 'admin_email' ),
				],
			],
			'gh_disable_wp_cron'                     => [
				'id'      => 'gh_disable_wp_cron',
				'section' => 'wp_cron',
				'label'   => _x( 'Disable WP Cron.', 'settings', 'groundhogg' ),
				'desc'    => defined( 'DISABLE_WP_CRON' ) && ! defined( 'GH_SHOW_DISABLE_WP_CRON_OPTION' )
					? _x( 'WP Cron has been disabled by your host or in your <code>wp-config.php</code> file already.', 'settings', 'groundhogg' )
					: _x( 'Disable the built-in WP Cron system. This is recommended if you are using an external cron job.', 'settings', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label'    => __( 'Disable' , 'groundhogg' ),
					'name'     => 'gh_disable_wp_cron',
					'id'       => 'gh_disable_wp_cron',
					'value'    => 'on',
					'disabled' => defined( 'DISABLE_WP_CRON' ) && ! defined( 'GH_SHOW_DISABLE_WP_CRON_OPTION' ),
					'checked'  => defined( 'DISABLE_WP_CRON' ),
				],
			],
			'gh_purge_page_visits'                   => [
				'id'      => 'gh_purge_page_visits',
				'section' => 'page_tracking',
				'label'   => _x( 'Delete old page visit logs (recommended)', 'settings', 'groundhogg' ),
				'desc'    => __( 'To preserve storage in the database and overall performance it is recommended to delete old page visit logs.', 'groundhogg' ),
				'type'    => 'checkbox',
				'atts'    => [
					'label' => __( 'Enable' , 'groundhogg' ),
					'name'  => 'gh_purge_page_visits',
					'id'    => 'gh_purge_page_visits',
					'value' => 'on',
				],
			],
			'gh_page_visits_log_retention'           => [
				'id'      => 'gh_page_visits_log_retention',
				'section' => 'page_tracking',
				'label'   => _x( 'Log retention', 'settings', 'groundhogg' ),
				/* translators: %d: the number of retention days */
				'desc'    => sprintf( _x( 'The number of days to retain logged page visits. Logs older then <code>%d</code> days will be deleted.', 'settings', 'groundhogg' ), get_option( 'gh_page_visits_log_retention' ) ?: 90 ),
				'type'    => 'input',
				'atts'    => [
					'type'        => 'number',
					'min'         => 0,
					'class'       => 'input',
					'name'        => 'gh_page_visits_log_retention',
					'id'          => 'gh_page_visits_log_retention',
					'placeholder' => 90,
				],
			],
		];

		// Dependent settings
        if ( ! get_master_license() ){
            unset( $settings['gh_disable_geolocation_services'] ); // don't show if unlicensed
        }

        if ( ! is_staging_environment() ){
            unset( $settings['gh_allow_email_in_staging'] ); // don't show this option if not in staging
        }

		return apply_filters( 'groundhogg/admin/settings/settings', $settings );
	}

	/**
	 * Register all the settings
	 */
	public function register_settings() {

		do_action( 'groundhogg/admin/register_settings/before', $this );

		foreach ( $this->settings as $id => $setting ) {

			$setting = wp_parse_args( $setting, [
				'id'   => $id,
				'type' => 'input',
				'atts' => []
			] );

			$setting['atts'] = wp_parse_args( $setting['atts'], [
				'id'   => $id,
				'name' => $id
			] );

			$this->settings[ $id ] = $setting;

			if ( ! isset_not_empty( $this->sections, $setting['section'] ) ) {
				continue;
			}

			add_settings_field( $setting['id'], $setting['label'], array(
				$this,
				'settings_callback'
			), 'gh_' . $this->sections[ $setting['section'] ]['tab'], 'gh_' . $setting['section'], $setting );
			$args = isset_not_empty( $setting, 'args' ) ? $setting['args'] : [];
			register_setting( 'gh_' . $this->sections[ $setting['section'] ]['tab'], $setting['id'], $args );
		}

		do_action( 'groundhogg/admin/register_settings/after', $this );
	}

	/**
	 * Add a tab to the settings page
	 *
	 * @param string $id    if of the tab
	 * @param string $title title of the tab
	 *
	 * @return bool
	 */
	public function add_tab( $id = '', $title = '' ) {
		if ( ! $id || ! $title ) {
			return false;
		}


		$this->tabs[ $id ] = array(
			'id'    => $id,
			'title' => $title,
		);

		return true;
	}

	/**
	 * Add a section to a tab
	 *
	 * @param string $id    id of the section
	 * @param string $title title of the section
	 * @param string $tab   the tab
	 *
	 * @return bool
	 */
	public function add_section( $id = '', $title = '', $tab = '' ) {
		if ( ! $id || ! $title || ! $tab ) {
			return false;
		}


		$this->sections[ $id ] = array(
			'id'    => $id,
			'title' => $title,
			'tab'   => $tab,
		);

		return true;
	}

	/**
	 * Add a setting to the page
	 *
	 * @param array $args
	 *
	 * @return bool
	 */
	public function add_setting( $args = array() ) {
		$setting = wp_parse_args( $args, array(
				'id'      => '',
				'section' => 'misc',
				'label'   => '',
				'desc'    => '',
				'type'    => 'input',
				'atts'    => array(
					//keep brackets for backwards compat
					'name' => '',
					'id'   => '',
				)
			)
		);

		if ( empty( $setting['id'] ) ) {
			return false;
		}

		$this->settings[ $setting['id'] ] = $setting;

		return true;
	}

	/**
	 * Return the id of the active tab
	 *
	 * @return string
	 */
	private function active_tab() {
		// someone who can't manage the settings only has the Me tab
		return sanitize_key( get_request_var( 'tab', current_user_can( 'manage_options' ) ? 'general' : 'me' ) );
	}

	/**
	 * Return whether a tab has settings or not.
	 *
	 * @param $tab string the ID of the tab
	 *
	 * @return bool
	 */
	private function tab_has_settings( $tab = '' ) {

		if ( ! $tab ) {
			$tab = $this->active_tab();
		}

		global $wp_settings_sections;

		return isset( $wp_settings_sections[ 'gh_' . $tab ] );
	}

	/**
	 * If a cap is specific for the tab, check to see if the user has the required permissions...
	 *
	 * @param $tab
	 *
	 * @return bool
	 */
	private function user_can_access_tab( $tab = '' ) {

		if ( ! $tab ) {
			$tab = $this->active_tab();
		}

		return current_user_can( $this->tab_cap( get_array_var( $this->tabs, $tab ) ) );
	}

	/**
	 * Whether a tab shows in the navigation for the current user
	 *
	 * @param array $tab
	 *
	 * @return bool
	 */
	private function tab_is_listed( $tab ) {

		// Force API Tab, Licenses Tab & Me Tab
		if ( ! $this->tab_has_settings( $tab['id'] ) && ! in_array( $tab['id'], [
				'extensions',
				'api_tab',
				'me'
			] ) ) {
			return false;
		}

		return current_user_can( $this->tab_cap( $tab ) );
	}

	/**
	 * The id of the anchor placed in front of a setting so it can be linked to
	 *
	 * @param string $id the setting ID
	 *
	 * @return string
	 */
	public static function setting_anchor( $id ) {
		return 'setting-' . sanitize_key( $id );
	}

	/**
	 * Add the settings to the command palette, so they can be found from anywhere in the admin
	 *
	 * @param array $commands
	 *
	 * @return array
	 */
	public function command_palette_commands( $commands ) {

		// settings are not initialized yet, or the user can't use the settings page
		if ( ! is_array( $this->tabs ) || ! current_user_can( $this->get_cap() ) ) {
			return $commands;
		}

		$brand = white_labeled_name();

		// Content that is not made of registered settings, so it can still be found by what is on it
		$tab_keywords = [
			'api_tab'    => [
				__( 'Application Passwords', 'groundhogg' ),
				__( 'API Keys', 'groundhogg' ),
				__( 'REST API', 'groundhogg' ),
				__( 'Authentication', 'groundhogg' ),
			],
			'me'         => [
				__( 'Profile', 'groundhogg' ),
				__( 'Email Signature', 'groundhogg' ),
				__( 'Interface Theme', 'groundhogg' ),
				__( 'Sender From Name', 'groundhogg' ),
			],
			'extensions' => [
				__( 'License', 'groundhogg' ),
				__( 'Extensions', 'groundhogg' ),
				__( 'Add-ons', 'groundhogg' ),
			],
		];

		$tab_titles = [];

		foreach ( $this->tabs as $tab ) {

			if ( ! $this->tab_is_listed( $tab ) ) {
				continue;
			}

			$tab_titles[ $tab['id'] ] = $tab['title'];

			$section_titles = array_column( array_filter( $this->sections, function ( $section ) use ( $tab ) {
				return $section['tab'] === $tab['id'];
			} ), 'title' );

			$commands[] = [
				'name'     => 'groundhogg/settings/' . $tab['id'],
				/* translators: 1: plugin name, 2: settings tab */
				'label'    => sprintf( __( '%1$s Settings › %2$s', 'groundhogg' ), $brand, $tab['title'] ),
				'keywords' => array_merge( $section_titles, get_array_var( $tab_keywords, $tab['id'], [] ) ),
				'url'      => admin_page_url( $this->get_slug(), [ 'tab' => $tab['id'] ] ),
			];
		}

		foreach ( $this->settings as $id => $setting ) {

			$label   = wp_specialchars_decode( wp_strip_all_tags( get_array_var( $setting, 'label', '' ) ) );
			$section = get_array_var( $this->sections, get_array_var( $setting, 'section' ) );

			// hidden fields and buttons can't be found, and neither can anything that is not displayed
			if ( ! $label || ! $section || ! isset( $tab_titles[ $section['tab'] ] ) || in_array( get_array_var( $setting, 'type' ), [
					'hidden',
					'submit'
				] ) ) {
				continue;
			}

			// defined in wp-config.php, so there is nothing to change
			if ( maybe_get_option_from_constant( null, $id ) !== null && has_constant_support( $id ) ) {
				continue;
			}

			$desc = wp_trim_words( wp_specialchars_decode( wp_strip_all_tags( get_array_var( $setting, 'desc', '' ) ) ), 25 );

			$commands[] = [
				'name'     => 'groundhogg/settings/' . $id,
				/* translators: 1: plugin name, 2: settings tab, 3: setting name */
				'label'    => sprintf( __( '%1$s Settings › %2$s › %3$s', 'groundhogg' ), $brand, $tab_titles[ $section['tab'] ], $label ),
				'keywords' => array_merge( [ $section['title'], $desc ], (array) get_array_var( $setting, 'keywords', [] ) ),
				'url'      => admin_page_url( $this->get_slug(), [ 'tab' => $section['tab'] ], self::setting_anchor( $id ) ),
			];
		}

		return $commands;
	}

	/**
	 * @param $tab
	 *
	 * @return bool
	 */
	protected function tab_has_sections( $tab ) {
		return count( array_filter( $this->sections, function ( $section ) use ( $tab ) {
				return $section['tab'] == $tab;
			} ) ) >= 1;
	}

	public function page() {
		do_action( "groundhogg/admin/{$this->get_slug()}/before" );

		?>
        <div id="" class="gh-header is-sticky no-padding display-flex flex-start" style="margin-left:-20px;padding-right: 10px">
			<?php header_icon(); ?>
            <h1><?php esc_html_e( 'Settings', 'groundhogg' ); ?></h1>
	        <?php html()->license_nags(); ?>
	        <?php html()->review_nag_button(); ?>
	        <?php html()->notifications_button(); ?>
	        <?php html( html()->button( [
				'text'  => __( 'Save Changes' , 'groundhogg' ),
				'class' => 'gh-button primary',
				'id'    => 'save-from-header'
	        ] ) ) ?>
        </div>
        <h2 class="gh-nav nav-tab-wrapper">
			<?php foreach ( $this->tabs as $id => $tab ):

				if ( ! $this->tab_is_listed( $tab ) ) {
					continue;
				}

                $tab_url = admin_page_url( $this->get_slug(), [ 'tab' => $tab['id'] ] );
				?>
                <a href="<?php echo esc_url( $tab_url ); ?>"
                   class="nav-tab <?php echo $this->active_tab() == $tab['id'] ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $tab['title'] ); ?></a>
			<?php endforeach; ?>
        </h2>
        <script>
          document.getElementById('save-from-header').addEventListener('click', e => {
            document.getElementById('primary-submit').click()
          })</script>
        <div class="wrap">

            <div id="notices">
				<?php Plugin::instance()->notices->notices(); ?>
            </div>
            <hr class="wp-header-end">
			<?php

			$this->view();

			?>
        </div>
		<?php

		do_action( "groundhogg/admin/{$this->get_slug()}/after" );
	}

	/**
	 * Output the settings content
	 */
//    public function settings_content()
	public function view() {

        if ( ! $this->user_can_access_tab() ){
            $this->wp_die_no_access();
        }

        if ( method_exists( $this, 'view_' . $this->active_tab() ) ){
            call_user_func( [ $this, 'view_' . $this->active_tab() ] );
            return;
        }

		?>
        <style>
            td .select2,
            .gh-settings-row-control .select2 {
                max-width: 300px;
            }

            /* Settings linked to from the command palette */
            .gh-setting-anchor {
                display: block;
                height: 0;
                scroll-margin-top: 120px;
            }

            tr:has(.gh-setting-anchor:target) > th,
            tr:has(.gh-setting-anchor:target) > td,
            .gh-settings-row:has(.gh-setting-anchor:target) {
                animation: gh-setting-flash 2.4s ease-out;
            }

            @keyframes gh-setting-flash {
                0%, 40% {
                    background-color: rgba(255, 200, 0, .3);
                }
                100% {
                    background-color: transparent;
                }
            }
        </style>
        <div class="wrap">
			<?php

			settings_errors();
			$action = $this->tab_has_settings( $this->active_tab() ) ? 'options.php' : ''; ?>
            <form method="POST" enctype="multipart/form-data" action="<?php echo esc_attr( $action ); ?>">

                <!-- BEGIN SETTINGS -->
				<?php
				if ( $this->tab_has_settings() && $this->user_can_access_tab() ) {

					settings_fields( 'gh_' . $this->active_tab() );
					$this->do_sections( 'gh_' . $this->active_tab() );
					do_action( "groundhogg/admin/settings/{$this->active_tab()}/after_settings" );

					html( 'p', [], html()->button( [
						'text' => esc_html__( 'Save Changes', 'groundhogg' ),
						'class' => 'gh-button primary',
						'type'  => 'submit',
						'id'    => 'primary-submit'
					] ) );

				}

				do_action( "groundhogg/admin/settings/{$this->active_tab()}/after_submit" );
				?>
                <!-- END SETTINGS -->
            </form>
			<?php do_action( "groundhogg/admin/settings/{$this->active_tab()}/after_form" ); ?>
        </div>
        <?php
	}

	/**
	 * Print the sections of a tab as cards, in place of do_settings_sections() which prints a table for each section
	 *
	 * @param string $page the settings page the sections were registered for
	 */
	private function do_sections( $page ) {

		global $wp_settings_sections, $wp_settings_fields;

		if ( empty( $wp_settings_sections[ $page ] ) ) {
			return;
		}

		// the cards of sections that destroy data go last, whatever the order they were registered in
		$cards  = [];
		$danger = [];

		foreach ( (array) $wp_settings_sections[ $page ] as $section ) {

			// whatever the section prints itself, like a notice or a component of its own
			$intro = '';

			if ( $section['callback'] ) {
				ob_start();
				call_user_func( $section['callback'], $section );
				$intro = trim( ob_get_clean() );
			}

			// scripts have nothing to show, they don't make the section have an intro
			$scripts = '';

			if ( preg_match_all( '#<(script|style)\b.*?</\1>#is', $intro, $found ) ) {
				$scripts = implode( '', $found[0] );
				$intro   = trim( str_replace( $found[0], '', $intro ) );
			}

			ob_start();

			foreach ( (array) ( $wp_settings_fields[ $page ][ $section['id'] ] ?? [] ) as $field ) {
				Card_Sections::row( $field['title'], '', function () use ( $field ) {
					call_user_func( $field['callback'], $field['args'] );
				} );
			}

			$rows = trim( ob_get_clean() );

			if ( $intro === '' && $rows === '' ) {
				continue;
			}

			// add_settings_section() drops the keys it doesn't know, so look the section up by the id it was registered with
			$registered = get_array_var( $this->sections, substr( $section['id'], 3 ), [] );
			$is_danger  = (bool) get_array_var( $registered, 'danger' );

			// so the table of contents can link to the card
			$card_id = 'section-' . sanitize_html_class( substr( $section['id'], 3 ) );

			ob_start();

			// a badge is HTML next to the title, like a pill
			Card_Sections::section_start( $section['title'], '', get_array_var( $registered, 'badge', '' ), $is_danger ? 'danger' : '', $card_id );

			if ( $intro !== '' ) {
				Card_Sections::intro( $intro );
			}

			echo $scripts; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by the section
			echo $rows; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- printed by the fields

			Card_Sections::section_end();

			$card = [
				'id'     => $card_id,
				'title'  => $section['title'],
				'danger' => $is_danger,
				'html'   => ob_get_clean(),
			];

			if ( $is_danger ) {
				$danger[] = $card;
			} else {
				$cards[] = $card;
			}
		}

		$cards = array_merge( $cards, $danger );

		if ( ! $cards ) {
			return;
		}

		// a single card has nothing to jump between, more get a table of contents next to the cards
		$has_toc = count( $cards ) > 1;

		if ( $has_toc ) {
			echo '<div class="gh-settings-layout">';
		}

		echo '<div class="gh-settings-sections">';
		echo implode( '', wp_list_pluck( $cards, 'html' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the cards printed above
		echo '</div>';

		if ( $has_toc ) {
			$this->sections_toc( $cards );
			echo '</div>';
		}
	}

	/**
	 * A sticky list of the cards of a tab that jumps to the card that is clicked, and highlights the card being looked at
	 *
	 * @param array $cards the id, title, and whether it's a danger card, of each card in the order they are printed
	 */
	private function sections_toc( $cards ) {
		?>
        <nav class="gh-settings-toc" aria-label="<?php esc_attr_e( 'Settings sections', 'groundhogg' ); ?>">
            <ul>
				<?php foreach ( $cards as $card ): ?>
                    <li><a href="#<?php echo esc_attr( $card['id'] ); ?>" class="<?php echo $card['danger'] ? 'danger' : ''; ?>"><?php echo esc_html( $card['title'] ); ?></a></li>
				<?php endforeach; ?>
            </ul>
        </nav>
        <script>
          ( () => {
            const toc = document.currentScript.previousElementSibling
            const links = [...toc.querySelectorAll('a')]
            const cards = links.map(link => document.getElementById(link.hash.slice(1)))

            // while the page scrolls to a clicked card, that card stays highlighted, even if it can't reach the top
            let clicked = null
            let ticking = false

            const highlight = index => {

              links.forEach((link, i) => {
                link.classList.toggle('active', i === index)

                if (i === index) {
                  link.setAttribute('aria-current', 'true')
                } else {
                  link.removeAttribute('aria-current')
                }
              })

              // a long list scrolls on its own, keep the highlighted link in it
              const link = links[index]

              if (toc.scrollHeight > toc.clientHeight) {
                if (link.offsetTop < toc.scrollTop) {
                  toc.scrollTop = link.offsetTop
                } else if (link.offsetTop + link.offsetHeight > toc.scrollTop + toc.clientHeight) {
                  toc.scrollTop = link.offsetTop + link.offsetHeight - toc.clientHeight
                }
              }
            }

            const update = () => {
              ticking = false

              if (clicked !== null) {
                return
              }

              // the card being looked at is the last one whose top has gone up to where the list sticks, below the header
              const line = parseFloat(getComputedStyle(toc).top) + 30
              let index = 0

              cards.forEach((card, i) => {
                if (card.getBoundingClientRect().top <= line) {
                  index = i
                }
              })

              // the last cards may be too short to reach the line, at the bottom of the page the last one is it
              if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2) {
                index = cards.length - 1
              }

              highlight(index)
            }

            const onScroll = () => {
              if (!ticking) {
                ticking = true
                requestAnimationFrame(update)
              }
            }

            // the page arriving at the card, or the user scrolling again, ends the highlight of the clicked card
            const release = () => {
              clicked = null
            }

            links.forEach((link, i) => {
              link.addEventListener('click', e => {
                e.preventDefault()

                clicked = i
                highlight(i)

                const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches
                cards[i].scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' })
                history.replaceState(null, '', link.hash)
              })
            })

            window.addEventListener('scroll', onScroll, { passive: true })
            window.addEventListener('resize', onScroll)
            window.addEventListener('scrollend', release)
            window.addEventListener('wheel', release, { passive: true })
            window.addEventListener('touchstart', release, { passive: true })
            window.addEventListener('keydown', release)

            update()
          } )()
        </script>
		<?php
	}

	public function settings_callback( $field ) {

		// anchor so the setting can be linked to, for example from the command palette
		printf( '<span id="%s" class="gh-setting-anchor"></span>', esc_attr( self::setting_anchor( $field['id'] ) ) );

		$constant_value = maybe_get_option_from_constant( null, $field['id'] );

		// Check if the option has been defined instead
		if ( $constant_value !== null && has_constant_support( $field['id'] ) ) {

			// protected option
			if ( isset( $field['atts'] ) && isset( $field['atts']['type'] ) && $field['atts']['type'] === 'password' ) {
				printf(
					'<p class="description">%s</p>',
					sprintf(
					/* translators: %s: wp-config.php */
						esc_html__( 'This option has been defined elsewhere. Probably in %s.', 'groundhogg' ),
						'<code>wp-config.php</code>'
					)
				);

			return;
			}

			printf( '<p class="description">%s</p>', sprintf(
				/* translators: 1: constant value, 2: wp-config.php */
					esc_html__( 'This option has been defined elsewhere and is set to %1$s. Probably in %2$s.', 'groundhogg' ),
					'<code>' . esc_html( $constant_value ) . '</code>',
					'<code>wp-config.php</code>'
				)
			);

			return;
		}

		$default = get_array_var( $field['atts'], 'default' );
		$value   = Plugin::$instance->settings->get_option( $field['id'], $default );

		switch ( $field['type'] ) {
			case 'editor':
				$field['atts']['content']  = $value;
				$field['atts']['settings'] = [ 'editor_height' => 200 ];
				break;
			case 'select2':
			case 'dropdown_emails':
			case 'tag_picker':
				$field['atts']['selected'] = is_array( $value ) ? $value : [ $value ];
				break;
			case 'dropdown':
			case 'dropdown_owners':
			case 'button_toggle':
				$field['atts']['selected'] = $value;
				break;
			case 'checkbox':
				$field['atts']['checked'] = (bool) $value;
				break;
			case 'checkboxes':
				$field['atts']['checked'] = $value;
				break;
			case 'input':
			default:
				$field['atts']['value'] = $value;
				break;
		}

		$field['atts']['id'] = esc_attr( sanitize_key( $field['id'] ) );
        $method = $field['type'];

        if ( method_exists( HTML::class, $method ) ) {

	        html( 'div', [ 'style' => [ 'max-width' => '700px' ] ], call_user_func( array(
		        html(),
		        $field['type']
	        ), $field['atts'] ) );

	        if ( isset( $field['desc'] ) && $desc = $field['desc'] ) {
		        printf( '<p class="description">%s</p>', wp_kses_post( $desc ) );
	        }

        }
	}


}
