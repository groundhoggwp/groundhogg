<?php

use Groundhogg\Classes\Activity;
use Groundhogg\Classes\Message;
use Groundhogg\Email;
use Groundhogg\Email_Log_Item;
use Groundhogg\Email_Logger;
use Groundhogg\Event;
use Groundhogg\Tracking;
use function Groundhogg\base64url_encode;
use function Groundhogg\compute_signature;
use function Groundhogg\get_db;
use function Groundhogg\managed_page_url;

/**
 * Reading a sent email in the admin isn't an open
 *
 * The email log keeps the email as it was sent, tracking image included, and the admin shows it in a frame. That loaded
 * the image, so looking at the log of an email that was never delivered said the contact had opened it.
 *
 * @see Tracking::remove_open_tracking_images()
 * @see Email_Log_Item::get_as_array()
 * @see Message::get_as_array()
 */
class Preview_Open_Tracking_Tests extends GH_UnitTestCase {

	const LOGO = '<img src="https://cdn.example/logo.png" width="100">';

	protected $contact;
	protected $event;
	protected $email;

	public function setUp(): void {
		parent::setUp();

		update_option( 'gh_log_emails', [ 'on' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->contact = $this->factory()->contacts->create_and_get();

		$this->email = new Email();
		$this->email->create( [
			'title'   => 'Hello',
			'subject' => 'Hello',
			'content' => '<html><body><p>Hi</p>' . self::LOGO . '</body></html>',
			'status'  => 'ready',
		] );
		$this->email->update_meta( 'type', 'html' );

		$this->event = new Event( get_db( 'events' )->add( [
			'queued_id'  => wp_rand( 100000, 900000 ),
			'time'       => time(),
			'contact_id' => $this->contact->get_id(),
			'email_id'   => $this->email->get_id(),
			'event_type' => Event::EMAIL_NOTIFICATION,
			'step_id'    => $this->email->get_id(),
			'funnel_id'  => 0,
			'status'     => Event::COMPLETE,
		] ) );
	}

	public function tearDown(): void {
		delete_option( 'gh_log_emails' );
		wp_set_current_user( 0 );
		Email_Logger::clear();

		foreach ( [ 'pagename', 'subpage', 'tracking_via', 'tracking_action', 'tracking_payload', 'contact_id', 'event_id' ] as $var ) {
			set_query_var( $var, '' );
		}

		parent::tearDown();
	}

	/**
	 * The email as the contact gets it
	 */
	protected function build( $legacy = false ) {
		$email = new Email( $this->email->get_id() );
		$email->set_contact( $this->contact );
		$email->set_event( $this->event );
		$email->use_legacy_tracking_links( $legacy );

		return $email->build();
	}

	protected function pixel( $legacy = false ) {
		$this->email->set_contact( $this->contact );
		$this->email->set_event( $this->event );
		$this->email->use_legacy_tracking_links( $legacy );

		return $this->email->get_open_tracking_src();
	}

	/**
	 * Send it through the logger
	 *
	 * @return int the ID of the log
	 */
	protected function log( $content ) {
		Email_Logger::clear();
		wp_mail( $this->contact->get_email(), 'Hello', $content, [ 'Content-Type: text/html' ] );

		return Email_Logger::get_last_log_id();
	}

	public function formats() {
		return [ 'signed' => [ false ], 'legacy' => [ true ] ];
	}

	/**
	 * @dataProvider formats
	 */
	public function test_the_log_of_an_email_is_read_without_its_tracking_image( $legacy ) {

		$content = $this->build( $legacy );
		$pixel   = $this->pixel( $legacy );

		$this->assertStringContainsString( $pixel, $content, 'the email that is sent has the image' );

		$log_id = $this->log( $content );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/gh/v4/email_log/' . $log_id ) );
		$this->assertSame( 200, $response->get_status() );

		$item = json_decode( wp_json_encode( $response->get_data() ), true )['item'];

		$this->assertStringNotContainsString( $pixel, $item['data']['content'] );
		$this->assertStringNotContainsString( '/o/', $item['data']['content'] );
		$this->assertStringContainsString( self::LOGO, $item['data']['content'], 'other images are left alone' );
	}

	/**
	 * What's stored doesn't change, because retrying a failed email sends what's in the log
	 */
	public function test_a_retried_email_still_has_its_tracking_image() {

		$pixel = $this->pixel();
		$log   = new Email_Log_Item( $this->log( $this->build() ) );

		// reading it first must not change what's sent
		$log->get_as_array();

		reset_phpmailer_instance();
		$log->retry();

		$this->assertStringContainsString( $pixel, tests_retrieve_phpmailer_instance()->Body );
		$this->assertStringContainsString( $pixel, get_db( 'email_log' )->get( $log->get_id() )->content );
	}

	/**
	 * A reply can quote the email it's to, with the tracking image in it
	 */
	public function test_a_message_is_read_without_the_tracking_image_it_quotes() {

		$message = new Message();
		$message->create( [
			'object_type'  => 'contact',
			'object_id'    => $this->contact->get_id(),
			'direction'    => 'inbound',
			'from_address' => $this->contact->get_email(),
			'to_address'   => 'me@example.com',
			'subject'      => 'Re: Hello',
			'content'      => '<p>Thanks!</p><blockquote>' . $this->build() . '</blockquote>',
			'date_created' => gmdate( 'Y-m-d H:i:s' ),
		] );

		$this->assertStringContainsString( $this->pixel(), $message->content );

		$content = $message->get_as_array()['data']['content'];

		$this->assertStringNotContainsString( $this->pixel(), $content );
		$this->assertStringContainsString( '<p>Thanks!</p>', $content );
		$this->assertStringContainsString( self::LOGO, $content );
	}

	public function open_urls() {

		$payload = 'o|1a|2b';
		$signed  = base64url_encode( $payload ) . '.' . base64url_encode( compute_signature( $payload, 16 ) );

		return [
			'signed'                  => [ managed_page_url( 'o/' . $signed ), true ],
			'signed, no last slash'   => [ rtrim( managed_page_url( 'o/' . $signed ), '/' ), true ],
			'legacy'                  => [ managed_page_url( 'o/1a/2b' ), true ],
			'before the short links'  => [ managed_page_url( 'tracking/email/open/u/1a/e/2b/i/3c/' ), true ],
			'the site has moved'      => [ 'http://old.example/sub/gh/o/' . $signed . '/', true ],
			'through an image proxy'  => [ 'https://proxy.example/abc=s0-d#' . managed_page_url( 'o/' . $signed ), true ],
			'an image'                => [ 'https://cdn.example/logo.png', false ],
			'an image in a o folder'  => [ 'https://cdn.example/o/logo.png', false ],
			'an image on Firebase'    => [ 'https://firebasestorage.googleapis.com/v0/b/app/o/logo.png?alt=media', false ],
			'a click'                 => [ managed_page_url( 'c/' . $signed ), false ],
			'nothing'                 => [ '', false ],
		];
	}

	/**
	 * @dataProvider open_urls
	 */
	public function test_which_images_track_opens( $url, $is_tracking ) {

		$html = sprintf( '<p>Hi</p><img width="0" src="%s" alt="">', esc_url( $url ) );

		$this->assertSame( $is_tracking, Tracking::is_open_tracking_url( $url ) );
		$this->assertSame( $is_tracking ? '<p>Hi</p><img width="0"  alt="">' : $html, Tracking::remove_open_tracking_images( $html ) );
	}

	/**
	 * When the contact opens it, that's still an open
	 *
	 * @dataProvider formats
	 */
	public function test_opens_by_the_contact_are_still_recorded( $legacy ) {

		$this->assertTrue( Tracking::is_open_tracking_url( $this->pixel( $legacy ) ) );

		$tracking = new class extends Tracking {
			// No hooks
			public function __construct() {
			}

			public function invalid_link_screen() {
				throw new RuntimeException( 'invalid' );
			}

			protected function output_tracking_image() {
				throw new RuntimeException( 'image' );
			}
		};

		$path = array_values( array_filter( explode( '/', explode( '/o/', $this->pixel( $legacy ) )[1] ) ) );

		$vars = $legacy
			? [ 'contact_id' => hexdec( $path[0] ), 'event_id' => hexdec( $path[1] ) ]
			: [ 'tracking_payload' => $path[0] ];

		$vars += [ 'pagename' => \Groundhogg\get_managed_page_name(), 'subpage' => 'tracking', 'tracking_via' => 'email', 'tracking_action' => 'open' ];

		foreach ( $vars as $key => $value ) {
			set_query_var( $key, $value );
		}

		try {
			$tracking->template_redirect();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'image', $e->getMessage() );
		}

		$this->assertCount( 1, get_db( 'activity' )->query( [
			'activity_type' => Activity::EMAIL_OPENED,
			'contact_id'    => $this->contact->get_id(),
			'event_id'      => $this->event->get_id(),
		] ) );
	}
}
