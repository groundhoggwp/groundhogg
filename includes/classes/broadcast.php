<?php

namespace Groundhogg;

use DateException;
use DateMalformedStringException;
use DateTimeInterface;
use Groundhogg\Background\Schedule_Broadcast;
use Groundhogg\Classes\Background_Task;
use Groundhogg\Classes\Recurring_Broadcast;
use Groundhogg\DB\Broadcast_Meta;
use Groundhogg\DB\Broadcasts;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Reporting\New_Reports\Traits\Broadcast_Stats;
use Groundhogg\Utils\DateTimeHelper;
use Groundhogg\Utils\Micro_Time_Tracker;
use GroundhoggSMS\Classes\SMS;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Broadcast
 *
 * This is a simple class that inits a broadcast like object for easy use and manipulation.
 * Also contains some api methods for the event queue
 *
 * @since       File available since Release 0.1
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Includes
 */
class Broadcast extends Base_Object_With_Meta implements Event_Process {

	const TYPE_SMS = 'sms';
	const TYPE_EMAIL = 'email';
	const FUNNEL_ID = 1;

	/**
	 * @var SMS|Email
	 */
	protected $object;

	/**
	 * Flag for whether the hook was added to check if the broadcast has been fully sent or not.
	 *
	 * @var bool
	 */
	static $sent_hook_set = false;

	/**
	 * Whether the object is transactional and thus avoids marketability.
	 *
	 * @return bool
	 */
	public function is_transactional() {

		$object = $this->get_object();
		if ( method_exists( $object, 'is_transactional' ) ) {
			return $object->is_transactional();
		}

		return false;
	}

	/**
	 * If the broadcast has been fully scheduled.
	 * Not the same as if the status is scheduled, which is mostly for display in the admin
	 *
	 * @return bool
	 */
	public function is_scheduled() {
		return boolval( $this->get_meta( 'is_scheduled' ) );
	}

	public function is_pending() {
		return $this->get_status() === 'pending';
	}

	public function is_cancelled() {
		return $this->get_status() === 'cancelled';
	}

	public function is_sent() {
		return $this->status_is( 'sent' );
	}

	public function status_is( $status ) {
		return $this->get_status() === $status;
	}

	/**
	 * If the broadcast is in the process of sending
	 *
	 * @return bool
	 */
	public function is_sending() {
		return $this->status_is( 'sending' );
	}

	/**
	 * If the broadcast is sent
	 * or if there are no pending events remaining
	 *
	 * @return bool
	 */
	public function is_fully_sent() {
		return $this->is_sent() || ! $this->has_pending_events();
	}

	/**
	 * Do any post setup actions.
	 *
	 * @return void
	 */
	protected function post_setup() {

		$this->query = maybe_unserialize_data( $this->query );

		switch ( $this->get_broadcast_type() ) {
			case self::TYPE_EMAIL:
				$this->object = new Email( $this->get_object_id() );
				break;
			case self::TYPE_SMS:

				if ( is_sms_plugin_active() ) {
					$this->object = new SMS( $this->get_object_id() );
				}

				break;
		}
	}

	/**
	 * Return the DB instance that is associated with items of this type.
	 *
	 * @return Broadcasts
	 */
	protected function get_db() {
		return get_db( 'broadcasts' );
	}

	/**
	 * Returns meta db for the Broadcast
	 *
	 * @return Broadcast_Meta
	 */
	protected function get_meta_db() {
		return get_db( 'broadcastmeta' );
	}

	/**
	 * @return int
	 */
	public function get_id() {
		return absint( $this->ID );
	}

	/**
	 * A string to represent the object type
	 *
	 * @return string
	 */
	protected function get_object_type() {
		return 'broadcast';
	}

	/**
	 * @return string|void
	 */
	public function get_funnel_title() {
		if ( $this->is_email() ) {
			return esc_html__( 'Broadcast Email', 'groundhogg' );
		} else {
			return esc_html__( 'Broadcast SMS', 'groundhogg' );
		}
	}

	/**
	 * @return string
	 */
	public function get_step_title() {
		return $this->get_title();
	}

	/**
	 * The query object
	 *
	 * @return array
	 */
	public function get_query() {
		return $this->query;
	}

	/**
	 * @return string
	 */
	public function get_broadcast_type() {
		return $this->object_type;
	}

	/**
	 * @return int
	 */
	public function get_object_id() {
		return absint( $this->object_id );
	}

	/**
	 * Whether the broadcast is sending an sms
	 *
	 * @return bool
	 */
	public function is_sms() {
		return $this->get_broadcast_type() === self::TYPE_SMS;
	}

	/**
	 * Whether the broadcast is sending an email
	 *
	 * @return bool
	 */
	public function is_email() {
		return $this->get_broadcast_type() === self::TYPE_EMAIL;
	}

	/**
	 * @return Email|SMS|null
	 */
	public function get_object() {
		return $this->object;
	}

	public function get_send_time() {
		return absint( $this->send_time );
	}

	public function get_scheduled_by_id() {
		return absint( $this->scheduled_by );
	}

	public function get_funnel_id() {
		return self::FUNNEL_ID;
	}

	public function get_status() {
		return $this->status;
	}

	public function get_date_scheduled() {
		return $this->date_scheduled;
	}

	/**
	 * Get the column row title for the broadcast.
	 *
	 * @return string
	 */
	public function get_title() {

		if ( ! $this->get_object() || ! $this->get_object()->exists() ) {
			return esc_html__( 'The associated object was deleted.', 'groundhogg' );
		}

		return esc_html( $this->get_object()->get_title() );
	}

