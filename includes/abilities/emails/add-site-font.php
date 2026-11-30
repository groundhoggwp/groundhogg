<?php

namespace Groundhogg\Abilities\Emails;

use Groundhogg\Abilities\Ability;
use Groundhogg\Email_Fonts;
use WP_Error;

/**
 * Adds a font the site has already, from its theme or the Font Library, to the email editor's uploaded fonts, the same
 * as the Add button under "Fonts on this site" in the editor. The email guide lists the fonts that can be added.
 */
class Add_Site_Font extends Ability {

	protected const NAME     = 'groundhogg/add-site-font';
	protected const CATEGORY = 'groundhogg-email';

	protected const READONLY    = false;
	protected const DESTRUCTIVE = false;
	protected const IDEMPOTENT  = false;

	protected function get_args(): array {

		return [
			'label'       => __( 'Add Site Font', 'groundhogg' ),
			'description' => __( 'Add a font the site\'s theme or Font Library has to the email fonts, so emails can use it as fontFamily by name. The email guide (get-authoring-guide, topic "email") lists the fonts that can be added. Its files are copied to the uploads folder. Mail apps that show web fonts, like Apple Mail, show it; others, like Gmail and Outlook, show the fallback.', 'groundhogg' ),

			'input_schema' => [
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => [ 'font' ],
				'properties'           => [
					'font'     => [
						'type'        => 'string',
						'minLength'   => 1,
						'description' => __( 'The font\'s name, as the email guide lists it, e.g. "Inter".', 'groundhogg' ),
					],
					'fallback' => [
						'type'        => 'string',
						/* translators: %s: font names */
						'description' => sprintf( __( 'The font shown where the font isn\'t: one of the editor\'s fonts, by name, like "Georgia". Pick one like it, a serif for a serif font. Guessed from the font if left out. One of: %s.', 'groundhogg' ), implode( ', ', self::built_in_names() ) ),
					],
				],
			],

			'output_schema' => [
				'type'       => 'object',
				'properties' => [
					'name'     => [
						'type'        => 'string',
						'description' => __( 'The name to use as fontFamily.', 'groundhogg' ),
					],
					'fallback' => [ 'type' => 'string' ],
					'files'    => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'weight' => [
									'type'        => 'string',
									'description' => __( '100 to 900, or "variable" for a file with every weight.', 'groundhogg' ),
								],
								'style'  => [ 'type' => 'string' ],
								'url'    => [ 'type' => 'string' ],
							],
						],
					],
				],
			],
		];
	}

	/**
	 * The fonts are saved with the editor's settings, which need manage_options, like the editor's Add button
	 *
	 * @param mixed $input
	 *
	 * @return bool
	 */
	public function can_execute( $input = null ) {
		return current_user_can( 'manage_options' ) && current_user_can( 'edit_emails' );
	}

	/**
	 * The names of the editor's built-in fonts, the first family of each
	 *
	 * @return string[]
	 */
	protected static function built_in_names(): array {
		return array_map( function ( $stack ) {
			return trim( explode( ',', $stack )[0] );
		}, Email_Block_Style::FONTS );
	}

	public function __invoke( $input ) {

		$name     = (string) ( $input['font'] ?? '' );
		$fallback = trim( (string) ( $input['fallback'] ?? '' ) );

		// a name or a whole stack, matched by its first family
		if ( $fallback !== '' && ! Email_Block_Style::built_in_font( $fallback ) ) {
			/* translators: %s: font names */
			return new WP_Error( 'invalid_fallback', sprintf( __( 'The fallback has to be one of the editor\'s fonts: %s.', 'groundhogg' ), implode( ', ', self::built_in_names() ) ) );
		}

		$font = Email_Fonts::add_site_font( $name, (string) Email_Block_Style::built_in_font( $fallback ) );

		if ( is_wp_error( $font ) ) {

			if ( $font->get_error_code() !== 'font_not_found' ) {
				return $font;
			}

			$available = wp_list_pluck( Email_Fonts::site_fonts(), 'name' );

			return new WP_Error( 'font_not_found', empty( $available )
				? __( 'There\'s no font on this site to add. The site\'s theme and Font Library have none, or they\'ve all been added already.', 'groundhogg' )
				/* translators: %s: font names */
				: sprintf( __( 'There\'s no font with that name to add. These can be added: %s.', 'groundhogg' ), implode( ', ', $available ) )
			);
		}

		return [
			'name'     => $font['name'],
			'fallback' => $font['fallback'],
			'files'    => array_map( function ( $file ) {
				return [
					'weight' => $file['weight'],
					'style'  => $file['style'],
					'url'    => $file['url'],
				];
			}, $font['files'] ),
		];
	}
}
