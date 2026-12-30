<?php

use Groundhogg\Admin\Funnels\Simulator;
use Groundhogg\Contact;
use Groundhogg\Email;
use Groundhogg\Event;
use Groundhogg\Queue\Event_Queue;
use Groundhogg\Funnel;
use Groundhogg\Preferences;
use Groundhogg\Replacements;
use Groundhogg\Submission;
use function Groundhogg\do_replacements;
use function Groundhogg\event_queue;
use function Groundhogg\get_contactdata;
use function Groundhogg\get_event_arg;
use function Groundhogg\is_sending;
use function Groundhogg\redact;
use function Groundhogg\redactor;
use function Groundhogg\replacements;
use function Groundhogg\the_email;
use function Groundhogg\the_funnel;

/**
 * Several emails for the same contact can be rendered in one process, so the value of a merge tag that depends on the
 * current email or event can't be reused for the next one.
 *
 * @see Replacements::do_replacement()
 * @see Replacements::get_event_scope()
 */
class Replacements_Event_Cache_Tests extends GH_UnitTestCase {

	/**
	 * @var Contact
	 */
	protected $contact;

	public function setUp(): void {
		parent::setUp();

		update_option( 'gh_disable_click_tracking', [ 'on' ] );
		update_option( 'gh_disable_open_tracking', [ 'on' ] );

		$this->contact = get_contactdata( self::factory()->contacts->create( [
			'first_name'   => 'Casey',
			'email'        => 'event-cache-' . uniqid() . '@example.com',
			'optin_status' => Preferences::CONFIRMED,
		] ) );
	}

	public function tearDown(): void {
		$this->stop_event();
		$this->set_simulator( false, [] );
		is_sending( false );
		parent::tearDown();
	}

	protected function create_email( string $content, array $replacements = [] ): Email {

		$email = new Email();
		$email->create( [
			'title'   => 'Course email',
			'subject' => 'Course email',
			'content' => $content,
			'status'  => 'ready',
		] );
		$email->update_meta( 'type', 'html' );
		$email->update_meta( 'message_type', 'transactional' );
		$email->update_meta( 'replacements', $replacements );

		return $email;
	}

	protected function create_event( array $args = [] ): Event {

		$event = self::factory()->event_queue->create_and_get( [ 'contact_id' => $this->contact->get_id() ] );

		if ( $args ) {
			$event->set_args( $args );
		}

		return $event;
	}

	/**
	 * What the event queue does before it runs an event
	 */
	protected function start_event( Event $event ) {
		$this->set_queue( true, $event );
		redactor( true );
	}

	protected function stop_event() {
		$this->set_queue( false, null );
	}

	protected function set_queue( bool $processing, $event ) {

		$is_processing = new ReflectionProperty( Event_Queue::class, 'is_processing' );
		$is_processing->setAccessible( true );
		$is_processing->setValue( null, $processing );

		$current_event = new ReflectionProperty( Event_Queue::class, 'current_event' );
		$current_event->setAccessible( true );
		$current_event->setValue( event_queue(), $event );
	}

	protected function set_simulator( bool $simulating, array $args ) {
		foreach ( [ 'is_simulating' => $simulating, 'event_args' => $args ] as $name => $value ) {
			$property = new ReflectionProperty( Simulator::class, $name );
			$property->setAccessible( true );
			$property->setValue( null, $value );
		}
	}

	/**
	 * Send an email for real, and get the HTML that was sent
	 */
	protected function send( Email $email, Event $event ): string {

		$sent    = '';
		$capture = function ( $email, $to, $subject, $content ) use ( &$sent ) {
			$sent = $content;
		};

		add_action( 'groundhogg/email/before_send', $capture, 10, 4 );
		$this->start_event( $event );

		$result = $email->send( $this->contact, $event );

		$this->stop_event();
		remove_action( 'groundhogg/email/before_send', $capture );

		$this->assertTrue( $result );

		return $sent;
	}

	/**
	 * Count how many times the value of a merge tag is worked out, rather than coming from the cache
	 */
	protected function count_renders( string $code, int &$count ) {
		add_filter( "groundhogg/replacements/$code", function ( $value ) use ( &$count ) {
			$count ++;

			return $value;
		} );
	}

	public function test_view_in_browser_url_is_for_the_email_being_sent() {

		$first_event  = $this->create_event();
		$second_event = $this->create_event();

		$first  = $this->send( $this->create_email( '<p>Day 03 {view_in_browser_url}</p>' ), $first_event );
		$second = $this->send( $this->create_email( '<p>Day 04 {view_in_browser_url}</p>' ), $second_event );

		$this->assertStringContainsString( sprintf( 'archive/%s', dechex( $first_event->get_id() ) ), $first );
		$this->assertStringContainsString( sprintf( 'archive/%s', dechex( $second_event->get_id() ) ), $second );
		$this->assertStringNotContainsString( sprintf( 'archive/%s', dechex( $first_event->get_id() ) ), $second );
	}

