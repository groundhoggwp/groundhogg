<?php

use Groundhogg\Broadcast;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Email;
use Groundhogg\Email_Log_Item;
use function Groundhogg\base64url_decode;
use function Groundhogg\do_html_replacements;
use function Groundhogg\do_replacements;
use function Groundhogg\get_db;
use function Groundhogg\get_request_query;
use function Groundhogg\html;

/**
 * Notes when it's unserialized
 */
class GH_Test_Unserialize_Gadget {

	public static $woken = 0;

	public $marker = 'filters';

	public function __wakeup() {
		self::$woken ++;
	}
}

/**
 * Covers vulnerabilities reported in 4.14.3:
 *
 * - SQL injection through the size of a CAST( x as DECIMAL() ) column
 * - Merge tags reading a contact's internal properties, like the owner's WP_User
 * - Shortcodes split over the values of two merge tags
 * - Object injection through a broadcast's query, and an email log's recipients
 */
class Reported_Vulnerabilities_Tests extends GH_UnitTestCase {

	const SHORTCODE = 'gh_test_split';

	protected $shortcode_runs = 0;

	public function setUp(): void {
		parent::setUp();

		GH_Test_Unserialize_Gadget::$woken = 0;

		$this->shortcode_runs = 0;

		add_shortcode( self::SHORTCODE, function () {
			$this->shortcode_runs ++;

			return 'SHORTCODE_RAN';
		} );
	}

	public function tearDown(): void {
		remove_shortcode( self::SHORTCODE );
		$_GET = [];
		parent::tearDown();
	}

	/**
	 * @param array $meta
	 *
	 * @return \Groundhogg\Contact
	 */
	protected function contact( array $meta = [] ) {

		$owner = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$contact = $this->factory()->contacts->create_and_get();
		$contact->update( [ 'owner_id' => $owner ] );

		foreach ( $meta as $key => $value ) {
			$contact->update_meta( $key, $value );
		}

		return $contact;
	}

	/* SQL injection */

	/**
	 * @dataProvider unsafe_casts
	 */
	public function test_cast_size_only_takes_numbers( $column ) {

		$query = new Table_Query( 'campaigns' );
		$query->setSelect( [ $column, 'x' ] );
		$query->setOrderby( $column );

		$sql = $query->get_select_sql();

		$this->assertFalse( strpos( $sql, '/*' ), $sql );
		$this->assertFalse( strpos( $sql, '--' ), $sql );
		$this->assertFalse( strpos( $sql, '#' ), $sql );
	}

	public function unsafe_casts() {
		return [
			[ 'CAST(1 as DECIMAL(5/*))' ],
			[ 'CAST(ID as DECIMAL(5,2/*))' ],
			[ 'CAST(ID as decimal(5 -- ))' ],
			[ 'CAST(ID as DECIMAL(5#))' ],
		];
	}

	public function test_cast_with_a_real_size_still_works() {

		$query = new Table_Query( 'campaigns' );

		$this->assertStringEndsWith( 'as DECIMAL(10,2))', str_replace( ', ', ',', $query->maybe_sanitize_aggregate_column( 'CAST(ID as DECIMAL(10, 2))' ) ) );
		$this->assertStringEndsWith( 'as DECIMAL(10))', $query->maybe_sanitize_aggregate_column( 'CAST(ID as decimal(10))' ) );
		$this->assertStringEndsWith( 'as SIGNED)', $query->maybe_sanitize_aggregate_column( 'CAST(ID as SIGNED)' ) );
	}

	/**
	 * The reported link
	 */
	public function test_url_cant_inject_a_row_into_a_list_table() {

		$_GET = [
			'select' => [ [ 'CAST(1 as DECIMAL(5/*))', 'x' ] ],
			'name'   => "*/)) as x,1 as ID,'INJECTED' as name,'slug' as slug,'d' as description,'public' as visibility#",
		];

		$rows = get_db( 'campaigns' )->query( get_request_query() );

		$this->assertFalse( strpos( wp_json_encode( $rows ), 'INJECTED' ) );
	}

	public function test_url_cant_change_what_a_query_selects() {

		$_GET = [
			'select'   => 'ID',
			'Select'   => 'ID',
			'func'     => 'MAX',
			'distinct' => '1',
			'groupby'  => 'ID',
			'GROUP_BY' => 'ID',
			'name'     => 'kept',
		];

		$this->assertSame( [ 'name' => 'kept' ], get_request_query() );
	}

	/* Merge tags reading internal properties */

