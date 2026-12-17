<?php

namespace Groundhogg;

use Groundhogg\Form\Form_Fields;
use Groundhogg\Utils\DateTimeHelper;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Hijack WP-Cron to prioritize Groundhogg's cron jobs and have them run before everyone else,
 * because other devs are bad and they always break cron for some reason.
 *
 * @param array|null $jobs
 *
 * @return array
 */
function groundhogg_cron_jobs_go_first( $crons ) {

	if ( $crons === null ) {
		$crons = _get_cron_array();
	}

	// get the regular cron array to run
	$gmt_time    = microtime( true );
	$gh_first = [];
	$others   = [];

	foreach ( $crons as $timestamp => $cronhooks ) {
		if ( $timestamp > $gmt_time ) {
			break;
		}

		$gh_hooks     = [];
		$non_gh_hooks = [];

		foreach ( $cronhooks as $hook => $data ) {
			if ( str_starts_with( $hook, 'groundhogg/' ) || str_starts_with( $hook, 'gh_' ) ) {
				$gh_hooks[ $hook ] = $data;
			} else {
				$non_gh_hooks[ $hook ] = $data;
			}
		}

		$merged = $gh_hooks + $non_gh_hooks;

		if ( ! empty( $gh_hooks ) ) {
			$gh_first[ $timestamp ] = $merged;
		} else {
			$others[ $timestamp ] = $merged;
		}
	}

	return $gh_first + $others;
}

add_filter( 'pre_get_ready_cron_jobs', __NAMESPACE__ . '\groundhogg_cron_jobs_go_first' );

/**
 * Do replacements on the block content if replacements is enabled for the current post
 *
 * @param string $content
 *
 * @return string
 */
function do_replacements_when_rendering_blocks( $content, $parsed_block, \WP_Block $block ) {

	if ( ! isset( $parsed_block['attrs'] ) ) {
		return $content;
	}

	if ( isset_not_empty( $parsed_block['attrs'], 'ghReplacements' ) && ! empty( $content ) ) {
		// the block's HTML passed kses before the merge tags were replaced, so they can't be allowed to change its structure
		$content = do_html_replacements( $content );
	}

	return $content;
}

add_filter( 'render_block', __NAMESPACE__ . '\do_replacements_when_rendering_blocks', 999, 3 );

/**
 * Maybe hide the block if the current contact can't see them.
 * Required the Restricted Content addon to be active.
 *
 * @param string    $content
 * @param array     $parsed_block
 * @param \WP_Block $block
 *
 * @return string
 */
function handle_conditional_content_block_filters( $content, $parsed_block, \WP_Block $block ) {

	if ( ! isset( $parsed_block['attrs'] ) ) {
		return $content;
	}

	// Content restriction is not enabled for this block
	if ( ! isset_not_empty( $parsed_block['attrs'], 'ghRestrictContent' )
	     || ! defined( 'GROUNDHOGG_CONTENT_RESTRICTION_VERSION' )
	) {
		return $content;
	}

	$contact = get_current_contact();

	// must be a contact if the block is restricted
	if ( ! $contact || ! $contact->exists() ) {
		return '';
	}

	$attrs = wp_parse_args( $parsed_block['attrs'], [
		'ghIncludeFilters' => '[]',
		'ghExcludeFilters' => '[]',
	] );

	$include_filters = json_decode( $attrs['ghIncludeFilters'], true );
	$exclude_filters = json_decode( $attrs['ghExcludeFilters'], true );

	// no filters, no query needed.
	if ( empty( $include_filters ) && empty( $exclude_filters ) ) {
		return $content;
	}

	// run the query
	$contactQuery = new Contact_Query( [
		'include'         => [ $contact->get_id() ],
		'filters'         => $include_filters,
		'exclude_filters' => $exclude_filters,
	] );

	$count = $contactQuery->count();

	// content is restricted if contact is not in the search
	if ( $count === 0 ) {
		return '';
	}

	return $content;
}

add_filter( 'render_block', __NAMESPACE__ . '\handle_conditional_content_block_filters', 998, 3 );


/**
 * Handle the skip if confirmed logic for the email confirmation step
 *
 * @param $step    Step
 *
 * @param $contact Contact
 *
 * @return Step true if the step should be enqueued, otherwise false
 */
function handle_skip_if_confirmed( Step $step, Contact $contact ) {

	// If the enqueue was already set to false ofr the step is not the send_email step
	if ( ! $step->type_is( 'send_email' ) ) {
		return $step;
	}

	$email = new Email( $step->get_meta( 'email_id' ) );

	if ( $email->exists() && $email->is_confirmation_email() ) {
		// Contact is confirmed and thus the step should be skipped
		if ( $step->get_meta( 'skip_if_confirmed' ) && $contact->is_confirmed() ) {

			$confirmed_triggers = $step->get_funnel()->get_steps( [ 'step_type' => 'email_confirmed' ] );

			if ( empty( $confirmed_triggers ) ){
				return $step->get_next_action( $contact );
			}

			foreach ( $confirmed_triggers as $confirmed_trigger ) {
				if ( $confirmed_trigger->can_travel( $step, $contact ) ){
					return $confirmed_trigger;
				}
			}

			return $step->get_next_action( $contact );
		}
	}

	return $step;
}

