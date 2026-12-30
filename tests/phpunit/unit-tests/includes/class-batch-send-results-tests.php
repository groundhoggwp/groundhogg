<?php

use Groundhogg\Email_Log_Item;
use Groundhogg\Event;
use Groundhogg\Funnel;
use Groundhogg\Plugin;
use Groundhogg\Steps\Actions\Action;
use Groundhogg\Steps\Actions\Delay_Timer;
use function Groundhogg\event_queue;
use function Groundhogg\get_db;

/**
 * Mailers like SendGrid send broadcasts in batches. They say an email was sent before it is, and set the result of the
 * event when the batch goes out, which can be when the queue is done.
 */
class Batch_Send_Results_Tests extends GH_UnitTestCase {

	/** @var array[] emails waiting for the batch to go out: event, address */
	protected $batch = [];

	/** @var string[] addresses the service rejects */
	protected $rejects = [];

	/** @var string */
	protected $error_code = 'rejected';

	/** @var callable|null runs after the email of an event is logged */
	protected $after_send = null;

	public function setUp(): void {

		parent::setUp();

		$this->factory()->truncate();
		get_db( 'email_log' )->truncate();
		update_option( 'gh_log_emails', 'on' );

		add_filter( 'groundhogg/steps/run/do_step', '__return_false' );
		add_filter( 'groundhogg/steps/run/result', [ $this, 'send_later' ], 10, 4 );
		add_action( 'groundhogg/queue/processed_events', [ $this, 'send_batch' ] );
	}

	public function tearDown(): void {

		remove_filter( 'groundhogg/steps/run/do_step', '__return_false' );
		remove_filter( 'groundhogg/steps/run/result', [ $this, 'send_later' ] );
		remove_action( 'groundhogg/queue/processed_events', [ $this, 'send_batch' ] );

		parent::tearDown();
	}

	/**
	 * What every mailer does before it sends, which is when the email is logged
	 */
	protected function log_email( string $address ) {

		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

		$phpmailer = new PHPMailer\PHPMailer\PHPMailer( true );
		$phpmailer->addAddress( $address );
		$phpmailer->Subject = 'Subject';
		$phpmailer->Body    = 'Body';

		do_action_ref_array( 'phpmailer_init', [ &$phpmailer ] );
	}

	public function send_later( $result, $step, $contact, $event ) {

		$this->log_email( $contact->get_email() );
		$this->batch[] = [ event_queue()->get_current_event(), $contact->get_email() ];

		if ( $this->after_send ) {
			return call_user_func( $this->after_send, $event );
		}

		return true;
	}

	public function send_batch() {

		foreach ( $this->batch as [ $event, $address ] ) {
			if ( in_array( $address, $this->rejects, true ) ) {
				$event->add_error( new WP_Error( $this->error_code, 'Rejected by the service' ) );
				$event->fail();
			} else {
				$event->complete();
			}
		}

		$this->batch = [];
	}

	/**
	 * @return string[] the contacts' addresses
	 */
	protected function run_queue( int $count = 3 ): array {

		$funnel = new Funnel( $this->factory()->funnels->create( [ 'status' => 'active' ] ) );
		$step   = $funnel->add_step( [
			'step_title'  => 'Step',
			'step_type'   => Delay_Timer::TYPE,
			'step_group'  => Action::GROUP,
			'step_status' => 'active',
		] );

		$addresses = [];

		for ( $i = 0; $i < $count; $i ++ ) {

			$addresses[] = $address = "person$i@example.org";

			get_db( 'event_queue' )->add( [
				'time'       => time() - 1,
				'contact_id' => $this->factory()->contacts->create( [ 'email' => $address ] ),
				'funnel_id'  => $funnel->get_id(),
				'step_id'    => $step->get_id(),
				'event_type' => Event::FUNNEL,
				'status'     => Event::WAITING,
				'priority'   => 10,
			] );
		}

		// the middle one is rejected, the logger is on to another email by then
		$this->rejects = [ $addresses[ intdiv( $count, 2 ) ] ];

		Plugin::instance()->event_queue->run_queue();

		return $addresses;
	}

	/**
	 * @return Email_Log_Item
	 */
	protected function log_of( string $address ) {

		foreach ( get_db( 'email_log' )->query( [] ) as $log ) {
			$log = new Email_Log_Item( $log->ID );
			if ( in_array( $address, (array) $log->recipients, true ) ) {
				return $log;
			}
		}

		$this->fail( "No log for $address" );
	}