	/**
	 * Calls the background task to schedule the broadcast
	 *
	 * @return bool|WP_Error
	 */
	public function maybe_schedule_in_background() {

		if ( ! $this->is_schedulable() ) {
			return false;
		}

		$added = Background_Tasks::add(
			new Schedule_Broadcast( $this->get_id() ),
			$this->get_meta( 'segment_type' ) === 'dynamic'
				? max( $this->get_send_time() - ( 10 * MINUTE_IN_SECONDS ), time() ) // start 10 minutes before actual send time
				: time()
		);

		if ( is_wp_error( $added ) ) {
			return $added;
		}

		$task_id = Background_Tasks::get_last_added_task_id();
		$this->update_meta( 'task_id', $task_id );

		return true;
	}

	/**
	 * If there is at least 1 pending event
	 *
	 * @return bool
	 */
	public function has_pending_events() {

		$query = new Table_Query( 'event_queue' );
		$query->setLimit( 1 )->where()->equals( 'step_id', $this->ID )
		      ->equals( 'funnel_id', self::FUNNEL_ID )
		      ->equals( 'event_type', Event::BROADCAST )
		      ->equals( 'status', Event::WAITING );

		return count( $query->get_results() ) > 0;
	}


	public function count_pending_events() {

		$query = new Table_Query( 'event_queue' );
		$query->setLimit( 1 )->where()->equals( 'step_id', $this->ID )
		      ->equals( 'funnel_id', self::FUNNEL_ID )
		      ->equals( 'event_type', Event::BROADCAST )
		      ->equals( 'status', Event::WAITING );

		return $query->count();
	}

	/**
	 * Cancel the broadcast
	 *
	 * @noinspection PhpPossiblePolymorphicInvocationInspection
	 */
	public function cancel() {

		// already cancelled
		if ( $this->is_cancelled() ) {
			return true;
		}

		// if there are no pending events for this broadcast that means it's already fully sent
		if ( $this->is_sent() ) {
			return false;
		}

		// Also cancel the associated background task
		if ( $task_id = $this->get_meta( 'task_id' ) ) {
			$task = new Background_Task( $task_id );
			if ( ! $task->is_done() ) {
				$task->cancel();
			}
		}

		$where = [
			'step_id'    => $this->get_id(),
			'funnel_id'  => Broadcast::FUNNEL_ID,
			'event_type' => Event::BROADCAST
		];

		// Cancel events in the event queue
		get_db( 'event_queue' )->mass_update(
			[
				'status' => Event::CANCELLED
			],
			$where
		);

		// Move them to the history table, only this broadcast's, not every cancelled event in the queue
		get_db( 'event_queue' )->move_events_to_history( array_merge( $where, [
			'status' => Event::CANCELLED,
		] ), 'AND' );

		// Set status to cancelled finally
		$this->update( [ 'status' => 'cancelled' ] );

		return true;
	}

	/**
	 * If the broadcast can be scheduled
	 *
	 * @return bool
	 */
	public function is_schedulable() {
		return ( $this->status_is( 'pending' )
		         || $this->status_is( 'sending' ) ) && ! $this->is_scheduled();
	}

	/**
	 * Whether to use the legacy schedule function, which will be the case if there is no last_id but events were previously scheduled
	 *
	 * @return bool
	 */
	public function use_legacy_schedule() {
		$num_scheduled = absint( $this->get_meta( 'num_scheduled' ) ) ?: 0;
		$last_id       = absint( $this->get_meta( 'last_id' ) ) ?: 0;

		return $num_scheduled > 0 && ! $last_id;
	}

	/**
	 * Run a batch query, watching for any part of it that could not be applied.
	 *
	 * A filter that can't be applied matches nothing, which in an exclusion means excluding
	 * nobody, so the broadcast could reach contacts it was never meant to. Usually caused by a
	 * saved segment that relies on a filter registered by an outdated or deactivated add-on.
	 *
	 * @param Contact_Query $c_query
	 *
	 * @return Contact[]|false false if any part of the query could not be applied
	 */
	protected function query_batch( Contact_Query $c_query ) {

		[ $contacts, $errors ] = self::track_query_errors( fn() => $c_query->query( null, true ) );

		return $errors ? false : $contacts;
	}

	/**
	 * Run a contact query, collecting any errors from filters or query vars that could not be applied.
	 *
	 * @param callable $callback runs the query
	 *
	 * @return array [ the callback's result, string[] error messages ]
	 */
	protected static function track_query_errors( callable $callback ): array {

		$errors = [];
		$track  = function ( $e ) use ( &$errors ) {
			$errors[] = $e->getMessage();
		};

		add_action( 'groundhogg/query/filter_error', $track );
		add_action( 'groundhogg/contact_query/error', $track );

		try {
			$result = $callback();
		} finally {
			remove_action( 'groundhogg/query/filter_error', $track );
			remove_action( 'groundhogg/contact_query/error', $track );
		}

		return [ $result, $errors ];
	}

	/**
	 * Cancel a broadcast whose query could not be applied. Whatever was scheduled in earlier
	 * batches is unreliable, so scrap the run rather than send a partial broadcast.
	 * cancel() also cancels any WAITING events and the background task.
	 *
	 * @return void
	 */
	protected function cancel_invalid_query() {
		$this->update_meta( 'schedule_error', 'invalid_query' );
		$this->delete_meta( 'schedule_lock' );
		$this->cancel();
	}

