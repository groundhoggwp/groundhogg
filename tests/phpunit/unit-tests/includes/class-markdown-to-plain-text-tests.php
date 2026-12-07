<?php

use function Groundhogg\markdown_to_plain_text;

/**
 * The plain text version of an email is made in Markdown, which reads badly as it is: a logo came out as
 * "[![Logo](https://...)](https://...)", and some clients show that as the inbox preview.
 *
 * @see markdown_to_plain_text()
 */
class Markdown_To_Plain_Text_Tests extends GH_UnitTestCase {

	public function test_an_email_made_by_the_editor_reads_as_plain_text() {

		// like the editor's plain text: a linked logo, headings with emphasis, linked images, buttons, a list, a footer
		$markdown = <<<MD
[![Example Spa Logo Banner](https://example.com/logo.png)](https://example.com/)


Last-Minute Availabilities


### *Available Space for: Friday*

[![image](https://example.com/reception.jpg)](https://example.com/spa/)


##### *Escape into tranquility. *



### __Hand &amp; Foot Availability__


Get ready for the holidays.

[BOOK NOW](https://example.com/spa/hands-feet/)

![image](https://example.com/hours.jpg)

---


## Gift Cards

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
	}

	public function test_emphasis_markers_go_but_not_the_underscores_and_asterisks_in_words_and_urls() {

		$this->assertSame( 'bold and bold and italic and italic and gone and code', markdown_to_plain_text( '**bold** and __bold__ and *italic* and _italic_ and ~~gone~~ and `code`' ) );
		$this->assertSame( 'snake_case_name and 2*3*4 and 5 * 6', markdown_to_plain_text( 'snake_case_name and 2*3*4 and 5 * 6' ) );
		$this->assertSame( 'Docs (https://example.com/a_b_c/__init__)', markdown_to_plain_text( '[Docs](https://example.com/a_b_c/__init__)' ) );
	}

	public function test_headings_lists_and_line_breaks() {

		$this->assertSame( "Title\n\nSub title", markdown_to_plain_text( "# Title\n\n###### Sub title" ) );
		$this->assertSame( "- one\n- two\n1. first", markdown_to_plain_text( " * one\n * two\n1. first" ) );
		$this->assertSame( "line one\nline two", markdown_to_plain_text( "line one  \nline two" ) );
		$this->assertSame( "a\n\nb", markdown_to_plain_text( "a\n\n\n\n\nb" ) );
	}

	public function test_entities_are_decoded_but_angle_brackets_stay_encoded() {

		// the editor's plain text preview shows it as HTML, so decoded < and > could make markup
		$this->assertSame( 'Tom & Jerry’s &lt;b&gt;', markdown_to_plain_text( 'Tom &amp; Jerry&#8217;s &lt;b&gt;' ) );
	}
}