add_filter( 'groundhogg/step/enqueue', __NAMESPACE__ . '\handle_skip_if_confirmed', 9, 2 );

/**
 * Swap out the sanitization callback
 *
 * @param $callback callable
 * @param $option   string
 * @param $value    mixed
 */
function filter_option_sanitize_callback( $callback, $option, $value ) {

	switch ( $option ) {
		case 'gh_task_outcomes':
		case 'gh_email_editor_color_palette':
		case 'gh_email_editor_global_social_accounts':
		case 'gh_email_editor_global_fonts':
			return function ( $value ) {
				return map_deep( $value, 'sanitize_text_field' );
			};
		case Email_Fonts::OPTION:
			return [ Email_Fonts::class, 'sanitize' ];
		case 'gh_custom_reports':
		case 'gh_email_editor_block_defaults':
			return __NAMESPACE__ . '\sanitize_payload';
		case 'gh_contact_custom_properties':
			return [ Properties::class, 'sanitize' ];
		case 'gh_custom_profile_fields':
		case 'gh_custom_preference_fields':
			return [ Form_Fields::class, 'sanitize_form_and_map' ];
	}

	return $callback;

}

add_filter( 'groundhogg/api/v4/options_sanitize_callback', __NAMESPACE__ . '\filter_option_sanitize_callback', 10, 3 );

/**
 * Sanitize step meta
 *
 * @param $meta_value
 * @param $meta_key
 * @param $object_id
 * @param $prev_value
 *
 * @return mixed|string
 */
function sanitize_step_meta( $meta_value, $meta_key, $object_id, $prev_value ) {

	switch ( $meta_key ) {
		case 'note_text':
			$meta_value = wp_kses_post( $meta_value );
			break;
	}

	return $meta_value;
}

add_filter( 'groundhogg/meta/step/update/filter_value', __NAMESPACE__ . '\sanitize_step_meta', 10, 4 );

/**
 * GHSS doesn't link the <pwlink> format so we have to fix it by removing the gl & lt
 *
 * @param $message
 * @param $key
 * @param $user_login
 * @param $user_data
 *
 * @return string
 */
function fix_html_pw_reset_link( $message, $key, $user_login, $user_data ) {
	return preg_replace( '/<(https?:\/\/.*)>/', '$1', $message );
}

add_filter( 'retrieve_password_message', __NAMESPACE__ . '\fix_html_pw_reset_link', 10, 4 );

/**
 * Override the default from email
 *
 * @param $from_email
 *
 * @return mixed
 */
function sender_email( $from_email ) {

	$wp_from_email = 'wordpress@' . get_hostname();

	// if from email starts with WP, or not a valid email address
	if ( ! is_email( $from_email ) || $from_email === $wp_from_email ) {
		return get_default_from_email();
	}

	return $from_email;
}

/**
 * Override the default from name
 *
 * @param $from_name
 *
 * @return mixed
 */
function sender_name( $from_name ) {

	$wp_from_name = 'WordPress';

	if ( empty( $from_name ) || $from_name === $wp_from_name ) {
		return get_default_from_name();
	}

	return $from_name;
}

// Hooking up our functions to WordPress filters
add_filter( 'wp_mail_from', __NAMESPACE__ . '\sender_email' );
add_filter( 'wp_mail_from_name', __NAMESPACE__ . '\sender_name' );

/**
 * Remove the editing toolbar from the email content so it doesn't show up in the client's email.
 *
 * @param $content string the email content
 *
 * @return string the new email content.
 */
function remove_builder_toolbar( $content ) {
	return preg_replace( '/<wpgh-toolbar\b[^>]*>(.*?)<\/wpgh-toolbar>/', '', $content );
}

add_filter( 'groundhogg/email/the_content', __NAMESPACE__ . '\remove_content_editable' );

/**
 * Remove the content editable attribute from the email's html
 *
 * @param $content string email HTML
 *
 * @return string the filtered email content.
 */
function remove_content_editable( $content ) {
	return preg_replace( "/contenteditable=\"true\"/", '', $content );
}

add_filter( 'groundhogg/email/the_content', __NAMESPACE__ . '\remove_content_editable' );

/**
 * Remove script tags from the email content
 *
 * @param $content string the email content
 *
 * @return string, sanitized email content
 */
function strip_script_tags( $content ) {
	return preg_replace( '/<script\b[^>]*>(.*?)<\/script>/', '', $content );
}

add_filter( 'groundhogg/email/the_content', __NAMESPACE__ . '\strip_script_tags' );

/**
 * Ensure images have responsive styling
 *
 * @param $content
 *
 * @return string|string[]|null
 */