	/**
	 * @dataProvider internal_properties
	 */
	public function test_merge_tags_cant_read_internal_properties( $code ) {

		$contact = $this->contact();
		$owner   = $contact->get_ownerdata();

		$this->assertNotEmpty( $owner->user_pass );

		$this->assertSame( '', do_replacements( '{' . $code . '}', $contact ) );
		$this->assertSame( 'fallback', do_replacements( '{' . $code . '::fallback}', $contact ) );
	}

	public function internal_properties() {
		return [ [ '_owner' ], [ '_user' ], [ '_data' ], [ '_db' ], [ '_meta' ], [ '_tag_relationships' ], [ '_errors' ] ];
	}

	public function test_custom_field_shorthand_still_works() {

		$contact = $this->contact( [ 'favourite_colour' => 'green', 'sizes' => [ 'small', 'large' ] ] );

		$this->assertSame( 'green', do_replacements( '{favourite_colour}', $contact ) );
		$this->assertSame( 'green', do_replacements( '{_favourite_colour}', $contact ) );
		$this->assertSame( '["small","large"]', do_replacements( '{sizes}', $contact ) );
		$this->assertSame( (string) $contact->get_id(), (string) do_replacements( '{_ID}', $contact ) );
	}

	/* Shortcodes split over two merge tags */

	protected function split_shortcode_contact() {
		return $this->contact( [
			'subject_field' => '[' . self::SHORTCODE . ' ids=114 x',
			'message_field' => 'hello ] bye',
		] );
	}

	/**
	 * @dataProvider split_shortcode_content
	 */
	public function test_split_shortcode_doesnt_run_in_an_email( $content ) {

		$contact = $this->split_shortcode_contact();

		$email = new Email();
		$email->create( [
			'title'   => 'Receipt',
			'subject' => 'Receipt',
			'content' => $content,
			'status'  => 'ready',
		] );
		$email->set_contact( $contact );

		$html = $email->get_merged_content();

		$this->assertSame( 0, $this->shortcode_runs, $html );
		$this->assertNotFalse( strpos( html_entity_decode( $html ), 'hello ] bye' ), $html );
	}

	public function split_shortcode_content() {
		return [
			'meta'      => [ '<p>Subject: {meta.subject_field}</p><p>Message: {meta.message_field}</p>' ],
			'shorthand' => [ '<p>Subject: {subject_field}</p><p>Message: {message_field}</p>' ],
		];
	}

	public function test_shortcodes_in_the_email_itself_still_run() {

		$email = new Email();
		$email->create( [
			'title'   => 'Shortcode',
			'subject' => 'Shortcode',
			'content' => '<p>[' . self::SHORTCODE . '] {meta.message_field}</p>',
			'status'  => 'ready',
		] );
		$email->set_contact( $this->split_shortcode_contact() );

		$this->assertNotFalse( strpos( $email->get_merged_content(), 'SHORTCODE_RAN' ) );
	}

	/**
	 * The brackets are encoded in the email, and the # of the encoding would start the URL's fragment
	 */
	public function test_brackets_in_a_tracked_link_are_kept() {

		$email = new Email();
		$email->create( [
			'title'   => 'Receipt',
			'subject' => 'Receipt',
			'content' => '<p><a href="https://shop.example/?ids={meta.ids}&amp;x=1">Shop</a></p>',
			'status'  => 'ready',
		] );
		$email->set_contact( $this->contact( [ 'ids' => '[1]' ] ) );

		preg_match( '/href="([^"]*)"/', $email->get_merged_content(), $matches );

		// the legacy links have the URL in them, unsigned
		$legacy = new ReflectionProperty( Email::class, '_use_legacy_tracking_links' );
		$legacy->setAccessible( true );
		$legacy->setValue( $email, true );

		// set_event() only takes an event that's in the database
		$event = new ReflectionProperty( Email::class, 'event' );
		$event->setAccessible( true );
		$event->setValue( $email, new \Groundhogg\Event() );

		$html = $email->tracking_link_callback( $matches );

		$this->assertSame( 1, preg_match( '@/c/[^/]+/[^/]+/([^/"]+)@', $html, $parts ), $html );
		$this->assertSame( 'https://shop.example/?ids=[1]&x=1', base64url_decode( $parts[1] ) );
	}

	/**
	 * WordPress runs shortcodes on the content after its blocks are rendered
	 */
	public function test_split_shortcode_doesnt_run_in_post_content() {

		$contact = $this->split_shortcode_contact();

		do_shortcode( do_html_replacements( '<p>{meta.subject_field}</p><p>{meta.message_field}</p>', $contact ) );

		$this->assertSame( 0, $this->shortcode_runs );
	}

