<?php

use Groundhogg\Admin\Contacts\Contacts_Page;
use Groundhogg\Contact;
use function Groundhogg\get_contactdata;

/**
 * Deleting a file from a contact's file box needs permission to edit that contact, not just contacts in general.
 *
 * The reported chain (CVE-2026-149888): a sales_rep takes the bulk-contacts nonce from the contacts list and posts
 * action=remove_file for a contact they don't own, which deleted the file.
 *
 * @see Contacts_Page::process_remove_file()
 * @see \Groundhogg\Api\V4\Contacts_Api::delete_files()
 */
class Contact_File_Delete_Security_Tests extends GH_UnitTestCase {

	const FILE = 'proof.txt';

	protected $contacts = [];

	public function tearDown(): void {

		foreach ( $this->contacts as $contact ) {
			$path = $contact->get_uploads_folder()['path'];

			if ( file_exists( $path . '/' . self::FILE ) ) {
				wp_delete_file( $path . '/' . self::FILE );
			}
		}

		$this->contacts = [];
		$_GET           = [];
		$_REQUEST       = [];

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @return Contact a contact owned by the given user, with a file in its file box
	 */
	protected function contact_with_file( $owner_id ) {

		$contact = get_contactdata( self::factory()->contacts->create( [ 'owner_id' => $owner_id ] ) );
		$path    = $contact->get_uploads_folder()['path'];

		wp_mkdir_p( $path );
		file_put_contents( $path . '/' . self::FILE, 'proof' );

		$this->contacts[] = $contact;

		return $contact;
	}

	protected function has_file( Contact $contact ) {
		return file_exists( $contact->get_uploads_folder()['path'] . '/' . self::FILE );
	}

	protected function rep() {
		$rep_id = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		wp_set_current_user( $rep_id );

		return $rep_id;
	}

	/**
	 * Runs the admin page's remove_file action, as admin_init would
	 */
	protected function remove_file( Contact $contact ) {

		$_GET['contact'] = $contact->get_id();
		$_GET['file']    = self::FILE;
		$_REQUEST        = $_GET;

		// the constructor sets up the page and redirects
		$page = ( new ReflectionClass( Contacts_Page::class ) )->newInstanceWithoutConstructor();

		return $page->process_remove_file();
	}

	protected function delete_over_rest( Contact $contact ) {

		$request = new WP_REST_Request( 'DELETE', '/gh/v4/contacts/' . $contact->get_id() . '/files' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ self::FILE ] ) );

		return rest_do_request( $request );
	}

	public function test_a_rep_cannot_delete_a_file_from_someone_elses_contact() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$contact  = $this->contact_with_file( $admin_id );

		$this->rep();

		try {
			$this->remove_file( $contact );
			$this->fail( 'The rep was let through' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Invalid permissions.', $e->getMessage() );
		}

		$this->assertTrue( $this->has_file( $contact ) );
	}

	public function test_a_rep_can_delete_a_file_from_their_own_contact() {

		$rep_id  = $this->rep();
		$contact = $this->contact_with_file( $rep_id );

		$this->assertTrue( $this->has_file( $contact ) );

		$this->remove_file( $contact );

		$this->assertFalse( $this->has_file( $contact ) );
	}

	public function test_rest_route_refuses_someone_elses_contact() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$contact  = $this->contact_with_file( $admin_id );

		// a rep given delete_files, as a site could through a custom role. On the current user's own instance, as
		// current_user_can() reads that one's caps
		$this->rep();
		wp_get_current_user()->add_cap( 'delete_files' );

		$this->assertTrue( current_user_can( 'delete_files' ) );

		$response = $this->delete_over_rest( $contact );

		$this->assertGreaterThanOrEqual( 400, $response->get_status() );
		$this->assertTrue( $this->has_file( $contact ) );
	}

	public function test_rest_route_still_deletes_from_a_contact_the_user_can_edit() {

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );

		$contact = $this->contact_with_file( 0 );

		$response = $this->delete_over_rest( $contact );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $this->has_file( $contact ) );
	}
}
