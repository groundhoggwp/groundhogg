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
 * `search` is left out of the input, because free-text search has no Filters equivalent and
 * Segment_Schema::to_filters() drops it, which would save a wider segment than the one asked for.
 */
class Create_Saved_Search extends Ability {

	protected const NAME       = 'groundhogg/create-saved-search';
	protected const CATEGORY   = 'groundhogg-contacts';
	protected const CAPABILITY = 'add_contacts'; // same as POST /searches

	protected function get_args(): array {

		return [
			'label'       => __( 'Create Saved Search', 'groundhogg' ),
			'description' => __( 'Save a segment of contacts as a saved search (Contacts > Saved Searches in the admin), so it can be reused by name. Describe the segment with the same params as groundhogg/search-contacts, apart from the free-text search param. A saved search is dynamic: contacts join and leave it as they start or stop matching. Use the returned id as the saved_search param of groundhogg/search-contacts, groundhogg/send-email-broadcast and other abilities that take a segment. Run groundhogg/search-contacts first when you want to check who matches.', 'groundhogg' ),

			'input_schema' => [
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => [ 'name' ],
				'properties'           => array_merge( self::segment_properties(), [
					'name' => [
						'type'        => 'string',
						'minLength'   => 1,
						'description' => __( 'The name of the saved search, e.g. "Customers who opened an email in the last 30 days". A name already used by another saved search is refused.', 'groundhogg' ),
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

	public function __invoke( $input ) {

		$input = (array) $input;
		$name  = sanitize_text_field( $input['name'] ?? '' );

		if ( $name === '' ) {
			return new WP_Error( 'groundhogg_missing_name', __( 'A saved search needs a name.', 'groundhogg' ) );
		}

		unset( $input['name'] );

		$searches = Saved_Searches::instance();

		foreach ( $searches->get_all() as $search ) {
			if ( strcasecmp( trim( $search['name'] ?? '' ), $name ) === 0 ) {
				return new WP_Error(
					'groundhogg_saved_search_exists',
					/* translators: %s: the ID of a saved search */
					sprintf( __( 'A saved search with this name already exists, with the id %s. Use that one, or pick another name.', 'groundhogg' ), $search['id'] ?? '' )
				);
			}
		}

		// A saved search can be built on another one, but only one that exists. A missing one is ignored
		// by Contact_Query, which would leave the new search matching more contacts than it should.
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

		// The same shape and sanitizing as a search saved from the contacts screen
		$query = sanitize_query_url_params( [
			'filters'         => $filters,
			'exclude_filters' => $exclude_filters,
		] );

		// Counted before it's saved, so a search that can't run is never stored
		try {
			$count = ( new Contact_Query( $query ) )->count();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'groundhogg_invalid_segment', $e->getMessage() );
		}

		$id = uniqid( sanitize_key( sanitize_title( $name ) ) . '-' );

		$searches->add( $id, [
			'name'  => $name,
			'id'    => $id,
			'query' => $query,
		] );

		if ( ! $searches->has( $id ) ) {
			return new WP_Error( 'groundhogg_saved_search_failed', __( 'The saved search could not be saved.', 'groundhogg' ) );
		}

		return [
			'id'            => $id,
			'name'          => $name,
			'contact_count' => (int) $count,
			'admin_url'     => admin_page_url( 'gh_contacts', [ 'saved_search' => $id ] ),
		];
	}
}