	public function test_the_log_of_a_rejected_email_says_so() {

		[ $first, $rejected, $last ] = $this->run_queue();

		$this->assertSame( 'failed', $this->log_of( $rejected )->status );
		$this->assertSame( 'rejected', $this->log_of( $rejected )->error_code );
		$this->assertSame( 'Rejected by the service', $this->log_of( $rejected )->error_message );

		$this->assertSame( 'sent', $this->log_of( $first )->status );
		$this->assertSame( 'sent', $this->log_of( $last )->status );
	}

	/**
	 * error_code is only 30 characters in the log
	 */
	public function test_a_long_error_code_doesnt_keep_it_from_being_logged() {

		$this->error_code = str_repeat( 'personalizations.0.to.', 4 );

		$rejected = $this->run_queue()[1];

		$this->assertSame( 'failed', $this->log_of( $rejected )->status );
	}

	/**
	 * The email went out, it's something after it that failed
	 */
	public function test_a_step_that_fails_after_sending_doesnt_change_the_log() {

		$this->after_send = function () {
			$this->batch = [];

			return new WP_Error( 'later', 'Something else went wrong' );
		};

		$address = $this->run_queue( 1 )[0];

		$this->assertSame( 'sent', $this->log_of( $address )->status );
	}

	/**
	 * Mailers add an email to the batch when there's a current event, and nothing sends that batch after the run
	 */
	public function test_there_is_no_current_event_after_a_run() {

		$this->run_queue( 1 );

		$this->assertEmpty( event_queue()->get_current_event() );
	}

	/**
	 * The last batch might be sent already when something else on this hook sends an email
	 */
	public function test_an_email_sent_when_the_run_is_done_isnt_part_of_it() {

		$seen  = null;
		$check = function () use ( &$seen ) {
			$seen = [ event_queue()->get_current_event(), event_queue()::is_processing() ];
			$this->log_email( 'admin@example.org' );
		};

		add_action( 'groundhogg/queue/processed_events', $check, 20 );
		$this->run_queue( 1 );
		remove_action( 'groundhogg/queue/processed_events', $check, 20 );

		$this->assertEmpty( $seen[0] );
		$this->assertFalse( $seen[1] );
		$this->assertEquals( 0, $this->log_of( 'admin@example.org' )->queued_event_id );
	}

	/**
	 * Something an event does can run the queue for a contact right away
	 */
	public function test_a_run_within_a_run_gives_the_event_back() {

		$seen             = null;
		$this->after_send = function ( $event ) use ( &$seen ) {

			$this->after_send = null;
			Plugin::instance()->event_queue->run_queue();
			$seen = [ $event, event_queue()->get_current_event(), event_queue()::is_processing() ];

			return true;
		};

		$this->run_queue( 1 );

		$this->assertSame( $seen[0], $seen[1] );
		$this->assertTrue( $seen[2] );
	}

	public function test_a_run_within_a_run_gives_the_contact_back() {

		$seen             = null;
		$this->after_send = function ( $event ) use ( &$seen ) {

			$this->after_send = null;

			get_db( 'event_queue' )->add( [
				'time'       => time() - 1,
				'contact_id' => $this->factory()->contacts->create( [ 'email' => 'inner@example.org' ] ),
				'funnel_id'  => $event->funnel_id,
				'step_id'    => $event->step_id,
				'event_type' => Event::FUNNEL,
				'status'     => Event::WAITING,
				'priority'   => 10,
			] );

			Plugin::instance()->event_queue->run_queue();
			$seen = event_queue()->get_current_contact()->get_email();

			return true;
		};

		$this->run_queue( 1 );

		$this->assertSame( 'person0@example.org', $seen );
	}

