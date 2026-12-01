<?php

namespace Groundhogg\Abilities\Contacts;

use Groundhogg\Abilities\Ability;
use Groundhogg\Abilities\Schemas\Segment_Schema;
use Groundhogg\Contact_Query;
use Groundhogg\Saved_Searches;
use WP_Error;
use function Groundhogg\admin_page_url;
use function Groundhogg\sanitize_query_url_params;

/**
 * Saves a contact segment as a saved search (Contacts > Saved Searches in the admin), stored the
 * same way the contacts screen stores one: `filters` and `exclude_filters` in the Filters DSL, so
 * it opens and can be edited there. The segment is described with the shared Segment_Schema params.
 *
 * With the `id` of an existing saved search it updates that one instead, like a PUT: the segment
 * params given replace its filters as a whole. Without any segment params only the name changes.
 *
 * `search` is left out of the input, because free-text search has no Filters equivalent and
 * Segment_Schema::to_filters() drops it, which would save a wider segment than the one asked for.
 */
class Create_Saved_Search extends Ability {

	protected const NAME     = 'groundhogg/create-saved-search';
	protected const CATEGORY = 'groundhogg-contacts';

	// The same as the /searches REST routes
	protected const CAPABILITY        = 'add_contacts';
	protected const UPDATE_CAPABILITY = 'manage_options';

