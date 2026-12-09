<?php

use Groundhogg\Contact;
use Groundhogg\Email;
use Groundhogg\Email_Variations;
use Groundhogg\Multilingual;
use Groundhogg\Preferences;
use function Groundhogg\get_contactdata;
use function Groundhogg\is_sending;
use function Groundhogg\restore_lang;
use function Groundhogg\switch_lang;

/**
 * Switching the multilingual plugin's language along with WordPress' locale, so a language version's posts are the
 * ones in its language. WPML is stubbed: its current language, its switch, its query filter (posts are kept by a
 * _test_lang meta) and its post translations. See Multilingual::switch_language() and Multilingual_Content.
 */
class Multilingual_Content_Tests extends GH_UnitTestCase {

	/**
	 * @var string WPML's current language
	 */
	protected $language = 'en';

	/**
	 * WPML's stack of switches, the languages switched from
	 *
	 * @var string[]
	 */
	protected $switch_stack = [];

	/**
	 * @var array post id => language code => translation id
	 */
	protected $translations = [];

	/**
	 * @var string[] the content of what was sent, in order
	 */
	protected $sent = [];

	public function setUp(): void {
		parent::setUp();
		$this->factory()->truncate();
		Email_Variations::flush();
		Multilingual::flush();
		is_sending( false );

		$this->language     = 'en';
		$this->translations = [];
		$this->sent         = [];

		add_filter( 'groundhogg/multilingual/plugin', [ $this, 'wpml' ] );
		add_filter( 'wpml_active_languages', [ $this, 'languages' ] );
		add_filter( 'wpml_current_language', [ $this, 'current_language' ] );
		add_action( 'wpml_switch_language', [ $this, 'switch_language' ] );
		add_filter( 'wpml_object_id', [ $this, 'object_id' ], 10, 4 );
		add_filter( 'posts_where', [ $this, 'filter_by_language' ], 10, 2 );
		add_action( 'groundhogg/email/before_send', [ $this, 'record_send' ], 10, 4 );
	}

	public function tearDown(): void {
		remove_filter( 'groundhogg/multilingual/plugin', [ $this, 'wpml' ] );
		remove_filter( 'wpml_active_languages', [ $this, 'languages' ] );
		remove_filter( 'wpml_current_language', [ $this, 'current_language' ] );
		remove_action( 'wpml_switch_language', [ $this, 'switch_language' ] );
		remove_filter( 'wpml_object_id', [ $this, 'object_id' ] );
		remove_filter( 'posts_where', [ $this, 'filter_by_language' ] );
		remove_action( 'groundhogg/email/before_send', [ $this, 'record_send' ] );
		Multilingual::flush();
		Email_Variations::flush();
		is_sending( false );
		parent::tearDown();
	}

	public function wpml() {
		return 'wpml';
	}

	public function languages() {
		return [
			'en' => [ 'code' => 'en', 'default_locale' => 'en_US' ],
			'fr' => [ 'code' => 'fr', 'default_locale' => 'fr_FR' ],
		];
	}

	public function current_language() {
		return $this->language;
	}

	/**
	 * Like SitePress::switch_lang() since WPML 5.x: a code pushes the current language, null pops it
	 */
	public function switch_language( $code ) {
		if ( $code === null ) {
			$this->language = array_pop( $this->switch_stack ) ?? $this->language;

			return;
		}

		$this->switch_stack[] = $this->language;
		$this->language       = (string) $code;
	}

	public function object_id( $id, $type, $return_original, $code = null ) {
		return $this->translations[ $id ][ $code ?: $this->language ] ?? ( $return_original ? $id : null );
	}

	/**
	 * Like WPML, only the posts in the current language
	 */
	public function filter_by_language( $where, $query ) {
		global $wpdb;

		if ( ! in_array( $query->get( 'post_type' ), [ 'post', [ 'post' ], '' ], true ) ) {
			return $where;
		}

		// like WPML_Query_Filter::is_join_filter_active()
		if ( ! empty( $query->query['suppress_wpml_where_and_join_filter'] ) ) {
			return $where;
		}

		return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_test_lang' AND meta_value = %s)", $this->language );
	}

	public function record_send( $email, $to, $subject, $content ) {
		$this->sent[] = $content;
	}

	protected function post( string $title, string $language, string $date ): int {
		$id = self::factory()->post->create( [
			'post_title'  => $title,
			'post_status' => 'publish',
			'post_date'   => $date,
		] );

		add_post_meta( $id, '_test_lang', $language );

		return $id;
	}

	protected function contact( string $locale ): Contact {
		$contact = get_contactdata( self::factory()->contacts->create( [ 'optin_status' => Preferences::CONFIRMED ] ) );
		$contact->set_locale( $locale );

		return $contact;
	}

