<?php

use Groundhogg\Email;
use Groundhogg\Email_Strings;
use Groundhogg\Email_Variations;
use Groundhogg\Multilingual;
use Groundhogg\WPML_Email_Package;

/**
 * Translating emails with WPML string packages, with WPML's hooks stubbed: what's registered, what's read back, and
 * which translations are written into a language version. See WPML_Email_Package.
 */
class WPML_Email_Package_Tests extends GH_UnitTestCase {

	/**
	 * @var array what WPML was sent: start, strings (name => [ value, title, type ]), unused, deleted
	 */
	protected $wpml = [];

	/**
	 * @var array language code => string name => translation, what WPML has
	 */
	protected $translations = [];

	/**
	 * @var string WPML's current language
	 */
	protected $language = 'en';

	public function setUp(): void {
		parent::setUp();
		$this->factory()->truncate();
		Email_Variations::flush();
		Multilingual::flush();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->wpml         = [ 'start' => [], 'strings' => [], 'unused' => [], 'deleted' => [] ];
		$this->translations = [];
		$this->language     = 'en';

		add_filter( 'groundhogg/wpml/email_package/available', '__return_true' );

		add_action( 'wpml_start_string_package_registration', function ( $package ) {
			$this->wpml['start'][]   = $package;
			$this->wpml['strings'] = [];
		} );

		add_action( 'wpml_register_string', function ( $value, $name, $package, $title, $type ) {
			$this->wpml['strings'][ $name ] = [ $value, $title, $type ];
		}, 10, 5 );

		add_action( 'wpml_delete_unused_package_strings', function ( $package ) {
			$this->wpml['unused'][] = $package;
		} );

		add_action( 'wpml_delete_package', function ( $name, $kind ) {
			$this->wpml['deleted'][] = [ $name, $kind ];
		}, 10, 2 );

		add_filter( 'wpml_active_languages', function () {
			return [
				'en' => [ 'code' => 'en', 'default_locale' => 'en_US' ],
				'fr' => [ 'code' => 'fr', 'default_locale' => 'fr_FR' ],
			];
		} );

		add_filter( 'wpml_current_language', function () {
			return $this->language;
		} );

		add_action( 'wpml_switch_language', function ( $code ) {
			$this->language = (string) $code;
		} );

		add_filter( 'wpml_translate_string', function ( $value, $name, $package ) {
			return $this->translations[ $this->language ][ $name ] ?? $value;
		}, 10, 3 );
	}

	public function tearDown(): void {
		foreach ( [
			'groundhogg/wpml/email_package/available',
			'wpml_start_string_package_registration',
			'wpml_register_string',
			'wpml_delete_unused_package_strings',
			'wpml_delete_package',
			'wpml_active_languages',
			'wpml_current_language',
			'wpml_switch_language',
			'wpml_translate_string',
		] as $hook ) {
			remove_all_filters( $hook );
		}

		Email_Variations::flush();
		Multilingual::flush();
		parent::tearDown();
	}

	protected function block_email(): Email {
		$email = new Email();
		$email->create( [
			'title'      => 'Newsletter',
			'subject'    => 'Hello & welcome',
			'pre_header' => 'Read this',
			'content'    => file_get_contents( __DIR__ . '/abilities/fixtures/email-blocks/newsletter.html' ),
			'status'     => 'ready',
		] );
		$email->update_meta( 'blocks', true );

		return new Email( $email->get_id() );
	}

	protected function french( Email $email ): Email {
		$variation = Email_Variations::create( $email, [ 'audience' => [ 'locales' => [ 'fr_FR' ] ], 'copy' => true ] );
		$this->assertInstanceOf( Email::class, $variation );

		return new Email( $variation->get_id() );
	}

