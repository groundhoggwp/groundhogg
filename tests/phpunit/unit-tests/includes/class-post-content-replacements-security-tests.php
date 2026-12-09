<?php

use function Groundhogg\do_html_replacements;
use function Groundhogg\replacements;

/**
 * Merge tags in post content, through [ghr] or a block with ghReplacements on, are replaced
 * after kses checked the post. Replacing them must not change the structure of the author's HTML.
 *
 * @see \Groundhogg\Html_Merge_Tags
 * @see \Groundhogg\do_html_replacements()
 * @see \Groundhogg\Shortcodes::merge_replacements_shortcode()
 * @see \Groundhogg\do_replacements_when_rendering_blocks()
 */
class Post_Content_Replacements_Security_Tests extends GH_UnitTestCase {

	// The reported payload: the merge tag spans the end of one attribute and the start of the next element
	const ATTRIBUTE_JOIN = '<img title="{plain_context.x">}<b title=" src=x onerror=alert(document.domain)">L1</b>';

	const TEST_CODES = [
		'gh_test_html'  => '<b>bold</b>',
		'gh_test_quote' => 'x" onmouseover="alert(1)',
		'gh_test_amp'   => 'Tom &amp; Jerry',
		'gh_test_url'   => 'https://example.com/?a=1&b=2',
		'gh_test_js'    => 'javascript:alert(1)',
		'gh_test_js2'   => "java\tscript&#58;alert(1)",
		'gh_test_rel'   => 'page/sub?a=1',
		'gh_test_close' => '</script><img src=x onerror=alert(1)>',
		// a value with a merge tag in it, which Replacements::escape_merge_tags() encodes
		'gh_test_tag'   => '{first::PWN}',
		'gh_test_inner' => '<b title="{first::PWN}">b</b>',
	];

	public function setUp(): void {
		parent::setUp();

		foreach ( self::TEST_CODES as $code => $value ) {
			replacements()->add( $code, function () use ( $value ) {
				return $value;
			} );
		}
	}

	public function tearDown(): void {
		foreach ( array_keys( self::TEST_CODES ) as $code ) {
			replacements()->remove( $code );
		}

		parent::tearDown();
	}

	protected function assertHasSubstring( $needle, $haystack ) {
		$this->assertNotFalse( strpos( $haystack, $needle ), "Failed asserting that '$haystack' contains '$needle'." );
	}

	protected function assertNoSubstring( $needle, $haystack ) {
		$this->assertFalse( strpos( $haystack, $needle ), "Failed asserting that '$haystack' does not contain '$needle'." );
	}

	public function test_shortcode_merge_tag_cannot_join_attributes() {
		// the merge tag spans markup, so it isn't replaced and the HTML stays as kses saw it
		$this->assertSame( self::ATTRIBUTE_JOIN, do_shortcode( '[ghr]' . self::ATTRIBUTE_JOIN . '[/ghr]' ) );
	}

	public function test_shortcode_alias_is_covered_too() {
		$this->assertSame( self::ATTRIBUTE_JOIN, do_shortcode( '[gh_replacements]' . self::ATTRIBUTE_JOIN . '[/gh_replacements]' ) );
	}

	public function test_block_merge_tag_cannot_join_attributes() {
		$html = do_blocks( '<!-- wp:paragraph {"ghReplacements":true} --><p>' . self::ATTRIBUTE_JOIN . '</p><!-- /wp:paragraph -->' );

		$this->assertHasSubstring( self::ATTRIBUTE_JOIN, $html );
	}

	public function test_merge_tags_in_text_are_replaced() {
		$this->assertSame( '<p>Hi Friend</p><p>Bye Pal</p>', do_shortcode( '[ghr]<p>Hi {first::Friend}</p><p>Bye {first::Pal}</p>[/ghr]' ) );
	}

	public function test_merge_tag_values_in_text_are_still_html() {
		$this->assertSame( '<p><b>bold</b></p>', do_html_replacements( '<p>{gh_test_html}</p>' ) );
	}

	public function test_merge_tag_values_cannot_break_out_of_an_attribute() {
		$html = do_html_replacements( '<span title="{gh_test_quote}">a</span>' );

		$this->assertSame( '<span title="x&quot; onmouseover=&quot;alert(1)">a</span>', $html );
	}

