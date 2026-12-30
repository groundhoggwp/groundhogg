<?php

namespace Groundhogg\Admin\Funnels;

use Groundhogg\Contact;
use Groundhogg\Event;
use Groundhogg\Event_Queue_Item;
use Groundhogg\Pii;
use Groundhogg\Step;
use Groundhogg\Steps\Actions\Send_Email;
use Groundhogg\Utils\DateTimeHelper;
use WP_CLI;
use function cli\prompt;
use function Groundhogg\array_find;
use function Groundhogg\Cli\doing_cli;
use function Groundhogg\get_array_var;
use function Groundhogg\get_object_ids;
use function Groundhogg\the_funnel;
use function WP_CLI\Utils\format_items;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

class Simulator {

	protected static $flow = [];
	protected static $options = [];
	protected static $steps = [];
	protected static $is_dry_run = true;

	/**
	 * The contact being simulated, so a restricted user's trace can be scrubbed of their details
	 *
	 * @var Contact|null
	 */
	protected static $contact = null;

	/**
	 * @var Event
	 */
	protected static $curr_event;

	/**
	 * Allow for the persistence of event arguments during simulation
	 *
	 * @var array
	 */
	protected static $event_args = [];

	/**
	 * Allow adding new event args
	 *
	 * @param array $args
	 *
	 * @return void
	 */
	public static function set_event_args( $args ) {
		self::$event_args = array_merge( self::$event_args, $args );
	}

	/**
	 * Get an arg from the args array
	 *
	 * @param string $arg
	 * @param        $default
	 *
	 * @return bool|mixed
	 */
	public static function get_event_arg( string $arg, $default = false ) {
		return get_array_var( self::$event_args, $arg, $default );
	}

	/**
	 * Get all the event args of the simulation
	 *
	 * @return array
	 */
	public static function get_event_args() {
		return self::$event_args;
	}

	/**
	 * Whether the simulator is running or not
	 *
	 * @var bool
	 */
	protected static bool $is_simulating = false;

	public static function is_dry_run() {
		return self::$is_dry_run;
	}

	public static function is_simulating() {
		return self::$is_simulating;
	}

	/**
	 * @param $step_or_id Step|int
	 *
	 * @return Step
	 */
	protected static function asFromSteps( $step_or_id ) {

		if ( ! $step_or_id ) {
			return $step_or_id;
		}

		if ( ! is_a( $step_or_id, Step::class ) ) {
			$step_or_id = new Step( $step_or_id );
		}

		return array_find( self::$steps, function ( Step $other ) use ( $step_or_id ) {
			return $other->ID === $step_or_id->ID;
		} );

	}

	/**
	 * @param Step $from
	 *
	 * @return Step
	 */
	protected static function getNext( Step $from ) {
		return array_find( array_filter( self::$steps, function ( Step $step ) use ( $from ) {
			return in_array( $step->branch, $from->get_branch_path_ids() );
		} ), function ( Step $step ) use ( $from ) {
			return $step->is_after( $from );
		} );
	}

	/**
	 * If ajax, add to the flow variable
	 * if cli, straight out...
	 *
	 * @param $item string|int
	 *
	 * @return void
	 */
	public static function log( $item ) {

		// not simulating, bail
		if ( ! self::is_simulating() ) {
			return;
		}

		// what a step says it did can have the contact's details in it, a note or a task that was merged for them
		if ( is_string( $item ) && Pii::is_restricted() ) {
			$item = Pii::scrub_text( $item, self::$contact );
		}

		self::$flow[] = $item;

		if ( doing_cli() ) {
			if ( is_numeric( $item ) ) {
				$step = self::asFromSteps( $item );
				$item = $step->get_title();
			}
			WP_CLI::log( sanitize_text_field( $item ) );
		}
	}

