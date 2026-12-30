<?php

namespace Groundhogg\DB;

use Groundhogg\DB\Traits\Event_Log;
use Groundhogg\DB\Traits\Event_Log_Filters;
use Groundhogg\Event;
use Groundhogg\Event_Queue_Item;
use function Groundhogg\get_db;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Events DB
 *
 * Store automation events
 *
 * @since       File available since Release 0.1
 * @subpackage  includes/DB
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Includes
 */
class Event_Queue extends DB {

	use Event_Log;
	use Event_Log_Filters;

	public function __construct() {
		parent::__construct();
		wp_cache_add_non_persistent_groups( $this->get_cache_group() );
	}

	/**
	 * Get the DB suffix
	 *
	 * @return string
	 */
	public function get_db_suffix() {
		return 'gh_event_queue';
	}

	/**
	 * Get the DB primary key
	 *
	 * @return string
	 */
	public function get_primary_key() {
		return 'ID';
	}

	/**
	 * Get the DB version
	 *
	 * @return mixed
	 */
	public function get_db_version() {
		return '2.1';
	}

	/**
	 * Get the object type we're inserting/updateing/deleting.
	 *
	 * @return string
	 */
	public function get_object_type() {
		return 'event_queue_item';
	}

	/**
	 * The date key for before/after queries
	 *
	 * @return string
	 */
	public function get_date_key() {
		return 'time';
	}

	public function create_object( $object ) {
		return new Event_Queue_Item( $object );
	}

	public function count_unprocessed() {
		return $this->count( [
			'where' => [
				'relationship' => 'AND',
				// Event should have processed over a minute ago
				[ 'time', '<', time() - MINUTE_IN_SECONDS ],
				// Event is still waiting or in progress
				[ 'status', 'IN', [ Event::WAITING, Event::IN_PROGRESS ] ],
			]
		] );
	}

	/**
	 * How many bytes fit in error_code and error_message, which are tinytext
	 */
	const MAX_ERROR_BYTES = 255;

	/**
	 * A claim is given up on after this long, in seconds. Events that didn't start yet can go to another process.
	 */
	const STALE_CLAIM_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * An event that is still in progress this long after it was claimed was interrupted, in seconds.
	 */
	const INTERRUPTED_AFTER = 30 * MINUTE_IN_SECONDS;

	/**
	 * Flow steps that can safely run again when they were interrupted, because running them twice does the same as once.
	 * Everything else, like emails, SMS and webhooks, might reach someone twice.
	 */
	const RERUN_STEP_TYPES = [
		// timers
		'delay_timer',
		'date_timer',
		'advanced_timer',
		'field_timer',
		// tags
		'apply_tag',
		'remove_tag',
		// logic
		'if_else',
		'evergreen_sequence',
		'logic_jump',
		'logic_loop',
		'logic_skip',
		'logic_stop',
		'split_path',
		'split_test',
		'timer_skip',
		'weighted_distribution',
	];

	/**
	 * IDs of the events this process started, by table because every site in a network has its own
	 *
	 * @var array<string, array<int, true>>
	 */
	protected $started = [];

	/**
	 * Cut a string so it fits in one of the error columns, without cutting a character in half.
	 * Saving is refused altogether when it's too long.
	 *
	 * @param mixed $text
	 *
	 * @return string
	 */
	protected function fit_error( $text ): string {

		$text = (string) $text;

		if ( strlen( $text ) <= self::MAX_ERROR_BYTES ) {
			return $text;
		}

		$text = substr( $text, 0, self::MAX_ERROR_BYTES );

		// drop a character that lost its last bytes
		return preg_replace( '/(?:[\xC0-\xDF]|[\xE0-\xEF][\x80-\xBF]{0,1}|[\xF0-\xF7][\x80-\xBF]{0,2})\z/', '', $text );
	}

