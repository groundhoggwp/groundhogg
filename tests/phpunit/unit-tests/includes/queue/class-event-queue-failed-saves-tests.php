<?php

use Groundhogg\Cleanup_Actions;
use Groundhogg\Event;
use Groundhogg\Event_Queue_Item;
use Groundhogg\Funnel;
use Groundhogg\Plugin;
use Groundhogg\Queue\Event_Store_V2;
use Groundhogg\Steps\Actions\Action;
use Groundhogg\Steps\Actions\Delay_Timer;
use function Groundhogg\get_db;

/**
 * The queue must never run an event again because its status couldn't be saved.
 *
 * Database failures are simulated by breaking the matching queries, and steps are replaced with one that counts how
 * many times each contact was "sent" to.
 */
class Event_Queue_Failed_Saves_Tests extends GH_UnitTestCase {

	/**
	 * How many batches a single queue run can claim before the test stops it. Queue limits are off in tests, so without
	 * this a queue that keeps running the same events would never finish.
	 */
	const MAX_BATCHES = 5;

	/** @var int[] contact ID => times sent */
	protected $sends = [];

	/** @var callable|null decides whether a query fails */
	protected $breaks = null;

	/** @var int */
	protected $batches = 0;

	/** @var int claim queries, retries included */
	protected $claim_queries = 0;

	/** @var callable|null what the step does instead of sending successfully */
	protected $step = null;

	/** @var int */
	protected $step_id;

	/** @var int */
	protected $funnel_id;

	/** @var bool */
	protected $suppressed;

	/** @var string */
	protected $error_log;

