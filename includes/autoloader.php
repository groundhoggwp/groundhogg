<?php

namespace Groundhogg;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Groundhogg autoloader.
 *
 * Groundhogg autoloader handler class is responsible for loading the different
 * classes needed to run the plugin.
 *
 * Borrowed from Elementor, thanks guys...
 *
 * @since 2.0
 */
class Autoloader {

	/**
	 * Classes map.
	 *
	 * Maps Groundhogg classes to file names.
	 *
	 * @since  1.6.0
	 * @access private
	 * @static
	 *
	 * @var array Classes used by groundhogg.
	 */
	private static $classes_map = [
		'Replacements'                      => 'includes/replacements.php',
		'Settings'                          => 'includes/settings.php',
		// Compat
		'Backwards_Compatibility'           => 'includes/compat/backwards-compatibility.php',
		'Plugin_Compatibility'              => 'includes/compat/plugin-compatibility.php',
		'WPML_Email_Package'                => 'includes/compat/wpml-email-package.php',
		'Multilingual_Content'              => 'includes/compat/multilingual-content.php',
		// Contacts
		'Activity_Handler'                  => 'includes/contacts/activity-handler.php',
		'Contact_Query'                     => 'includes/contacts/contact-query.php',
		'Legacy_Contact_Query'              => 'includes/contacts/legacy-contact-query.php',
		'Preferences'                       => 'includes/contacts/preferences.php',
		'Properties'                        => 'includes/contacts/properties.php',
		'Saved_Searches'                    => 'includes/contacts/saved-searches.php',
		'Tag_Mapping'                       => 'includes/contacts/tag-mapping.php',
		'Tag_Query'                         => 'includes/contacts/tag-query.php',
		'User_Syncing'                      => 'includes/contacts/user-syncing.php',
		// Cron
		'Cleanup_Actions'                   => 'includes/cron/cleanup-actions.php',
		'Daily_Actions'                     => 'includes/cron/daily-actions.php',
		// Email
		'Block_Registry'                    => 'includes/email/block-registry.php',
		'Bounce_Checker'                    => 'includes/email/bounce-checker.php',
		'Email_Fonts'                       => 'includes/email/email-fonts.php',
		'Email_Logger'                      => 'includes/email/email-logger.php',
		'Email_Plain_Text'                  => 'includes/email/email-plain-text.php',
		'Email_Strings'                     => 'includes/email/email-strings.php',
		'Email_Variations'                  => 'includes/email/email-variations.php',
		'Email_Video_Thumbnail'             => 'includes/email/email-video-thumbnail.php',
		'Imap_Inbox'                        => 'includes/email/imap-inbox.php',
		'Mailhawk'                          => 'includes/email/mailhawk.php',
		'Multilingual'                      => 'includes/email/multilingual.php',
		'GH_Mailer'                         => 'includes/mailer/gh-mailer.php',
		// Extensions
		'Extension'                         => 'includes/extensions/extension.php',
		'Extension_Upgrader'                => 'includes/extensions/extension-upgrader.php',
		'Library'                           => 'includes/extensions/library.php',
		'License'                           => 'includes/extensions/license-manager.php',
		'License_Manager'                   => 'includes/extensions/license-manager.php',
		// Frontend
		'Rewrites'                          => 'includes/frontend/rewrites.php',
		'Shortcodes'                        => 'includes/frontend/shortcodes.php',
		'Template_Loader'                   => 'includes/frontend/template-loader.php',
		'Tracking'                          => 'includes/frontend/tracking.php',
		// Install
		'Main_Installer'                    => 'includes/install/main-installer.php',
		'Main_Roles'                        => 'includes/install/main-roles.php',
		'Main_Updater'                      => 'includes/install/main-updater.php',
		'Old_Updater'                       => 'includes/install/old-updater.php',
		// PII
		'Pii'                               => 'includes/pii/pii.php',
		'Pii_Admin'                         => 'includes/pii/pii-admin.php',
		'Pii_Rest'                          => 'includes/pii/pii-rest.php',
		// Telemetry
		'Telemetry'                         => 'includes/telemetry/telemetry.php',
		'Telemetry_Snapshot'                => 'includes/telemetry/telemetry-snapshot.php',
		// UI
		'Command_Palette'                   => 'includes/ui/command-palette.php',
		'Modal'                             => 'includes/ui/modal.php',
		'Notices'                           => 'includes/ui/notices.php',
		'Pointers'                          => 'includes/ui/pointers.php',
		'Reviews'                           => 'includes/ui/reviews.php',
		'Scripts'                           => 'includes/ui/scripts.php',
		'Site_Health'                       => 'includes/ui/site-health.php',
		// Utils
		'Big_File_Uploader'                 => 'includes/utils/big-file-uploader.php',
		'Faker'                             => 'includes/utils/faker.php',
		'Proxy_Service'                     => 'includes/utils/proxy-service.php',
		'Supports_Errors'                   => 'includes/utils/supports-errors.php',
		'HTML'                              => 'includes/utils/html.php',
		'Html_Merge_Tags'                   => 'includes/utils/html-merge-tags.php',
		'Utils'                             => 'includes/utils/utils.php',
		'Email_Parser'                      => 'includes/utils/email-parser.php',
		'Files'                             => 'includes/utils/files.php',
		'Location'                          => 'includes/utils/location.php',
		'Updater'                           => 'includes/utils/updater.php',
		'Roles'                             => 'includes/utils/roles.php',
		'Installer'                         => 'includes/utils/installer.php',
		'Date_Time'                         => 'includes/utils/date-time.php',
		'Base_Object'                       => 'includes/classes/base-object.php',
		'DB_Object'                         => 'includes/classes/db-object.php',
		'Base_Object_With_Meta'             => 'includes/classes/base-object-with-meta.php',
		'DB_Object_With_Meta'               => 'includes/classes/db-object-with-meta.php',
		'Contact'                           => 'includes/classes/contact.php',
		'Custom_Object'                     => 'includes/classes/custom-object.php',
		'Custom_Object_Type'                => 'includes/classes/custom-object-type.php',
		'Campaign'                          => 'includes/classes/campaign.php',
		'Email_Log_Item'                    => 'includes/classes/email-log-item.php',
		'Submission'                        => 'includes/classes/submission.php',
		'Reports'                           => 'includes/reporting/reports.php',
		'Email'                             => 'includes/classes/email.php',
		'Library_Email'                     => 'includes/classes/library-email.php',
		'Event'                             => 'includes/classes/event.php',
		'Event_Queue_Item'                  => 'includes/classes/event-queue-item.php',
		'Tag'                               => 'includes/classes/tag.php',
		'Broadcast'                         => 'includes/classes/broadcast.php',
		'Recurring_Broadcast'               => 'includes/classes/recurring-broadcast.php',
		'Funnel'                            => 'includes/classes/funnel.php',
		'Step'                              => 'includes/classes/step.php',
//		'Background_Task'                   => 'includes/classes/background-task.php',
		'Temp_Step'                         => 'includes/classes/temp-step.php',
		'Bulk_Jobs\Bulk_Job'                => 'includes/bulk-jobs/bulk-job.php',
		'Event_Process'                     => 'includes/interfaces/event-process.php',
		// Form
		'Form\Form'                         => 'includes/form/form.php',
		'Form\Fields\Field'                 => 'includes/form/fields/field.php',
		'Form\Fields\Column'                => 'includes/form/fields/column.php',
		'Form\Fields\Row'                   => 'includes/form/fields/row.php',
		'Form\Fields\Input'                 => 'includes/form/fields/input.php',
		'Form\Fields\Text'                  => 'includes/form/fields/text.php',
		'Form\Fields\Textarea'              => 'includes/form/fields/textarea.php',
		'Form\Fields\First'                 => 'includes/form/fields/first.php',
		'Form\Fields\Last'                  => 'includes/form/fields/last.php',
		'Steps\Benchmarks\Form_Integration' => 'includes/steps/benchmarks/base/form-integration.php',
		'Background_Tasks'                  => 'includes/background/background-tasks.php',
	];