	/**
	 * Enqueue a batch of broadcast events
	 *
	 * @return bool|int
	 */
	public function enqueue_batch() {

		// might need to use the legacy function for any broadcasts that are being scheduled already
		if ( $this->use_legacy_schedule() ) {
			return $this->enqueue_batch_legacy();
		}

		$lock = absint( $this->get_meta( 'schedule_lock' ) );

		// This broadcast is already being scheduled
		if ( $lock > 1 && time() - $lock < MINUTE_IN_SECONDS ) {
			return 0;
		}

		// This broadcast has already been scheduled
		if ( ! $this->is_schedulable() ) {
			return false;
		}

		// Lock scheduling
		$this->update_meta( 'schedule_lock', time() );

		// timer
		$timer = new Micro_Time_Tracker();

		// keep track of the number of scheduled items in this batch
		$items         = 0;
		$query         = $this->get_query();
		// remove ordering from the query so as to not conflict with required ID ordering.
		unset( $query['order'] );
		unset( $query['orderby'] );
		unset( $query['limit'] );
		unset( $query['number'] );

		$in_lt         = (bool) $this->get_meta( 'send_in_local_time' );
		$send_now      = (bool) $this->get_meta( 'send_now' );
		$num_scheduled = absint( $this->get_meta( 'num_scheduled' ) ) ?: 0;
		$last_id       = absint( $this->get_meta( 'last_id' ) ) ?: 0;

		$c_query = new Contact_Query( $query );
		$c_query->setOrderby( [ 'ID', 'ASC' ] )
		        ->setGroupby( 'ID' )
		        ->setLimit( self::BATCH_LIMIT );

		if ( $last_id > 0 ) {
			$c_query->where()->greaterThan( 'ID', $last_id );
		}

		$contacts = $this->query_batch( $c_query );

		if ( $contacts === false ) {
			$this->cancel_invalid_query();

			return false;
		}

		// no more contacts to schedule
		if ( empty( $contacts ) ) {
			$this->update_meta( 'is_scheduled', true );

			// if the broadcast is still pending, we can update the status to scheduled
			// the scheduled status is now for display only, use the is_scheduled meta flag
			if ( $this->is_pending() ) {
				$this->update( [ 'status' => 'scheduled' ] );
			}

			$this->delete_meta( 'schedule_lock' );

			return true;
		}

		$batch_interval        = $this->get_meta( 'batch_interval' );
		$batch_interval_length = absint( $this->get_meta( 'batch_interval_length' ) );
		$batch_amount          = absint( $this->get_meta( 'batch_amount' ) ) ?: 100;
		$batch_delay           = absint( $this->get_meta( 'batch_delay' ) ) ?: 0;

		$inserts = [];

		foreach ( $contacts as $contact ) {

			$last_id = $contact->ID;
			$num_scheduled ++;
			$items ++;

			// if the number of scheduled items has reached the batch amount threshold
			if ( $batch_interval && $num_scheduled > 0 && $num_scheduled % $batch_amount === 0 ) {
				// increase the batch delay
				$batch_delay = strtotime( "+$batch_interval_length $batch_interval", $batch_delay );
			}

			// Can't be delivered at all
			if ( ! $contact->is_deliverable() ) {
				continue;
			}

			// No point in scheduling an email to a contact that is not marketable.
			if ( ! $this->is_transactional() && ! $contact->is_marketable() ) {
				continue;
			}

			$send_time = $this->get_send_time();

			// Send in the local time, maybe
			if ( $in_lt && ! $send_now ) {

				$local_time = $contact->get_local_time_in_utc_0( $send_time );

				// if not in the same TZ
				if ( $local_time !== $send_time ) {

					if ( $local_time < $send_time ) {
						$local_time += DAY_IN_SECONDS;
					}

					$send_time = $local_time;
				}
			}

			if ( $batch_interval && $batch_delay ) {
				$send_time += $batch_delay;
			}

			$args = [
				'time'       => $send_time,
				'contact_id' => $contact->get_id(),
				'funnel_id'  => Broadcast::FUNNEL_ID,
				'step_id'    => $this->get_id(),
				'event_type' => Event::BROADCAST,
				'status'     => Event::WAITING,
				'priority'   => 100,
			];

			if ( $this->is_email() ) {
				$args['email_id'] = $this->get_object_id();
			}

			$inserts[] = $args;
		}

		/**
		 * Allow modifying the batch inserts before we actually insert them
		 *
		 * @param  array  $inserts  list of events to insert
		 * @param  Broadcast  $broadcast  the current broadcast
		 */
		$inserts = apply_filters( 'groundhogg/broadcast/pre_insert_batch', $inserts, $this );

		// Every contact in this batch can be skipped (not deliverable or not marketable), in which case there is
		// nothing to insert. That's not a failure, so move past the batch rather than retrying it forever.
		if ( ! empty( $inserts ) ) {

			// add all batch inserts
			foreach ( $inserts as $insert ) {
				event_queue_db()->batch_insert( $insert );
			}

			$inserted = event_queue_db()->commit_batch_insert();

			// Failed to add the events, but there are contacts to enqueue
			if ( ! $inserted ) {
				// Reset the lock
				$this->delete_meta( 'schedule_lock' );

				return 0;
			}
		}

		$time_elapsed = $timer->time_elapsed();

		$this->update_meta( 'num_scheduled', $num_scheduled );
		// num_scheduled counts every contact the query returned, including those skipped above
		// for being undeliverable or not marketable. num_queued is what actually got an event.
		$this->update_meta( 'num_queued', $this->get_num_queued() + count( $inserts ) );
		$this->update_meta( 'batch_time_elapsed', number_format( $time_elapsed, 2 ) );
		$this->update_meta( 'batch_delay', $batch_delay );
		$this->update_meta( 'last_id', $last_id );

		// we're going to let the scheduler do an additional query that will return no contacts,
		// and that's how we'll know we're done scheduling.

		$this->delete_meta( 'schedule_lock' );

		return $items;

	}

