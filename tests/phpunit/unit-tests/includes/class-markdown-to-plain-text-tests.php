<?php

use function Groundhogg\html2plaintext;
use function Groundhogg\markdown_to_plain_text;

/**
 * The plain text version of an email has its links and images in Markdown, which reads badly as it is: a logo came
 * out as "[![Logo](https://...)](https://...)", and some clients show that as the inbox preview.
 *
 * @see markdown_to_plain_text()
 * @see html2plaintext()
 */
class Markdown_To_Plain_Text_Tests extends GH_UnitTestCase {

	public function test_an_email_made_by_the_editor_reads_as_plain_text() {

		// like the editor's plain text: a linked logo, headings, linked images, buttons, a list, a footer
		$markdown = <<<MD
[![Example Spa Logo Banner](https://example.com/logo.png)](https://example.com/)


Last-Minute Availabilities


Available Space for: Friday

[![image](https://example.com/reception.jpg)](https://example.com/spa/)


Escape into tranquility.



Hand &amp; Foot Availability


Get ready for the holidays.

[BOOK NOW](https://example.com/spa/hands-feet/)

![image](https://example.com/hours.jpg)

---


Gift Cards

[![Gift cards for every occasion](https://example.com/gift.png)](https://example.com/gift-cards/)

- Hotel Accommodations
- Dining at The Bar &amp; Restaurant

[![Example Spa Logo](https://example.com/logo-gold.png)](www.example.com)

Copyright Example Spa
1 Main Street, Town
[1 (855) 555-0100](tel:1%20(855)%20555-0100) | [Privacy Policy](https://example.com/privacy/)
Don't want these emails? [Unsubscribe](https://example.com/gh/preferences/manage/?pk=abc&ge=1).
MD;

		$expected = <<<TXT
Last-Minute Availabilities

Available Space for: Friday

Escape into tranquility.

Hand & Foot Availability

Get ready for the holidays.

BOOK NOW (https://example.com/spa/hands-feet/)

---

Gift Cards

Gift cards for every occasion (https://example.com/gift-cards/)

- Hotel Accommodations
- Dining at The Bar & Restaurant

Copyright Example Spa
1 Main Street, Town
1 (855) 555-0100 | Privacy Policy (https://example.com/privacy/)
Don't want these emails? Unsubscribe (https://example.com/gh/preferences/manage/?pk=abc&ge=1).
TXT;

		$this->assertSame( $expected, markdown_to_plain_text( $markdown ) );
	}

	public function test_images_are_left_out_unless_linked_with_alt_text_that_says_something() {

		$this->assertSame( '', markdown_to_plain_text( '![A beach at sunset](https://example.com/a.jpg)' ) );
		$this->assertSame( '', markdown_to_plain_text( '[![image](https://example.com/a.jpg)](https://example.com/)' ) );
		$this->assertSame( '', markdown_to_plain_text( '[![](https://example.com/a.jpg)](https://example.com/)' ) );
		$this->assertSame( '', markdown_to_plain_text( '[![Acme logo](https://example.com/a.jpg)](https://example.com/)' ) );
		$this->assertSame( 'Shop the sale (https://example.com/sale/)', markdown_to_plain_text( '[![Shop the sale](https://example.com/a.jpg)](https://example.com/sale/)' ) );
	}

	public function test_links_say_where_they_go_once() {

		$this->assertSame( 'Read more (https://example.com/post/)', markdown_to_plain_text( '[Read more](https://example.com/post/)' ) );
		$this->assertSame( 'https://example.com/', markdown_to_plain_text( '[https://example.com/](https://example.com/)' ) );
		$this->assertSame( 'https://example.com', markdown_to_plain_text( '[example.com](https://example.com)' ) );
		$this->assertSame( 'jo@example.com', markdown_to_plain_text( '[jo@example.com](mailto:jo@example.com)' ) );
		$this->assertSame( '(555) 010-0100', markdown_to_plain_text( '[(555) 010-0100](tel:5550100100)' ) );
		$this->assertSame( 'Nowhere', markdown_to_plain_text( '[Nowhere](#)' ) );
		$this->assertSame( 'Facebook (https://facebook.com/x) | Instagram (https://instagram.com/x)', markdown_to_plain_text( '[Facebook](https://facebook.com/x) | [Instagram](https://instagram.com/x)' ) );
		$this->assertSame( 'Docs (https://example.com/a_b_c/__init__)', markdown_to_plain_text( '[Docs](https://example.com/a_b_c/__init__)' ) );
	}

	public function test_links_that_go_nowhere_useful() {

		$this->assertSame( 'Jump', markdown_to_plain_text( '[Jump](#section)' ) );
		$this->assertSame( 'Click', markdown_to_plain_text( '[Click](javascript:alert(1))' ) );
		$this->assertSame( 'jo@example.com', markdown_to_plain_text( '[jo@example.com](mailto:jo@example.com?subject=Hi)' ) );
	}

	public function test_the_text_is_not_taken_for_markdown() {

		// the editor doesn't write emphasis or headings in Markdown any more, so these are what someone typed
		foreach ( [
			'__init__ and __FILE__ and *starred* and snake_case',
			'# of items: 5',
			'* Terms apply',
			'Name: __________ Date: ______',
			'Rated ***** by users',
			'_john_@example.com',
		] as $text ) {
			$this->assertSame( $text, markdown_to_plain_text( $text ) );
		}
	}

	public function test_line_breaks_and_blank_lines() {

		$this->assertSame( "line one\nline two", markdown_to_plain_text( "line one  \nline two" ) );
		$this->assertSame( "a\n\nb", markdown_to_plain_text( "a\n\n\n\n\nb" ) );
		$this->assertSame( "a\n\nb", markdown_to_plain_text( "a\r\n\r\nb" ) );
	}

	public function test_trimming_a_link_text_cannot_make_a_tag() {

		// strip_tags() keeps a "<" before a space, and the space must not be trimmed away from it
		$this->assertSame( 'x < img src=x onerror=alert(1)>', markdown_to_plain_text( '[x < ](#)img src=x onerror=alert(1)>' ) );
		$this->assertSame( '5550100100 < img src=x onerror=alert(1)>', markdown_to_plain_text( '[5550100100 < ](tel:5550100100)img src=x onerror=alert(1)>' ) );
		$this->assertSame( "x <\nimg>", markdown_to_plain_text( "[x <\n](#)img>" ) );

		// and whatever could still start a tag is encoded
		foreach ( [ '<img src=x onerror=alert(1)>', '</p>', '<!-- x -->', '<?php' ] as $markup ) {
			$this->assertStringNotContainsString( '<' . substr( $markup, 1, 1 ), markdown_to_plain_text( 'a ' . $markup ) );
		}

		$this->assertSame( '1 < 2 and 3 > 2', markdown_to_plain_text( '1 < 2 and 3 > 2' ) );
	}

	public function test_a_very_long_url_does_not_lose_the_text() {

		$data = 'data:image/png;base64,' . str_repeat( 'A', 50000 );

		$this->assertSame( "Intro\n\nOutro", markdown_to_plain_text( "Intro\n\n![image]($data)\n\nOutro" ) );
		$this->assertSame( 'Go (https://example.com/?q=' . str_repeat( 'b', 50000 ) . ')', markdown_to_plain_text( '[Go](https://example.com/?q=' . str_repeat( 'b', 50000 ) . ')' ) );
	}

	public function test_what_a_left_out_image_or_link_leaves_behind_is_tidied() {

		// a signature with an image before the name, and social links where the first one has no name
		$markdown = "![avatar](https://example.com/me.png) Adrian\n[](https://facebook.com/x) | [Instagram](https://instagram.com/x) | [](https://x.com/x)\n[A](https://a.com) | [](https://b.com) | [C](https://c.com)\n  - nested item";

		$this->assertSame( "Adrian\nInstagram (https://instagram.com/x)\nA (https://a.com) | C (https://c.com)\n  - nested item", markdown_to_plain_text( $markdown ) );
	}

	public function test_entities_are_decoded_but_angle_brackets_stay_encoded() {

		// the editor's plain text preview shows it as HTML, so decoded < and > could make markup
		$this->assertSame( 'Tom & Jerry’s &lt;b&gt;', markdown_to_plain_text( 'Tom &amp; Jerry&#8217;s &lt;b&gt;' ) );
	}

	/*
	 * html2plaintext(), the HTML of a block or an email as plain text, like the editor makes it
	 */

	public function test_emphasis_and_headings_are_just_their_words() {

		$this->assertSame(
			"Big news\n\nHello there, it's on sale and gone and code.",
			html2plaintext( '<h2 style="color:red">Big <em>news</em></h2><p><b>Hello </b>there, it\'s <strong class="x">on sale</strong> and <del>gone</del> and <code>code</code>.</p>' )
		);
	}

	public function test_links_and_images_stay_markdown_for_when_the_email_is_sent() {

		// the url can be a merge tag until then
		$this->assertSame(
			"[Confirm](#confirmation_link#) and [![Logo](https://example.com/logo.png)](https://example.com/)",
			html2plaintext( '<p><a href="#confirmation_link#">Confirm</a> and <a href="https://example.com/"><img src="https://example.com/logo.png" alt="Logo"></a></p>' )
		);
	}

	public function test_lists_breaks_and_dividers() {

		$this->assertSame( "- one\n- two", html2plaintext( '<ul><li>one</li><li>two</li></ul>' ) );
		$this->assertSame( "1. first\n2. second", html2plaintext( '<ol><li>first</li><li>second</li></ol>' ) );
		$this->assertSame( "line one\nline two", html2plaintext( '<p>line one<br>line two</p>' ) );
		$this->assertStringContainsString( '---', html2plaintext( '<p>a</p><hr><p>b</p>' ) );
	}

	public function test_a_list_ends_with_a_blank_line_like_in_the_editor() {

		$this->assertSame( "Some:\n\n- one\n- two\n\n1. first\n\nAfter", html2plaintext( '<p>Some:</p><ul><li>one</li><li>two</li></ul><ol><li>first</li></ol><p>After</p>' ) );
	}

	public function test_merge_tags_in_links_are_not_encoded() {

		$this->assertSame(
			'[unsubscribe](http://{unsubscribe_link}) and [confirm]({confirmation_link})',
			html2plaintext( '<p><a href="http://{unsubscribe_link}">unsubscribe</a> and <a href="{confirmation_link}">confirm</a></p>' )
		);
	}

	public function test_a_non_breaking_space_is_not_cut_in_half() {

		// \h without the u flag takes the \xA0 byte of a non-breaking space in UTF-8 for a space, and leaves the \xC2
		foreach ( [ html2plaintext( '<p>ways.&nbsp;</p><p>caf&eacute;&nbsp;x</p>' ), markdown_to_plain_text( "ways.\u{a0}\n\u{a0}Hi |\u{a0}" ) ] as $text ) {
			$this->assertTrue( mb_check_encoding( $text, 'UTF-8' ), bin2hex( $text ) );
		}

		$this->assertSame( "ways.\n\ncafé\u{a0}x", html2plaintext( '<p>ways.&nbsp;</p><p>caf&eacute;&nbsp;x</p>' ) );
	}

	public function test_text_that_looks_like_markdown_is_kept() {

		$this->assertSame( '__init__ and # of items and *starred*', html2plaintext( '<p>__init__ and # of items and *starred*</p>' ) );
		$this->assertSame( '', html2plaintext( '' ) );
	}
}