	public function setUp(): void {

		parent::setUp();

		global $wpdb;

		$this->suppressed = $wpdb->suppress_errors();
		$this->error_log  = (string) ini_get( 'error_log' );
		ini_set( 'error_log', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null' );

		$this->factory()->truncate();
		$this->make_step( Delay_Timer::TYPE );

		add_filter( 'query', [ $this, 'break_query' ] );
		add_filter( 'groundhogg/steps/run/do_step', '__return_false' );
		add_filter( 'groundhogg/steps/run/result', [ $this, 'send' ], 10, 4 );
		add_action( 'groundhogg/queue/event_store/claim_events', [ $this, 'limit_batches' ] );
	}

	public function tearDown(): void {

		global $wpdb;

		$this->breaks = null;

		remove_filter( 'query', [ $this, 'break_query' ] );
		remove_filter( 'groundhogg/steps/run/do_step', '__return_false' );
		remove_filter( 'groundhogg/steps/run/result', [ $this, 'send' ] );
		remove_action( 'groundhogg/queue/event_store/claim_events', [ $this, 'limit_batches' ] );

		$wpdb->suppress_errors( $this->suppressed );
		ini_set( 'error_log', $this->error_log );

		parent::tearDown();
	}

	/**
	 * Turn a query into one that fails
	 */
	public function break_query( $query ) {

		if ( strpos( $query, 'UPDATE' ) === 0 && preg_match( "/`claim` = '[^']+'/", strstr( $query, 'WHERE', true ) ?: '' ) ) {
			$this->claim_queries ++;

			if ( $this->claim_queries > 20 ) {
				throw new RuntimeException( 'The claim is retried without end' );
			}
		}

		return $this->breaks && call_user_func( $this->breaks, $query ) ? 'THIS QUERY FAILS' : $query;
	}

	/**
	 * Stand in for a mailer
	 */
	public function send( $result, $step, $contact, $event ) {

		$id = $contact->get_id();

		$this->sends[ $id ] = ( $this->sends[ $id ] ?? 0 ) + 1;

		return $this->step ? call_user_func( $this->step, $event, $contact ) : true;
	}

	public function limit_batches( $query ) {

		$this->batches ++;

		if ( $this->batches > self::MAX_BATCHES ) {
			$query->where( 'ID', 0 );
		}
	}

	protected function make_step( string $type ) {

		$funnel = new Funnel( $this->factory()->funnels->create( [ 'status' => 'active' ] ) );

		$step = $funnel->add_step( [
			'step_title'  => 'Step',
			'step_type'   => $type,
			'step_group'  => Action::GROUP,
			'step_status' => 'active',
		] );

		$this->funnel_id = $funnel->get_id();
		$this->step_id   = $step->get_id();
	}

	/**
	 * @return int[] event IDs
	 */
	protected function queue_events( int $count = 3, array $args = [] ): array {

		$ids = [];

		foreach ( $this->factory()->contacts->create_many( $count ) as $contact_id ) {
			$ids[] = get_db( 'event_queue' )->add( array_merge( [
				'time'       => time() - 1,
				'contact_id' => $contact_id,
				'funnel_id'  => $this->funnel_id,
				'step_id'    => $this->step_id,
				'event_type' => Event::FUNNEL,
				'status'     => Event::WAITING,
				'priority'   => 10,
			], $args ) );
		}

		return $ids;
	}

	/**
	 * Break the queries that save a status, however they're written
	 */
	protected function break_status( string ...$statuses ) {
		$this->breaks = function ( $query ) use ( $statuses ) {

			$set = strstr( $query, 'WHERE', true );

			if ( strpos( $query, 'UPDATE' ) !== 0 || ! $set || strpos( $set, 'gh_event_queue' ) === false ) {
				return false;
			}

			foreach ( $statuses as $status ) {
				if ( strpos( $set, "`status` = '$status'" ) !== false ) {
					return true;
				}
			}

			return false;
		};
	}

	/**
	 * What a full temp disk does, the columns of a table can't be looked up
	 */
	protected function break_column_lookups() {
		$this->forget_columns();
		$this->breaks = function ( $query ) {
			return strpos( $query, 'SHOW FULL COLUMNS' ) === 0;
		};
	}

	/**
	 * $wpdb keeps the columns it looked up
	 */
	protected function forget_columns() {
		( function () {
			$this->col_meta      = [];
			$this->table_charset = [];
		} )->call( $GLOBALS['wpdb'] );
	}

	protected function run_queue( int $times = 1 ) {
		for ( $i = 0; $i < $times; $i ++ ) {
			$this->batches = 0;
			Plugin::instance()->event_queue->run_queue();
		}
	}

	protected function cleanup() {
		( new ReflectionClass( Cleanup_Actions::class ) )->newInstanceWithoutConstructor()->fix_unprocessed_events();
	}

	/**
	 * Make everything in the queue look like it was claimed and scheduled days ago
	 */
	protected function days_pass() {
		global $wpdb;
		$table = get_db( 'event_queue' )->get_table_name();
		$past  = time() - 3 * DAY_IN_SECONDS;
		$wpdb->query( "UPDATE $table SET time = $past" );
		$wpdb->query( "UPDATE $table SET time_claimed = $past WHERE claim != ''" );
	}

	/**
	 * Several runs while it's broken, a cleanup, then more runs once it works again
	 */
	protected function run_through_an_outage() {

		$this->run_queue( 3 );

		$this->days_pass();
		$this->cleanup();
		$this->run_queue();

		$this->breaks = null;

		$this->days_pass();
		$this->cleanup();
		$this->run_queue( 2 );
	}

	protected function assert_nobody_got_it_twice() {
		$this->assertLessThanOrEqual( 1, max( $this->sends ?: [ 0 ] ), 'A contact was sent to more than once' );
	}

	protected function status_of( int $id ) {

		$queued = get_db( 'event_queue' )->get( $id );

		if ( $queued ) {
			return $queued->status;
		}

		$history = get_db( 'events' )->query( [ 'queued_id' => $id ] );

		return $history ? $history[0]->status : null;
	}

	/**
	 * The incident: claims and releases worked, statuses didn't save
	 */
	public function test_everyone_gets_it_once_when_columns_cant_be_looked_up() {

		$ids = $this->queue_events();
		$this->break_column_lookups();

		$this->run_through_an_outage();

		$this->assert_nobody_got_it_twice();
		$this->assertCount( 3, $this->sends );

		foreach ( $ids as $id ) {
			$this->assertSame( Event::COMPLETE, $this->status_of( $id ) );
		}
	}

	public function test_nothing_is_sent_when_the_start_cant_be_saved() {

		$this->queue_events();
		$this->break_status( Event::IN_PROGRESS );

		$this->run_queue( 3 );

		$this->assertSame( [], $this->sends );
		$this->assertSame( 1, $this->batches, 'The run carried on' );

		// nobody misses out once it works again
		$this->breaks = null;
		$this->run_queue();

		$this->assertCount( 3, $this->sends );
		$this->assert_nobody_got_it_twice();
	}

	public function test_the_run_stops_when_complete_cant_be_saved() {

		$this->queue_events();
		$this->break_status( Event::COMPLETE );

		$this->run_queue();

		$this->assertCount( 1, $this->sends, 'The run carried on' );
	}

	public function test_nobody_gets_it_twice_when_complete_cant_be_saved() {

		$this->queue_events();
		$this->break_status( Event::COMPLETE );

		$this->run_through_an_outage();

		$this->assertNotEmpty( $this->sends );
		$this->assert_nobody_got_it_twice();
	}

	/**
	 * The next step would be added to the queue again when the event is retried
	 */
	public function test_the_flow_doesnt_move_on_when_complete_cant_be_saved() {

		$this->queue_events( 1 );
		$this->break_status( Event::COMPLETE );

		$moved_on = 0;
		$count    = function ( $next ) use ( &$moved_on ) {
			$moved_on ++;

			return $next;
		};

		add_filter( 'groundhogg/step/next_action', $count );
		$this->run_queue();
		$during_outage = $moved_on;

		$this->breaks = null;
		$this->queue_events( 1 );
		$this->run_queue();
		remove_filter( 'groundhogg/step/next_action', $count );

		$this->assertSame( 0, $during_outage );
		$this->assertGreaterThan( 0, $moved_on, 'The filter no longer shows whether a flow moved on' );
	}

	public function test_nobody_gets_it_twice_when_a_failure_cant_be_saved() {

		$this->queue_events();
		$this->step = function () {
			return new WP_Error( 'rejected', 'Rejected' );
		};
		$this->break_status( Event::FAILED );

		$this->run_through_an_outage();

		$this->assertNotEmpty( $this->sends );
		$this->assert_nobody_got_it_twice();
	}

	/**
	 * The process is killed after sending, before anything else is saved
	 */
	public function test_an_interrupted_send_is_failed_and_not_sent_again() {

		$this->make_step( 'send_email' );

		$ids = $this->queue_events( 2, [ 'claim' => 'dead', 'time_claimed' => time() - HOUR_IN_SECONDS ] );
		get_db( 'event_queue' )->update( $ids[0], [ 'status' => Event::IN_PROGRESS ] );

		$this->cleanup();
		$this->run_queue( 2 );

		$this->assertSame( Event::FAILED, $this->status_of( $ids[0] ) );
		$this->assertSame( Event::COMPLETE, $this->status_of( $ids[1] ), 'An event that never started should still run' );
		$this->assertCount( 1, $this->sends );

		$history = get_db( 'events' )->query( [ 'queued_id' => $ids[0] ] );
		$this->assertSame( 'interrupted', $history[0]->error_code );
	}

	public function test_an_interrupted_timer_runs_again() {

		$ids = $this->queue_events( 1, [ 'claim' => 'dead', 'time_claimed' => time() - HOUR_IN_SECONDS ] );
		get_db( 'event_queue' )->update( $ids[0], [ 'status' => Event::IN_PROGRESS ] );

		$this->cleanup();
		$this->run_queue();

		$this->assertSame( Event::COMPLETE, $this->status_of( $ids[0] ) );
	}

	public function test_an_event_that_just_started_is_left_alone() {

		$ids = $this->queue_events( 1, [ 'claim' => 'alive', 'time_claimed' => time() - 10 * MINUTE_IN_SECONDS ] );
		get_db( 'event_queue' )->update( $ids[0], [ 'status' => Event::IN_PROGRESS ] );

		$this->cleanup();

		$this->assertSame( Event::IN_PROGRESS, $this->status_of( $ids[0] ) );
	}

	/**
	 * Older versions left these in progress without a claim. The flow already moved on, so even a timer isn't run again
	 */
	public function test_events_stuck_without_a_claim_are_failed_after_a_day() {

		$old = $this->queue_events( 1, [ 'time' => time() - 2 * DAY_IN_SECONDS, 'status' => Event::IN_PROGRESS ] );
		$new = $this->queue_events( 1, [ 'time' => time() - HOUR_IN_SECONDS, 'status' => Event::IN_PROGRESS ] );

		$this->cleanup();

		$this->assertSame( Event::FAILED, $this->status_of( $old[0] ) );
		$this->assertSame( Event::IN_PROGRESS, $this->status_of( $new[0] ) );
	}

	public function test_site_health_reports_a_database_that_cant_save() {

		$health = Plugin::instance()->site_health;

		$this->assertSame( 'good', $health->test_queue_saving()['status'] );

		$this->break_column_lookups();
		$this->assertSame( 'critical', $health->test_queue_saving()['status'] );

		$this->breaks = null;
		$this->queue_events( 1, [ 'status' => Event::IN_PROGRESS, 'claim' => 'dead', 'time_claimed' => time() - HOUR_IN_SECONDS ] );
		$this->assertSame( 'recommended', $health->test_queue_saving()['status'] );
	}

	/**
	 * The notice can't depend on anything being stored
	 */
	public function test_the_notice_shows_while_the_database_cant_save() {

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'dashboard' );
		$_GET['page'] = $_REQUEST['page'] = 'gh_events';
		delete_transient( 'gh_queue_saving_ok' );

		$notices = Plugin::instance()->notices;

		$this->break_column_lookups();
		$broken = get_echo( [ $notices, 'queue_saving_notice' ] );

		$this->breaks = null;
		$fixed        = get_echo( [ $notices, 'queue_saving_notice' ] );

		unset( $_GET['page'], $_REQUEST['page'] );
		set_current_screen( 'front' );
		delete_transient( 'gh_queue_saving_ok' );

		$this->assertStringContainsString( 'queue-saving', $broken );
		$this->assertSame( '', $fixed );
	}

