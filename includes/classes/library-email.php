<?php

namespace Groundhogg;

class Library_Email extends Email {

	/**
	 * Meta that sanitize_meta() keeps as rich text or with newlines, so it isn't flattened to a single line of text
	 */
	const RICH_META = [ 'css', 'template_css', 'replacements', 'utm_url_allowlist' ];

	/**
	 * Built from an email template in the library on groundhogg.io. It goes into the template picker and the editor
	 * without being saved first, so it's sanitized here the same way an email is when it's saved on this site, in case
	 * groundhogg.io is ever compromised. Meta this class doesn't know is kept as plain text.
	 *
	 * @param object $object
	 */
	public function __construct( $object ) {
		$this->ID = 'library-' . absint( $object->ID ?? 0 );

		// columns are never arrays or objects
		$data = array_filter( (array) ( $object->data ?? [] ), function ( $value ) {
			return ! is_array( $value ) && ! is_object( $value );
		} );

		$data['title'] = $data['title'] ?? '';

		$this->data = $this->sanitize_columns( $data );

		if ( isset( $this->data['content'] ) ) {
			$this->data['content'] = self::plain_block_settings( (string) $this->data['content'] );
		}

		$this->meta = [];

		foreach ( (array) ( $object->meta ?? [] ) as $key => $value ) {

			// like sanitize_key(), but keeps the case of keys like backgroundColor
			$key = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $key );

			if ( $key === '' ) {
				continue;
			}

			// JSON objects come as stdClass
			$value = json_decode( wp_json_encode( $value ), true );

			try {
				$value = $this->sanitize_meta( $key, $value );
			} catch ( \Throwable $e ) {
				// something unexpected, like a string where an array belongs
				continue;
			}

			if ( ! in_array( $key, self::RICH_META, true ) ) {
				$value = map_deep( $value, function ( $v ) {
					return is_string( $v ) ? sanitize_text_field( $v ) : $v;
				} );
			}

			$this->meta[ $key ] = $value;
		}
	}

	/**
	 * Take the tags out of every value in the block editor's settings, the JSON in each block's comment
	 *
	 * email_kses() keeps those settings as they are, since they're data and not HTML. The editor reads some of them,
	 * like colors, contact filters and post titles, as HTML though, so a template from the library can't have any.
	 * Settings that are HTML, like a text block's content, are in the block's HTML instead, which kses filters.
	 *
	 * @param string $content
	 *
	 * @return string
	 */
	public static function plain_block_settings( string $content ): string {

		$comments = [];
		$content  = mask_block_comments( $content, $comments );

		foreach ( $comments as $placeholder => $comment ) {

			if ( ! preg_match( '/^<!--([a-z]+):([A-Za-z0-9-]+) (\{.*\})-->$/s', $comment, $match ) ) {
				continue;
			}

			$settings = json_decode( $match[3] );

			if ( ! is_object( $settings ) ) {
				continue;
			}

			$settings = map_deep( $settings, function ( $value ) {
				return is_string( $value ) ? str_replace( [ '<', '>' ], '', wp_strip_all_tags( $value ) ) : $value;
			} );

			$comments[ $placeholder ] = "<!--$match[1]:$match[2] " . block_comment_json( $settings ) . '-->';
		}

		return strtr( $content, $comments );
	}

	public function create( $data = [] ) {
		return false;
	}

	public function update( $data = [] ) {
		return false;
	}

	public function delete() {
		return false;
	}

	public function update_meta( $key, $value = false ) {
		return false;
	}

	public function add_meta( $key, $value = false ) {
		return false;
	}

	public function delete_meta( $key ) {
		return false;
	}
}
