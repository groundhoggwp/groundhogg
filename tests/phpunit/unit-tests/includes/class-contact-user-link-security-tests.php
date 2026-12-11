<?php

use Groundhogg\Contact;
use function Groundhogg\can_link_contact_to_user;
use function Groundhogg\do_replacements;
use function Groundhogg\get_contactdata;
use function Groundhogg\get_db;
use function Groundhogg\is_sending;

/**
 * A contact's linked WP user decides whose account its {auto_login_link} signs in as, so linking
 * a contact to a user must not be possible for everyone who can merely edit contacts.
 *
 * The reported chain (CVE-2026-104725): a sales_rep points one of their contacts at an
 * administrator via the `user` / `user_id` field, writes a note containing {auto_login_link},
 * reads the minted key back and visits the auto-login URL.
 *
 * Note the contacts table only lets one contact hold a given user_id (a second link is dropped
 * and re-derived from matching emails), so the chain needs a target user that has no contact of
 * its own. Creating a user also creates its contact, hence detach_user_contact() below: without it
 * every link attempt is dropped by the table and these tests would pass without testing the guard.
 *
 * @see \Groundhogg\can_link_contact_to_user()
 * @see Contact::sanitize_columns() the guard that covers both create() and update()
 * @see \Groundhogg\maybe_permissions_key_url()
 * @see \Groundhogg\Replacements::replacement_auto_login_link()
 */
