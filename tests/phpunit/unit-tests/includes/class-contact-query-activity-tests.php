<?php

use Groundhogg\Contact_Query;

/**
 * The activity query var joins the activity table with an alias based on the activity type,
 * so the type must never reach the SQL text as anything but a bound value
 */
class Contact_Query_Activity_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		$this->factory()->truncate();
	}

	protected function add_activity( $contact_id, $type ) {
		$this->factory()->activity->create( [
			'contact_id'    => $contact_id,
			'activity_type' => $type,
			'timestamp'     => time(),
		] );
	}

	protected function query_ids( array $activity ) {
		$query = new Contact_Query( [ 'activity' => $activity ] );

		return array_map( 'absint', wp_list_pluck( $query->query(), 'ID' ) );
	}

	/**
	 * The aliases of the activity joins in the SQL
	 */
	protected function activity_aliases( string $sql ) {
		global $wpdb;

		$table = preg_quote( $wpdb->prefix . 'gh_activity', '/' );
		preg_match_all( "/LEFT JOIN\s+$table\s+(\S+)\s+ON/", $sql, $matches );

		return $matches[1];
	}

	public function malicious_types() {
		return [
			'quotes'   => [ "wp_login' OR '1'='1" ],
			'keywords' => [ 'x ON 1=1 UNION SELECT user_pass FROM wp_users -- ' ],
			'percent'  => [ 'wp_%s_login%' ],
			'backtick' => [ 'a` ON 1=1 JOIN `wp_users' ],
			'comment'  => [ "x /*!50000 OR*/ 1=1 #" ],
		];
	}

	/**
	 * @dataProvider malicious_types
	 */
	public function test_malicious_type_is_not_in_the_sql( $type ) {
		global $wpdb;

		$contact = $this->factory()->contacts->create();
		$this->add_activity( $contact, 'wp_login' );

		$wpdb->last_error = '';
		$query            = new Contact_Query( [ 'activity' => [ 'type' => $type ] ] );
		$items            = $query->query();

		$this->assertSame( '', $wpdb->last_error );
		$this->assertEmpty( $items );

		$aliases = $this->activity_aliases( $query->get_sql() );

		$this->assertCount( 1, $aliases );
		$this->assertMatchesRegularExpression( '/^activity_[A-Za-z0-9_]+$/', $aliases[0] );
	}

	public function test_unsafe_type_is_still_matched_as_a_value() {

		[ $match, $other ] = $this->factory()->contacts->create_many( 2 );

		$type = "it's 100% `odd`";

		$this->add_activity( $match, $type );
		$this->add_activity( $other, 'wp_login' );

		$this->assertEquals( [ $match ], $this->query_ids( [ 'type' => $type ] ) );
	}

	public function test_type_and_activity_type_both_work() {

		[ $logged_in, $logged_out, $neither ] = $this->factory()->contacts->create_many( 3 );

		$this->add_activity( $logged_in, 'wp_login' );
		$this->add_activity( $logged_out, 'wp_logout' );

		$this->assertEquals( [ $logged_in ], $this->query_ids( [ 'type' => 'wp_login' ] ) );
		$this->assertEquals( [ $logged_in ], $this->query_ids( [ 'activity_type' => 'wp_login' ] ) );
		$this->assertEquals( [ $logged_out ], $this->query_ids( [ 'activity_type' => 'wp_logout' ] ) );

		// type wins when both are given
		$this->assertEquals( [ $logged_in ], $this->query_ids( [ 'type' => 'wp_login', 'activity_type' => 'wp_logout' ] ) );
	}

	public function test_legit_type_keeps_a_readable_alias() {
		$query = new Contact_Query();
		$this->assertSame( 'activity_wp_login', $query->joinActivity( 'wp_login' ) );
	}

	public function test_different_types_never_share_an_alias() {

		$query = new Contact_Query();

		$unsafe  = 'wp login';
		$aliases = [
			$query->joinActivity( $unsafe ),
			$query->joinActivity( md5( $unsafe ) ),
			$query->joinActivity( 'wplogin' ),
			$query->joinActivity( 'wp_login' ),
			$query->joinActivity( str_repeat( 'a', 60 ) ),
			$query->joinActivity( str_repeat( 'a', 61 ) ),
			$query->joinActivity( "wp_login\n" ),
			$query->joinActivity( 'WP_Login' ),
		];

		// Compared in lowercase, as aliases can be case-insensitive
		$this->assertCount( count( $aliases ), array_unique( array_map( 'strtolower', $aliases ) ) );

		foreach ( $aliases as $alias ) {
			$this->assertMatchesRegularExpression( '/^activity_[A-Za-z0-9_]+$/', $alias );
		}

		// the same type joins once
		$this->assertSame( $aliases[0], $query->joinActivity( $unsafe ) );
	}

	public function test_array_type_does_not_error() {
		global $wpdb;

		$contact = $this->factory()->contacts->create();
		$this->add_activity( $contact, 'wp_login' );

		$wpdb->last_error = '';

		$this->assertEmpty( $this->query_ids( [ 'type' => [ 'wp_login', "' OR 1=1 -- " ] ] ) );
		$this->assertSame( '', $wpdb->last_error );
	}
}
