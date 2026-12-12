<?php

use Groundhogg\Contact;
use function Groundhogg\check_permissions_key;
use function Groundhogg\generate_permissions_key;
use function Groundhogg\get_db;
use function Groundhogg\invalidate_contact_permissions_keys;
use function Groundhogg\pass_hasher;
use function Groundhogg\signed_permissions_key;
use function Groundhogg\Ymd_His;

/**
 * Most permissions keys are signed instead of stored, so sending an email writes nothing for a key nobody uses.
 * auto_login keys and keys deleted after use are still stored.
 *
 * @see \Groundhogg\permissions_key_is_stored()
 * @see \Groundhogg\check_signed_permissions_key()
 */
class Signed_Permissions_Keys_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		wp_cache_flush();
	}

	/**
	 * A fresh copy of a contact, as a later request would load it
	 *
	 * @return \Groundhogg\Contact
	 */
	protected function reload( $id ) {
		return new Contact( $id );
	}

	protected function contact() {
		return $this->reload( self::factory()->contacts->create() );
	}

	protected function stored_keys( $contact, $usage = '' ) {
		$query = [ 'contact_id' => $contact->get_id() ];

		if ( $usage ) {
			$query['usage_type'] = $usage;
		}

		return get_db( 'permissions_keys' )->query( $query );
	}

	public function test_a_preferences_key_works_and_nothing_is_stored() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences' );

		$this->assertCount( 0, $this->stored_keys( $contact ) );
		$this->assertTrue( check_permissions_key( $key, $this->reload( $contact->get_id() ), 'preferences' ) );
	}

	public function test_a_key_can_be_used_more_than_once() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'view_archive' );

		$this->assertTrue( check_permissions_key( $key, $contact, 'view_archive' ) );
		$this->assertTrue( check_permissions_key( $key, $contact, 'view_archive' ) );
	}

	public function test_a_key_fits_the_one_click_unsubscribe_route() {

		$key = generate_permissions_key( $this->contact(), 'preferences' );

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]+$/', $key );
	}

	public function test_a_key_is_only_for_its_usage() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'view_archive' );

		$this->assertFalse( check_permissions_key( $key, $contact, 'preferences' ) );
		$this->assertFalse( check_permissions_key( $key, $contact, 'download_files' ) );
	}

	public function test_a_key_is_only_for_its_contact() {

		$contact = $this->contact();
		$other   = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences' );

		$this->assertFalse( check_permissions_key( $key, $other, 'preferences' ) );
	}

	public function test_an_expired_key_fails() {

		$contact = $this->contact();
		$key     = signed_permissions_key( $contact, 'preferences', time() - 1 );

		$this->assertFalse( check_permissions_key( $key, $contact, 'preferences' ) );
	}

	public function test_a_key_with_a_changed_expiry_fails() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences', HOUR_IN_SECONDS );

		$signature = substr( $key, - 32 );
		$expires   = (int) base_convert( substr( $key, 0, - 32 ), 36, 10 );
		$extended  = base_convert( (string) ( $expires + YEAR_IN_SECONDS ), 10, 36 ) . $signature;

		$this->assertFalse( check_permissions_key( $extended, $contact, 'preferences' ) );
	}

	public function test_a_key_with_a_changed_signature_fails() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences' );
		$last    = substr( $key, - 1 );
		$changed = substr( $key, 0, - 1 ) . ( $last === '0' ? '1' : '0' );

		$this->assertFalse( check_permissions_key( $changed, $contact, 'preferences' ) );
	}

	public function test_changing_the_email_address_breaks_the_key() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences' );

		$contact->update( [ 'email' => uniqid( 'new-' ) . '@example.test' ] );

		$this->assertFalse( check_permissions_key( $key, $this->reload( $contact->get_id() ), 'preferences' ) );
	}

	public function test_changing_the_email_address_without_the_hook_still_breaks_the_key() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences' );

		// straight to the table, so the hook that invalidates keys doesn't run
		get_db( 'contacts' )->update( $contact->get_id(), [ 'email' => uniqid( 'new-' ) . '@example.test' ] );

		$this->assertFalse( check_permissions_key( $key, $this->reload( $contact->get_id() ), 'preferences' ) );
	}

	public function test_invalidating_breaks_signed_keys_but_not_new_ones() {

		$contact = $this->contact();
		$old     = generate_permissions_key( $contact, 'preferences' );

		invalidate_contact_permissions_keys( $contact );

		$contact = $this->reload( $contact->get_id() );
		$new     = generate_permissions_key( $contact, 'preferences' );

		$this->assertFalse( check_permissions_key( $old, $contact, 'preferences' ) );
		$this->assertTrue( check_permissions_key( $new, $contact, 'preferences' ) );
	}

	public function test_invalidating_one_signed_usage_breaks_them_all() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'view_archive' );

		invalidate_contact_permissions_keys( $contact, 'preferences' );

		$this->assertFalse( check_permissions_key( $key, $this->reload( $contact->get_id() ), 'view_archive' ) );
	}

	public function test_invalidating_auto_login_leaves_signed_keys_alone() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'preferences' );

		invalidate_contact_permissions_keys( $contact, 'auto_login' );

		$this->assertTrue( check_permissions_key( $key, $this->reload( $contact->get_id() ), 'preferences' ) );
	}

	public function test_auto_login_keys_are_stored() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'auto_login', DAY_IN_SECONDS );

		$this->assertCount( 1, $this->stored_keys( $contact, 'auto_login' ) );
		$this->assertTrue( check_permissions_key( $key, $contact, 'auto_login' ) );
	}

	public function test_a_signed_auto_login_key_is_refused() {

		$contact = $this->contact();
		$key     = signed_permissions_key( $contact, 'auto_login', time() + DAY_IN_SECONDS );

		$this->assertFalse( check_permissions_key( $key, $contact, 'auto_login' ) );
	}

	public function test_a_key_deleted_after_use_is_stored_and_only_works_once() {

		$contact = $this->contact();
		$key     = generate_permissions_key( $contact, 'edd_restore_cart', DAY_IN_SECONDS, true );

		$this->assertCount( 1, $this->stored_keys( $contact, 'edd_restore_cart' ) );
		$this->assertTrue( check_permissions_key( $key, $contact, 'edd_restore_cart' ) );
		$this->assertFalse( check_permissions_key( $key, $contact, 'edd_restore_cart' ) );
		$this->assertCount( 0, $this->stored_keys( $contact, 'edd_restore_cart' ) );
	}

	public function test_a_key_stored_before_keys_were_signed_still_works() {

		$contact = $this->contact();
		$key     = wp_generate_password( 20, false );

		// what generate_permissions_key() used to do for every key
		get_db( 'permissions_keys' )->add( [
			'contact_id'      => $contact->get_id(),
			'usage_type'      => 'preferences',
			'permissions_key' => pass_hasher()->HashPassword( $key ),
			'expiration_date' => Ymd_His( time() + WEEK_IN_SECONDS ),
		] );

		$this->assertTrue( check_permissions_key( $key, $contact, 'preferences' ) );
		$this->assertFalse( check_permissions_key( wp_generate_password( 20, false ), $contact, 'preferences' ) );
	}
}
