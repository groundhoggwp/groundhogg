<?php

namespace Groundhogg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTML
 *
 * Helper class for reusable html markup. Mostly input steps and form steps.
 *
 * @since       File available since Release 0.1
 * @author      Adrian Tobey <info@groundhogg.io>
 * @copyright   Copyright (c) 2018, Groundhogg Inc.
 * @license     https://opensource.org/licenses/GPL-3.0 GNU Public License v3
 * @package     Includes
 */
class HTML {

	const INPUT = 'input';
	const NUMBER = 'number';
	const BUTTON = 'button';
	const TOGGLE = 'toggle';
	const CHECKBOX = 'checkbox';
	const CHECKBOXES = 'checkboxes';
	const MODAL_LINK = 'modal_link';
	const RANGE = 'range';
	const TEXTAREA = 'textarea';
	const ROUND_ROBIN = 'round_robin';
	const SELECT2 = 'select2';
	const TAG_PICKER = 'tag_picker';
	const FONT_PICKER = 'font_picker';
	const DATE_PICKER = 'date_picker';
	const LINK_PICKER = 'link_picker';
	const COLOR_PICKER = 'color_picker';
	const IMAGE_PICKER = 'image_picker';
	const BENCHMARK_PICKER = 'benchmark_picker';
	const META_KEY_PICKER = 'meta_key_picker';
	const META_PICKER = 'meta_picker';
	const DROPDOWN = 'dropdown';
	const DROPDOWN_CONTACTS = 'dropdown_contacts';
	const DROPDOWN_EMAILS = 'dropdown_emails';
	const DROPDOWN_OWNERS = 'dropdown_owners';
	const DROPDOWN_SMS = 'dropdown_sms';

	/**
	 * @param        $inputs
	 * @param string $prefix
	 */
	public function hidden_inputs( $inputs, $prefix = '' ) {

		if ( empty( $inputs ) ) {
			return;
		}

		foreach ( $inputs as $name => $value ) {

			$name = $prefix ? sprintf( '%s[%s]', $prefix, $name ) : $name;

			if ( is_array( $value ) ) {
				$this->hidden_inputs( $value, $name );
			} else {
				$this->frag( $this->input( [
					'type'  => 'hidden',
					'name'  => $name,
					'value' => $value
				] ), true );
			}
		}
	}

	/**
	 * Turn the GET into inputs for a nav form
	 *
	 * @param bool $echo
	 *
	 * @return string
	 */
	public function hidden_GET_inputs( $echo = true ) {
		$html = '';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- used search form
		foreach ( $_GET as $key => $value ) {

			$html .= $this->input( [
				'type'  => 'hidden',
				'name'  => sanitize_key( $key ),
				'value' => sanitize_text_field( $value )
			] );
		}

		if ( $echo ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- safely generated HTML
			echo $html;
		}

		return $html;

	}

	/**
	 * Handle the list table column heaaders
	 *
	 * @param array $cols
	 */
	public function list_table_column_headers( $cols = [] ) {
		foreach ( $cols as $col => $name ):

			if ( is_array( $name ) ):
				$atts = $name;

				wp_parse_args( $atts, [
					'tag'  => 'th',
					'name' => ''
				] );

				$name = $atts['name'];
				$tag  = $atts['tag'];
				unset( $atts['name'] );
				unset( $atts['tag'] );

				echo sprintf( '<%1$s %2$s>%3$s</%1$s>',
                    esc_html( $tag ),
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- safely generated attributes
                    array_to_atts( $atts ),
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped upstream
                    $name
                );

			else: ?>
                <th><?php echo wp_kses_post( $name ); ?></th>
			<?php endif;
		endforeach;
	}

	/**
	 * @param array $args
	 * @param array $cols
	 * @param array $rows
	 * @param bool  $footer
	 */
	public function list_table( $args = [], $cols = [], $rows = [], $footer = true ) {
		$args = wp_parse_args( $args, [
			'class' => ''
		] );

		$args['class'] .= ' wp-list-table widefat fixed striped';

		?>
        <table <?php
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- safely generated attributes
        echo array_to_atts( $args ); ?> >
            <thead>
            <tr>
				<?php $this->list_table_column_headers( $cols ); ?>
            </tr>
            </thead>
            <tbody>
			<?php if ( ! empty( $rows ) ): ?>

				<?php foreach ( $rows as $row => $cells ): ?>
                    <tr>
						<?php foreach ( $cells as $cell => $content ): ?>
                            <td><?php
                                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- content here should be escaped upstream
                                echo $content; ?></td>
						<?php endforeach; ?>
                    </tr>
				<?php endforeach; ?>
			<?php else:

				$col_span = count( $cols );
				$this->frag( $this->wrap( esc_html__( 'No items found.', 'groundhogg' ), 'td', [ 'colspan' => $col_span ] ), true );

			endif; ?>
            </tbody>
			<?php if ( $footer ): ?>
                <tfoot>
				<?php $this->list_table_column_headers( $cols ); ?>
                </tfoot>
			<?php endif; ?>
        </table>
		<?php
	}

	/**
	 * @param $columns array [ 'key' => 'Name' ]
	 *
	 * @return void
	 */
	public function export_columns_table( $columns ) {

		$this->list_table( [
			'class' => 'export-table'
		], [
			[
				'class' => 'check-column',
				'name'  => "<input type='checkbox' value='1' class='select-all'>",
				'tag'   => 'td'
			],
			__( 'Pretty Name', 'groundhogg' ),
			__( 'Field ID', 'groundhogg' ),
		], array_map_with_keys( $columns, function ( $label, $key ) {
			return [
				$this->checkbox( [
					'label'   => '',
					'type'    => 'checkbox',
					'name'    => 'headers[' . $key . ']',
					'value'   => '1',
					'checked' => false,
				] ),
				esc_html( $label ),
				code_it( esc_html( $key ) )
			];
		} ) );

	}

	public function tabs( $tabs = [], $active_tab = false, $class = "nav-tab-wrapper" ) {
		if ( empty( $tabs ) ) {
			return;
		}

		if ( ! $active_tab ) {
			$active_tab = get_request_var( 'tab' );

			// Get first Tab
			if ( ! $active_tab ) {
				$tab_keys   = array_keys( $tabs );
				$active_tab = array_shift( $tab_keys );
			}
		}

		?>
        <h2 class="<?php echo esc_attr( $class ); ?>">
			<?php foreach ( $tabs as $id => $tab ):

				$this->frag( $this->e( 'a', [
					'href'  => add_query_arg( [ 'tab' => $id ], get_request_uri() ),
					'class' => 'nav-tab' . ( $active_tab == $id ? ' nav-tab-active' : '' ),
				], esc_html( $tab ) ), true );

			endforeach; ?>
        </h2>
		<?php
	}

