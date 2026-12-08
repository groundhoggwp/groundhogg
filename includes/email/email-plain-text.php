<?php

namespace Groundhogg;

use WP_HTML_Processor;
use WP_HTML_Tag_Processor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTML as the plain text version of an email, the same as __extractPlainText() in email-block-editor.js makes it
 *
 * The HTML is read into a tree with WordPress's HTML API, like DOMParser in the editor, and walked the same way:
 * - Bold, italics, strikethrough, code and the like are just their words, and headings are paragraphs, because once
 *   that's Markdown it can't be told apart from text like __init__ or "# of items" to take it out again.
 * - Paragraphs and headings start on a new line, after a blank line unless they come first. Divs, tables, rows and
 *   cells start on a new line, so the columns of a layout table don't run together.
 * - Lists are "- item" and "1. item", a <br> is a line break and a <hr> is "---".
 * - Links and images stay Markdown, which can be told apart, and are made readable when the email is sent, once the
 *   merge tags in their urls are replaced, see markdown_to_plain_text().
 * - What isn't shown, like the <head>, styles, scripts and comments, such as Outlook's conditional ones, is left out.
 *
 * < and > in the text stay encoded, so it can't become a tag.
 *
 * @see html2plaintext()
 */
class Email_Plain_Text {

	/**
	 * Elements whose contents aren't shown
	 */
	const HIDDEN = [ 'HEAD', 'TITLE', 'STYLE', 'SCRIPT', 'NOSCRIPT', 'TEMPLATE', 'OBJECT', 'EMBED', 'NOEMBED', 'IFRAME' ];

