<?php

use Groundhogg\Email;
use function Groundhogg\get_contactdata;
use function Groundhogg\is_sending;

/**
 * Some clients take the inbox preview from the plain text part, for example when a sending service
 * (SMTP2GO's API) rebuilds the MIME tree around the HTML. The plain text is Markdown and the
 * preheader only lived in the HTML, so the preview showed the Markdown of the logo image instead.
 *
 * @see Email::get_merged_alt_body()
 */
class Email_Plain_Text_Pre_Header_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		is_sending( false );
	}

	public function tearDown(): void {
		remove_all_filters( 'groundhogg/email/plain_text_pre_header' );
		remove_all_filters( 'groundhogg/email/readable_plain_text' );
		is_sending( false );
		parent::tearDown();
	}

	protected function email( $pre_header, $content = '<p>Hello there</p>' ) {
		return new Email( [
			'subject'    => 'Last-minute availability',
			'pre_header' => $pre_header,
			'content'    => $content,
			'status'     => 'ready',
		] );
	}

	protected function contact( array $args = [] ) {
		return get_contactdata( self::factory()->contacts->create( $args ) );
	}

	/**
	 * Send the email and return the plain text PHPMailer was given
	 */
	protected function sent_alt_body( Email $email, $contact ) {

		$alt_body = null;

		$capture = function ( $phpmailer ) use ( &$alt_body ) {
			$alt_body = $phpmailer->AltBody;
		};

		// after Email::set_plaintext_body(), which is at the default priority
		add_action( 'phpmailer_init', $capture, 99 );

		$this->assertTrue( (bool) $email->send( $contact ) );

		remove_action( 'phpmailer_init', $capture, 99 );

		return $alt_body;
	}

	public function test_the_plain_text_starts_with_the_pre_header() {

		$alt_body = $this->sent_alt_body(
			$this->email( 'Take Time to Reconnect this Friday!', '<p><img src="https://example.com/logo.png" alt="Logo"></p><p>Hello there</p>' ),
			$this->contact()
		);

		$this->assertStringStartsWith( "Take Time to Reconnect this Friday!\n\n", $alt_body );
		$this->assertStringContainsString( 'Hello there', $alt_body );
	}

	public function test_merge_tags_in_the_pre_header_are_merged_and_sent_as_plain_text() {

		$alt_body = $this->sent_alt_body( $this->email( 'Hi {first}, a spot opened up' ), $this->contact( [ 'first_name' => "D'Arcy & Co" ] ) );

		$this->assertStringStartsWith( "Hi D'Arcy & Co, a spot opened up\n\n", $alt_body );
	}

	public function test_no_pre_header_leaves_the_plain_text_as_it_was() {

		$alt_body = $this->sent_alt_body( $this->email( '' ), $this->contact() );

		$this->assertStringStartsWith( 'Hello there', ltrim( $alt_body ) );
	}

	public function test_the_pre_header_is_not_repeated_when_the_content_already_starts_with_it() {

		$alt_body = $this->sent_alt_body( $this->email( 'Hello there', '<p>Hello there</p><p>More</p>' ), $this->contact() );

		$this->assertSame( 1, substr_count( $alt_body, 'Hello there' ) );
	}

	public function test_the_markdown_plain_text_is_sent_as_readable_text() {

		$email = $this->email( 'Spots opened up' );
		$email->plain_text = "[![Acme Logo](https://example.com/logo.png)](https://example.com/)\n\n### __Massages &amp; Facials__\n\n[BOOK NOW](https://example.com/book/)";

		$alt_body = $this->sent_alt_body( $email, $this->contact() );

		$this->assertSame( "Spots opened up\n\nMassages & Facials\n\nBOOK NOW (https://example.com/book/)", $alt_body );
	}

	public function test_links_in_an_html_email_keep_their_urls() {

		$alt_body = $this->sent_alt_body(
			$this->email( '', '<table><tr><td><p>Book <a href="https://example.com/book/" style="color:red">your <b>spot</b></a> today.<br>Or call us.</p><a href="https://example.com/"><img src="https://example.com/logo.png" alt=""></a></td></tr></table>' ),
			$this->contact()
		);

		$this->assertSame( "Book your spot (https://example.com/book/) today.\nOr call us.", $alt_body );
	}

	public function test_a_filter_can_keep_the_markdown() {

		add_filter( 'groundhogg/email/readable_plain_text', '__return_false' );

		$email = $this->email( '' );
		$email->plain_text = '[BOOK NOW](https://example.com/book/)';

		$this->assertSame( '[BOOK NOW](https://example.com/book/)', trim( $this->sent_alt_body( $email, $this->contact() ) ) );
	}

	public function test_a_filter_can_leave_the_pre_header_out() {

		add_filter( 'groundhogg/email/plain_text_pre_header', '__return_false' );

		$alt_body = $this->sent_alt_body( $this->email( 'Take Time to Reconnect' ), $this->contact() );

		$this->assertStringNotContainsString( 'Take Time to Reconnect', $alt_body );
	}
}