	/**
	 * The same email can be sent to a contact more than once, like when it's resent
	 */
	public function test_view_in_browser_url_is_for_the_event_when_the_same_email_is_sent_again() {

		$email        = $this->create_email( '<p>{view_in_browser_url}</p>' );
		$first_event  = $this->create_event();
		$second_event = $this->create_event();

		$this->send( $email, $first_event );
		$second = $this->send( $email, $second_event );

		$this->assertStringContainsString( sprintf( 'archive/%s', dechex( $second_event->get_id() ) ), $second );
	}

	public function event_url_codes() {
		return [
			[ 'unsubscribe_url' ],
			[ 'unsubscribe_link' ],
			[ 'confirmation_url' ],
			[ 'confirmation_link_raw' ],
			[ 'confirmation_link' ],
		];
	}

	/**
	 * These have the event in the "ge" param, which is what an unsubscribe or a confirmation is attributed to
	 *
	 * @dataProvider event_url_codes
	 */
	public function test_compliance_links_are_for_the_event_being_sent( string $code ) {

		$first_event  = $this->create_event();
		$second_event = $this->create_event();

		$first  = $this->send( $this->create_email( "<p>{{$code}}</p>" ), $first_event );
		$second = $this->send( $this->create_email( "<p>{{$code}}</p>" ), $second_event );

		$this->assertMatchesRegularExpression( sprintf( '/ge=%s\b/', dechex( $first_event->get_id() ) ), $first );
		$this->assertMatchesRegularExpression( sprintf( '/ge=%s\b/', dechex( $second_event->get_id() ) ), $second );
	}

	public function test_this_email_is_the_email_being_sent() {

		$first  = $this->create_email( '<p>{this_email.lesson}</p>', [ 'lesson' => 'Lesson three' ] );
		$second = $this->create_email( '<p>{this_email.lesson}</p>', [ 'lesson' => 'Lesson four' ] );

		$this->assertStringContainsString( 'Lesson three', $this->send( $first, $this->create_event() ) );
		$this->assertStringContainsString( 'Lesson four', $this->send( $second, $this->create_event() ) );
	}

	public function test_this_flow_is_the_current_flow() {

		$render = function ( string $value ) {
			$flow = new Funnel();
			$flow->create( [ 'title' => $value, 'status' => 'inactive' ] );
			$flow->update_meta( 'replacements', [ 'course' => $value ] );
			the_funnel( $flow );

			return do_replacements( '{this_flow.course}', $this->contact );
		};

		$this->assertSame( 'Course A', $render( 'Course A' ) );
		$this->assertSame( 'Course B', $render( 'Course B' ) );
	}

	protected function create_submission( string $answer ): int {
		$submission = new Submission();
		$submission->create( [ 'contact_id' => $this->contact->get_id(), 'type' => 'other' ] );
		$submission->add_posted_data( [ 'favourite_colour' => $answer ] );

		return $submission->get_id();
	}

	public function test_form_submission_is_the_one_of_the_current_event() {

		$first_event  = $this->create_event( [ 'submission_id' => $this->create_submission( 'Teal' ) ] );
		$second_event = $this->create_event( [ 'submission_id' => $this->create_submission( 'Orange' ) ] );

		$this->start_event( $first_event );
		$this->assertStringContainsString( 'Teal', do_replacements( '{form_submission}', $this->contact ) );

		$this->start_event( $second_event );
		$second = do_replacements( '{form_submission}', $this->contact );
		$this->assertStringContainsString( 'Orange', $second );
		$this->assertStringNotContainsString( 'Teal', $second );
	}

	/**
	 * Add-ons read the event's args the same way, and core can't know which of their merge tags do
	 */
	public function test_a_merge_tag_from_an_add_on_can_use_the_current_event() {

		replacements()->add( 'test_gh_event_arg', fn() => (string) get_event_arg( 'company', 'none' ) );

		$event = $this->create_event( [ 'company' => 'Acme' ] );

		$this->start_event( $event );
		$this->assertSame( 'Acme', do_replacements( '{test_gh_event_arg}', $this->contact ) );

		// args can be added while the event runs
		$event->set_args( [ 'company' => 'Initech' ] );
		$this->assertSame( 'Initech', do_replacements( '{test_gh_event_arg}', $this->contact ) );

		$this->start_event( $this->create_event( [ 'company' => 'Globex' ] ) );
		$this->assertSame( 'Globex', do_replacements( '{test_gh_event_arg}', $this->contact ) );
	}