	/**
	 * Elements that start after a blank line, unless they come first
	 */
	const PARAGRAPHS = [ 'P', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' ];

	/**
	 * Elements that start on a new line, unless they come first
	 */
	const BLOCKS = [
		'DIV',
		'TABLE',
		'THEAD',
		'TBODY',
		'TFOOT',
		'TR',
		'TD',
		'TH',
		'BLOCKQUOTE',
		'CENTER',
		'SECTION',
		'ARTICLE',
		'HEADER',
		'FOOTER',
		'ASIDE',
		'NAV',
		'MAIN',
		'FIGURE',
		'FIGCAPTION',
		'ADDRESS',
		'PRE',
		'DL',
		'DT',
		'DD',
	];

	/**
	 * Elements that WP_HTML_Tag_Processor reads as one token with their contents, so they have no closer
	 */
	const ATOMIC = [ 'SCRIPT', 'STYLE', 'TITLE', 'TEXTAREA', 'IFRAME', 'NOEMBED', 'NOFRAMES', 'XMP' ];

	/**
	 * HTML as plain text
	 *
	 * @param string $html a whole document or a fragment, like a block's HTML
	 *
	 * @return string
	 */
	public static function from_html( string $html ): string {

		if ( trim( $html ) === '' ) {
			return '';
		}

		$text = str_replace( [ "\r\n", "\r" ], "\n", self::children( self::tree( $html ) ) );

		// no spaces at the end of a line, and no more than one blank line in a row. Unicode, so the \xA0 byte of a
		// non-breaking space in UTF-8 isn't taken for a space by itself.
		$tidied = preg_replace( [ '~\h+$~mu', "~\n{3,}~u" ], [ '', "\n\n" ], $text );

		return trim( is_string( $tidied ) ? $tidied : $text );
	}

	/**
	 * The HTML as a tree, like DOMParser makes it in the editor
	 *
	 * WP_HTML_Processor reads it as a browser would, closing what's left open and putting what belongs in the <head>
	 * there. It stops at markup it doesn't support yet, and then WP_HTML_Tag_Processor reads it as it's written.
	 *
	 * @param string $html
	 *
	 * @return object
	 */
	protected static function tree( string $html ) {

		$processor = WP_HTML_Processor::create_full_parser( $html );

		if ( $processor ) {

			$tree = self::read( $processor );

			if ( $processor->get_last_error() === null ) {
				return $tree;
			}
		}

		return self::read( new WP_HTML_Tag_Processor( $html ) );
	}

	/**
	 * Read the elements and text of HTML into a tree
	 *
	 * @param WP_HTML_Tag_Processor $processor or a WP_HTML_Processor
	 *
	 * @return object a #root node, with its children
	 */
	protected static function read( WP_HTML_Tag_Processor $processor ) {

		$root  = self::node( '#root' );
		$stack = [ $root ];
		$full  = $processor instanceof WP_HTML_Processor;

		while ( $processor->next_token() ) {

			$parent = end( $stack );

			switch ( $processor->get_token_type() ) {

				case '#text':
					$parent->children[] = $processor->get_modifiable_text();
					break;

				case '#tag':

					$name = $processor->get_tag();

					// close the nearest open element of that name, and anything left open in it
					if ( $processor->is_tag_closer() ) {

						for ( $i = count( $stack ) - 1; $i > 0; $i -- ) {
							if ( $stack[ $i ]->name === $name ) {
								$stack = array_slice( $stack, 0, $i );
								break;
							}
						}

						break;
					}

					// WP_HTML_Processor closes what a browser would. Read as written, close at least the commonest:
					// a link in a link, and a paragraph, list item or cell left open before the next.
					if ( ! $full ) {
						$stack  = self::close_for( $stack, $name );
						$parent = end( $stack );
					}

					$node = self::node( $name );

					foreach ( [ 'href', 'src', 'alt' ] as $attribute ) {
						$value = $processor->get_attribute( $attribute );

						$node->attributes[ $attribute ] = is_string( $value ) ? $value : '';
					}

					$parent->children[] = $node;

					$has_closer = $full ? $processor->expects_closer() : ! ( WP_HTML_Processor::is_void( $name ) || in_array( $name, self::ATOMIC, true ) );

					if ( $has_closer ) {
						$stack[] = $node;
					}

					break;
			}
		}

		return $root;
	}

	/**
	 * The open elements, without the ones an element of this name closes when it starts
	 *
	 * @param object[] $stack the open elements, the #root first
	 * @param string   $name  the element that starts
	 *
	 * @return object[]
	 */
	protected static function close_for( array $stack, string $name ): array {

		$top = count( $stack ) - 1;

		if ( $name === 'A' ) {
			for ( $i = $top; $i > 0; $i -- ) {
				if ( $stack[ $i ]->name === 'A' ) {
					return array_slice( $stack, 0, $i );
				}
			}

			return $stack;
		}

		if ( $top > 0 && $stack[ $top ]->name === $name && in_array( $name, [ 'P', 'LI', 'DT', 'DD', 'TR', 'TD', 'TH', 'OPTION' ], true ) ) {
			return array_slice( $stack, 0, $top );
		}

		return $stack;
	}

	/**
	 * @param string $name
	 *
	 * @return object
	 */
	protected static function node( string $name ) {
		return (object) [
			'name'       => $name,
			'attributes' => [],
			'children'   => [],
		];
	}

	/**
	 * The text of a node's children
	 *
	 * @param object $node
	 *
	 * @return string
	 */
	protected static function children( $node ): string {

		$text  = '';
		$index = 0;

		foreach ( $node->children as $child ) {

			if ( is_string( $child ) ) {

				// text right in a list is the space between its items
				if ( ! in_array( $node->name, [ 'UL', 'OL' ], true ) ) {
					$text .= self::encode( $child );
				}

				continue;
			}

			// its place among the elements next to it, like in the editor
			$text .= self::element( $child, $index ++, $node->name );
		}

		return $text;
	}

	/**
	 * The text of an element
	 *
	 * @param object $node
	 * @param int    $index  its place among its parent's elements
	 * @param string $parent the name of its parent
	 *
	 * @return string
	 */
	protected static function element( $node, int $index, string $parent ): string {

		if ( in_array( $node->name, self::HIDDEN, true ) ) {
			return '';
		}

		$text = self::children( $node );

		switch ( $node->name ) {

			case 'A':
				return '[' . $text . '](' . self::encode( $node->attributes['href'] ) . ')';

			case 'BR':
				return "\n";

			case 'IMG':
				$alt = $node->attributes['alt'] !== '' ? $node->attributes['alt'] : 'image';

				return '![' . self::encode( $alt ) . '](' . self::encode( $node->attributes['src'] ) . ')';

			case 'LI':
				return "\n" . ( $parent === 'OL' ? ( $index + 1 ) . '. ' : '- ' ) . $text;

			case 'HR':
				return "\n---";

			case 'UL':
			case 'OL':
				return ( $index > 0 ? "\n" : '' ) . $text;
		}

		if ( in_array( $node->name, self::PARAGRAPHS, true ) ) {
			return ( $index > 0 ? "\n\n" : "\n" ) . $text;
		}

		if ( in_array( $node->name, self::BLOCKS, true ) ) {
			return ( $index > 0 ? "\n" : '' ) . $text;
		}

		return $text;
	}

	/**
	 * Text with < and > encoded, so it can't become a tag
	 *
	 * @param string $text
	 *
	 * @return string
	 */
	protected static function encode( string $text ): string {
		return str_replace( [ '<', '>' ], [ '&lt;', '&gt;' ], $text );
	}
}