	/**
	 * An email with the given content and a ready French version of it
	 *
	 * @return Email[] the email and its French version
	 */
	protected function email_with_french_version( string $content, bool $blocks = false ): array {
		$email = new Email();
		$email->create( [
			'title'   => 'News',
			'subject' => 'News',
			'content' => $content,
			'status'  => 'ready',
		] );

		if ( $blocks ) {
			$email->update_meta( 'blocks', true );
		}

		$french = Email_Variations::create( $email, [
			'audience' => [ 'locales' => [ 'fr_FR' ] ],
			'copy'     => true,
		] );

		$this->assertInstanceOf( Email::class, $french );
		$french->update( [ 'status' => 'ready' ] );

		return [ $email, new Email( $french->get_id() ) ];
	}

	public function test_switching_nests_and_restores() {

		$this->assertSame( '', Multilingual::get_switched_language() );

		$this->assertTrue( switch_lang( 'fr_FR' ) );
		$this->assertSame( 'fr', $this->language );
		$this->assertSame( 'fr_FR', Multilingual::get_switched_language() );

		// not one of WPML's languages, so WPML stays where it is, and it still restores in order
		$this->assertTrue( switch_lang( 'de_DE' ) );
		$this->assertSame( 'fr', $this->language );
		$this->assertSame( 'de_DE', Multilingual::get_switched_language() );

		$this->assertTrue( restore_lang() );
		$this->assertSame( 'fr', $this->language );
		$this->assertSame( 'fr_FR', Multilingual::get_switched_language() );

		$this->assertTrue( restore_lang() );
		$this->assertSame( 'en', $this->language );
		$this->assertSame( '', Multilingual::get_switched_language() );
		$this->assertSame( [], $this->switch_stack, "WPML's own stack is popped, not pushed onto" );

		$this->assertFalse( restore_lang(), 'nothing left to restore' );
		$this->assertFalse( switch_lang( 'not a locale' ) );
		$this->assertSame( '', Multilingual::get_switched_language() );
	}

	public function test_translate_ids_only_when_switched() {

		$this->translations = [ 10 => [ 'fr' => 11 ] ];

		$this->assertSame( [ 10, 12 ], Multilingual::translate_ids( '10,12', 'post' ), 'not switched' );

		switch_lang( 'fr_FR' );
		$this->assertSame( [ 11, 12 ], Multilingual::translate_ids( [ 10, 12 ], 'post' ), 'one without a translation stays' );
		restore_lang();
	}

	public function test_language_slugs() {
		$this->assertSame( [ 'en_US' => 'en', 'fr_FR' => 'fr' ], Multilingual::get_language_slugs() );
		$this->assertSame( '', Multilingual::get_language_slug( 'de_DE' ) );
	}

	public function test_a_language_version_lists_the_posts_in_its_language() {

		$this->post( 'Article en français', 'fr', '2026-12-01 10:00:00' );
		$this->post( 'English article', 'en', '2026-12-02 10:00:00' );

		[ $email, $french ] = $this->email_with_french_version( '<p>Latest</p>{posts.number=1 layout=ul}' );

		$this->assertTrue( $email->send( $this->contact( 'fr_FR' ) ) );
		$this->assertSame( $french->get_id(), $email->get_sent_email()->get_id() );

		$this->assertTrue( $email->send( $this->contact( 'en_US' ) ) );

		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'Article en français', $this->sent[0] );
		$this->assertStringNotContainsString( 'English article', $this->sent[0] );
		$this->assertStringContainsString( 'English article', $this->sent[1] );