	public function test_the_event_args_of_a_simulation_are_used() {

		replacements()->add( 'test_gh_event_arg', fn() => (string) get_event_arg( 'company', 'none' ) );

		$this->set_simulator( true, [ 'company' => 'Acme' ] );
		$this->assertSame( 'Acme', do_replacements( '{test_gh_event_arg}', $this->contact ) );

		$this->set_simulator( true, [ 'company' => 'Globex' ] );
		$this->assertSame( 'Globex', do_replacements( '{test_gh_event_arg}', $this->contact ) );
	}

	/**
	 * A signature or post content is expanded before it's cached, with the merge tags that are in it
	 */
	public function test_an_event_merge_tag_inside_of_a_nested_one() {

		$user_id = self::factory()->user->create( [ 'role' => 'sales_rep' ] );
		update_user_meta( $user_id, 'signature', 'Bye! {view_in_browser_url}' );
		$this->contact->update( [ 'owner_id' => $user_id ] );

		$first_event  = $this->create_event();
		$second_event = $this->create_event();

		$first  = $this->send( $this->create_email( '{owner_signature}' ), $first_event );
		$second = $this->send( $this->create_email( '{owner_signature}' ), $second_event );

		$this->assertStringContainsString( sprintf( 'archive/%s', dechex( $first_event->get_id() ) ), $first );
		$this->assertStringContainsString( sprintf( 'archive/%s', dechex( $second_event->get_id() ) ), $second );
	}

	/**
	 * The redactor starts over for every event, so the text has to be added to it again
	 */
	public function test_text_is_redacted_for_every_event() {

		foreach ( [ $this->create_event(), $this->create_event() ] as $event ) {
			$this->start_event( $event );
			do_replacements( '{redact.sesame}', $this->contact );
			$this->assertStringNotContainsString( 'sesame', redact( 'open sesame' ) );
		}
	}

	/**
	 * The link only has a sign in key while sending, a preview before it must not take it away
	 */
	public function test_auto_login_url_of_a_preview_is_not_used_when_sending() {

		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->contact = get_contactdata( $user_id, true );
		$this->contact->update( [ 'optin_status' => Preferences::CONFIRMED ] );

		$email = $this->create_email( '<p>{auto_login_url}</p>' );
		$email->set_contact( $this->contact );
		the_email( $email );

		$this->assertStringNotContainsString( 'pk=', $email->build() );
		$this->assertStringContainsString( 'pk=', $this->send( $email, $this->create_event() ) );
	}

	/**
	 * What only depends on the contact is still only worked out once for all of their emails
	 */
	public function test_contact_merge_tags_are_cached_for_all_events() {

		$renders = 0;
		$this->count_renders( 'first_name', $renders );
		$this->count_renders( 'full_name', $renders );

		$email = $this->create_email( '<p>{first_name} {full_name}</p>' );

		foreach ( [ $this->create_event(), $this->create_event(), $this->create_event() ] as $event ) {
			$this->assertStringContainsString( 'Casey', $this->send( $email, $event ) );
		}

		// each of the 2 merge tags once for the HTML, and once for the plain text version
		$this->assertSame( 4, $renders );
	}

	public function test_event_merge_tags_are_cached_for_the_same_event() {

		$renders = 0;
		$this->count_renders( 'view_in_browser_url', $renders );

		$this->send( $this->create_email( '<p>{view_in_browser_url} {view_in_browser_url}</p>' ), $this->create_event() );

		// once for the HTML, and once for the plain text version
		$this->assertSame( 2, $renders );
	}

	/**
	 * A visitor who isn't verified never gets what was cached for the contact's email, or the other way around
	 */
	public function test_verified_and_unverified_are_separate() {

		$render = function ( bool $unverified, string $content ) {

			foreach ( [
				'contact_id'                 => $this->contact->get_id(),
				'current_contact'            => $this->contact,
				'unverified_ambient_context' => $unverified,
			] as $name => $value ) {
				$property = new ReflectionProperty( Replacements::class, $name );
				$property->setAccessible( true );
				$property->setValue( replacements(), $value );
			}

			return replacements()->tackle_replacements( $content );
		};

		$email = $this->create_email( '' );
		$email->set_contact( $this->contact );
		$email->set_event( $this->create_event() );
		the_email( $email );

		$content = '{first_name::nobody} {view_in_browser_url::nothing}';

		$this->assertStringStartsWith( 'Casey http', $render( false, $content ) );
		$this->assertSame( 'nobody nothing', $render( true, $content ) );
		$this->assertStringStartsWith( 'Casey http', $render( false, $content ) );
	}
}
