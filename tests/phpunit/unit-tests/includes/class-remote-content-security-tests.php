<?php

use Groundhogg\Admin\Welcome\Welcome_Page;
use Groundhogg\Extension_Upgrader;
use Groundhogg\Library_Email;
use function Groundhogg\files;
use function Groundhogg\notices;
use function Groundhogg\remote_post_json;

/**
 * Set by Remote_Content_Wakeup_Probe when PHP builds one, so a test can tell an object was injected
 */
class Remote_Content_Wakeup_Probe {
	public static $woken = false;

	public function __wakeup() {
		self::$woken = true;
	}
}

/**
 * What groundhogg.io and its CDN send back is treated as untrusted, so a compromised groundhogg.io can't put a script
 * into wp-admin or objects into PHP. Every remote answer here is faked with pre_http_request.
 */
class Remote_Content_Security_Tests extends GH_UnitTestCase {

	/**
	 * @var callable|null answers any remote request
	 */
	protected $answer;

	public function set_up() {
		parent::set_up();

		$this->answer = null;
		add_filter( 'pre_http_request', [ $this, 'fake_remote' ], 10, 3 );

		// remote_post_json() caches responses as files, don't let one test answer for another
		foreach ( glob( files()->get_uploads_dir( 'requests' ) . '/*.json' ) ?: [] as $file ) {
			wp_delete_file( $file );
		}

		Remote_Content_Wakeup_Probe::$woken = false;
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', [ $this, 'fake_remote' ], 10 );
		parent::tear_down();
	}

	public function fake_remote( $pre, $args, $url ) {

		if ( ! $this->answer ) {
			return $pre;
		}

		return [
			'headers'  => [],
			'body'     => wp_json_encode( call_user_func( $this->answer, $url ) ),
			'response' => [ 'code' => 200, 'message' => '' ],
			'cookies'  => [],
		];
	}

	public function test_news_items_are_plain_text_with_links_to_groundhogg_io_only() {

		$items = Welcome_Page::news_items( [
			[
				'link'            => 'https://groundhogg.io/what-s-new/',
				'title'           => [ 'rendered' => 'What&#8217;s new <img src=x onerror=alert(1)>' ],
				'excerpt'         => [ 'rendered' => '<p>Read <script>alert(2)</script>this</p>' ],
				'yoast_head_json' => [ 'og_image' => [ [ 'url' => 'https://groundhogg.io/image.png' ] ] ],
			],
			[
				'link'    => 'javascript:alert(3)//https://groundhogg.io/',
				'title'   => [ 'rendered' => 'Bad link' ],
				'excerpt' => [ 'rendered' => '' ],
			],
			[
				'link'    => 'https://evil.example/https://groundhogg.io/',
				'title'   => [ 'rendered' => 'Somewhere else' ],
				'excerpt' => [ 'rendered' => '' ],
			],
			[
				'link'            => 'https://groundhogg.io/second/',
				'title'           => [ 'rendered' => 'Second' ],
				'excerpt'         => [ 'rendered' => 'Two' ],
				'yoast_head_json' => [ 'og_image' => [ [ 'url' => 'javascript:alert(4)' ] ] ],
			],
			'not a post',
		] );

		$this->assertCount( 2, $items );

		$this->assertSame( [
			'title'   => 'What’s new',
			'excerpt' => 'Read this',
			'link'    => 'https://groundhogg.io/what-s-new/',
			'image'   => 'https://groundhogg.io/image.png',
		], $items[0] );

		$this->assertSame( 'https://groundhogg.io/second/', $items[1]['link'] );
		$this->assertSame( '', $items[1]['image'] );

		$this->assertStringNotContainsString( '<', wp_json_encode( $items ) );
	}

	public function test_news_items_handle_errors_and_other_answers() {
		$this->assertSame( [], Welcome_Page::news_items( new WP_Error( 'nope' ) ) );
		$this->assertSame( [], Welcome_Page::news_items( 'string' ) );
		$this->assertSame( [], Welcome_Page::news_items( null ) );
	}

