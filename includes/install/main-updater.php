<?php

namespace Groundhogg;

use Groundhogg\AI\AI;
use Groundhogg\Background\Add_Activity_Indexes;
use Groundhogg\Background\Iterate_Over_List;
use Groundhogg\Background\Migrate_Composed_Emails;
use Groundhogg\Background\Rebuild_Email_Plain_Text;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Steps\Actions\Send_Email;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
class Main_Updater extends Old_Updater {

	/**
	 * New class for managing the *new* update format
	 *
	 * @return array[]
	 */
	protected function get_updates() {
		return [
			'2.7.11.3' => [
				'automatic'   => true,
				'description' => __( 'Refresh permalinks so that the new email archive feature works.', 'groundhogg' ),
				'callback'    => function () {
					install_custom_rewrites();

					$steps = get_db( 'steps' )->query( [
						'step_type'   => Send_Email::TYPE,
						'step_status' => 'active'
					] );

					array_map_to_step( $steps );

					foreach ( $steps as $step ) {
						$email_id = absint( $step->get_meta( 'email_id' ) );

						get_db( 'events' )->update( [
							'funnel_id'  => $step->get_funnel_id(),
							'step_id'    => $step->get_id(),
							'event_type' => Event::FUNNEL,
							'status'     => Event::COMPLETE,
						], [ 'email_id' => $email_id ] );
					}
				}
			],
			'2.7.11.7' => [
				'automatic'   => true,
				'description' => __( 'Refresh permalinks for shortened tracking URL structure.', 'groundhogg' ),
				'callback'    => function () {
					install_custom_rewrites();
				}
			],
			'3.0'      => [
				'automatic'   => true,
				'description' => __( 'Update the emails table.', 'groundhogg' ),
				'callback'    => function () {
					// Update the emails table to add `plain` and `type` as a column
					get_db( 'emails' )->create_table();
				}
			],
			'3.0.1'    => [
				'automatic'   => true,
				'description' => __( 'Disable the Advanced Email Editor automatically.', 'groundhogg' ),
				'callback'    => function () {
					delete_option( 'gh_use_advanced_email_editor' );
				}
			],
			'3.1'      => [
				'automatic'   => true,
				'description' => __( 'Enable tag mapping.', 'groundhogg' ),
				'callback'    => function () {
					update_option( 'gh_enable_tag_mapping', 'on' );
				}
			],
			'3.2.2'    => [
				'automatic'   => true,
				'description' => __( 'Rename cron job hooks.', 'groundhogg' ),
				'callback'    => function () {
					wp_clear_scheduled_hook( 'gh_purge_old_email_logs' );
					wp_clear_scheduled_hook( 'gh_purge_page_visits' );
				}
			],
			'3.2.3.1'  => [
				'automatic'   => true,
				'description' => __( 'Re-sync funnel step statuses.', 'groundhogg' ),
				'callback'    => function () {

					$query   = new Table_Query( 'funnels' );
					$funnels = $query->get_objects( Funnel::class );

					foreach ( $funnels as $funnel ) {
						$funnel->update_step_status();
					}
				}
			],
			'3.3'      => [
				'automatic'   => true,
				'description' => __( 'List-Unsubscribe header is now required.', 'groundhogg' ),
				'callback'    => function () {
					// List-Unsubscribe is now required, delete this options since it has become unused
					delete_option( 'gh_disable_unsubscribe_header' );
				}
			],
			'3.3.1'    => [
				'automatic'   => true,
				'description' => __( 'Add background tasks table for better logging and management of background tasks.', 'groundhogg' ),
				'callback'    => function () {
					get_db( 'background_tasks' )->create_table();
				}
			],
			'3.3.2'    => [
				'automatic'   => true,
				'description' => __( 'Combine cron tasks into a single hook.', 'groundhogg' ),
				'callback'    => function () {
					wp_clear_scheduled_hook( 'groundhogg/purge_email_logs' );
					wp_clear_scheduled_hook( 'groundhogg/purge_expired_permissions_keys' );
				}
			],
			'3.4'      => [
				'automatic'   => true,
				'description' => __( 'Update permalinks, submissions table, and the campaigns table.', 'groundhogg' ),
				'callback'    => function () {
					get_db( 'campaigns' )->create_table();
					get_db( 'submissions' )->create_table();
					install_custom_rewrites();
				}
			],
			'3.4.1'    => [
				'automatic'   => true,
				'description' => __( 'Create new user agents table and add user agent columns to page visits and activity.', 'groundhogg' ),
				'callback'    => function () {
					get_db( 'user_agents' )->create_table();
					get_db( 'activity' )->create_table();
					get_db( 'page_visits' )->create_table();
				}
			],
			'3.4.2'    => [
				'automatic'   => true,
				'description' => __( 'Convert IP Address columns to binary and optimize table indexes.', 'groundhogg' ),
				'callback'    => function () {
					db()->activity->update_3_4_2();
					db()->events->update_3_4_2();
					db()->event_queue->update_3_4_2();
					db()->page_visits->update_3_4_2();
					db()->form_impressions->update_3_4_2();
				}
			],
			'3.4.2.1'  => [
				'automatic'   => true,
				'description' => __( 'Fix IP Address column not renamed correctly.', 'groundhogg' ),
				'callback'    => function () {
					db()->activity->maybe_fix_ip_column();
					db()->page_visits->maybe_fix_ip_column();
					db()->form_impressions->maybe_fix_ip_column();
				}
			],
			'3.5'      => [
				'automatic'   => true,
				'description' => __( 'Subscribe admins that can view reports to the new email performance reports.', 'groundhogg' ),
				'callback'    => function () {
					$owners = filter_by_cap( get_owners(), 'view_reports' );
					foreach ( $owners as $owner ) {

						// Ignore super admin and admins that do not have an email the belongs to the current site. For example agency users
						if ( ( is_multisite() && is_super_admin( $owner->ID ) ) || ! email_is_same_domain( $owner->user_email ) ) {
							continue;
						}

						update_user_meta( $owner->ID, 'gh_broadcast_results', 1 );
						update_user_meta( $owner->ID, 'gh_weekly_overview', 1 );
					}

					// Clear the purge page visits hook because we're going to use the daily hook instead
					wp_clear_scheduled_hook( 'groundhogg/purge_page_visits' );
				}
			],
			'3.5.1'    => [
				'automatic'   => true,
				'description' => __( 'Unsubscribe super admins, support, and unrelated emails from email reports.', 'groundhogg' ),
				'callback'    => function () {
					$owners = filter_by_cap( get_owners(), 'view_reports' );
					foreach ( $owners as $owner ) {
						// Unsubscribe super admin and admins that do not have an email the belongs to the current site. For example agency users
						if ( ( is_multisite() && is_super_admin( $owner->ID ) ) || ! email_is_same_domain( $owner->user_email ) ) {
							delete_user_meta( $owner->ID, 'gh_broadcast_results' );
							delete_user_meta( $owner->ID, 'gh_weekly_overview' );
						}
					}
				}
			],
			'3.7'      => [
				'automatic'   => true,
				'description' => __( 'Add time_claimed flag for events and background tasks', 'groundhogg' ),
				'callback'    => function () {
					wp_unschedule_hook( 'groundhogg/cleanup' );
					wp_unschedule_hook( 'groundhogg/check_bounces' );
					db()->background_tasks->create_table();
					db()->event_queue->create_table();
				}
			],
			'3.7.2'    => [
				'automatic'   => true,
				'description' => __( 'Add names for submissions.', 'groundhogg' ),
				'callback'    => function () {
					db()->submissions->create_table(); // add name column
				}
			],
			'3.7.3'    => [
				'automatic'   => true,
				'description' => __( 'Add the <code>altbody</code> column to the logs DB table.', 'groundhogg' ),
				'callback'    => function () {
					db()->email_log->create_table(); // add altbody column
				}
			],
			'3.7.3.6'  => [
				'automatic'   => true,
				/* translators: %s: the plugin/brand name */
				'description' => sprintf( __( 'Add <code>big_uploads</code> capability to %s roles.', 'groundhogg' ), esc_html( white_labeled_name() ) ),
				'callback'    => function () {
					foreach ( Main_Roles::$owner_roles as $owner_role ) {
						$role = get_role( $owner_role );

						if ( $role && method_exists( $role, 'add_cap' ) ) {
							$role->add_cap( 'big_uploads' );
						}
					}
				}
			],
			'3.7.4'    => [
				'automatic'   => true,
				'description' => __( 'Add <code>summary</code> column to notes table.', 'groundhogg' ),
				'callback'    => function () {
					db()->notes->create_table();
				}
			],
			'4.0'    => [
				'automatic'   => true,
				'description' => __( 'Database table upgrades for 4.0.', 'groundhogg' ),
				'callback'    => function () {
					db()->events->create_table(); // add args
					db()->event_queue->create_table(); // add args
					db()->steps->create_table();
					db()->steps->update( [ 'branch' => '' ], [ 'branch' => 'main' ] );

					$funnelQuery = new Table_Query( 'funnels' );
					$funnels = $funnelQuery->get_objects( Funnel::class );
					foreach ( $funnels as $funnel ) {
						$funnel->set_step_levels(); // set the initial step levels
						$funnel->commit();
					}
				}
			],
			'4.2.6' => [
				'automatic'   => true,
				'description' => __( 'Update the safe-mode must-use plugin file.', 'groundhogg' ),
				'callback'    => function () {
					maybe_install_safe_mode_plugin();
				}
			],
			'4.2.10' => [
				'automatic'   => true,
				'description' => __( 'Update the tag relationships table.', 'groundhogg' ),
				'callback'    => function () {
					db()->tag_relationships->create_table(); // add the date_created column
				}
			],
			'4.3.3'  => [
				'automatic'   => true,
				'description' => __( 'Add the `is_free` column to the contacts table.', 'groundhogg' ),
				'callback'    => function () {
					db()->contacts->create_table();

					Background_Tasks::add( new Iterate_Over_List(
						__( 'Set `is_free` for all contacts', 'groundhogg' ),
						get_free_email_providers(),
						[ __CLASS__, 'v_433_bg_callback' ],
						20
					) );
				},
			],
			'4.5'  => [
				'automatic'   => true,
				'description' => __( 'Upgrade the broadcasts table for recurring schedules.', 'groundhogg' ),
				'callback'    => function () {
					db()->broadcasts->create_table();
					install_custom_rewrites();
				},
			],
			'4.5.4'  => [
				'automatic'   => true,
				'description' => __( 'Make sure rewrites are super duper flushed!', 'groundhogg' ),
				'callback'    => function () {
					install_custom_rewrites();
				},
			],
			'4.7'  => [
				'automatic'   => true,
				'description' => __( 'Upgrade emails table to use sender profiles instead of exclusively user accounts.', 'groundhogg' ),
				'callback'    => function () {
					// add from_profile column
					db()->emails->create_table();

					// collect all emails that have the from user set to 0
					// upgrade to use default or owner
					$emailQuery = new Table_Query( 'emails' );
					$emailQuery->where()->equals( 'from_user', 0 );
					$emails = $emailQuery->get_objects( Email::class );

					foreach ( $emails as $email ) {

						$use_default_from = $email->get_meta( 'use_default_from' );

						$email->update([
							'from_profile' => $use_default_from ? 'default' : 'owner',
						]);

						$email->delete_meta( 'use_default_from' );

					}

					// the rest get from_user set to from_profile with a user- prefix
					$emailQuery = new Table_Query('emails');
					$emailQuery->where()->greaterThanEqualTo( 'from_user', 1 );
					$emailQuery->add_safe_column( "CONCAT( 'user-', from_user )" );
					$emailQuery->update([
						'from_profile' => "CONCAT( 'user-', from_user )"
					]);
				},
			],
			'4.7.2' => [
				'automatic'   => true,
				'description' => __( 'Upgrade the license system', 'groundhogg' ),
				'callback'    => function () {

					// then we get the old individual extension licenses
					// old license markup [ item_id => [ license: string, status: invalid, valid, expiry: ymd his ], ... ]
					$old_licenses   = get_option( 'gh_extensions' ) ?: [];
					$old_licenses   = wp_list_pluck( $old_licenses, 'license' ) ;
					$master_license = get_option( 'gh_master_license' );

					// then we should migrate it to the new license system
					if ( $master_license ) {
						$old_licenses[] = $master_license;
					}

					$old_licenses = array_filter( array_unique( $old_licenses ) );

					// activate the license to instantiate the new License object, should be only a few licenses, in most cases one
					foreach ( $old_licenses as $license ) {
						License_Manager::activate_license( $license, true );
					}

					// cleanup unused options
					delete_option( 'gh_extensions' );
					delete_option( 'gh_master_license' );
				},
			],
			'4.8' => [
				'automatic'   => true,
				'description' => __( 'Add tables for custom objects.', 'groundhogg' ),
				'callback'    => function () {
					get_db( 'custom_objects' )->create_table();
					get_db( 'custom_object_meta' )->create_table();
				},
			],
			'4.9' => [
				'automatic'   => true,
				'description' => __( 'Add the messages table, move composed emails from activity to messages, and add indexes to the activity table for faster reports and segments.', 'groundhogg' ),
				'callback'    => function () {
					get_db( 'messages' )->create_table();

					if ( ! db()->activity->has_performance_indexes() ) {
						// building an index on a large activity table can take minutes, so do it online in the background
						Background_Tasks::add( new Add_Activity_Indexes() );
					}

					// queued after the indexes so that finding the composed emails benefits from them
					Background_Tasks::add( new Migrate_Composed_Emails() );
				},
			],
			'4.11' => [
				'automatic'   => true,
				'description' => __( 'Add the <code>view_contact_pii</code> capability to every role that can view contacts, so that access to contact personal information can be taken away from a role or user. Copy the interface settings of the site, now chosen by each user on their profile, to every user who can view contacts.', 'groundhogg' ),
				'callback'    => function () {

					self::move_interface_settings_to_users();
					self::grant_view_contact_pii();
				},
			],
			'4.13' => [
				'automatic'   => true,
				'description' => __( 'Copy the thumbnails of email video blocks into the plugin\'s uploads folder, and update the emails that show them if the server lets them be loaded from there. The old copies are kept for emails that were already sent. Add a column to the emails table for email variations, like a version of an email in another language. Add the AI usage table. Give the <code>use_ai</code> capability to administrators and marketers, unless it was already set on their role. No other capability is changed.', 'groundhogg' ),
				'callback'    => function () {
					Email_Video_Thumbnail::copy_legacy_images();
					get_db( 'emails' )->create_table(); // add parent_id
					get_db( 'ai_usage' )->create_table();
					self::grant_use_ai();
				},
			],
			'4.14' => [
				'automatic'   => true,
				'description' => __( 'Rebuild the plain text version of emails in the background, so bold, italics and headings read as plain text rather than Markdown.', 'groundhogg' ),
				'callback'    => function () {
					Background_Tasks::add( new Rebuild_Email_Plain_Text() );
				},
			],
		];
	}

