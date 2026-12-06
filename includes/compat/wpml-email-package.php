<?php

namespace Groundhogg;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Translate emails with WPML: an email's text is registered as a WPML string package, like Gravity Forms Multilingual
 * registers forms, so it shows up in WPML's Translation Management next to the site's pages and WPML translates it with
 * the site's own setup (automatic translation, glossary, review, credits). The translations are then pulled into the
 * email's language versions (see Email_Variations), like any other translation (see Email_Strings).
 *
 * An email goes to WPML only when someone sends it there, and is kept up to date in WPML after that whenever it's
 * saved. WPML has no hook for when a translation is done, so translations are pulled, not pushed.
 *
 * Needs WPML with String Translation.
 */
class WPML_Email_Package {

	/**
	 * WPML's slug for the kind of package
	 */
	const KIND_SLUG = 'groundhogg-email';

	/**
	 * Set on an email once it's been sent to WPML
	 */
	const META_KEY = 'wpml_package';

	public function __construct() {
		add_filter( 'wpml_active_string_package_kinds', [ $this, 'add_kind' ] );
		add_action( 'groundhogg/api/email/updated', [ $this, 'keep_up_to_date' ] );
		add_action( 'groundhogg/email/pre_delete', [ $this, 'delete' ] );
	}

	/**
	 * Whether WPML can translate emails here: it's the site's multilingual plugin and String Translation is active
	 *
	 * @return bool
	 */
	public static function is_available(): bool {

		$available = Multilingual::get_plugin() === 'wpml' && defined( 'WPML_ST_VERSION' );

		/**
		 * Whether emails can be sent to WPML to translate
		 *
		 * @param bool $available
		 */
		return (bool) apply_filters( 'groundhogg/wpml/email_package/available', $available );
	}

	/**
	 * The name WPML shows for the kind of package, with the plugin's name the site shows
	 *
	 * @return string
	 */
	protected static function kind_title(): string {
		/* translators: %s: the name of the plugin, like Groundhogg */
		return sprintf( __( '%s email', 'groundhogg' ), white_labeled_name() );
	}

	/**
	 * WPML only translates the kinds of package it's told about
	 *
	 * @param array $kinds
	 *
	 * @return array
	 */
	public function add_kind( $kinds ) {

		$kinds = is_array( $kinds ) ? $kinds : [];

		$kinds[ self::KIND_SLUG ] = [
			'title'  => self::kind_title(),
			'slug'   => self::KIND_SLUG,
			/* translators: %s: the name of the plugin, like Groundhogg */
			'plural' => sprintf( __( '%s emails', 'groundhogg' ), white_labeled_name() ),
		];

		return $kinds;
	}

	/**
	 * The package for an email
	 *
	 * @param Email $email the email, not a variation of it
	 *
	 * @return array
	 */
	public static function package( Email $email ): array {
		return [
			'kind'      => self::kind_title(),
			'kind_slug' => self::KIND_SLUG,
			'name'      => $email->get_id(),
			'title'     => $email->get_title(),
			'edit_link' => $email->admin_link(),
			// the emails list opens its preview from the hash. Not the signed preview URL: WPML keeps the link until
			// the email is saved again, and that one stops working after a week.
			'view_link' => admin_url( 'admin.php?page=gh_emails#gh-email-preview/' . $email->get_id() ),
		];
	}

	/**
	 * The email a variation is of, or the email itself
	 *
	 * @param Email $email
	 *
	 * @return Email
	 */
	protected static function original( Email $email ): Email {
		// a fresh copy: get_parent() keeps the one it loaded first, which may not know it's been sent to WPML since
		$parent = $email->is_variation() ? new Email( $email->get_parent_id() ) : null;

		return $parent && $parent->exists() ? $parent : $email;
	}

	/**
	 * Whether an email has been sent to WPML
	 *
	 * @param Email $email the email or one of its variations
	 *
	 * @return bool
	 */
	public static function is_registered( Email $email ): bool {
		return (bool) self::original( $email )->get_meta( self::META_KEY );
	}

	/**
	 * A WPML string name for one of the email's strings. sanitize_key() drops dots, so they're written as __.
	 *
	 * @param string $key see Email_Strings
	 *
	 * @return string
	 */
	protected static function string_name( string $key ): string {
		return str_replace( '.', '__', $key );
	}

	/**
	 * A label for a string in WPML's editor
	 *
	 * @param string $key
	 *
	 * @return string
	 */
	protected static function string_title( string $key ): string {
		switch ( $key ) {
			case 'subject':
				return __( 'Subject line', 'groundhogg' );
			case 'preview':
				return __( 'Preview text', 'groundhogg' );
			default:
				return $key;
		}
	}