	public function test_an_event_another_process_took_isnt_run() {

		$ids = $this->queue_events( 1, [ 'claim' => 'mine' ] );

		$event = new Event_Queue_Item( $ids[0] );

		// another process claims it after this one loaded it
		get_db( 'event_queue' )->update( $ids[0], [ 'claim' => 'theirs' ] );

		$this->assertWPError( $event->run() );
		$this->assertSame( [], $this->sends );
		$this->assertSame( Event::WAITING, $this->status_of( $ids[0] ) );
	}

	/**
	 * Something puts an event back that this process already started, without going through the event
	 */
	public function test_an_event_isnt_started_twice_by_one_process() {

		global $wpdb;

		$this->queue_events( 1 );
		$table = get_db( 'event_queue' )->get_table_name();

		$this->step = function ( $event ) use ( $wpdb, $table ) {
			$wpdb->query( "UPDATE $table SET status = 'waiting' WHERE ID = {$event->get_id()}" );

			throw new Exception( 'never finished' );
		};

		$this->break_status( Event::FAILED );

		$this->run_queue( 2 );

		$this->assertSame( [ 1 ], array_values( $this->sends ) );
	}

	public function test_claiming_stops_when_the_query_always_fails() {

		$this->queue_events( 1 );

		$this->breaks = function ( $query ) {
			return strpos( $query, 'UPDATE' ) === 0 && strpos( $query, '`time_claimed`' ) !== false;
		};

		$store = new Event_Store_V2();

		$this->assertSame( [], $store->get_events( 10 ) );
		$this->assertLessThanOrEqual( 3, $this->claim_queries );
	}

