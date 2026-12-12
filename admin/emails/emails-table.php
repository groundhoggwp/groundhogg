<?php

namespace Groundhogg\Admin\Emails;

use Groundhogg\Admin\Table;
use Groundhogg\DB\Query\Table_Query;
use Groundhogg\Email;
use Groundhogg\Email_Variations;
use Groundhogg\Funnel;
use Groundhogg\Multilingual;
use Groundhogg\Plugin;
use Groundhogg\Step;
use WP_List_Table;
use function Groundhogg\action_url;
use function Groundhogg\admin_page_url;
use function Groundhogg\get_db;
use function Groundhogg\get_default_from_email;
use function Groundhogg\get_default_from_name;
use function Groundhogg\get_request_uri;
use function Groundhogg\get_sender_profiles;
use function Groundhogg\html;
use function Groundhogg\row_item_locked_text;
use function Groundhogg\scheduled_time_column;

/**
 * Emails Table Class
 *
 * This class shows the data table for accessing information about an email.
 *
 * @since       File available since Release 0.1
 * @subpackage  Admin/Emails
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Admin
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WP_List_Table is not loaded automatically so we need to load it in our application
if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once( ABSPATH . 'wp-admin/includes/class-wp-list-table.php' );
}

class Emails_Table extends Table {

	/**
	 * TT_Example_List_Table constructor.
	 *
	 * REQUIRED. Set up a constructor that references the parent constructor. We
	 * use the parent reference to set some default configs.
	 */
	public function __construct() {
		// Set parent defaults.
		parent::__construct( array(
			'singular' => 'email',     // Singular name of the listed records.
			'plural'   => 'emails',    // Plural name of the listed records.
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
		// the subject and sender are under the title, and the author under the date
		$columns = [
			'cb'           => '<input type="checkbox" />', // Render a checkbox instead of text.
			'title'        => _x( 'Email', 'Column label', 'groundhogg' ),
			'versions'     => _x( 'Versions', 'Column label', 'groundhogg' ),
			'campaigns'    => _x( 'Campaigns', 'Column label', 'groundhogg' ),
			'used_in'      => _x( 'Used in', 'Column label', 'groundhogg' ),
			'last_updated' => _x( 'Updated', 'Column label', 'groundhogg' ),
		];

        if ( $this->view_is( 'global-blocks' ) ){
            unset( $columns['campaigns'] );
            unset( $columns['used_in'] );
        }

		// templates and global blocks can't have versions
		if ( ! $this->shows_versions() || $this->view_is( 'template' ) || $this->view_is( 'global-blocks' ) ) {
			unset( $columns['versions'] );
		}

		return apply_filters( 'wpgh_email_columns', $columns );
	}

	/**
	 * Whether the site is in more than one language, so emails can have a version in each
	 *
	 * @return bool
	 */
	protected function shows_languages(): bool {
		return Email_Variations::supported() && count( Multilingual::get_site_languages() ) > 1;
	}

	/**
	 * Whether there's anything for the versions column: the site is in more than one language, or some email has
	 * versions, like for an A/B test
	 *
	 * @return bool
	 */
	protected function shows_versions(): bool {

		static $has_versions = null;

		if ( $this->shows_languages() ) {
			return true;
		}

		if ( $has_versions === null ) {
			$query = new Table_Query( 'emails' );
			$query->where()->greaterThan( 'parent_id', 0 );
			$has_versions = Email_Variations::supported() && $query->count() > 0;
		}

		return $has_versions;
	}

	/**
	 * Whether the versions column is on the screen, not taken out or hidden with Screen Options
	 *
	 * @return bool
	 */
	protected function versions_column_is_shown(): bool {
		[ $columns, $hidden ] = $this->get_column_info();

		return isset( $columns['versions'] ) && ! in_array( 'versions', (array) $hidden, true );
	}

	/**
	 * A short code for a language, like FR, from the multilingual plugin's slug or else the locale's language. When
	 * two of the languages shown share a language, like fr_FR and fr_CA, they get their locale, like FR-CA.
	 *
	 * @param string   $locale
	 * @param string[] $locales all the languages shown with it
	 *
	 * @return string
	 */
	protected function language_code( string $locale, array $locales ): string {

		$slug = Multilingual::get_language_slug( $locale );

		if ( ! $slug ) {
			$language  = Email_Variations::language_of( $locale );
			$languages = array_count_values( array_map( [ Email_Variations::class, 'language_of' ], $locales ) );
			$slug      = ( $languages[ $language ] ?? 0 ) > 1 ? str_replace( '_', '-', $locale ) : $language;
		}

		return strtoupper( $slug );
	}

	/**
	 * The language a version is written in
	 *
	 * @param Email $variation
	 *
	 * @return string its locale, or '' when it isn't a language version
	 */
	protected function version_locale( Email $variation ): string {
		return Multilingual::sanitize_locale( $variation->get_meta( Email_Variations::LOCALE_KEY ) );
	}

	/**
	 * The email's versions: a code for each language, a letter for each version in its A/B test, and the
	 * rest, for filter audiences, by title
	 *
	 * @param Email $email
	 *
	 * @return string
	 */
	protected function column_versions( $email ) {

		// a language version works without a multilingual plugin, from the contact's language, so it gets a code too
		$html = $this->languages_line( $email );

		$html .= $this->ab_test_line( $email );

		$default = Multilingual::get_default_locale();

		// the ones that aren't a test's, or a language's with a code (the default language's has none)
		$others = array_filter( $email->get_variations(), function ( Email $variation ) use ( $default ) {
			$locale = $this->version_locale( $variation );

			return ! Email_Variations::is_test( $variation ) && ( ! $locale || $locale === $default );
		} );

		if ( ! empty( $others ) ) {
			$links = array_map( function ( Email $variation ) {
				return html()->e( 'a', [ 'href' => $variation->admin_link() ], esc_html( $variation->get_title() ) );
			}, $others );

			$html .= $this->version_line( 'groups', __( 'Audiences', 'groundhogg' ), html()->e( 'span', [ 'class' => 'gh-email-audiences' ], implode( ', ', $links ) ) );
		}

		return $html;
	}

	/**
	 * A line of the versions column: an icon for the kind of versions, which names them in a tooltip, then the versions
	 *
	 * @param string $icon    a dashicon, without the dashicons- prefix
	 * @param string $label   the kind of versions, like Languages
	 * @param string $content the versions' html
	 *
	 * @return string
	 */
	protected function version_line( string $icon, string $label, string $content ): string {
		return html()->e( 'div', [ 'class' => 'gh-email-version-line' ], [
			html()->e( 'span', [ 'class' => 'gh-email-version-kind' ], [
				html()->e( 'span', [ 'class' => 'dashicons dashicons-' . $icon, 'aria-hidden' => 'true' ], '' ),
				html()->e( 'span', [ 'class' => 'screen-reader-text' ], esc_html( $label ) ),
				$this->version_tooltip( $label ),
			] ),
			$content,
		] );
	}

	/**
	 * One code for each of the site's languages and the email's language versions: a link to the email's version in
	 * it, or greyed out when there's none
	 *
	 * @param Email $email
	 *
	 * @return string
	 */
	protected function languages_line( Email $email ): string {

		$versions = [];

		foreach ( $email->get_variations() as $variation ) {
			$locale = $this->version_locale( $variation );

			if ( $locale ) {
				$versions[ $locale ] = $variation;
			}
		}

		$default = Multilingual::get_default_locale();
		$locales = array_unique( array_merge( Multilingual::get_site_locales(), array_keys( $versions ) ) );
		$items   = [];

		foreach ( $locales as $locale ) {

			// the email itself is in the default language
			if ( $locale === $default ) {
				continue;
			}

			$name = Multilingual::get_locale_name( $locale ) ?: $locale;
			$code = esc_html( $this->language_code( $locale, $locales ) );

			if ( ! isset( $versions[ $locale ] ) ) {
				// the name can be the language's own, like Français, so it stands apart from the rest of the label
				/* translators: %s: a language, like Français */
				$label   = sprintf( __( '%s: no version yet', 'groundhogg' ), $name );
				$items[] = html()->e( 'span', [
					'class'      => 'gh-email-version is-muted',
					'aria-label' => $label,
				], $code . $this->version_tooltip( $label ) );
				continue;
			}

			$version = $versions[ $locale ];

			/* translators: %s: a language, like Français */
			$label = $version->is_draft() ? sprintf( __( '%s (draft)', 'groundhogg' ), $name ) : $name;

			$items[] = html()->e( 'a', [
				'class'      => 'gh-email-version' . ( $version->is_draft() ? ' is-draft' : '' ),
				'href'       => $version->admin_link(),
				'aria-label' => $label,
			], $code . $this->version_tooltip( $label ) );
		}

		// a site in one language with no language versions of this email
		if ( empty( $items ) ) {
			return '';
		}

		return $this->version_line( 'translation', __( 'Languages', 'groundhogg' ), html()->e( 'span', [ 'class' => 'gh-email-versions' ], implode( '', $items ) ) );
	}

	/**
	 * The tooltip a version's code or letter shows on hover. Screen readers get the same text from its aria-label.
	 *
	 * @param string $label
	 *
	 * @return string
	 */
	protected function version_tooltip( string $label ): string {
		return html()->e( 'span', [ 'class' => 'gh-tooltip top', 'aria-hidden' => 'true' ], esc_html( $label ) );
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
		$sortable_columns = [
			'title'        => [ 'title', false ],
			'last_updated' => [ 'last_updated', false ],
		];

		return apply_filters( 'wpgh_email_sortable_columns', $sortable_columns );
	}

	public function extra_tablenav( $which ) {
		if ( $this->get_view() !== 'trash' ) {
			return;
		}
		?>
        <div class="alignleft gh-actions">
            <a class="button danger" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=gh_emails&view=trash&action=empty_trash' ) ), 'empty_trash' ); ?>">
                <?php esc_html_e( 'Empty Trash', 'groundhogg' ); ?>
            </a>
        </div>
		<?php
	}

	protected function parse_item( $item ) {
		return new Email( $item );
	}

	/**
	 * @param $email Email
	 *
	 * @return string
	 */
	protected function column_title( $email ) {

		$subject = $email->get_title();
		$editUrl = $email->admin_link();

		if ( $this->get_view() === 'trash' ) {
			return "<strong class='row-title'>{$subject}</strong>";
		}

		row_item_locked_text( $email );

		$html = "<strong>";

		$html .= "<a class='row-title' href='$editUrl'>{$subject}</a>";

		if ( $email->is_draft() && ! $this->view_is( 'draft' ) ) {
			$html .= " &#x2014; " . "<span class='post-state'>" . esc_html__( 'Draft' , 'groundhogg' ) . "</span>";
		}

		if ( $email->is_template() && ! $this->view_is( 'template' ) ) {
			$html .= " &#x2014; " . "<span class='post-state'>" . esc_html__( 'Template', 'groundhogg' ) . "</span>";
		}

		if ( $email->get_message_type() === 'global_block' && ! $this->view_is( 'global-blocks' ) ) {
			$html .= " &#x2014; " . "<span class='post-state'>" . esc_html__( 'Global Block', 'groundhogg' ) . "</span>";
		}

		$html .= "</strong>";

		// what used to be columns of their own, global blocks aren't sent so they have neither
		if ( $email->get_message_type() !== 'global_block' ) {
			$profile = $email->get_from_profile();

			// a profile that's gone, like a user's who isn't an owner anymore, is sent from the default one
			$profile_key = key_exists( $email->from_profile, get_sender_profiles() ) ? $email->from_profile : 'default';

			// the sender filters the list to the emails sent from them, in the same view
			$from = html()->e( 'a', [
				'href' => add_query_arg( array_filter( [
					'view'         => $this->get_view(),
					'from_profile' => $profile_key,
				] ), $this->get_page_url() ),
			], esc_html( $profile['display'] ) );

			$subject = trim( $email->get_subject_line() );
			// like an inbox shows it
			$html .= html()->e( 'div', [ 'class' => 'gh-email-meta' ], $subject !== '' ? esc_html( $subject ) : esc_html__( '(no subject)', 'groundhogg' ) );
			/* translators: %s: who the email is from, like Jane Doe <jane@example.com> */
			$html .= html()->e( 'div', [ 'class' => 'gh-email-meta' ], sprintf( esc_html__( 'From %s', 'groundhogg' ), $from ) );
		}

		// Variations aren't listed on their own, they're opened from their email. They're in the versions column, or
		// here when it isn't there.
		if ( ! $this->versions_column_is_shown() ) {
			$html .= $this->column_versions( $email );
		}

		return $html;
	}

	/**
	 * The email's A/B test, one letter per version: A for the email itself, then B, C... for its test versions in the
	 * order they were added, like their default titles. Hovering a letter shows the version's title and its share of
	 * the test, or which one won.
	 *
	 * @param Email $email
	 *
	 * @return string
	 */
	protected function ab_test_line( Email $email ): string {

		$tests = Email_Variations::get_tests( $email );

		if ( empty( $tests ) ) {
			return '';
		}

		$winner = Email_Variations::get_winner_id( $email );
		$items  = [];

		// the email's share is what the test versions leave
		$versions = array_merge( [ $email ], $tests );
		$shares   = [ $email->get_id() => 100 - array_sum( array_map( [ Email_Variations::class, 'get_weight' ], $tests ) ) ];

		foreach ( $tests as $test ) {
			$shares[ $test->get_id() ] = Email_Variations::get_weight( $test );
		}

		foreach ( $versions as $i => $version ) {

			$is_email  = $i === 0;
			$is_winner = $winner === $version->get_id();
			$letter    = chr( 65 + min( 25, $i ) );
			$about     = [ $is_email ? __( 'This email', 'groundhogg' ) : $version->get_title() ];

			if ( $is_winner ) {
				$about[] = __( 'the winner', 'groundhogg' );
			} else if ( ! $winner ) {
				/* translators: %d: a percentage */
				$about[] = sprintf( __( '%d%% of the test', 'groundhogg' ), $shares[ $version->get_id() ] );
			}

			if ( $version->is_draft() ) {
				$about[] = __( 'draft', 'groundhogg' );
			}

			$label = implode( ', ', $about );
			$atts  = [
				// the ones that lost are greyed out
				'class'      => 'gh-email-version' . ( $version->is_draft() ? ' is-draft' : '' ) . ( $is_winner ? ' is-winner' : '' ) . ( $winner && ! $is_winner ? ' is-muted' : '' ),
				'aria-label' => $label,
			];

			// the email's own letter isn't a link, it's the row
			if ( ! $is_email ) {
				$atts['href'] = $version->admin_link();
			}

			$items[] = html()->e( $is_email ? 'span' : 'a', $atts, $letter . $this->version_tooltip( $label ) );
		}

		return $this->version_line( 'randomize', __( 'A/B test', 'groundhogg' ), html()->e( 'span', [ 'class' => 'gh-email-versions' ], implode( '', $items ) ) );
	}

	/**
	 * @param $email Email
	 *
	 * @return mixed
	 */
	protected function column_subject( $email ) {
		return $email->get_subject_line();
	}

	/**
	 * @param $email Email
	 *
	 * @return string
	 */
	protected function column_from_user( $email ) {

        $profile = $email->get_from_profile();

		return esc_html( $profile['display'] );
	}

	/**
	 * @param $email Email
	 *
	 * @return string
	 */
	protected function column_author( $email ) {
		$user = get_userdata( intval( ( $email->get_author_id() ) ) );
		if ( ! $user ) {
			return esc_html__( 'Unknown', 'groundhogg' );
		}
		$from_user = esc_html( $user->display_name );
		// in the same view, like the sender under the title
		$queryUrl = add_query_arg( array_filter( [
			'view'   => $this->get_view(),
			'author' => $email->get_author_id(),
		] ), $this->get_page_url() );

		return html()->e( 'a', [ 'href' => $queryUrl ], $from_user );
	}

	/**
	 * @param $email Email
	 *
	 * @return string
	 */
	protected function column_date_created( $email ) {
		$ds_time = Plugin::$instance->utils->date_time->convert_to_utc_0( strtotime( $email->get_date_created() ) );

		return scheduled_time_column( $ds_time, false, false, false );
	}

	/**
	 * @param $email Email
	 *
	 * @return string
	 */
	protected function column_last_updated( $email ) {
		$ds_time = Plugin::$instance->utils->date_time->convert_to_utc_0( strtotime( $email->get_last_updated() ) );

		// the author, which used to be a column of its own
		return scheduled_time_column( $ds_time, false, false, false ) . html()->e( 'div', [ 'class' => 'gh-email-meta' ], sprintf(
			/* translators: %s: a link to the emails by the email's author */
			esc_html__( 'by %s', 'groundhogg' ),
			$this->column_author( $email )
		) );
	}

	/**
	 * Show the list of funnels that the email is being used in
	 *
	 * @param Email $email
	 *
	 * @return string
	 */
	protected function column_funnels( $email ) {

		$stepQuery  = new Table_Query( 'steps' );
		$meta_alias = $stepQuery->joinMeta( 'email_id' );
		$stepQuery->where( 'step_type', 'send_email' );
		$stepQuery->where()->notEquals( 'step_status', 'archived' );
		$stepQuery->setSelect( 'step_type', [ "$meta_alias.meta_value", 'email_id' ], 'funnel_id' );

		$funnelQuery = new Table_Query( 'funnels' );
		$join        = $funnelQuery->addJoin( 'LEFT', $stepQuery );
		$join->onColumn( 'funnel_id' );

		$funnelQuery->where( 'email_id', $email->ID );
		$funnelQuery->setGroupby( 'ID' );

		$funnels = $funnelQuery->get_objects( Funnel::class );

		return implode( ', ', array_map( function ( $funnel ) {
			return html()->e( 'a', [
				'href' => $funnel->admin_link()
			], $funnel->get_title() );
		}, $funnels ) );
	}

	/**
	 * The most broadcasts the used in panel lists, newest first
	 */
	const USED_IN_BROADCASTS = 20;

	/**
	 * Where the email is sent from: the flows with a step that sends it, and its broadcasts that aren't cancelled
	 *
	 * @param Email $email
	 *
	 * @return array flows => [ title, url, active, steps => [ title, url ] ], broadcasts => [ when, status, url ],
	 *               broadcast_count
	 */
	protected function get_usage( Email $email ): array {

		$steps = new Table_Query( 'steps' );
		$alias = $steps->joinMeta( 'email_id' );
		$steps->setOrderby( [ 'funnel_id', 'ASC' ], [ 'step_order', 'ASC' ] );
		$steps->where()
		      ->equals( 'step_type', 'send_email' )
		      ->notEquals( 'step_status', 'archived' )
		      ->equals( "$alias.meta_value", $email->get_id() );

		$flows = [];

		foreach ( $steps->get_objects( Step::class ) as $step ) {

			$funnel_id = $step->get_funnel_id();

			if ( ! isset( $flows[ $funnel_id ] ) ) {
				$funnel = new Funnel( $funnel_id );

				if ( ! $funnel->exists() ) {
					continue;
				}

				$flows[ $funnel_id ] = [
					'title'  => $funnel->get_title(),
					'url'    => $funnel->admin_link(),
					'active' => $funnel->get_status() === 'active',
					'steps'  => [],
				];
			}

			$flows[ $funnel_id ]['steps'][] = [
				'title' => $step->get_title() ?: __( 'Send email', 'groundhogg' ),
				'url'   => $step->admin_link(),
			];
		}

		$broadcasts = new Table_Query( 'broadcasts' );
		$broadcasts->where()
		           ->equals( 'object_type', 'email' )
		           ->equals( 'object_id', $email->get_id() )
		           ->notEquals( 'status', 'cancelled' );

		// count() sets its own select, so the columns are set after
		$count = $broadcasts->count();

		$broadcasts->setSelect( 'ID', 'status', 'send_time' )
		           ->setOrderby( [ 'send_time', 'DESC' ] )
		           ->setLimit( self::USED_IN_BROADCASTS );

		$statuses = [
			'pending'   => __( 'Scheduling', 'groundhogg' ),
			'scheduled' => __( 'Scheduled', 'groundhogg' ),
			'sending'   => __( 'Sending', 'groundhogg' ),
			'sent'      => __( 'Sent', 'groundhogg' ),
		];

		$sent = [];

		foreach ( $count ? $broadcasts->get_results() : [] as $row ) {

			// the report once it's going out, the scheduled broadcasts before
			$has_report = in_array( $row->status, [ 'sending', 'sent' ], true );

			$sent[] = [
				'when'   => wp_date( \Groundhogg\get_date_time_format(), absint( $row->send_time ) ),
				'status' => $statuses[ $row->status ] ?? $row->status,
				'url'    => $has_report
					? admin_page_url( 'gh_reporting', [ 'tab' => 'broadcasts', 'broadcast' => absint( $row->ID ) ] )
					: admin_page_url( 'gh_broadcasts', [ 'status' => 'scheduled', 'layout' => 'table' ] ),
			];
		}

		return [
			'flows'           => array_values( $flows ),
			'broadcasts'      => $sent,
			'broadcast_count' => $count,
		];
	}

	/**
	 * How many flows and broadcasts send the email, which opens a panel with links to each
	 *
	 * @param Email $email
	 *
	 * @return string
	 */
	protected function column_used_in( $email ) {

		$usage = $this->get_usage( $email );
		$lines = [];

		if ( ! empty( $usage['flows'] ) ) {
			/* translators: %s: how many flows */
			$lines[] = sprintf( _n( '%s flow', '%s flows', count( $usage['flows'] ), 'groundhogg' ), number_format_i18n( count( $usage['flows'] ) ) );
		}

		if ( $usage['broadcast_count'] ) {
			/* translators: %s: how many broadcasts */
			$lines[] = sprintf( _n( '%s broadcast', '%s broadcasts', $usage['broadcast_count'], 'groundhogg' ), number_format_i18n( $usage['broadcast_count'] ) );
		}

		if ( empty( $lines ) ) {
			return '';
		}

		return html()->e( 'button', [
			'type'       => 'button',
			'class'      => 'button-link gh-email-used-in',
			// the lines are on their own, which reads as one word
			'aria-label' => implode( ', ', $lines ),
			'data-title' => $email->get_title(),
			'data-usage' => wp_json_encode( $usage ),
		], implode( '<br>', array_map( 'esc_html', $lines ) ) );
	}

	/**
	 * @param Email $email
	 */
	protected function column_campaigns( $email ) {
		$campaigns = $email->get_related_objects( 'campaign' );

		return implode( ', ', array_map( function ( $campaign ) {
			return html()->e( 'a', [
				'href' => add_query_arg( [
					'related' => [ 'ID' => $campaign->ID, 'type' => 'campaign' ]
                    // phpcs:ignore WordPress.Security -- esc_url() is used downstream
				], get_request_uri() ),
			], $campaign->get_name() );
		}, $campaigns ) );
	}

	/**
	 * For more detailed insight into how columns are handled, take a look at
	 * WP_List_Table::single_row_columns()
	 *
	 * @param object $email       A singular item (one full row's worth of data).
	 * @param string $column_name The name/slug of the column to be processed.
	 *
	 * @return string Text or HTML to be placed inside the column <td>.
	 */
	protected function column_default( $email, $column_name ) {

		do_action( 'wpgh_email_custom_column', $email, $column_name );

		return '';
	}

	/**
	 * Get an associative array ( option_name => option_title ) with the list
	 * of bulk steps available on this table.
	 *
	 * @return array An associative array containing all the bulk steps.
	 */
	protected function get_bulk_actions() {

		$actions = [];

		switch ( $this->get_view() ) {
			default:
				// opens the bulk edit beside the table, which adds to and removes from campaigns too
				$actions['bulk_edit'] = _x( 'Edit', 'List table bulk action', 'groundhogg' );
				$actions['trash']     = _x( 'Trash', 'List table bulk action', 'groundhogg' );
				break;
			case 'trash':
				$actions['delete']  = _x( 'Delete Permanently', 'List table bulk action', 'groundhogg' );
				$actions['restore'] = _x( 'Restore', 'List table bulk action', 'groundhogg' );
				break;
			case 'global-blocks':
				$actions['delete'] = _x( 'Delete', 'List table bulk action', 'groundhogg' );
				break;
		}

		return apply_filters( 'wpgh_email_bulk_actions', $actions );
	}

	function get_table_id() {
		return 'emails_table';
	}

	function get_db() {
		return get_db( 'emails' );
	}

	/**
	 * @param $item Email
	 * @param $column_name
	 * @param $primary
	 *
	 * @return array
	 */
	/**
	 * The row action that opens the email in the quick edit beside the table, also in a new tab
	 *
	 * @param Email $email
	 *
	 * @return array
	 */
	protected function quick_edit_action( Email $email ) {
		return [
			'class'     => 'quick-edit',
			'display'   => esc_html__( 'Quick edit', 'groundhogg' ),
			'url'       => admin_page_url( 'gh_emails', array_filter( [
				'view'       => $this->get_view(),
				'quick_edit' => $email->get_id(),
			] ) ),
			'linkProps' => [
				'class'   => 'quick-edit-email',
				'data-id' => $email->get_id(),
			],
		];
	}

	protected function get_row_actions( $item, $column_name, $primary ) {

		$actions = [];

		switch ( $this->get_view() ) {
			default:
				$actions[] = [ 'class' => 'edit', 'display' => esc_html__( 'Edit' , 'groundhogg' ), 'url' => $item->admin_link() ];
				$actions[] = $this->quick_edit_action( $item );
				$actions[] = [ 'class' => 'gh-email-preview', 'display' => esc_html__( 'Preview' , 'groundhogg' ), 'url' => '#gh-email-preview/' . $item->get_id() ];
				$actions[] = [
					'class'   => 'duplicate',
					'display' => esc_html__( 'Duplicate' , 'groundhogg' ),
					'url'     => action_url( 'duplicate', [ 'email' => $item->get_id() ] )
				];
				$actions[] = [
					'class'   => 'trash',
					'display' => esc_html__( 'Trash' , 'groundhogg' ),
					'url'     => action_url( 'trash', [ 'email' => $item->get_id() ] )
				];
				break;
			case 'trash':
				$actions[] = [
					'class'   => 'restore',
					'display' => esc_html__( 'Restore' , 'groundhogg' ),
					'url'     => action_url( 'restore', [ 'email' => $item->get_id() ] )
				];
				$actions[] = [
					'class'   => 'trash',
					'display' => esc_html__( 'Delete' , 'groundhogg' ),
					'url'     => action_url( 'delete', [ 'email' => $item->get_id() ] )
				];
				break;
			case 'global-blocks':
				$actions[] = [ 'class' => 'edit', 'display' => esc_html__( 'Edit', 'groundhogg' ), 'url' => $item->admin_link() ];
				$actions[] = $this->quick_edit_action( $item );
				$actions[] = [ 'class' => 'gh-email-preview', 'display' => esc_html__( 'Preview', 'groundhogg' ), 'url' => '#gh-email-preview/' . $item->get_id() ];
				$actions[] = [
					'class'   => 'trash',
					'display' => esc_html__( 'Delete', 'groundhogg' ),
					'url'     => action_url( 'delete', [ 'email' => $item->get_id() ] )
				];
				break;
		}

		return $actions;
	}

	protected function get_views_setup() {
		return [
			[
				'view'    => '',
				'display' => esc_html__( 'All' , 'groundhogg' ),
				'query'   => [ 'status' => [ 'ready', 'draft' ] ],
			],
			[
				'view'    => 'ready',
				'display' => esc_html__( 'Ready', 'groundhogg' ),
				'query'   => [ 'status' => 'ready' ],
			],
			[
				'view'    => 'template',
				'display' => esc_html__( 'Templates', 'groundhogg' ),
				'query'   => [ 'is_template' => 1, 'status' => [ 'ready', 'draft' ] ],
			],
			[
				'view'    => 'draft',
				'display' => esc_html__( 'Drafts' , 'groundhogg' ),
				'query'   => [ 'status' => 'draft' ],
			],
			[
				'view'    => 'marketing',
				'display' => \Groundhogg_Email_Services::message_type_labels( \Groundhogg_Email_Services::MARKETING ),
				'query'   => [ 'message_type' => 'marketing', 'status' => [ 'ready', 'draft' ] ],
			],
			[
				'view'    => 'transactional',
				'display' => \Groundhogg_Email_Services::message_type_labels( \Groundhogg_Email_Services::TRANSACTIONAL ),
				'query'   => [ 'message_type' => 'transactional', 'status' => [ 'ready', 'draft' ] ],
			],
			[
				'view'    => 'blocks',
				'display' => esc_html__( 'Block Editor', 'groundhogg' ),
				'query'   => [
					'meta_query' => [
						[
							'key'     => 'blocks',
							'value'   => 1,
							'compare' => '='
						]
					],
					'status'     => [ 'ready', 'draft' ]
				],
			],
			[
				'view'    => 'html',
				'display' => esc_html__( 'HTML', 'groundhogg' ),
				'query'   => [
					'meta_query' => [
						[
							'key'     => 'type',
							'value'   => 'html',
							'compare' => '='
						]
					],
					'status'     => [ 'ready', 'draft' ]
				],
			],
//			[
//				'view'    => 'unused',
//				'display' => esc_html__( 'Unused', 'groundhogg' ),
//				'query'   => [
//					'unused' => true
//				],
//			],
			[
				'view'    => 'global-blocks',
				'display' => esc_html__( 'Global Blocks', 'groundhogg' ),
				'query'   => [ 'message_type' => 'global_block', 'status' => 'global' ],
			],
			[
				'view'    => 'trash',
				'display' => esc_html__( 'Trash', 'groundhogg' ),
				'query'   => [ 'status' => 'trash' ],
			]
		];
	}

	function get_default_query() {
		return [
			'select' => [
				'ID',
				'subject',
				'title',
				'pre_header',
				'message_type',
				'author',
				'from_profile',
				'from_user',
				'status',
				'is_template',
				'last_updated',
				'date_created',
			]
		];
	}
}