	/**
	 * Schedules a batch of events!
	 *
	 * @return false|float false if failed, a number of percentage complete
	 */
	public function enqueue_batch_legacy() {

		$lock = absint( $this->get_meta( 'schedule_lock' ) );

		// This broadcast is already being scheduled
		if ( $lock > 1 && time() - $lock < MINUTE_IN_SECONDS ) {
			return 0;
		}

		// This broadcast has already been scheduled
		if ( ! $this->is_schedulable() ) {
			return false;
		}

		$timer = new Micro_Time_Tracker();
		$items = 0;

		// Lock scheduling
		$this->update_meta( 'schedule_lock', time() );

		$query               = $this->get_query();
		$in_lt               = (bool) $this->get_meta( 'send_in_local_time' );
		$send_now            = (bool) $this->get_meta( 'send_now' );
		$offset              = absint( $this->get_meta( 'num_scheduled' ) ) ?: 0;
		$limit               = self::BATCH_LIMIT;
		$query['number']     = $limit;
		$query['offset']     = $offset;
		$query['found_rows'] = true;

		$c_query = new Contact_Query( $query );
		$c_query->setOrderby( [ 'ID', 'ASC' ] )->setGroupby( 'ID' );
		$contacts = $this->query_batch( $c_query );

		if ( $contacts === false ) {
			$this->cancel_invalid_query();

			return false;
		}

		$total = $c_query->found_items;

		$batch_interval        = $this->get_meta( 'batch_interval' );
		$batch_interval_length = absint( $this->get_meta( 'batch_interval_length' ) );
		$batch_amount          = absint( $this->get_meta( 'batch_amount' ) ) ?: 100;
		$batch_delay           = absint( $this->get_meta( 'batch_delay' ) ) ?: 0;

		// No contacts to send to?
		if ( $total === 0 ) {
			return false;
		}

		$queued = 0;

		foreach ( $contacts as $contact ) {

			$offset ++;
			$items ++;

			// if the number of scheduled items has reached the batch amount threshold
			if ( $batch_interval && $offset > 0 && $offset % $batch_amount === 0 ) {
				// increase the batch delay
				$batch_delay = strtotime( "+$batch_interval_length $batch_interval", $batch_delay );
			}

			// Can't be delivered at all
			if ( ! $contact->is_deliverable() ) {
				continue;
			}

			// No point in scheduling an email to a contact that is not marketable.
			if ( ! $this->is_transactional() && ! $contact->is_marketable() ) {
				continue;
			}

			$local_time = $this->get_send_time();

			// Send in the local time, maybe
			if ( $in_lt && ! $send_now ) {

				$local_time = $contact->get_local_time_in_utc_0( $local_time );

				if ( $local_time < time() ) {
					$local_time += DAY_IN_SECONDS;
				}
			}

			if ( $batch_interval && $batch_delay ) {
				$local_time += $batch_delay;
			}

			$args = [
				'time'       => $local_time,
				'contact_id' => $contact->get_id(),
				'funnel_id'  => Broadcast::FUNNEL_ID,
				'step_id'    => $this->get_id(),
				'event_type' => Event::BROADCAST,
				'status'     => Event::WAITING,
				'priority'   => 100,
			];

			if ( $this->is_email() ) {
				$args['email_id'] = $this->get_object_id();
			}

			event_queue_db()->batch_insert( $args );
			$queued ++;
		}

		// A batch where every contact was skipped has nothing to insert. That's not a failure, so move past it.
		if ( $queued > 0 ) {

			$inserted = event_queue_db()->commit_batch_insert();

			// Failed to add the events, but there are contacts to send to
			if ( ! $inserted ) {
				// Reset the lock
				$this->delete_meta( 'schedule_lock' );

				return 0;
			}
		}

		$time_elapsed = $timer->time_elapsed();

		$this->update_meta( 'num_scheduled', $offset );
		$this->update_meta( 'total_contacts', $total );
		$this->update_meta( 'batch_time_elapsed', number_format( $time_elapsed, 2 ) );
		$this->update_meta( 'batch_delay', $batch_delay );

		// Finished scheduling
		if ( $offset >= $total ) {
			$this->update_meta( 'is_scheduled', true );

			// if the broadcast is still pending, we can update the status to scheduled
			// the scheduled status is now for display only, use the is_scheduled meta flag
			if ( $this->is_pending() ) {
				$this->update( [ 'status' => 'scheduled' ] );
			}
		}

		$this->delete_meta( 'schedule_lock' );

		return $items;

	}

	/**
	 * Add an action for status changes
	 *
	 * @param $data
	 *
	 * @return bool
	 */
	public function update( $data = [] ) {

		$prevStatus = $this->get_status();

		$result = parent::update( $data );

		$newStatus = $this->get_status();

		if ( $prevStatus !== $newStatus ) {

			/**
			 * When a broadcast's status changes
			 *
			 * @param $broadcast Broadcast
			 */
			do_action( "groundhogg/broadcast/$newStatus", $this );
		}

		return $result;
	}

