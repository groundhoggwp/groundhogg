<?php

namespace Groundhogg\Reporting\New_Reports\Traits;

use Groundhogg\Broadcast;
use Groundhogg\Classes\Activity;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Event;
use function Groundhogg\find_object;
use function Groundhogg\get_array_var;
use function Groundhogg\get_db;
use function Groundhogg\html;

trait Broadcast_Stats {

	public function get_broadcast_stats() {

		if ( is_a( $this, Broadcast::class ) ) {
			$broadcast = $this;
		} else {
			$broadcast = $this->get_broadcast();
		}

		if ( ! $broadcast ) {
			return [
				'sent'         => 0,
				'failed'       => 0,
				'opened'       => 0,
				'clicked'      => 0,
				'unsubscribed' => 0
			];
		}

		// A broadcast sends to a contact once, so count contacts, not events. Like opens and clicks, and an event that
		// ended up in the history table twice can't make the sent count too high.
		$eventQuery = new Table_Query( 'events' );
		$eventQuery->add_safe_column( 'COUNT(DISTINCT(contact_id))' );
		$eventQuery->setSelect( 'status', [ 'COUNT(DISTINCT(contact_id))', 'total' ] )
		           ->setGroupby( 'status' )
		           ->where()
		           ->equals( 'event_type', Event::BROADCAST )
		           ->equals( 'funnel_id', Broadcast::FUNNEL_ID )
		           ->equals( 'step_id', $broadcast->get_id() )
		           ->in( 'status', [ Event::COMPLETE, Event::FAILED ] );

		$events = $eventQuery->get_results();
		$sent   = absint( get_array_var( find_object( $events, [ 'status' => Event::COMPLETE ] ), 'total', 0 ) );
		$failed = absint( get_array_var( find_object( $events, [ 'status' => Event::FAILED ] ), 'total', 0 ) );
		$opens  = 0;

		$activityQuery = new Table_Query( 'activity' );
		$activityQuery->setGroupby( 'activity_type' );

		$activityQuery->add_safe_column('COUNT(DISTINCT(contact_id))');

		if ( $broadcast->is_sms() ) {
			$activityQuery->setSelect( 'activity_type', [ 'COUNT(DISTINCT(contact_id))', 'total' ] )
			              ->where()
			              ->in( 'activity_type', [ Activity::SMS_CLICKED, Activity::UNSUBSCRIBED ] )
			              ->equals( 'funnel_id', Broadcast::FUNNEL_ID )
			              ->equals( 'step_id', $broadcast->get_id() );

			$results = $activityQuery->get_results();
			$clicked = get_array_var( find_object( $results, [ 'activity_type' => Activity::SMS_CLICKED ] ), 'total', 0 );
		} else {
			$activityQuery->setSelect( 'activity_type', [ 'COUNT(DISTINCT(contact_id))', 'total' ] )
			              ->where()
			              ->in( 'activity_type', [ Activity::EMAIL_OPENED, Activity::EMAIL_CLICKED, Activity::UNSUBSCRIBED ] )
			              ->equals( 'funnel_id', Broadcast::FUNNEL_ID )
			              ->equals( 'step_id', $broadcast->get_id() );

			$results = $activityQuery->get_results();

			$opens   = get_array_var( find_object( $results, [ 'activity_type' => Activity::EMAIL_OPENED ] ), 'total', 0 );
			$clicked = get_array_var( find_object( $results, [ 'activity_type' => Activity::EMAIL_CLICKED ] ), 'total', 0 );

		}

		$unsubscribed = get_array_var( find_object( $results, [ 'activity_type' => Activity::UNSUBSCRIBED ] ), 'total', 0 );

		return [
			'sent'         => $sent,
			'failed'       => $failed,
			'opened'       => $opens,
			'clicked'      => $clicked,
			'unsubscribed' => $unsubscribed
		];
	}

	protected $broadcast;

	/**
	 * @return bool|Broadcast
	 */
	public function get_broadcast() {

		if ( $this->broadcast ) {
			return $this->broadcast;
		}

		if ( $this->get_broadcast_id() ) {
			$this->broadcast = new Broadcast( $this->get_broadcast_id() );

			return $this->broadcast;
		}

		$all_broadcasts = get_db( 'broadcasts' )->query( [
			'status'  => 'sent',
			'orderby' => 'send_time',
			'order'   => 'desc',
			'limit'   => 1
		] );

		if ( empty( $all_broadcasts ) ) {
			return false;
		}

		$last_broadcast  = array_shift( $all_broadcasts );
		$this->broadcast = new Broadcast( $last_broadcast );

		return $this->broadcast;
	}

	/**
	 * Text to display if no data is available...
	 */
	protected function no_data_notice() {
		return html()->e( 'div', [ 'class' => 'notice notice-warning' ], [
			html()->e( 'p', [], esc_html__( 'Send a broadcast first.', 'groundhogg' ) )
		] );
	}
}
