<?php

use Groundhogg\Abilities\Schemas\Broadcast_Schema;
use Groundhogg\Broadcast;
use Groundhogg\Contact_Query;
use Groundhogg\Email;
use Groundhogg\Event;
use function Groundhogg\get_db;

/**
 * Only emails that went out count as sent
 */
class Broadcast_Sent_Count_Tests extends GH_UnitTestCase {

	/** @var Email */
	protected $email;

	/** @var Broadcast */
	protected $broadcast;

	/** @var int[] status => contact ID, of the last contact with it */
	protected $contacts = [];

	public function setUp(): void {

		parent::setUp();

		$this->factory()->truncate();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->email = new Email( [
			'title'   => 'Sent count',
			'subject' => 'Sent count',
			'content' => '<p>content</p>',
			'status'  => 'ready',
		] );

		$this->broadcast = new Broadcast( [
			'object_id'   => $this->email->get_id(),
			'object_type' => 'email',
			'send_time'   => time() - HOUR_IN_SECONDS,
			'status'      => 'sent',
			'query'       => [],
		] );

		$this->add_events( 'events', Event::COMPLETE, 3 );
		$this->add_events( 'events', Event::FAILED, 2 );
		$this->add_events( 'events', Event::SKIPPED, 1 );
		$this->add_events( 'events', Event::CANCELLED, 1 );
	}

	protected function add_events( string $table, string $status, int $count ) {
		foreach ( $this->factory()->contacts->create_many( $count ) as $contact_id ) {
			get_db( $table )->add( [
				'time'       => time() - HOUR_IN_SECONDS,
				'contact_id' => $contact_id,
				'funnel_id'  => Broadcast::FUNNEL_ID,
				'step_id'    => $this->broadcast->get_id(),
				'email_id'   => $this->email->get_id(),
				'event_type' => Event::BROADCAST,
				'status'     => $status,
			] );
			$this->contacts[ $status ] = $contact_id;
		}
	}

	/**
	 * A new object, it remembers its report
	 */
	protected function report(): array {
		return ( new Broadcast( $this->broadcast->get_id() ) )->get_report_data();
	}

	protected function count_contacts( array $filter ): int {
		return ( new Contact_Query( [ 'filters' => [ [ $filter ] ] ] ) )->count();
	}

	public function test_failed_emails_arent_sent() {

		$report = $this->report();

		$this->assertSame( 3, $report['sent'] );
		$this->assertSame( 2, $report['failed'] );
	}

	public function test_the_sent_link_shows_as_many_contacts_as_it_says() {
		$this->assertSame( 3, $this->count_contacts( [
			'type'         => 'broadcast_received',
			'broadcast_id' => $this->broadcast->get_id(),
		] ) );
	}

	public function test_the_failed_link_shows_as_many_contacts_as_it_says() {
		$this->assertSame( 2, $this->count_contacts( [
			'type'         => 'broadcast_received',
			'broadcast_id' => $this->broadcast->get_id(),
			'status'       => Event::FAILED,
		] ) );
	}

	/**
	 * The number of contacts it's still sending to, their events aren't in the history yet
	 */
	public function test_contacts_that_are_waiting_can_be_found() {

		$this->add_events( 'event_queue', Event::WAITING, 4 );

		$this->assertSame( 4, $this->count_contacts( [
			'type'         => 'broadcast_received',
			'broadcast_id' => $this->broadcast->get_id(),
			'status'       => Event::WAITING,
		] ) );
	}

	public function test_an_unknown_status_is_the_same_as_none() {
		$this->assertSame( 3, $this->count_contacts( [
			'type'         => 'broadcast_received',
			'broadcast_id' => $this->broadcast->get_id(),
			'status'       => 'nonsense',
		] ) );
	}

	public function test_a_count_from_an_older_version_is_corrected() {

		$this->broadcast->update_meta( 'cached_report_data', [ 'id' => $this->broadcast->get_id(), 'waiting' => 0, 'sent' => 7, 'opened' => 0, 'clicked' => 0, 'unsubscribed' => 0 ] );

		$this->assertSame( 3, $this->report()['sent'] );
	}

	/**
	 * There's nothing left to count when old events were deleted
	 */
	public function test_a_count_from_an_older_version_is_kept_when_its_events_are_gone() {

		get_db( 'events' )->truncate();
		$this->broadcast->update_meta( 'cached_report_data', [ 'id' => $this->broadcast->get_id(), 'waiting' => 0, 'sent' => 7, 'opened' => 5, 'clicked' => 0, 'unsubscribed' => 0 ] );

		$report = $this->report();

		$this->assertSame( 7, $report['sent'] );
		$this->assertSame( 5, $report['opened'] );
		$this->assertSame( 0, $report['failed'] );
	}

	public function test_a_partial_count_isnt_kept_while_sending() {

		$this->broadcast->update( [ 'status' => 'sending' ] );
		$this->assertSame( 3, $this->report()['sent'] );

		$this->add_events( 'events', Event::COMPLETE, 2 );
		$this->assertSame( 5, $this->report()['sent'] );
	}

	/**
	 * The last events are moved to the history after the broadcast is marked as sent
	 */
	public function test_a_partial_count_isnt_kept_while_events_are_in_the_queue() {

		$this->add_events( 'event_queue', Event::COMPLETE, 1 );
		$this->assertSame( 3, $this->report()['sent'] );

		get_db( 'event_queue' )->truncate();
		$this->add_events( 'events', Event::COMPLETE, 1 );
		$this->assertSame( 4, $this->report()['sent'] );
	}

	public function test_the_final_count_is_kept() {

		$this->report();
		get_db( 'events' )->truncate();

		$this->assertSame( 3, $this->report()['sent'] );
	}