	/**
	 * Save changes to an event with a plain query.
	 *
	 * $wpdb->update() looks up the table's columns first, which needs a temp file on the database server. When its temp
	 * disk is full that fails and nothing is saved, while queries that claim events still work. That's how the same
	 * events can run over and over.
	 *
	 * @param int   $id
	 * @param array $data  column => value
	 * @param array $where column => value the event must still have
	 *
	 * @return int|false the number of rows changed, false if the query failed
	 */
	protected function save_event( int $id, array $data, array $where = [] ) {

		global $wpdb;

		$formats = $this->get_columns();
		$set     = [];
		$match   = [ $wpdb->prepare( 'ID = %d', $id ) ];

		foreach ( [ 'error_code', 'error_message' ] as $column ) {
			if ( isset( $data[ $column ] ) ) {
				$data[ $column ] = $this->fit_error( $data[ $column ] );
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- names and formats of our own columns

		foreach ( array_intersect_key( $data, $formats ) as $column => $value ) {
			$set[] = $wpdb->prepare( "`$column` = {$formats[$column]}", $value );
		}

		foreach ( array_intersect_key( $where, $formats ) as $column => $value ) {
			$match[] = $wpdb->prepare( "`$column` = {$formats[$column]}", $value );
		}

		$result = $wpdb->query( "UPDATE {$this->table_name} SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $match ) );

		// phpcs:enable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		return $result === false ? false : (int) $result;
	}

	/**
	 * Update an event by its ID with a plain query, see save_event(). Anything else is updated like in other tables.
	 *
	 * @param int|string|array $row_id_or_where
	 * @param array            $data
	 * @param array            $where
	 *
	 * @return bool
	 */
	public function update( $row_id_or_where = 0, $data = [], $where = [] ) {

		if ( empty( $data ) || ! is_numeric( $row_id_or_where ) ) {
			return parent::update( $row_id_or_where, $data, $where );
		}

		$id    = absint( $row_id_or_where );
		$where = [ $this->get_primary_key() => $id ];
		$data  = array_intersect_key( array_change_key_case( $data ), $this->get_columns() );

		do_action( 'groundhogg/db/pre_update/' . $this->get_object_type(), $where, $data );

		$data = apply_filters( 'groundhogg/db/pre_update/' . $this->get_object_type(), $data, $where );

		if ( empty( $data ) || $this->save_event( $id, $data ) === false ) {
			return false;
		}

		// put back in the queue on purpose, so it can start again
		if ( isset( $data['status'] ) && $data['status'] === Event::WAITING ) {
			unset( $this->started[ $this->table_name ][ $id ] );
		}

		$this->cache_set_last_changed();

		do_action( 'groundhogg/db/post_update/' . $this->get_object_type(), $where );

		return true;
	}

	/**
	 * Record that an event is about to run. Only when this returns 1 is it safe to run it.
	 *
	 * @param int    $id
	 * @param string $claim the claim it was loaded with
	 *
	 * @return int|false 1 if it's ours to run, 0 if another process has it or it isn't waiting anymore, false if that
	 *                   couldn't be saved
	 */
	public function start_event( int $id, string $claim ) {

		// We started this one before and nobody put it back, so what we saved about it was lost
		if ( isset( $this->started[ $this->table_name ][ $id ] ) ) {
			return false;
		}

		$started = $this->save_event( $id, [ 'status' => Event::IN_PROGRESS ], [
			'status' => Event::WAITING,
			'claim'  => $claim,
		] );

		if ( $started === 1 ) {
			$this->started[ $this->table_name ][ $id ] = true;
			$this->cache_set_last_changed();
		}

		return $started;
	}

	/**
	 * Release claimed events that never started, because the process that claimed them is gone
	 *
	 * @return int|false the number of events released
	 */
	public function release_stale_claims() {

		global $wpdb;

		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$this->table_name} SET claim = '', time_claimed = 0 WHERE status = %s AND claim != '' AND time_claimed <= %d",
			Event::WAITING,
			time() - self::STALE_CLAIM_AFTER
		) );

		$this->cache_set_last_changed();

		return $result;
	}

	/**
	 * SQL that is true for events that started and never finished.
	 *
	 * Older versions released events that were still in progress, so without a claim there's no telling when they
	 * started. Those get a day from when they were scheduled.
	 *
	 * @return string
	 */
	protected function interrupted_sql(): string {
		global $wpdb;

		return $wpdb->prepare(
			"status = %s AND ( ( claim != '' AND time_claimed <= %d ) OR ( claim = '' AND time <= %d ) )",
			Event::IN_PROGRESS,
			time() - self::INTERRUPTED_AFTER,
			time() - DAY_IN_SECONDS
		);
	}