	/**
	 * Updates the broadcast's status to sent if criteria are met
	 *
	 * @return bool
	 */
	public function maybe_set_status_to_sent() {

		// pull any changes that might have been made by other events
		$this->pull();

		// if the broadcast has not finished scheduling, no go.
		if ( ! $this->is_scheduled() ) {
			return false;
		}

		// We're not done sending events yet
		if ( $this->has_pending_events() ) {
			return false;
		}

		// We have to at least sent a few emails, right?
		if ( ! $this->status_is( 'sending' ) ) {
			return false;
		}

		$this->update( [ 'status' => 'sent' ] );

		return true;
	}

	/**
	 * Transition broadcasts from sending to sent
	 *
	 * @throws DB\Query\FilterException
	 * @return void
	 */
	public static function transition_from_sending_to_sent() {

		$sending = db()->broadcasts->query( [
			'status' => 'sending'
		] );

		if ( empty( $sending ) ) {
			return;
		}

		foreach ( $sending as $broadcast ) {
			$broadcast = new Broadcast( $broadcast );
			$broadcast->maybe_set_status_to_sent();
		}
	}

	/**
	 * Send the associated object to the given contact
	 *
	 * @param $contact Contact
	 * @param $event   Event
	 *
	 * @return bool|WP_Error whether the email sent or not.
	 */
	public function run( $contact, $event = null ) {

		/**
		 * Fires before the broadcast is sent
		 *
		 * @param Broadcast $broadcast
		 * @param Contact   $contact
		 * @param Event     $event
		 */
		do_action( "groundhogg/broadcast/{$this->get_broadcast_type()}/before", $this, $contact, $event );
		do_action( "groundhogg/broadcast/before", $this, $contact, $event );

		/**
		 * Filter the object to send...
		 *
		 * @param Email|SMS $object
		 * @param Broadcast $broadcast
		 */
		$object = apply_filters( "groundhogg/broadcast/{$this->get_broadcast_type()}/object", $this->get_object(), $this, $contact, $event );

		if ( ! $object || ! $object->exists() ) {
			return new WP_Error( 'object_error', 'Could not find email or SMS to send.' );
		}

		$result = $object->send( $contact, $event );

		/**
		 * Fires after the broadcast is sent
		 *
		 * @param Broadcast $broadcast
		 * @param Contact   $contact
		 * @param Event     $event
		 */
		do_action( "groundhogg/broadcast/{$this->get_broadcast_type()}/after", $this, $contact, $event );
		do_action( "groundhogg/broadcast/after", $this, $contact, $event );

		// Set the status to sending while we're sending the broadcast
		// Regardless of the previous status
		if ( ! $this->status_is( 'sending' ) ) {

			// directly from pending
			if ( $this->is_pending() ) {
				// set the status to schedule first to run any hooks temporarily
				$this->update( [ 'status' => 'scheduled' ] );
			}

			// immediately then set it to sending
			$this->update( [ 'status' => 'sending' ] );

			// it might have been sent before, if failed events are retried
			$this->clear_cached_report_data();
		}

		if ( ! self::$sent_hook_set ) {
			add_action( 'groundhogg/queue/processed_events', [ __CLASS__, 'transition_from_sending_to_sent' ] );
			self::$sent_hook_set = true;
		}

		return $result;
	}

	/**
	 * Just return true for now cuz I'm lazy...
	 *
	 * @return bool
	 */
	public function can_run() {
		return true;
	}

	protected $report_data = [];

	/**
	 * Change this when the numbers are counted in another way, so cached ones are counted again.
	 *
	 * 2: sent doesn't include failed, skipped and cancelled events
	 */
	const REPORT_VERSION = 2;

	use Broadcast_Stats;

	/**
	 * Whether any of the broadcast's events are still in the queue. They only count once they're in the history.
	 *
	 * Paused events can stay there forever. When they do run the cached report is cleared, see run().
	 *
	 * @return bool
	 */
	protected function has_events_in_queue() {
		return get_db( 'event_queue' )->count( [
			'step_id'    => $this->get_id(),
			'funnel_id'  => self::FUNNEL_ID,
			'event_type' => Event::BROADCAST,
			'status'     => [ Event::WAITING, Event::IN_PROGRESS, Event::COMPLETE, Event::FAILED, Event::SKIPPED, Event::CANCELLED ],
		] ) > 0;
	}

	/**
	 * The broadcasts that events in the history belong to
	 *
	 * @param array $query which events, see Table_Query::set_query_params()
	 *
	 * @return int[]
	 */
	public static function get_ids_by_events( array $query ) {

		$events = new Table_Query( 'events' );
		$events->set_query_params( $query );
		$events->where()->equals( 'event_type', Event::BROADCAST );
		$events->setSelect( 'step_id' )->setGroupby( 'step_id' )->setOrderby( 'step_id' );

		return wp_parse_id_list( wp_list_pluck( $events->get_results(), 'step_id' ) );
	}

	/**
	 * Count the failed events of broadcasts again, after some were purged or are retried.
	 *
	 * The rest of a cached report stays, because it can't be counted again if old events were deleted.
	 *
	 * @param int[] $broadcast_ids
	 *
	 * @return void
	 */
	public static function refresh_failed_counts( array $broadcast_ids ) {

		foreach ( $broadcast_ids as $broadcast_id ) {

			$broadcast = new Broadcast( $broadcast_id );
			$cached    = $broadcast->exists() ? $broadcast->get_meta( 'cached_report_data' ) : false;

			// Reports of older versions don't have the number of failed events
			if ( ! is_array( $cached ) || ! isset( $cached['failed'] ) ) {
				continue;
			}

			$cached['failed'] = $broadcast->get_broadcast_stats()['failed'];

			$broadcast->update_meta( 'cached_report_data', $cached );
		}
	}

