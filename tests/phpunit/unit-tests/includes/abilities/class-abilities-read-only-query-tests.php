<?php

use function Groundhogg\get_db;

/**
 * DB::query() updates or deletes the matching rows when the query asks it to. The abilities that list
 * rows build their query from the input they know about, so input that asks for an update or a delete
 * must never reach it.
 *
 * @see Read_Only_Query_Rest_Tests for the REST API
 */
class Abilities_Read_Only_Query_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The abilities API is not available.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * The ability to run, the table it reads, a row for that table and the column that the update tries to change
	 */
	public function abilities() {
		return [
			'list-tags'            => [ 'groundhogg/list-tags', [], 'tags', [ 'tag_name' => 'Probe', 'tag_slug' => 'probe' ], 'tag_name' ],
			'list-campaigns'       => [ 'groundhogg/list-campaigns', [], 'campaigns', [ 'name' => 'Probe', 'slug' => 'probe' ], 'name' ],
			'list-email-templates' => [ 'groundhogg/list-email-templates', [], 'emails', [ 'title' => 'Probe', 'subject' => 'Probe', 'content' => 'Probe' ], 'title' ],
			'list-flows'           => [ 'groundhogg/list-flows', [], 'funnels', [ 'title' => 'Probe', 'status' => 'inactive' ], 'title' ],
			'query-table'          => [ 'groundhogg/query-table', [ 'table' => 'campaigns' ], 'campaigns', [ 'name' => 'Probe', 'slug' => 'probe' ], 'name' ],
		];
	}

	/**
	 * @dataProvider abilities
	 */
	public function test_listing_cannot_update_or_delete( $ability, $input, $table, $row, $column ) {

		if ( ! wp_get_ability( $ability ) ) {
			$this->markTestSkipped( "The $ability ability is not registered." );
		}

		$db = get_db( $table );
		$id = $db->add( $row );

		$this->assertNotEmpty( $id );

		$writes = [
			[ 'operation' => 'DELETE' ],
			[ 'operation' => 'UPDATE', 'data' => [ $column => 'Changed' ] ],
			[ 'query' => [ 'operation' => 'DELETE' ] ],
			[ 'where' => [ 'operation' => 'DELETE' ] ],
		];

		foreach ( $writes as $write ) {

			// Whether the input is refused or the extra is ignored, the row has to be as it was
			wp_get_ability( $ability )->execute( array_merge( $input, $write ) );

			$db->cache_set_last_changed();
			$found = $db->get( $id );

			$this->assertNotEmpty( $found, wp_json_encode( $write ) );
			$this->assertSame( $row[ $column ], $found->$column, wp_json_encode( $write ) );
		}

		// The ability does work without the extra input, so the above didn't pass for nothing
		$this->assertNotWPError( wp_get_ability( $ability )->execute( $input ) );
	}
}
