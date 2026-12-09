<?php

namespace Groundhogg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces merge tags in HTML without letting a merge tag change the HTML's structure.
 *
 * Replacing merge tags across the whole string lets one span markup: in
 * <img title="{x">}<b title=" onerror=alert(1)"> the tag {x">} starts inside one attribute and
 * ends in the next element, so replacing it joins them and moves onerror out of its quotes.
 * kses can't catch that because it checked the HTML before the merge tags were replaced.
 *
 * So merge tags are only replaced inside a single run of text or a single attribute value:
 * - In text, the value is inserted as HTML, the same as before, so codes like {posts} still output markup.
 * - In an attribute, quotes and angle brackets in the result are encoded, and URL attributes lose protocols kses doesn't allow.
 * - In <script> and <style>, a result that would close the element is left out.
 * Merge tags anywhere else are left as they are, like ones spanning markup, in comments, or in <textarea> and <title>.
 * <textarea> and <title> are skipped because in <svg> and <math> a browser reads their contents as markup,
 * which the tag processor can't tell.
 *
 * The replacements are spliced in from the original HTML's offsets once the whole document has been read,
 * so a value is never parsed again and nothing the processor flushes along the way can move the offsets.
 * Merge tags are matched in the raw HTML, the same as do_replacements(), so a value's merge tags that
 * Replacements::escape_merge_tags() encoded as &#123; and &#125; are never picked up by a later pass.
 */
class Html_Merge_Tags extends \WP_HTML_Tag_Processor {

	/**
	 * Elements whose contents are raw text that's not decoded, so merge tags in them can be replaced as is
	 */
	const RAW_TEXT_ELEMENTS = [ 'SCRIPT', 'STYLE' ];

	/**
	 * @var callable replaces the merge tags in an HTML string
	 */
	protected $replace;

	/**
	 * @var array[] [ start, length, text ] in the original HTML
	 */
	protected $splices = [];

	/**
	 * Replace the merge tags in some HTML.
	 *
	 * @param string   $html
	 * @param callable $replace given HTML, returns it with its merge tags replaced, like do_replacements()
	 *
	 * @return string
	 */
	public static function replace( string $html, callable $replace ): string {

		if ( ! self::has_merge_tag( $html ) ) {
			return $html;
		}

		$processor          = new self( $html );
		$processor->replace = $replace;

		while ( $processor->next_token() ) {
			switch ( $processor->get_token_type() ) {
				case '#text':
					$processor->replace_in_text();
					break;
				case '#tag':
					$processor->replace_in_tag();
					break;
			}
		}

		return $processor->apply_splices( $html );
	}

	/**
	 * Whether a string has a merge tag in it
	 *
	 * @param mixed $text
	 *
	 * @return bool
	 */
	protected static function has_merge_tag( $text ): bool {
		return is_string( $text ) && preg_match( Replacements::PATTERN, $text );
	}

	/**
	 * Read one of WP_HTML_Tag_Processor's private properties, like where the current token starts.
	 * The ones used here have had the same names since the HTML API's first versions.
	 *
	 * @param string $property
	 *
	 * @return mixed null if there's no such property
	 */
	protected function internal( string $property ) {
		return \Closure::bind( function () use ( $property ) {
			return $this->$property ?? null;
		}, $this, \WP_HTML_Tag_Processor::class )();
	}

	/**
	 * Replace the merge tags in a span of the original HTML, if there are any
	 *
	 * @param mixed    $start
	 * @param mixed    $length
	 * @param callable $make given the replaced HTML, returns what to put in the span, or false to leave it
	 */
	protected function splice_span( $start, $length, callable $make ) {

		if ( ! is_int( $start ) || ! is_int( $length ) ) {
			return;
		}

		$raw = substr( $this->html, $start, $length );

		if ( ! self::has_merge_tag( $raw ) ) {
			return;
		}

		$text = $make( call_user_func( $this->replace, $raw ) );

		if ( $text === false ) {
			return;
		}

		$this->splices[] = [ $start, $length, $text ];
	}

	/**
	 * Replace merge tags in the current run of text, inserting their values as HTML.
	 */
	protected function replace_in_text() {
		$this->splice_span( $this->internal( 'token_starts_at' ), $this->internal( 'token_length' ), function ( $html ) {
			return $html;
		} );
	}

	/**
	 * Replace merge tags in the current tag's attribute values, and in its contents if it's a <script> or <style>.
	 */
	protected function replace_in_tag() {

		if ( $this->is_tag_closer() ) {
			return;
		}

		$attributes = $this->internal( 'attributes' );

		foreach ( is_array( $attributes ) ? $attributes : [] as $name => $attribute ) {

			if ( ! $attribute instanceof \WP_HTML_Attribute_Token || $attribute->is_true ) {
				continue;
			}

			$raw = substr( $this->html, $attribute->value_starts_at, $attribute->value_length );

			if ( ! self::has_merge_tag( $raw ) ) {
				continue;
			}

			$html = call_user_func( $this->replace, $raw );

			// URLs lose protocols that aren't allowed, like javascript:, the same as kses does when a post is saved.
			// Not esc_url(), which would turn a relative URL like page/sub into http://page/sub.
			if ( in_array( $name, wp_kses_uri_attributes(), true ) ) {
				$html = wp_kses_bad_protocol( $html, wp_allowed_protocols() );
			}

			// the result is already HTML, so its entities stay as they are and only what could end the value is encoded
			$value = strtr( $html, [
				'"' => '&quot;',
				"'" => '&#039;',
				'<' => '&lt;',
				'>' => '&gt;',
			] );

			// the whole attribute is written again, so how it was quoted doesn't matter
			$this->splices[] = [ $attribute->start, $attribute->length, $name . '="' . $value . '"' ];
		}

		$tag = $this->get_tag();

		if ( ! in_array( $tag, self::RAW_TEXT_ELEMENTS, true ) ) {
			return;
		}

		$this->splice_span( $this->internal( 'text_starts_at' ), $this->internal( 'text_length' ), function ( $text ) use ( $tag ) {
			// a value that could close the element, or start a <script> inside a <script>, leaves the contents as they were
			if ( false !== stripos( $text, '</' . $tag ) || ( 'SCRIPT' === $tag && false !== stripos( $text, '<script' ) ) ) {
				return false;
			}

			return $text;
		} );
	}

	/**
	 * Splice the replacements into the original HTML, last first so the earlier offsets still hold
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	protected function apply_splices( string $html ): string {

		usort( $this->splices, function ( $a, $b ) {
			return $b[0] <=> $a[0];
		} );

		foreach ( $this->splices as list( $start, $length, $text ) ) {
			$html = substr_replace( $html, $text, $start, $length );
		}

		return $html;
	}
}