	public function test_news_items_stop_at_five() {

		$posts = array_fill( 0, 8, [
			'link'    => 'https://groundhogg.io/post/',
			'title'   => [ 'rendered' => 'Post' ],
			'excerpt' => [ 'rendered' => 'Excerpt' ],
		] );

		$this->assertCount( 5, Welcome_Page::news_items( $posts ) );
	}

	public function test_library_email_titles_are_plain_text() {

		$email = new Library_Email( (object) [
			'ID'   => '12',
			'data' => (object) [ 'title' => '<img src=x onerror=alert(1)>Welcome email', 'content' => '<p>Hi</p>' ],
			'meta' => (object) [],
		] );

		$this->assertSame( 'Welcome email', $email->get_title() );
		$this->assertSame( 'library-12', $email->get_id() );
	}

	public function test_library_email_content_and_meta_are_sanitized_like_a_saved_email() {

		$email = new Library_Email( (object) [
			'ID'   => 3,
			'data' => (object) [
				'title'        => 'Newsletter',
				'subject'      => '<b>Hello</b> there',
				'content'      => '<p onclick="alert(1)">Hi <a href="javascript:alert(2)">there</a> <img src="x" onerror="alert(3)"></p><script>alert(4)</script><p style="color:#ff0000">Red</p>',
				'plain_text'   => 'Hi there',
				'status'       => 'ready',
				'message_type' => 'marketing',
				'extra'        => [ 'not', 'a', 'column' ],
			],
			'meta' => (object) [
				'backgroundColor'      => '#ffffff',
				'template'             => '../../wp-config',
				'width'                => '600',
				'css'                  => 'p{color:red}</style><img src=x onerror=alert(5)>',
				'colorPalette'         => [ '#000000', '<img src=x onerror=alert(6)>' ],
				'replacements'         => 'should be an array',
				'bad key<script>'      => 'value',
			],
		] );

		$content = $email->get_content();

		$this->assertStringNotContainsString( 'onclick', $content );
		$this->assertStringNotContainsString( 'onerror', $content );
		$this->assertStringNotContainsString( 'javascript:', $content );
		$this->assertStringNotContainsString( '<script', $content );
		$this->assertStringContainsString( 'color:#ff0000', str_replace( ' ', '', $content ) );

		$this->assertSame( 'Hello there', $email->get_subject_line() );
		$this->assertArrayNotHasKey( 'extra', $email->get_data() );

		$this->assertSame( '#ffffff', $email->get_meta( 'backgroundColor' ) );
		$this->assertNotSame( '../../wp-config', $email->get_meta( 'template' ) );
		$this->assertSame( 600, $email->get_meta( 'width' ) );
		$this->assertStringNotContainsString( 'onerror', $email->get_meta( 'css' ) );
		$this->assertStringNotContainsString( '<img', wp_json_encode( $email->get_meta( 'colorPalette' ) ) );
		$this->assertSame( '#000000', $email->get_meta( 'colorPalette' )[0] );
		$this->assertArrayNotHasKey( 'replacements', $email->get_meta() );
		$this->assertArrayHasKey( 'badkeyscript', $email->get_meta() );
	}

	public function test_library_email_block_settings_have_no_html() {

		$content = '<table><tbody><tr><!-- button:abc {"backgroundColor":"#fff<img src=x onerror=alert(1)>","separator":"&vert;","nested":{"items":["<b>Bold</b> text"]},"empty":{}} --><td id="b-abc">x</td><!-- /button:abc --></tr></tbody></table>';

		$email = new Library_Email( (object) [
			'ID'   => 5,
			'data' => (object) [ 'title' => 'Template', 'content' => $content ],
			'meta' => (object) [],
		] );

		preg_match( '/<!--button:abc (\{.*?\})-->/', $email->get_content(), $match );

		$this->assertNotEmpty( $match, $email->get_content() );

		$settings = json_decode( $match[1], true );

		$this->assertSame( '#fff', $settings['backgroundColor'] );
		$this->assertSame( '&vert;', $settings['separator'] );
		$this->assertSame( 'Bold text', $settings['nested']['items'][0] );
		$this->assertStringContainsString( '"empty":{}', $match[1] );
	}

