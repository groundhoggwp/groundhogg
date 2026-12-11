<?php

namespace Groundhogg;

use Groundhogg\DB\DB;
use Groundhogg\DB\Meta_DB;

abstract class Base_Object_With_Meta extends Base_Object {

	/**
	 * The meta data
	 *
	 * @var array
	 */
	protected $meta = [];

	/**
	 * @var DB
	 */
	protected $meta_db;

	/**
	 * Setup the class
	 *
	 * @param $object
	 *
	 * @return bool
	 */
	protected function setup_object( $object ) {

		$object     = (object) $object;
		$identifier = $this->get_identifier_key();

		if ( ! is_object( $object ) || ! isset( $object->$identifier ) ) {
			return false;
		}

		$this->set_id( is_numeric( $object->$identifier ) ? absint( $object->$identifier ) : $object->$identifier );

		//Lets just make sure we all good here.
		$object = apply_filters( "groundhogg/{$this->get_object_type()}/setup", $object );

		// Setup the main data
		foreach ( $object as $key => $value ) {
			$this->$key = $value;
		}

		$this->data[ $this->get_identifier_key() ] = $this->get_id();

		// Get all the meta data.
		$this->get_all_meta();

		$this->post_setup();

		return true;
	}


	/**
	 * Get an object property
	 *
	 * @param $name
	 *
	 * @return bool|mixed
	 */
	public function __get( $name ) {

		$maybe = $this->get_property_or_data( $name, $found );

		// Fall back to meta only for names that aren't a property or a column. An empty column (user_id = 0)
		// must stay empty, or a meta row by the same name would stand in for it.
		if ( ! $found && is_array( $this->meta ) && key_exists( $name, $this->meta ) ) {
			return $this->meta[ $name ];
		}

		if ( ! $found ) {
			$this->method_read_as_property( $name );
		}

		return $maybe;
	}

	/**
	 * Return a META DB instance associated with items of this type.
	 *
	 * @return Meta_DB
	 */
	abstract protected function get_meta_db();

	/**
	 * Sanitize columns when updating the object
	 *
	 * @param array $data
	 *
	 * @return array
	 */
	protected function sanitize_columns( $data = [] ) {
		return $data;
	}

	/**
	 * Get all the meta data.
	 *
	 * @return array
	 */
	public function get_all_meta() {
		if ( ! empty( $this->meta ) ) {
			return $this->meta;
		}

		$meta = $this->get_meta_db()->get_meta( $this->get_id() );

		if ( ! $meta ) {
			return [];
		}

		foreach ( $meta as $meta_key => $array_values ) {
			$this->meta[ $meta_key ] = maybe_unserialize( array_shift( $array_values ) );
		}

		return $this->meta;
	}

	/**
	 * Get some meta
	 * If key is not specified return the meta data array.
	 *
	 * @param $key
	 * @param $single
	 *
	 * @return mixed
	 */
	public function get_meta( $key = false, $single = true ) {
		if ( ! $key ) {
			return $this->meta;
		}

		if ( key_exists( $key, $this->meta ) ) {
			return $this->meta[ $key ];
		}

		$val = $this->get_meta_db()->get_meta( $this->get_id(), $key, $single );

		$this->meta[ $key ] = $val;

		return $val;
	}

	/**
	 * Whether a meta key can't be stored as meta for this type of object. Nothing is reserved by default.
	 * Contacts reserve their column names, so meta can never be mistaken for a column (for example a
	 * user_id row deciding which WordPress user an auto-login link signs in as). Other objects keep
	 * meta named like their columns on purpose, such as the funnel_id setting of an Add to Flow step.
	 *
	 * @param mixed $key
	 *
	 * @return bool
	 */
	public function is_reserved_meta_key( $key ) {
		return false;
	}

	/**
	 * Whether a key is the name of one of the object's columns or its identifier.
	 *
	 * @param mixed $key
	 *
	 * @return bool
	 */
	protected function is_column_name( $key ) {

		if ( ! is_string( $key ) || $key === '' ) {
			return false;
		}

		return $key === $this->get_identifier_key() || $this->get_db()->has_column( $key );
	}

	/**
	 * Sanitize a meta value
	 * This should be overridden in child classes as a fallback handler for sanitization.
	 *
	 * @param string $key the key of the meta
	 * @param mixed $value the value of the meta
	 *
	 * @return mixed
	 */
	protected function sanitize_meta( $key, $value ) {
		return $value;
	}

	/**
	 * Same as update_meta, but only sets the value if one does not already exist
	 *
	 * @param string|array $key
	 * @param mixed $value
	 *
	 * @return bool
	 */
	public function update_meta_if_empty( $key, $value = false ) {

		// if is array, just do the actual update_meta()
		if ( is_array( $key ) && ! $value ) {
			return $this->update_meta( $key, $value );
		}

		// not empty, the false
		if ( $this->get_meta( $key ) ){
			return false;
		}

		// actual update_meta method
		return $this->update_meta( $key, $value );
	}

