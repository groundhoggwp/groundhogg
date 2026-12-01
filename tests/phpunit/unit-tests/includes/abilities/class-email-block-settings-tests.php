<?php

use Groundhogg\Abilities\Emails\Email_Block_Document;
use Groundhogg\Abilities\Emails\Email_Block_Renderer;
use Groundhogg\Email;
use function Groundhogg\email_kses;
use function Groundhogg\files;

/**
 * Block settings, kept as JSON in each block's opening comment, survive saving an email whatever their strings
 * contain: double quotes, backslashes, emoji, -- and -->, and < and >.
 *
 * email_kses() used to sanitize the comments as HTML when an email was saved, which took the slashes out of \" (so a
 * video title with double quotes made the settings invalid JSON), turned -- into - and > into &gt;.
 */
class Email_Block_Settings_Tests extends GH_UnitTestCase {

	const VIDEO_URL = 'https://youtu.be/7uIARlDkuRA';

	const VIDEO_TITLE = '"It\'s not you, it\'s your CRM" 💔 CRM couples Therapy';

	/**
	 * A string with everything that used to break a block's settings
	 */
	const TRICKY = 'Say "hi" \\ back -- slash --> 💔 <b>&amp; done</b>';

	public function setUp(): void {
		parent::setUp();

		foreach ( [ 'edit-email', 'get-email-template', 'create-email-template', 'update-email-template' ] as $ability ) {
			if ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( "groundhogg/$ability" ) ) {
				$this->markTestSkipped( "The groundhogg/$ability ability is not registered." );
			}
		}

