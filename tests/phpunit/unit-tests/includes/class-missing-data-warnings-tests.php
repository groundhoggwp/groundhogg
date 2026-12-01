<?php

use Groundhogg\Api\V4\Emails_Api;
use Groundhogg\Email;
use Groundhogg\Extension_Upgrader;
use function Groundhogg\base64_json_encode;
use function Groundhogg\get_page_context;

/**
 * Places that read data which isn't always there, and logged PHP warnings when it wasn't:
 * a page with no queried object, a store response with no version, an email preview with no
 * is_template column, and a replacements request with no readable props.
 *
 * PHPUnit turns warnings and unexpected _doing_it_wrong() notices into failures, so each test only
 * has to run the code and check what comes back.
 *
 * @see \Groundhogg\get_page_context()
 * @see Extension_Upgrader::get_package_info_from_store()
 * @see Email::set_preview_data()
 * @see Emails_Api::render_replacements()
 */
class Missing_Data_Warnings_Tests extends GH_UnitTestCase {

	/**
	 * The WooCommerce integration, any extension in the upgrader's file map will do
	 */
	const ITEM_ID = 210;

	public function tearDown(): void {
		Extension_Upgrader::$batch_package_response = [];
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Make the main query claim a kind of page that it has no queried object for
	 *
	 * @param string $flag a WP_Query conditional like is_category
	 */
	protected function page_without_queried_object( string $flag ) {
		$this->go_to( home_url( '/?s=hello' ) );

		// go_to() swaps in a new main query, so fetch it afterwards
		$wp_query = $GLOBALS['wp_query'];

		$wp_query->is_search         = false;
		$wp_query->$flag             = true;
		$wp_query->queried_object    = null;
		$wp_query->queried_object_id = 0;

		$this->assertNull( get_queried_object() );
	}

	public function test_page_context_of_a_term_archive_with_no_term() {

		$this->page_without_queried_object( 'is_category' );

		$context = get_page_context();

		$this->assertSame( 'taxonomy', $context['type'] );
		$this->assertSame( '', $context['taxonomy'] );
		$this->assertSame( 0, $context['term_id'] );
		$this->assertSame( '', $context['term'] );
	}

	public function test_page_context_of_an_author_archive_with_no_author() {

		$this->page_without_queried_object( 'is_author' );

		$context = get_page_context();

		$this->assertSame( 'author', $context['type'] );
		$this->assertSame( 0, $context['author_id'] );
	}

	public function test_page_context_of_a_singular_page_with_no_post() {

		$this->page_without_queried_object( 'is_singular' );

		$context = get_page_context();

		$this->assertSame( 'singular', $context['type'] );
		$this->assertSame( 0, $context['id'] );
		$this->assertSame( '', $context['post_type'] );
	}

	public function test_page_context_of_a_real_category_archive() {

		$term_id = self::factory()->category->create( [ 'name' => 'News' ] );
		$post_id = self::factory()->post->create();
		wp_set_post_categories( $post_id, [ $term_id ] );

		$this->go_to( get_category_link( $term_id ) );

		$context = get_page_context();

		$this->assertSame( 'taxonomy', $context['type'] );
		$this->assertSame( 'category', $context['taxonomy'] );
		$this->assertSame( $term_id, $context['term_id'] );
		$this->assertSame( 'News', $context['term'] );
	}

	public function test_store_response_without_a_version_is_not_package_info() {

		Extension_Upgrader::$batch_package_response[ self::ITEM_ID ] = (object) [
			'msg' => 'No product found',
		];

		$this->assertFalse( Extension_Upgrader::get_package_info_from_store( self::ITEM_ID, '1.0' ) );
	}

	public function test_store_response_that_is_not_an_object_is_not_package_info() {

		Extension_Upgrader::$batch_package_response[ self::ITEM_ID ] = 'error';

		$this->assertFalse( Extension_Upgrader::get_package_info_from_store( self::ITEM_ID, '1.0' ) );
	}

	public function test_store_response_with_a_version_is_package_info() {

		Extension_Upgrader::$batch_package_response[ self::ITEM_ID ] = (object) [
			'new_version' => '9.9',
		];

		$info = Extension_Upgrader::get_package_info_from_store( self::ITEM_ID, '1.0' );

		$this->assertSame( '9.9', $info->version );
		$this->assertSame( 'groundhogg-wooc', $info->slug );
		$this->assertSame( [], $info->sections );
	}

	public function test_email_preview_without_the_is_template_column() {

		$email = new Email();
		$email->set_preview_data( [
			'subject'      => 'Preview',
			'content'      => '<p>Hello</p>',
			'message_type' => 'marketing',
		], [] );

		$this->assertFalse( $email->is_template() );
	}

	public function test_email_preview_of_a_template() {

		$email = new Email();
		$email->set_preview_data( [
			'subject'      => 'Preview',
			'content'      => '<p>Hello</p>',
			'message_type' => 'marketing',
			'is_template'  => 1,
		], [] );

		$this->assertTrue( $email->is_template() );
	}

	/**
	 * @param mixed $props what the request sends as props, null to send nothing
	 *
	 * @return array the props in the response
	 */
	protected function render_replacements( $props ) {

		$request = new WP_REST_Request( 'GET', '/gh/v4/emails/blocks/replacements' );

		if ( $props !== null ) {
			$request->set_param( 'props', $props );
		}

		$response = ( new Emails_Api() )->render_replacements( $request );

		$this->assertSame( 200, $response->get_status() );

		return $response->get_data()['props'];
	}

	public function test_replacements_with_no_props() {
		$this->assertSame( [], $this->render_replacements( null ) );
	}

	public function test_replacements_with_unreadable_props() {
		$this->assertSame( [], $this->render_replacements( 'not json at all' ) );
	}

	public function test_replacements_with_props() {

		$props = $this->render_replacements( base64_json_encode( [ 'text' => 'Hello there' ] ) );

		$this->assertSame( [ 'text' => 'Hello there' ], $props );
	}
}