class Contact_User_Link_Security_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		// is_sending() is process-wide static state that email tests can leave switched on, which
		// would make {auto_login_link} take the "sending an email" branch instead of the one under test
		is_sending( false );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @return Contact a contact owned by the given rep, not linked to any user
	 */
	protected function owned_contact( $owner_id ) {
		return get_contactdata( self::factory()->contacts->create( [ 'owner_id' => $owner_id ] ) );
	}

	/**
	 * Frees up a user so another contact can be linked to it.
	 */
	protected function detach_user_contact( $user_id ) {
		get_db( 'contacts' )->update( [ 'user_id' => $user_id ], [ 'user_id' => 0 ] );
	}

	/**
	 * What is actually stored, bypassing the per-request contact cache.
	 */
	protected function linked_user_id( $contact_id ) {
		return absint( get_db( 'contacts' )->get( $contact_id )->user_id );
	}

	/**
	 * @return int an administrator with no contact record, the target of the reported chain
	 */
	protected function contactless_admin() {
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->detach_user_contact( $admin_id );

		return $admin_id;
	}

	/* ---------------------------------------------------------------------
	 * Linking a contact to a user
	 * ------------------------------------------------------------------- */

	public function test_control_link_to_a_free_user_works_without_a_logged_in_user() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		// cron / CLI / registration hooks run without a logged-in user
		$contact->update( [ 'user_id' => $admin_id ] );

		$this->assertSame( $admin_id, $this->linked_user_id( $contact->get_id() ) );
	}

	public function test_rep_cannot_link_contact_to_admin_via_update() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		$this->assertTrue( current_user_can( 'edit_contact', $contact ) );
		$this->assertFalse( current_user_can( 'edit_users' ) );

		$contact->update( [ 'user_id' => $admin_id ] );

		$this->assertSame( 0, $this->linked_user_id( $contact->get_id() ) );
	}

	public function test_rep_cannot_link_contact_to_admin_via_create() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		wp_set_current_user( $rep_id );

		$contact = new Contact( [
			'email'   => 'created-by-rep@example.test',
			'user_id' => $admin_id,
		] );

		$this->assertTrue( $contact->exists() );
		$this->assertSame( 0, $this->linked_user_id( $contact->get_id() ) );
	}

	public function test_rep_cannot_link_contact_to_admin_via_rest() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		$request = new WP_REST_Request( 'PATCH', '/gh/v4/contacts/' . $contact->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'data' => [ 'user_id' => $admin_id, 'first_name' => 'Changed' ] ] ) );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );

		// The rest of the update still goes through, only the user link is dropped
		$this->assertSame( 'Changed', get_db( 'contacts' )->get( $contact->get_id() )->first_name );
		$this->assertSame( 0, $this->linked_user_id( $contact->get_id() ) );
	}

	/**
	 * @param array $contact the v3 `contact` payload
	 *
	 * @return WP_REST_Response
	 */
	protected function v3_create_contact( array $contact ) {
		$request = new WP_REST_Request( 'POST', '/gh/v3/contacts' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'contact' => $contact ] ) );

		return rest_do_request( $request );
	}

	/**
	 * POST /gh/v3/contacts upserts by email. It used to write straight to the DB class, which
	 * skipped the guard in Contact::sanitize_columns() (the reported chain's first step).
	 */
	public function test_rep_cannot_rebind_own_contact_to_admin_via_v3_create() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		$response = $this->v3_create_contact( [
			'email'      => $contact->get_email(),
			'first_name' => 'Changed',
			'user_id'    => $admin_id,
		] );

		$this->assertSame( 200, $response->get_status() );

		// The rest of the upsert still goes through, only the user link is dropped
		$this->assertSame( 'Changed', get_db( 'contacts' )->get( $contact->get_id() )->first_name );
		$this->assertSame( 0, $this->linked_user_id( $contact->get_id() ) );
		$this->assertSame( 'Changed', $response->get_data()['contact']['data']['first_name'] );
	}

	public function test_rep_cannot_create_contact_linked_to_admin_via_v3_create() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		wp_set_current_user( $rep_id );

		$response = $this->v3_create_contact( [
			'email'   => 'v3-created-by-rep@example.test',
			'user_id' => $admin_id,
		] );

		$this->assertSame( 200, $response->get_status() );

		$id = $response->get_data()['contact']['ID'];

		$this->assertSame( 'v3-created-by-rep@example.test', get_db( 'contacts' )->get( $id )->email );
		$this->assertSame( 0, $this->linked_user_id( $id ) );
	}

	public function test_v3_create_cannot_upsert_a_contact_the_rep_cannot_edit() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $admin_id );

		wp_set_current_user( $rep_id );

		$this->assertFalse( current_user_can( 'edit_contact', $contact ) );

		$response = $this->v3_create_contact( [
			'email'      => $contact->get_email(),
			'first_name' => 'Hijacked',
		] );

		$this->assertSame( 401, $response->get_status() );
		$this->assertNotSame( 'Hijacked', get_db( 'contacts' )->get( $contact->get_id() )->first_name );
	}

	public function test_v3_create_still_creates_with_meta_and_tags() {

		$rep_id = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		wp_set_current_user( $rep_id );

		$response = $this->v3_create_contact( [
			'email'      => 'v3-new@example.test',
			'first_name' => 'Nova',
			'meta'       => [ 'favourite_colour' => 'green' ],
			'tags'       => [ 'v3-tag' ],
		] );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data()['contact'];

		$this->assertSame( 'Nova', $data['data']['first_name'] );
		$this->assertSame( $rep_id, $data['data']['owner_id'] );
		$this->assertSame( 'green', $data['meta']['favourite_colour'] );
		$this->assertCount( 1, $data['tags'] );
	}

	public function test_rep_cannot_link_contact_to_user_that_does_not_exist() {

		$rep_id  = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		$contact->update( [ 'user_id' => 999999 ] );

		$this->assertSame( 0, $this->linked_user_id( $contact->get_id() ) );
	}

	public function test_admin_can_link_contact_to_user() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$other_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$this->detach_user_contact( $other_id );
		$contact = $this->owned_contact( $admin_id );

		wp_set_current_user( $admin_id );

		$contact->update( [ 'user_id' => $other_id ] );

		$this->assertSame( $other_id, $this->linked_user_id( $contact->get_id() ) );
	}

	public function test_rep_can_link_a_contact_to_themselves_via_update() {

		$rep_id = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$this->detach_user_contact( $rep_id );
		$contact = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		$contact->update( [ 'user_id' => $rep_id ] );

		$this->assertSame( $rep_id, $this->linked_user_id( $contact->get_id() ) );
	}

	public function test_unlinking_and_background_contexts_are_unaffected() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		wp_set_current_user( $rep_id );
		$this->assertTrue( can_link_contact_to_user( 0 ), 'unlinking' );
		$this->assertTrue( can_link_contact_to_user( $rep_id ), 'linking to yourself' );
		$this->assertFalse( can_link_contact_to_user( $admin_id ), 'linking to someone else' );

		wp_set_current_user( 0 );
		$this->assertTrue( can_link_contact_to_user( $admin_id ), 'no logged in user' );
	}

	public function test_can_link_filter_can_deny() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );

		$this->assertTrue( can_link_contact_to_user( $admin_id ) );

		add_filter( 'groundhogg/contact/can_link_to_user', '__return_false' );

		$this->assertFalse( can_link_contact_to_user( $admin_id ) );

		remove_filter( 'groundhogg/contact/can_link_to_user', '__return_false' );
	}

	/* ---------------------------------------------------------------------
	 * {auto_login_link} outside of email sending
	 *
	 * These cover contacts that were linked before the fix was installed, and the
	 * email-match route to a link, so they don't depend on the guard above.
	 * ------------------------------------------------------------------- */

	public function test_auto_login_link_has_no_key_for_a_contact_linked_to_another_user() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		$target = $this->owned_contact( $rep_id );
		$target->update( [ 'user_id' => $admin_id ] ); // no logged in user, as a pre-fix link would have been
		$this->assertSame( $admin_id, $this->linked_user_id( $target->get_id() ) );

		wp_set_current_user( $rep_id );

		$content = do_replacements( 'Link: {auto_login_link}', $target->get_id() );

		$this->assertStringContainsString( '/auto-login', $content );
		$this->assertStringNotContainsString( 'pk=', $content );
	}

	public function test_auto_login_link_has_no_key_even_if_the_reps_own_contact_was_linked_to_admin() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );

		$own = get_contactdata( $rep_id, true );
		$this->assertTrue( $own->exists() );

		// The rep's own contact is the "current contact" (their email, tracked by their cookie)
		// but it was linked to the admin
		$own->update( [ 'user_id' => $admin_id ] );
		$this->assertSame( $admin_id, $this->linked_user_id( $own->get_id() ) );
		\Groundhogg\tracking()->add_tracking_cookie_param( 'contact_id', $own->get_id() );

		wp_set_current_user( $rep_id );

		$content = do_replacements( 'Link: {auto_login_link}', $own->get_id() );

		$this->assertStringNotContainsString( 'pk=', $content );
	}

	public function test_auto_login_link_has_no_key_outside_of_sending_even_for_the_logged_in_users_own_contact() {

		$rep_id = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$own    = get_contactdata( $rep_id, true );

		$this->assertTrue( $own->exists() );
		$this->assertSame( $rep_id, $this->linked_user_id( $own->get_id() ) );

		wp_set_current_user( $rep_id );

		$content = do_replacements( 'Link: {auto_login_link}', $own->get_id() );

		$this->assertStringContainsString( '/auto-login', $content );
		$this->assertStringNotContainsString( 'pk=', $content );
		$this->assertCount( 0, get_db( 'permissions_keys' )->query( [
			'contact_id' => $own->get_id(),
			'usage_type' => 'auto_login',
		] ) );
	}

	public function test_full_reported_chain_does_not_yield_an_admin_login_key() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		// 1. link the contact to the admin
		$contact->update( [ 'user_id' => $admin_id ] );

		// 2. note containing the merge tag, created as the rep would over REST
		$note = new \Groundhogg\Classes\Note();
		$note->create( [
			'object_type' => 'contact',
			'object_id'   => $contact->get_id(),
			'content'     => '{auto_login_link}',
		] );

		// 3. there is no key to read back, and none was stored
		$this->assertStringNotContainsString( 'pk=', $note->content );
		$this->assertCount( 0, get_db( 'permissions_keys' )->query( [
			'contact_id' => $contact->get_id(),
			'usage_type' => 'auto_login',
		] ) );
	}

	/* ---------------------------------------------------------------------
	 * Meta named like a column (CVE-2026-149586)
	 *
	 * The reported chain: a sales_rep writes a contactmeta row named user_id through
	 * PUT /gh/v4/contacts/{id}/meta. With the user_id column at 0, the meta row stood in for it,
	 * so the contact resolved to whoever the meta named. The rep pointed it at themselves, sent an
	 * email with {auto_login_url} to their own inbox, flipped the meta to an administrator and
	 * redeemed the still valid key.
	 * ------------------------------------------------------------------- */

	/**
	 * @return Contact a fresh instance, read from the DB
	 */
	protected function reload( $contact_id ) {
		return new Contact( $contact_id );
	}

	/**
	 * A meta row as it could have been saved before the fix, bypassing the guard.
	 */
	protected function plant_meta( $contact_id, $key, $value ) {
		get_db( 'contactmeta' )->add_meta( $contact_id, $key, $value );
	}

	public function test_rest_meta_route_rejects_user_id() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		foreach ( [ 'PUT', 'POST' ] as $method ) {

			$request = new WP_REST_Request( $method, '/gh/v4/contacts/' . $contact->get_id() . '/meta' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( [ 'user_id' => $admin_id, 'favourite_colour' => 'green' ] ) );

			$response = rest_do_request( $request );

			$this->assertSame( 400, $response->get_status(), $method );
			$this->assertSame( 'reserved_meta_key', $response->as_error()->get_error_code(), $method );
		}

		$this->assertSame( '', get_db( 'contactmeta' )->get_meta( $contact->get_id(), 'user_id', true ) );
		$this->assertSame( 0, $this->reload( $contact->get_id() )->get_user_id() );
	}

	public function test_rest_meta_route_still_updates_other_meta() {

		$rep_id  = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact = $this->owned_contact( $rep_id );

		wp_set_current_user( $rep_id );

		$request = new WP_REST_Request( 'PUT', '/gh/v4/contacts/' . $contact->get_id() . '/meta' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'favourite_colour' => 'green' ] ) );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 'green', get_db( 'contactmeta' )->get_meta( $contact->get_id(), 'favourite_colour', true ) );
	}

	public function test_column_names_cannot_be_saved_as_meta() {

		$admin_id = $this->contactless_admin();
		$contact  = $this->owned_contact( $admin_id );

		foreach ( [ 'user_id', 'owner_id', 'email', 'optin_status', 'ID' ] as $key ) {
			$this->assertTrue( $contact->is_reserved_meta_key( $key ), $key );
			$this->assertFalse( $contact->update_meta( $key, $admin_id ), "update_meta $key" );
			$this->assertFalse( $contact->add_meta( $key, $admin_id ), "add_meta $key" );
			$this->assertSame( '', get_db( 'contactmeta' )->get_meta( $contact->get_id(), $key, true ), $key );
		}

		// array form, the one the REST route and the abilities use: the rest still goes through
		$contact->update_meta( [ 'user_id' => $admin_id, 'favourite_colour' => 'blue' ] );

		$this->assertSame( '', get_db( 'contactmeta' )->get_meta( $contact->get_id(), 'user_id', true ) );
		$this->assertSame( 'blue', get_db( 'contactmeta' )->get_meta( $contact->get_id(), 'favourite_colour', true ) );

		$this->assertFalse( $contact->is_reserved_meta_key( 'favourite_colour' ) );
		$this->assertFalse( $contact->is_reserved_meta_key( 'user_id_backup' ) );
		$this->assertFalse( $contact->is_reserved_meta_key( 0 ) );
	}

	public function test_a_user_id_meta_row_does_not_link_the_contact() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact  = $this->owned_contact( $rep_id );

		$this->plant_meta( $contact->get_id(), 'user_id', $admin_id );

		$contact = $this->reload( $contact->get_id() );

		$this->assertSame( 0, $contact->get_user_id() );
		$this->assertFalse( $contact->get_userdata() );
		$this->assertSame( 0, $contact->user_id, 'reading the column as a property' );

		// still there as meta, read as meta
		$this->assertEquals( $admin_id, $contact->get_meta( 'user_id' ) );
	}

	public function test_an_owner_id_meta_row_does_not_change_the_owner() {

		$rep_id  = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$contact = get_contactdata( self::factory()->contacts->create( [ 'owner_id' => 0 ] ) );

		$this->plant_meta( $contact->get_id(), 'owner_id', $rep_id );

		$contact = $this->reload( $contact->get_id() );

		$this->assertSame( 0, $contact->get_owner_id() );
		$this->assertSame( 0, $contact->owner_id );
	}

	public function test_meta_still_reads_as_a_property_when_no_column_has_its_name() {

		$contact = $this->owned_contact( 0 );
		$this->plant_meta( $contact->get_id(), 'favourite_colour', 'green' );

		$this->assertSame( 'green', $this->reload( $contact->get_id() )->favourite_colour );
	}

	/* ---------------------------------------------------------------------
	 * auto_login keys are bound to the user they were made for
	 * ------------------------------------------------------------------- */

	/**
	 * @return Contact a contact linked to a new user with the given role
	 */
	protected function contact_linked_to( $role ) {

		$user_id = self::factory()->user->create( [ 'role' => $role ] );
		$this->detach_user_contact( $user_id );

		$contact_id = self::factory()->contacts->create();
		get_db( 'contacts' )->update( $contact_id, [ 'user_id' => $user_id ] );

		return $this->reload( $contact_id );
	}

	public function test_auto_login_key_works_for_the_user_it_was_made_for() {

		$contact = $this->contact_linked_to( 'subscriber' );
		$key     = \Groundhogg\generate_permissions_key( $contact, 'auto_login', DAY_IN_SECONDS );

		$this->assertTrue( \Groundhogg\check_permissions_key( $key, $this->reload( $contact->get_id() ), 'auto_login' ) );
	}

	public function test_auto_login_key_stops_working_when_the_contact_is_linked_to_someone_else() {

		$contact  = $this->contact_linked_to( 'sales_rep' );
		$admin_id = $this->contactless_admin();

		$key = \Groundhogg\generate_permissions_key( $contact, 'auto_login', DAY_IN_SECONDS );

		// straight to the table, so the hook that deletes auto_login keys on a user_id change doesn't run:
		// the key has to fail on its own, whatever changed the link
		get_db( 'contacts' )->update( $contact->get_id(), [ 'user_id' => $admin_id ] );

		$relinked = $this->reload( $contact->get_id() );
		$this->assertSame( $admin_id, $relinked->get_user_id() );

		$this->assertFalse( \Groundhogg\check_permissions_key( $key, $relinked, 'auto_login' ) );
	}

	public function test_auto_login_key_made_without_a_linked_user_cannot_sign_in_once_linked() {

		$admin_id = $this->contactless_admin();
		$contact  = $this->owned_contact( 0 );

		$key = \Groundhogg\generate_permissions_key( $contact, 'auto_login', DAY_IN_SECONDS );

		get_db( 'contacts' )->update( $contact->get_id(), [ 'user_id' => $admin_id ] );

		$this->assertFalse( \Groundhogg\check_permissions_key( $key, $this->reload( $contact->get_id() ), 'auto_login' ) );
	}

	public function test_other_keys_are_not_bound_to_the_user() {

		$contact  = $this->contact_linked_to( 'subscriber' );
		$admin_id = $this->contactless_admin();

		$key = \Groundhogg\generate_permissions_key( $contact, 'preferences', DAY_IN_SECONDS );

		get_db( 'contacts' )->update( $contact->get_id(), [ 'user_id' => $admin_id ] );

		$this->assertTrue( \Groundhogg\check_permissions_key( $key, $this->reload( $contact->get_id() ), 'preferences' ) );
	}

	public function test_reported_chain_with_a_planted_meta_row_does_not_sign_in_as_the_admin() {

		$admin_id = $this->contactless_admin();
		$rep_id   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$this->detach_user_contact( $rep_id );
		$contact = $this->owned_contact( $rep_id );

		// 1. meta points at the rep (planted, as the REST route now refuses it)
		$this->plant_meta( $contact->get_id(), 'user_id', $rep_id );

		// 2. a key is made for the contact, as sending a test email would
		$key = \Groundhogg\generate_permissions_key( $this->reload( $contact->get_id() ), 'auto_login', DAY_IN_SECONDS );

		// 3. meta flipped to the admin
		get_db( 'contactmeta' )->update_meta( $contact->get_id(), 'user_id', $admin_id );

		// 4. what the auto-login route checks
		$target = $this->reload( $contact->get_id() );

		$this->assertFalse( $target->get_userdata(), 'the contact has no user to sign in as' );

		// and were it linked to the admin for real, the key wasn't made for the admin
		get_db( 'contacts' )->update( $contact->get_id(), [ 'user_id' => $admin_id ] );
		$this->assertFalse( \Groundhogg\check_permissions_key( $key, $this->reload( $contact->get_id() ), 'auto_login' ) );
	}

	/* ---------------------------------------------------------------------
	 * Only contacts reserve their column names
	 * ------------------------------------------------------------------- */

	public function test_add_to_flow_step_still_saves_its_funnel_id_setting() {

		$flow   = self::factory()->funnels->create( [ 'status' => 'inactive' ] );
		$target = self::factory()->funnels->create( [ 'status' => 'inactive' ] );

		$step = self::factory()->steps->create_and_get( [
			'funnel_id'   => $flow,
			'step_type'   => 'add_to_flow',
			'step_group'  => 'action',
			'step_status' => 'active',
		] );

		$this->assertFalse( $step->is_reserved_meta_key( 'funnel_id' ) );
		// straight to meta, as saving an inactive flow or committing an active one does
		$this->assertTrue( (bool) $step->update_meta_bypass_changes( 'funnel_id', $target ) );

		$this->assertEquals( $target, get_db( 'stepmeta' )->get_meta( $step->get_id(), 'funnel_id', true ) );
		$this->assertEquals( $target, ( new \Groundhogg\Step( $step->get_id() ) )->get_meta( 'funnel_id' ) );
	}

	public function test_submission_keeps_posted_fields_named_like_its_columns() {

		$contact = $this->owned_contact( 0 );

		$submission = new \Groundhogg\Submission();
		$submission->create( [ 'type' => 'custom', 'name' => 'Survey', 'contact_id' => $contact->get_id() ] );

		$submission->add_posted_data( [ 'name' => 'Jane Doe', 'type' => 'Wholesale', 'company' => 'Acme' ] );

		$meta_db = get_db( 'submissionmeta' );

		$this->assertSame( 'Jane Doe', $meta_db->get_meta( $submission->get_id(), 'name', true ) );
		$this->assertSame( 'Wholesale', $meta_db->get_meta( $submission->get_id(), 'type', true ) );
		$this->assertSame( 'Acme', $meta_db->get_meta( $submission->get_id(), 'company', true ) );
	}

	public function test_custom_fields_cannot_be_named_after_contact_fields() {

		if ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( 'groundhogg/add-custom-field' ) ) {
			$this->markTestSkipped( 'The custom field abilities are not registered.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		foreach ( [ 'user_id', 'owner_id', 'email' ] as $name ) {
			$out = wp_get_ability( 'groundhogg/add-custom-field' )->execute( [
				'label' => 'Linked user', 'type' => 'text', 'group' => 'Survey', 'name' => $name,
			] );

			$this->assertWPError( $out, $name );
			$this->assertSame( 'groundhogg_field_name_reserved', $out->get_error_code(), $name );
		}

		$added = wp_get_ability( 'groundhogg/add-custom-field' )->execute( [
			'label' => 'Linked user id', 'type' => 'text', 'group' => 'Survey', 'name' => 'linked_user_id',
		] );

		$this->assertNotWPError( $added );

		$renamed = wp_get_ability( 'groundhogg/update-custom-field' )->execute( [
			'id' => $added['field']['id'], 'name' => 'user_id',
		] );

		$this->assertWPError( $renamed );
		$this->assertSame( 'groundhogg_field_name_reserved', $renamed->get_error_code() );
	}
}
