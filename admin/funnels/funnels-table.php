<?php

namespace Groundhogg\Admin\Funnels;

use Groundhogg\Admin\Table;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Event;
use Groundhogg\Funnel;
use Groundhogg\Manager;
use Groundhogg\Plugin;
use Groundhogg\Reporting\New_Reports\Traits\Funnel_Conversion_Stats;
use Groundhogg\Step;
use WP_List_Table;
use function Groundhogg\_nf;
use function Groundhogg\action_url;
use function Groundhogg\admin_page_url;
use function Groundhogg\check_lock;
use function Groundhogg\contact_filters_link;
use function Groundhogg\format_number_with_percentage;
use function Groundhogg\get_date_time_format;
use function Groundhogg\get_db;
use function Groundhogg\get_object_ids;
use function Groundhogg\get_request_uri;
use function Groundhogg\html;
use function Groundhogg\row_item_locked_text;
use function Groundhogg\scheduled_time_column;
use function Groundhogg\Ymd_His;


/**
 * Flows Table Class
 *
 * This class shows the data table for accessing information about a flow.
 *
 * @since       0.1
 * @subpackage  Includes/Funnels
 * @copyright   Copyright (c) 2018, Adrian Tobey
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @package     groundhogg
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WP_List_Table is not loaded automatically so we need to load it in our application
if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once( ABSPATH . 'wp-admin/includes/class-wp-list-table.php' );
}

class Funnels_Table extends Table {

	// counts conversions like the reports do
	use Funnel_Conversion_Stats;

	/**
	 * TT_Example_List_Table constructor.
	 *
	 * REQUIRED. Set up a constructor that references the parent constructor. We
	 * use the parent reference to set some default configs.
	 */
	public function __construct() {
		// Set parent defaults.
		parent::__construct( array(
			'singular' => 'funnel',     // Singular name of the listed records.
			'plural'   => 'funnels',    // Plural name of the listed records.
			'ajax'     => false,       // Does this table support ajax?
		) );
	}

	/**
	 * Get a list of columns. The format is:
	 * 'internal-name' => 'Title'
	 *
	 * bulk steps or checkboxes, simply leave the 'cb' entry out of your array.
	 *
	 * @see WP_List_Table::::single_row_columns()
	 * @return array An associative array containing column information.
	 */
	public function get_columns() {

		// the steps preview is under the title, and the author under the date
		$columns = array(
			'cb'              => '<input type="checkbox" />', // Render a checkbox instead of text.
			'title'           => _x( 'Flow', 'Column label', 'groundhogg' ),
			'activity'        => _x( 'Activity', 'Column label', 'groundhogg' ),
			'campaigns'       => _x( 'Campaigns', 'Column label', 'groundhogg' ),
			'last_updated'    => _x( 'Updated', 'Column label', 'groundhogg' ),
		);

		return apply_filters( 'groundhogg_funnels_get_columns', $columns );
	}

	/**
	 * Get a list of sortable columns. The format is:
	 * 'internal-name' => 'orderby'
	 * or
	 * 'internal-name' => array( 'orderby', true )
	 *
	 * @return array An associative array containing all the columns that should be sortable.
	 */
	protected function get_sortable_columns() {

		$sortable_columns = array(
			'title'        => array( 'title', false ),
			'last_updated' => array( 'last_updated', false ),
		);

		return apply_filters( 'groundhogg_funnels_get_sortable_columns', $sortable_columns );
	}


	protected function column_title( $funnel ) {

		$subject = esc_html( $funnel->get_title() );
		$editUrl = esc_url( $funnel->admin_link() );

		if ( $this->get_view() === 'trash' ) {
			return "<strong class='row-title'>{$subject}</strong>";
		}

		row_item_locked_text( $funnel );

		$html = "<strong>";

		if ( $funnel->has_errors() ) {
			$warning = __( 'Some steps in this flow might have issues.', 'groundhogg' );
			$html    .= html()->e( 'span', [ 'class' => 'gh-flow-warning', 'aria-label' => $warning ], '⚠️' . html()->e( 'span', [
					'class'       => 'gh-tooltip top',
					'aria-hidden' => 'true'
				], esc_html( $warning ) ) );
		}

		$html .= "<a class='row-title' href='$editUrl'>{$subject}</a>";

		// activated or deactivated from the quick edit, so it's in the other view until the page reloads
		$statuses = [
			'active'   => __( 'Active', 'groundhogg' ),
			'inactive' => __( 'Inactive', 'groundhogg' ),
		];

		if ( isset( $statuses[ $this->get_view() ] ) && isset( $statuses[ $funnel->get_status() ] ) && $funnel->get_status() !== $this->get_view() ) {
			$html .= " &#x2014; " . html()->e( 'span', [ 'class' => 'post-state' ], esc_html( $statuses[ $funnel->get_status() ] ) );
		}

		$html .= "</strong>";

		// the steps, which used to be a column of their own
		$html .= html()->e( 'div', [ 'class' => 'gh-flow-steps' ], $this->steps_preview( $funnel ) );

		return $html;
	}

	/**
	 * The icons of the flow's first steps, with each one's title on hover
	 *
	 * @param Funnel $funnel
	 *
	 * @return string
	 */
	protected function steps_preview( Funnel $funnel ): string {
		ob_start();
		$funnel->flow_preview( 10 );

		return ob_get_clean();
	}

	/**
	 * How many days back the activity column's added and converted counts go
	 */
	const ACTIVITY_DAYS = 30;

	/**
	 * The activity column's numbers for each flow on the page
	 *
	 * @var array[] flow ID => [ waiting, added, active, conversions, last_entry, entry_steps, conversion_steps ]
	 */
	protected $activity = null;

	/**
	 * The start and end of the activity column's counts
	 *
	 * @return int[] unix timestamps
	 */
	protected function activity_range(): array {
		$end = time();

		return [ $end - self::ACTIVITY_DAYS * DAY_IN_SECONDS, $end ];
	}

	/**
	 * Counts the activity column's numbers for every flow on the page, like the flows report counts them. Each
	 * number is one query grouped by flow rather than one per row, except conversions, which only flows with a
	 * conversion step have.
	 *
	 * @return array[] flow ID => [ waiting, added, active, conversions, last_entry, entry_steps, conversion_steps ]
	 */
	protected function get_activity(): array {

		if ( $this->activity !== null ) {
			return $this->activity;
		}

		$this->activity = [];

		if ( empty( $this->items ) ) {
			return $this->activity;
		}

		$entry_steps = [];
		$converting  = [];

		foreach ( $this->items as $funnel ) {

			$steps = $funnel->get_steps();

			$entry = get_object_ids( array_filter( $steps, function ( Step $step ) {
				return $step->is_starting() || $step->is_entry();
			} ) );

			$conversion = get_object_ids( array_filter( $steps, function ( Step $step ) {
				return $step->is_conversion();
			} ) );

			$this->activity[ $funnel->get_id() ] = [
				'waiting'          => 0,
				'added'            => 0,
				'active'           => 0,
				'conversions'      => 0,
				'last_entry'       => 0,
				'entry_steps'      => $entry,
				'conversion_steps' => $conversion,
			];

			$entry_steps = array_merge( $entry_steps, $entry );

			if ( ! empty( $conversion ) ) {
				$converting[] = $funnel;
			}
		}

		$ids = array_keys( $this->activity );

		[ $start, $end ] = $this->activity_range();

		// the contacts in the flow now
		$query = new Table_Query( 'event_queue' );
		$query->setSelect( 'funnel_id', [ 'COUNT(ID)', 'total' ] )->setGroupby( 'funnel_id' );
		$query->where()
		      ->in( 'funnel_id', $ids )
		      ->equals( 'event_type', Event::FUNNEL )
		      ->equals( 'status', Event::WAITING );

		$this->fill_activity( 'waiting', $query );

		if ( ! empty( $entry_steps ) ) {

			// the contacts who entered at an entry step lately, like the report's added contacts
			$query = new Table_Query( 'events' );
			$query->setSelect( 'funnel_id', [ 'COUNT(DISTINCT(contact_id))', 'total' ] )->setGroupby( 'funnel_id' );
			$query->where()
			      ->in( 'funnel_id', $ids )
			      ->in( 'step_id', $entry_steps )
			      ->equals( 'event_type', Event::FUNNEL )
			      ->equals( 'status', Event::COMPLETE )
			      ->greaterThanEqualTo( 'time', $start )
			      ->lessThanEqualTo( 'time', $end );

			$this->fill_activity( 'added', $query );

			// when a contact last entered, at any time
			$query = new Table_Query( 'events' );
			// MAX() isn't one of the aggregates the query sanitizes on its own
			$query->add_safe_column( 'MAX(time)' );
			$query->setSelect( 'funnel_id', [ 'MAX(time)', 'total' ] )->setGroupby( 'funnel_id' );
			$query->where()
			      ->in( 'funnel_id', $ids )
			      ->in( 'step_id', $entry_steps )
			      ->equals( 'event_type', Event::FUNNEL )
			      ->equals( 'status', Event::COMPLETE );

			$this->fill_activity( 'last_entry', $query );
		}

		if ( ! empty( $converting ) ) {

			// the contacts who did anything in the flow lately, which the report's conversion rate is out of
			$query = new Table_Query( 'events' );
			$query->setSelect( 'funnel_id', [ 'COUNT(DISTINCT(contact_id))', 'total' ] )->setGroupby( 'funnel_id' );
			$query->where()
			      ->in( 'funnel_id', get_object_ids( $converting ) )
			      ->equals( 'event_type', Event::FUNNEL )
			      ->equals( 'status', Event::COMPLETE )
			      ->greaterThanEqualTo( 'time', $start )
			      ->lessThanEqualTo( 'time', $end );

			$this->fill_activity( 'active', $query );

			// counted the way the reports count them, which depends on where the conversion steps are
			foreach ( $converting as $funnel ) {
				$this->activity[ $funnel->get_id() ]['conversions'] = absint( $this->get_funnel_conversions( $funnel, $start, $end ) );
			}
		}

		return $this->activity;
	}

	/**
	 * Puts a query's total for each flow into the activity numbers
	 *
	 * @param string      $key   which number
	 * @param Table_Query $query selects funnel_id and total
	 *
	 * @return void
	 */
	protected function fill_activity( string $key, Table_Query $query ) {
		foreach ( $query->get_results() as $row ) {
			$funnel_id = absint( $row->funnel_id );

			if ( isset( $this->activity[ $funnel_id ] ) ) {
				$this->activity[ $funnel_id ][ $key ] = absint( $row->total );
			}
		}
	}

	/**
	 * Contact filters for the contacts who completed one of the steps lately, like the flows report links to
	 *
	 * @param Funnel $funnel
	 * @param int[]  $step_ids
	 *
	 * @return array
	 */
	protected function completed_steps_filters( Funnel $funnel, array $step_ids ): array {

		[ $start, $end ] = $this->activity_range();

		return array_map( function ( $step_id ) use ( $funnel, $start, $end ) {
			return [
				[
					'type'       => 'funnel_history',
					'funnel_id'  => $funnel->get_id(),
					'step_id'    => $step_id,
					'status'     => Event::COMPLETE,
					'date_range' => 'between',
					'before'     => Ymd_His( $end ),
					'after'      => Ymd_His( $start ),
				]
			];
		}, $step_ids );
	}

	/**
	 * A line of the activity column
	 *
	 * @param string $label like Added
	 * @param string $about what it counts, shown on hover
	 * @param string $value its html
	 *
	 * @return string
	 */
	protected function activity_line( string $label, string $about, string $value ): string {
		return html()->e( 'div', [ 'class' => 'gh-flow-stat' ], [
			html()->e( 'span', [ 'class' => 'gh-flow-stat-label' ], [
				esc_html( $label ),
				html()->e( 'span', [ 'class' => 'gh-tooltip top' ], esc_html( $about ) ),
			] ),
			html()->e( 'span', [ 'class' => 'gh-flow-stat-value' ], $value ),
		] );
	}

	/**
	 * The flow at a glance: who's in it now, who entered and converted lately, and when someone last entered
	 *
	 * @param Funnel $funnel
	 *
	 * @return string
	 */
	protected function column_activity( $funnel ) {

		$activity = $this->get_activity()[ $funnel->get_id() ] ?? null;

		if ( ! $activity ) {
			return '';
		}

		/* translators: %d: a number of days */
		$lately = _n( 'in the last %d day', 'in the last %d days', self::ACTIVITY_DAYS, 'groundhogg' );

		$html = $this->activity_line( __( 'In flow', 'groundhogg' ), __( 'Contacts waiting at a step now', 'groundhogg' ), contact_filters_link( _nf( $activity['waiting'] ), [
			[
				[
					'type'      => 'funnel_history',
					'status'    => Event::WAITING,
					'funnel_id' => $funnel->get_id(),
				]
			]
		], $activity['waiting'] ) );

		$html .= $this->activity_line( __( 'Added', 'groundhogg' ), sprintf(
			/* translators: %s: in the last 30 days */
			__( 'Contacts who entered %s', 'groundhogg' ),
			sprintf( $lately, self::ACTIVITY_DAYS )
		), contact_filters_link( _nf( $activity['added'] ), $this->completed_steps_filters( $funnel, $activity['entry_steps'] ), $activity['added'] ) );

		// only flows with a conversion step have conversions
		if ( ! empty( $activity['conversion_steps'] ) ) {
			$html .= $this->activity_line( __( 'Converted', 'groundhogg' ), sprintf(
				/* translators: %s: in the last 30 days */
				__( 'Contacts who reached a conversion step %s, out of everyone active in the flow', 'groundhogg' ),
				sprintf( $lately, self::ACTIVITY_DAYS )
			), contact_filters_link(
				format_number_with_percentage( $activity['conversions'], $activity['active'] ),
				$this->completed_steps_filters( $funnel, $activity['conversion_steps'] ),
				$activity['conversions']
			) );
		}

		if ( $activity['last_entry'] ) {
			$last_entry = html()->e( 'span', [
				'title' => wp_date( get_date_time_format(), $activity['last_entry'] ),
			], esc_html( sprintf(
				/* translators: %s: how long ago, like 3 days */
				__( '%s ago', 'groundhogg' ),
				human_time_diff( $activity['last_entry'] )
			) ) );
		} else {
			$last_entry = esc_html__( 'Never', 'groundhogg' );
		}

		$html .= $this->activity_line( __( 'Last entry', 'groundhogg' ), __( 'When a contact last entered the flow', 'groundhogg' ), $last_entry );

		return $html;
	}

	/**
	 * @param $funnel Funnel
	 *
	 * @return string
	 */
	protected function column_last_updated( $funnel ) {
		$ds_time = Plugin::$instance->utils->date_time->convert_to_utc_0( strtotime( $funnel->last_updated ) );

		// the author, which used to be a column of its own
		return scheduled_time_column( $ds_time, false, false, false ) . html()->e( 'div', [ 'class' => 'gh-flow-meta' ], sprintf(
			/* translators: %s: a link to the flows by the flow's author */
			esc_html__( 'by %s', 'groundhogg' ),
			$this->column_author( $funnel )
		) );
	}

	/**
	 * @param Funnel $funnel
	 */
	protected function column_campaigns( $funnel ) {
		$campaigns = $funnel->get_related_objects( 'campaign' );

		return implode( ', ', array_map( function ( $campaign ) {
			return html()->e( 'a', [
				'href' => add_query_arg( [
					'related' => [ 'ID' => $campaign->ID, 'type' => 'campaign' ]
				], get_request_uri() ),
			], esc_html( $campaign->get_name() ) );
		}, $campaigns ) );
	}

	/**
	 * @param $funnel Funnel
	 *
	 * @return string
	 */
	protected function column_author( Funnel $funnel ) {
		$user = get_userdata( intval( ( $funnel->author ) ) );
		if ( ! $user ) {
			return esc_html__( 'Unknown', 'groundhogg' );
		}
		$from_user = esc_html( $user->display_name );
		$queryUrl  = esc_url( admin_page_url( 'gh_funnels', [
			'author' => $funnel->author
		] ) );

		return "<a href='$queryUrl'>$from_user</a>";
	}

	/**
	 * For more detailed insight into how columns are handled, take a look at
	 * WP_List_Table::single_row_columns()
	 *
	 * @param object $funnel      A singular item (one full row's worth of data).
	 * @param string $column_name The name/slug of the column to be processed.
	 *
	 * @return string Text or HTML to be placed inside the column <td>.
	 */
	protected function column_default( $funnel, $column_name ) {

		do_action( 'groundhogg_funnels_custom_column', $funnel, $column_name );

		return '';

	}

	/**
	 * Get an associative array ( option_name => option_title ) with the list
	 * of bulk steps available on this table.
	 *
	 * @return array An associative array containing all the bulk steps.
	 */
	protected function get_bulk_actions() {


		switch ( $this->get_view() ) {
			case 'active':
				$actions = [
					'deactivate' => _x( 'Deactivate', 'List table bulk action', 'groundhogg' ),
					'archive'    => _x( 'Archive', 'List table bulk action', 'groundhogg' ),
					'export'     => _x( 'Export', 'List table bulk action', 'groundhogg' ),
					'add_campaigns'    => _x( 'Add to campaign', 'List table bulk action', 'groundhogg' ),
					'remove_campaigns' => _x( 'Remove from campaign', 'List table bulk action', 'groundhogg' ),
				];
				break;

			case 'inactive':
				$actions = [
					'activate' => _x( 'Activate', 'List table bulk action', 'groundhogg' ),
					'archive'  => _x( 'Archive', 'List table bulk action', 'groundhogg' ),
					'export'   => _x( 'Export', 'List table bulk action', 'groundhogg' ),
					'add_campaigns'    => _x( 'Add to campaign', 'List table bulk action', 'groundhogg' ),
					'remove_campaigns' => _x( 'Remove from campaign', 'List table bulk action', 'groundhogg' ),
				];
				break;
			case 'archived':
				$actions = [
					'delete'  => _x( 'Delete Permanently', 'List table bulk action', 'groundhogg' ),
					'restore' => _x( 'Restore', 'List table bulk action', 'groundhogg' )
				];
				break;
		}

		return apply_filters( 'groundhogg_email_bulk_actions', $actions );
	}

	function get_table_id() {
		return 'funnels';
	}

	function get_db() {
		return get_db( 'funnels' );
	}

	protected function parse_item( $item ) {
		return new Funnel( $item );
	}

	/**
	 * One flow's row, like after a quick edit. Its activity is counted on its own.
	 *
	 * @param Funnel $item
	 *
	 * @return string
	 */
	public function get_row_html( $item ) {
		$this->items    = [ $item ];
		$this->activity = null;

		return parent::get_row_html( $item );
	}

	/**
	 * Opens the flow in the quick edit beside the table, also in a new tab
	 *
	 * @param Funnel $funnel
	 *
	 * @return string
	 */
	public static function quick_edit_url( Funnel $funnel ) {
		return admin_page_url( 'gh_funnels', [
			'view'       => $funnel->get_status(),
			'quick_edit' => $funnel->get_id(),
		] );
	}

	/**
	 * The row action that opens the quick edit
	 *
	 * @param Funnel $funnel
	 *
	 * @return array
	 */
	protected function quick_edit_action( Funnel $funnel ) {
		return [
			'class'     => 'quick-edit',
			'display'   => esc_html__( 'Quick edit', 'groundhogg' ),
			'url'       => self::quick_edit_url( $funnel ),
			'linkProps' => [
				'class'   => 'quick-edit-flow',
				'data-id' => $funnel->get_id(),
			],
		];
	}

	/**
	 * @param $item Funnel
	 * @param $column_name
	 * @param $primary
	 *
	 * @return array
	 */
	protected function get_row_actions( $item, $column_name, $primary ) {
		$actions = [];

		switch ( $this->get_view() ) {
			default:
				$actions[] = [ 'class' => 'edit', 'display' => esc_html__( 'Edit' , 'groundhogg' ), 'url' => $item->admin_link() ];
				$actions[] = $this->quick_edit_action( $item );
				$actions[] = [
					'class'   => 'report',
					'display' => esc_html__( 'Report' , 'groundhogg' ),
					'url'     => admin_page_url( 'gh_reporting', [
						'tab'    => 'funnels',
						'funnel' => $item->get_id(),
					] )
				];
				$actions[] = [
					'class'   => 'duplicate',
					'display' => esc_html__( 'Duplicate' , 'groundhogg' ),
					'url'     => action_url( 'duplicate', [ 'funnel' => $item->get_id() ] )
				];
				$actions[] = [
					'class'   => 'export',
					'display' => esc_html__( 'Export' , 'groundhogg' ),
					'url'     => $item->export_url()
				];

				if ( ! check_lock( $item ) ) {
					$actions[] = [
						'class'   => 'trash',
						'display' => esc_html__( 'Deactivate', 'groundhogg' ),
						'url'     => action_url( 'deactivate', [ 'funnel' => $item->get_id() ] )
					];
				}

				break;
			case 'inactive':
				$actions[] = [ 'class' => 'edit', 'display' => esc_html__( 'Edit' , 'groundhogg' ), 'url' => $item->admin_link() ];
				$actions[] = $this->quick_edit_action( $item );
				$actions[] = [
					'class'   => 'duplicate',
					'display' => esc_html__( 'Duplicate' , 'groundhogg' ),
					'url'     => action_url( 'duplicate', [ 'funnel' => $item->get_id() ] )
				];
				$actions[] = [
					'class'   => 'export',
					'display' => esc_html__( 'Export' , 'groundhogg' ),
					'url'     => $item->export_url()
				];

				if ( ! check_lock( $item ) ) {
					$actions[] = [
						'class'   => 'trash',
						'display' => esc_html__( 'Archive' , 'groundhogg' ),
						'url'     => action_url( 'archive', [ 'funnel' => $item->get_id() ] )
					];
				}

				break;
			case 'archived':
				$actions[] = [
					'class'   => 'restore',
					'display' => esc_html__( 'Restore' , 'groundhogg' ),
					'url'     => action_url( 'restore', [ 'funnel' => $item->get_id() ] )
				];
				$actions[] = [
					'class'   => 'trash',
					'display' => esc_html__( 'Delete' , 'groundhogg' ),
					'url'     => action_url( 'delete', [ 'funnel' => $item->get_id() ] )
				];
				break;
		}

		return $actions;
	}

	protected function get_views_setup() {
		return [
			[
				'view'    => 'active',
				'display' => esc_html__( 'Active', 'groundhogg' ),
				'query'   => [ 'status' => 'active' ],
			],
			[
				'view'    => 'inactive',
				'display' => esc_html__( 'Inactive', 'groundhogg' ),
				'query'   => [ 'status' => 'inactive' ]
			],
			[
				'view'    => 'archived',
				'display' => esc_html__( 'Archived', 'groundhogg' ),
				'query'   => [ 'status' => 'archived' ],
			],
		];
	}

	function get_default_query() {
		return [];
	}
}