	/**
	 * Update some meta data
	 *
	 * @param $key
	 * @param $value
	 *
	 * @return mixed
	 */
	public function update_meta( $key, $value = false ) {

		if ( is_array( $key ) && ! $value ) {
			$updated = true;

			foreach ( $key as $meta_key => $meta_value ) {
				$updated = $this->update_meta( $meta_key, $meta_value ) && $updated;
			}

			return $updated;
		}

		if ( $this->is_reserved_meta_key( $key ) ) {
			return false;
		}

		if ( ! isset( $key, $this->meta ) ){
			return $this->add_meta( $key, $value );
		}

		$value = $this->sanitize_meta( $key, $value );

		if ( $this->get_meta_db()->update_meta( $this->get_id(), $key, $value, $this->meta[$key] ?? '' ) ) {
			$this->meta[ $key ] = $value;

			return true;
		}

		return false;
	}

	/**
	 * Add some meta
	 *
	 * @param $key
	 * @param $value
	 *
	 * @return mixed
	 */
	public function add_meta( $key, $value = false ) {

		if ( is_array( $key ) && ! $value ) {

			$added = true;

			foreach ( $key as $meta_key => $meta_value ) {
				$added = $this->add_meta( $meta_key, $meta_value ) && $added;
			}

			return $added;

		}

		if ( $this->is_reserved_meta_key( $key ) ) {
			return false;
		}

		$value = $this->sanitize_meta( $key, $value );

		if ( $this->get_meta_db()->add_meta( $this->get_id(), $key, $value ) ) {
			$this->meta[ $key ] = $value;

			return true;
		}

		return false;
	}


	/**
	 * Delete some meta
	 *
	 * @param $key
	 *
	 * @return mixed
	 */
	public function delete_meta( $key ) {

		if ( is_array( $key ) ) {
			foreach ( $key as $meta_key ) {
				$this->delete_meta( $meta_key );
			}

			return true;
		}

		unset( $this->meta[ $key ] );

		return $this->get_meta_db()->delete_meta( $this->get_id(), $key, $this->meta[$key] ?? '' );
	}

	/**
	 * Schedule a meta key for redaction
	 *
	 * @param string $key
	 * @param int    $ttl
	 *
	 * @return int
	 */
	public function schedule_meta_redaction( string $key, int $ttl ) {
		return schedule_meta_redaction( $this->get_meta_db(), $this->get_id(), $key, $ttl );
	}

	/**
	 * @return array
	 */
	public function get_as_array() {
		return apply_filters( "groundhogg/{$this->get_object_type()}/get_as_array", [
			'ID'    => $this->get_id(),
			'data'  => $this->data,
			'meta'  => $this->meta,
			'admin' => $this->admin_link()
		] );
	}

	/**
	 * Duplicate
	 *
	 * @param array $overrides
	 * @param array $meta_overrides
	 *
	 * @return Base_Object
	 */
	public function duplicate( $overrides = [], $meta_overrides = [] ) {

		$data = $this->data;
		$meta = $this->meta;

		// Remove primary key from array
		unset( $data[ $this->get_db()->get_primary_key() ] );
		// Remove date key
		unset( $data[ $this->get_db()->get_date_key() ] );

		$class = get_class( $this );

		/**
		 * @var $new Base_Object_With_Meta
		 */
		$new = new $class;

		$new->create( array_merge( $data, $overrides ) );
		$new->update_meta( array_merge( $meta, $meta_overrides ) );

		// copy associations (to handle campaigns and stuff)
		// todo only handles relationships where $this is primary
		$related = $this->get_related_objects();
		foreach ( $related as $relative ) {
			$new->create_relationship( $relative );
		}

		/**
		 * @param $new  Base_Object_With_Meta the new object
		 * @param $orig Base_Object_With_Meta the original object
		 */
		do_action( "groundhogg/{$this->get_object_type()}/duplicated", $new, $this );

		return $new;
	}

	/**
	 * @param $other Base_Object_With_Meta
	 *
	 * @return bool
	 */
	public function merge( $other ) {

		// Dont merge with itself
		// Dont merge with objects of a different type
		if ( $other->get_id() === $this->get_id() || $other->get_object_type() !== $this->get_object_type() ) {
			return false;
		}

		/**
		 * Before an object is merged
		 *
		 * @param Base_Object $original
		 * @param Base_Object $other
		 */
		do_action( "groundhogg/{$this->get_object_type()}/pre_merge", $this, $other );
		do_action( "groundhogg/object_pre_merge", $this, $other, $this->get_object_type() );

		// Update the data
		$this->update( array_merge( array_filter( $other->data ), array_filter( $this->data ) ) );

		// Update the meta
		$this->update_meta( array_merge( array_filter( $other->meta ), array_filter( $this->meta ) ) );

		/**
		 * When an object is merged
		 *
		 * @param Base_Object $original
		 * @param Base_Object $other
		 */
		do_action( "groundhogg/{$this->get_object_type()}/merged", $this, $other );
		do_action( "groundhogg/object_merged", $this, $other, $this->get_object_type() );

		// Delete the other as it is no longer relevant
		$other->delete();

		return true;
	}
}