function responsive_tag_compat( $content ) {
	// Disable for advanced email editor
	if ( is_option_enabled( 'gh_use_advanced_email_editor' ) ) {
		return $content;
	}

	$tags = [//        'figure',
		'img'
	];

	foreach ( $tags as $tag ) {
		$content = preg_replace_callback( "/<{$tag}[^>]+>/", __NAMESPACE__ . '\_responsive_tag_compat_callback', $content );
	}

	return $content;
}

add_filter( 'groundhogg/email_template/content', __NAMESPACE__ . '\responsive_tag_compat', 99 );

/**
 * @param $tag
 *
 * @return string
 */
function _responsive_tag_compat_callback( $matches ) {
	$tag = $matches[0];

	$tag_name = get_tag_name( $tag );
	$atts     = get_tag_attributes( $tag );

	if ( empty( $atts ) || empty( $tag_name ) ) {
		return $tag;
	}

	$default_email_width = get_default_email_width();

	$classes = explode( ' ', get_array_var( $atts, 'class' ) );
	$style   = get_array_var( $atts, 'style', [] );

	$given_width = absint( get_array_var( $atts, 'width', $default_email_width ) );

	if ( $given_width <= 0 ) {
		$given_width = $default_email_width;
	}

	$img_width = min( $given_width, $default_email_width );

	$style = array_merge( $style, [ 'width' => $img_width . 'px', 'height' => 'auto', 'max-width' => '100%', ] );

	foreach ( $classes as $class ) {
		switch ( $class ) {
			case 'aligncenter':
				$style['display'] = 'block';
				$style['margin']  = '0.5em auto';
				break;
			case 'alignleft':
				$style['float']  = 'left';
				$style['margin'] = '0.5em 1em 0.5em 0';
				break;
			case 'alignright':
				$style['float']  = 'right';
				$style['margin'] = '0.5em 0 0.5em 1em';
				break;
		}
	}

	unset( $atts['height'] );
	unset( $atts['width'] );

	$atts['style'] = $style;
	$atts['width'] = $img_width;

	$self_closing = [ 'img' ];

	if ( in_array( $tag_name, $self_closing ) ) {
		return html()->e( $tag_name, $atts );
	}

	return sprintf( "<%s %s>", $tag_name, array_to_atts( $atts ) );
}

/**
 * Add a link to the review Groundhogg in footer.
 *
 * @param $text
 *
 * @return string|string[]|null
 */
function add_review_link_in_footer( $text ) {

	if ( ! is_string( $text ) || is_white_labeled() || ! is_admin_groundhogg_page() || ! apply_filters( 'groundhogg/footer/show_text', true ) ) {
		return $text;
	}

	/* translators: %s: link to leave a review */
	return preg_replace( "/<\/span>/", sprintf( __( ' | Like Groundhogg? <a target="_blank" href="%s">Leave a Review</a>!</span>', 'groundhogg' ), 'https://wordpress.org/support/plugin/groundhogg/reviews/#new-post' ), $text );
}

//add_filter( 'admin_footer_text', __NAMESPACE__ . '\add_review_link_in_footer' );

add_filter( 'groundhogg/admin/emails/sanitize_email_content', __NAMESPACE__ . '\safe_css_filter_rgb_to_hex', 10 );
add_filter( 'groundhogg/admin/emails/sanitize_email_content', __NAMESPACE__ . '\add_safe_style_attributes_to_email', 10 );
add_filter( 'groundhogg/admin/emails/sanitize_email_content', __NAMESPACE__ . '\kses_wrapper', 11 );

/**
 * Backwards compate
 *
 * @param $content
 *
 * @return string
 */
function kses_wrapper( $content ) {
	return email_kses( $content );
}

/**
 * Add more specialized attributes to the allowed css filter
 *
 * @param $attr
 *
 * @return mixed
 */
function more_allowed_css( $attr ) {

	$attr[] = 'display';
	$attr[] = 'outline';
	$attr[] = 'Margin';
	$attr[] = '-webkit-text-size-adjust';
	$attr[] = '-ms-text-size-adjust';
	$attr[] = 'mso-line-height-rule';
	$attr[] = 'mso-text-raise';
	$attr[] = 'mso-padding-alt';
	$attr[] = 'mso-border-alt';
	$attr[] = 'mso-table-lspace';
	$attr[] = 'mso-table-rspace';
	$attr[] = 'mso-style-priority';
	$attr[] = 'mso-hide';
	$attr[] = 'v-text-anchor';
	$attr[] = '-ms-interpolation-mode';
	$attr[] = 'outline';
	$attr[] = 'table-layout';
	$attr[] = 'background-repeat';
	$attr[] = 'background';

	return $attr;
}

/**
 * More tags for the kses
 *
 * @param $tags
 *
 * @return mixed
 */