	public function test_split_shortcode_doesnt_run_from_textareas() {

		do_shortcode(
			html()->textarea( [ 'name' => 'a', 'value' => '[' . self::SHORTCODE . ' x' ] ) .
			html()->textarea( [ 'name' => 'b', 'value' => 'hello ] bye' ] )
		);

		$this->assertSame( 0, $this->shortcode_runs );
	}

	/**
	 * Only content that shortcodes run on afterwards is encoded. Subject lines and redirect URLs aren't.
	 */
	public function test_brackets_are_left_alone_elsewhere() {

		$contact = $this->contact( [ 'order_name' => 'Order [5]' ] );

		$email = new Email();
		$email->create( [
			'title'   => 'Brackets',
			'subject' => '{meta.order_name}',
			'content' => '<p>{meta.order_name}</p>',
			'status'  => 'ready',
		] );
		$email->set_contact( $contact );

		// the body first, so what it cached can't end up in the subject
		$email->get_merged_content();

		$this->assertSame( 'Order [5]', $email->get_merged_subject_line() );
		$this->assertSame( 'Order [5]', do_replacements( '{order_name}', $contact ) );
	}

	/* Object injection */

	protected function serialized_gadget() {
		return serialize( new GH_Test_Unserialize_Gadget() );
	}

	protected function broadcast( $query = [] ) {
		return new Broadcast( get_db( 'broadcasts' )->add( [
			'object_id'   => 1,
			'object_type' => 'email',
			'send_time'   => time(),
			'status'      => 'scheduled',
			'query'       => $query,
		] ) );
	}

	protected function read_recent_queries() {

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$api = new \Groundhogg\Api\V4\Broadcasts_Api();

		return $api->read_recent_queries( new WP_REST_Request() )->get_data()['queries'];
	}

	public function test_updating_a_broadcast_cant_store_an_object() {

		$broadcast = $this->broadcast();
		$broadcast->update( [ 'query' => $this->serialized_gadget() ] );

		$again = new Broadcast( $broadcast->get_id() );
		$again->pull();
		$this->read_recent_queries();

		$this->assertSame( 0, GH_Test_Unserialize_Gadget::$woken );
	}

	/**
	 * A row that was written before this was fixed
	 */
	public function test_an_object_already_in_a_broadcast_isnt_created() {
		global $wpdb;

		$id = $this->broadcast()->get_id();

		$wpdb->update( get_db( 'broadcasts' )->table_name, [ 'query' => $this->serialized_gadget() ], [ 'ID' => $id ] );
		get_db( 'broadcasts' )->cache_set_last_changed();

		new Broadcast( $id );
		get_db( 'broadcasts' )->get( $id );
		$this->read_recent_queries();

		$this->assertSame( 0, GH_Test_Unserialize_Gadget::$woken );
	}

	public function test_broadcast_queries_are_still_read_and_updated() {

		$query     = [ 'filters' => [ [ [ 'type' => 'first_name', 'compare' => 'equals', 'value' => 'Ann' ] ] ] ];
		$broadcast = $this->broadcast( $query );

		$this->assertSame( $query, $broadcast->get_query() );
		$this->assertContains( $query, $this->read_recent_queries() );

		$query['filters'][0][0]['value'] = 'Bob';
		$broadcast->update( [ 'query' => $query ] );

		$again = new Broadcast( $broadcast->get_id() );
		$this->assertSame( $query, $again->get_query() );
	}

	/**
	 * Reading a log unserializes it in the DB class and again in the object, so a serialized string got the second one
	 */
	public function test_an_email_log_cant_create_an_object() {

		$id = get_db( 'email_log' )->add( [
			'recipients'   => $this->serialized_gadget(),
			'headers'      => $this->serialized_gadget(),
			'subject'      => 'Subject',
			'content'      => 'Content',
			'message_type' => 'wordpress',
		] );

		$this->assertNotEmpty( $id );

		new Email_Log_Item( $id );

		$this->assertSame( 0, GH_Test_Unserialize_Gadget::$woken );
	}

	public function test_email_logs_are_still_read() {

		$id = get_db( 'email_log' )->add( [
			'recipients'   => [ 'ann@example.com' ],
			'headers'      => [ [ 'Content-Type', 'text/html' ] ],
			'subject'      => 'Subject',
			'content'      => 'Content',
			'message_type' => 'wordpress',
		] );

		$log = new Email_Log_Item( $id );

		$this->assertSame( [ 'ann@example.com' ], $log->recipients );
		$this->assertSame( [ [ 'Content-Type', 'text/html' ] ], $log->headers );
	}
}