	/**
	 * Start a form table cuz we use LOTS of those!!!
	 *
	 * @param array $args
	 */
	public function start_form_table( $args = [] ) {
		$args = wp_parse_args( $args, [
			'title' => '',
			'class' => ''
		] );

		if ( ! empty( $args['title'] ) ) {
			?><h3><?php echo esc_html( $args['title'] ); ?></h3><?php
		}
		?>
        <table class="form-table <?php echo esc_attr( $args['class'] ) ?>">
        <tbody>
		<?php
	}

	public function start_row( $args = [] ) {
		$args = wp_parse_args( $args, [
			'title' => '',
			'class' => '',
			'id'    => ''
		] );

		printf( "<tr title='%s' class='%s' id='%s'>",
			esc_attr( $args['title'] ),
			esc_attr( $args['class'] ),
			esc_attr( $args['id'] ) );
	}

	public function end_row( $args = [] ) {
		printf( "</tr>" );
	}

	public function th( $content, $args = [] ) {
		if ( is_array( $content ) ) {
			$content = implode( '', $content );
		}

		$args = wp_parse_args( $args, [
			'title' => '',
			'class' => '',
		] );

		$this->frag( $this->wrap( $content, 'th', $args ), true );
	}

	public function td( $content, $args = [] ) {
		if ( is_array( $content ) ) {
			$content = implode( '', $content );
		}

		$args = wp_parse_args( $args, [
			'title' => '',
			'class' => '',
		] );

		$this->frag( $this->wrap( $content, 'td', $args ), true );
	}

	/**
	 * Return P description.
	 *
	 * @param $text
	 *
	 * @return string
	 */
	public function description( $text ) {
		return sprintf( '<p class="description">%s</p>', $text );
	}

	/**
	 * Add a form table row
	 *
	 * @param array $args
	 * @param bool  $tr_wrap whether the control should be wrapped in a TR tag
	 */
	public function add_form_control( $args = [], $tr_wrap = true ) {
		$args = wp_parse_args( $args, [
			'label'       => '',
			'type'        => self::INPUT,
			'field'       => [],
			'description' => ''
		] );

		if ( ! method_exists( $this, $args['type'] ) ) {
			return;
		}

		if ( $tr_wrap ):

			?>
            <tr class="form-row">
                <th><?php echo esc_html( $args['label'] ); ?></th>
                <td><?php
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- expected upstream escaping
                    echo call_user_func( [ $this, $args['type'] ], $args['field'] );
					if ( ! empty( $args['description'] ) ) {
						?><p class="description"><?php echo wp_kses_post( $args['description'] ); ?></p><?php
					} ?></td>
            </tr>
		<?php
		else:
			?>
            <div class="form-row">
                <label><?php echo esc_html( $args['label'] ); ?><?php
	                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- expected upstream escaping
                    echo call_user_func( [
						$this,
						$args['type']
					], $args['field'] ); ?></label>
				<?php if ( ! empty( $args['description'] ) ) {
					?><p class="description"><?php echo wp_kses_post( $args['description'] ); ?></p><?php
				} ?>
            </div>
		<?php
		endif;
	}

	/**
	 * Wrap arbitraty HTML in another element
	 *
	 * @param string $content HTML that is output as it is, use esc_html() on text
	 * @param string $e
	 * @param array  $atts
	 *
	 * @return string
	 */
	public function wrap( $content = '', $e = 'div', $atts = [] ) {
		if ( is_array( $content ) ) {
			$content = implode( '', $content );
		}

		$e = $this->tag_name( $e );

		return '<' . trim( $e . ' ' . array_to_atts( $atts ) ) . '>' . $content . '</' . $e . '>';
	}

	/**
	 * Make sure an element name is just a tag name.
	 *
	 * esc_html() is not enough for the tag name position: it leaves / = ( ) alone,
	 * so a name like svg/onload=alert(1) would come out as an active element.
	 *
	 * @param mixed  $tag
	 * @param string $fallback used when $tag is not a valid tag name
	 *
	 * @return string
	 */
	public function tag_name( $tag, $fallback = 'div' ) {
		$tag = is_string( $tag ) ? trim( $tag ) : '';

		return preg_match( '/^[a-z][a-z0-9-]*$/i', $tag ) ? $tag : $fallback;
	}

