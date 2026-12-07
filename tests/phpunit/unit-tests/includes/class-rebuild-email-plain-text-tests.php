<?php

use Groundhogg\Abilities\Emails\Email_Block_Renderer;
use Groundhogg\Background\Rebuild_Email_Plain_Text;
use Groundhogg\Email;
use function Groundhogg\get_db;

/**
 * The plain text that the editor saved before 4.14 had bold, italics and headings in Markdown, and it's rebuilt from
 * each email's content in the background.
 *
 * @see Rebuild_Email_Plain_Text
 */
class Rebuild_Email_Plain_Text_Tests extends GH_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * A block email, with the plain text the editor makes now, and that text as it was made before 4.14
	 *
	 * @param string $addon a row for a block of a type the renderer doesn't know, put at the end
	 *
	 * @return array content, plain_text, old
	 */
	protected function block_email( string $addon = '' ): array {

		$made = ( new Email_Block_Renderer() )->render( [
			[ 'type' => 'heading', 'tag' => 'h2', 'content' => 'Big news' ],
			[ 'type' => 'text', 'content' => '<p><b>Hello</b> <a href="https://example.com/">there</a></p>' ],
			[
				'type'    => 'columns',
				'columns' => [
					[ [ 'type' => 'text', 'content' => '<p><em>Left</em> side</p>' ] ],
					[ [ 'type' => 'button', 'text' => 'Go', 'link' => 'https://example.com/go' ] ],
				],
			],
		] );

		$this->assertNotWPError( $made );

		$content = $made['content'];
		$plain   = $made['plain_text'];

		if ( $addon ) {
			$content = substr_replace( $content, $addon, strrpos( $content, '</table>' ), 0 );
		}

		// the same, with the Markdown the editor wrote before
		$old = str_replace( [ 'Big news', 'Hello', 'Left' ], [ '## Big news', '__Hello__', '*Left*' ], $plain );

		$this->assertNotSame( $plain, $old );

		return [ $content, $plain, $old ];
	}

	protected function email( string $content, string $plain_text, array $meta = [ 'blocks' => true, 'type' => 'blocks' ] ): Email {

		$email = new Email( [
			'title'      => 'Rebuild',
			'subject'    => 'Rebuild',
			'content'    => $content,
			'plain_text' => $plain_text,
			'status'     => 'ready',
		] );

		foreach ( $meta as $key => $value ) {
			$email->update_meta( $key, $value );
		}

		return $email;
	}

	public function test_a_block_email_loses_its_markdown_emphasis_and_headings() {

		list( $content, $plain, $old ) = $this->block_email();

		$rebuilt = Rebuild_Email_Plain_Text::rebuild( $this->email( $content, $old ) );

		$this->assertSame( \Groundhogg\email_kses( $plain ), $rebuilt );
		$this->assertStringContainsString( '>Big news<', $rebuilt );
		$this->assertStringContainsString( 'Hello [there](https://example.com/)', $rebuilt );
		$this->assertStringContainsString( 'Left side', $rebuilt );
		$this->assertStringNotContainsString( '__', $rebuilt );
		$this->assertStringNotContainsString( '##', $rebuilt );
	}

	public function test_a_block_the_renderer_does_not_know_keeps_its_text() {

		$addon = '<tr><!--shop:shop-1 {"product":12}--><td id="b-shop-1"><p>A product</p></td><!--/shop:shop-1--></tr>';

		list( $content, , $old ) = $this->block_email( $addon );

		$old .= "\n\n<!--shop:shop-1 {\"product\":12}-->__Our pick__ [Buy](https://example.com/buy)<!--/shop:shop-1-->";

		$rebuilt = Rebuild_Email_Plain_Text::rebuild( $this->email( $content, $old ) );

		$this->assertIsString( $rebuilt );
		$this->assertStringContainsString( '-->__Our pick__ [Buy](https://example.com/buy)<!--/shop:shop-1-->', $rebuilt );
		$this->assertStringNotContainsString( '__Hello__', $rebuilt );
	}

	public function test_an_email_is_left_as_it_is_when_a_block_text_can_not_be_found() {

		$addon = '<tr><!--shop:shop-1 {"product":12}--><td id="b-shop-1"><p>A product</p></td><!--/shop:shop-1--></tr>';

		list( $content, , $old ) = $this->block_email( $addon );

		$this->assertNull( Rebuild_Email_Plain_Text::rebuild( $this->email( $content, $old ) ) );
	}

	public function test_content_that_is_not_blocks_is_left_as_it_is() {

		$this->assertNull( Rebuild_Email_Plain_Text::rebuild( $this->email( '<p>Not a table of blocks</p>', '__Hi__' ) ) );
	}

	public function test_an_html_email_is_rebuilt_from_its_html() {

		$email = $this->email(
			'<!DOCTYPE html><html><head><style>p{color:red}</style></head><body><h1>Hi there</h1><p><strong>Sale</strong> ends <a href="https://example.com/">today</a></p></body></html>',
			"# Hi there\n\n__Sale__ ends [today](https://example.com/)",
			[ 'type' => 'html' ]
		);

		$this->assertSame( "Hi there\n\nSale ends [today](https://example.com/)", Rebuild_Email_Plain_Text::rebuild( $email ) );
	}

	public function test_the_task_rebuilds_emails_saved_before_it_was_queued() {

		list( $content, $plain, $old ) = $this->block_email();

		$before = $this->email( $content, $old );
		$after  = $this->email( $content, $old );
		$none   = $this->email( $content, '' );

		get_db( 'emails' )->update( $before->get_id(), [ 'last_updated' => '2020-01-01 00:00:00' ] );
		get_db( 'emails' )->update( $after->get_id(), [ 'last_updated' => '2999-01-01 00:00:00' ] );
		get_db( 'emails' )->update( $none->get_id(), [ 'last_updated' => '2020-01-01 00:00:00' ] );

		$task = new Rebuild_Email_Plain_Text();

		$runs = 0;

		while ( $task->process() === false && $runs < 100 ) {
			$runs ++;
		}

		$this->assertSame( \Groundhogg\email_kses( $plain ), ( new Email( $before->get_id() ) )->plain_text );

		// it's not marked as changed
		$this->assertSame( '2020-01-01 00:00:00', ( new Email( $before->get_id() ) )->last_updated );

		// saved after, by the editor that writes the new plain text already
		$this->assertSame( $old, ( new Email( $after->get_id() ) )->plain_text );

		// no plain text, it's made from the content when it's sent
		$this->assertSame( '', ( new Email( $none->get_id() ) )->plain_text );
	}
}