	/**
	 * Failed emails can be retried after the broadcast was sent
	 */
	public function test_the_count_is_updated_when_failed_emails_are_retried() {

		$this->report();

		$contact = new Groundhogg\Contact( $this->contacts[ Event::FAILED ] );
		$event   = new Event( get_db( 'events' )->query( [ 'contact_id' => $contact->get_id() ] )[0]->ID );

		add_filter( 'pre_wp_mail', '__return_true' );
		( new Broadcast( $this->broadcast->get_id() ) )->run( $contact, $event );
		remove_filter( 'pre_wp_mail', '__return_true' );

		get_db( 'events' )->update( [ 'contact_id' => $contact->get_id() ], [ 'status' => Event::COMPLETE ] );
		( new Broadcast( $this->broadcast->get_id() ) )->update( [ 'status' => 'sent' ] );

		$this->assertSame( 4, $this->report()['sent'] );
		$this->assertSame( 1, $this->report()['failed'] );
	}

	/**
	 * Do something on the events page
	 */
	protected function events_page( string $method, array $request = [] ) {

		$_GET     = $request;
		$_REQUEST = $request;

		( new ReflectionClass( Groundhogg\Admin\Events\Events_Page::class ) )->newInstanceWithoutConstructor()->$method();

		$_GET     = [];
		$_REQUEST = [];
	}

	public function test_purged_emails_arent_counted_as_failed_anymore() {

		$this->report();
		$this->events_page( 'process_purge', [ 'status' => 'purgeable' ] );

		$this->assertSame( 0, $this->report()['failed'] );
		$this->assertSame( 3, $this->report()['sent'] );
	}

	public function test_purging_doesnt_change_what_was_sent_when_old_events_are_gone() {

		$this->broadcast->update_meta( 'cached_report_data', [ 'id' => $this->broadcast->get_id(), 'waiting' => 0, 'sent' => 7, 'failed' => 2, 'opened' => 5, 'clicked' => 0, 'unsubscribed' => 0, 'version' => 2 ] );
		get_db( 'events' )->delete( [ 'status' => Event::COMPLETE ] );

		$this->events_page( 'process_purge', [ 'status' => Event::FAILED ] );

		$report = $this->report();

		$this->assertSame( [ 7, 0, 5 ], [ $report['sent'], $report['failed'], $report['opened'] ] );
	}

	/**
	 * Cancelling a retry must not bring the old number back either
	 */
	public function test_retried_emails_arent_counted_as_failed_anymore() {

		$this->report();
		$this->events_page( 'process_uncancel', [ 'status' => Event::FAILED ] );

		$this->assertSame( 0, $this->report()['failed'] );

		$this->events_page( 'process_cancel', [ 'status' => Event::WAITING ] );

		$this->assertSame( 0, $this->report()['failed'] );
		$this->assertSame( 3, $this->report()['sent'] );
	}

	public function test_one_email_that_is_retried_isnt_counted_as_failed_anymore() {

		$failed = get_db( 'events' )->query( [ 'status' => Event::FAILED ] );

		$this->report();
		$this->events_page( 'process_execute_again', [ 'status' => Event::FAILED, 'event' => [ $failed[0]->ID ] ] );

		$this->assertSame( 1, $this->report()['failed'] );
	}

	/**
	 * So the history isn't looked at every time the broadcast is shown
	 */
	public function test_a_kept_count_is_saved_in_the_current_format() {

		get_db( 'events' )->truncate();
		$this->broadcast->update_meta( 'cached_report_data', [ 'id' => $this->broadcast->get_id(), 'waiting' => 0, 'sent' => 7, 'opened' => 5, 'clicked' => 0, 'unsubscribed' => 0 ] );
		$this->report();

		$cached = ( new Broadcast( $this->broadcast->get_id() ) )->get_meta( 'cached_report_data' );

		$this->assertSame( Broadcast::REPORT_VERSION, $cached['version'] );
		$this->assertSame( 7, $cached['sent'] );
	}

	public function test_paused_events_dont_keep_the_final_count_from_being_kept() {

		$this->add_events( 'event_queue', Event::PAUSED, 1 );
		$this->report();

		$this->assertNotEmpty( ( new Broadcast( $this->broadcast->get_id() ) )->get_meta( 'cached_report_data' ) );
	}

	public function test_agents_see_how_many_failed() {

		$stats = Broadcast_Schema::transform( new Broadcast( $this->broadcast->get_id() ), [ 'stats' ] )['stats'];

		$this->assertSame( 3, $stats['sent'] );
		$this->assertSame( 2, $stats['failed'] );
	}

	public function test_flow_email_reports_only_count_sent_emails() {

		foreach ( [ Event::COMPLETE, Event::COMPLETE, Event::FAILED, Event::SKIPPED ] as $status ) {
			get_db( 'events' )->add( [
				'time'       => time() - HOUR_IN_SECONDS,
				'contact_id' => $this->contacts[ Event::COMPLETE ],
				'funnel_id'  => 5,
				'step_id'    => 6,
				'email_id'   => $this->email->get_id(),
				'event_type' => Event::FUNNEL,
				'status'     => $status,
			] );
		}

		$report = new class( $this->email->get_id() ) {

			use Groundhogg\Reporting\New_Reports\Traits\Funnel_Email_Stats;

			public $start;
			public $end;
			protected $email_id;

			public function __construct( $email_id ) {
				$this->email_id = $email_id;
				$this->start    = time() - DAY_IN_SECONDS;
				$this->end      = time();
			}

			protected function get_funnel_id() {
				return 5;
			}

			protected function get_step_id() {
				return 6;
			}

			protected function get_email_ids() {
				return [ $this->email_id ];
			}
		};

		$this->assertEquals( 2, $report->get_funnel_email_stats()['sent'] );
	}
}
