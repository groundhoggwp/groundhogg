<?php

namespace Groundhogg;


// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Roles Class
 *
 * This class handles the role creation and assignment of capabilities for those roles.
 *
 * These roles let us have Sales People, Marketers, etc, each of whom can do
 * certain things within the CRM
 *
 * @since 1.4.4
 */
abstract class Roles {

	/**
	 * Roles constructor.
	 */
	public function __construct() {
		add_action( 'groundhogg/activated', [ $this, 'install_roles_and_caps' ] );
		add_filter( 'map_meta_cap', [ $this, 'map_meta_cap' ], 10, 4 );

		// User Role Editor integration, lists our caps under a "Groundhogg" group
		add_filter( 'ure_capabilities_groups_tree', [ $this, 'ure_register_caps_group' ] );
		add_filter( 'ure_custom_capability_groups', [ $this, 'ure_assign_cap_group' ], 10, 2 );
	}

	/**
	 * Register the Groundhogg group in the User Role Editor capabilities list
	 *
	 * @param array $groups
	 *
	 * @return array
	 */
	public function ure_register_caps_group( $groups ) {
		$groups['groundhogg'] = [
			'caption' => 'Groundhogg',
			'parent'  => 'all',
			'level'   => 1,
		];

		return $groups;
	}

	/**
	 * Put the caps managed by this class in the Groundhogg group in User Role Editor
	 *
	 * @param string[] $groups
	 * @param string   $cap_id
	 *
	 * @return string[]
	 */
	public function ure_assign_cap_group( $groups, $cap_id ) {
		if ( in_array( $cap_id, $this->get_all_caps(), true ) ) {
			$groups[] = 'groundhogg';
		}

		return $groups;
	}

	/**
	 * Every cap this class adds to roles, based on the get_{role}_caps() methods.
	 * Classes with a more precise list can override this.
	 *
	 * @return string[]
	 */
	public function get_all_caps() {
		$roles = array_unique( array_merge( [ 'administrator' ], array_keys( $this->get_wp_roles()->roles ) ) );
		$caps  = [];

		foreach ( $roles as $role ) {
			if ( method_exists( $this, "get_{$role}_caps" ) ) {
				$caps = array_merge( $caps, call_user_func( [ $this, "get_{$role}_caps" ] ) );
			}
		}

		return array_unique( $caps );
	}

	/**
	 * Map cap to primitive
	 *
	 * @param $caps    array
	 * @param $cap     string
	 * @param $user_id int
	 * @param $args    array
	 */
	public function map_meta_cap( $caps, $cap, $user_id, $args ) {
		return $caps;
	}

	public function install_roles_and_caps() {
		$this->add_roles();
		$this->add_caps();
	}

	public function remove_roles_and_caps() {
		$this->remove_caps();
		$this->remove_roles();
	}

	/**
	 * Returns an array  of role => [
	 *  'role' => '',
	 *  'name' => '',
	 *  'caps' => []
	 * ]
	 *
	 * In this case caps should just be the meta cap map for other WP related stuff.
	 *
	 * @return array[]
	 */
	abstract public function get_roles();

	/**
	 * Add new shop roles with default WP caps
	 *
	 * @return void
	 * @since 1.4.4
	 */
	public function add_roles() {

		$roles = $this->get_roles();

		if ( empty( $roles ) ) {
			return;
		}

		foreach ( $roles as $role_args ) {

			$role_args = wp_parse_args( $role_args, [
				'role' => '',
				'name' => '',
				'caps' => [],
			] );

			add_role( $role_args['role'], $role_args['name'], $role_args['caps'] );
		}

	}

	/**
	 * Remove the roles from Groundhogg
	 */
	public function remove_roles() {
		$roles = $this->get_roles();

		foreach ( $roles as $role ) {
			$this->get_wp_roles()->remove_role( $role['role'] );
		}
	}

	/**
	 * Return the WP_Roles instance.
	 *
	 * @return \WP_Roles
	 */
	public function get_wp_roles() {
		global $wp_roles;

		if ( class_exists( 'WP_Roles' ) ) {
			if ( ! isset( $wp_roles ) ) {
				$wp_roles = new \WP_Roles();
			}
		}

		return $wp_roles;
	}

	/**
	 * Give each role its default capabilities, but only a role that has none of them yet. This runs on every
	 * activation, of core or of any add-on, and on a reset, so a role that has any of them, even set to false, has
	 * been set up before and is left as it is. Otherwise every capability a site took away from a role, like
	 * view_contact_pii, would come back. A capability added in an update is granted by that update.
	 *
	 * Known gaps, both rare:
	 * - A role that had every one of a class's capabilities taken away looks like one that was never set up, so it
	 *   gets them all back on the next activation. WP_Role::remove_cap() and role editors unset the key rather than
	 *   set it to false, so there's nothing to tell them apart. An add-on's class has only a few capabilities, so that
	 *   is likelier there than for core's.
	 * - Old updates that called this to add a new capability to roles that already had others, like core 2.7.10 and
	 *   Pipeline 3.0, now add nothing on a site that jumps straight from before them.
	 *
	 * It is advised that any custom roles have been added before calling this function.
	 *
	 * @return void
	 * @global \WP_Roles $wp_roles
	 * @since  1.4.4
	 */
	public function add_caps() {
		// WP_Roles::add_cap() saves the option but doesn't update the cached WP_Role objects that user_can() checks,
		// so new caps only apply from the next request unless the roles are reloaded with wp_roles()->for_site()
		$wp_roles = $this->get_wp_roles();

		$roles = array_keys( $wp_roles->roles );

		foreach ( $roles as $role ) {

			if ( method_exists( $this, "get_{$role}_caps" ) ) {

				$caps = call_user_func( [ $this, "get_{$role}_caps" ] );

				$has = $wp_roles->roles[ $role ]['capabilities'] ?? [];

				// the role was set up before, keep what the site did with it
				if ( ! empty( array_intersect_key( (array) $has, array_flip( $caps ) ) ) ) {
					continue;
				}

				foreach ( $caps as $cap ) {

					$wp_roles->add_cap( $role, $cap );

				}

			}

		}
	}

	/**
	 * Remove core post type capabilities (called on uninstall)
	 *
	 * @return void
	 * @since 1.5.2
	 */
	public function remove_caps() {

		$wp_roles = $this->get_wp_roles();

		$roles = array_keys( $wp_roles->roles );

		foreach ( $roles as $role ) {

			if ( method_exists( $this, "get_{$role}_caps" ) ) {

				$caps = call_user_func( [ $this, "get_{$role}_caps" ] );

				foreach ( $caps as $cap ) {

					$wp_roles->remove_cap( $role, $cap );

				}

			}

		}

	}

	/**
	 * Return a cap to check against the admin to ensure caps are also installed.
	 *
	 * @return mixed
	 */
	abstract protected function get_admin_cap_check();

	/**
	 * Whether the custom roles have been installed
	 *
	 * @return bool
	 */
	public function roles_are_installed() {
		$installed_roles = array_keys( wp_roles()->roles );
		$our_roles       = wp_list_pluck( $this->get_roles(), 'role' );

		// If our roles were installed this should be empty
		$missing_roles = array_diff( $our_roles, $installed_roles );

		// There are no missing roles and the admin capo is there.
		return empty( $missing_roles ) && get_role( 'administrator' )->has_cap( $this->get_admin_cap_check() );
	}

}
