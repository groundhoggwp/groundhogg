<?php

use Groundhogg\Contact;
use Groundhogg\Form\Form;
use Groundhogg\Form\Form_v2;
use Groundhogg\Step;
use function Groundhogg\get_contactdata;
use function Groundhogg\get_db;

/**
 * Notes when it's unserialized
 */
class GH_Test_Request_Gadget {

	public static $woken = 0;

	public $marker = 'request';

	public function __wakeup() {
		self::$woken ++;
	}
}

/**
 * Covers the object injection reported in 4.14.4.
 *
 * A route like forms/(?P<form>\d+) only checks the URL, but get_param() prefers the body. So an array in the body took
 * the place of the form's ID and was saved as a new step, and an upper-case CHANGES in it skipped the sanitizing of
 * `changes`, which was then unserialized.
 */
class Request_Object_Injection_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		GH_Test_Request_Gadget::$woken = 0;
		wp_set_current_user( 0 );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	protected function gadget(): string {
		return serialize( new GH_Test_Request_Gadget() );
	}

	protected function count_steps(): int {
		return (int) get_db( 'steps' )->count();
	}

	/**
	 * A form with one required field, so submitting nothing gives an error from that form
	 */
	protected function form_step(): int {

		$id = (int) get_db( 'steps' )->add( [
			'funnel_id'   => self::factory()->funnels->create( [ 'status' => 'active' ] ),
			'step_title'  => 'Contact us',
			'step_status' => 'active',
			'step_type'   => 'web_form',
			'step_group'  => 'benchmark',
			'step_order'  => 1,
		] );

		get_db( 'stepmeta' )->update_meta( $id, 'form', [
			'button' => [ 'type' => 'button', 'text' => 'Submit' ],
			'fields' => [
				[ 'id' => 'email', 'type' => 'email', 'name' => 'email', 'label' => 'Email', 'required' => true ],
			],
		] );

		return $id;
	}

	protected function post_json( string $route, array $body ) {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/* The route */

	/**
	 * @dataProvider form_routes
	 */
	public function test_an_array_in_the_body_is_not_used_as_the_form( string $suffix, string $role ) {

		if ( $role ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		}

		$before = $this->count_steps();

		// a form that doesn't exist, the report used a site without any
		$response = $this->post_json( '/gh/v4/forms/99999999' . $suffix, [
			'form' => [ 'step_type' => 'poc1', 'CHANGES' => $this->gadget() ],
		] );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( $before, $this->count_steps() );
		$this->assertSame( 0, GH_Test_Request_Gadget::$woken );
	}

	public function form_routes() {
		return [
			'public submit' => [ '', '' ],
			'admin submit'  => [ '/admin', 'administrator' ],
		];
	}

	public function test_an_array_in_the_body_does_not_update_an_existing_step() {

		$id = $this->form_step();

		$this->post_json( '/gh/v4/forms/99999999', [
			'form' => [ 'ID' => $id, 'step_title' => 'Hacked' ],
		] );

		$this->assertSame( 'Contact us', get_db( 'steps' )->get( $id )->step_title );
	}

	public function test_a_query_string_array_is_not_used_as_the_form() {

		$before = $this->count_steps();

		$request = new WP_REST_Request( 'POST', '/gh/v4/forms/99999999' );
		$request->set_query_params( [ 'form' => [ 'step_type' => 'poc2' ] ] );

		$this->assertSame( 404, rest_do_request( $request )->get_status() );
		$this->assertSame( $before, $this->count_steps() );
	}

	public function test_a_form_is_still_found_by_the_id_in_the_url() {

		$id = $this->form_step();

		// even if the form has a field called "form"
		foreach ( [ [], [ 'form' => 'some text' ], [ 'form' => [ 'a', 'b' ] ] ] as $body ) {
			$this->assertNotSame( 404, $this->post_json( "/gh/v4/forms/$id", $body )->get_status(), wp_json_encode( $body ) );
		}
	}

	/**
	 * Add-ons have routes with the same problem, like the webhook listener's slug
	 *
	 * @dataProvider namespaces
	 */
	public function test_the_body_can_not_replace_a_url_param_of_any_route_with_an_array( string $namespace ) {

		$seen = [];

		// the API is already loaded by now
		$this->setExpectedIncorrectUsage( 'register_rest_route' );

		register_rest_route( 'gh/v4', '/test-listener/(?P<slug>[A-z0-9-]+)', [
			'methods'             => 'POST',
			'callback'            => '__return_true',
			// this also runs after the callback, for the Allow header
			'permission_callback' => function ( WP_REST_Request $request ) use ( &$seen ) {
				$seen[] = $request->get_param( 'slug' );

				return true;
			},
		], true );

		$this->post_json( "/$namespace/test-listener/my-hook", [ 'slug' => [ 'step_type' => 'poc3' ], 'other' => [ 'a' => 1 ] ] );

		$this->assertNotEmpty( $seen );
		$this->assertSame( [ 'my-hook' ], array_values( array_unique( $seen, SORT_REGULAR ) ) );
	}

	public function namespaces() {
		return [
			[ 'gh/v4' ],
			// WordPress matches routes in any case
			[ 'GH/v4' ],
		];
	}

	/* The constructors */

	public function test_form_v2_does_not_save_an_array_given_as_the_id() {

		$before = $this->count_steps();

		foreach ( [ Form_v2::class, Form::class ] as $class ) {
			new $class( [ 'id' => [ 'step_type' => 'poc4' ] ] );
			$this->assertSame( $before, $this->count_steps(), $class );
		}
	}

	public function test_form_v2_is_still_found_by_id_and_by_uuid() {

		$id = $this->form_step();

		$step = new Step( $id );
		$step->update_meta_bypass_changes( 'uuid', 'abc-def-123' );

		$this->assertSame( $id, ( new Form_v2( $id ) )->get_id() );
		$this->assertSame( $id, ( new Form_v2( [ 'id' => (string) $id ] ) )->get_id() );
		$this->assertSame( $id, ( new Form_v2( [ 'id' => 'abc-def-123' ] ) )->get_id() );
	}

	/* The columns */

	public function test_an_upper_case_column_is_sanitized_when_creating() {

		$step = new Step();
		$step->create( [ 'step_type' => 'poc5', 'CHANGES' => $this->gadget(), 'STEP_TITLE' => '<script>x</script>Title' ] );

		$this->assertTrue( $step->exists() );

		$row = get_db( 'steps' )->get( $step->get_id() );

		// what was given is kept as a string, so reading it back once can't be an object
		$this->assertStringStartsNotWith( 'O:', (string) $row->changes );
		$this->assertStringNotContainsString( '<script', $row->step_title );

		new Step( $step->get_id() );
		$this->assertSame( 0, GH_Test_Request_Gadget::$woken );
	}

	public function test_the_real_column_wins_over_another_case_of_it() {

		$step = new Step();
		$step->create( [ 'STEP_TYPE' => 'wrong', 'step_type' => 'right' ] );

		$this->assertSame( 'right', get_db( 'steps' )->get( $step->get_id() )->step_type );
	}

	/**
	 * A site that was already attacked has the object in its table
	 */
	public function test_an_object_already_stored_in_changes_is_not_created() {

		$id = (int) get_db( 'steps' )->add( [ 'step_type' => 'poc6', 'changes' => $this->gadget() ] );

		$this->assertSame( $this->gadget(), get_db( 'steps' )->get( $id )->changes );

		$step = new Step( $id );

		$this->assertSame( 0, GH_Test_Request_Gadget::$woken );
		$this->assertSame( [], $step->changes );
	}

	public function test_changes_are_still_read() {

		$changes = [ 'step_title' => 'New title', 'nested' => [ 'a' => 1, 'b' => true ] ];

		$id = (int) get_db( 'steps' )->add( [ 'step_type' => 'web_form', 'changes' => serialize( $changes ) ] );

		$this->assertSame( $changes, ( new Step( $id ) )->changes );
	}

	/* Contacts */

	/**
	 * The public auto login page looks up ?cid=, where an array updated the contact with that ID before PHP 8, and
	 * was a fatal error since
	 */
	public function test_an_array_is_not_a_contact() {

		$contact = $this->factory()->contacts->create_and_get();
		$name    = $contact->get_first_name();

		$this->assertFalse( get_contactdata( [ 'ID' => $contact->get_id(), 'first_name' => 'Hacked' ] ) );
		$this->assertSame( $name, ( new Contact( $contact->get_id() ) )->get_first_name() );
	}
}
