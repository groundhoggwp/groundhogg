<?php

namespace Groundhogg\Background;

use Groundhogg\Abilities\Emails\Email_Block_Document;
use Groundhogg\Abilities\Emails\Email_Block_Renderer;
use Groundhogg\Email;
use function Groundhogg\_nf;
use function Groundhogg\email_kses;
use function Groundhogg\get_db;
use function Groundhogg\html2plaintext;
use function Groundhogg\percentage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rebuilds the plain text that the editor saved with emails before 4.14, which had bold, italics and headings in
 * Markdown, like "__Sale__" and "### Hours". Since 4.14 the editor writes them as the words they are (see
 * html2plaintext()), and this writes the plain text of older emails the same way, from their content, as
 * groundhogg/edit-email does.
 *
 * - Block emails are rebuilt by Email_Block_Renderer. A block that it can't render, like one from an add-on, keeps the
 *   text it had, which is found by the comments around each block. If that text can't be found, the email is left
 *   as it was.
 * - Emails from the HTML editor are rebuilt from their HTML.
 * - Content that can't be read as blocks is left as it was, and so is any email changed after this was queued, which
 *   the editor already saved the new way.
 *
 * Links and images stay Markdown, and are made readable when the email is sent, see markdown_to_plain_text().
 * Templates, variations and global blocks are emails too, and are rebuilt the same way.
 */
class Rebuild_Email_Plain_Text extends Task {

	/**
	 * The block types that Email_Block_Renderer::block_plain_text() writes the plain text of as the editor does,
	 * besides the ones it has a definition for, see Email_Block_Renderer::types(). The others, the query loop, whose
	 * text is its template, and the blocks of add-ons, keep the text they had.
	 *
	 * Posts and shortcodes have no text of their own, just their comments, which are filled in when the email is sent,
	 * see Block_Registry::parse_blocks(). The editor leaves a shortcode out, so it was never in the plain text before.
	 */
	const RENDERED = [
		'text',
		'html',
		'heading',
		'button',
		'menu',
		'image',
		'video',
		'divider',
		'spacer',
		'social',
		'footer',
		'columns',
		'global',
		'posts',
		'shortcode',
	];

	protected int $last_id = 0;
	protected int $items = 0;
	protected int $checked = 0;
	protected int $rebuilt = 0;
	protected int $batchsize = 25;

	/**
	 * Emails changed after this were saved by the editor that writes the new plain text
	 *
	 * @var string
	 */
	protected string $before = '';

	public function __construct() {
		parent::__construct();

		global $wpdb;

		$this->before = current_time( 'mysql' );
		$table        = get_db( 'emails' )->table_name;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name
		$this->items = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(ID) FROM $table WHERE plain_text <> '' AND last_updated < %s", $this->before ) );
	}

	public function get_title() {
		/* translators: %s: number of emails */
		return sprintf( __( 'Rebuild the plain text of %s emails', 'groundhogg' ), _nf( $this->items ) );
	}

	public function can_run() {
		return true;
	}

	public function process() {

		global $wpdb;

		$table = get_db( 'emails' )->table_name;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $table WHERE ID > %d AND plain_text <> '' AND last_updated < %s ORDER BY ID ASC LIMIT %d", $this->last_id, $this->before, $this->batchsize ) );

		if ( empty( $ids ) ) {
			return true;
		}

		foreach ( $ids as $id ) {

			$this->last_id = (int) $id;
			$this->checked ++;

			$email = new Email( $id );

			if ( ! $email->exists() ) {
				continue;
			}

			$plain_text = self::rebuild( $email );

			if ( $plain_text === null || $plain_text === $email->plain_text ) {
				continue;
			}

			// straight to the table, so the email isn't marked as changed, and nothing that watches emails being
			// edited runs for what's only a change in format
			get_db( 'emails' )->update( $email->get_id(), [ 'plain_text' => $plain_text ] );

			$this->rebuilt ++;
		}

		return false;
	}

	/**
	 * The plain text of an email, made again from its content
	 *
	 * @param Email $email
	 *
	 * @return string|null null when it can't be rebuilt and should be left as it is
	 */
	public static function rebuild( Email $email ) {

		$content = (string) $email->get_content();

		if ( trim( $content ) === '' ) {
			return null;
		}

		switch ( $email->get_editor_type() ) {

			case 'blocks':
				$plain_text = self::rebuild_blocks( $content, (string) $email->plain_text, Email_Block_Renderer::context_of( $email ) );
				break;

			case 'html':
				// like setHTML() in the editor
				$plain_text = preg_replace( '/(\s*\n){3,}/', "\n\n", html2plaintext( $content ) );
				break;

			default:
				return null;
		}

		if ( ! is_string( $plain_text ) ) {
			return null;
		}

		// as saving the email would, see Email::sanitize_columns()
		return email_kses( $plain_text );
	}

	/**
	 * The plain text of a block email's content, with the text that a block which can't be rendered had before
	 *
	 * @param string $content
	 * @param string $old     the plain text it has now
	 * @param array  $context the email's template settings, see Email_Block_Renderer::context_of()
	 *
	 * @return string|null
	 */
	public static function rebuild_blocks( string $content, string $old, array $context ) {

		$doc = Email_Block_Document::prepare( $content );

		if ( is_wp_error( $doc ) ) {
			return null;
		}

		$renderer   = new Email_Block_Renderer( $context );
		$plain_text = $renderer->plain_text( $renderer->read( $doc->html() ) );
		$rendered   = array_merge( self::RENDERED, array_keys( $renderer->types() ) );

		// every block, nested ones too, like those in columns
		// the id can't end in the - of the comment's -->
		preg_match_all( '~<!--([\w-]+):([\w-]*\w)(?=[\s-])~', $plain_text, $blocks, PREG_SET_ORDER );

		foreach ( $blocks as $block ) {

			if ( in_array( $block[1], $rendered, true ) ) {
				continue;
			}

			// the text it had, between its comments
			$name    = preg_quote( $block[1] . ':' . $block[2], '~' );
			$pattern = '~(<!--' . $name . '(?=[\s-]).*?-->)(.*?)(<!--/' . $name . '-->)~s';

			if ( ! preg_match( $pattern, $old, $was ) ) {
				return null;
			}

			$plain_text = preg_replace_callback( $pattern, function ( $m ) use ( $was ) {
				return $m[1] . $was[2] . $m[3];
			}, $plain_text, 1 );

			if ( ! is_string( $plain_text ) ) {
				return null;
			}
		}

		return $plain_text;
	}

	public function get_progress() {
		return percentage( $this->items, $this->checked );
	}

	public function get_batches_remaining() {
		return max( 0, (int) ceil( ( $this->items - $this->checked ) / $this->batchsize ) );
	}
}