	/**
	 * Whether there's any history left of the broadcast, old events can be deleted
	 *
	 * @return bool
	 */
	protected function has_event_history() {
		return get_db( 'events' )->count( [
			'step_id'    => $this->get_id(),
			'funnel_id'  => self::FUNNEL_ID,
			'event_type' => Event::BROADCAST,
		] ) > 0;
	}

	/**
	 * @return array
	 */
	public function get_report_data( $unused = 0 ) {

		// let's maybe cache the report date
		if ( ! empty( $this->report_data ) ) {
			return $this->report_data;
		}

		$cached_report_data = $this->get_meta( 'cached_report_data' );
		if ( ! empty( $cached_report_data ) && is_array( $cached_report_data ) ) {

			$version = absint( get_array_var( $cached_report_data, 'version' ) );
			unset( $cached_report_data['version'] );

			// Count again if it's from an older version, unless the events are gone and it's all that's left
			if ( $version === self::REPORT_VERSION || ( get_array_var( $cached_report_data, 'sent' ) && ! $this->has_event_history() ) ) {
				$this->report_data = array_merge( [ 'failed' => 0 ], $cached_report_data );

				// Save it in the current format, so the history isn't looked at again next time
				if ( $version !== self::REPORT_VERSION ) {
					$this->update_meta( 'cached_report_data', array_merge( $this->report_data, [ 'version' => self::REPORT_VERSION ] ) );
				}

				return $this->report_data;
			}
		}

		$data = [];

		$data['waiting'] = get_db( 'event_queue' )->count( [
			'step_id'    => $this->get_id(),
			'event_type' => Event::BROADCAST,
			'status'     => Event::WAITING,
		] );

		$data['id'] = $this->get_id();

		if ( $this->is_sent() || $this->status_is( 'sending' ) ) {

			$stats_data = $this->get_broadcast_stats();
			$data       = array_merge( $data, $stats_data );
		}

		// Only cache the final results, otherwise a partial count could stay
		if ( $this->is_sent() && ! $this->has_events_in_queue() ) {
			$this->update_meta( 'cached_report_data', array_merge( $data, [ 'version' => self::REPORT_VERSION ] ) );
		}

		$this->report_data = $data;

		return $data;
	}

	/**
	 * Where to see the events that failed, why, and retry them
	 *
	 * @return string
	 */
	public function get_failed_events_url() {
		return admin_page_url( 'gh_events', [
			'status'     => Event::FAILED,
			'event_type' => Event::BROADCAST,
			'funnel_id'  => self::FUNNEL_ID,
			'step_id'    => $this->get_id(),
		] );
	}

	public function clear_cached_report_data() {
		return $this->delete_meta( 'cached_report_data' );
	}

	/**
	 * @return array
	 */
	public function get_as_array() {

		$date = new DateTimeHelper( $this->get_send_time() );

		return array_merge( parent::get_as_array(), [
			'object'           => $this->get_object(),
			'date_sent_pretty' => $date->wpDateTimeFormat(),
			'title' => $this->get_title(),
		] );
	}

	const BATCH_LIMIT = 500;

	/**
	 * The number of send events that have actually been queued so far. Can be lower than the number of
	 * contacts the query matches, because contacts that can't be delivered to are skipped.
	 *
	 * @return int
	 */
	public function get_num_queued() {
		return absint( $this->get_meta( 'num_queued' ) );
	}

	/**
	 * Get the number of items remaining that require scheduling
	 *
	 * @return array|false|mixed
	 */
	public function get_items_remaining() {
		$total = $this->get_meta( 'total_contacts' );

		// fallback for total contacts
		if ( ! $total ) {
			$total = get_db()->contacts->count( $this->get_query() );
			$this->update_meta( 'total_contacts', $total );
		}

		$scheduled = $this->get_meta( 'num_scheduled' );

		if ( ! $total || ! $scheduled ) {
			return false;
		}

		return $total - $scheduled;
	}

	/**
	 * The estimated time to completed scheduling all the events in seconds
	 *
	 * @return false|float time in seconds
	 */
	public function get_estimated_scheduling_time_remaining() {

		$remaining    = $this->get_items_remaining();
		$time_elapsed = $this->get_meta( 'batch_time_elapsed' );

		if ( ! $remaining || ! $time_elapsed ) {
			return false;
		}

		return ceil( ( $remaining / self::BATCH_LIMIT ) * $time_elapsed );
	}

	/**
	 * A percentage value of the
	 *
	 * @return float|int
	 */
	public function get_percent_scheduled() {

		$offset = absint( $this->get_meta( 'num_scheduled' ) );
		$total  = absint( $this->get_meta( 'total_contacts' ) );

		return percentage( $total, $offset );
	}

	protected function sanitize_columns( $data = [] ) {
		return array_apply_callbacks( $data, [
			'object_id'      => fn( $val ) => absint( $val ),
			'object_type'    => fn( $val ) => one_of( $val, [ 'email', 'sms' ] ),
			'scheduled_by'   => fn( $val ) => absint( $val ),
			'send_time'      => fn( $val ) => ( new DateTimeHelper( $val ) )->getTimestamp(),
			'query'          => fn( $val ) => sanitize_payload( $val ) ?: [],
			'status'         => fn( $val ) => one_of( $val, [ 'pending', 'scheduled', 'sending', 'sent', 'cancelled' ] ),
			'date_scheduled' => fn( $val ) => ( new DateTimeHelper( $val ) )->ymdhis(),
		] );
	}

