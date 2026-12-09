<?php

namespace Groundhogg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Switches WPML's or Polylang's language along with WordPress' locale, see Multilingual::switch_language().
 *
 * Both keep a current language of their own, set from the request (the URL, the admin's language switcher, a REST
 * request's ?lang=), and filter every post query by it. switch_to_locale() doesn't change it, so without this a
 * French version of an email lists the posts of whatever language the request is in. Seen on WPML 5.1.
 *
 * TranslatePress translates the page's output rather than its queries, so it needs nothing here.
 */
class Multilingual_Content {

	/**
	 * What each switch changed from, the last one on top. null when the switch changed nothing.
	 *
	 * @var array
	 */
	protected static $previous = [];

	public function __construct() {
		add_action( 'groundhogg/multilingual/switch_content', [ __CLASS__, 'switch_content' ] );
		add_action( 'groundhogg/multilingual/restore_content', [ __CLASS__, 'restore_content' ] );
		add_filter( 'groundhogg/multilingual/translate_ids', [ __CLASS__, 'translate_ids' ], 10, 3 );
		add_filter( 'groundhogg/multilingual/language_slug', [ __CLASS__, 'language_slug' ], 10, 2 );
		add_action( 'groundhogg/multilingual/query_any_language', [ __CLASS__, 'query_any_language' ] );
	}

	/**
	 * Take a query of posts out of the multilingual plugin's language filter, see
	 * Multilingual::picked_posts_in_any_language(). Runs in pre_get_posts.
	 *
	 * @param \WP_Query $query
	 *
	 * @return void
	 */
	public static function query_any_language( $query ) {

		switch ( Multilingual::get_plugin() ) {
			case 'wpml':
				// WPML reads it from the query's own arguments when it builds the WHERE clause
				$query->query['suppress_wpml_where_and_join_filter'] = true;
				$query->set( 'suppress_wpml_where_and_join_filter', true );
				break;
			case 'polylang':
				// '' is Polylang's "any language". It also adds its language to the tax query in parse_query, which
				// already ran, so take that out.
				$query->set( 'lang', '' );

				$tax_query = $query->get( 'tax_query' );

				if ( is_array( $tax_query ) ) {
					$query->set( 'tax_query', array_filter( $tax_query, function ( $clause ) {
						return ! is_array( $clause ) || ( $clause['taxonomy'] ?? '' ) !== 'language';
					} ) );
				}

				break;
		}
	}

	/**
	 * Polylang's language for a locale
	 *
	 * @param string $locale
	 *
	 * @return object|false a PLL_Language
	 */
	protected static function polylang_language( string $locale ) {

		if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
			return false;
		}

		$model = PLL()->model;

		// Polylang 3.7 moved get_language() to the languages model, and both take a locale
		if ( isset( $model->languages ) && is_object( $model->languages ) && method_exists( $model->languages, 'get' ) ) {
			return $model->languages->get( $locale );
		}

		return method_exists( $model, 'get_language' ) ? $model->get_language( $locale ) : false;
	}

	/**
	 * Switch the multilingual plugin to a language
	 *
	 * @param string $locale
	 *
	 * @return void
	 */
	public static function switch_content( $locale ) {

		$previous = null;

		switch ( Multilingual::get_plugin() ) {
			case 'wpml':
				$code = Multilingual::wpml_language_code( (string) $locale );

				if ( $code ) {
					$previous = [ 'wpml' => apply_filters( 'wpml_current_language', null ) ];
					do_action( 'wpml_switch_language', $code );
				}

				break;
			case 'polylang':
				$language = self::polylang_language( (string) $locale );

				// the current language is a property of whichever Polylang object runs this request (admin, front end,
				// REST), and its query filters read it from there
				if ( $language && property_exists( PLL(), 'curlang' ) ) {
					$previous       = [ 'polylang' => PLL()->curlang ];
					PLL()->curlang = $language;
				}

				break;
		}

		self::$previous[] = $previous;
	}

	/**
	 * Switch the multilingual plugin back to the language it was in before the last switch_content()
	 *
	 * @return void
	 */
	public static function restore_content() {

		if ( empty( self::$previous ) ) {
			return;
		}

		$previous = array_pop( self::$previous );

		if ( ! is_array( $previous ) ) {
			return;
		}

		if ( array_key_exists( 'wpml', $previous ) ) {
			// null pops WPML's own stack of switches, which also restores its switched flag and language cookie. Older
			// versions without the stack go back to the request's first language instead, so switch to it if that's
			// not where it was.
			do_action( 'wpml_switch_language', null );

			if ( $previous['wpml'] && apply_filters( 'wpml_current_language', null ) !== $previous['wpml'] ) {
				do_action( 'wpml_switch_language', $previous['wpml'] );
			}
		}

		if ( array_key_exists( 'polylang', $previous ) && function_exists( 'PLL' ) ) {
			PLL()->curlang = $previous['polylang'];
		}
	}

	/**
	 * Posts or terms as their translations in a language, or as they are when they have none
	 *
	 * @param int[]  $ids
	 * @param string $type a post type or a taxonomy
	 * @param string $locale
	 *
	 * @return int[]
	 */
	public static function translate_ids( $ids, $type, $locale ) {

		$plugin = Multilingual::get_plugin();

		if ( $plugin === 'wpml' ) {

			$code = Multilingual::wpml_language_code( (string) $locale );

			if ( ! $code ) {
				return $ids;
			}

			return array_map( function ( $id ) use ( $type, $code ) {
				$translated = apply_filters( 'wpml_object_id', $id, $type ?: 'any', true, $code );

				return absint( $translated ) ?: $id;
			}, $ids );
		}

		if ( $plugin === 'polylang' && function_exists( 'pll_get_post' ) && function_exists( 'pll_get_term' ) ) {

			$language = self::polylang_language( (string) $locale );

			if ( ! $language ) {
				return $ids;
			}

			$is_taxonomy = taxonomy_exists( (string) $type );

			return array_map( function ( $id ) use ( $is_taxonomy, $language ) {
				$translated = $is_taxonomy ? pll_get_term( $id, $language->slug ) : pll_get_post( $id, $language->slug );

				return absint( $translated ) ?: $id;
			}, $ids );
		}

		return $ids;
	}

	/**
	 * The plugin's slug for a language, which its REST API takes as ?lang=
	 *
	 * @param string $slug
	 * @param string $locale
	 *
	 * @return string
	 */
	public static function language_slug( $slug, $locale ) {

		switch ( Multilingual::get_plugin() ) {
			case 'wpml':
				return Multilingual::wpml_language_code( (string) $locale ) ?: $slug;
			case 'polylang':
				$language = self::polylang_language( (string) $locale );

				return $language ? $language->slug : $slug;
		}

		return $slug;
	}
}