	public function test_long_and_multibyte_error_messages_are_saved() {

		$ids        = $this->queue_events( 1 );
		$this->step = function () {
			return new WP_Error( 'rejected', str_repeat( 'é', 300 ) );
		};

		$this->run_queue();

		$this->assertSame( Event::FAILED, $this->status_of( $ids[0] ) );

		$message = get_db( 'events' )->query( [ 'queued_id' => $ids[0] ] )[0]->error_message;

		$this->assertNotEmpty( $message );
		$this->assertSame( str_repeat( 'é', mb_strlen( $message ) ), $message, 'Cut in the middle of a character' );
	}

	/**
	 * A message that can't be saved doesn't keep the failure from being saved
	 */
	public function test_a_failure_is_saved_without_its_message_if_need_be() {

		$ids        = $this->queue_events( 1 );
		$this->step = function () {
			return new WP_Error( 'rejected', 'é' );
		};

		$this->break_column_lookups();
		$this->run_queue();

		$this->assertSame( Event::FAILED, $this->status_of( $ids[0] ) );
	}

	/**
	 * Error messages come from other servers
	 */
	public function test_an_error_message_that_looks_like_sql_is_saved_as_text() {

		$ids        = $this->queue_events( 1 );
		$this->step = function () {
			return new WP_Error( 'rejected', "contact_id', status = 'complete" );
		};

		$this->run_queue();

		$this->assertSame( Event::FAILED, $this->status_of( $ids[0] ) );
		$this->assertSame( "contact_id', status = 'complete", get_db( 'events' )->query( [ 'queued_id' => $ids[0] ] )[0]->error_message );
	}

