<?php

use Groundhogg\Classes\Activity;
use Groundhogg\Email;
use Groundhogg\Event;
use Groundhogg\Plugin;
use Groundhogg\Reporting\New_Reports\Table_Contacts_By_Lead_Source;
use Groundhogg\Reporting\New_Reports\Table_Contacts_By_Source_Pages;
use Groundhogg\Reporting\New_Reports\Table_Email_Links_Clicked;
use function Groundhogg\base64url_encode;
use function Groundhogg\get_db;

/**
 * Covers the vulnerability reported in 4.14.4:
 *
 * A click tracking link with a wrong signature was accepted when its text was anywhere in the email, and a contact can
 * put text in the email through their first name. The link's URL was then printed as HTML in the broadcast report.
 */
class Tracking_Link_Forgery_Tests extends GH_UnitTestCase {

	const XSS = '<img src=x onerror=alert(document.domain)>';

	protected $contact;
	protected $event_id;

	public function setUp(): void {
		parent::setUp();

		$this->contact = $this->factory()->contacts->create_and_get();

		$email = new Email();
		$email->create( [
			'title'   => 'Hello',
			'subject' => 'Hello',
			'content' => '<p>Hi {first}, <a href="https://shop.example/sale?ref=1&amp;x=2">Shop</a></p>',
			'status'  => 'ready',
		] );

		$this->event_id = get_db( 'events' )->add( [
			'queued_id'  => wp_rand( 100000, 900000 ),
			'time'       => time(),
			'contact_id' => $this->contact->get_id(),
			'email_id'   => $email->get_id(),
			'event_type' => Event::EMAIL_NOTIFICATION,
			'step_id'    => $email->get_id(),
			'funnel_id'  => 0,
			'status'     => Event::COMPLETE,
		] );

		// Following a link ends the request, so stop it where it redirects
		add_filter( 'wp_redirect', [ $this, 'stop_redirect' ], 1 );
	}

	public function tearDown(): void {
		remove_filter( 'wp_redirect', [ $this, 'stop_redirect' ], 1 );

		foreach ( [ 'pagename', 'subpage','tracking_via', 'tracking_action', 'tracking_payload', 'contact_id', 'event_id', 'target_url' ] as $var ) {
			set_query_var( $var, '' );
		}

		parent::tearDown();
	}

	public function stop_redirect( $location ) {
		throw new RuntimeException( 'redirect:' . $location );
	}

	protected function queued_id() {
		return ( new Event( $this->event_id ) )->get_id( true );
	}

	protected function payload( $url ) {
		return implode( '|', [ $url, dechex( $this->contact->get_id() ), dechex( $this->queued_id() ) ] );
	}

	/**
	 * Open a tracking link
	 *
	 * @param array $vars
	 *
	 * @return string where it went, or empty if the link was refused
	 */
	protected function open_link( array $vars ) {

		$tracking = new class extends \Groundhogg\Tracking {
			// No hooks
			public function __construct() {
			}

			// Headers can't be sent in a test
			public function build_tracking_cookie() {
			}

			public function invalid_link_screen() {
				throw new RuntimeException( 'invalid' );
			}
		};

		// The link screen is called inside a try, so the refusal is thrown a second time from the catch
		$vars = array_merge( [ 'pagename' => \Groundhogg\get_managed_page_name(), 'subpage' => 'tracking','tracking_via' => 'email', 'tracking_action' => 'click' ], $vars );

		foreach ( $vars as $key => $value ) {
			set_query_var( $key, $value );
		}

		try {
			$tracking->template_redirect();
		} catch ( RuntimeException $e ) {
			return $e->getMessage() === 'invalid' ? '' : substr( $e->getMessage(), strlen( 'redirect:' ) );
		}

		$this->fail( 'The link was neither followed nor refused.' );
	}

	protected function clicks() {
		return get_db( 'activity' )->query( [
			'activity_type' => Activity::EMAIL_CLICKED,
			'contact_id'    => $this->contact->get_id(),
		] );
	}

	/**
	 * The report's attack
	 */
	public function test_a_link_in_the_first_name_is_refused() {

		$encoded = base64url_encode( $this->payload( self::XSS ) );
		$this->contact->update( [ 'first_name' => $encoded ] );

		$this->assertSame( '', $this->open_link( [ 'tracking_payload' => $encoded . '.AAAA' ] ) );
		$this->assertCount( 0, $this->clicks() );
	}