		// back to the language it was in
		$this->assertSame( 'en', $this->language );
		$this->assertSame( '', Multilingual::get_switched_language() );
	}

	public function test_a_language_version_shows_the_translations_of_picked_posts() {

		$english = $this->post( 'Picked in English', 'en', '2026-12-01 10:00:00' );
		$french  = $this->post( 'Choisi en français', 'fr', '2026-12-01 10:00:00' );
		$this->post( 'Something newer', 'en', '2026-12-03 10:00:00' );

		$this->translations = [ $english => [ 'fr' => $french ] ];

		[ $email ] = $this->email_with_french_version( '{posts.include=' . $english . ' layout=ul}' );

		$this->assertTrue( $email->send( $this->contact( 'fr_FR' ) ) );
		$this->assertTrue( $email->send( $this->contact( 'en_US' ) ) );

		$this->assertStringContainsString( 'Choisi en français', $this->sent[0] );
		$this->assertStringContainsString( 'Picked in English', $this->sent[1] );
		$this->assertStringNotContainsString( 'Something newer', $this->sent[1] );
	}

	public function test_each_language_has_its_own_rest_root() {

		// like WPML in the admin: the current language's directory goes in the REST URL, and wins over ?lang=
		$directory = function ( $url ) {
			return $this->language === 'fr' ? str_replace( home_url( '/' ), home_url( '/fr/' ), $url ) : $url;
		};

		add_filter( 'rest_url', $directory );

		$this->language = 'fr';

		$roots = Multilingual::get_language_rest_roots();

		remove_filter( 'rest_url', $directory );

		$this->assertStringNotContainsString( '/fr/', $roots['en_US'] );
		$this->assertStringContainsString( '/fr/', $roots['fr_FR'] );
		$this->assertSame( 'fr', $this->language, 'switched back after' );
	}

	public function test_a_picked_post_without_a_translation_still_shows_in_a_version() {

		$translated   = $this->post( 'Picked in English', 'en', '2026-12-01 10:00:00' );
		$french       = $this->post( 'Choisi en français', 'fr', '2026-12-01 10:00:00' );
		$untranslated = $this->post( 'Only in English', 'en', '2026-12-02 10:00:00' );

		$this->translations = [ $translated => [ 'fr' => $french ] ];

		foreach (
			[
				'merge tag' => '{posts.include=' . $translated . ',' . $untranslated . ' layout=ul}',
				'block'     => '<!-- posts:abc {"include":[' . $translated . ',' . $untranslated . '],"layout":"ul","number":5} --><td id="b-abc"></td><!-- /posts:abc -->',
			] as $kind => $content
		) {
			$this->sent = [];

			[ $email ] = $this->email_with_french_version( $content, $kind === 'block' );

			$this->assertTrue( $email->send( $this->contact( 'fr_FR' ) ), $kind );

			$this->assertStringContainsString( 'Choisi en français', $this->sent[0], $kind );
			$this->assertStringContainsString( 'Only in English', $this->sent[0], "$kind: no translation, so the original" );
			$this->assertStringNotContainsString( 'Picked in English', $this->sent[0], $kind );
		}

		// and the plugin's own language filter is back for anything else
		$this->assertFalse( has_action( 'pre_get_posts', [ Multilingual::class, 'picked_posts_in_any_language' ] ) );
	}

	public function test_the_original_lists_the_posts_of_the_default_language() {

		$this->post( 'Article en français', 'fr', '2026-12-01 10:00:00' );
		$this->post( 'English article', 'en', '2026-12-02 10:00:00' );

		$email = new Email();
		$email->create( [
			'title'   => 'News',
			'subject' => 'News',
			'content' => '{posts.number=1 layout=ul}',
			'status'  => 'ready',
		] );

		// no French version, so the email's own posts, whatever the contact speaks
		$this->assertTrue( $email->send( $this->contact( 'fr_FR' ) ) );
		$this->assertStringContainsString( 'English article', $this->sent[0] );

		// and whatever language the request is in, like an admin browsing in French, which WPML remembers
		$this->language = 'fr';
		$this->assertTrue( $email->send( $this->contact( 'en_US' ) ) );
		$this->assertStringContainsString( 'English article', $this->sent[1] );
		$this->assertSame( 'fr', $this->language, 'switched back after' );
	}

	public function test_the_preview_of_a_language_version_lists_its_posts() {

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->post( 'Article en français', 'fr', '2026-12-01 10:00:00' );
		$this->post( 'English article', 'en', '2026-12-02 10:00:00' );

		[ , $french ] = $this->email_with_french_version( '{posts.number=1 layout=ul}' );

		$request = new WP_REST_Request( 'POST', '/gh/v4/emails/' . $french->get_id() . '/preview' );
		$request->set_body_params( [
			'data' => [
				'content'   => $french->get_content(),
				'subject'   => 'News',
				'parent_id' => $french->get_parent_id(),
			],
			'meta' => [ Email_Variations::LOCALE_KEY => 'fr_FR' ],
		] );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Article en français', $response->get_data()['item']['context']['built'] );
		$this->assertSame( 'en', $this->language );
	}

	public function test_the_block_preview_switches_to_the_given_locale() {

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->post( 'Article en français', 'fr', '2026-12-01 10:00:00' );
		$this->post( 'English article', 'en', '2026-12-02 10:00:00' );

		$block = '<!-- posts:abc {"number":1,"layout":"ul"} --><td id="b-abc"></td><!-- /posts:abc -->';

		// the request is in French, like WPML remembers from the admin
		$this->language = 'fr';

		foreach ( [ 'fr_FR' => 'Article en français', 'en_US' => 'English article', '' => 'Article en français', 'de_DE' => 'Article en français' ] as $locale => $title ) {
			$request = new WP_REST_Request( 'POST', '/gh/v4/emails/block-preview' );
			$request->set_body_params( [ 'html' => $block, 'locale' => $locale ] );

			$response = rest_do_request( $request );

			$this->assertSame( 200, $response->get_status() );
			$this->assertStringContainsString( $title, $response->get_data()['content'], "locale '$locale'" );
		}

		$this->assertSame( 'fr', $this->language );
	}
}