	public function test_email_kses_replacement_protocol_cant_hide_script_urls() {

		$cases = [
			'<a href="replacement:javascript:alert(1)">x</a>',
			'<a href="replacement:replacement:javascript:alert(1)">x</a>',
			'<a href="replacement:jav&#x61;script:alert(1)">x</a>',
			'<a href="replacement: javascript:alert(1)">x</a>',
			'<img src="replacement:data:text/html,alert(1)">',
		];

		foreach ( $cases as $html ) {
			$clean = \Groundhogg\email_kses( $html );
			$this->assertDoesNotMatchRegularExpression( '/(href|src)=["\']\s*(javascript|jav&#x61;script|data):/i', $clean, $html );
		}

		// what the trick is for still works
		$this->assertStringContainsString( 'href="{contact.website}"', \Groundhogg\email_kses( '<a href="replacement:{contact.website}">x</a>' ) );
		$this->assertStringContainsString( 'href="https://example.com/{contact.id}"', \Groundhogg\email_kses( '<a href="replacement:https://example.com/{contact.id}">x</a>' ) );
	}

	public function test_store_sections_never_build_objects() {

		$method = new ReflectionMethod( Extension_Upgrader::class, 'store_strings' );
		$method->setAccessible( true );

		$serialized = serialize( [
			'description' => '<p>About</p>',
			'changelog'   => '<p>Changes</p>',
			'evil'        => new Remote_Content_Wakeup_Probe(),
		] );

		$this->assertSame( [
			'description' => '<p>About</p>',
			'changelog'   => '<p>Changes</p>',
		], $method->invoke( null, $serialized ) );

		$this->assertFalse( Remote_Content_Wakeup_Probe::$woken );

		// a lone serialized object is nothing
		$this->assertSame( [], $method->invoke( null, serialize( new Remote_Content_Wakeup_Probe() ) ) );
		$this->assertFalse( Remote_Content_Wakeup_Probe::$woken );

		// JSON objects and arrays still work
		$this->assertSame( [ 'high' => 'https://groundhogg.io/banner.png' ], $method->invoke( null, (object) [ 'high' => 'https://groundhogg.io/banner.png' ] ) );
		$this->assertSame( [ '1x' => 'https://groundhogg.io/icon.png' ], $method->invoke( null, [ '1x' => 'https://groundhogg.io/icon.png', 'nested' => [ 'x' ] ] ) );
		$this->assertSame( [], $method->invoke( null, 'not serialized' ) );
	}

	public function test_remote_error_messages_are_plain_text() {

		$this->answer = function () {
			return [
				'code'    => '<b>bad_thing</b>',
				'message' => '<img src=x onerror=alert(1)>Something went wrong',
			];
		};

		$error = remote_post_json( 'https://remote-content-tests.example/error', [], 'GET' );

		$this->assertWPError( $error );
		$this->assertSame( 'bad_thing', $error->get_error_code() );
		$this->assertSame( 'Something went wrong', $error->get_error_message() );
	}

	public function test_remote_notifications_are_filtered_after_the_name_is_put_in() {

		$user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		// stored directly, the profile screen would have cleaned it up
		update_user_meta( $user, 'first_name', '<img src=x onerror=alert(1)>Bob' );
		wp_set_current_user( $user );

		$this->answer = function () {
			return [
				'items' => [
					[
						'ID'      => '7',
						'subject' => '<script>alert(2)</script>Big news',
						'plain'   => "Hi siteowner\n\n<img src=x onerror=alert(3)> [click](javascript:alert(4)) [docs](https://groundhogg.io/documentation/)",
						'sent'    => 'Friday, October 30, 2026',
					],
				],
			];
		};

		$notices = notices()->fetch_remote_notices();

		$this->assertIsArray( $notices );
		$this->assertCount( 1, $notices );

		$notice = $notices[0];

		$this->assertSame( 7, $notice['id'] );
		$this->assertStringNotContainsString( '<script', $notice['title'] );
		$this->assertStringContainsString( 'Big news', $notice['title'] );

		$this->assertStringContainsString( 'Bob', $notice['content'] );
		$this->assertStringNotContainsString( 'onerror', $notice['content'] );
		$this->assertStringNotContainsString( 'javascript:', $notice['content'] );
		$this->assertStringContainsString( 'https://groundhogg.io/documentation/', $notice['content'] );
	}
}