	/**
	 * Generate an html element.
	 *
	 * @param string $tag
	 * @param array  $atts
	 * @param string $content HTML that is output as it is, use esc_html() on text
	 * @param bool   $self_closing
	 * @param bool   $echo
	 *
	 * @return string
	 */
	public function e( $tag = 'div', $atts = [], $content = '', $unused = false, $echo = false ) {

		$tag = $this->tag_name( $tag );

		$self_closing = in_array( strtolower( $tag ), [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' ] );

		if ( ! $self_closing ) {
			$html = $this->wrap( $content, $tag, $atts );
		} else {
			$html = sprintf( '<%1$s %2$s/>', $tag, array_to_atts( $atts ) );
		}

		if ( $echo === true ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $html;
		}

		return $html;
	}

	/**
	 * Helps creating links
	 *
	 * <a href="#baz">foobar</a>
	 *
	 * @param $href
	 * @param $text
	 * @param $attrs
	 *
	 * @return string
	 */
	public function a( $href = '', $text = '', $attrs = [], $echo = false ) {
		return $this->e( 'a', wp_parse_args( $attrs, [
			'href' => $href
		] ), $text, false, $echo );
	}


	public function end_form_table() {
		?></tbody></table><?php
	}

	/**
	 * @param array $args
	 *
	 * @return string
	 */
	public function editor( $args = [] ) {
		$args = wp_parse_args( $args, [
			'id'                  => '',
			'content'             => '',
			'settings'            => [],
			'replacements_button' => false,
		] );

		if ( $args['replacements_button'] ) {
			add_action( 'media_buttons', [
				\Groundhogg\Plugin::$instance->replacements,
				'show_replacements_button'
			] );
		}

		ob_start();

		wp_editor( $args['content'], $args['id'], $args['settings'] );

		if ( $args['replacements_button'] ) {
			remove_action( 'media_buttons', [
				\Groundhogg\Plugin::$instance->replacements,
				'show_replacements_button'
			] );
		}

		return ob_get_clean();
	}

	/**
	 * Output a simple input field
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function input( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'type'        => 'text',
			'name'        => '',
			'id'          => '',
			'class'       => 'regular-text',
			'value'       => '',
			'placeholder' => '',
		) );

		$specials = [
			'required',
			'checked',
			'multiple'
		];

		// Backwards compat.
		foreach ( $specials as $special ) {
			if ( ! isset_not_empty( $a, $special ) ) {
				unset( $a[ $special ] );
			}
		}

		if ( isset_not_empty( $a, 'attributes' ) && is_array( $a['attributes'] ) ) {
			$a = array_merge( $a, $a['attributes'] );
			unset( $a['attributes'] );
		}

		$html = $this->e( 'input', $a );

		return apply_filters( 'groundhogg/html/input', $html, $a );
	}

	/**
	 * Wrapper function for the INPUT
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function number( $args = [] ) {

		$a = wp_parse_args( $args, array(
			'type'        => 'number',
			'name'        => '',
			'id'          => '',
			'class'       => 'regular-text',
			'value'       => '',
			'attributes'  => '',
			'placeholder' => '',
//			'min'         => 0,
//			'max'         => 999999999,
			'step'        => 1
		) );

		return apply_filters( 'groundhogg/html/number', $this->input( $a ), $a );
	}

	/**
	 * Output a button
	 *
	 * @param string $text
	 * @param array  $args
	 * @param bool   $echo
	 *
	 * @return string
	 */
	public function button( $args = [], $echo = false ) {

		$a = wp_parse_args( $args, array(
			'type'  => 'button',
			'text'  => '',
			'name'  => '',
			'id'    => '',
			'class' => 'button button-secondary',
			'value' => '',
		) );

		$text = $a['text'];
		unset( $a['text'] );

		return apply_filters( 'groundhogg/html/button', $this->e( 'button', $a, $text, false, $echo ), $a );
	}

	/**
	 * @param string   $text
	 * @param array    $options
	 * @param string   $type
	 * @param callable $option_callback
	 *
	 * @return string
	 */
	public function dropdown_button( $text = '', $options = [], $type = 'secondary', $option_callback = null ) {

		if ( ! is_callable( $option_callback ) ) {
			$option_callback = function ( $option, $key ) {
				return $this->e( 'li', [ 'class' => 'gh-dropdown-menu-option', 'id' => 'option-' . $key ], $option );
			};
		}

		return $this->e( 'div', [ 'class' => 'gh-dropdown-button-wrap' ], [
			$this->button( [
				'text'  => $text,
				'class' => implode( ' ', [ 'gh-dropdown-button', 'button-' . $type, 'dropdown' ] ),
				'type'  => 'button'
			] ),
			$this->e( 'ul', [ 'class' => 'gh-dropdown-menu' ], array_map_with_keys( $options, $option_callback ) )
		] );
	}

	/**
	 * Submit button wrapper
	 *
	 * @param array $args
	 * @param bool  $echo
	 *
	 * @return string
	 */
	public function submit( $args = [], $echo = false ) {
		$args = wp_parse_args( $args, [
			'type'  => 'submit',
			'class' => 'button button-primary'
		] );

		return $this->button( $args, $echo );
	}

	/**
	 * Output a checkbox
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function checkbox( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'label'   => '',
			'type'    => 'checkbox',
			'name'    => '',
			'id'      => '',
			'class'   => '',
			'value'   => '1',
			'checked' => false,
			'title'   => '',
		) );

		$label = $a['label'];
		unset( $a['label'] );

		$html = $this->wrap( $this->input( $a ) . ( ! empty( $label ) ? '<span class="checkbox-label">' . $label . '</span>' : '' ), 'label', [ 'class' => 'gh-checkbox-label' ] );

		return apply_filters( 'groundhogg/html/checkbox', $html, $a );
	}

	public function checkboxes( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'    => '',
			'class'   => '',
			'value'   => '1',
			'checked' => [],
			'options' => [],
		) );

		$checked = $a['checked'] ?: [];

		$checkboxes = [];

		foreach ( $a['options'] as $value => $label ) {
			$checkboxes[] = $this->checkbox( [
				'name'    => $a['name'] . '[]',
				'value'   => $value,
				'checked' => in_array( $value, $checked ),
				'label'   => $label
			] );
		}

		return $this->e( 'div', [ 'class' => 'display-flex column gap-5' ], $checkboxes );
	}


	/**
	 * A radio group presented as a row of toggle buttons.
	 *
	 * @param array $args {
	 *     @type string $name     the input name
	 *     @type string $id       the wrapper id, also prefixes the option ids
	 *     @type array  $options  value => label
	 *     @type string $selected the selected value, falls back to the first option if it is not in $options
	 * }
	 *
	 * @return string
	 */
	public function button_toggle( $args = [] ) {
		$a = wp_parse_args( $args, [
			'name'     => '',
			'id'       => '',
			'class'    => '',
			'options'  => [],
			'selected' => '',
		] );

		$options  = $a['options'];
		$selected = (string) $a['selected'];

		if ( ! array_key_exists( $selected, $options ) ) {
			$selected = (string) array_key_first( $options );
		}

		$buttons = [];

		foreach ( $options as $value => $label ) {
			$buttons[] = $this->e( 'label', [ 'class' => 'gh-button-toggle-option' ], [
				$this->e( 'input', [
					'type'    => 'radio',
					'name'    => $a['name'],
					'id'      => $a['id'] ? $a['id'] . '-' . sanitize_key( $value ) : '',
					'value'   => $value,
					'checked' => (string) $value === $selected,
				] ),
				$this->e( 'span', [ 'class' => 'gh-button-toggle-label' ], esc_html( $label ) ),
			] );
		}

		return $this->e( 'div', [
			'id'    => $a['id'],
			'class' => trim( 'gh-button-toggle ' . $a['class'] ),
			'role'  => 'radiogroup',
		], $buttons );
	}

	public function help_icon( $link = '' ) {
		return $this->modal_link( [
			'title'              => 'Help',
			'text'               => '',
			'footer_button_text' => __( 'Close', 'groundhogg' ),
			'id'                 => '',
			'source'             => $link,
			'height'             => 800,
			'width'              => 1000,
			'footer'             => 'true',
			'preventSave'        => 'true',
			'class'              => 'dashicons dashicons-editor-help help-icon'
		] );
	}

	/**
	 * Generate a link that activates the Groundhogg modal
	 *
	 * @param array $args
	 *
	 * @return string
	 */
	public function new_modal_link( $args = [] ) {

		$atts = wp_parse_args( $args, array(
			'text'  => __( 'Open Modal', 'groundhogg' ),
			'class' => 'button button-secondary',
			'id'    => '',
			'href'  => '#target',
			'modal' => []
		) );

		return $this->e( 'a', [
			'id'               => $atts['id'],
			'class'            => $atts['class'] . ' gh-open-modal',
			'href'             => $atts['href'],
			'data-modal-props' => wp_json_encode( $atts['modal'] )
		], $atts['text'] );
	}

	/**
	 * Generate a link that activates the Groundhogg modal
	 *
	 * @param array $args
	 *
	 * @return string
	 */
	public function modal_link( $args = [] ) {
		$atts = wp_parse_args( $args, array(
			'title'              => 'Modal',
			'text'               => __( 'Open Modal', 'groundhogg' ),
			'footer_button_text' => __( 'Save Changes', 'groundhogg' ),
			'id'                 => '',
			'class'              => 'button button-secondary',
			'source'             => '',
			'height'             => 500,
			'width'              => 500,
			'footer'             => 'true',
			'preventSave'        => 'true',
		) );

		enqueue_groundhogg_modal();

		$href = sprintf( "#source=%s&footer=%s&width=%d&height=%d&footertext=%s&preventSave=%s",
			urlencode( $atts['source'] ),
			esc_attr( $atts['footer'] ),
			intval( $atts['width'] ),
			intval( $atts['height'] ),
			urlencode( $atts['footer_button_text'] ),
			esc_attr( $atts['preventSave'] ) );

		unset( $atts['source'] );
		unset( $atts['footer'] );
		unset( $atts['width'] );
		unset( $atts['height'] );
		unset( $atts['footer_button_text'] );
		unset( $atts['preventSave'] );

		$text = $atts['text'];

		unset( $atts['text'] );

		$atts['class'] .= ' trigger-popup';
		$atts['href']  = $href;

		return $this->e( 'a', $atts, $text );
	}

	/**
	 * Wrapper function for the INPUT
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function range( $args = [] ) {

		$a = wp_parse_args( $args, array(
			'type'        => 'range',
			'name'        => '',
			'id'          => '',
			'class'       => 'slider',
			'value'       => '',
			'attributes'  => '',
			'placeholder' => '',
			'min'         => 0,
			'max'         => 99999,
			'step'        => 1
		) );

		return apply_filters( 'groundhogg/html/range', $this->input( $a ), $a );
	}

	/**
	 * Output a simple textarea field
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function textarea( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => '',
			'id'          => '',
			'class'       => 'full-width',
			'value'       => '',
			'cols'        => '',
			'rows'        => '7',
			'placeholder' => '',
		) );

		$value = $a['value'];
		unset( $a['value'] );

		// Shortcodes run on forms, and brackets in a textarea are text to them. They show the same encoded.
		$html = $this->wrap( encode_brackets( esc_html( $value ) ), 'textarea', $a );

		return apply_filters( 'groundhogg/html/textarea', $html, $a );

	}

	/**
	 * Output simple HTML for a dropdown field.
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function dropdown( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'              => '',
			'id'                => '',
			'class'             => '',
			'options'           => array(),
			'selected'          => '',
			'multiple'          => false,
			'option_none'       => __( 'Please select one', 'groundhogg' ),
			'option_none_value' => '',
		) );

		$selected = maybe_explode( $a['selected'] );

		$optionHTML = [];

		if ( isset_not_empty( $a, 'data-placeholder' ) ) {
			$optionHTML[] = $this->e( 'option', [], '', false );
		}

		if ( ! empty( $a['option_none'] ) ) {
			$optionHTML[] = $this->e( 'option', [
				'value'    => $a['option_none_value'],
				'selected' => in_array( $a['option_none_value'], $selected )
			], esc_html( $a['option_none'] ) );
		}

		if ( is_array( get_array_var( $a, 'options' ) ) ) {

			$options = $a['options'];

			foreach ( $options as $value => $name ) {

				/* Include optgroup support */
				if ( is_array( $name ) ) {

					/* Redefine */
					$inner_options = $name;
					$label         = $value;

					$optionHTML[] = sprintf( "<optgroup label='%s'>", $label );

					foreach ( $inner_options as $inner_value => $inner_name ) {

						$optionHTML[] = $this->e( 'option', [
							'value'    => $inner_value,
							'selected' => in_array( $inner_value, $selected ),
						], esc_html( $inner_name ), false );
					}

					$optionHTML[] = "</optgroup>";

				} else {
					$optionHTML[] = $this->e( 'option', [
						'value'    => $value,
						'selected' => in_array( $value, $selected ),
					], esc_html( $name ), false );
				}

			}

		}