	/**
	 * The number of events that started and never finished
	 *
	 * @return int
	 */
	public function count_interrupted(): int {
		global $wpdb;

		return absint( $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table_name} WHERE " . $this->interrupted_sql() ) );
	}

	/**
	 * Try what the queue needs to keep track of what it ran: looking up the columns of a table, which needs a temp file on
	 * the database server, and writing.
	 *
	 * @return string the database's error, empty if everything works
	 */
	public function get_save_error(): string {

		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		$error    = '';

		$queries = [
			"SHOW FULL COLUMNS FROM {$this->table_name}",
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('gh_queue_write_test', %d, 'no') ON DUPLICATE KEY UPDATE option_value = %d",
				time(),
				time()
			),
		];

		foreach ( $queries as $query ) {
			if ( $wpdb->query( $query ) === false ) {
				$error = $wpdb->last_error ?: 'Unknown database error';
				break;
			}
		}

		$wpdb->suppress_errors( $suppress );

		return $error;
	}

	/**
	 * Deal with events that started and never finished. There's no way to know how far they got, so steps that are safe to
	 * run twice go back in the queue, and the rest fail so nobody gets the same thing again. A person can retry those.
	 *
	 * @return int the number of events that failed
	 */
	public function resolve_interrupted_events(): int {

		global $wpdb;

		$interrupted = $this->interrupted_sql();

		/**
		 * Filter the types of flow steps that run again when they were interrupted, instead of failing
		 *
		 * @param string[] $step_types only add types that do the same when they run twice
		 */
		$types = array_filter( (array) apply_filters( 'groundhogg/event_queue/rerun_step_types', self::RERUN_STEP_TYPES ) );

		// Without a claim it's from an older version, which moved the contact to the next step even though this one wasn't
		// saved as complete. Running it again would move them twice.
		if ( ! empty( $types ) ) {

			$steps        = get_db( 'steps' )->get_table_name();
			$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );

			$wpdb->query( $wpdb->prepare(
				"UPDATE {$this->table_name} SET status = %s, claim = '', time_claimed = 0
				WHERE $interrupted AND claim != '' AND event_type = %d AND step_id IN ( SELECT ID FROM $steps WHERE step_type IN ( $placeholders ) )",
				array_merge( [ Event::WAITING, Event::FUNNEL ], array_values( $types ) )
			) );
		}

		$message = $this->fit_error( __( 'Interrupted before the result could be saved, so it may have been sent already. Check before retrying.', 'groundhogg' ) );

		// the time is when it failed, so it's in the next report of failed events
		$sql = "UPDATE {$this->table_name} SET status = %s, error_code = 'interrupted', error_message = %s, time = %d, claim = '', time_claimed = 0 WHERE $interrupted";

		$failed = $wpdb->query( $wpdb->prepare( $sql, Event::FAILED, $message, time() ) );

		// a translated message can be refused when columns can't be looked up
		if ( $failed === false ) {
			$failed = $wpdb->query( $wpdb->prepare( $sql, Event::FAILED, '', time() ) );
		}

		$this->cache_set_last_changed();

		return absint( $failed );
	}

	/**
	 * How long a move waits for another one to finish before going ahead anyway, in seconds.
	 */
	const MOVE_LOCK_TIMEOUT = 15;

	/**
	 * The columns an event keeps when it moves to the history table. A copy that matches the queued event on all of these
	 * is the same event, not a later run of an event whose ID was used again.
	 *
	 * Queue IDs aren't unique in the history table forever, older MySQL versions start the AUTO_INCREMENT of an empty
	 * table again from 1 after a restart, so the queued_id alone can't tell a copy from another event.
	 */
	const MOVE_MATCH_COLUMNS = [
		'ID'         => 'queued_id',
		'contact_id' => 'contact_id',
		'funnel_id'  => 'funnel_id',
		'step_id'    => 'step_id',
		'event_type' => 'event_type',
		'time'       => 'time',
		'status'     => 'status',
	];

	/**
	 * SQL that is true when the queued row {$queue_ref} already has its copy in the history table.
	 *
	 * @param string $queue_ref what the queue table is called in the outer query
	 *
	 * @return string
	 */
	protected function in_history_sql( string $queue_ref ) {

		$events     = get_db( 'events' )->get_table_name();
		$conditions = [];

		foreach ( self::MOVE_MATCH_COLUMNS as $queue_col => $history_col ) {
			$conditions[] = "h.$history_col = $queue_ref.$queue_col";
		}

		// the queued_id comes first so the lookup uses queued_idx
		return "EXISTS ( SELECT 1 FROM $events h WHERE " . implode( ' AND ', $conditions ) . ' )';
	}

	/**
	 * Move events from the queue to the history table
	 *
	 * Safe to run from several processes at once, and again over the same rows. Every queue run ends with a move, which
	 * can include events of other runs, and the queue runs from WP-Cron, gh-cron.php, the heartbeat and when a contact's
	 * events are processed right away, so moves overlap. The copy and the delete are two
	 * statements, and a second move that copied the rows before the first one deleted them added every event to the
	 * history table twice. Now:
	 *
	 * - moves wait for each other with a named lock, so one copies and deletes before the next one looks
	 * - an event that is in the history table already isn't copied again, for when the lock isn't there or a move
	 *   stopped between the copy and the delete
	 * - an event is only deleted from the queue once its copy is in the history table, so a failed copy loses nothing
	 *
	 * @param array  $where
	 * @param string $relationship
	 */
	public function move_events_to_history( $where = [], $relationship = 'OR' ) {
		$this->move_to_history( $this->generate_where( $where, $relationship ) );
	}

	/**
	 * Move events that are done to the history table, at the end of a queue run.
	 *
	 * Mailers that send in batches complete an event before its email is sent, and fail it if the email is rejected. That
	 * only works while the event is still in the queue. So the complete events of other runs are left for those runs to
	 * move, unless they're so old that their run must have died.
	 *
	 * @param int[] $event_ids the events that this run processed
	 *
	 * @return void
	 */
	public function move_finished_to_history( array $event_ids = [] ) {

		global $wpdb;

		// the time of a complete event is when it ran
		$ours = $wpdb->prepare( 'time <= %d', time() - self::INTERRUPTED_AFTER );

		if ( ! empty( $event_ids ) ) {
			$ours .= ' OR ID IN (' . implode( ',', wp_parse_id_list( $event_ids ) ) . ')';
		}

		$this->move_to_history( $wpdb->prepare(
			"status IN ( %s, %s, %s ) OR ( status = %s AND ( $ours ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only integers
			Event::SKIPPED,
			Event::FAILED,
			Event::CANCELLED,
			Event::COMPLETE
		) );
	}

	/**
	 * See move_events_to_history()
	 *
	 * @param string $where SQL for which events to move
	 *
	 * @return void
	 */
	protected function move_to_history( string $where ) {

		global $wpdb;

		// Move waiting events from the legacy queue to new queue
		$event_queue = $this->get_table_name();
		$events      = get_db( 'events' )->get_table_name();

		$column_map = [
			'ID'             => 'queued_id',
			'time'           => 'time',
			'micro_time'     => 'micro_time',
			'time_scheduled' => 'time_scheduled',
			'contact_id'     => 'contact_id',
			'funnel_id'      => 'funnel_id',
			'step_id'        => 'step_id',
			'email_id'       => 'email_id',
			'event_type'     => 'event_type',
			'error_code'     => 'error_code',
			'error_message'  => 'error_message',
			'priority'       => 'priority',
			'status'         => 'status',
			'args'           => 'args',
		];

		$history_columns = implode( ',', array_values( $column_map ) );
		$queue_columns   = implode( ',', array_keys( $column_map ) );

		$locked = $this->get_move_lock();

		// phpcs:disable WordPress.DB.PreparedSQL -- table names, column names and a where clause that is prepared already

		// Copy the events to the history table, apart from any that are there already
		$wpdb->query( "INSERT INTO $events ($history_columns)
			SELECT $queue_columns
			FROM $event_queue q
			WHERE ( $where ) AND status != 'waiting' AND NOT " . $this->in_history_sql( 'q' ) );

		// Then delete from the queue only the events that made it to the history table
		$wpdb->query( "DELETE FROM $event_queue WHERE ( $where ) AND status != 'waiting' AND " . $this->in_history_sql( $event_queue ) . ' ORDER BY ID;' );

		// phpcs:enable WordPress.DB.PreparedSQL

		if ( $locked ) {
			$this->release_move_lock();
		}

		$this->cache_set_last_changed();
		get_db( 'events' )->cache_set_last_changed();
	}

	/**
	 * The name of the lock moves wait on. Lock names are shared by every database on the server, so it's per table.
	 *
	 * @return string
	 */
	protected function get_move_lock_name() {
		return 'gh_move_events_' . md5( $this->get_table_name() );
	}

	/**
	 * Wait for any other move to finish. The lock belongs to the database connection, so it goes away by itself if the
	 * request dies.
	 *
	 * If it can't be had, because another move is taking longer than MOVE_LOCK_TIMEOUT or the database doesn't support
	 * GET_LOCK(), the move goes ahead anyway and the checks in the queries keep it from adding copies.
	 *
	 * @return bool whether the lock was acquired
	 */
	protected function get_move_lock() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		$locked   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $this->get_move_lock_name(), self::MOVE_LOCK_TIMEOUT ) );
		$wpdb->suppress_errors( $suppress );

		return absint( $locked ) === 1;
	}

	/**
	 * Let the next move go ahead
	 *
	 * @return void
	 */
	protected function release_move_lock() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->get_move_lock_name() ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Get columns and formats
	 *
	 * @access  public
	 * @since   2.1
	 */
	public function get_columns() {
		return array(
			'ID'             => '%d',
			'time'           => '%d',
			'micro_time'     => '%s',
			'time_scheduled' => '%d',
			'funnel_id'      => '%d',
			'step_id'        => '%d',
			'email_id'       => '%d',
			'contact_id'     => '%d',
			'event_type'     => '%d',
			'error_code'     => '%s',
			'error_message'  => '%s',
			'status'         => '%s',
			'priority'       => '%d',
			'claim'          => '%s',
			'time_claimed'   => '%d',
			'args'           => '%s',
		);
	}

	/**
	 * Get default column values
	 *
	 * @access  public
	 * @since   2.1
	 */
	public function get_column_defaults() {
		return array(
			'ID'             => 0,
			'time'           => time(),
			'micro_time'     => 0,
			'time_scheduled' => time(),
			'funnel_id'      => 0,
			'step_id'        => 0,
			'email_id'       => 0,
			'contact_id'     => 0,
			'event_type'     => Event::FUNNEL,
			'error_code'     => '',
			'error_message'  => '',
			'status'         => Event::WAITING,
			'priority'       => 10,
			'claim'          => '',
			'time_claimed'   => 0,
			'args'           => serialize( [] ),
		);
	}

	/**
	 * Drop and recreate indexes
	 *
	 * @return void
	 */
	public function update_3_4_2() {

		$this->drop_indexes( [
			'time',
			'time_scheduled',
			'time_and_micro_time',
			'contact_id',
			'queued_id',
			'funnel_id',
			'step_id',
			'priority'
		] );

		$this->create_table();
	}

	/**
	 * Create the table
	 *
	 * @access  public
	 * @since   2.1
	 */
	public function create_table_sql_command() {

		return "CREATE TABLE " . $this->table_name . " (
        ID bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        time bigint(20) unsigned NOT NULL,
        micro_time float(8) unsigned NOT NULL,
        time_scheduled bigint(20) unsigned NOT NULL,
        contact_id bigint(20) unsigned NOT NULL,
        funnel_id bigint(20) unsigned NOT NULL,
        step_id bigint(20) unsigned NOT NULL,
        email_id bigint(20) unsigned NOT NULL,
        event_type int unsigned NOT NULL,
        error_code tinytext NOT NULL,
        error_message tinytext NOT NULL, 
        priority int unsigned NOT NULL,
        status varchar(20) NOT NULL,
        claim varchar(20) NOT NULL,
        time_claimed bigint(20) unsigned NOT NULL DEFAULT 0,
        args text NOT NULL,
        PRIMARY KEY (ID),
        KEY time_idx (time),
        KEY contact_idx (contact_id),
        KEY funnel_idx (funnel_id),
        KEY step_idx (step_id),
        KEY claim_idx (claim)
		) {$this->get_charset_collate()};";
	}
}