	/**
	 * Give the use_ai capability, and only that, to the roles that have it by default, administrators and marketers. A
	 * role that has it set already, granted or not, is left as it is.
	 *
	 * Not Roles::add_caps(), that puts back every default capability of every role, including ones a site took away on
	 * purpose like view_contact_pii or export_contacts. That is for installing only.
	 *
	 * @return void
	 */
	public static function grant_use_ai() {

		$roles = Plugin::instance()->roles;

		foreach ( wp_roles()->role_objects as $role_name => $role ) {

			$method = "get_{$role_name}_caps";

			// the roles that get it on a new install, see Main_Roles::get_other_caps()
			if ( ! method_exists( $roles, $method ) || ! in_array( AI::CAP, call_user_func( [ $roles, $method ] ), true ) ) {
				continue;
			}

			// WP_Role::add_cap() changes the role the caps of the current user were worked out from, WP_Roles::add_cap() doesn't
			if ( ! array_key_exists( AI::CAP, $role->capabilities ) ) {
				$role->add_cap( AI::CAP );
			}
		}

		// updates run after the caps of the current user were worked out, so they would be without it until the next request
		if ( is_user_logged_in() ) {
			wp_get_current_user()->for_site( get_current_blog_id() );
		}
	}

	/**
	 * Give every role and every user that can view contacts the capability to see their personal information, so that
	 * nothing changes until it is taken away. One that has it set already, granted or not, is left as it is.
	 *
	 * Roles that add-ons register later don't get it, and the caps of a user aren't kept up to date, so this is for the
	 * update only.
	 *
	 * @return void
	 */
	public static function grant_view_contact_pii() {

		foreach ( wp_roles()->role_objects as $role ) {

			// WP_Role::add_cap() changes the role the caps of the current user were worked out from, WP_Roles::add_cap() doesn't
			if ( $role->has_cap( 'view_contacts' ) && ! array_key_exists( Pii::CAP, $role->capabilities ) ) {
				$role->add_cap( Pii::CAP );
			}
		}

		// view_contacts can be given to a user, not by their role
		foreach ( get_users( [ 'capability' => 'view_contacts' ] ) as $user ) {

			if ( ! array_key_exists( Pii::CAP, (array) $user->caps ) && ! $user->has_cap( Pii::CAP ) ) {
				$user->add_cap( Pii::CAP );
			}
		}

		// updates run after the caps of the current user were worked out, so they would be without it until the next request
		if ( is_user_logged_in() ) {
			wp_get_current_user()->for_site( get_current_blog_id() );
		}
	}

