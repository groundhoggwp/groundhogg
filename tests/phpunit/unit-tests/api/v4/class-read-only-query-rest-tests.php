<?php

use function Groundhogg\get_db;
use function Groundhogg\read_only_query;

/**
 * DB::query() updates or deletes the matching rows when the query asks it to, so a query that comes
 * from a REST request must never be able to ask
 *
 * @see \Groundhogg\read_only_query()
 */
class Read_Only_Query_Rest_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		get_db( 'tags' )->add( [ 'tag_name' => 'Probe One', 'tag_slug' => 'probe-one' ] );
		get_db( 'tags' )->add( [ 'tag_name' => 'Probe Two', 'tag_slug' => 'probe-two' ] );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Be a user that only has the given capabilities
	 */
	protected function user_with( string ...$caps ) {

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		foreach ( $caps as $cap ) {
			get_userdata( $user_id )->add_cap( $cap );
		}

		wp_set_current_user( $user_id );
	}

	protected function request( string $method, string $route, array $params ): WP_REST_Response {

		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	protected function tag_names(): array {
		return wp_list_pluck( get_db( 'tags' )->query( [ 'orderby' => 'tag_id', 'order' => 'ASC' ] ), 'tag_name' );
	}

	/**
	 * The tags as they are before the request, there must be some for the tests to mean anything
	 */
	protected function tags_before(): array {

		$names = $this->tag_names();

		$this->assertContains( 'Probe One', $names );
		$this->assertContains( 'Probe Two', $names );

		return $names;
	}

	public function test_helper_removes_the_operation_and_data() {

		$this->assertSame( [ 'limit' => 5 ], read_only_query( [ 'limit' => 5, 'operation' => 'DELETE', 'data' => [ 'tag_name' => 'x' ] ] ) );

		// DB::query() parses a query string, so it has to be covered as well
		$this->assertSame( [ 'limit' => '5' ], read_only_query( 'limit=5&operation=DELETE&data[tag_name]=x' ) );
		$this->assertSame( [], read_only_query( '' ) );
	}

	public function test_reading_tags_cannot_delete_them() {

		$this->user_with( 'manage_tags' );
		$this->assertFalse( current_user_can( 'delete_tags' ) );

		$before   = $this->tags_before();
		$response = $this->request( 'GET', '/gh/v4/tags', [ 'operation' => 'DELETE' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( count( $before ), $response->get_data()['total_items'] );
		$this->assertSame( $before, $this->tag_names() );
	}

	public function test_reading_tags_cannot_update_them() {

		$this->user_with( 'manage_tags' );
		$this->assertFalse( current_user_can( 'edit_tags' ) );

		$before   = $this->tags_before();
		$response = $this->request( 'GET', '/gh/v4/tags', [ 'operation' => 'UPDATE', 'data' => [ 'tag_name' => 'Changed' ] ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $before, $this->tag_names() );
	}

	public function test_counting_tags_cannot_delete_them() {

		$this->user_with( 'manage_tags' );

		$before = $this->tags_before();
		$this->request( 'GET', '/gh/v4/tags', [ 'count' => 1, 'operation' => 'DELETE' ] );

		$this->assertSame( $before, $this->tag_names() );
	}

	public function operations_in_a_query() {
		return [
			'array'  => [ [ 'operation' => 'DELETE' ] ],
			'string' => [ 'operation=DELETE' ],
		];
	}

	/**
	 * @dataProvider operations_in_a_query
	 */
	public function test_updating_tags_by_query_cannot_delete_them( $query ) {

		$this->user_with( 'manage_tags', 'edit_tags' );
		$this->assertFalse( current_user_can( 'delete_tags' ) );

		$before = $this->tags_before();
		$this->request( 'PATCH', '/gh/v4/tags', [ 'query' => $query, 'meta' => [ 'probe' => 1 ] ] );

		$this->assertSame( $before, $this->tag_names() );
	}

	public function test_deleting_tags_cannot_update_them() {

		$this->user_with( 'manage_tags', 'delete_tags' );
		$this->assertFalse( current_user_can( 'edit_tags' ) );

		$this->tags_before();
		$this->request( 'DELETE', '/gh/v4/tags', [ 'tag_slug' => 'probe-one', 'operation' => 'UPDATE', 'data' => [ 'tag_name' => 'Changed' ] ] );

		// The matching tag may be deleted, which the user is allowed to do, but never renamed
		$names = $this->tag_names();

		$this->assertNotContains( 'Changed', $names );
		$this->assertContains( 'Probe Two', $names );
	}

	public function test_reading_emails_cannot_delete_them() {

		$email_id = get_db( 'emails' )->add( [ 'title' => 'Probe', 'subject' => 'Probe', 'content' => 'Probe' ] );
		$this->assertNotEmpty( $email_id );

		$this->user_with( 'view_emails' );
		$this->assertFalse( current_user_can( 'delete_emails' ) );

		$response = $this->request( 'GET', '/gh/v4/emails', [ 'operation' => 'DELETE' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( get_db( 'emails' )->exists( $email_id ) );
	}
}
