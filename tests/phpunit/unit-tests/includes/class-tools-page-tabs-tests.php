<?php

use Groundhogg\Admin\Tools\Tools_Page;

/**
 * ?tab=export from someone without export_contacts used to count as the Export tab: the tab was hidden and the body
 * was blank, but Export All Contacts still showed in the title.
 *
 * @see Tabbed_Admin_Page::get_current_tab()
 * @see Tools_Page::get_title_actions()
 */
class Tools_Page_Tabs_Tests extends GH_UnitTestCase {

	protected $denied = [];

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'user_has_cap', [ $this, 'deny_caps' ] );
	}

	public function tearDown(): void {
		remove_filter( 'user_has_cap', [ $this, 'deny_caps' ] );
		$this->denied = [];
		unset( $_REQUEST['action'], $_REQUEST['tab'], $_GET['action'], $_GET['tab'] );
		parent::tearDown();
	}

	public function deny_caps( $allcaps ) {
		foreach ( $this->denied as $cap ) {
			$allcaps[ $cap ] = false;
		}

		return $allcaps;
	}

	protected function request( $vars ) {
		foreach ( $vars as $key => $value ) {
			$_REQUEST[ $key ] = $value;
			$_GET[ $key ]     = $value;
		}
	}

	protected function title_actions( Tools_Page $page ) {
		$method = new ReflectionMethod( $page, 'get_title_actions' );
		$method->setAccessible( true );

		return array_column( $method->invoke( $page ), 'action' );
	}

	public function test_export_without_export_contacts_is_the_first_tab_and_has_no_export_action() {
		$this->denied = [ 'export_contacts' ];
		$this->request( [ 'tab' => 'export' ] );

		$page = new Tools_Page();

		$this->assertSame( 'misc', $page->get_current_tab() );
		$this->assertNotContains( 'Export All Contacts', $this->title_actions( $page ) );
	}

	public function test_import_without_import_contacts_is_the_first_tab_and_has_no_import_action() {
		$this->denied = [ 'import_contacts' ];
		$this->request( [ 'tab' => 'import' ] );

		$page = new Tools_Page();

		$this->assertSame( 'misc', $page->get_current_tab() );
		$this->assertNotContains( 'Import New List', $this->title_actions( $page ) );
	}

	public function test_the_export_and_import_actions_show_for_those_who_can() {
		$this->request( [ 'tab' => 'export' ] );
		$page = new Tools_Page();
		$this->assertSame( 'export', $page->get_current_tab() );
		$this->assertContains( 'Export All Contacts', $this->title_actions( $page ) );

		$this->request( [ 'tab' => 'import' ] );
		$page = new Tools_Page();
		$this->assertSame( 'import', $page->get_current_tab() );
		$this->assertContains( 'Import New List', $this->title_actions( $page ) );
	}

	public function test_without_manage_options_the_first_tab_is_one_they_can_open() {
		// the Tools tab needs manage_options, so it's Import for someone who can only import and export
		$this->denied = [ 'manage_options' ];
		$this->request( [ 'tab' => 'misc' ] );

		$this->assertSame( 'import', ( new Tools_Page() )->get_current_tab() );
	}

	public function test_the_export_body_is_not_drawn_for_someone_who_cannot_export() {
		$this->denied = [ 'export_contacts' ];
		$this->request( [ 'tab' => 'export', 'action' => 'choose_columns' ] );

		$page = new Tools_Page();

		ob_start();
		$page->page();
		$html = ob_get_clean();

		$this->assertStringNotContainsString( 'Export All Contacts', $html );
		$this->assertStringNotContainsString( 'select-columns', $html );
	}
}
