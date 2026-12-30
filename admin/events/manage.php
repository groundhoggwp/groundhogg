<?php

use function Groundhogg\action_input;
use function Groundhogg\action_url;
use function Groundhogg\admin_page_url;
use function Groundhogg\event_queue_db;
use function Groundhogg\html;
use function Groundhogg\kses_e;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

$reports = [
	'event-summary'  => [
		'title'       => 'Event Summary',
		'description' => 'A summary of all events in your database.',
		'headers'     => [ 'Event Type', 'Total' ],
		'rows'        => function () {
			$query = new \Groundhogg\DB\Query\Table_Query( 'events' );
			$query->setSelect( 'event_type', [ 'COUNT(ID)', 'total' ] )->setGroupby( 'event_type' )->setOrderby( [ 'total', 'DESC' ]);
			$results = $query->get_results();

			return array_map( function ( $result ) {
				return [
					\Groundhogg\Event::get_event_type_label( $result->event_type ),
					html()->a( admin_page_url( 'gh_events', [ 'status' => \Groundhogg\Event::COMPLETE, 'event_type' => $result->event_type ] ),
						\Groundhogg\_nf( $result->total ) )
				];
			}, $results );
		},
	],
	'flow-summary'   => [
		'title'       => 'Flow Summary',
		'description' => 'A summary of all flow events in your database.',
		'headers'     => [ 'Flow', 'Total' ],
		'rows'        => function () {
			$query = new \Groundhogg\DB\Query\Table_Query( 'events' );
			$query->setSelect( 'funnel_id', 'title', [ 'COUNT(ID)', 'total' ] )->setGroupby( 'funnel_id' )->setOrderby( [ 'total', 'DESC' ]);
			$query->addJoin( 'LEFT', 'funnels' )->onColumn( 'ID', 'funnel_id' );
			$query->where( 'event_type', \Groundhogg\Event::FUNNEL );
			$results = $query->get_results();

			return array_map( function ( $result ) {
				return [
					html()->a( admin_page_url( 'gh_funnels', [ 'funnel' => $result->funnel_id, 'action' => 'edit' ] ), $result->title ),
					html()->a( admin_page_url( 'gh_events', [ 'status' => \Groundhogg\Event::COMPLETE, 'include_filters' => \Groundhogg\base64_json_encode( [ [ [ 'type' => 'funnel', 'funnel_id' => $result->funnel_id ] ] ] ) ] ),
						\Groundhogg\_nf( $result->total ) )
				];
			}, $results );
		},
	],
	'errors-summary' => [
		'title'       => 'Event Error Summary',
		'description' => 'A summary of all errors in your database.',
		'headers'     => [ 'Error Code', 'Total' ],
		'rows'        => function () {
			$query = new \Groundhogg\DB\Query\Table_Query( 'events' );
			$query->setSelect( 'error_code', [ 'COUNT(ID)', 'total' ] )->setGroupby( 'error_code' )->setOrderby( [ 'total', 'DESC' ])->where( 'status', \Groundhogg\Event::FAILED );
			$results = $query->get_results();

			return array_map( function ( $result ) {
				return [
					\Groundhogg\code_it( $result->error_code ),
					html()->a( admin_page_url( 'gh_events', [ 'status' => \Groundhogg\Event::FAILED, 'include_filters' => \Groundhogg\base64_json_encode( [ [ [ 'type' => 'error_code', 'value' => $result->error_code ] ] ] ) ] ),
						\Groundhogg\_nf( $result->total ) )
				];
			}, $results );
		}
	],
	'activity-summary' => [
		'title'       => 'Activity Summary',
		'description' => 'A summary of all activities in your database.',
		'headers'     => [ 'Activity Type', 'Total' ],
		'rows'        => function () {
			$query = new \Groundhogg\DB\Query\Table_Query( 'activity' );
			$query->setSelect( 'activity_type', [ 'COUNT(ID)', 'total' ] )->setGroupby( 'activity_type' )->setOrderby( [ 'total', 'DESC' ]);
			$results = $query->get_results();

			return array_map( function ( $result ) {
				return [
					\Groundhogg\code_it( $result->activity_type ),
                    \Groundhogg\_nf( $result->total )
				];
			}, $results );
		}
	]
];

/**
 * Allow registration of custom reports for the logs page
 */
$reports = apply_filters( 'groundhogg/logs/reports', $reports );

$report_summary = \Groundhogg\get_url_var( 'report' );

