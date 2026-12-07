<?php

use function Groundhogg\array_to_atts;
use function Groundhogg\html;
use function Groundhogg\replacements;

/**
 * The {posts} merge tag and the HTML helpers it builds its markup with.
 *
 * A Contributor can put [ghr]{posts.layout=...}[/ghr] in a post, so the layout
 * must never end up as an element name it chose.
 *
 * @see \Groundhogg\Replacements::posts()
 * @see \Groundhogg\Utils\HTML::e()
 * @see \Groundhogg\Utils\HTML::wrap()
 * @see \Groundhogg\array_to_atts()
 */
class Posts_Merge_Tag_Security_Tests extends GH_UnitTestCase {

	protected function assertHasSubstring( $needle, $haystack ) {
		$this->assertNotFalse( strpos( $haystack, $needle ), "Failed asserting that '$haystack' contains '$needle'." );
	}

	protected function assertNoSubstring( $needle, $haystack ) {
		$this->assertFalse( strpos( $haystack, $needle ), "Failed asserting that '$haystack' does not contain '$needle'." );
	}

	public function test_e_replaces_a_tag_name_that_carries_attributes() {
		$html = html()->e( 'svg/onload=eval(ghx.textContent)', [], 'x' );

		$this->assertSame( '<div>x</div>', $html );
	}

	public function test_e_replaces_a_tag_name_with_spaces_or_brackets() {
		$this->assertSame( '<div>x</div>', html()->e( 'svg onload=alert(1)', [], 'x' ) );
		$this->assertSame( '<div>x</div>', html()->e( 'b><script>alert(1)</script', [], 'x' ) );
		$this->assertSame( '<div>x</div>', html()->wrap( 'x', 'img src=x onerror=alert(1)' ) );
	}

	public function test_e_keeps_valid_tag_names() {
		$this->assertSame( '<ul><li>a</li></ul>', html()->e( 'ul', [], html()->e( 'li', [], 'a' ) ) );
		$this->assertSame( '<gh-thing>x</gh-thing>', html()->e( 'gh-thing', [], 'x' ) );
		$this->assertSame( '<h2>x</h2>', html()->e( 'h2', [], 'x' ) );
		$this->assertSame( '<br />', html()->e( 'br' ) );
		$this->assertHasSubstring( '<img src="https://example.com/a.png"', html()->e( 'img', [ 'src' => 'https://example.com/a.png' ] ) );
	}

	public function test_string_style_cannot_break_out_of_the_attribute() {
		$atts = array_to_atts( [ 'style' => 'color:red" onmouseover="alert(1)' ] );

		$this->assertNoSubstring( '" onmouseover', $atts );
		$this->assertSame( 'style="color:red&quot; onmouseover=&quot;alert(1)"', $atts );
	}

	public function test_array_style_is_unchanged() {
		$this->assertSame( 'style="color:red;font-size:12px;"', array_to_atts( [ 'style' => [ 'color' => 'red', 'fontSize' => 12 ] ] ) );
	}

	public function test_posts_merge_tag_ignores_an_unknown_layout() {
		self::factory()->post->create( [ 'post_title' => 'Hello posts', 'post_status' => 'publish' ] );

		$html = do_shortcode( '[ghr]{posts.layout=svg/onload=eval(ghx.textContent)}[/ghr]' );

		$this->assertNoSubstring( 'onload', $html );
		$this->assertNoSubstring( '<svg', $html );
		$this->assertHasSubstring( '<ul>', $html );
		$this->assertHasSubstring( 'Hello posts', $html );
	}

	public function test_posts_merge_tag_keeps_known_layouts() {
		self::factory()->post->create( [ 'post_title' => 'Hello posts', 'post_status' => 'publish' ] );

		$this->assertHasSubstring( '<ol>', do_shortcode( '[ghr]{posts.layout=ol}[/ghr]' ) );
		$this->assertHasSubstring( '<h3', do_shortcode( '[ghr]{posts.layout=h3}[/ghr]' ) );
		$this->assertHasSubstring( 'email-columns grid', do_shortcode( '[ghr]{posts.layout=grid}[/ghr]' ) );
	}

	public function test_card_padding_only_reads_the_four_sides() {
		self::factory()->post->create( [ 'post_title' => 'Hello posts', 'post_status' => 'publish' ] );

		$html = replacements()->posts( [
			'layout'    => 'cards',
			'cardStyle' => [
				'padding' => [
					'top'       => 5,
					'right'     => '6',
					'bottom'    => 7,
					'left'      => 8,
					// these used to be extract()ed over the closure's own variables
					'props'     => 'not props',
					'thumbnail' => 'not a callback',
				]
			],
		] );

		$this->assertHasSubstring( 'padding:5px 6px 7px 8px', $html );
		$this->assertHasSubstring( 'Hello posts', $html );
	}
}