	protected function get_args(): array {

		return [
			'label'       => __( 'Create Or Update Saved Search', 'groundhogg' ),
			'description' => __( 'Save a segment of contacts as a saved search (Contacts > Saved Searches in the admin), so it can be reused by name. Describe the segment with the same params as groundhogg/search-contacts, apart from the free-text search param. A saved search is dynamic: contacts join and leave it as they start or stop matching. Use the returned id as the saved_search param of groundhogg/search-contacts, groundhogg/send-email-broadcast and other abilities that take a segment. To change an existing saved search, pass its id: the segment params you give replace all of its filters, so give the whole segment again, not only what changed. Broadcasts, flows and other saved searches that use it follow the change. Run groundhogg/search-contacts first when you want to check who matches.', 'groundhogg' ),

			'input_schema' => [
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array_merge( self::segment_properties(), [
					'id'   => [
						'type'        => 'string',
						'description' => __( 'The id of an existing saved search to update, from groundhogg/list-saved-searches. Omit to create a new one. Updating needs permission to manage settings.', 'groundhogg' ),
					],
					'name' => [
						'type'        => 'string',
						'description' => __( 'The name of the saved search, e.g. "Customers who opened an email in the last 30 days". Required for a new one. With id, renames it, or omit to keep its name. A name already used by another saved search is refused.', 'groundhogg' ),
					],
				] ),
			],

			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'id'            => [
						'type'        => 'string',
						'description' => __( 'Pass this as the saved_search param of an ability that takes a segment.', 'groundhogg' ),
					],
					'name'          => [
						'type' => 'string',
					],
					'created'       => [
						'type'        => 'boolean',
						'description' => __( 'True for a new saved search, false when an existing one was updated.', 'groundhogg' ),
					],
					'contact_count' => [
						'type'        => 'integer',
						'description' => __( 'How many contacts match right now.', 'groundhogg' ),
					],
					'admin_url'     => [
						'type'        => 'string',
						'description' => __( 'The saved search on the contacts screen.', 'groundhogg' ),
					],
				],
			],
		];
	}

	/**
	 * The segment params without `search`, which can't be saved as a filter
	 *
	 * @return array
	 */
	protected static function segment_properties(): array {

		$properties = Segment_Schema::properties();

		unset( $properties['search'], $properties['exclude_segment']['properties']['search'] );

		return $properties;
	}

	/**
	 * Changing a saved search someone else made takes more than adding one, as it does over REST
	 *
	 * @param mixed $input
	 *
	 * @return bool
	 */
	public function can_execute( $input = null ) {

		if ( ! empty( ( (array) $input )['id'] ) ) {
			return current_user_can( static::UPDATE_CAPABILITY );
		}

		return parent::can_execute( $input );
	}

	public function __invoke( $input ) {

		$input    = (array) $input;
		$searches = Saved_Searches::instance();

		$id       = (string) ( $input['id'] ?? '' );
		$existing = false;

		if ( $id !== '' ) {

			$existing = $searches->get( $id );

			if ( ! $existing ) {
				return new WP_Error(
					'groundhogg_unknown_saved_search',
					__( 'No saved search has this id. See groundhogg/list-saved-searches, or omit id to create a new one.', 'groundhogg' )
				);
			}
		}

		$name = sanitize_text_field( $input['name'] ?? '' );

		if ( $name === '' && $existing ) {
			$name = $existing['name'] ?? '';
		}

		if ( $name === '' ) {
			return new WP_Error( 'groundhogg_missing_name', __( 'A saved search needs a name.', 'groundhogg' ) );
		}

		unset( $input['id'], $input['name'] );

		foreach ( $searches->get_all() as $search ) {

			if ( ( $search['id'] ?? '' ) === $id ) {
				continue;
			}

			if ( strcasecmp( trim( $search['name'] ?? '' ), $name ) === 0 ) {
				return new WP_Error(
					'groundhogg_saved_search_exists',
					/* translators: %s: the ID of a saved search */
					sprintf( __( 'A saved search with this name already exists, with the id %s. Use that one, pass it as id to update it, or pick another name.', 'groundhogg' ), $search['id'] ?? '' )
				);
			}
		}

		// With an id and no segment params, it's only being renamed
		if ( $existing && empty( $input ) ) {
			$query = (array) ( $existing['query'] ?? [] );
		} else {

			$query = $this->build_query( $input, $id );

			if ( is_wp_error( $query ) ) {
				return $query;
			}
		}

		// Counted before it's saved, so a search that can't run is never stored
		try {
			$count = ( new Contact_Query( $query ) )->count();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'groundhogg_invalid_segment', $e->getMessage() );
		}

		if ( $existing ) {
			$searches->update( $id, [
				'name'  => $name,
				'query' => $query,
			] );
		} else {

			$id = uniqid( sanitize_key( sanitize_title( $name ) ) . '-' );

			$searches->add( $id, [
				'name'  => $name,
				'id'    => $id,
				'query' => $query,
			] );
		}

		$saved = $searches->get( $id );

		if ( ! $saved || ( $saved['query'] ?? null ) !== $query || ( $saved['name'] ?? '' ) !== $name ) {
			return new WP_Error( 'groundhogg_saved_search_failed', __( 'The saved search could not be saved.', 'groundhogg' ) );
		}

		return [
			'id'            => $id,
			'name'          => $name,
			'created'       => ! $existing,
			'contact_count' => (int) $count,
			'admin_url'     => admin_page_url( 'gh_contacts', [ 'saved_search' => $id ] ),
		];
	}

	/**
	 * The query to store for a segment, in the shape a search saved from the contacts screen has
	 *
	 * @param array  $input the segment params
	 * @param string $id    the saved search being updated, if any
	 *
	 * @return array|WP_Error
	 */
	protected function build_query( array $input, string $id = '' ) {

		$searches = Saved_Searches::instance();

		// A saved search can be built on another one, but only one that exists. A missing one is ignored
		// by Contact_Query, which would leave the search matching more contacts than it should.
		foreach ( [ $input['saved_search'] ?? '', $input['exclude_segment']['saved_search'] ?? '' ] as $other ) {
			if ( $other && ! $searches->has( $other ) ) {
				return new WP_Error(
					'groundhogg_unknown_saved_search',
					__( 'The saved_search to build on was not found. See groundhogg/list-saved-searches.', 'groundhogg' )
				);
			}
		}

		$filters = Segment_Schema::to_filters( $input );

		if ( is_wp_error( $filters ) ) {
			return $filters;
		}

		$exclude_filters = [];

		if ( ! empty( $input['exclude_segment'] ) && is_array( $input['exclude_segment'] ) ) {

			$exclude_filters = Segment_Schema::to_filters( $input['exclude_segment'] );

			if ( is_wp_error( $exclude_filters ) ) {
				return $exclude_filters;
			}
		}

		if ( empty( $filters ) && empty( $exclude_filters ) ) {
			return new WP_Error(
				'groundhogg_no_filters',
				__( 'Give at least one segment param, like tags_include, optin_status or email_activity. A saved search without filters would match every contact.', 'groundhogg' )
			);
		}

		$query = sanitize_query_url_params( [
			'filters'         => $filters,
			'exclude_filters' => $exclude_filters,
		] );

		// Running a saved search that leads back to itself would never finish
		if ( $id !== '' && self::builds_on( $query, $id ) ) {
			return new WP_Error(
				'groundhogg_saved_search_loop',
				__( 'A saved search can\'t be built on itself, or on a saved search that is built on it.', 'groundhogg' )
			);
		}

		return $query;
	}

	/**
	 * Whether a query uses the given saved search, directly or through the saved searches it uses
	 *
	 * @param array    $query
	 * @param string   $id
	 * @param string[] $seen saved searches already looked into
	 *
	 * @return bool
	 */
	protected static function builds_on( array $query, string $id, array &$seen = [] ): bool {

		foreach ( self::referenced_searches( $query ) as $other ) {

			if ( $other === $id ) {
				return true;
			}

			if ( in_array( $other, $seen, true ) ) {
				continue;
			}

			$seen[] = $other;

			$search = Saved_Searches::instance()->get( $other );

			if ( $search && self::builds_on( (array) ( $search['query'] ?? [] ), $id, $seen ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The saved searches a query, or any part of one, refers to: saved_search filters at any depth, and
	 * the saved_search query var of a search saved before filters
	 *
	 * @param mixed $value
	 *
	 * @return string[]
	 */
	protected static function referenced_searches( $value ): array {

		if ( ! is_array( $value ) ) {
			return [];
		}

		$found = [];

		if ( ( $value['type'] ?? '' ) === 'saved_search' && ! empty( $value['search'] ) && is_scalar( $value['search'] ) ) {
			$found[] = (string) $value['search'];
		}

		if ( ! empty( $value['saved_search'] ) && is_scalar( $value['saved_search'] ) ) {
			$found[] = (string) $value['saved_search'];
		}

		foreach ( $value as $child ) {
			if ( is_array( $child ) ) {
				array_push( $found, ...self::referenced_searches( $child ) );
			}
		}

		return $found;
	}
}
