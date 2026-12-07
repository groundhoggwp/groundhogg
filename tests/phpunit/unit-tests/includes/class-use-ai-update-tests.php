<?php

use Groundhogg\AI\AI;
use Groundhogg\Main_Updater;
use Groundhogg\Pii;
use Groundhogg\Plugin;

/**
 * The 4.13 update gives use_ai to the roles that have it by default, and changes nothing else. It used to put back
 * every default capability of every role, including ones a site took away on purpose like view_contact_pii.
 *
 * @see Main_Updater::grant_use_ai()
 */
class Use_Ai_Update_Tests extends GH_UnitTestCase {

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

		// a site from before the capability
		get_role( 'administrator' )->remove_cap( AI::CAP );
		get_role( 'marketer' )->remove_cap( AI::CAP );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );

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
	 * Run the callback of a version's update
	 *
	 * @param string $version
	 *
	 * @return void
	 */
	protected function run_update( string $version ) {

		$updater = Plugin::instance()->updater;
		$method  = new ReflectionMethod( $updater, 'get_updates' );
		$method->setAccessible( true );

		call_user_func( $method->invoke( $updater )[ $version ]['callback'] );

		// read the roles back from what was saved, WP_Roles::add_cap() saves a cap without changing the WP_Role objects
		wp_roles()->for_site();
	}

	public function test_the_update_leaves_capabilities_a_role_was_without_alone() {

		get_role( 'sales_rep' )->remove_cap( Pii::CAP );
		get_role( 'sales_rep' )->remove_cap( 'import_contacts' );
		get_role( 'administrator' )->remove_cap( 'export_contacts' );

		$rep = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		$this->assertTrue( Pii::is_restricted( $rep ) );

		$this->run_update( '4.13' );

		$this->assertArrayNotHasKey( Pii::CAP, get_role( 'sales_rep' )->capabilities );
		$this->assertArrayNotHasKey( 'import_contacts', get_role( 'sales_rep' )->capabilities );
		$this->assertArrayNotHasKey( 'export_contacts', get_role( 'administrator' )->capabilities );
		$this->assertTrue( Pii::is_restricted( $rep ) );
		$this->assertFalse( user_can( $rep, 'import_contacts' ) );
	}

	public function test_administrators_and_marketers_without_it_get_it() {

		$this->run_update( '4.13' );

		$this->assertTrue( get_role( 'administrator' )->capabilities[ AI::CAP ] );
		$this->assertTrue( get_role( 'marketer' )->capabilities[ AI::CAP ] );
		$this->assertTrue( user_can( self::factory()->user->create( [ 'role' => 'marketer' ] ), AI::CAP ) );
	}

	public function test_a_role_that_was_denied_it_stays_denied() {

		get_role( 'marketer' )->add_cap( AI::CAP, false );

		$this->run_update( '4.13' );

		$this->assertFalse( get_role( 'marketer' )->capabilities[ AI::CAP ] );
		$this->assertFalse( user_can( self::factory()->user->create( [ 'role' => 'marketer' ] ), AI::CAP ) );
		$this->assertTrue( get_role( 'administrator' )->capabilities[ AI::CAP ] );
	}

	public function test_roles_that_do_not_have_it_by_default_do_not_get_it() {

		$this->run_update( '4.13' );

		foreach ( [ 'sales_manager', 'sales_rep', 'editor', 'subscriber' ] as $role_name ) {
			$this->assertArrayNotHasKey( AI::CAP, get_role( $role_name )->capabilities, $role_name );
		}
	}

	public function test_the_user_who_runs_the_update_can_use_ai_on_that_request() {

		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );

		// the caps of the user are worked out when they are set, before the update runs
		wp_set_current_user( 0 );
		wp_set_current_user( $admin );

		$this->assertFalse( current_user_can( AI::CAP ) );

		Main_Updater::grant_use_ai();

		$this->assertTrue( current_user_can( AI::CAP ) );
	}
}
