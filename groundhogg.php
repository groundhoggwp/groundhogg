<?php
/*
 * Plugin Name: Groundhogg
 * Plugin URI: https://groundhogg.io/?utm_source=groundhogg-plugin&utm_medium=wp-admin&utm_campaign=plugins&utm_content=plugin-uri
 * Description: CRM and marketing automation for WordPress
 * Version: 4.14.4
 * Author: Groundhogg Inc.
 * Author URI: https://groundhogg.io/?utm_source=groundhogg-plugin&utm_medium=wp-admin&utm_campaign=plugins&utm_content=author-uri
 * Text Domain: groundhogg
 * Domain Path: /languages
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * License: GPLv3
 * License URI: https://www.gnu.org/licenses/gpl.md
 *
 * Groundhogg is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 *
 * Groundhogg is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

define( 'GROUNDHOGG_VERSION', '4.14.4' );
define( 'GROUNDHOGG_PREVIOUS_STABLE_VERSION', '4.14.3' );

define( 'GROUNDHOGG__FILE__', __FILE__ );
define( 'GROUNDHOGG_PLUGIN_BASE', plugin_basename( GROUNDHOGG__FILE__ ) );
define( 'GROUNDHOGG_PATH', plugin_dir_path( GROUNDHOGG__FILE__ ) );
define( 'GROUNDHOGG_URL', plugins_url( '/', GROUNDHOGG__FILE__ ) );

define( 'GROUNDHOGG_ASSETS_PATH', GROUNDHOGG_PATH . 'assets/' );
define( 'GROUNDHOGG_ASSETS_URL', GROUNDHOGG_URL . 'assets/' );

// Must run before Plugin::init() (plugins_loaded priority 0) so early gettext calls don't trigger just-in-time loading
add_action( 'plugins_loaded', 'groundhogg_load_plugin_textdomain', -1 );
add_action( 'change_locale', 'groundhogg_reload_plugin_textdomain' );

define( 'GROUNDHOGG_TEXT_DOMAIN', 'groundhogg' );
define( 'GROUNDHOGG_MINIMUM_PHP_VERSION', '7.4' );
define( 'GROUNDHOGG_MINIMUM_WORDPRESS_VERSION', '6.9' );

if ( ! version_compare( PHP_VERSION, GROUNDHOGG_MINIMUM_PHP_VERSION, '>=' ) ) {
	add_action( 'admin_notices', 'groundhogg_fail_php_version' );
} elseif ( ! version_compare( get_bloginfo( 'version' ), GROUNDHOGG_MINIMUM_WORDPRESS_VERSION, '>=' ) ) {
	add_action( 'admin_notices', 'groundhogg_fail_wp_version' );
} else {
	require __DIR__ . '/includes/plugin.php';
}

/**
 * Groundhogg loaded.
 *
 * Fires when Groundhogg was fully loaded and instantiated.
 *
 * @since 1.0.0
 */
do_action( 'groundhogg/loaded' );

/**
 * Load Groundhogg textdomain.
 *
 * Load gettext translate for Groundhogg text domain.
 *
 * @return void
 * @since 1.0.0
 *
 */
function groundhogg_load_plugin_textdomain() {
	load_plugin_textdomain( 'groundhogg', false, basename( __DIR__ ) . '/languages' );
}

/**
 * Load Groundhogg's translations again when the locale is switched, like for an email sent in the contact's language
 *
 * After a switch WordPress loads a text domain's translations just in time, from the one folder registered for it.
 * Add-ons that use the 'groundhogg' text domain register their own folder, and the last one wins, so without this the
 * switch would leave Groundhogg's own text in the site's language.
 *
 * @param string $locale the locale switched to
 *
 * @return void
 */
function groundhogg_reload_plugin_textdomain( $locale ) {

	global $wp_textdomain_registry;

	$folders = [
		// a language pack from WordPress.org comes first, like when it's loaded normally
		WP_LANG_DIR . '/plugins/',
		__DIR__ . '/languages/',
	];

	// the add-on's that WordPress would have loaded, so its text is translated too
	$registered = $wp_textdomain_registry ? $wp_textdomain_registry->get( 'groundhogg', $locale ) : false;

	if ( $registered ) {
		$folders[] = trailingslashit( $registered );
	}

	foreach ( array_unique( array_map( 'wp_normalize_path', $folders ) ) as $folder ) {

		$mofile = $folder . 'groundhogg-' . $locale . '.mo';

		// load_textdomain() reads the .l10n.php version when there is one
		if ( is_readable( $mofile ) || is_readable( substr( $mofile, 0, - 3 ) . '.l10n.php' ) ) {
			load_textdomain( 'groundhogg', $mofile, $locale );
		}
	}
}

/**
 * Groundhogg admin notice for minimum PHP version.
 *
 * Warning when the site doesn't have the minimum required PHP version.
 *
 * @return void
 * @since 2.0
 *
 */
function groundhogg_fail_php_version() {
	/* translators: %s: PHP version */
	$message      = sprintf( esc_html__( 'Groundhogg requires PHP version %s+, plugin is currently NOT RUNNING.', 'groundhogg' ), GROUNDHOGG_MINIMUM_PHP_VERSION );
	$html_message = sprintf( '<div class="error">%s</div>', wpautop( $message ) );
	echo wp_kses_post( $html_message );
}

/**
 * Groundhogg admin notice for minimum WordPress version.
 *
 * Warning when the site doesn't have the minimum required WordPress version.
 *
 * @return void
 * @since 2.0
 *
 */
function groundhogg_fail_wp_version() {
	/* translators: %s: WordPress version */
	$message      = sprintf( esc_html__( 'Groundhogg requires WordPress version %s+. Because you are using an earlier version, the plugin is currently NOT RUNNING.', 'groundhogg' ), GROUNDHOGG_MINIMUM_WORDPRESS_VERSION );
	$html_message = sprintf( '<div class="error">%s</div>', wpautop( $message ) );
	echo wp_kses_post( $html_message );
}