	/**
	 * Respond to the request - behavior depends entirely on who's calling:
	 * - AJAX (the funnel editor's own "Simulate" panel): send a JSON response and terminate,
	 *   same as always.
	 * - WP-CLI (`wp groundhogg-tests simulate`): print a success message, same as always.
	 * - Anything else (e.g. a WordPress Ability, or any other plain PHP caller): return the
	 *   flow/options data structurally instead of dying or fataling (WP_CLI::success() would
	 *   fatal with "Class WP_CLI not found" outside an actual CLI request).
	 *
	 * @return array|void
	 */
	public static function respond() {

		if ( wp_doing_ajax() ) {
			wp_send_json( [
				'flow'    => self::$flow,
				'options' => self::$options
			] );
		}

		if ( doing_cli() ) {
			WP_CLI::success( 'Simulation complete!' );

			return;
		}

		return [
			'flow'    => self::$flow,
			'options' => self::$options,
		];
	}

	/**
	 * Get the trigger to continue from via the command line...
	 *
	 * @param $steps
	 *
	 * @return Step|null
	 */
	protected static function cli_handle_trigger_select( $steps ) {

		if ( ! doing_cli() ) {
			return null;
		}

		$options = array_map( function ( Step $step ) {
			return [
				'ID'    => $step->ID,
				'title' => $step->get_title(),
			];
		}, $steps );

		WP_CLI::log( "\nSelect a trigger to continue..." );

		format_items( 'table', $options, array( 'ID', 'title' ) );

		while ( true ) {

			$confirm = prompt( "Enter the ID or [n/0] to stop", false );
			$confirm = absint( $confirm );

			if ( $confirm === 0 ) {
				return null;
			}

			$step = self::asFromSteps( $confirm );

			if ( $step ) {
				return $step;
			}
		}
	}