	/**
	 * A URL in the name becomes a real link in the email, that must not vouch for the link in it
	 */
	public function test_a_whole_tracking_link_in_the_first_name_is_refused() {

		$encoded = base64url_encode( $this->payload( self::XSS ) );
		$this->contact->update( [ 'first_name' => \Groundhogg\managed_page_url( 'c/' . $encoded . '.AAAA' ) ] );

		$this->assertSame( '', $this->open_link( [ 'tracking_payload' => $encoded . '.AAAA' ] ) );
		$this->assertCount( 0, $this->clicks() );
	}

	/**
	 * The older format has the same check
	 */
	public function test_a_legacy_link_in_the_first_name_is_refused() {

		$this->contact->update( [
			// the x/ is because the first letter of each word in a name is capitalized
			'first_name' => sprintf( 'x/c/%s/%s/%s',
				dechex( $this->contact->get_id() ),
				dechex( $this->queued_id() ),
				base64url_encode( self::XSS )
			),
		] );

		$this->assertSame( '', $this->open_link( [
			'contact_id' => $this->contact->get_id(),
			'event_id'   => $this->queued_id(),
			'target_url' => self::XSS,
		] ) );
		$this->assertCount( 0, $this->clicks() );
	}

	/**
	 * Links in emails that were sent before the site's secret changed have to keep working
	 */
	public function test_real_links_still_work_without_a_valid_signature() {

		$url = 'https://shop.example/sale?ref=1&x=2';

		$this->assertSame( $url, $this->open_link( [
			'tracking_payload' => base64url_encode( $this->payload( $url ) ) . '.AAAA',
		] ) );

		$clicks = $this->clicks();
		$this->assertCount( 1, $clicks );
		$this->assertSame( $url, $clicks[0]->referer );
	}

	public function test_real_legacy_links_still_work() {

		$url = 'https://shop.example/sale?ref=1&x=2';

		$this->assertSame( $url, $this->open_link( [
			'contact_id' => $this->contact->get_id(),
			'event_id'   => $this->queued_id(),
			'target_url' => $url,
		] ) );
		$this->assertCount( 1, $this->clicks() );
	}

	/**
	 * The open pixel goes through the same check as the links
	 */
	public function test_the_open_pixel_is_still_recognized() {

		$email = ( new Event( $this->event_id ) )->get_email();
		$email->set_contact( $this->contact );
		$email->set_event( new Event( $this->event_id ) );
		$email->build();

		$this->assertTrue( $email->has_tracking_payload( $this->payload( 'o' ) ) );
		$this->assertFalse( $email->has_tracking_payload( $this->payload( 'https://evil.example' ) ) );
	}

	/**
	 * Even a link that's accepted can't store HTML
	 */
	public function test_the_stored_url_is_clean() {

		$payload = $this->payload( self::XSS );

		$this->open_link( [
			'tracking_payload' => base64url_encode( $payload ) . '.' . base64url_encode( \Groundhogg\compute_signature( $payload, 16 ) ),
		] );

		$clicks = $this->clicks();
		$this->assertCount( 1, $clicks );
		$this->assertStringNotContainsString( '<', $clicks[0]->referer );
		$this->assertSame( \Groundhogg\generate_referer_hash( $clicks[0]->referer ), $clicks[0]->referer_hash );
	}

	protected function table_html( $report ) {
		$method = new ReflectionMethod( $report, 'get_table_data' );
		$method->setAccessible( true );

		return implode( '', array_map( function ( $row ) {
			return $row['label'] ?? $row[0];
		}, $method->invoke( $report ) ) );
	}

	/**
	 * URLs that were stored before the fix are in the reports too
	 */
	public function test_the_link_report_escapes_stored_urls() {

		get_db( 'activity' )->add( [
			'activity_type' => Activity::EMAIL_CLICKED,
			'contact_id'    => $this->contact->get_id(),
			'timestamp'     => time(),
			'referer'       => self::XSS,
		] );

		$html = $this->table_html( new Table_Email_Links_Clicked( time() - DAY_IN_SECONDS, time() + DAY_IN_SECONDS ) );

		$this->assertStringContainsString( 'onerror', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function source_reports() {
		return [
			[ Table_Contacts_By_Lead_Source::class, 'lead_source' ],
			[ Table_Contacts_By_Source_Pages::class, 'source_page' ],
		];
	}

	/**
	 * @dataProvider source_reports
	 */
	public function test_the_source_reports_escape_stored_urls( $report, $meta_key ) {

		get_db( 'contactmeta' )->add_meta( $this->contact->get_id(), $meta_key, self::XSS );

		$html = $this->table_html( new $report( time() - 2 * DAY_IN_SECONDS, time() + 2 * DAY_IN_SECONDS ) );

		$this->assertStringContainsString( 'onerror', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}
}