	/**
	 * Something can catch the error and go on to send an email
	 */
	public function test_an_error_doesnt_leave_the_event_behind() {

		$throw = function () {
			throw new RuntimeException( 'Something went wrong' );
		};

		add_action( 'groundhogg/event/run/before', $throw );

		try {
			$this->run_queue( 1 );
			$this->fail( 'Nothing was thrown' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Something went wrong', $e->getMessage() );
		} finally {
			remove_action( 'groundhogg/event/run/before', $throw );
		}

		$this->assertEmpty( event_queue()->get_current_event() );
		$this->assertFalse( event_queue()::is_processing() );
	}

	/**
	 * @return string[] status of the events in the history by address
	 */
	protected function results(): array {

		$results = [];

		foreach ( get_db( 'events' )->query( [] ) as $event ) {
			$results[ ( new Groundhogg\Contact( $event->contact_id ) )->get_email() ] = $event->status;
		}

		ksort( $results );

		return $results;
	}

	/**
	 * A form submission runs the queue for its contact, while cron is sending a broadcast
	 */
	public function test_another_run_leaves_emails_in_a_batch_alone() {

		$table = get_db( 'event_queue' );

		// what the other run does when it's done
		$other = function () use ( $table ) {
			$table->move_finished_to_history( [] );
		};

		add_action( 'groundhogg/queue/processed_events', $other, 1 );
		$this->run_queue();
		remove_action( 'groundhogg/queue/processed_events', $other, 1 );

		$this->assertSame( [
			'person0@example.org' => Event::COMPLETE,
			'person1@example.org' => Event::FAILED,
			'person2@example.org' => Event::COMPLETE,
		], $this->results() );

		$this->assertEquals( 0, $table->count() );
	}

	/**
	 * A run that dies doesn't move its events
	 */
	public function test_events_of_a_run_that_died_are_moved_later() {

		$add = function ( string $status, int $time ) {
			return get_db( 'event_queue' )->add( [
				'time'       => $time,
				'contact_id' => 1,
				'funnel_id'  => 2,
				'step_id'    => 3,
				'event_type' => Event::FUNNEL,
				'status'     => $status,
			] );
		};

		$old    = $add( Event::COMPLETE, time() - HOUR_IN_SECONDS );
		$recent = $add( Event::COMPLETE, time() - MINUTE_IN_SECONDS );
		$cancel = $add( Event::CANCELLED, time() + DAY_IN_SECONDS );
		$paused = $add( Event::PAUSED, time() - DAY_IN_SECONDS );

		Plugin::instance()->event_queue->run_queue();

		$left  = array_map( 'intval', wp_list_pluck( get_db( 'event_queue' )->query( [ 'orderby' => 'ID', 'order' => 'ASC' ] ), 'ID' ) );
		$moved = array_map( 'intval', wp_list_pluck( get_db( 'events' )->query( [ 'orderby' => 'queued_id', 'order' => 'ASC' ] ), 'queued_id' ) );

		$this->assertSame( [ $recent, $paused ], $left );
		$this->assertSame( [ $old, $cancel ], $moved );
	}

	/**
	 * A real broadcast, with a mailer that sends as soon as it has 2 emails, so also in the middle of a run
	 */
	public function test_a_broadcast_that_is_sent_in_several_batches() {

		$email = new Groundhogg\Email( [
			'title'   => 'Batches',
			'subject' => 'Batches',
			'content' => '<p>content</p>',
			'status'  => 'ready',
		] );

		$broadcast = new Groundhogg\Broadcast( [
			'object_id'   => $email->get_id(),
			'object_type' => 'email',
			'send_time'   => time(),
			'status'      => 'scheduled',
			'query'       => [],
		] );
		$broadcast->update_meta( 'is_scheduled', true );

		foreach ( range( 0, 4 ) as $i ) {
			get_db( 'event_queue' )->add( [
				'time'       => time() - 1,
				'contact_id' => $this->factory()->contacts->create( [
					'email'        => "person$i@example.org",
					'optin_status' => Groundhogg\Preferences::CONFIRMED,
				] ),
				'funnel_id'  => Groundhogg\Broadcast::FUNNEL_ID,
				'step_id'    => $broadcast->get_id(),
				'email_id'   => $email->get_id(),
				'event_type' => Event::BROADCAST,
				'status'     => Event::WAITING,
				'priority'   => 10,
			] );
		}

		// the 2nd fills a batch and is still running when it's rejected, the 5th is sent when the run is over
		$this->rejects = [ 'person1@example.org', 'person2@example.org', 'person4@example.org' ];

		$mailer = function ( $return, $atts ) {

			$event = event_queue()->get_current_event();

			$this->assertTrue( $event->is_broadcast_event() );
			$this->log_email( $event->get_contact()->get_email() );

			$this->batch[] = [ $event, $event->get_contact()->get_email() ];

			if ( count( $this->batch ) >= 2 ) {
				$this->send_batch();
			}

			return true;
		};

		add_filter( 'pre_wp_mail', $mailer, 10, 2 );
		Plugin::instance()->event_queue->run_queue();
		remove_filter( 'pre_wp_mail', $mailer );

		$this->assertSame( [
			'person0@example.org' => Event::COMPLETE,
			'person1@example.org' => Event::FAILED,
			'person2@example.org' => Event::FAILED,
			'person3@example.org' => Event::COMPLETE,
			'person4@example.org' => Event::FAILED,
		], $this->results() );

		foreach ( $this->results() as $address => $status ) {
			$this->assertSame( $status === Event::FAILED ? 'failed' : 'sent', $this->log_of( $address )->status, $address );
		}

		$report = ( new Groundhogg\Broadcast( $broadcast->get_id() ) )->get_report_data();

		$this->assertSame( [ 2, 3 ], [ $report['sent'], $report['failed'] ] );
	}
}