function more_allowed_tags( $tags ) {
//	$tags['!DOCTYPE'] = [
//		'html' => true,
//		'PUBLIC' => true,
//	];
	$tags['html']             = [ 'dir' => true, 'xlmns' => true, 'xmlns:o' => true ];
	$tags['head']             = [ 'xlmns' => true, 'xmlns:o' => true, ];
	$tags['meta']             = [ 'charset' => true, 'content' => true, 'name' => true, 'http-equiv' => true, ];
	$tags['title']            = [];
	$tags['style']            = [ 'type' => true ];
	$tags['link']             = [ 'href' => true, 'rel' => true ];
	$tags['center']           = [ 'id' => true, 'class' => true, 'style' => true, ];
	$tags['body']             = [ 'id' => true, 'class' => true, 'style' => true, ];
	$tags['td']['background'] = true;
	$tags['table']['role']    = true;
	$tags['table']['height']    = true;
	$tags['table']['width']    = true;

	// MSO
	$tags['xml'] = [];
	$tags['w']   = [];
	$tags['o']   = [];
	$tags['v']   = [
		'xmlns:v'        => true,
		'xmlns:w'        => true,
		'esdevVmlButton' => true,
		'arcsize'        => true,
		'stroke'         => true,
		'fillcolor'      => true,
		'inset'          => true,
		'style'          => true,
		'fill'           => true,
		'type'           => true,
		'src'            => true,
		'color'          => true,
	];

	// Common unsupported tags
	unset( $tags['script'] );
	unset( $tags['embed'] );
	unset( $tags['audio'] );
	unset( $tags['video'] );
	unset( $tags['form'] );
	unset( $tags['select'] );
	unset( $tags['input'] );
	unset( $tags['button'] );
	unset( $tags['iframe'] );
	unset( $tags['menu'] );

	return $tags;
}

/**
 * Imported HTML Might have wonky style attributes
 *
 * @param $html
 *
 * @return array|string|string[]|null
 */
function normalize_style_attribute_quotes( $html ) {

	return preg_replace_callback(
		'/style\s*=\s*([\'"])(.*?)\1/is',
		function ( $matches ) {

			$style = $matches[2];

			// Convert any double quotes inside the style value to single quotes.
			$style = str_replace( '"', "'", $style );

			// Normalize whitespace a bit.
			$style = trim( $style );

			// Always return style="" using double quotes.
			return 'style="' . esc_attr( $style ) . '"';
		},
		$html
	);
}

/**
 * Strip quotes ONLY from font-family declarations before wp_kses().
 *
 * Example:
 * font-family:arial, "helvetica neue", sans-serif;
 *
 * becomes:
 *
 * font-family:arial, helvetica neue, sans-serif;
 */
function remove_font_family_quotes( $html ) {
	return preg_replace_callback(
		'/font-family\s*:\s*([^";}]+)(;?)/i',  // added `"` because inline style rule might not preserve ending `;`, and `}` because a stylesheet rule might not either
		function ( $matches ) {

			$fonts = $matches[1];
			$end   = $matches[2];

			// Remove all quote characters.
			$fonts = str_replace( [ '"', "'" ], '', $fonts );

			return 'font-family:' . trim( $fonts ) . $end;
		},
		$html
	);
}

/**
 * Re-add quotes around multi-word font family names after wp_kses().
 *
 * Example:
 * font-family:arial, helvetica neue, sans-serif;
 *
 * becomes:
 *
 * font-family:arial, 'helvetica neue', sans-serif;
 */
/**
 * Restore quotes around font-family names that REQUIRE quoting.
 *
 * Will NOT quote:
 * - Generic font families
 * - CSS keywords like inherit/initial/unset
 * - !important
 */
function restore_font_family_quotes( $html ) {

	$generic_fonts = [
		'serif',
		'sans-serif',
		'monospace',
		'cursive',
		'fantasy',
		'system-ui',
		'emoji',
		'math',
		'fangsong',
		'ui-serif',
		'ui-sans-serif',
		'ui-monospace',
		'ui-rounded',
	];

	$css_keywords = [
		'inherit',
		'initial',
		'unset',
		'revert',
		'revert-layer',
	];

	return preg_replace_callback(
		'/font-family\s*:\s*([^;"}]+)(;?)/i', // added `"` because inline style rule might not preserve ending `;`, and `}` because a stylesheet rule might not either
		function ( $matches ) use ( $generic_fonts, $css_keywords ) {

			$value = trim( $matches[1] );

			// Preserve !important separately.
			$important = '';

			if ( preg_match( '/\s*!important\s*$/i', $value ) ) {
				$value     = preg_replace( '/\s*!important\s*$/i', '', $value );
				$important = ' !important';
			}

			$fonts = array_map( 'trim', explode( ',', $value ) );

			$fonts = array_map(
				function ( $font ) use ( $generic_fonts, $css_keywords ) {

					$font = trim( $font );

					if ( $font === '' ) {
						return $font;
					}

					$lower = strtolower( $font );

					// Skip generic families.
					if ( in_array( $lower, $generic_fonts, true ) ) {
						return $font;
					}

					// Skip CSS keywords.
					if ( in_array( $lower, $css_keywords, true ) ) {
						return $font;
					}

					// Already quoted.
					if (
						preg_match( '/^".*"$/', $font ) ||
						preg_match( "/^'.*'$/", $font )
					) {
						return $font;
					}

					$needs_quotes = false;

					// Starts with number.
					if ( preg_match( '/^[0-9]/', $font ) ) {
						$needs_quotes = true;
					}

					// Contains whitespace.
					if ( preg_match( '/\s/', $font ) ) {
						$needs_quotes = true;
					}

					// Contains special characters.
					if ( preg_match( '/[^a-zA-Z0-9_-]/', $font ) ) {
						$needs_quotes = true;
					}

					if ( $needs_quotes ) {
						return "'" . $font . "'";
					}

					return $font;
				},
				$fonts
			);

			return 'font-family:' . implode( ', ', $fonts ) . $important . $matches[2];
		},
		$html
	);
}