	public function test_an_email_is_registered_as_a_package() {

		$email = $this->block_email();
		$count = WPML_Email_Package::register( $email );

		$this->assertSame( count( Email_Strings::get( $email ) ), $count );

		$package = $this->wpml['start'][0];
		$this->assertSame( WPML_Email_Package::KIND_SLUG, $package['kind_slug'] );
		$this->assertSame( $email->get_id(), $package['name'] );
		$this->assertSame( 'Newsletter', $package['title'] );
		$this->assertStringEndsWith( 'admin.php?page=gh_emails#gh-email-preview/' . $email->get_id(), $package['view_link'] );

		$strings = $this->wpml['strings'];

		$this->assertSame( [ 'Hello & welcome', 'Subject line', 'LINE' ], $strings['subject'] );
		$this->assertSame( 'LINE', $strings['image-9a53ec__alt'][2], 'alt text is a line, and dots are written as __' );
		$this->assertSame( 'VISUAL', $strings['text-cc143b__2'][2] );
		$this->assertStringContainsString( 'bold</', $strings['text-cc143b__2'][0], 'with its tags, not placeholders' );
		$this->assertStringNotContainsString( '<1>', $strings['text-cc143b__2'][0] );

		$this->assertCount( 1, $this->wpml['unused'] );
		$this->assertTrue( WPML_Email_Package::is_registered( $email ) );
		$this->assertTrue( WPML_Email_Package::is_registered( $this->french( $email ) ), 'its versions are too' );

		$kinds = apply_filters( 'wpml_active_string_package_kinds', [] );
		$this->assertArrayHasKey( WPML_Email_Package::KIND_SLUG, $kinds );
	}

	public function test_nothing_is_sent_without_wpml() {

		remove_all_filters( 'groundhogg/wpml/email_package/available' );

		$this->assertWPError( WPML_Email_Package::register( $this->block_email() ) );
		$this->assertSame( [], $this->wpml['start'] );
		$this->assertNull( WPML_Email_Package::editor_data( $this->block_email() ) );
	}

	public function test_an_email_in_wpml_is_kept_up_to_date() {

		$email = $this->block_email();

		// not sent, so saving it sends nothing
		do_action( 'groundhogg/api/email/updated', $email );
		$this->assertCount( 0, $this->wpml['start'] );

		WPML_Email_Package::register( $email );
		$this->assertCount( 1, $this->wpml['start'] );

		$email->update( [ 'subject' => 'Hello again' ] );
		do_action( 'groundhogg/api/email/updated', new Email( $email->get_id() ) );

		$this->assertCount( 2, $this->wpml['start'] );
		$this->assertSame( 'Hello again', $this->wpml['strings']['subject'][0] );
	}

	public function test_translations_are_pulled_into_the_language_version() {

		$email     = $this->block_email();
		$variation = $this->french( $email );

		WPML_Email_Package::register( $email );

		$source = Email_Strings::get_html( $email );

		$this->translations['fr'] = [
			'subject'        => 'Bonjour &amp; bienvenue',
			// the same tags, the words translated
			'text-cc143b__2' => str_replace( [ 'Some ', '>bold<', '>italic<', ' and a ', '>link<' ], [ 'Du ', '>gras<', '>italique<', ' et un ', '>lien<' ], $source['text-cc143b.2'] ),
			// lost its tags
			'heading-49807b' => 'Test aller-retour',
			// translated the merge tag
			'text-cc143b'    => 'Bonjour {prénom},',
		];

		$result = WPML_Email_Package::pull( $variation );

		$this->assertNotWPError( $result );
		$this->assertSame( 2, $result['translated'] );
		$this->assertEqualSets( [ 'heading-49807b', 'text-cc143b' ], $result['skipped'] );
		$this->assertSame( count( $source ) - 4, $result['waiting'] );
		$this->assertSame( 'en', $this->language, 'WPML is switched back' );

		$strings = Email_Strings::get( new Email( $variation->get_id() ) );
		$this->assertSame( 'Bonjour & bienvenue', $strings['subject'] );
		$this->assertSame( 'Du <1>gras</1>, <2>italique</2> et un <3>lien</3>.', $strings['text-cc143b.2'] );
		$this->assertSame( 'Round <1>trip</1> test', $strings['heading-49807b'] );
		$this->assertSame( 'Hi {first},', $strings['text-cc143b'] );

		$statuses = array_column( Email_Strings::compare( new Email( $variation->get_id() ) )['strings'], 'status', 'key' );
		$this->assertSame( 'translated', $statuses['text-cc143b.2'], 'remembered as translated, like any translation' );
		$this->assertSame( 'untranslated', $statuses['preview'] );
	}