	public static function simulate( Step $step, Contact $contact, bool $dryRun = true, array $event_args = [] ) {

		the_funnel( $step->get_funnel() );

		self::$is_dry_run = $dryRun;

		// Static, so they'd otherwise carry over from a previous run in the same process - which is more than one
		// per request for WP-CLI, tests, or an ability called more than once. The loop limit counts self::$flow too.
		self::$flow       = [];
		self::$options    = [];
		self::$event_args = $event_args;
		self::$contact    = $contact;

		if ( ! $step->exists() ) {

			if ( wp_doing_ajax() ) {
				wp_send_json_error();
			}

			return new \WP_Error( 'invalid_step', 'The provided step does not exist.' );
		}

		self::$is_simulating = true;

		$funnel      = $step->get_funnel();
		self::$steps = $funnel->get_steps();
		$step        = self::asFromSteps( $step );

		/* @var $current Step */
		/* @var $next Step */
		/* @var $prev Step */

		$current = $step;
		$prev    = new Step();
		$next    = false;
		$time    = time();

		self::log( '🟩 Starting simulation...' );

		while ( $current ) {

			$current->enqueued_contact = $contact;

			// process step-based and timer logic...
			$current = Step::_maybe_filter_step_before_enqueuing( $current, $contact );

			if ( ! is_a( $current, Step::class ) ) {
				continue;
			}

			self::log( $current->get_id() );

			if ( $current->is_benchmark() ) {
				$next = array_find( self::$steps, function ( Step $step ) use ( $current ) {
					return $step->is_after( $current );
				} );
			} else if ( $current->is_logic() && method_exists( $current->get_step_element(), 'get_logic_action' ) ) {

				self::log( "🧠 Evaluating logic..." );

				$next = $current->get_step_element()->get_logic_action( $contact );
				$next = self::asFromSteps( $next );

				if ( $current->is_branch_logic() ) {
					if ( $next ) {
						$branch_name = $current->get_step_element()->_get_branch_name( $next->branch );
						self::log( "☑️ Matches conditions for <span class='gh-text purple'>$branch_name</span>" );
					} else {
						self::log( "✖️ No matching steps found, skipping..." );
					}
				} else {

					if ( $next ) {
						// avoid infinite looping...
						$step_counts = array_count_values( self::$flow );
						$nextId      = $next->get_id();

						if ( isset( $step_counts[ $nextId ] ) && $step_counts[ $nextId ] > 2 ) {
							$next = false;
							self::log( "➰ Simulation loop limit exceeded, moving on..." );
						} else {

							if ( $next->is_after( $current ) ) {
								self::log( "⏩ Travelling to target..." );
							} else {
								self::log( "⏪ Travelling to target..." );
							}

						}
					} else if ( $next === null ) {
						self::log( "🛑 Stopping the flow..." );
					} else {
						self::log( "▶️ Moving on..." );
					}
				}

				if ( $next === false ) {
					$next = self::getNext( $current );
				}

			} else {

				$no_run_time = false;

				if ( $current->is_timer() ) {

					try {
						$time = $current->get_run_time( $time );
						self::log( "⌛ Wait until " . ( new DateTimeHelper( $time ) )->wpDateTimeFormat() );
					} catch ( \Exception $e ) {
						// a contact isn't put in a timer that has no time to run, so the flow ends here for them
						self::log( sprintf( "🛑 %s", $e->getMessage() ) );
						$no_run_time = true;
					}
				} else if ( ! self::is_dry_run() ) {

					$event = new Event();
					$event->create( [
						'time'           => $time,
						'time_scheduled' => time(),
						'step_id'    => $current->ID,
						'funnel_id'  => $funnel->ID,
						'contact_id' => $contact->ID,
						'event_type' => Event::FUNNEL,
						'status'     => Event::WAITING,
					] );

					if ( ! $event->exists() ) {
						self::log( '🚨 Unable to create event record' );
					}

					// add the event args here also
					$event->set_args( self::$event_args );

					if ( $current->type_is( Send_Email::TYPE ) ) {
						$event->update( [ 'email_id' => $current->get_meta( 'email_id' ) ] );
					}

					// run the step, but use a simulated event
					$current->get_step_element()->pre_run( $contact, $event );
					$result = $current->get_step_element()->run( $contact, $event );

					// update event args if there were any changes
					$event->set_args( self::$event_args );

					if ( is_wp_error( $result ) ) {
						self::log( sprintf( "⚠️ %s", $result->get_error_message() ) );
						$event->update( [ 'status' => Event::FAILED ] );
					}
					else if ( $result === false ) {
						self::log( sprintf( "⚠️ %s", "Step failed to run during simulation." ) );
						$event->update( [ 'status' => Event::SKIPPED ] );
					} else {
						$event->update( [ 'status' => Event::COMPLETE ] );
					}

				}

				$next = $no_run_time ? false : self::getNext( $current );
			}

			if ( $next && $next->is_benchmark() ) {

				if ( ! $next->can_passthru() ) {
					$siblings = $next->get_siblings_of_same_level();
					$passthru = array_find( $siblings, function ( Step $step ) {
						return $step->is_benchmark() && $step->can_passthru();
					} );

					// no pass thru benchmark, so we prompt to see which way to go
					if ( ! $passthru ) {

						array_unshift( $siblings, $next );

						// Populated regardless of calling context - only AJAX terminates early
						// on it here; other callers (CLI, or a plain PHP/Ability caller) pick it
						// up from the final respond() once the loop below ends this run.
						self::$options = get_object_ids( $siblings );

						if ( wp_doing_ajax() ) {
							self::respond();
						}

						$next = null;

						if ( doing_cli() ) {
							$next = self::cli_handle_trigger_select( $siblings );
						}
					} else {
						$next = $passthru;
						self::log( "🚶‍➡️ Passing through trigger..." );
					}
				}
			}

			$prev    = $current;
			$current = $next;
		}

		self::log( '🏁 Simulation complete!' );

		self::$is_simulating = false;

		return self::respond();
	}

}