/**
 * Repair font-family declarations in a stylesheet that were mangled by an older restore_font_family_quotes().
 *
 * That function used to read past the closing `}` of a rule whose last declaration was a font-family
 * (the editor drops the final `;`), producing `font-family:Arial, 'sans-serif}'` and sometimes
 * swallowing the start of the following rule into the quoted string. Saved email CSS is not regenerated
 * until the email is edited, so undo the damage when the CSS is read.
 *
 * @param string $css
 *
 * @return string
 */
function repair_font_family_quotes( $css ) {

	if ( ! is_string( $css ) || ! str_contains( $css, "'" ) ) {
		return $css;
	}

	return preg_replace(
		'/(font-family\s*:[^;{}]*?)\'([^\'{};]*)\}([^\']*)\'/i',
		'$1$2}$3',
		$css
	);
}

/**
 * Make the images in rendered block email content hold up in clients that drop <style> blocks.
 *
 * - Adds an inline `max-width:100%` to images that are sized fluidly (`height:auto`), so they shrink with
 *   their container without needing `img{max-width:100%}` from the head.
 * - Removes `height="auto"`, which is not a valid attribute value (the inline `height:auto` does the work).
 *
 * @param string $html
 *
 * @return string
 */
function make_email_images_fluid( $html ) {

	if ( ! is_string( $html ) || stripos( $html, '<img' ) === false ) {
		return $html;
	}

	$tags = new \WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag( 'img' ) ) {

		$style    = trim( (string) $tags->get_attribute( 'style' ) );
		$height   = $tags->get_attribute( 'height' );
		$has_auto = is_string( $height ) && strtolower( trim( $height ) ) === 'auto';
		$fluid    = $has_auto || preg_match( '/(^|;)\s*height\s*:\s*auto/i', $style );

		if ( $has_auto ) {
			$tags->remove_attribute( 'height' );
		}

		if ( $fluid && ! preg_match( '/(^|;)\s*max-width\s*:/i', $style ) ) {
			$style = $style ? rtrim( $style, ';' ) . ';' : '';
			$tags->set_attribute( 'style', $style . 'max-width:100%' );
		}
	}

	return $tags->get_updated_html();
}

/**
 * The declarations of a block of CSS, `color: #000; font-family: 'Open Sans', sans-serif` as property => value.
 *
 * @param string $declarations
 *
 * @return string[]
 */
function parse_css_declarations( $declarations ) {

	$parsed = [];
	$part   = '';
	$quote  = '';
	$parens = 0;
	$parts  = [];
	$length = strlen( $declarations );

	// split on the ; that aren't in quotes or in parentheses, like in url(data:image/png;base64,...)
	for ( $i = 0; $i < $length; $i ++ ) {

		$char = $declarations[ $i ];

		if ( $quote ) {
			if ( $char === $quote ) {
				$quote = '';
			}
		} else if ( $char === '"' || $char === "'" ) {
			$quote = $char;
		} else if ( $char === '(' ) {
			$parens ++;
		} else if ( $char === ')' && $parens > 0 ) {
			$parens --;
		} else if ( $char === ';' && ! $parens ) {
			$parts[] = $part;
			$part    = '';
			continue;
		}

		$part .= $char;
	}

	$parts[] = $part;

	foreach ( $parts as $part ) {

		$colon = strpos( $part, ':' );

		if ( $colon === false ) {
			continue;
		}

		$property = strtolower( trim( substr( $part, 0, $colon ) ) );
		$value    = trim( substr( $part, $colon + 1 ) );

		if ( $property === '' || $value === '' || ! preg_match( '/^[a-z-]+$/', $property ) ) {
			continue;
		}

		$parsed[ $property ] = $value;
	}

	return $parsed;
}

/**
 * The rules of the CSS of the blocks that style a tag inside of a block, like `#b-ID a{color:#000}`, in the order that
 * they are written. Rules for anything else, like classes or media queries, are left out.
 *
 * @param string $css
 *
 * @return array[] each is [ 'block' => 'b-ID', 'tag' => 'a', 'style' => [ 'color' => '#000' ] ]
 */
