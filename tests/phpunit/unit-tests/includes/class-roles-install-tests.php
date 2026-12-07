<?php

use Groundhogg\Pii;
use Groundhogg\Plugin;

/**
 * Installing roles and caps runs on every activation of core or an add-on, and on a reset. It gives a role its
 * default capabilities only when the role has none of them yet, so what a site took away from a role stays away.
 *
 * @see \Groundhogg\Roles::add_caps()
 */
class Roles_Install_Tests extends GH_UnitTestCase {

	const ROLES = [ 'administrator', 'marketer', 'sales_manager', 'sales_rep' ];

	/**
	 * @var array[] role => capabilities before the test
	 */
	protected $caps_before = [];

	public function setUp(): void {
		parent::setUp();

		// the roles live in memory as well as in the database, so the transaction rollback doesn't restore them
		foreach ( self::ROLES as $role_name ) {
			$this->caps_before[ $role_name ] = get_role( $role_name )->capabilities;
		}
	}

	public function tearDown(): void {

		foreach ( $this->caps_before as $role_name => $caps ) {

			$role = get_role( $role_name );

			foreach ( array_keys( $role->capabilities ) as $cap ) {
				if ( ! array_key_exists( $cap, $caps ) ) {
					$role->remove_cap( $cap );
				}
			}

			foreach ( $caps as $cap => $grant ) {
				if ( ! array_key_exists( $cap, $role->capabilities ) || $role->capabilities[ $cap ] !== $grant ) {
					$role->add_cap( $cap, $grant );
				}
			}
		}

		parent::tearDown();
	}

	/**
	 * What activation runs, then reload the roles like the next request would
	 */
	protected function install() {
		Plugin::instance()->roles->install_roles_and_caps();
		wp_roles()->for_site();
	}

	public function test_a_role_with_none_of_the_caps_gets_them_all() {

		$caps = Plugin::instance()->roles->get_marketer_caps();
		$role = get_role( 'marketer' );

		foreach ( $caps as $cap ) {
			$role->remove_cap( $cap );
		}

		$this->install();

		$role = get_role( 'marketer' );

		foreach ( $caps as $cap ) {
			$this->assertTrue( $role->has_cap( $cap ), $cap );
		}
	}

	public function test_caps_taken_away_from_a_role_stay_away() {

		get_role( 'sales_rep' )->remove_cap( Pii::CAP );
		get_role( 'sales_rep' )->remove_cap( 'import_contacts' );
		get_role( 'administrator' )->remove_cap( 'export_contacts' );

		$this->install();

		$this->assertFalse( get_role( 'sales_rep' )->has_cap( Pii::CAP ) );
		$this->assertFalse( get_role( 'sales_rep' )->has_cap( 'import_contacts' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'export_contacts' ) );

		// the rest of the role is untouched
		$this->assertTrue( get_role( 'sales_rep' )->has_cap( 'view_contacts' ) );
	}

	public function test_a_cap_set_to_false_stays_false() {

		get_role( 'sales_manager' )->add_cap( 'export_contacts', false );

		$this->install();

		$this->assertArrayHasKey( 'export_contacts', get_role( 'sales_manager' )->capabilities );
		$this->assertFalse( get_role( 'sales_manager' )->capabilities['export_contacts'] );
	}

	public function test_one_role_set_up_and_another_not() {

		// marketer has never had any, sales_rep was set up and had a cap taken away
		$marketer_caps = Plugin::instance()->roles->get_marketer_caps();

		foreach ( $marketer_caps as $cap ) {
			get_role( 'marketer' )->remove_cap( $cap );
		}

		get_role( 'sales_rep' )->remove_cap( Pii::CAP );

		$this->install();

		$this->assertTrue( get_role( 'marketer' )->has_cap( 'edit_emails' ) );
		$this->assertFalse( get_role( 'sales_rep' )->has_cap( Pii::CAP ) );
	}
}