	/**
	 * The email that fills a batch gets its result during its own run
	 */
	public function test_a_failure_set_while_running_isnt_overwritten() {

		$ids        = $this->queue_events( 1 );
		$this->step = function ( $event ) {
			$event->add_error( new WP_Error( 'rejected', 'Rejected' ) );
			$event->fail();

			return true;
		};

		$this->run_queue();

		$this->assertSame( Event::FAILED, $this->status_of( $ids[0] ) );
	}

	/**
	 * Amazon SES puts throttled events back in the queue when they fail
	 */
	public function test_a_throttled_event_can_be_put_back_when_it_fails() {

		$ids        = $this->queue_events( 1 );
		$this->step = function () {
			return array_sum( $this->sends ) > 1 ? true : new WP_Error( 'throttled', 'Slow down' );
		};

		$requeue = function ( $event ) {
			$event->update( [
				'status' => Event::WAITING,
				'time'   => time() + HOUR_IN_SECONDS,
			] );
		};

		add_action( 'groundhogg/event/failed', $requeue );
		$this->run_queue();
		remove_action( 'groundhogg/event/failed', $requeue );

		$queued = get_db( 'event_queue' )->get( $ids[0] );

		$this->assertSame( Event::WAITING, $queued->status );
		$this->assertSame( '', $queued->claim );

		// it runs when it's due
		get_db( 'event_queue' )->update( $ids[0], [ 'time' => time() - 1 ] );
		$this->run_queue();

		$this->assertSame( Event::COMPLETE, $this->status_of( $ids[0] ) );
	}

	/**
	 * Mailers that send in batches report the last failures when the run is over, after claims are released
	 */
	public function test_an_event_put_back_after_the_run_isnt_left_claimed() {

		$ids  = $this->queue_events( 1 );
		$seen = null;

		$this->step = function ( $event ) use ( &$seen ) {
			$seen = $event;

			return true;
		};

		$flush = function () use ( &$seen ) {
			if ( $seen ) {
				$seen->update( [ 'status' => Event::WAITING, 'time' => time() + HOUR_IN_SECONDS ] );
			}
		};

		add_action( 'groundhogg/queue/processed_events', $flush );
		$this->run_queue();
		remove_action( 'groundhogg/queue/processed_events', $flush );

		$queued = get_db( 'event_queue' )->get( $ids[0] );

		$this->assertSame( Event::WAITING, $queued->status );
		$this->assertSame( '', $queued->claim );
	}
}
