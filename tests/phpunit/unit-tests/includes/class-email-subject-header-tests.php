<?php

use Groundhogg\Email;
use function Groundhogg\get_contactdata;
use function Groundhogg\is_sending;

/**
 * Merge tags return text that's safe to print in HTML, but the Subject header is plain text, so a
 * post title with an apostrophe or an ampersand showed up in the inbox as "&#8217;" and "&amp;".
 *
 * @see Email::get_subject_header()
 */
class Email_Subject_Header_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		is_sending( false );
	}

	public function tearDown(): void {
		is_sending( false );
		parent::tearDown();
	}

	protected function email( $subject ) {
		return new Email( [
			'subject' => $subject,
			'content' => '<p>Hello</p>',
			'status'  => 'ready',
		] );
	}

	protected function contact( array $args = [] ) {
		return get_contactdata( self::factory()->contacts->create( $args ) );
	}

	/**
	 * Send the email and return the subject PHPMailer was given
	 *
	 * @param Email $email
	 * @param       $contact
	 *
	 * @return string|null
	 */
	protected function sent_subject( Email $email, $contact ) {

		$subject = null;

		$capture = function ( $phpmailer ) use ( &$subject ) {
			$subject = $phpmailer->Subject;
		};

		add_action( 'phpmailer_init', $capture );

		$this->assertTrue( (bool) $email->send( $contact ) );

		remove_action( 'phpmailer_init', $capture );

		return $subject;
	}

	public function test_a_post_title_with_an_apostrophe_and_ampersand_is_sent_as_plain_text() {

		$post_id = self::factory()->post->create( [
			'post_status' => 'publish',
			'post_title'  => "Past President's Ball & Christmas Gala",
		] );

		$subject = $this->sent_subject( $this->email( 'Coming up: {post_title}' ), $this->contact() );

		$this->assertSame( 'Coming up: Past President’s Ball & Christmas Gala', $subject );

		wp_delete_post( $post_id, true );
	}

	public function test_a_contact_field_with_an_apostrophe_and_ampersand_is_sent_as_plain_text() {

		$contact = $this->contact( [ 'first_name' => "D'Arcy & Co" ] );

		$email = $this->email( 'Hi {first}' );
		$email->set_contact( $contact );

		$this->assertSame( "Hi D'Arcy & Co", $email->get_subject_header() );
	}

	public function test_the_merged_subject_line_stays_safe_to_print_in_html() {

		$post_id = self::factory()->post->create( [
			'post_status' => 'publish',
			'post_title'  => '&lt;img src=x onerror=alert(1)&gt;',
		] );

		$email = $this->email( '{post_title}' );
		$email->set_contact( $this->contact() );

		$this->assertStringNotContainsString( '<', $email->get_merged_subject_line() );

		wp_delete_post( $post_id, true );
	}

	public function test_an_encoded_line_break_does_not_reach_the_header() {

		$email = $this->email( 'One&#10;Bcc: someone@example.com' );
		$email->set_contact( $this->contact() );

		$this->assertSame( 'One Bcc: someone@example.com', $email->get_subject_header() );
	}
}
