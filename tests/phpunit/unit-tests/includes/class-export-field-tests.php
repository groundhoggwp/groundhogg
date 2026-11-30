<?php

use Groundhogg\Contact;
use Groundhogg\Preferences;
use function Groundhogg\export_field;

/**
 * What a contact export writes for each column. A meta field the contact never had is blank, not "No".
 *
 * @see export_field()
 */
class Export_Field_Tests extends GH_UnitTestCase {

	/**
	 * A contact loaded fresh from the database
	 *
	 * @param array $args
	 * @param array $meta
	 *
	 * @return Contact
	 */
	protected function contact( array $args = [], array $meta = [] ): Contact {

		$id = self::factory()->contacts->create( array_merge( [
			'first_name'   => 'Olivia',
			'last_name'    => 'Martin',
			'email'        => 'export-' . uniqid() . '@example.org',
			'optin_status' => Preferences::CONFIRMED,
		], $args ) );

		$contact = new Contact( $id );

		foreach ( $meta as $key => $value ) {
			$contact->update_meta( $key, $value );
		}

		return new Contact( $id );
	}

	public function never_set_fields(): array {
		return [
			[ 'street_address_2' ],
			[ 'utm_source' ],
			[ 'birthday' ],
			[ 'mobile_phone' ],
			[ 'time_zone' ],
			[ 'gdpr_consent' ],
			[ 'some_meta_key_that_was_never_saved' ],
		];
	}

	/**
	 * @dataProvider never_set_fields
	 */
	public function test_a_field_the_contact_never_had_is_blank( $field ) {
		$this->assertSame( '', export_field( $this->contact(), $field ) );
	}

	public function test_saved_meta_exports_its_value() {

		$contact = $this->contact( [], [
			'street_address_2' => 'Unit 4',
			'utm_source'       => 'newsletter',
			'birthday'         => '1990-05-17',
		] );

		$this->assertSame( 'Unit 4', export_field( $contact, 'street_address_2' ) );
		$this->assertSame( 'newsletter', export_field( $contact, 'utm_source' ) );
		$this->assertSame( '1990-05-17', export_field( $contact, 'birthday' ) );
	}

	public function test_meta_saved_empty_is_blank() {
		$this->assertSame( '', export_field( $this->contact( [], [ 'ip_address' => '' ] ), 'ip_address' ) );
	}

	public function test_boolean_numeric_and_array_meta_still_export() {

		$contact = $this->contact( [], [
			'a_flag_on'  => true,
			'a_flag_off' => false,
			'a_number'   => 1234,
			'a_list'     => [ 'red', 'green' ],
		] );

		// meta is stored as text, so true reads back as '1' and false as ''
		$this->assertSame( '1', export_field( $contact, 'a_flag_on' ) );
		$this->assertSame( '', export_field( $contact, 'a_flag_off' ) );
		$this->assertSame( '1234', export_field( $contact, 'a_number' ) );
		$this->assertSame( 'red, green', export_field( $contact, 'a_list' ) );
	}

	public function test_contact_table_columns_are_unchanged() {

		$contact = $this->contact( [ 'first_name' => 'Priya', 'last_name' => 'Shah' ] );

		$this->assertSame( 'Priya', export_field( $contact, 'first_name' ) );
		$this->assertSame( 'Shah', export_field( $contact, 'last_name' ) );
		$this->assertSame( $contact->get_email(), export_field( $contact, 'email' ) );
		$this->assertEquals( Preferences::CONFIRMED, export_field( $contact, 'optin_status' ) );
		$this->assertSame( (string) $contact->get_id(), export_field( $contact, 'ID' ) );
		$this->assertSame( $contact->date_created, export_field( $contact, 'date_created' ) );
		$this->assertSame( 'Priya Shah', export_field( $contact, 'full_name' ) );
	}

	public function test_a_large_id_has_no_thousands_separator() {

		// only the property is read for a table column
		$stand_in = (object) [ 'ID' => 1234567, 'user_id' => 0 ];

		$this->assertSame( '1234567', export_field( $stand_in, 'ID' ) );
		$this->assertSame( '0', export_field( $stand_in, 'user_id' ) );
	}
}