function parse_block_tag_rules( $css ) {

	$css    = preg_replace( '#/\*.*?\*/#s', '', (string) $css );
	$length = strlen( $css );
	$rules  = [];
	$i      = 0;

	while ( $i < $length ) {

		$open = strpos( $css, '{', $i );

		if ( $open === false ) {
			break;
		}

		$selectors = trim( substr( $css, $i, $open - $i ) );
		$depth     = 1;
		$j         = $open + 1;

		// find where it ends, a media query has rules inside of it
		while ( $j < $length && $depth > 0 ) {

			if ( $css[ $j ] === '{' ) {
				$depth ++;
			} else if ( $css[ $j ] === '}' ) {
				$depth --;
			}

			$j ++;
		}

		$body = substr( $css, $open + 1, $j - $open - 2 );
		$i    = $j;

		if ( $selectors === '' || $selectors[0] === '@' ) {
			continue;
		}

		$style = null;

		foreach ( explode( ',', $selectors ) as $selector ) {

			if ( ! preg_match( '/^#(b-[\w-]+)\s+(a|p|li|h[1-6])$/i', trim( $selector ), $matches ) ) {
				continue;
			}

			$style = $style ?? parse_css_declarations( $body );

			if ( $style ) {
				$rules[] = [
					'block' => $matches[1],
					'tag'   => strtolower( $matches[2] ),
					'style' => $style,
				];
			}
		}
	}

	return $rules;
}

/**
 * Give the elements in the blocks that have no style of their own the styles that the CSS of the blocks has for them.
 *
 * The editor puts an inline style on the tags that it can see in a text block, and the block's CSS has rules for the
 * rest. What a replacement code adds, like the list of links of {files}, is not in the block until the email is built, so
 * it is only styled by the rules in the head, which some email clients drop. The elements that already have a
 * style are left as they are.
 *
 * @param string $html
 * @param string $css the CSS of the blocks, with rules like `#b-ID a{color:#000}`
 *
 * @return string
 */
function inline_block_tag_styles( $html, $css ) {

	if ( ! is_string( $html ) || $html === '' || ! is_string( $css ) || $css === '' ) {
		return $html;
	}

	$rules = parse_block_tag_rules( $css );

	if ( ! $rules ) {
		return $html;
	}

	$void  = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' ];
	$tags  = new \WP_HTML_Tag_Processor( $html );
	$stack = []; // the elements that are open, with the id of the block if they are one

	while ( $tags->next_tag( [ 'tag_closers' => 'visit' ] ) ) {

		$name = strtolower( $tags->get_tag() );

		if ( $tags->is_tag_closer() ) {

			// close the element and whatever was left open inside of it
			for ( $k = count( $stack ) - 1; $k >= 0; $k -- ) {
				if ( $stack[ $k ]['tag'] === $name ) {
					$stack = array_slice( $stack, 0, $k );
					break;
				}
			}

			continue;
		}

		$blocks = array_filter( array_column( $stack, 'block' ) );

		if ( $blocks && trim( (string) $tags->get_attribute( 'style' ) ) === '' ) {

			$style = [];

			// the rules that are written last win, they have the same specificity
			foreach ( $rules as $rule ) {
				if ( $rule['tag'] === $name && in_array( $rule['block'], $blocks, true ) ) {
					$style = array_merge( $style, $rule['style'] );
				}
			}

			if ( $style ) {
				$tags->set_attribute( 'style', implode( ';', array_map( function ( $property, $value ) {
					return "$property:$value";
				}, array_keys( $style ), $style ) ) );
			}
		}

		if ( ! in_array( $name, $void, true ) ) {

			$id = $tags->get_attribute( 'id' );

			$stack[] = [
				'tag'   => $name,
				'block' => is_string( $id ) && preg_match( '/^b-[\w-]+$/', $id ) ? $id : '',
			];
		}
	}

	return $tags->get_updated_html();
}

/**
 * A block's settings as JSON for its comment, like JSON.stringify() but with < and > escaped
 *
 * Escaping < and > means the settings can never contain --> or <!--, so a value like a video title can't end the
 * comment early or start another one. The editor writes them the same way, see blockCommentProps().
 *
 * @param array|object $settings
 *
 * @return string
 */