	/**
	 * Send an email's text to WPML to translate, or bring WPML up to date with it. The subject and preview text are
	 * single lines, and everything else is HTML, so WPML keeps the formatting and links.
	 *
	 * @param Email $email the email or one of its variations; the email is what's sent
	 *
	 * @return int|WP_Error how many strings were registered
	 */
	public static function register( Email $email ) {

		if ( ! self::is_available() ) {
			return new WP_Error( 'wpml_not_available', __( 'WPML with String Translation is needed to translate emails with WPML.', 'groundhogg' ) );
		}

		$email   = self::original( $email );
		$strings = Email_Strings::get_html( $email );

		if ( is_wp_error( $strings ) ) {
			return $strings;
		}

		$package = self::package( $email );

		do_action( 'wpml_start_string_package_registration', $package );

		foreach ( $strings as $key => $value ) {
			$key  = (string) $key;
			$type = in_array( $key, [ 'subject', 'preview' ], true ) || str_ends_with( $key, '.alt' ) ? 'LINE' : 'VISUAL';

			do_action( 'wpml_register_string', $value, self::string_name( $key ), $package, self::string_title( $key ), $type );
		}

		// strings for blocks the email doesn't have any more
		do_action( 'wpml_delete_unused_package_strings', $package );

		// a fresh copy, see Email_Variations::fresh()
		( new Email( $email->get_id() ) )->update_meta( self::META_KEY, time() );

		return count( $strings );
	}

	/**
	 * Copy WPML's translations of the email into one of its language versions. Only the strings WPML has translated
	 * are changed, and one that lost its formatting, links or merge tags in translation is left out.
	 *
	 * @param Email $variation a variation with a language
	 *
	 * @return array|WP_Error [ translated, skipped => keys, waiting => how many WPML hasn't translated yet, left_to_translate ]
	 */
	public static function pull( Email $variation ) {

		if ( ! self::is_available() ) {
			return new WP_Error( 'wpml_not_available', __( 'WPML with String Translation is needed to translate emails with WPML.', 'groundhogg' ) );
		}

		$locale = $variation->is_variation() ? Multilingual::sanitize_locale( $variation->get_meta( Email_Variations::LOCALE_KEY ) ) : '';

		if ( ! $locale ) {
			return new WP_Error( 'wpml_no_language', __( 'Only a version of an email in another language can get a translation.', 'groundhogg' ) );
		}

		$email = self::original( $variation );

		if ( ! self::is_registered( $email ) ) {
			return new WP_Error( 'wpml_not_sent', __( 'Send the email to WPML to translate first.', 'groundhogg' ) );
		}

		$code = Multilingual::wpml_language_code( $locale );

		if ( ! $code ) {
			/* translators: %s: a language, like fr_FR */
			return new WP_Error( 'wpml_no_such_language', sprintf( __( 'WPML doesn\'t have %s as one of the site\'s languages.', 'groundhogg' ), $locale ) );
		}

		$source = Email_Strings::get_html( $email );

		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$package      = self::package( $email );
		$translations = [];
		$waiting      = 0;

		// wpml_translate_string only reads the current language
		$current = apply_filters( 'wpml_current_language', null );
		do_action( 'wpml_switch_language', $code );

		try {
			foreach ( $source as $key => $value ) {

				$translated = apply_filters( 'wpml_translate_string', $value, self::string_name( (string) $key ), $package );

				if ( ! is_string( $translated ) || trim( $translated ) === '' || trim( $translated ) === trim( $value ) ) {
					$waiting ++;
					continue;
				}

				$translations[ (string) $key ] = $translated;
			}
		} finally {
			do_action( 'wpml_switch_language', $current );
		}

		if ( empty( $translations ) ) {
			return [
				'translated'        => 0,
				'skipped'           => [],
				'waiting'           => $waiting,
				'left_to_translate' => (int) Email_Strings::count_to_translate( new Email( $variation->get_id() ) ),
			];
		}

		$saved = Email_Strings::set( new Email( $variation->get_id() ), $translations, true, true );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		if ( ! empty( $saved['changed'] ) ) {
			do_action( 'groundhogg/api/email/updated', new Email( $variation->get_id() ) );
		}

		return [
			'translated'        => count( $saved['changed'] ),
			'skipped'           => array_keys( $saved['skipped'] ),
			'waiting'           => $waiting,
			'left_to_translate' => (int) Email_Strings::count_to_translate( new Email( $variation->get_id() ) ),
		];
	}

	/**
	 * When an email that's in WPML is saved, WPML gets its new text, so changed strings are translated again
	 *
	 * @param Email $email
	 *
	 * @return void
	 */
	public function keep_up_to_date( $email ) {

		if ( ! is_a( $email, Email::class ) || $email->is_variation() || ! self::is_available() || ! self::is_registered( $email ) ) {
			return;
		}

		self::register( $email );
	}

	/**
	 * Deleting an email deletes its package, and the package's strings, translations and jobs, from WPML
	 *
	 * @param int $id
	 *
	 * @return void
	 */
	public function delete( $id ) {

		$email = new Email( absint( $id ) );

		if ( ! $email->exists() || $email->is_variation() || ! $email->get_meta( self::META_KEY ) || ! self::is_available() ) {
			return;
		}

		do_action( 'wpml_delete_package', $email->get_id(), self::KIND_SLUG );
	}

	/**
	 * What the email editor's Variations panel needs to offer WPML
	 *
	 * @param Email $email the email or one of its variations
	 *
	 * @return array|null null when WPML can't translate emails here
	 */
	public static function editor_data( Email $email ) {

		if ( ! self::is_available() ) {
			return null;
		}

		return [
			'sent'       => self::is_registered( $email ),
			// WPML's Translation Management dashboard
			'manage_url' => admin_url( 'admin.php?page=tm/menu/main.php' ),
		];
	}
}