if ( $report_summary ):

	if ( ! key_exists( $report_summary, $reports ) ) {
		wp_die( esc_html__( 'Invalid report selected.', 'groundhogg' ) );
	}

	$headers = $reports[ $report_summary ]['headers'];
	$rows    = call_user_func( $reports[ $report_summary ]['rows'] );

	html( 'p', [], [
		html()->a( admin_page_url( 'gh_events', [ 'tab' => 'manage' ] ), esc_html__( '← Back to log management', 'groundhogg' ), [], false )
	] );
    html( 'h2', [], esc_html( $reports[ $report_summary ]['title'] ) );
    html( 'p', [], esc_html( $reports[ $report_summary ]['description'] ) );
	html()->list_table( [], $headers, $rows );

	return;
endif;

$count_unprocessed = event_queue_db()->count_unprocessed();

?>
<p></p>
<div class="post-box-grid">
    <div class="gh-panel">
        <div class="gh-panel-header">
            <h2 class="hndle"><?php esc_html_e( 'Log Reports', 'groundhogg' ); ?></h2>
        </div>
        <div class="inside">
            <p><?php esc_html_e( 'Reports to help you visualize the data in your logs.', 'groundhogg' ); ?></p>
            <ul>
                <?php foreach ( $reports as $report_id => $details ): ?>
                    <li>📄 <?php html()->a( add_query_arg( 'report', $report_id, \Groundhogg\get_request_uri() ), esc_html( $details['title'] ), [], true ) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
    <div class="gh-panel">
        <div class="gh-panel-header">
            <h2><?php esc_html_e( 'Cancel Waiting/Paused Events', 'groundhogg' ) ?></h2>
        </div>
        <div class="inside">
            <p><?php esc_html_e( 'Cancelling events will prevent any automation from continuing and emails from being sent. After events are cancelled, they can be purged to free up space.', 'groundhogg' ) ?></p>
            <p><?php esc_html_e( 'Select which events to cancel.', 'groundhogg' ) ?></p>
            <form method="post" class="display-flex column gap-10">
				<?php

				html()->hidden_GET_inputs();
				action_input( 'cancel_events_tool', true, true );

				?>
                <div class="gh-input-group">
					<?php

					html()->frag( html()->dropdown( [
						'name'        => 'what_to_cancel',
						'options'     => [
							'all'       => esc_html__( 'Everything', 'groundhogg' ),
							'waiting'   => esc_html__( 'All waiting events', 'groundhogg' ),
							'paused'    => esc_html__( 'All paused events', 'groundhogg' ),
							'broadcast' => esc_html__( 'All broadcast events', 'groundhogg' ),
							'funnel'    => esc_html__( 'All flow events', 'groundhogg' ),
						],
						'option_none' => false,
					] ), true ); ?>
                </div>
                <div class="gh-input-group">
					<?php

					html()->frag( [
						html()->input( [
							'name'        => 'confirm',
							'type'        => 'text',
							'placeholder' => 'Type "confirm" to cancel events.',
							'class'       => 'full-width',
							'required'    => true,
						] ),
						html()->button( [
							'type'  => 'submit',
							'text'  => esc_html__( 'Cancel', 'groundhogg' ),
							'class' => 'gh-button danger small'
						] )
					], true );
					?>
                </div>
            </form>
        </div>
    </div>
    <div class="gh-panel">
        <div class="gh-panel-header">
            <h2><?php esc_html_e( 'Fix unprocessed events', 'groundhogg' ) ?></h2>
        </div>
        <div class="inside">
            <p><?php esc_html_e( 'Unprocessed events can accumulate in the event queue if there are hosting related issues that prevent Groundhogg from running normally.', 'groundhogg' ) ?></p>
			<?php if ( $count_unprocessed > 0 ): ?>
                <p><a href="<?php echo esc_url( admin_page_url( 'gh_events', [
						'status' => 'unprocessed'
					] ) ) ?>"><?php
						/* translators: %s: the number of unprocessed events */
						echo esc_html( sprintf( __( 'View a list of %s unprocessed events.', 'groundhogg' ), number_format_i18n( $count_unprocessed ) ) );
						?></a>
                </p>
                <p><?php esc_html_e( 'How would you like to handle unprocessed events?', 'groundhogg' ) ?></p>
                <form class="display-flex column gap-10" method="post">
					<?php

					html()->hidden_GET_inputs();
					action_input( 'fix_unprocessed', true, true );

					?>
                    <div class="gh-input-group">
						<?php

						html()->frag( html()->dropdown( [
							'name'        => 'fix_or_cancel',
							'options'     => [
								'cancel' => esc_html__( 'Cancel them', 'groundhogg' ),
								'fix'    => esc_html__( 'Fix them and then run immediately', 'groundhogg' ),
							],
							'option_none' => false,
						] ), true ) ?>
                    </div>
                    <span><?php esc_html_e( 'Apply to events that are...', 'groundhogg' ) ?></span>
                    <div class="gh-input-group">
						<?php

						html()->frag( [
							html()->dropdown( [
								'name'        => 'older_or_younger',
								'options'     => [
									'older'   => esc_html__( 'Older than', 'groundhogg' ),
									'younger' => esc_html__( 'Within the last', 'groundhogg' ),
								],
								'option_none' => false,
							] ),
							html()->input( [
								'name'        => 'time_range',
								'type'        => 'number',
								'class'       => 'input',
								'placeholder' => 3,
								'required'    => true,

							] ),
							html()->dropdown( [
								'name'        => 'time_unit',
								'options'     => [
									'years'  => esc_html__( 'Years', 'groundhogg' ),
									'months' => esc_html__( 'Months', 'groundhogg' ),
									'weeks'  => esc_html__( 'Weeks', 'groundhogg' ),
									'days'   => esc_html__( 'Days', 'groundhogg' ),
								],
								'option_none' => false,
							] )
						], true ); ?>
                    </div>
                    <div class="gh-input-group">
						<?php

						html()->frag( [
							html()->input( [
								'name'        => 'confirm',
								'type'        => 'text',
								'placeholder' => 'Type "confirm" to continue.',
								'class'       => 'full-width',
								'required'    => true,
							] ),
							html()->button( [
								'type'  => 'submit',
								'text'  => esc_html__( 'Submit', 'groundhogg' ),
								'class' => 'gh-button danger small'
							] )
						], true ); ?>
                    </div>
                </form>
			<?php else: ?>
                <p>✅ <?php esc_html_e( 'We have not detected any unprocessed events!', 'groundhogg' ) ?></p>
			<?php endif; ?>
        </div>
    </div>
    <div class="gh-panel">
        <div class="gh-panel-header">
            <h2><?php esc_html_e( 'Purge historical event logs', 'groundhogg' ); ?></h2>
        </div>
        <div class="inside">
            <p><b><?php esc_html_e( 'Cancelled/Skipped/Failed Events', 'groundhogg' ); ?></b></p>
            <p><?php kses_e( __( 'You can safely purge <b>cancelled</b>, <b>skipped</b>, and <b>failed</b> event logs to free up some space as they are primarily used for debugging purposes. Reports are not affected, except that broadcasts will no longer show how many emails failed.',
					'groundhogg' ) ); ?></p>
			<?php html( 'a', [
				'href'  => action_url( 'purge', [ 'status' => 'purgeable' ] ),
				'class' => 'gh-button secondary small'
			], 'Purge cancelled, skipped, and failed event logs' ); ?>
            <p><b><?php esc_html_e( 'Completed Events', 'groundhogg' ); ?></b></p>
            <p><?php kses_e( __( 'Purging completed event logs will free up space, but will adversely affect reporting and may impact flow automation for some contacts. You may want to download a backup of your database first. <b>Proceed with extreme caution.</b>',
					'groundhogg' ) ); ?></p>
            <p><?php esc_html_e( 'Delete completed event logs older than...', 'groundhogg' ); ?></p>
            <form class="display-flex column gap-10" method="post">
				<?php

				html()->hidden_GET_inputs();
				action_input( 'purge_completed_tool', true, true );

				?>
                <div class="gh-input-group">
					<?php

					html()->frag( [
						html()->input( [
							'name'        => 'time_range',
							'type'        => 'number',
							'class'       => 'input',
							'placeholder' => 3
						] ),
						html()->dropdown( [
							'name'        => 'time_unit',
							'options'     => [
								'years'  => esc_html__( 'Years', 'groundhogg' ),
								'months' => esc_html__( 'Months', 'groundhogg' ),
								'weeks'  => esc_html__( 'Weeks', 'groundhogg' ),
								'days'   => esc_html__( 'Days', 'groundhogg' ),
							],
							'option_none' => false,
						] )
					], true );
					?>
                </div>
                <span><?php esc_html_e( 'What type of logs should be deleted?', 'groundhogg' ) ?></span>
                <div class="gh-input-group">
					<?php

					html()->frag(
						html()->dropdown( [
							'name'        => 'what_to_delete',
							'options'     => [
								'all'       => _x( 'Everything', 'delete activity option', 'groundhogg' ),
								'funnel'    => _x( 'Flow events', 'delete activity option', 'groundhogg' ),
								'broadcast' => _x( 'Broadcast events', 'delete activity option', 'groundhogg' ),
								'other'     => _x( 'Other events', 'delete activity option', 'groundhogg' ),
							],
							'option_none' => false,
						] ), true );
					?>
                </div>
                <div class="gh-input-group">
					<?php

					html()->frag( [
						html()->input( [
							'name'        => 'confirm',
							'type'        => 'text',
							'class'       => 'full-width',
							'placeholder' => 'Type "confirm" to delete logs.',
							'required'    => true,
						] ),
						html()->button( [
							'type'  => 'submit',
							'text'  => esc_html__( 'Delete', 'groundhogg' ),
							'class' => 'gh-button danger small'
						] )
					], true );

					?>
                </div>
            </form>
        </div>
    </div>

    <div class="gh-panel">
        <div class="gh-panel-header">
            <h2><?php esc_html_e( 'Purge historical activity logs', 'groundhogg' ) ?></h2>
        </div>
        <div class="inside">
            <p><?php kses_e( __( 'Purging activity logs will free up space, but will adversely affect reporting and may impact flow automation for some contacts. You may want to download a backup of your database first. <b>Proceed with extreme caution.</b>', 'groundhogg' ) ); ?></p>
            <p><?php esc_html_e( 'Delete activity event logs older than...', 'groundhogg' ) ?></p>
            <form class="display-flex column gap-10" method="post">
				<?php

				html()->hidden_GET_inputs();
				action_input( 'purge_activity_tool', true, true );

				?>
                <div class="gh-input-group">
					<?php

					html()->frag( [
						html()->input( [
							'name'        => 'time_range',
							'type'        => 'number',
							'class'       => 'input',
							'placeholder' => 3
						] ),
						html()->dropdown( [
							'name'        => 'time_unit',
							'options'     => [
								'years'  => esc_html__( 'Years', 'groundhogg' ),
								'months' => esc_html__( 'Months', 'groundhogg' ),
								'weeks'  => esc_html__( 'Weeks', 'groundhogg' ),
								'days'   => esc_html__( 'Days', 'groundhogg' ),
							],
							'option_none' => false,
						] )
					], true ); ?>
                </div>
                <span><?php esc_html_e( 'What type of activity should be deleted?', 'groundhogg' ) ?></span>
                <div class="gh-input-group">
					<?php

					html()->frag( html()->dropdown( [
						'name'        => 'what_to_delete',
						'options'     => [
							'all'    => esc_html__( 'Everything', 'groundhogg' ),
							'opens'  => esc_html__( 'Email Opens', 'groundhogg' ),
							'clicks' => esc_html__( 'Email Clicks', 'groundhogg' ),
							'login'  => esc_html__( 'Login history', 'groundhogg' ),
						],
						'option_none' => false,
					] ), true ) ?>
                </div>
                <div class="gh-input-group">
					<?php

					html()->frag( [
						html()->input( [
							'name'        => 'confirm',
							'type'        => 'text',
							'placeholder' => 'Type "confirm" to delete logs.',
							'class'       => 'full-width',
							'required'    => true,
						] ),
						html()->button( [
							'type'  => 'submit',
							'text'  => esc_html__( 'Delete', 'groundhogg' ),
							'class' => 'gh-button danger small'
						] )
					], true );

					?>
                </div>
            </form>
        </div>
    </div>
    <div class="gh-panel">
        <div class="gh-panel-header">
            <h2 class="hndle"><?php esc_html_e( 'Restore missing flow events', 'groundhogg' ); ?></h2>
        </div>
        <div class="inside">
            <p><?php esc_html_e( 'If flow events get cancelled or deleted, this tool will restore contacts to their most recent position in any flows they were active in within the last 30 days.', 'groundhogg' ); ?></p>
            <p><?php html( 'a', [
					'class' => 'gh-button danger',
					'href'  => action_url( 'restore_funnel_events' ),
				], esc_html__( 'Restore', 'groundhogg' ) ) ?></p>
        </div>
    </div>
</div>