		if ( ! $a['multiple'] ) {
			unset( $a['multiple'] );
		}

		unset( $a['option_none'] );
		unset( $a['attributes'] );
		unset( $a['option_none_value'] );
		unset( $a['selected'] );
		unset( $a['options'] );

		return apply_filters( 'groundhogg/html/select', $this->e( 'select', $a, $optionHTML, false ), $a );

	}

	public function select_from_address( $args = [] ) {

		$a = wp_parse_args( $args, array(
			'name'              => 'from_user',
			'id'                => 'from_user',
			'class'             => 'gh-owners',
			'options'           => [],
			'selected'          => '',
			'multiple'          => false,
			'option_none'       => __( 'The Contact\'s Owner', 'groundhogg' ),
			'option_none_value' => 0,
			'exclude'           => []
		) );

		$exclude = wp_parse_id_list( $a['exclude'] );

		if ( empty( $a['options'] ) ) {

			$a['options']['default'] = sprintf( '%s (%s)', get_default_from_name(), get_default_from_email() );

			$owners = apply_filters( 'groundhogg/select_from_users', get_owners() );

			/**
			 * @var $owner \WP_User
			 */
			foreach ( $owners as $owner ) {

				if ( in_array( $owner->ID, $exclude ) ) {
					continue;
				}

				$a['options'][ $owner->ID ] = sprintf( '%s (%s)', $owner->display_name, $owner->user_email );
			}
		}

		return apply_filters( 'groundhogg/html/dropdown_owners', $this->dropdown( $a ), $a );
	}

	/**
	 * Provide a dropdown for possible contact owners.
	 * Includes all ADMINs, MARKETERS, and SALES MANAGERs
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function dropdown_owners( $args = [] ) {

		$a = wp_parse_args( $args, array(
			'name'              => 'owner_id',
			'id'                => 'owner_id',
			'class'             => 'gh-owners',
			'options'           => array(),
			'selected'          => '',
			'multiple'          => false,
			'option_none'       => __( 'Please select an owner', 'groundhogg' ),
			'option_none_value' => 0,
			'exclude'           => [],
            'option_callback'   => fn( $owner ) => sprintf( '%s (%s)', $owner->display_name, $owner->user_email ),
		) );

		$exclude = wp_parse_id_list( $a['exclude'] );

		if ( empty( $a['options'] ) ) {

			$owners = apply_filters( 'groundhogg/select_owners', has_team() ? get_team() : get_owners() );

			/**
			 * @var $owner \WP_User
			 */
			foreach ( $owners as $owner ) {

				if ( in_array( $owner->ID, $exclude ) ) {
					continue;
				}

                if ( $owner->ID === get_current_user_id() ) {
	                $a['options'][ $owner->ID ] = __('Me', 'groundhogg');
                } else {

                    $text = '';

                    if ( is_callable( $a['option_callback'] ) ) {
	                    $text = call_user_func( $a['option_callback'], $owner );
                    }

                    if ( empty( $text ) ) {
	                    $text = $owner->display_name . ' (' . $owner->user_email . ')';
                    }

	                $a['options'][ $owner->ID ] = $text;
                }
            }
		}
		if ( $a['multiple'] ) {
			$a['option_none'] = false;
		}

        unset( $a['option_callback'] );

		return apply_filters( 'groundhogg/html/dropdown_owners', $this->dropdown( $a ), $a );
	}

	/**
	 * @param array $args
	 *
	 * @return string
	 */
	public function round_robin( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'              => 'round_robin',
			'id'                => 'round_robin',
			'class'             => 'gh-select2',
			'data'              => array(),
			'selected'          => '',
			'multiple'          => true,
			'option_none'       => 'Please Select 1 or More Owners',
			'attributes'        => '',
			'option_none_value' => 0,
		) );

		if ( empty( $a['data'] ) ) {

			$owners = get_users( array( 'role__in' => array( 'administrator', 'marketer', 'sales_manager' ) ) );

			/**
			 * @var $owner \WP_User
			 */
			foreach ( $owners as $owner ) {
				$a['data'][ $owner->ID ] = sprintf( '%s (%s)', $owner->display_name, $owner->user_email );
			}

		}

		return apply_filters( 'groundhogg/html/round_robin', $this->select2( $a ), $a );
	}

	/**
	 * Select 2 html input
	 *
	 * @param $args
	 *
	 * @type  $selected array list of $value which are selected
	 * @type  $data     array list of $value => $text options for the select 2
	 *
	 * @return string
	 */
	public function select2( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'              => '',
			'id'                => '',
			'class'             => 'gh-select-2-picker',
			'data'              => [],
			'options'           => [],
			'selected'          => [],
			'multiple'          => false,
			'placeholder'       => __( 'Please select one', 'groundhogg' ),
			'option_none'       => false,
			'option_none_value' => false,
			'tags'              => false,
			'style'             => []
		) );

		if ( empty( $a['id'] ) ) {
			$a['id'] = sanitize_title( $args['name'] );
		}

		if ( isset_not_empty( $a, 'data' ) ) {
			$a['options'] = $a['data'];
		}

		unset( $a['data'] );

		if ( isset_not_empty( $a, 'placeholder' ) ) {
			$a['data-placeholder'] = $a['placeholder'];
		}

		unset( $a['placeholder'] );

		if ( isset_not_empty( $a, 'tags' ) ) {
			$a['data-tags'] = $a['tags'];
		}

		unset( $a['tags'] );

		$html = $this->dropdown( $a );

		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_script( 'groundhogg-admin' );

		return apply_filters( 'groundhogg/html/select2', $html, $a );

	}

	/**
	 * Return the HTML for a tag picker
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function tag_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => 'tags[]',
			'id'          => 'tags',
			'class'       => 'gh-tag-picker',
			'data'        => array(),
			'selected'    => array(),
			'multiple'    => true,
			'placeholder' => __( 'Please Select a Tag', 'groundhogg' ),
			'tags'        => current_user_can( 'add_tags' ),
		) );

		$a['selected'] = wp_parse_id_list( $a['selected'] );

		if ( is_array( $a['selected'] ) ) {

			foreach ( $a['selected'] as $tag_id ) {

				if ( $tag_id && get_db( 'tags' )->exists( $tag_id ) ) {

					$tag = get_db( 'tags' )->get( $tag_id );

					$a['data'][ $tag_id ] = $tag->tag_name;

				}

			}
		}


		return apply_filters( 'groundhogg/html/tag_picker', $this->select2( $a ), $a );
	}


	/**
	 * Output a simple Jquery UI date picker
	 *
	 * @param $args
	 *
	 * @return string HTML
	 */
	public function date_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => '',
			'id'          => uniqid( 'date-' ),
			'class'       => 'regular-text',
			'value'       => '',
			'attributes'  => '',
			'placeholder' => 'yyyy-mm-dd',
			'min-date'    => date( 'Y-m-d', strtotime( 'today' ) ),
			'max-date'    => date( 'Y-m-d', strtotime( '+100 years' ) ),
			'format'      => 'yy-mm-dd'
		) );

		$html = sprintf(
			'<input type="text" id="%s" class="%s" name="%s" value="%s" placeholder="%s" autocomplete="off" %s><script>jQuery(function($){$(\'#%s\').datepicker({changeMonth: true,changeYear: true,minDate: \'%s\', maxDate: \'%s\',dateFormat:\'%s\'})});</script>',
			esc_attr( $a['id'] ),
			esc_attr( $a['class'] ),
			esc_attr( $a['name'] ),
			esc_attr( $a['value'] ),
			esc_attr( $a['placeholder'] ),
			$a['attributes'],
			esc_attr( $a['id'] ),
			esc_attr( $a['min-date'] ),
			esc_attr( $a['max-date'] ),
			esc_attr( $a['format'] )
		);

		wp_enqueue_script( 'jquery-ui-datepicker' );
		wp_enqueue_style( 'jquery-ui' );

		return apply_filters( 'groundhogg/html/date_picker', $html, $a );
	}

	/**
	 * Return the HTML of a dropdown for contacts
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function dropdown_contacts( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => 'contact_id',
			'id'          => 'contact_id',
			'class'       => 'gh-contact-picker',
			'data'        => array(),
			'selected'    => array(),
			'multiple'    => false,
			'placeholder' => __( 'Please select a contact', 'groundhogg' ),
			'tags'        => false,
		) );

		if ( $a['multiple'] ) {
			$a['class'] = 'gh-contact-picker-multiple';
		}

		foreach ( $a['selected'] as $contact_id ) {

			$contact = get_contactdata( $contact_id );
			if ( $contact->exists() ) {
				$a['data'][ $contact_id ] = sprintf( "%s %s (%s)", $contact->first_name, $contact->last_name, $contact->email );
			}
		}

		return apply_filters( 'groundhogg/html/dropdown_contacts', $this->select2( $a ), $a );
	}

	/**
	 * Return the html for an email picker
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function dropdown_emails( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => 'email_id',
			'id'          => 'email_id',
			'class'       => 'gh-email-picker',
			'data'        => array(),
			'selected'    => array(),
			'multiple'    => false,
			'placeholder' => __( 'Please select an email', 'groundhogg' ),
			'tags'        => false,
		) );

		$a['selected'] = wp_parse_id_list( $a['selected'] );

		foreach ( $a['selected'] as $email_id ) {

			$email = new Email( $email_id );

			if ( $email ) {
				$a['data'][ $email_id ] = $email->get_title() . ' (' . $email->get_status() . ')';

			}
		}

		return apply_filters( 'groundhogg/html/dropdown_emails', $this->select2( $a ), $a );
	}


	/**
	 * Return the html for an email picker
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function dropdown_sms( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => 'sms_id',
			'id'          => 'sms_id',
			'class'       => 'gh-sms-picker',
			'data'        => [],
			'selected'    => [],
			'multiple'    => false,
			'placeholder' => __( 'Please select an SMS', 'groundhogg' ),
			'tags'        => false,
		) );

		$a['selected'] = wp_parse_id_list( $a['selected'] );

		foreach ( $a['selected'] as $sms_id ) {
			if ( Plugin::$instance->dbs->get_db( 'sms' )->exists( $sms_id ) ) {
				$sms                  = Plugin::$instance->dbs->get_db( 'sms' )->get( $sms_id );
				$a['data'][ $sms_id ] = $sms->title;
			}
		}

		return $this->select2( $a );
	}

	/**
	 * Returns a picker for benchmarks.
	 * Included in core so that we don't need to include it in every extension we write.
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function benchmark_picker( $args = [] ) {

		$a = wp_parse_args( $args, array(
			'name'        => 'benchmarks[]',
			'id'          => 'benchmarks',
			'class'       => 'gh-benchmark-picker',
			'data'        => [],
			'selected'    => [],
			'multiple'    => true,
			'placeholder' => __( 'Please select one or more benchmarks', 'groundhogg' ),
			'tags'        => false,
		) );

		foreach ( $a['selected'] as $benchmark_id ) {

			$step = new Step( $benchmark_id );

			if ( $step ) {
				$funnel_name                            = $step->get_funnel_title();
				$a['data'][ $funnel_name ][ $step->ID ] = sprintf( "%d. %s (%s)", $step->get_order(), $step->get_title(), str_replace( '_', ' ', $step->get_type() ) );
			}

		}

		return $this->select2( $a );
	}

	/**
	 * @param $args
	 *
	 * @return string
	 */
	public function step_picker( $args ) {
		$steps   = get_db( 'steps' )->query( [ 'step_status' => [ '!=', 'archived' ] ], 'step_order' );
		$options = array();
		foreach ( $steps as $step ) {
			$step = new Step( $step->ID );
			if ( $step && $step->is_active() ) {

				$funnel_name                          = $step->get_funnel()->get_title();
				$options[ $funnel_name ][ $step->ID ] = sprintf( "%d. %s (%s)", $step->get_order(), $step->get_title(), str_replace( '_', ' ', $step->get_type() ) );
			}
		}

		$a = wp_parse_args( $args, array(
			'name'        => 'steps[]',
			'id'          => 'steps',
			'class'       => 'gh-step-picker gh-select2',
			'selected'    => [],
			'options'     => $options,
			'multiple'    => true,
			'placeholder' => __( 'Please select one or more steps.', 'groundhogg' ),
			'tags'        => false,
		) );

		return $this->select2( $a );
	}

	/**
	 * Get a meta key picker. useful for searching.
	 *
	 * @deprecated use meta_picker() instead
	 *
	 * @param array $args
	 *
	 * @return string
	 */
	public function meta_key_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'        => 'key',
			'id'          => 'key',
			'class'       => 'gh-metakey-picker',
			'data'        => array(),
			'selected'    => array(),
			'multiple'    => false,
			'placeholder' => __( 'Please select 1 or more meta keys', 'groundhogg' ),
			'tags'        => false,
		) );

		foreach ( $a['selected'] as $key ) {

			$a['data'][ $key ] = $key;

		}

		return $this->select2( $a );
	}

	/**
	 * Return HTML for a color picker
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function color_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'    => '',
			'id'      => '',
			'value'   => '',
			'default' => ''
		) );

		$html = sprintf(
			"<input type=\"text\" id=\"%s\" name=\"%s\" class=\"wpgh-color\" value=\"%s\" data-default-color=\"%s\" />",
			esc_attr( $a['id'] ),
			esc_attr( $a['name'] ),
			esc_attr( $a['value'] ),
			esc_attr( $a['default'] )
		);


		return apply_filters( 'groundhogg/html/color_picker', $html, $args );
	}

	/**
	 * This is for use withing the email editor.
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function font_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'name'     => '',
			'id'       => '',
			'selected' => '',
			'fonts'    => array(
				'Arial, sans-serif'                                   => 'Arial',
				'Arial Black, Arial, sans-serif'                      => 'Arial Black',
				'Century Gothic, Times, serif'                        => 'Century Gothic',
				'Courier, monospace'                                  => 'Courier',
				'Courier New, monospace'                              => 'Courier New',
				'Geneva, Tahoma, Verdana, sans-serif'                 => 'Geneva',
				'Georgia, Times, Times New Roman, serif'              => 'Georgia',
				'Helvetica, Arial, sans-serif'                        => 'Helvetica',
				'Lucida, Geneva, Verdana, sans-serif'                 => 'Lucida',
				'Tahoma, Verdana, sans-serif'                         => 'Tahoma',
				'Times, Times New Roman, Baskerville, Georgia, serif' => 'Times',
				'Times New Roman, Times, Georgia, serif'              => 'Times New Roman',
				'Verdana, Geneva, sans-serif'                         => 'Verdana',
			),
		) );

		/* set options so that parse args doesn't remove the fonts */
		$a['options'] = $a['fonts'];

		unset( $a['fonts'] );

		return apply_filters( 'groundhogg/html/font_picker', $this->dropdown( $a ), $a );

	}

	/**
	 * Image picker, maimly for use by the email editor
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function image_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'id'    => '',
			'name'  => '',
			'class' => '',
			'value' => '',
		) );

		$html = $this->input( array(
			'id'    => $a['id'],
			'name'  => $a['id'],
			'type'  => 'button',
			'value' => __( 'Upload Image', 'groundhogg' ),
			'class' => 'button gh-image-picker',
		) );

		$html .= "<div style='margin-top: 10px;'></div>";

		$html .= $this->input( array(
			'id'          => $a['id'] . '-src',
			'name'        => $a['id'] . '-src',
			'placeholder' => __( 'Src', 'groundhogg' ),
			'class'       => $a['class']
		) );

		$html .= $this->input( array(
			'id'          => $a['id'] . '-alt',
			'name'        => $a['id'] . '-alt',
			'placeholder' => __( 'Alt Tag', 'groundhogg' ),
			'class'       => $a['class']
		) );

		$html .= $this->input( array(
			'id'          => $a['id'] . '-title',
			'name'        => $a['id'] . '-title',
			'placeholder' => __( 'Title', 'groundhogg' ),
			'class'       => $a['class']
		) );

		wp_enqueue_media();
		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_script( 'groundhogg-admin-media-picker' );

		return apply_filters( 'groundhogg/html/image_picker', $html, $a );
	}

	/**
	 * Autocomplete link picker
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function link_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'type'         => 'text',
			'name'         => '',
			'id'           => '',
			'class'        => 'regular-text',
			'value'        => '',
			'placeholder'  => __( 'Start typing...', 'groundhogg' ),
			'autocomplete' => 'off',
			'required'     => false
		) );

		$a['class'] .= ' gh-link-picker';

		$html = $this->input( $a );

		wp_enqueue_script( 'jquery' );
		wp_enqueue_script( 'jquery-ui-autocomplete' );
		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_script( 'groundhogg-admin' );

		return apply_filters( 'groundhogg/html/link_picker', $html, $args );
	}

	/**
	 * Autocomplete meta picker
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function meta_picker( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'type'         => 'text',
			'name'         => '',
			'id'           => '',
			'class'        => 'regular-text',
			'value'        => '',
			'placeholder'  => __( 'Start typing...', 'groundhogg' ),
			'autocomplete' => 'off',
			'required'     => false
		) );

		$a['class'] .= ' gh-meta-picker';

		$html = $this->input( $a );

		wp_enqueue_script( 'jquery' );
		wp_enqueue_script( 'jquery-ui-autocomplete' );
		wp_enqueue_style( 'groundhogg-admin' );
		wp_enqueue_script( 'groundhogg-admin' );

		return apply_filters( 'groundhogg/html/meta_picker', $html, $args );
	}

	/**
	 * Output a progress bar.
	 *
	 * @param $args
	 *
	 * @return string
	 */
	public function progress_bar( $args = [] ) {
		$a = wp_parse_args( $args, array(
			'id'     => '',
			'class'  => '',
			'hidden' => false,
		) );

		$hidden = ( $a['hidden'] ) ? 'hidden' : '';

		$bar = sprintf( '<div id="%s-wrap" class="progress-bar-wrap %s %s">
	            <div id="%s" class="progress-bar">
	            <span id="%s-percentage" style="visibility: visible;float: none;padding-left: 30px;opacity: 1;" class="progress-percentage spinner">0%%</span>
	            </div>
			</div>',
			esc_attr( $a['id'] ),
			esc_attr( $a['class'] ),
			$hidden,
			esc_attr( $a['id'] ),
			esc_attr( $a['id'] )
		);

		wp_enqueue_style( 'groundhogg-admin' );

		return apply_filters( 'groundhogg/html/progress_bar', $bar, $a );
	}

	/**
	 * Output a styled toggle switch.
	 *
	 * @param array $args
	 *
	 * @return string
	 */
	public function bigToggle( $args = [] ) {
		$a = shortcode_atts( array(
			'name'       => '',
			'id'         => '',
			'class'      => '',
			'value'      => '1',
			'checked'    => false,
			'title'      => '',
			'attributes' => '',
			'on'         => 'On',
			'off'        => 'Off',
		), $args );

		$css = sprintf( '<style>#%s-switch .onoffswitch-inner:before {content: "%s";} #%s-switch .onoffswitch-inner:after {content: "%s";}</style>', esc_attr( $a['id'] ), esc_attr( $a['on'] ), esc_attr( $a['id'] ), esc_attr( $a['off'] ) );

		wp_enqueue_style( 'groundhogg-admin' );

		$html = sprintf( '%s<div id="%s-switch" class="onoffswitch %s" style="text-align: left">
                        <input type="checkbox" id="%s" name="%s" class="onoffswitch-checkbox %s" value="%s" %s>
                        <label class="onoffswitch-label" for="%s">
                            <span class="onoffswitch-inner"></span>
                            <span class="onoffswitch-switch"></span>
                        </label>
                    </div>',
			$css,
			esc_attr( $a['id'] ),
			esc_attr( $a['class'] ),
			esc_attr( $a['id'] ),
			esc_attr( $a['name'] ),
			esc_attr( $a['class'] ),
			esc_attr( $a['value'] ),
			$a['checked'] ? 'checked' : '',
			esc_attr( $a['id'] )
		);

		return apply_filters( 'groundhogg/html/toggle', $html, $a );
	}

	/**
	 * @param $args
	 *
	 * @return string
	 */
	public function toggle( $args = [] ) {

		$args = wp_parse_args( $args, [
			'onLabel'  => __( 'On', 'groundhogg' ),
			'offLabel' => __( 'Off', 'groundhogg' ),
			'checked'  => false,
			'name'     => '',
			'id'       => '',
			'value'    => 1,
		] );

		$switch = $this->e( 'label', [
			'class' => 'gh-switch'
		], [
			$this->input( [
				'type'    => 'checkbox',
				'id'      => $args['id'],
				'name'    => $args['name'],
				'value'   => $args['value'],
				'checked' => $args['checked'],
			] ),
			$this->e( 'span', [ 'class' => 'slider' ], '', false ),
			$this->e( 'span', [ 'class' => 'on' ], esc_html( $args['onLabel'] ) ),
			$this->e( 'span', [ 'class' => 'off' ], esc_html( $args['offLabel'] ) ),
		] );

		if ( isset( $args['label'] ) ) {
			$switch = $this->e( 'div', [
				'class' => 'display-flex align-center gap-5'
			], [
				$this->e( 'label', [ 'for' => $args['id'] ], $args['label'] ),
				$switch,
			] );
		}

		return $switch;
	}

	public function toggleYesNo( $args = [] ) {
		$args['onLabel']  = __( 'Yes', 'groundhogg' );
		$args['offLabel'] = __( 'No', 'groundhogg' );

		return $this->toggle( $args );
	}

	/**
	 * Non echo version of the replacement dropdown.
	 *
	 * @param false $short
	 *
	 * @return string
	 */
	public function replacements_dropdown() {
		return Plugin::instance()->replacements->show_replacements_dropdown( false );
	}

	/**
	 * The percentage change for a thing
	 *
	 * @param float $percentage
	 * @param bool  $down_is_good
	 *
	 * @return string
	 */
	public function percentage_change( float $percentage, bool $down_is_good = false ) {

		// No change
		if ( $percentage == 0 ) {
			return '';
		}

		$classes = [
			'percentage-change'
		];

		if ( $percentage < 0 ) {
			$classes[] = $down_is_good ? 'good' : 'bad';
//			$tri       = '&blacktriangledown;';
			$tri = '&#x25BE;';
//			$tri       = '&#9662;';
		} else {
			$classes[] = $down_is_good ? 'bad' : 'good';
//			$tri       = '&blacktriangle;';
			$tri = '&#x25B4;';
//			$tri       = '&#9652;';
		}

		return $this->e( 'span', [
			'class' => $classes
		], $tri . number_format( abs( $percentage ) ) . '%' );
	}

	/**
     * Kinda like a JS doc fragment
     *
	 * @param $stuff
	 *
	 * @return string
	 */
	public function frag( $stuff, $echo = false ) {
        $stuff = is_array( $stuff ) ? implode( '', $stuff ) : "$stuff";

        if ( $echo ) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $stuff;
        }

        return $stuff;
	}

	/**
	 * @param  array  $attrs
	 * @param $content
	 * @param  bool  $echo
	 *
	 * @return string
	 */
	public function div( array $attrs, $content, bool $echo = false ) {
		return $this->e( 'div', $attrs, $content, false, $echo );
	}

	/**
     * An easy tooltip helper
     *
	 * @param  string  $text
	 * @param  string  $position
	 * @param $echo
	 *
	 * @return string
	 */
    public function info_tooltip( string $text, string $position = 'top', $echo = false ) {
	    return $this->e( 'span', [ 'class' => 'dashicons dashicons-info' ], [
            $this->e('span', [ 'class' => 'gh-tooltip ' . $position ], $text ),
        ], '', $echo );
    }

    public function help_tooltip( string $text ) {

    }

    public function notifications_button() {

        // don't show on white labeled installs
        if ( is_white_labeled() ){
            return;
        }

        $class = [
            'gh-button secondary text icon'
        ];

        if ( notices()->count_unread() ){
            $class[] = 'gh-has-notifications unread-notices';
        }

        $this->e( 'a', [
            'href' => '#gh-show-notifications',
            'class' => implode( ' ', $class )
        ], dashicon('bell'), '', true );
    }


	/**
	 * Outputs a review nag button.
	 *
	 * This button prompts users to leave a review, but it is only displayed under certain conditions:
	 * - It does not appear on white-labeled installs.
	 * - It is restricted to users with the capability to install plugins.
	 * - It does not appear if the review notice has been dismissed.
	 *
	 * @return void|string Returns void if the button is not displayed, otherwise echoes the button HTML.
	 */
	public function review_nag_button() {

		// don't show on white labeled installs
		if ( is_white_labeled() || ! current_user_can( 'install_plugins' ) || notices()->is_dismissed( 'review-please' ) ){
			return;
		}

		$this->e( 'a', [
			'href' => '#gh-review-please',
			'class' => 'gh-button secondary effect-balanced-reflection small'
		], '⭐⭐⭐⭐⭐🙏', '', true );
	}

	/**
	 * Display license-related notifications such as missing or expired licenses.
	 *
	 * Prevents the display of nags on white-labeled installations or for users without the appropriate permissions.
	 * Triggers notification links to manage unlicensed or expired extensions.
	 *
	 * @return void
	 */
	public function license_nags() {

		// don't show on white labeled installs
		if ( is_white_labeled() || ! current_user_can( 'manage_gh_licenses' ) || notices()->is_dismissed( 'expired-license' ) ){
			return;
		}

		if ( License_Manager::has_missing_licenses() ){
			$this->e( 'a', [
				'href' => admin_page_url( 'gh_settings', [ 'tab' => 'extensions' ] ),
				'class' => 'gh-button danger text small'
			], esc_html__( '🚨 Unlicensed Extensions', 'groundhogg' ), '', true );
            return;
		}

        if ( License_Manager::has_expired_licenses() ){
	        $this->e( 'a', [
		        'href' => admin_page_url( 'gh_settings', [ 'tab' => 'extensions' ] ),
		        'class' => 'gh-button danger text small'
	        ], esc_html__( '🚨 License Expired', 'groundhogg' ), '', true );
            return;
        }
	}

	/**
     * Output a square box with an image centered as the background
     *
	 * @param  string  $src
	 * @param  int  $size
	 * @param  array  $atts
	 *
	 * @return void
	 */
    public function covered_square_image( string $src, int $size = 100, array $atts = [] ) {

	    html()->e( 'div', [
		    'class'  => 'gh-square-image has-box-shadow',
		    'style' => [
			    'width'               => $size,
                'aspect-ratio'        => '1 / 1',
			    'background-image'    => sprintf( 'url(%s)', esc_url( $src ) ),
			    'background-size'     => 'cover',
			    'background-position' => 'center center',
		    ],
            ...$atts,
	    ], null, true, true );

    }
}