	/**
	 * The interface settings of the whole site became preferences of the user. Copy what the site had chosen to every
	 * user who can view contacts, unless they have chosen already, so nobody notices the move.
	 *
	 * The site options are left alone, they remain the default of any user who hasn't chosen, like a user added later.
	 *
	 * @return void
	 */
	public static function move_interface_settings_to_users() {

		$roles = [];

		foreach ( wp_roles()->role_objects as $role_name => $role ) {
			if ( $role->has_cap( 'view_contacts' ) ) {
				$roles[] = $role_name;
			}
		}

		if ( empty( $roles ) ) {
			return;
		}

		$user_ids = get_users( [ 'role__in' => $roles, 'fields' => 'ID' ] );

		foreach ( [ 'gh_hide_tooltips', 'gh_is_admin_bar_widget_disabled', 'gh_disable_email_detection' ] as $key ) {

			if ( ! is_option_enabled( $key ) ) {
				continue;
			}

			foreach ( $user_ids as $user_id ) {
				if ( metadata_exists( 'user', $user_id, $key ) ) {
					continue;
				}

				update_user_meta( $user_id, $key, 'on' );
			}
		}

		$tab = get_option( 'gh_default_contact_tab' );

		if ( $tab ) {
			foreach ( $user_ids as $user_id ) {
				if ( ! get_user_meta( $user_id, 'gh_default_contact_tab', true ) ) {
					update_user_meta( $user_id, 'gh_default_contact_tab', $tab );
				}
			}
		}
	}

	/**
	 * Callback for background task to update contacts based on their email provider
	 *
	 * @param $email_providers
	 *
	 * @return void
	 */
	public static function v_433_bg_callback( $email_providers ) {

		$query = new Contact_Query();
		$or = $query->where()->subWhere( 'OR' );

		foreach ( $email_providers as $email_provider ) {
			$or->endsWith( 'email', '@' . $email_provider );
		}

		$query->update( [
			'is_free' => 1
		] );
	}

	/**
	 * Wrapper for new format
	 *
	 * @return array[]|string[]
	 */
	protected function get_available_updates() {
		return array_merge( parent::get_available_updates(), $this->get_updates() );
	}

}