	/**
	 * Run autoloader.
	 *
	 * Register a function as `__autoload()` implementation.
	 *
	 * @since  1.6.0
	 * @access public
	 * @static
	 */
	public static function run() {
		spl_autoload_register( [ __CLASS__, 'autoload' ] );
	}

	/**
	 * Load class.
	 *
	 * For a given class name, require the class file.
	 *
	 * @since  1.6.0
	 * @access private
	 * @static
	 *
	 * @param string $relative_class_name Class name.
	 *
	 */
	private static function load_class( $relative_class_name ) {

		if ( isset( self::$classes_map[ $relative_class_name ] ) ) {
			$filename = GROUNDHOGG_PATH . '/' . self::$classes_map[ $relative_class_name ];
		} else {
			$filename = strtolower(
				preg_replace(
					[ '/([a-z])([A-Z])/', '/_/', '/\\\/' ],
					[ '$1-$2', '-', DIRECTORY_SEPARATOR ],
					$relative_class_name
				)
			);

			$is_filename = GROUNDHOGG_PATH . $filename . '.php';

			if ( ! file_exists( $is_filename ) ) {
				$filename = wp_normalize_path( GROUNDHOGG_PATH . 'includes/' . $filename . '.php' );
			} else {
				$filename = $is_filename;
			}
		}

		if ( is_readable( $filename ) ) {
			require $filename;
		}
	}

	/**
	 * Autoload.
	 *
	 * For a given class, check if it exist and load it.
	 *
	 * @since  1.6.0
	 * @access private
	 * @static
	 *
	 * @param string $class Class name.
	 *
	 */
	private static function autoload( $class ) {
		if ( 0 !== strpos( $class, __NAMESPACE__ . '\\' ) ) {
			return;
		}

		$relative_class_name = preg_replace( '/^' . __NAMESPACE__ . '\\\/', '', $class );

		$final_class_name = __NAMESPACE__ . '\\' . $relative_class_name;

		if ( ! class_exists( $final_class_name ) ) {
			self::load_class( $relative_class_name );
		}
	}
}