		$this->factory()->truncate();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->fake_video( self::VIDEO_URL, self::VIDEO_TITLE );
	}

	/**
	 * Make a video's title lookup and thumbnail download come from the cache, so the tests don't ask YouTube
	 *
	 * @param string $url
	 * @param string $title
	 */
	protected function fake_video( string $url, string $title ) {

		$id = \Groundhogg\Email_Video_Thumbnail::youtube_id( $url );

		set_transient( 'gh_email_video_' . md5( $url ), [
			'key'        => 'youtube-' . $id,
			'provider'   => 'youtube',
			'title'      => $title,
			'thumbnails' => [ 'https://i.ytimg.com/vi/' . $id . '/maxresdefault.jpg' ],
			'crop'       => true,
		], HOUR_IN_SECONDS );

		$path  = files()->get_uploads_dir( 'video-thumbnails', 'youtube-' . $id . '.img', true );
		$image = imagecreatetruecolor( 640, 360 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 40, 80, 120 ) );
		imagejpeg( $image, $path );
	}

	protected function run_ability( string $name, array $input ) {
		$out = wp_get_ability( "groundhogg/$name" )->execute( $input );

		return is_wp_error( $out ) ? $out : json_decode( wp_json_encode( $out ), true );
	}

	/**
	 * The email's blocks as specs, after checking it has no problems
	 *
	 * @param int $id
	 *
	 * @return array specs by block id, columns flattened
	 */
	protected function saved_specs( int $id ): array {

		$out = $this->run_ability( 'get-email-template', [ 'email_id' => $id, 'view' => 'specs' ] );

		$this->assertNotWPError( $out );
		$this->assertArrayNotHasKey( 'problems', $out, 'The saved email has problems: ' . wp_json_encode( $out['problems'] ?? [] ) );

		$this->assertTrue( ( new Email_Block_Document( ( new Email( $id ) )->get_content() ) )->is_valid() );

		$specs = [];

		$walk = function ( array $blocks ) use ( &$walk, &$specs ) {
			foreach ( $blocks as $block ) {
				$specs[ $block['id'] ] = $block;
				foreach ( $block['columns'] ?? [] as $column ) {
					$walk( $column );
				}
			}
		};

		$walk( $out['specs'] );

		return $specs;
	}

	/**
	 * Blocks with a tricky string in a setting kept in the comment, for each kind of block that has one
	 *
	 * @param string $suffix for the ids
	 *
	 * @return array[]
	 */
	protected function tricky_specs( string $suffix = '' ): array {
		return [
			[ 'type' => 'video', 'id' => 'vid' . $suffix, 'url' => self::VIDEO_URL, 'title' => self::TRICKY ],
			[ 'type' => 'image', 'id' => 'img' . $suffix, 'src' => 'https://example.com/i.png', 'alt' => 'I', 'title' => self::TRICKY ],
			[ 'type' => 'text', 'id' => 'txt' . $suffix, 'content' => '<p>Hi</p>', 'css' => 'selector > p { content: "' . self::TRICKY . '"; }' ],
			[ 'type' => 'menu', 'id' => 'menu' . $suffix, 'links' => [ [ 'Blog', 'https://example.com/blog' ] ], 'separator' => self::TRICKY ],
		];
	}

	protected function assert_tricky_settings_kept( array $specs, string $suffix = '' ) {
		$this->assertSame( self::TRICKY, $specs[ 'vid' . $suffix ]['title'] );
		$this->assertSame( self::TRICKY, $specs[ 'img' . $suffix ]['title'] );
		$this->assertSame( 'selector > p { content: "' . self::TRICKY . '"; }', $specs[ 'txt' . $suffix ]['css'] );
		$this->assertSame( self::TRICKY, $specs[ 'menu' . $suffix ]['separator'] );
	}

	/*
	 * The reported bug
	 */

	public function test_a_video_title_with_double_quotes_is_saved_intact() {

		$out = $this->run_ability( 'create-email-template', [
			'subject' => 'Ad',
			'blocks'  => [ [ 'type' => 'video', 'id' => 'ad-video', 'url' => self::VIDEO_URL ] ],
		] );

		$this->assertNotWPError( $out );

		$specs = $this->saved_specs( $out['id'] );

		$this->assertSame( self::VIDEO_TITLE, $specs['ad-video']['title'] );

		// the title is the alt text, and the block can be read back
		$this->assertStringContainsString( 'alt="&quot;It', ( new Email( $out['id'] ) )->get_content() );

		$block = $this->run_ability( 'get-email-template', [ 'email_id' => $out['id'], 'blocks' => [ 'ad-video' ], 'view' => 'specs' ] );
		$this->assertNotWPError( $block );
	}

	public function test_a_title_given_in_the_spec_wins_over_the_video_title() {

		$out = $this->run_ability( 'create-email-template', [
			'subject' => 'Ad',
			'blocks'  => [ [ 'type' => 'video', 'id' => 'v', 'url' => self::VIDEO_URL, 'title' => 'Our new ad' ] ],
		] );

		$this->assertNotWPError( $out );

		$specs = $this->saved_specs( $out['id'] );

		$this->assertSame( 'Our new ad', $specs['v']['title'] );
		$this->assertStringContainsString( 'alt="Our new ad"', ( new Email( $out['id'] ) )->get_content() );
	}

	/*
	 * Every way an email is written from specs
	 */

	public function test_settings_survive_create() {

		$out = $this->run_ability( 'create-email-template', [ 'subject' => 'Tricky', 'blocks' => $this->tricky_specs() ] );

		$this->assertNotWPError( $out );
		$this->assert_tricky_settings_kept( $this->saved_specs( $out['id'] ) );
	}

	public function test_settings_survive_update() {

		$out = $this->run_ability( 'create-email-template', [ 'subject' => 'Tricky', 'blocks' => [ [ 'type' => 'spacer' ] ] ] );
		$this->assertNotWPError( $out );

		$updated = $this->run_ability( 'update-email-template', [ 'email_id' => $out['id'], 'blocks' => $this->tricky_specs() ] );

		$this->assertNotWPError( $updated );
		$this->assert_tricky_settings_kept( $this->saved_specs( $out['id'] ) );
	}

	public function test_settings_survive_edit_add_and_replace() {

		$out = $this->run_ability( 'create-email-template', [
			'subject' => 'Tricky',
			'blocks'  => [ [ 'type' => 'spacer', 'id' => 'gap' ], [ 'type' => 'divider', 'id' => 'line' ] ],
		] );
		$this->assertNotWPError( $out );

		$edited = $this->run_ability( 'edit-email', [
			'email_id'   => $out['id'],
			'operations' => [
				[ 'op' => 'add', 'at' => [ 'after' => 'gap' ], 'blocks' => $this->tricky_specs( '-a' ) ],
				[ 'op' => 'replace', 'block' => 'line', 'blocks' => $this->tricky_specs( '-r' ) ],
			],
		] );

		$this->assertNotWPError( $edited );

		$specs = $this->saved_specs( $out['id'] );

		$this->assert_tricky_settings_kept( $specs, '-a' );
		$this->assert_tricky_settings_kept( $specs, '-r' );

		// and the email can still be edited afterwards
		$again = $this->run_ability( 'edit-email', [
			'email_id'   => $out['id'],
			'operations' => [ [ 'op' => 'delete', 'block' => 'gap' ] ],
		] );

		$this->assertNotWPError( $again );
		$this->assert_tricky_settings_kept( $this->saved_specs( $out['id'] ), '-a' );
	}

	/*
	 * set_props on a video block makes its thumbnail again
	 */

	const OTHER_VIDEO_URL = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

	protected function create_video_email( array $video = [] ): int {

		$out = $this->run_ability( 'create-email-template', [
			'subject' => 'Videos',
			'blocks'  => [
				array_merge( [ 'type' => 'video', 'id' => 'v', 'url' => self::VIDEO_URL ], $video ),
				[ 'type' => 'columns', 'id' => 'cols', 'columns' => [ [ [ 'type' => 'video', 'id' => 'cv', 'url' => self::VIDEO_URL, 'width' => 280 ] ], [] ] ],
			],
		] );

		$this->assertNotWPError( $out );

		return $out['id'];
	}

	protected function set_props( int $id, string $block, array $props ) {
		return $this->run_ability( 'edit-email', [
			'email_id'   => $id,
			'operations' => [ [ 'op' => 'set_props', 'block' => $block, 'props' => $props ] ],
		] );
	}

	/**
	 * The src of a block's image, as saved
	 */
	protected function image_of( int $id, string $block ): string {
		$this->assertSame( 1, preg_match( '/<td id="b-' . $block . '"[^>]*>.*?<img[^>]*src="([^"]+)"/s', ( new Email( $id ) )->get_content(), $img ) );

		return $img[1];
	}

	public function test_set_props_redraws_a_video_thumbnail() {

		$id = $this->create_video_email();

		foreach ( [ 'v', 'cv' ] as $block ) {

			$before = $this->image_of( $id, $block );

			$out = $this->set_props( $id, $block, [ 'playButton' => [ 'style' => 'pill', 'color' => '#ff0000', 'opacity' => 100 ] ] );

			$this->assertNotWPError( $out );
			$this->assertSame( [ $block ], array_column( $out['changed'], 'id' ) );

			$after = $this->saved_specs( $id );
			$image = $this->image_of( $id, $block );

			$this->assertSame( 'pill', $after[ $block ]['playButton']['style'] );
			$this->assertSame( self::VIDEO_TITLE, $after[ $block ]['title'] );
			$this->assertNotSame( $before, $image );
			$this->assertFileExists( files()->get_uploads_dir( 'email-video-thumbnails', wp_basename( $image ) ) );
		}

		// the one in the column is still in the column, with its own width
		$this->assertSame( 280, $after['cv']['width'] );
		$this->assertSame( [ 'cv' ], array_column( $after['cols']['columns'][0], 'id' ) );
	}

	public function test_set_props_with_a_new_url_gets_that_videos_title() {

		$this->fake_video( self::OTHER_VIDEO_URL, 'The other video' );

		$id = $this->create_video_email();

		$this->assertNotWPError( $this->set_props( $id, 'v', [ 'url' => self::OTHER_VIDEO_URL ] ) );

		$specs = $this->saved_specs( $id );

		$this->assertSame( self::OTHER_VIDEO_URL, $specs['v']['url'] );
		$this->assertSame( 'The other video', $specs['v']['title'] );
		$this->assertStringContainsString( 'youtube-dQw4w9WgXcQ-', ( new Email( $id ) )->get_content() );
		$this->assertStringContainsString( 'alt="The other video"', ( new Email( $id ) )->get_content() );
	}

	public function test_set_props_keeps_alt_text_that_was_written() {

		$this->fake_video( self::OTHER_VIDEO_URL, 'The other video' );

		$id = $this->create_video_email( [ 'alt' => 'Watch our ad' ] );

		$this->assertNotWPError( $this->set_props( $id, 'v', [ 'url' => self::OTHER_VIDEO_URL, 'darken' => 20 ] ) );

		$content = ( new Email( $id ) )->get_content();

		$this->assertStringContainsString( 'alt="Watch our ad"', $content );
		$this->assertSame( 20, $this->saved_specs( $id )['v']['darken'] );
	}

	public function test_set_props_that_dont_change_the_thumbnail_leave_it() {

		$id     = $this->create_video_email();
		$before = ( new Email( $id ) )->get_content();

		$this->assertNotWPError( $this->set_props( $id, 'v', [ 'title' => 'Renamed' ] ) );

		$after = ( new Email( $id ) )->get_content();

		$this->assertStringContainsString( '"title":"Renamed"', $after );

		// only the comment changed
		$this->assertSame( preg_replace( '/<!--video:v \{.*?\}-->/', '', $before ), preg_replace( '/<!--video:v \{.*?\}-->/', '', $after ) );
	}

	public function test_a_video_that_cant_be_redrawn_changes_nothing() {

		$id     = $this->create_video_email();
		$before = ( new Email( $id ) )->get_content();

		$out = $this->set_props( $id, 'v', [ 'url' => 'https://example.com/not-a-video' ] );

		$this->assertWPError( $out );
		$this->assertStringContainsString( 'Operation 1 ("set_props") failed', $out->get_error_message() );
		$this->assertSame( $before, ( new Email( $id ) )->get_content() );
	}

	/*
	 * Saving, which the editor's save goes through too
	 */

	/**
	 * Content as the editor writes it: JSON.stringify(), with \" for quotes and -- and --> as they are
	 */
	protected static function editor_content( string $json ): string {
		return '<table cellpadding="0" cellspacing="0" width="100%" role="presentation"><tr><!-- text:t ' . $json
		       . ' --><td id="b-t" class="b-text" valign="top" style="overflow: hidden"><p>Hi</p></td><!-- /text:t --></tr></table>';
	}

	public function test_saving_keeps_the_editors_settings() {

		$settings = [ 'css' => 'selector > p::after { content: "' . self::TRICKY . '"; }', 'custom' => [ 'a' => 1.5, 'b' => [], 'c' => new stdClass() ] ];

		// JSON.stringify() escapes neither slashes nor unicode, and older editors didn't escape < or >
		$json = wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		$email = new Email();
		$email->create( [ 'title' => 'Editor', 'subject' => 'Editor', 'content' => self::editor_content( $json ) ] );
		$email = new Email( $email->get_id() );

		$doc = new Email_Block_Document( $email->get_content() );

		$this->assertTrue( $doc->is_valid(), implode( "\n", $doc->errors() ) );
		$this->assertSame( json_decode( $json, true ), $doc->get( 't' )['props'] );

		// empty objects stay objects, so the editor reads {} back as {}
		$this->assertStringContainsString( '"b":[],"c":{}', $email->get_content() );

		// < and > are escaped, so the comment can't end early
		$this->assertStringNotContainsString( '-->"', $email->get_content() );
		$this->assertStringContainsString( '-->', $email->get_content() );

		// saving again changes nothing
		$this->assertSame( $email->get_content(), email_kses( $email->get_content() ) );
	}

	public function test_saving_writes_comments_like_before() {

		// the editor's spacing inside comments is taken out, as before, and plain settings are untouched
		$json = '{"p":{"fontSize":14,"lineHeight":"1.4","fontFamily":"Arial, sans-serif"},"a":{"color":"#488aff"},"h1":{}}';
		$out  = email_kses( self::editor_content( $json ) );

		$this->assertStringContainsString( '<tr><!--text:t ' . $json . '--><td id="b-t"', $out );
		$this->assertStringContainsString( '</td><!--/text:t--></tr>', $out );

		// other comments are sanitized as before
		$this->assertSame( '<!--START:COLUMN-->', email_kses( '<!-- START:COLUMN -->' ) );
	}

	public function test_a_comment_whose_settings_are_not_json_is_sanitized_as_before() {

		// already broken, like the emails saved before this was fixed: left as it is for kses
		$this->assertStringContainsString(
			'<tr><!--text:t {"title":""quoted" title"}--><td id="b-t"',
			email_kses( self::editor_content( '{"title":""quoted" title"}' ) )
		);
	}

	public function test_the_renderer_writes_comments_as_they_are_saved() {

		$renderer = new Email_Block_Renderer( [ 'template' => 'boxed', 'width' => 600 ] );
		$out      = $renderer->render( $this->tricky_specs() );

		$this->assertNotWPError( $out );
		$this->assertStringContainsString( '>', $out['content'] );

		$comments = function ( string $html ): array {
			preg_match_all( '/<!--[a-z]+:[A-Za-z0-9-]+ \{.*?\}-->/', $html, $matches );

			return $matches[0];
		};

		$this->assertNotEmpty( $comments( $out['content'] ) );
		$this->assertSame( $comments( $out['content'] ), $comments( email_kses( $out['content'] ) ) );
	}
}