	public function test_what_cant_be_pulled() {

		$email     = $this->block_email();
		$variation = $this->french( $email );

		$this->assertSame( 'wpml_not_sent', WPML_Email_Package::pull( $variation )->get_error_code() );

		WPML_Email_Package::register( $email );

		$this->assertSame( 'wpml_no_language', WPML_Email_Package::pull( $email )->get_error_code(), 'the email itself isn\'t a translation' );

		$test = Email_Variations::create( $email, [ 'kind' => 'test', 'copy' => true ] );
		$this->assertSame( 'wpml_no_language', WPML_Email_Package::pull( new Email( $test->get_id() ) )->get_error_code() );

		$german = Email_Variations::create( $email, [ 'audience' => [ 'locales' => [ 'de_DE' ] ], 'copy' => true ] );
		$this->assertSame( 'wpml_no_such_language', WPML_Email_Package::pull( new Email( $german->get_id() ) )->get_error_code() );

		// nothing translated yet
		$result = WPML_Email_Package::pull( $variation );
		$this->assertSame( 0, $result['translated'] );
		$this->assertSame( count( Email_Strings::get( $email ) ), $result['waiting'] );
	}

	public function test_deleting_the_email_deletes_its_package() {

		$sent = $this->block_email();
		WPML_Email_Package::register( $sent );
		$sent->delete();

		$this->assertSame( [ [ $sent->get_id(), WPML_Email_Package::KIND_SLUG ] ], $this->wpml['deleted'] );

		// one that was never sent isn't in WPML
		$this->block_email()->delete();
		$this->assertCount( 1, $this->wpml['deleted'] );
	}

	public function test_the_route() {

		$email     = $this->block_email();
		$variation = $this->french( $email );

		$request = new WP_REST_Request( 'POST', '/gh/v4/emails/' . $email->get_id() . '/variations/wpml' );
		$request->set_body_params( [ 'action' => 'send' ] );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['data']['wpml']['sent'] );

		$this->translations['fr'] = [ 'subject' => 'Bonjour' ];

		$request = new WP_REST_Request( 'POST', '/gh/v4/emails/' . $variation->get_id() . '/variations/wpml' );
		$request->set_body_params( [ 'action' => 'pull' ] );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['result']['translated'] );
		// the Variations panel is the original email's, so it gets the original's data, not the version's
		$this->assertFalse( $response->get_data()['data']['is_variation'] );
		$this->assertSame( $email->get_id(), $response->get_data()['data']['email_id'] );
		$this->assertSame( 'Bonjour', ( new Email( $variation->get_id() ) )->get_subject_line() );

		// someone who can't edit emails
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_html_translations_keep_the_same_tags() {

		$tags = Email_Strings::units_in( '<p>Read <a href="https://example.com/a?x=1&amp;y=2" style="color: red">the post</a> now</p>' )[0]['tags'];

		// written differently, the same tag
		$this->assertSame( 'Lisez <1>l\'article</1> maintenant', Email_Strings::html_to_text( 'Lisez <a style=\'color: red\' href="https://example.com/a?x=1&y=2">l\'article</a> maintenant', $tags ) );

		// a different link
		$this->assertWPError( Email_Strings::html_to_text( 'Lisez <a href="https://example.com/fr" style="color: red">l\'article</a>', $tags ) );

		// a tag that wasn't there
		$this->assertWPError( Email_Strings::html_to_text( 'Lisez <b>l\'article</b>', $tags ) );
	}
}
