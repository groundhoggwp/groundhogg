<?php

use Groundhogg\Contact;
use Groundhogg\Contact_Query;
use Groundhogg\Preferences;
use Groundhogg\Saved_Searches;
use function Groundhogg\get_db;

/**
 * groundhogg/create-saved-search: saves a segment as a saved search the contacts screen can open
 */
class Create_Saved_Search_Tests extends GH_UnitTestCase {

	/**
	 * @var int[] tag IDs keyed by name
	 */
	protected $tags = [];

	public function setUp(): void {
		parent::setUp();

		if ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( 'groundhogg/create-saved-search' ) ) {
			$this->markTestSkipped( 'The groundhogg/create-saved-search ability is not registered.' );
		}

		$this->factory()->truncate();
		$this->tags = [];

		// The singleton keeps the option it read when it was first made
		delete_option( 'gh_saved_searches' );
		Saved_Searches::$instance = null;

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		foreach ( [ 'customer', 'vip', 'refunded' ] as $name ) {
			$this->tags[ $name ] = get_db( 'tags' )->add( [ 'tag_name' => $name, 'tag_slug' => $name ] );
		}
	}

	public function tearDown(): void {
		delete_option( 'gh_saved_searches' );
		Saved_Searches::$instance = null;
		parent::tearDown();
	}

	protected function make_contact( array $tags = [], array $args = [] ): int {

		$id = $this->factory()->contacts->create( array_merge( [ 'optin_status' => Preferences::CONFIRMED ], $args ) );

		( new Contact( $id ) )->apply_tag( array_map( fn( $name ) => $this->tags[ $name ], $tags ) );

		return $id;
	}

	protected function execute( array $input ) {
		$out = wp_get_ability( 'groundhogg/create-saved-search' )->execute( $input );

		return is_wp_error( $out ) ? $out : json_decode( wp_json_encode( $out ), true );
	}

	protected function count_saved_search( string $id ): int {
		return ( new Contact_Query( [ 'saved_search' => $id ] ) )->count();
	}

	public function test_saves_a_segment_in_the_shape_the_contacts_screen_uses() {

		$this->make_contact( [ 'customer' ] );
		$this->make_contact( [ 'customer', 'vip' ] );
		$this->make_contact( [ 'vip' ] );
		$this->make_contact();

		$out = $this->execute( [
			'name'         => 'All Customers',
			'tags_include' => [ 'customer' ],
		] );

		$this->assertNotWPError( $out );
		$this->assertSame( 'All Customers', $out['name'] );
		$this->assertSame( 2, $out['contact_count'] );
		$this->assertStringStartsWith( 'all-customers-', $out['id'] );
		$this->assertStringContainsString( 'saved_search=' . $out['id'], $out['admin_url'] );

		$saved = Saved_Searches::instance()->get( $out['id'] );

		$this->assertSame( 'All Customers', $saved['name'] );
		$this->assertSame( $out['id'], $saved['id'] );
		$this->assertSame( [ 'filters', 'exclude_filters' ], array_keys( $saved['query'] ) );
		$this->assertSame( 'tags', $saved['query']['filters'][0][0]['type'] );
		$this->assertEquals( [ $this->tags['customer'] ], $saved['query']['filters'][0][0]['tags'] );
		$this->assertSame( [], $saved['query']['exclude_filters'] );

		// Read back from the option, as another request would
		Saved_Searches::$instance = null;

		$this->assertSame( 2, $this->count_saved_search( $out['id'] ) );
	}

	public function test_the_saved_search_stays_dynamic() {

		$out = $this->execute( [ 'name' => 'VIPs', 'tags_include' => [ 'vip' ] ] );

		$this->assertNotWPError( $out );
		$this->assertSame( 0, $out['contact_count'] );

		$this->make_contact( [ 'vip' ] );

		$this->assertSame( 1, $this->count_saved_search( $out['id'] ) );
	}

	public function test_exclude_segment_is_saved_as_exclude_filters() {

		$this->make_contact( [ 'customer' ] );
		$this->make_contact( [ 'customer', 'refunded' ] );

		$out = $this->execute( [
			'name'            => 'Happy customers',
			'tags_include'    => [ 'customer' ],
			'exclude_segment' => [ 'tags_include' => [ 'refunded' ] ],
		] );

		$this->assertNotWPError( $out );
		$this->assertSame( 1, $out['contact_count'] );

		$saved = Saved_Searches::instance()->get( $out['id'] );

		$this->assertEquals( [ $this->tags['refunded'] ], $saved['query']['exclude_filters'][0][0]['tags'] );
		$this->assertSame( 1, $this->count_saved_search( $out['id'] ) );
	}

	public function test_a_segment_can_have_only_exclusions() {

		$this->make_contact( [ 'refunded' ] );
		$this->make_contact();

		$out = $this->execute( [
			'name'            => 'Never refunded',
			'exclude_segment' => [ 'tags_include' => [ 'refunded' ] ],
		] );

		$this->assertNotWPError( $out );

		// Everyone but the refunded contact. The signed-in user has a contact of their own too.
		$this->assertSame( get_db( 'contacts' )->count() - 1, $out['contact_count'] );
		$this->assertSame( 0, ( new Contact_Query( [ 'saved_search' => $out['id'], 'tags_include' => [ $this->tags['refunded'] ] ] ) )->count() );
	}

	public function test_it_shows_up_in_list_saved_searches_and_works_as_a_segment_param() {

		$this->make_contact( [ 'customer' ] );
		$this->make_contact( [ 'customer', 'vip' ] );

		$out = $this->execute( [ 'name' => 'Customers', 'tags_include' => [ 'customer' ] ] );

		$this->assertNotWPError( $out );

		$list = wp_get_ability( 'groundhogg/list-saved-searches' )->execute( [] );

		$this->assertSame( [ $out['id'] ], array_column( $list['saved_searches'], 'id' ) );

		// Another saved search built on top of the first one
		$vips = $this->execute( [
			'name'         => 'VIP customers',
			'saved_search' => $out['id'],
			'tags_include' => [ 'vip' ],
		] );

		$this->assertNotWPError( $vips );
		$this->assertSame( 1, $vips['contact_count'] );
	}

	public function test_a_name_already_in_use_is_refused() {

		$first = $this->execute( [ 'name' => 'Customers', 'tags_include' => [ 'customer' ] ] );
		$this->assertNotWPError( $first );

		$second = $this->execute( [ 'name' => ' customers ', 'tags_include' => [ 'vip' ] ] );

		$this->assertWPError( $second );
		$this->assertSame( 'groundhogg_saved_search_exists', $second->get_error_code() );
		$this->assertStringContainsString( $first['id'], $second->get_error_message() );
		$this->assertCount( 1, Saved_Searches::instance()->get_all() );
	}

	public function test_a_search_without_filters_is_refused() {

		$out = $this->execute( [ 'name' => 'Everyone' ] );

		$this->assertWPError( $out );
		$this->assertSame( 'groundhogg_no_filters', $out->get_error_code() );
		$this->assertCount( 0, Saved_Searches::instance()->get_all() );
	}

	public function test_unknown_tags_are_refused() {

		$out = $this->execute( [ 'name' => 'Nobody', 'tags_include' => [ 'no-such-tag' ] ] );

		$this->assertWPError( $out );
		$this->assertSame( 'groundhogg_unknown_tags', $out->get_error_code() );
		$this->assertCount( 0, Saved_Searches::instance()->get_all() );
	}

	public function test_building_on_a_saved_search_that_does_not_exist_is_refused() {

		foreach ( [
			[ 'saved_search' => 'nope-123' ],
			[ 'tags_include' => [ 'customer' ], 'exclude_segment' => [ 'saved_search' => 'nope-123' ] ],
		] as $segment ) {

			$out = $this->execute( array_merge( [ 'name' => 'Built on nothing' ], $segment ) );

			$this->assertWPError( $out );
			$this->assertSame( 'groundhogg_unknown_saved_search', $out->get_error_code() );
		}

		$this->assertCount( 0, Saved_Searches::instance()->get_all() );
	}

	/**
	 * Free-text search has no filter to be saved as, so it isn't accepted rather than being dropped
	 */
	public function test_free_text_search_is_not_accepted() {

		$schema = wp_get_ability( 'groundhogg/create-saved-search' )->get_input_schema();

		$this->assertArrayNotHasKey( 'search', $schema['properties'] );
		$this->assertArrayNotHasKey( 'search', $schema['properties']['exclude_segment']['properties'] );
		$this->assertArrayHasKey( 'tags_include', $schema['properties'] );

		$out = $this->execute( [ 'name' => 'Smiths', 'search' => 'smith', 'tags_include' => [ 'customer' ] ] );

		$this->assertWPError( $out );
		$this->assertCount( 0, Saved_Searches::instance()->get_all() );
	}

	public function test_a_user_who_cannot_add_contacts_is_refused() {

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$out = $this->execute( [ 'name' => 'Customers', 'tags_include' => [ 'customer' ] ] );

		$this->assertWPError( $out );
		$this->assertCount( 0, Saved_Searches::instance()->get_all() );
	}
}
