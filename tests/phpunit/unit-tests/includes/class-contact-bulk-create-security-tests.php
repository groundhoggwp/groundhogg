<?php

use Groundhogg\Background\Import_Contacts;
use Groundhogg\Contact;
use function Groundhogg\files;
use function Groundhogg\get_db;

/**
 * Creating a contact with an email address that's already in use updates the existing contact, so it needs the same
 * edit_contact check as any other update. Without it a sales rep can make themselves the owner of anyone's contact.
 *
 * @see \Groundhogg\Api\V4\Contacts_Api::create()
 * @see \Groundhogg\generate_contact_with_map()
 * @see Import_Contacts::process()
 */
class Contact_Bulk_Create_Security_Tests extends GH_UnitTestCase {

	protected $admin;
	protected $rep;
	protected $email;
	protected $contact_id;
	protected $files = [];

	public function setUp(): void {
		parent::setUp();

		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->rep   = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		$this->email = 'existing' . uniqid() . '@bulk-create.example';

		$this->contact_id = $this->create_contact( $this->email, $this->admin );

		wp_set_current_user( $this->rep );
		rest_get_server();
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );

		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}

		parent::tearDown();
	}

	protected function create_contact( $email, $owner_id ) {
		return ( new Contact( [ 'email' => $email, 'first_name' => 'Original', 'owner_id' => $owner_id ] ) )->get_id();
	}

	/**
	 * What is actually stored, bypassing the per-request contact cache
	 */
	protected function stored( $contact_id ) {
		global $wpdb;

		$table = get_db( 'contacts' )->get_table_name();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE ID = %d", $contact_id ) );
	}

	protected function assert_unchanged() {
		$row = $this->stored( $this->contact_id );

		$this->assertSame( $this->admin, (int) $row->owner_id, 'The owner is unchanged' );
		$this->assertSame( 'Original', $row->first_name, 'The name is unchanged' );

		$contact = new Contact( $this->contact_id );
		$this->assertEmpty( $contact->get_meta( 'city' ), 'The meta is unchanged' );
		$this->assertEmpty( $contact->get_tags(), 'The tags are unchanged' );
	}

	protected function bulk_create( array $items ) {
		$request = new WP_REST_Request( 'POST', '/gh/v4/contacts' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $items ) );

		return rest_do_request( $request );
	}

	protected function item( $email, $owner_id = null ) {
		return [
			'data' => [ 'email' => $email, 'first_name' => 'Changed', 'owner_id' => $owner_id ?: $this->rep ],
			'meta' => [ 'city' => 'Toronto' ],
			'tags' => [ 'Bulk create test' ],
		];
	}

	public function test_bulk_create_skips_contacts_the_user_cant_edit() {

		$fresh    = 'fresh' . uniqid() . '@bulk-create.example';
		$response = $this->bulk_create( [ $this->item( $this->email ), $this->item( $fresh ) ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['total_items'], 'Only the new contact is returned' );
		$this->assert_unchanged();

		$contact = new Contact( $fresh );
		$this->assertTrue( $contact->exists(), 'The other contacts are still created' );
		$this->assertSame( 'Toronto', $contact->get_meta( 'city' ) );
	}

	public function test_bulk_create_with_fields_skips_contacts_the_user_cant_edit() {

		$fresh    = 'fresh' . uniqid() . '@bulk-create.example';
		$response = $this->bulk_create( [
			[ 'email' => $this->email, 'first_name' => 'Changed', 'owner_id' => $this->rep, 'city' => 'Toronto' ],
			[ 'email' => $fresh, 'first_name' => 'New' ],
		] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['total_items'] );
		$this->assert_unchanged();
		$this->assertTrue( ( new Contact( $fresh ) )->exists() );
	}

	/**
	 * @return array[]
	 */
	public function malformed_emails() {
		return [
			'trailing space' => [ fn( $email ) => $email . ' ' ],
			'accent'         => [ fn( $email ) => str_replace( 'existing', 'éxisting', $email ) ],
			'array'          => [ fn( $email ) => [ $email ] ],
		];
	}

	/**
	 * @dataProvider malformed_emails
	 */
	public function test_bulk_create_does_not_match_a_malformed_email( callable $malform ) {

		$response = $this->bulk_create( [ $this->item( $malform( $this->email ) ) ] );

		$this->assertSame( 0, $response->get_data()['total_items'] );
		$this->assert_unchanged();
	}

	public function test_bulk_create_still_updates_contacts_the_user_can_edit() {

		$email = 'own' . uniqid() . '@bulk-create.example';
		$id    = $this->create_contact( $email, $this->rep );

		$response = $this->bulk_create( [ $this->item( $email ) ] );

		$this->assertSame( 1, $response->get_data()['total_items'] );
		$this->assertSame( 'Changed', $this->stored( $id )->first_name );

		// an administrator can edit everyone's
		wp_set_current_user( $this->admin );
		$this->bulk_create( [ $this->item( $this->email ) ] );

		$this->assertSame( 'Changed', $this->stored( $this->contact_id )->first_name );
		$this->assertSame( $this->rep, (int) $this->stored( $this->contact_id )->owner_id );
	}

	/**
	 * Import rows in the background as cron does, where nobody is logged in
	 */
	protected function import( int $user_id, array $emails ): Import_Contacts {

		$name          = 'bulk-create-test-' . uniqid() . '.csv';
		$path          = files()->get_csv_imports_dir( $name, true );
		$this->files[] = $path;

		$csv = "Email,First,Owner\n";

		foreach ( $emails as $email ) {
			$csv .= "{$email},Changed,{$this->rep}\n";
		}

		file_put_contents( $path, $csv );

		wp_set_current_user( $user_id );

		$task = new Import_Contacts( $name, [
			'field_map' => [ 'Email' => 'email', 'First' => 'first_name', 'Owner' => 'owner_id' ],
			'tags'      => [],
		] );

		wp_set_current_user( 0 );

		$this->assertTrue( $task->can_run() );
		$task->process();
		$task->stop();

		return $task;
	}

	public function test_a_background_import_skips_contacts_the_user_cant_edit() {

		$own = 'own' . uniqid() . '@bulk-create.example';
		$id  = $this->create_contact( $own, $this->rep );
		$new = 'fresh' . uniqid() . '@bulk-create.example';

		$task = $this->import( $this->rep, [ $this->email, $own, $new ] );

		$this->assertSame( 1, $task->get_skipped() );
		$this->assert_unchanged();
		$this->assertSame( 'Changed', $this->stored( $id )->first_name, 'Their own contact is updated' );
		$this->assertSame( 'Changed', ( new Contact( $new ) )->get_first_name(), 'A new contact is imported with its fields' );
		$this->assertFalse( has_filter( 'groundhogg/generate_contact_with_map/can_edit' ), 'The check only applies to the import' );
	}

	public function test_a_background_import_by_an_administrator_updates_any_contact() {

		$task = $this->import( $this->admin, [ $this->email ] );

		$this->assertSame( 0, $task->get_skipped() );
		$this->assertSame( 'Changed', $this->stored( $this->contact_id )->first_name );
		$this->assertSame( $this->rep, (int) $this->stored( $this->contact_id )->owner_id );
	}
}