	protected function sanitize_meta( $key, $value ) {

		// getting deleted
		if ( empty( $value ) ) {
			return $value;
		}

		switch ( $key ) {
			case 'is_transactional':
			case 'send_now':
			case 'is_scheduled':
			case 'use_optimized_send_time':
				return (bool) $value;
			case 'num_scheduled':
			case 'num_queued':
			case 'total_contacts':
			case 'batch_interval_length':
			case 'batch_amount':
			case 'batch_delay':
			case 'schedule_lock':
			case 'last_id':
			case 'task_id':
				return absint( $value );
			case 'segment_type':
				return one_of( $value, [ 'fixed', 'dynamic' ] );
			case 'batch_interval':
				return one_of( $value, [ 'minutes', 'hours', 'days' ] );
			default:
				return $value;
		}
	}


	/**
	 * Checks if the current broadcast is being used by a schedule
	 *
	 * @return bool
	 */
	public function in_use_by_schedule() {
		return db()->broadcasts->exists( [ 'object_id' => $this->get_id(), 'status' => 'active', 'object_type' => 'recurring_broadcast' ] );
	}

	/**
	 * If the broadcast is being used by a schedule, prevent deletion to avoid the schedule failing in the future.
	 *
	 * @return bool
	 */
	public function delete() {

		// prevent deleting the broadcast if in use by an active schedule
		if ( $this->in_use_by_schedule() ) {
			return false;
		}

		return parent::delete();
	}

	protected static $use_jumpstart = true;