	public function test_attribute_values_are_not_double_encoded() {
		$this->assertSame( '<span title="Tom &amp; Jerry">a</span>', do_html_replacements( '<span title="{gh_test_amp}">a</span>' ) );
	}

	public function test_merge_tags_next_to_text_in_an_attribute() {
		$this->assertSame( '<span title="Hi Friend &amp; co">a</span>', do_html_replacements( '<span title="Hi {first::Friend} &amp; co">a</span>' ) );
	}

	public function test_url_attributes_keep_their_url() {
		$this->assertSame( '<a href="https://example.com/?a=1&b=2">a</a>', do_html_replacements( '<a href="{gh_test_url}">a</a>' ) );
	}

	public function test_relative_urls_are_left_relative() {
		$this->assertSame( '<a href="page/sub?a=1">a</a><a href="/x/page/sub?a=1">b</a>', do_html_replacements( '<a href="{gh_test_rel}">a</a><a href="/x/{gh_test_rel}">b</a>' ) );
	}

	public function test_url_attributes_drop_protocols_that_are_not_allowed() {
		$this->assertSame( '<a href="alert(1)">a</a>', do_html_replacements( '<a href="{gh_test_js}">a</a>' ) );

		$html = do_html_replacements( '<a href="{gh_test_js2}">a</a><form action="{gh_test_js}"></form>' );

		$this->assertNoSubstring( 'script:', $html );
		$this->assertNoSubstring( 'script&#58;', $html );
		$this->assertHasSubstring( 'action="alert(1)"', $html );
	}

	public function test_title_and_textarea_are_left_alone() {
		// in <math> a browser reads a <title>'s contents as markup, so a value there could add an element
		$html = '<math><title>{first::&lt;img src=x onerror=alert(1)&gt;}</title></math><textarea>{first::Friend}</textarea>';

		$this->assertSame( $html, do_shortcode( '[ghr]' . $html . '[/ghr]' ) );
	}

	public function test_merge_tags_in_a_script_are_replaced_unless_they_would_close_it() {
		$this->assertSame( '<script>var n = "Friend";</script>', do_html_replacements( '<script>var n = "{first::Friend}";</script>' ) );

		$html = '<script>{gh_test_close}</script>';
		$this->assertSame( $html, do_html_replacements( $html ) );
	}

	public function test_escaped_merge_tags_in_attributes_stay_escaped_for_the_next_pass() {
		$once = do_html_replacements( '<span title="{gh_test_tag}">a</span>' );

		$this->assertSame( '<span title="&#123;first::PWN&#125;">a</span>', $once );
		// nested blocks with merge tags on, or [ghr] in one, replace the same HTML again
		$this->assertSame( $once, do_html_replacements( $once ) );
	}

	public function test_values_are_not_parsed_again_however_many_replacements_there_are() {
		// the HTML API flushes its own edits after 1000 of them, which must not re-read a value or skip a token
		$html = str_repeat( '<i title="{first::x}">x</i>', 1001 ) . '<p>{gh_test_inner}</p><a href="{gh_test_url}">a</a>';

		$result = do_html_replacements( $html );

		$this->assertSame( 1001, substr_count( $result, '<i title="x">x</i>' ) );
		$this->assertHasSubstring( '<p><b title="&#123;first::PWN&#125;">b</b></p>', $result );
		$this->assertHasSubstring( 'href="https://example.com/?a=1&b=2"', $result );
	}

	public function test_merge_tags_in_comments_are_left_alone() {
		$this->assertSame( '<!-- {first::Friend} --><p>Friend</p>', do_html_replacements( '<!-- {first::Friend} --><p>{first::Friend}</p>' ) );
	}

	public function test_nested_shortcode_output_is_replaced_too() {
		add_shortcode( 'gh_test_form', function () {
			return '<form class="gh-test"><input type="text" name="a" value="{first::Friend}"></form>';
		} );

		$html = do_shortcode( '[ghr][gh_test_form][/ghr]' );

		remove_shortcode( 'gh_test_form' );

		$this->assertSame( '<form class="gh-test"><input type="text" name="a" value="Friend"></form>', $html );
	}

	public function test_html_without_merge_tags_is_returned_as_is() {
		$html = '<p class="a">Nothing to <b>see</b> {here</p>';

		$this->assertSame( $html, do_html_replacements( $html ) );
	}
}
