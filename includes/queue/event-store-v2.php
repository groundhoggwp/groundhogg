<?php

namespace Groundhogg\Queue;

use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Event;
use Groundhogg\Event_Queue_Item;
use function Groundhogg\array_map_to_class;
use function Groundhogg\event_queue_db;
use function Groundhogg\generate_claim;

/**
 * Created by PhpStorm.
 * User: Adrian
 * Date: 2019-06-04
 * Time: 8:12 AM
 */
class Event_Store_V2 {

	/**
	 * How many times to try claiming events when other queries are in the way
	 */
	const CLAIM_ATTEMPTS = 3;

	/**
	 * MySQL errors that can go away by trying again: deadlock, lock wait timeout, and a row that changed since it was read
	 */
	const RETRY_ERRORS = [ 1213, 1205, 1020 ];

	protected $claim;

	/**
	 * @return \Groundhogg\DB\Event_Queue
	 */
	public function db() {
		return event_queue_db();
	}

	/**
	 * Get raw events by claim
	 *
	 * @return Event_Queue_Item[]
	 */
	public function get_events_by_claim() {

		$events = $this->db()->query( [
			'select'  => [
				'ID',
				'time',
				'micro_time',
				'time_scheduled',
				'funnel_id',
				'step_id',
				'email_id',
				'contact_id',
				'event_type',
				'status',
				'claim',
				'args'
			],
			'claim'   => $this->claim,
			'orderby' => 'ID',
			'order'   => 'asc'
		] );

		return array_map_to_class( $events, Event_Queue_Item::class );
	}

	/**
	 * @param $count
	 *
	 * @return Event_Queue_Item[]
	 */
	public function get_events( $count = 100 ) {

		$this->generate_claim_id();

		$claimed = $this->claim_events( $count );

		// Claim did not claim any events, so no point in doing the select
		if ( $claimed === false || $claimed === 0 ) {
			return [];
		}

		$events = $this->get_events_by_claim();

		// They're claimed but couldn't be loaded, let another run have them
		if ( empty( $events ) ) {
			$this->release_events();
		}

		return $events;
	}

	/**
	 * Generate a claim ID.
	 *
	 * @return string
	 */
	public function generate_claim_id() {
		$this->claim = generate_claim();

		return $this->claim;
	}

	/**
	 * Update the claim in the events queue
	 *
	 * @param $count int
	 *
	 * @return bool|int
	 */
	public function claim_events( $count ) {

		$query = new Table_Query( 'event_queue' );
		$query->setLimit( $count )->setOrderby( [ 'priority', 'ASC' ], [ 'ID', 'ASC' ] )->where()
		      ->equals( 'status', Event::WAITING )
		      ->lessThanEqualTo( 'time', time() )
		      ->empty( 'claim' );

		do_action_ref_array( 'groundhogg/queue/event_store/claim_events', [
			&$query
		] );

		for ( $attempt = 1; $attempt <= self::CLAIM_ATTEMPTS; $attempt ++ ) {

			$result = $query->update( [
				'claim'        => $this->claim,
				'time_claimed' => time()
			] );

			// Other errors, like a full disk, won't go away by trying again
			if ( $result !== false || ! $this->can_retry() ) {
				break;
			}
		}

		// It failed or no rows were affected
		if ( ! $result ) {
			return false;
		}

		return $result;
	}

	/**
	 * Whether the query that just failed might work if it's tried again
	 *
	 * @return bool
	 */
	protected function can_retry() {
		global $wpdb;

		if ( $wpdb->dbh instanceof \mysqli ) {
			return in_array( mysqli_errno( $wpdb->dbh ), self::RETRY_ERRORS, true );
		}

		return (bool) preg_match( '/deadlock|lock wait timeout/i', $wpdb->last_error );
	}

	/**
	 * Release the events that have our claim, whether they ran or not.
	 *
	 * Events that are still in progress keep it, because their result couldn't be saved. The claim says when they started,
	 * see Event_Queue::resolve_interrupted_events()
	 *
	 * @return bool|int false if the query failed
	 */
	public function release_events() {

		$query = new Table_Query( 'event_queue' );
		$query->where()
		      ->equals( 'claim', $this->claim )
		      ->notEquals( 'status', Event::IN_PROGRESS );

		return $query->update( [
			'claim'        => '',
			'time_claimed' => 0
		] );
	}


}