function block_comment_json( $settings ): string {
	return (string) wp_json_encode( $settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
}

/**
 * Take the block editor's comments out of some content, so they can be sanitized as data rather than as HTML
 *
 * Sanitizing a block's comment as HTML breaks its settings: slashes are taken out (so \" becomes " and the JSON is
 * invalid), -- becomes -, and > becomes &gt;. Instead, a comment whose settings are valid JSON is written again with
 * block_comment_json(), which keeps every value and can't contain anything that would end the comment. A comment
 * whose settings aren't valid JSON is left where it is, to be sanitized as before.
 *
 * Settings are found like Email_Block_Document does: the comment ends at the first --> after which what follows the
 * id is valid JSON, so older content with --> inside a value is still read.
 *
 * @param string   $content
 * @param string[] $comments the sanitized comments, by the placeholder that stands in for each
 *
 * @return string the content with placeholders
 */
function mask_block_comments( string $content, array &$comments ): string {

	$out    = '';
	$offset = 0;
	$key    = wp_generate_uuid4();

	while ( preg_match( '/<!--\s*(\/?)\s*([a-z]+):([A-Za-z0-9-]+)(?=[\s{]|-->)/', $content, $match, PREG_OFFSET_CAPTURE, $offset ) ) {

		$start    = $match[0][1];
		$closing  = $match[1][0] === '/';
		$type     = $match[2][0];
		$id       = $match[3][0];
		$after_id = $start + strlen( $match[0][0] );

		$comment = null;
		$end     = 0;
		$search  = $after_id;

		for ( $i = 0; $i < 50; $i ++ ) {

			$close = strpos( $content, '-->', $search );

			if ( $close === false ) {
				break;
			}

			$middle = trim( substr( $content, $after_id, $close - $after_id ) );

			if ( $middle === '' ) {
				$comment = $closing ? "<!--/$type:$id-->" : "<!--$type:$id-->";
				$end     = $close + 3;
				break;
			}

			if ( $closing || $middle[0] !== '{' ) {
				break;
			}

			// objects, so {} stays {} rather than becoming []
			$settings = json_decode( $middle );

			if ( is_object( $settings ) ) {
				$comment = "<!--$type:$id " . block_comment_json( $settings ) . '-->';
				$end     = $close + 3;
				break;
			}

			$search = $close + 3;
		}

		if ( $comment === null ) {
			$out    .= substr( $content, $offset, $after_id - $offset );
			$offset = $after_id;
			continue;
		}

		$placeholder              = '%%gh-block-comment-' . $key . '-' . count( $comments ) . '%%';
		$comments[ $placeholder ] = $comment;

		$out    .= substr( $content, $offset, $start - $offset ) . $placeholder;
		$offset = $end;
	}

	return $out . substr( $content, $offset );
}

/**
 * Compat for email links and replacements
 *
 * @param $content
 *
 * @return string
 */
function email_kses( $content ) {

	// KSES does not like RBG values...
	$content = safe_css_filter_rgb_to_hex( $content );
	$content = remove_font_family_quotes( $content ); // we'll add them back later

	// the block editor's comments are data, see mask_block_comments()
	$block_comments = [];
	$content        = mask_block_comments( (string) $content, $block_comments );

	add_filter( 'wp_kses_allowed_html', __NAMESPACE__ . '\more_allowed_tags' );
	add_filter( 'safe_style_css', __NAMESPACE__ . '\more_allowed_css' );

	// Basic protocols
	$basic_protocols = [ 'http', 'https', 'mailto', 'mms', 'sms', 'svn', 'tel', 'fax' ];

	// Weird protocols for replacements compatibility
	$wacky_protocols = [
		'{confirmation_link_raw.{auto_login_link.https',
		'{confirmation_link_raw.{auto_login_link.https',
		'{confirmation_link.{auto_login_link.http',
		'{confirmation_link.{auto_login_link.http',
		'{confirmation_link_raw.https',
		'{confirmation_link_raw.http',
		'{confirmation_link.https',
		'{confirmation_link.http',
		'{auto_login_link.{confirmation_link_raw.https',
		'{auto_login_link.{confirmation_link_raw.http',
		'{auto_login_link.https',
		'{auto_login_link.http',
		'replacement', // hacky trick to allow replacements in URI elements
	];

	$content = kses( $content, 'post', array_merge( $basic_protocols, $wacky_protocols ) );

	remove_filter( 'wp_kses_allowed_html', __NAMESPACE__ . '\more_allowed_tags' );
	remove_filter( 'safe_style_css', __NAMESPACE__ . '\more_allowed_css' );

	$content = restore_font_family_quotes( $content ); // restore quotes

	// remove the replacement protocol, and check what's left the way kses would have, so replacement:javascript: can't
	// become javascript:. A URL that starts with a replacement, like {contact.website}, has no scheme yet.
	$protocols = array_merge( $basic_protocols, array_diff( $wacky_protocols, [ 'replacement' ] ) );

	$content = preg_replace_callback(
		'/(src|href)=("|\')replacement:(.*?)\2/i',
		function ( $match ) use ( $protocols ) {
			$url = $match[3];

			if ( strpos( $url, '{' ) !== 0 ) {
				$url = wp_kses_bad_protocol( $url, $protocols );
			}

			return $match[1] . '=' . $match[2] . $url . $match[2];
		},
		$content
	);

	return strtr( $content, $block_comments );
}

/**
 * Add some filters....
 *
 * @param $content
 *
 * @return mixed
 */
function add_safe_style_attributes_to_email( $content ) {
	add_filter( 'safe_style_css', __NAMESPACE__ . '\_safe_display_css' );

	return $content;
}

/**
 * Add display to list of allowed attributes
 *
 * @param $attributes
 *
 * @return array
 */
function _safe_display_css( $attributes ) {
	$attributes[] = 'display';

	return $attributes;
}

/**
 * Convert all RGB to HEX in content.
 *
 * @param $content
 *
 * @return mixed
 */
function safe_css_filter_rgb_to_hex( $content ) {
	return preg_replace_callback( '/rgb\((\d{1,3}), ?(\d{1,3}), ?(\d{1,3})\)/', __NAMESPACE__ . '\_safe_css_filter_rgb_to_hex_callback', $content );
}

/**
 * @param $matches
 *
 * @return string
 */
function _safe_css_filter_rgb_to_hex_callback( $matches ) {
	return rgb2hex( $matches[1], $matches[2], $matches[3] );
}

/**
 * Convert RGB to HEX.
 *
 * @param     $r
 * @param int $g
 * @param int $b
 *
 * @return string
 */
function rgb2hex( $r, $g = - 1, $b = - 1 ) {
	if ( is_array( $r ) && sizeof( $r ) == 3 ) {
		list( $r, $g, $b ) = $r;
	}

	$r = intval( $r );
	$g = intval( $g );
	$b = intval( $b );

	$r = dechex( $r < 0 ? 0 : ( $r > 255 ? 255 : $r ) );
	$g = dechex( $g < 0 ? 0 : ( $g > 255 ? 255 : $g ) );
	$b = dechex( $b < 0 ? 0 : ( $b > 255 ? 255 : $b ) );

	$color = ( strlen( $r ) < 2 ? '0' : '' ) . $r;
	$color .= ( strlen( $g ) < 2 ? '0' : '' ) . $g;
	$color .= ( strlen( $b ) < 2 ? '0' : '' ) . $b;

	return '#' . $color;
}

/**
 * Strip the hieght attribute from any images since
 *
 * @param $content
 *
 * @return string|string[]|null
 */
function remove_image_width( $content ) {
	return preg_replace( "/<img(.*) width=\"[0-9]+\"(.*)\/>/", "<img$1$2/>", $content );
}

/**
 * Strip the hieght attribute from any images since
 *
 * @param $content
 *
 * @return string|string[]|null
 */
function remove_image_height( $content ) {
	return preg_replace( "/<img(.*) height=\"[0-9]+\"(.*)\/>/", "<img$1$2/>", $content );
}

add_filter( 'tiny_mce_before_init', __NAMESPACE__ . '\tiny_mce_before_init' );

// Add listener for on lick event
function tiny_mce_before_init( $initArray ) {

	// the setup of the editors of other pages, and of other plugins, isn't replaced
	if ( ! is_admin_groundhogg_page() ) {
		return $initArray;
	}

	$initArray['setup'] = <<<JS
[function(ed) {
    ed.on( 'click', function(ed, e) {
        jQuery(document).trigger( 'to_mce' );
    });

}][0]
JS;

	return $initArray;
}

// Add the phone to the contact methods!
add_filter( 'user_contactmethods', __NAMESPACE__ . '\add_phone_contact_method', 99, 2 );

/**
 * Add a user contact method
 *
 * @param $methods
 * @param $user
 *
 * @return mixed
 */
function add_phone_contact_method( $methods, $user ) {
	$methods['phone'] = __( 'Phone', 'groundhogg' );

	return $methods;
}

add_filter( 'user_phone_label', function ( $label ) {
	return 'Mobile Number </label> <div style="font-weight: 400">Include <code>+</code> and country code.</div><label>';
} );

/**
 * Removes the dimensions from thumbnails outputted by get_the_post_thumbnail()
 *
 * @param $html
 *
 * @return array|string|string[]|null
 */
function remove_thumbnail_dimensions( $html ) {
	return preg_replace( '/(width|height)=\"\d*\"\s/', "", $html );
}

/**
 * Pass back a new local time for the contact details card
 *
 * @param array $response
 * @param array $data
 * @param       $screen_id
 *
 * @return array
 */
function maybe_refresh_local_time( array $response, array $data, $screen_id ) {

	if ( ! isset_not_empty( $data, 'groundhogg-refresh-local-time' ) ) {
		return $response;
	}

	$contact_id = absint( $data['groundhogg-refresh-local-time'] );
	$contact    = new Contact( $contact_id );

	if ( ! $contact->exists() ) {
		return $response;
	}

	$today   = new DateTimeHelper();
	$local   = new DateTimeHelper( 'now', $contact->get_time_zone( false ) );
	$display = $today->wpDateFormat() === $local->wpDateFormat() ? $local->time_i18n() : $local->wpDateTimeFormat();

	$display = html()->e( 'abbr', [ 'title' => $local->wpDateTimeFormat() ], $display );

	$response['groundhogg-refresh-local-time'] = [ 'local_time' => $display ];

	return $response;
}

add_filter( 'heartbeat_received', __NAMESPACE__ . '\maybe_refresh_local_time', 10, 3 );
