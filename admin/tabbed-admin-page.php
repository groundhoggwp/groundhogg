<?php

namespace Groundhogg\Admin;

use function Groundhogg\admin_page_url;
use function Groundhogg\get_request_uri;
use function Groundhogg\get_request_var;
use function Groundhogg\groundhogg_icon;
use function Groundhogg\header_icon;
use function Groundhogg\html;
use function Groundhogg\white_labeled_name;

/**
 * Abstract Admin Page
 *
 * This is a base class for all admin pages
 *
 * @since       File available since Release 0.1
 * @subpackage  Admin
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Admin
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Tabbed_Admin_Page extends Admin_Page {

	public function __construct() {
		parent::__construct();

		add_filter( 'groundhogg/command_palette/commands', [ $this, 'command_palette_tab_commands' ] );
	}

	/**
	 * Add the tabs of the page to the command palette, which only knows about the page itself
	 *
	 * @param array $commands
	 *
	 * @return array
	 */
	public function command_palette_tab_commands( $commands ) {

		if ( ! current_user_can( $this->get_cap() ) ) {
			return $commands;
		}

		foreach ( $this->parsed_tabs() as $tab ) {

			$name = wp_specialchars_decode( wp_strip_all_tags( $tab['name'] ) );

			// a tab named after its page is the page itself, which the command palette already has
			if ( ! $name || $name === $this->get_name() ) {
				continue;
			}

			$commands[] = [
				'name'  => 'groundhogg/' . $this->get_slug() . '/' . $tab['slug'],
				/* translators: 1: plugin name, 2: admin page, 3: tab of the admin page */
				'label' => sprintf( __( '%1$s %2$s › %3$s', 'groundhogg' ), white_labeled_name(), $this->get_name(), $name ),
				'url'   => admin_page_url( $this->get_slug(), [ 'tab' => $tab['slug'] ] ),
			];
		}

		return $commands;
	}

	/**
	 * array of [ 'name', 'slug' ]
	 *
	 * @return array[]
	 */
	abstract protected function get_tabs();

	/**
	 * @return array
	 */
	protected function parsed_tabs() {

		$tabs = $this->get_tabs();

		$tabs = array_map( function ( $tab ) {
			return wp_parse_args( $tab, [
				'name' => '',
				'slug' => 'gh_tab',
				'cap'  => 'view_contacts'
			] );
		}, $tabs );

		return array_filter( $tabs, function ( $tab ) {
			return current_user_can( $tab['cap'] );
		} );

	}

	/**
	 * Get the current tab.
	 *
	 * The requested tab only counts when it's one the current user can open. Otherwise, e.g. ?tab=export for someone
	 * without export_contacts, it's the first tab they can open, so title actions and views for a tab they can't
	 * see aren't shown.
	 *
	 * @return string
	 */
	public function get_current_tab() {
		$tabs      = array_values( $this->parsed_tabs() );
		$default   = isset( $tabs[0]['slug'] ) ? $tabs[0]['slug'] : '';
		$requested = get_request_var( 'tab', $default );

		foreach ( $tabs as $tab ) {
			if ( $tab['slug'] === $requested ) {
				return $requested;
			}
		}

		return $default;
	}

	/**
	 * Retrieves the cap for the current tab
	 *
	 * @return string
	 */
	public function get_current_tab_cap() {

		$cap = false;

		foreach ( $this->parsed_tabs() as $tab ) {
			if ( $tab['slug'] === $this->get_current_tab() ) {
				$cap = $tab['cap'];
				break;
			}
		}

		/**
		 * Filter the capability for the current tab
		 *
		 * @param $cap    string the cap
		 * @param $tab    string the current tab
		 * @param $action string the current action
		 */
		return apply_filters( 'groundhogg/admin/get_current_tab_cap', $cap, $this->get_current_tab(), $this->get_current_action() );
	}

	/**
	 * Process the given action
	 */
	public function process_action() {

		if ( ! $this->get_current_action() || ! $this->verify_action() ) {
			return;
		}

		$base_url = remove_query_arg( [ '_wpnonce', 'action' ], wp_get_referer() );

		$callbacks = [
			"process_{$this->get_current_tab()}_{$this->get_current_action()}",
			"process_{$this->get_current_action()}_{$this->get_current_tab()}",
			"{$this->get_current_tab()}_{$this->get_current_action()}_process",
			"process_{$this->get_current_action()}",
			"{$this->get_current_action()}_process",
		];

		$exitCode = null;

		// Loop through potential callbacks and use first match.
		foreach ( $callbacks as $callback ) {
			if ( method_exists( $this, $callback ) ) {
				$exitCode = call_user_func( [ $this, $callback ] );
				break;
			} else if ( has_filter( "groundhogg/admin/{$this->get_slug()}/{$callback}" ) ) {
				$exitCode = apply_filters( "groundhogg/admin/{$this->get_slug()}/{$callback}", $exitCode );
				break;
			}
		}

		set_transient( 'groundhogg_last_action', $this->get_current_action(), 30 );

		if ( is_wp_error( $exitCode ) ) {
			$this->add_notice( $exitCode );

			return;
		}

		if ( is_string( $exitCode ) && esc_url_raw( $exitCode ) ) {
			wp_safe_redirect( $exitCode );
			die();
		}

		// Return to self if true response.
		if ( $exitCode === true ) {
			return;
		}

		$items = $this->get_items();

		// IF NULL return to main table
		if ( ! empty( $items ) ) {
			$base_url = add_query_arg( 'ids', urlencode( implode( ',', $this->get_items() ) ), $base_url );
		}

		wp_safe_redirect( $base_url );
		die();
	}

	public function script_action() {
		parent::script_action();

		/**
		 * To enqueue related scripts for this page and tab
		 *
		 * @param $page   Admin_Page the current page
		 * @param $action string the current action
		 * @param $tab    string the current tab
		 */
		do_action( "groundhogg/admin/{$this->get_slug()}/{$this->get_current_tab()}/scripts", $this, $this->get_current_action(), $this->get_current_tab() );

		/**
		 * To enqueue related scripts for this page, tab, and specific action
		 *
		 * @param $page   Admin_Page
		 * @param $action string the current action
		 * @param $tab    string the current tab
		 *
		 */
		do_action( "groundhogg/admin/{$this->get_slug()}/{$this->get_current_tab()}/{$this->get_current_action()}/scripts", $this, $this->get_current_action(), $this->get_current_tab() );
	}

	/**
	 * Output HTML for the page tabs
	 */
	protected function do_page_tabs() {

		?>
        <!-- BEGIN TABS -->
        <h2 class="nav-tab-wrapper gh-nav">
			<?php foreach ( $this->parsed_tabs() as $id => $tab ):

                if ( ! current_user_can( $tab['cap'] ) ) {
					continue;
				}

                $url = admin_page_url( $this->get_slug(), [ 'tab' => $tab['slug'] ] );;

                ?>
                <a href="<?php echo esc_url( $url ); ?>"
                   class="nav-tab <?php echo $this->get_current_tab() == $tab['slug'] ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $tab['name'] ); ?></a>
			<?php endforeach; ?>
        </h2>
		<?php
	}

	/**
	 * Modified Admin page to support tabbing.
	 */
	public function page() {

		do_action( "groundhogg/admin/{$this->get_slug()}", $this );
		do_action( "groundhogg/admin/{$this->get_slug()}/{$this->get_current_tab()}", $this );

		?>
        <div id="<?php echo esc_attr( $this->get_slug() . '-header' ); ?>" class="gh-header admin-page-header tabbed-admin-page-header is-sticky no-padding display-flex flex-start" style="margin-left:-20px;padding-right: 20px">
			<?php header_icon(); ?>
            <h1><?php echo esc_html( $this->get_title() ); ?></h1>
	        <?php html()->review_nag_button(); ?>
	        <?php html()->notifications_button(); ?>
			<?php $this->do_title_actions(); ?>
        </div>
		<?php $this->do_page_tabs(); ?>
        <script>
          (()=>{
            const pageHeader = document.getElementById( '<?php echo esc_attr( $this->get_slug() . '-header' ) ?>' )
            const parent = pageHeader.parentElement; // Get the parent element
            const navTabs = document.querySelector('h2.gh-nav')

            if (parent) {
              parent.prepend(navTabs);
              parent.prepend(pageHeader); // Move the element to the first child position
            }
          })()

        </script>
        <div class="wrap">
			<?php $this->notices(); ?>
            <hr class="wp-header-end">
			<?php

			if ( current_user_can( $this->get_current_tab_cap() ) ) {

				$methods = [
					"{$this->get_current_tab()}_{$this->get_current_action()}",
					"{$this->get_current_action()}_{$this->get_current_tab()}",
					"{$this->get_current_tab()}_view",
					"view_{$this->get_current_tab()}",
					$this->get_current_tab(),
					$this->get_current_action(),
					"view",
				];

				foreach ( $methods as $method ) {
					// The action alone is a candidate, so action=process_system_reset would otherwise run that handler
					if ( $this->is_view_method( $method ) ) {
						call_user_func( [ $this, $method ] );
						break;
					} else if ( has_action( "groundhogg/admin/{$this->get_slug()}/display/{$method}" ) ) {
						do_action( "groundhogg/admin/{$this->get_slug()}/display/{$method}", $this );
						break;
					}
				}

			}

			?>
        </div>
		<?php
	}

	public function view() {
		return $this->get_cap();
	}
}