	/**
	 * Static function to schedule a broadcast programmatically
	 *
	 * @throws DraftException
	 * @throws NoContactsException
	 * @throws SchedulingException
	 * @throws DateMalformedStringException|DateException
	 *
	 * @param  array  $args
	 *
	 * @return Broadcast the scheduled broadcast
	 */
	public static function schedule( array $args ) {

		$args = wp_parse_args( $args, [
			'object_id'                     => 0,
			'object_type'                   => 'email',
			'date'                          => wp_date( 'Y-m-d', strtotime( 'tomorrow' ) ),
			'time'                          => '9:00:00',
			'dates'                         => [], // provide an array of dates [[ date, time], [date, time], ...]
			'segment_type'                  => 'fixed',
			'send_now'                      => false,
			'send_in_local_time'            => false,
			'batching'                      => false,
			'batch_interval'                => 'minutes',
			'batch_interval_length'         => 10,
			'batch_amount'                  => 100,
			'campaigns'                     => [],
			'query'                         => [],
			'is_recurring'                  => false,
			'repeats_every_amount'          => 1,
			'repeats_every_interval'        => 'days',
			'repeats_dow'                   => [],
			'repeats_dow_occurrence'        => [],
			'repeats_month_occurrence_type' => 'm',
			'repeats_dom'                   => [],
			'repeats_until'                 => 'never',
			'repeats_until_date'            => wp_date( 'Y-m-d', strtotime( 'tomorrow' ) ),
			'repeats_until_occurrences'     => 7,
			'use_optimized_send_time'       => false,
		] );

		// if an array of dates was provided
		if ( is_array( $args['dates'] ) && count( $args['dates'] ) > 0 ) {

			$dates = $args['dates'];

			// normalize dates
			foreach ( $dates as &$date ) {

				if ( is_string( $date ) ) {
					continue;
				} else if ( is_a( $date, DateTimeInterface::class ) ) {
					$date = $date->format( 'Y-m-d H:i:s' );
				} else if ( is_array( $date ) && count( $date ) === 2 ) {
					$date = "$date[0] $date[1]"; // condense into "Y-m-d H:i:s"
				}
			}

			// sort the dates by date & time in ascending order
			usort( $dates, function ( $a, $b ) {
				return strtotime( $a ) <=> strtotime( $b );
			} );

			$scheduled = [];
			$last_index = count( $dates ) - 1;

			unset( $date ); // clear date variable reference

			foreach ( $dates as $i => $date ) {

				$copy = $args;

				// set date & time
				$copy['date'] = $date; // date & time combined
				$copy['time'] = null;

				// don't resen dates
				unset( $copy['dates'] );

				// force non-recurring unless this is the last date, as the recurring schedule will take over after the last date
				if ( $i !== $last_index ){
					$copy['is_recurring'] = false;
				}

				$scheduled[] = self::schedule( $copy );

				// disable jumpstart after the first broadcast is scheduled
				self::$use_jumpstart = false;
			}

			return $scheduled[0]; // next scheduled broadcast
		}

		$meta = [];

		$object_id   = $args['object_id'] ?: 0;
		$object_type = one_of( $args['object_type'], [ 'email', 'sms' ] );

		$object = create_object_from_type( $object_id, $object_type );

		if ( $object_type === 'email' ) {

			$email = new Email( $object_id );

			if ( $email->is_draft() ) {
				throw new DraftException( 'Cannot schedule a draft email' );
			}

			// a variation goes out through its email, to the contacts it's for, never to a whole list on its own
			if ( $email->is_variation() ) {
				/* translators: %d: the ID of the email the version belongs to */
				throw new SchedulingException( esc_html( sprintf( __( 'This email is a version of email #%d. Broadcast that email instead, and each contact gets the version for them.', 'groundhogg' ), absint( $email->get_parent_id() ) ) ) );
			}
		}

		if ( $args['time'] !== null ){
			$date = new DateTimeHelper( $args['date'] . ' ' . $args['time'] );
		} else {
			$date = new DateTimeHelper( $args['date'] );
		}

		$segment_type = one_of( $args['segment_type'], [ 'fixed', 'dynamic', 'static' ] );
		// map 'static' to 'fixed'
		if ( $segment_type === 'static' ) {
			$segment_type = 'fixed';
		}

		/* convert to UTC */
		if ( $args['send_now'] ) {
			$meta['send_now'] = true;

			$args['is_recurring'] = false; // not allowed
			$args['use_optimized_send_time'] = false; // not allowed

			$date->setTimestamp( time() + 10 );

			// when using Send Now the segment type is fixed anyway
			$segment_type = 'fixed';
		}

		if ( $date->getTimestamp() < time() ) {
			throw new DateException( 'Cannot schedule a broadcast in the past' );
		}

		$meta['segment_type'] = $segment_type;

		// Save batching meta
		if ( $args['batching'] ) {
			$meta['batch_interval']        = one_of( $args['batch_interval'], [ 'minutes', 'hours', 'days' ] );
			$meta['batch_interval_length'] = $args['batch_interval_length'];
			$meta['batch_amount']          = $args['batch_amount'];
			$meta['batch_delay'] = 0; // initialize batch offset at 0
		}

		if ( $args['use_optimized_send_time'] ) {
			$meta['use_optimized_send_time'] = true;
		}

		$query = $args['query'];
		unset( $query['order'] );
		unset( $query['orderby'] );
		unset( $query['limit'] );
		unset( $query['number'] );

		$is_transactional         = method_exists( $object, 'is_transactional' ) ? $object->is_transactional() : false;
		$meta['is_transactional'] = $is_transactional;

		if ( ! $is_transactional ) {
			$query['marketable'] = true;
		}

		[ $num_contacts, $query_errors ] = self::track_query_errors( fn() => db()->contacts->count( $query ) );

		// Rather than send to the wrong audience, refuse to schedule if any part of the query can't be applied
		if ( ! empty( $query_errors ) ) {
			throw new SchedulingException( sprintf( 'Some of the filters could not be applied: %s', implode( '; ', array_unique( $query_errors ) ) ) );
		}

		if ( $num_contacts === 0 ) {
			throw new NoContactsException( 'No contacts match the given filters.' );
		}

		$meta['total_contacts'] = $num_contacts;

		$broadcast = new Broadcast();

		$broadcast->create( [
			'object_id'    => $object_id,
			'object_type'  => $object_type,
			'send_time'    => $date->getTimestamp(),
			'scheduled_by' => get_current_user_id(),
			'status'       => 'pending',
			'query'        => $query,
		] );

		if ( $args['send_in_local_time'] ) {
			$meta['send_in_local_time'] = true;
		}

		$broadcast->update_meta( $meta );

		$campaigns = wp_parse_id_list( $args['campaigns'] );

		foreach ( $campaigns as $campaign ) {
			$broadcast->create_relationship( new Campaign( $campaign ) );
		}

		// create the schedule if recurring
		if ( $args['is_recurring'] ) {

			$recurring_schedule = new Recurring_Broadcast();
			$recurring_schedule->create( [
				'object_id'    => $broadcast->get_id(), // set to the initially scheduled broadcast
				'status'       => 'active',
				'send_time'    => $date->getTimestamp(),
				'scheduled_by' => get_current_user_id(),
			] );

			$schedule_keys = [
				'repeats_every_amount',
				'repeats_every_interval',
				'repeats_dow',
				'repeats_dow_occurrence',
				'repeats_month_occurrence_type',
				'repeats_dom',
				'repeats_until',
				'repeats_until_date',
				'repeats_until_occurrences',
			];

			foreach ( $schedule_keys as $key ) {
				// sanitization occurs within the class itself, see Recurring_Broadcast::sanitize_meta()
				$recurring_schedule->update_meta( $key, $args[ $key ] );
			}

			$broadcast->update( [
				'schedule_id' => $recurring_schedule->get_id(),
			] );

			$recurring_schedule->start();
		}

		/**
		 * Fires after the broadcast is added to the DB but before the user is redirected to the scheduler
		 *
		 * @param  int  $broadcast_id  the ID of the broadcast
		 * @param  array  $meta  the config object which is passed to the scheduler
		 * @param  Broadcast  $broadcast  the broadcast object
		 */
		do_action( 'groundhogg/admin/broadcast/scheduled', $broadcast->get_id(), $meta, $broadcast );

		// We can jumpstart the process if the segment is fixed
		if ( $segment_type === 'fixed' && self::$use_jumpstart ) {

			// Sets up the initial state for the scheduler
			$items_scheduled = $broadcast->enqueue_batch();

			// Something is wrong scheduling the broadcast
			if ( ! $items_scheduled ) {

				$broadcast->cancel();
				$broadcast->delete();

				throw new SchedulingException( 'Unable to schedule events' );
			}

			$tracker = new Micro_Time_Tracker();

			// schedule 5 seconds worth. Should cover most small broadcasts
			while ( $broadcast->is_pending() && $tracker->time_elapsed() < 5 ) {
				$broadcast->enqueue_batch();
			}

			// Every matching contact was skipped when scheduling, so nobody would get it. The count above can
			// include them because it can't know about plugins that filter groundhogg/contact/is_marketable.
			if ( $broadcast->is_scheduled() && $broadcast->get_num_queued() === 0 ) {

				$broadcast->cancel();
				$broadcast->delete();

				/* translators: %s: number of contacts */
				throw new NoContactsException( sprintf( __( 'None of the %s matching contacts can receive this broadcast. They are undeliverable, or another plugin or custom code marked them as unmarketable.', 'groundhogg' ), number_format_i18n( $num_contacts ) ) );
			}
		}

		// If the broadcast is still pending, create a background task
		$broadcast->maybe_schedule_in_background();

		return $broadcast;
	}
}
