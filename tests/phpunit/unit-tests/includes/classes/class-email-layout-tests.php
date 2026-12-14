<?php

use Groundhogg\Api\V4\Emails_Api;
use Groundhogg\Email;
use function Groundhogg\get_db;

/**
 * An email's layout (the `template` meta) is loaded as templates/email/{layout}.php, so only a known layout may be one,
 * whether it was saved, sent as preview data, or given by a filter.
 *
 * @see Email::get_template()
 * @see Email::get_layouts()
 * @see Email::sanitize_meta()
 */
class Email_Layout_Tests extends GH_UnitTestCase {

	const TRAVERSAL = '../../../../../../wp-config';

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tearDown(): void {
		remove_all_filters( 'groundhogg/email/layouts' );
		remove_all_filters( 'groundhogg/email/template' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	protected function create_email(): Email {

		$email = new Email();
		$email->create( [
			'title'   => 'Layout test',
			'subject' => 'Layout test',
			'content' => '<p>Hello</p>',
			'status'  => 'draft',
		] );

		return $email;
	}

	/**
	 * Writes the meta straight to the table, like a value saved before the fix
	 */
	protected function store_raw_template( Email $email, $template ): Email {
		get_db( 'emailmeta' )->update_meta( $email->get_id(), 'template', $template );

		return new Email( $email->get_id() );
	}

	public function test_the_known_layouts_are_kept() {

		foreach ( [ 'boxed', 'full_width', 'full_width_contained' ] as $layout ) {
			$email = $this->create_email();
			$email->update_meta( 'template', $layout );

			$this->assertSame( $layout, ( new Email( $email->get_id() ) )->get_template() );
		}
	}

	public function test_a_path_is_not_saved() {

		$email = $this->create_email();
		$email->update_meta( 'template', self::TRAVERSAL );

		$this->assertSame( 'boxed', get_db( 'emailmeta' )->get_meta( $email->get_id(), 'template', true ) );
	}

	public function test_a_path_saved_before_is_not_used() {

		foreach ( [ self::TRAVERSAL, '../template-functions', 'preview', 'template-functions', '/etc/passwd', 'boxed/../preview' ] as $bad ) {
			$this->assertSame( 'boxed', $this->store_raw_template( $this->create_email(), $bad )->get_template(), $bad );
		}
	}

	public function test_a_path_in_preview_data_is_not_used() {

		$email = new Email();
		$email->set_preview_data( [ 'content' => '<p>Hi</p>' ], [ 'template' => self::TRAVERSAL ] );

		$this->assertSame( 'boxed', $email->get_template() );
	}

	public function test_a_path_from_the_template_filter_is_not_used() {

		add_filter( 'groundhogg/email/template', function () {
			return self::TRAVERSAL;
		} );

		$this->assertSame( 'boxed', $this->create_email()->get_template() );
	}

	public function test_a_layout_added_by_the_filter_can_be_used() {

		add_filter( 'groundhogg/email/layouts', function ( $layouts ) {
			$layouts[] = 'my-theme_layout';

			return $layouts;
		} );

		$email = $this->create_email();
		$email->update_meta( 'template', 'my-theme_layout' );

		$this->assertSame( 'my-theme_layout', ( new Email( $email->get_id() ) )->get_template() );
	}

	public function test_the_layouts_filter_cannot_add_a_path() {

		add_filter( 'groundhogg/email/layouts', function ( $layouts ) {
			$layouts[] = self::TRAVERSAL;
			$layouts[] = 'sub/dir';
			$layouts[] = [ 'not a string' ];

			return $layouts;
		} );

		$this->assertSame( [ 'boxed', 'full_width', 'full_width_contained' ], Email::get_layouts() );
		$this->assertSame( 'boxed', $this->store_raw_template( $this->create_email(), self::TRAVERSAL )->get_template() );
	}

	public function test_the_rest_update_does_not_save_a_path() {

		$email = $this->create_email();

		$request = new WP_REST_Request( 'PATCH', '/gh/v4/emails/' . $email->get_id() );
		$request->set_param( 'ID', $email->get_id() );
		$request->set_param( 'meta', [ 'template' => self::TRAVERSAL ] );

		( new Emails_Api() )->update_single( $request );

		$this->assertSame( 'boxed', get_db( 'emailmeta' )->get_meta( $email->get_id(), 'template', true ) );
	}

	/**
	 * Preview data isn't saved, so it never goes through sanitize_meta(), and the layout still has to be a known one
	 */
	public function test_the_rest_preview_builds_the_boxed_layout_for_a_path() {

		$request = new WP_REST_Request( 'POST', '/gh/v4/emails/preview' );
		$request->set_param( 'data', [ 'content' => '<p>Preview body</p>', 'subject' => 'Preview' ] );
		$request->set_param( 'meta', [ 'template' => 'template-functions', 'type' => 'blocks' ] );

		$response = ( new Emails_Api() )->generate_preview( $request );

		$this->assertNotWPError( $response );
		$this->assertStringContainsString( 'template-boxed', $response->get_data()['item']['context']['built'] );
	}
}
