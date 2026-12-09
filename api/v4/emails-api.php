<?php

namespace Groundhogg\Api\V4;

// Exit if accessed directly
use Groundhogg\Block_Registry;
use Groundhogg\Campaign;
use Groundhogg\Classes\Inbox;
use Groundhogg\Classes\Message;
use Groundhogg\Contact;
use Groundhogg\Email;
use Groundhogg\Email_Fonts;
use Groundhogg\Email_Logger;
use Groundhogg\Email_Variations;
use Groundhogg\Email_Video_Thumbnail;
use Groundhogg\Event;
use Groundhogg\Library_Email;
use Groundhogg\Multilingual;
use Groundhogg\Plugin;
use Groundhogg\WPML_Email_Package;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;
use function Groundhogg\array_map_to_contacts;
use function Groundhogg\array_trim;
use function Groundhogg\base64_json_decode;
use function Groundhogg\do_replacements;
use function Groundhogg\email_kses;
use function Groundhogg\enqueue_event;
use function Groundhogg\get_contactdata;
use function Groundhogg\get_default_from_email;
use function Groundhogg\get_default_from_name;
use function Groundhogg\get_edit_version;
use function Groundhogg\get_sender_profiles;
use function Groundhogg\get_object_ids;
use function Groundhogg\is_sending;
use function Groundhogg\is_template_site;
use function Groundhogg\map_to_class;
use function Groundhogg\maybe_explode;
use function Groundhogg\process_events;
use function Groundhogg\restore_lang;
use function Groundhogg\switch_lang;
use function Groundhogg\redact;
use function Groundhogg\send_email_notification;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Emails_Api extends Base_Object_Api {

	public function register_routes() {
		parent::register_routes();

		$key   = $this->get_primary_key();
		$route = $this->get_route();

		register_rest_route( self::NAME_SPACE, "emails/send", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'send_email' ],
				'permission_callback' => [ $this, 'send_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/(?P<{$key}>\d+)/send", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'send_email_by_id' ],
				'permission_callback' => [ $this, 'send_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/(?P<{$key}>\d+)/test", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'sent_test' ],
				'permission_callback' => [ $this, 'send_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/test", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'sent_test' ],
				'permission_callback' => [ $this, 'send_permissions_callback' ]
			],
		] );

		// an email's variations, like the email in other languages, for the email editor
		register_rest_route( self::NAME_SPACE, "/{$route}/(?P<{$key}>\d+)/variations", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'read_variations' ],
				// for the editors: it has the A/B results and how many contacts speak each language, which a template
				// site's public read access shouldn't give away
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'create_variation' ],
				'permission_callback' => [ $this, 'create_permissions_callback' ]
			],
		] );

		// end an email's A/B test, or start it over
		register_rest_route( self::NAME_SPACE, "/{$route}/(?P<{$key}>\d+)/variations/winner", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'declare_variation_winner' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		// send an email to WPML to translate, or get WPML's translation into one of its language versions
		register_rest_route( self::NAME_SPACE, "/{$route}/(?P<{$key}>\d+)/variations/wpml", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'translate_with_wpml' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/(?P<{$key}>\d+)/preview", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'generate_preview' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/preview", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'generate_preview' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/blocks/replacements", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'render_replacements' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/block-preview/", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'parse_blocks' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/blocks/(?P<block_type>\w+)/", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'render_block' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/video-thumbnail", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'video_thumbnail' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ],
				'args'                => [
					'url'       => [
						'type'     => 'string',
						'required' => true,
					],
					'thumbnail' => [
						'type'    => 'string',
						'default' => '',
					],
					'options'   => [
						'type'    => 'object',
						'default' => [],
					],
					'refresh'   => [
						'type'    => 'boolean',
						'default' => false,
					],
				],
			],
		] );

		register_rest_route( self::NAME_SPACE, "/{$route}/play-button", [
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'overlay_play_button' ],
				'permission_callback' => [ $this, 'update_permissions_callback' ]
			],
		] );

		// Uploading a font file for the editor's uploaded fonts, which are saved with the other editor settings
		register_rest_route( self::NAME_SPACE, "/{$route}/fonts", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'upload_font' ],
				'permission_callback' => [ $this, 'upload_font_permissions_callback' ]
			],
			// Saving the editor's changes to the fonts, merged with what's saved so a font added elsewhere isn't lost
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'save_fonts' ],
				'permission_callback' => [ $this, 'upload_font_permissions_callback' ],
				'args'                => [
					'fonts'         => [
						'required' => true,
						'type'     => 'array',
					],
					'deleted_fonts' => [
						'type'    => 'array',
						'items'   => [ 'type' => 'string' ],
						'default' => [],
					],
					'deleted_files' => [
						'type'    => 'array',
						'items'   => [ 'type' => 'string' ],
						'default' => [],
					],
				],
			],
		] );

		// Adding a font the site has already, like the theme's, to the uploaded fonts
		register_rest_route( self::NAME_SPACE, "/{$route}/fonts/site", [
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'add_site_font' ],
				'permission_callback' => [ $this, 'upload_font_permissions_callback' ],
				'args'                => [
					'id' => [
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			],
		] );
	}

	/**
	 * Save the editor's fonts
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function save_fonts( WP_REST_Request $request ) {

		$fonts = Email_Fonts::save_from_editor(
			(array) $request->get_param( 'fonts' ),
			array_map( 'strval', (array) $request->get_param( 'deleted_fonts' ) ),
			array_map( 'strval', (array) $request->get_param( 'deleted_files' ) )
		);

		return self::SUCCESS_RESPONSE( [
			'items' => $fonts,
		] );
	}

	/**
	 * Add a font the site has already to the uploaded fonts
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function add_site_font( WP_REST_Request $request ) {

		$font = Email_Fonts::add_site_font( (string) $request->get_param( 'id' ) );

		if ( is_wp_error( $font ) ) {
			return $font;
		}

		return self::SUCCESS_RESPONSE( [
			'item' => $font,
		] );
	}

	/**
	 * The editor's settings, which the uploaded fonts are, are saved through the options API, which needs
	 * manage_options
	 *
	 * @return bool
	 */
	public function upload_font_permissions_callback() {
		return current_user_can( 'manage_options' ) && current_user_can( 'edit_emails' );
	}

	/**
	 * Upload a font file
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function upload_font( WP_REST_Request $request ) {

		$files = $request->get_file_params();

		if ( empty( $files['file'] ) || ! is_array( $files['file'] ) ) {
			return self::ERROR_422( 'error', __( 'Choose a font file to upload.', 'groundhogg' ) );
		}

		$uploaded = Email_Fonts::upload( $files['file'] );

		if ( is_wp_error( $uploaded ) ) {
			return $uploaded;
		}

		return self::SUCCESS_RESPONSE( [
			'item' => $uploaded,
		] );
	}

	/**
	 * Handle campaigns
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return mixed|\WP_Error|\WP_REST_Response
	 */
	public function create_single( WP_REST_Request $request ) {
		$data      = $request->get_param( 'data' );
		$meta      = $request->get_param( 'meta' );

		// variations are made with their own route, which checks what they can belong to
		if ( is_array( $data ) ) {
			unset( $data['parent_id'] );
		}
		$campaigns = wp_parse_id_list( $request->get_param( 'campaigns' ) );

		$object = $this->create_new_object( $data, $meta, $request->has_param( 'force' ) );

		if ( ! $object->exists() ) {

			global $wpdb;

			return self::ERROR_400( 'error', 'Bad request.', [
				'data' => $data,
				'meta' => $meta,
				'wpdb' => $wpdb->last_error
			] );
		}

		if ( ! empty( $campaigns ) ) {
			foreach ( $campaigns as $campaign ) {
				$object->create_relationship( new Campaign( $campaign ) );
			}
		}

		$this->do_object_created_action( $object );

		return self::SUCCESS_RESPONSE( [
			'item' => $object
		] );
	}

	/**
	 * Nothing else maintains last_updated, and a change to only the meta or campaigns still changes the email, so every
	 * way an email is updated sets it, the editor's save and a bulk update alike
	 *
	 * @param array|null $data
	 * @param array|null $meta
	 * @param bool       $campaigns whether the campaigns are being changed
	 *
	 * @return array
	 */
	protected function prepare_update_data( $data, $meta, $campaigns = false ) {

		if ( empty( $data ) && empty( $meta ) && ! $campaigns ) {
			return (array) $data;
		}

		$data                 = is_array( $data ) ? $data : [];
		$data['last_updated'] = current_time( 'mysql' );

		return $data;
	}

	/**
	 * Handle campaigns
	 *
	 * With `version`, the version of the email that the caller has (see get_edit_version()), the update is refused if
	 * the email was changed since, so a save from the editor doesn't replace what something else changed while it was
	 * open, like an AI agent. The response has the email's new version.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function update_single( WP_REST_Request $request ) {
		$primary_key = absint( $request->get_param( $this->get_primary_key() ) );

		$object = $this->create_new_object( $primary_key );

		if ( ! $object->exists() ) {
			return $this->ERROR_RESOURCE_NOT_FOUND();
		}

		$version = $request->get_param( 'version' );

		if ( is_string( $version ) && $version !== '' ) {

			$current = get_edit_version( $object );

			if ( ! hash_equals( $current, $version ) ) {
				return self::ERROR_409(
					'groundhogg_email_changed',
					__( 'This email was changed after the version you have. Get it again to see the changes, or update it without a version to replace them.', 'groundhogg' ),
					[ 'version' => $current ]
				);
			}
		}

		$data = $request->get_param( 'data' );
		$meta = $request->get_param( 'meta' );

		$object->update( $this->prepare_update_data( $data, $meta, $request->has_param( 'campaigns' ) ) );

		// If the current object supports meta data...
		if ( method_exists( $object, 'update_meta' ) ) {
			$object->update_meta( $meta );
		}

		if ( $request->has_param( 'campaigns' ) ) {

			$campaigns        = wp_parse_id_list( $request->get_param( 'campaigns' ) );
			$has_campaigns    = get_object_ids( $object->get_related_objects( 'campaign' ) );
			$add_campaigns    = array_diff( $campaigns, $has_campaigns );
			$remove_campaigns = array_diff( $has_campaigns, $campaigns );

			if ( ! empty( $add_campaigns ) ) {
				foreach ( $add_campaigns as $campaign ) {
					$object->create_relationship( new Campaign( $campaign ) );
				}
			}

			if ( ! empty( $remove_campaigns ) ) {
				foreach ( $remove_campaigns as $campaign ) {
					$object->delete_relationship( new Campaign( $campaign ) );
				}
			}
		}

		$this->do_object_updated_action( $object );

		return self::SUCCESS_RESPONSE( [
			'item'    => $object,
			'version' => get_edit_version( $object ),
		] );
	}

	/**
	 * Render a dynamic block
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function render_block( \WP_REST_Request $request ) {

		$props    = base64_json_decode( $request->get_param( 'props' ) );
		$switched = $this->switch_to_request_locale( $request );

		try {
			$html = Block_Registry::instance()->render_block( $props, '' );
		} finally {
			if ( $switched ) {
				restore_lang();
			}
		}

		return self::SUCCESS_RESPONSE( [
			'content' => $html
		] );
	}

	/**
	 * Render a dynamic block
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function parse_blocks( \WP_REST_Request $request ) {

		if ( ! defined( 'GH_DOING_BLOCK_PREVIEW' ) ) {
			define( 'GH_DOING_BLOCK_PREVIEW', true );
		}

		$content  = email_kses( $request->get_param( 'html' ) );
		$switched = $this->switch_to_request_locale( $request );

		try {
			$html = Block_Registry::instance()->parse_blocks( $content );
		} finally {
			if ( $switched ) {
				restore_lang();
			}
		}

		return self::SUCCESS_RESPONSE( [
			'content' => $html
		] );
	}

	/**
	 * Render a dynamic block
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	public function render_replacements( \WP_REST_Request $request ) {

		$props = base64_json_decode( (string) $request->get_param( 'props' ) );

		// Missing or unreadable props decode to null
		if ( ! is_array( $props ) ) {
			$props = [];
		}

		foreach ( $props as $prop => &$value ) {
			$value = do_replacements( $value );
		}

		return self::SUCCESS_RESPONSE( [
			'props' => $props
		] );
	}

	/**
	 * The thumbnail of a video with a play button and/or progress bar on it, for the email editor's video block
	 *
	 * @param WP_REST_Request $request url, thumbnail, options, refresh
	 *
	 * @return \WP_Error|\WP_REST_Response src, width, height, title, provider
	 */
	public function video_thumbnail( WP_REST_Request $request ) {

		$result = Email_Video_Thumbnail::make(
			(string) $request->get_param( 'url' ),
			(array) $request->get_param( 'options' ),
			(string) $request->get_param( 'thumbnail' ),
			(bool) $request->get_param( 'refresh' )
		);

		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 400 ] );

			return $result;
		}

		return self::SUCCESS_RESPONSE( $result );
	}

	public function overlay_play_button( \WP_REST_Request $request ) {

		$thumb_url = $request->get_param( 'url' );

		if ( ! $thumb_url ) {
			return self::ERROR_404();
		}

		$response = wp_remote_get( $thumb_url );

		if ( is_wp_error( $response ) ) {
			return self::ERROR_404();
		}

		$image = wp_remote_retrieve_body( $response );

		if ( function_exists( 'imagecreatefromjpeg' ) ) {

			// Load the base image
			$baseImage = imagecreatefromstring( $image );
			if ( ! $baseImage ) {
				return self::ERROR_404( 'error', 'Could not load thumbnail resource' );
			}

			// Load the play button image with a transparent background
			$playButton = imagecreatefrompng( GROUNDHOGG_ASSETS_PATH . 'images/play-button.png' );

			if ( ! $playButton ) {
				return self::ERROR_404( 'error', 'Could not load play button resource' );
			}

			// Get the dimensions of the base image and play button
			$baseWidth  = imagesx( $baseImage );
			$baseHeight = imagesy( $baseImage );

			// Square Image
			$newSize = $baseWidth * 0.15;

			$resizedPlayButton = imagescale( $playButton, $newSize, $newSize );

			$buttonWidth  = imagesx( $resizedPlayButton );
			$buttonHeight = imagesy( $resizedPlayButton );

			// Calculate the position to place the play button in the center of the base image
			$positionX = ( $baseWidth - $buttonWidth ) / 2;
			$positionY = ( $baseHeight - $buttonHeight ) / 2;

			// Copy the play button onto the base image
			$result = imagecopy( $baseImage, $resizedPlayButton, $positionX, $positionY, 0, 0, $buttonWidth, $buttonHeight );

			if ( ! $result ) {
				return self::ERROR_404( 'error', 'Could not add play button to image' );
			}

			// Output the final image
			header( 'Content-Type: image/jpeg' );
			imagejpeg( $baseImage );

			// Clean up resources
			imagedestroy( $baseImage );
			imagedestroy( $playButton );
			imagedestroy( $resizedPlayButton );
			die();
		}

		header( 'Content-Type: image/jpeg' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated image
		echo $image;
		die();
	}

	/**
	 * Send emails to the contact based on email and contact ID
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function send_email_by_id( \WP_REST_Request $request ) {

		//get email
		$email_id = absint( $request->get_param( $this->get_primary_key() ) );

		$email = new Email( $email_id );

		if ( ! $email->exists() ) {
			return $this->ERROR_RESOURCE_NOT_FOUND();
		}

		// A global block is a reusable content fragment embedded into other
		// emails, not a standalone sendable email.
		if ( $email->is_global_block() ) {
			return self::ERROR_400( 'not_sendable', 'That email is a global block and cannot be sent on its own.' );
		}

		$to = $request->get_param( 'to' );

		if ( empty( $to ) ) {
			return self::ERROR_422();
		}

		$recipient_check = $this->check_recipient_view_access( (array) $to );

		if ( is_wp_error( $recipient_check ) ) {
			return $recipient_check;
		}

		if ( is_array( $to ) && count( $to ) !== 1 ) { // sending to multiple contacts

			array_map_to_contacts( $to );

			$results = [];

			foreach ( $to as $contact ) {

				$status = send_email_notification( $email, $contact, $request->get_param( 'when' ) );

				add_action( 'wp_mail_failed', [ $this, 'handle_wp_mail_error' ] );

				$result = process_events( $contact );

				remove_action( 'wp_mail_failed', [ $this, 'handle_wp_mail_error' ] );

				if ( $result === true ) {
					continue;
				}

				if ( ! $status ) {
					$results[] = self::ERROR_UNKNOWN();
					continue;
				}

				if ( $this->has_errors() ) {
					$results[] = $this->get_last_error();
				}
			}

			return self::SUCCESS_RESPONSE( $results );
		} else if ( is_array( $to ) && count( $to ) == 1 ) { // sending to 1 contact, but still in array form
			$to = $to[0];
		}

		$contact = get_contactdata( $to );

		if ( ! $contact ) {
			return self::ERROR_404( 'error', 'Contact not found' );
		}

		//send emails
		$status = send_email_notification( $email, $contact, $request->get_param( 'when' ) );

		add_action( 'wp_mail_failed', [ $this, 'handle_wp_mail_error' ] );

		$result = process_events( $contact );

		if ( $result !== true ) {
			return $result[0];
		}

		if ( ! $status ) {
			return self::ERROR_UNKNOWN();
		}

		if ( $this->has_errors() ) {
			return $this->get_last_error();
		}

		return self::SUCCESS_RESPONSE();
	}


	/**
	 * If there was an issue with WP mail send it straight away
	 *
	 * @param $error
	 */
	public function handle_wp_mail_error( $error ) {
		$this->add_error( $error );
	}


	/**
	 * Who a composed email is from. A sender profile can be given, by its id from get_sender_profiles(), and a from
	 * email and name can be given too, which are used in place of the profile's when they are. Without any of them
	 * it's the default sender.
	 *
	 * @param \WP_REST_Request $request
	 * @param Contact|false    $contact the first recipient, that the merge tags of a profile, like the owner's, are for
	 *
	 * @return string[]|\WP_Error [ email, name ]
	 */
	protected function resolve_sender( \WP_REST_Request $request, $contact ) {

		$from_email = get_default_from_email();
		$from_name  = get_default_from_name();

		$profile_id = sanitize_text_field( (string) $request->get_param( 'sender_profile' ) );
		$profile    = false;

		if ( $profile_id ) {

			$profiles = get_sender_profiles();

			if ( ! isset( $profiles[ $profile_id ] ) ) {
				return self::ERROR_401( 'invalid_sender_profile', 'Not a valid sender profile.' );
			}

			$profile    = $profiles[ $profile_id ];
			$from_email = $profile['from_email'];
			$from_name  = $profile['from_name'];
		}

		$from_email = sanitize_email( $request->get_param( 'from_email' ) ) ?: $from_email;
		$from_name  = sanitize_text_field( $request->get_param( 'from_name' ) ) ?: $from_name;

		// Profiles such as "owner" have merge tags, for the first recipient
		if ( $profile ) {

			if ( $contact && $contact->exists() ) {
				$from_email = sanitize_email( do_replacements( $from_email, $contact ) );
				$from_name  = sanitize_text_field( do_replacements( $from_name, $contact ) );
			}

			if ( ! is_email( $from_email ) ) {
				return self::ERROR_401( 'invalid_sender_profile', 'The sender profile could not be resolved to an email address.' );
			}
		}

		return [ $from_email, $from_name ];
	}

	/**
	 * Really basic send email handler
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function send_email( \WP_REST_Request $request ) {

		is_sending( true );

		$to  = array_map( 'sanitize_email', $request->get_param( 'to' ) ?: [] );
		$cc  = array_map( 'sanitize_email', $request->get_param( 'cc' ) ?: [] );
		$bcc = array_map( 'sanitize_email', $request->get_param( 'bcc' ) ?: [] );

		if ( empty( $to ) && empty( $cc ) && empty( $bcc ) ) {
			return self::ERROR_401( 'no_recipients', 'No recipients were defined.' );
		}

		$recipient_check = $this->check_recipient_view_access( array_merge( $to, $cc, $bcc ) );

		if ( is_wp_error( $recipient_check ) ) {
			return $recipient_check;
		}

		// Get relevant contact records
		$contactRecords = $to;
		$contactRecords = array_map_to_contacts( $contactRecords );
		$contact        = array_shift( $contactRecords );

		$from = $this->resolve_sender( $request, $contact );

		if ( is_wp_error( $from ) ) {
			return $from;
		}

		[ $from_email, $from_name ] = $from;

		$content = $request->get_param( 'content' );

		if ( apply_filters( 'groundhogg/add_custom_footer_text_to_personal_emails', true ) ) {
			$content .= wpautop( get_option( 'gh_custom_email_footer_text' ) );
		}

		$content = email_kses( $content );
		$subject = sanitize_text_field( $request->get_param( 'subject' ) );
		$type    = sanitize_text_field( $request->get_param( 'type' ) ?: 'wordpress' );


		// Replacements will be based on the first email address provided
		if ( $contact && $contact->exists() ) {
			$content = do_replacements( $content, $contact );
			$subject = do_replacements( $subject, $contact );
		}

		$headers = [
			'Content-Type: text/html',
			sprintf( "From: %s <%s>", $from_name, $from_email ),
		];

		if ( ! empty( $cc ) ) {
			$headers[] = 'Cc: ' . implode( ',', $cc );
		}

		if ( ! empty( $bcc ) ) {
			$headers[] = 'Bcc: ' . implode( ',', $bcc );
		}

		// what makes it a reply
		$extra_headers = Message::sanitize_composed_headers( $request->get_param( 'headers' ) );

		if ( is_wp_error( $extra_headers ) ) {
			return self::ERROR_400( $extra_headers->get_error_code(), $extra_headers->get_error_message() );
		}

		foreach ( $extra_headers as $header => $value ) {
			$headers[] = "$header: $value";
		}

		add_action( 'wp_mail_failed', [ $this, 'handle_wp_mail_error' ] );

		// we assign the Message-ID ourselves, so that a reply can be matched to what we sent
		$message_id = Message::use_message_id();

		// replies go to the inbox, when there is one
		if ( $reply_to = Inbox::reply_to( $message_id ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		$result = \Groundhogg_Email_Services::send_type( $type, $to, $subject, $content, $headers );

		Message::release_message_id();

		if ( $this->has_errors() ) {
			return $this->get_last_error();
		}

		if ( ! $result ) {
			return self::ERROR_500();
		}

		$response_subject = redact( $subject );

		$all_recipients = array_unique( array_merge( $to, $bcc, $cc ) );

		foreach ( $all_recipients as $recipient ) {
			$contact = get_contactdata( $recipient );

			if ( ! $contact ) {
				continue;
			}

			Message::record_composed_email( $contact, [
				'subject'      => $subject,
				'content'      => $content,
				'from_address' => $from_email,
				'user_id'      => get_current_user_id(),
				'email_log_id' => Email_Logger::get_last_log_id() ?: 0,
				'message_id'   => $message_id,
				'in_reply_to'  => Message::parse_message_ids( $extra_headers['In-Reply-To'] ?? '' )[0] ?? '',
				'references'   => $extra_headers['References'] ?? '',
			] );
		}

		$result = [
			'from'    => $from_email,
			'subject' => $response_subject,
		];

		if ( Email_Logger::is_enabled() ) {
			$result['log_id'] = Email_Logger::get_last_log_id();
		}

		return self::SUCCESS_RESPONSE( $result );
	}

	/**
	 * Send a test email address
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function sent_test( \WP_REST_Request $request ) {

		//get email
		$email_id = absint( $request->get_param( $this->get_primary_key() ) );

		if ( $email_id ) {
			$email = new Email( $email_id );

			if ( ! $email->exists() ) {
				return $this->ERROR_RESOURCE_NOT_FOUND();
			}
		} // Temp email
		else {
			$email = new Email();
		}

		$test_type = $request->get_param( 'type' ) ?: 'design';

		$to = array_filter( array_map( 'sanitize_email', array_trim( maybe_explode( $request->get_param( 'to' ) ) ) ) );

		if ( empty( $to ) ) {
			return self::ERROR_401( 'error', 'Invalid email address provided' );
		}

		update_user_meta( get_current_user_id(), 'gh_test_emails', $to );

		if ( $test_type === 'functional' ) {

			if ( ! $email->exists() ) {
				return self::ERROR_401( 'error', 'The email must be saved before it can be functionally tested.' );
			}

			add_action( 'groundhogg/test_email/before_send', function ( Email $email ) use ( $to, $request ) {

				if ( $request->has_param( 'data' ) && $request->has_param( 'meta' ) ) {
					$email->set_preview_data( $request->get_param( 'data' ), $request->get_param( 'meta' ) );
				}

				// Force ready status to bypass checks
				$email->status = 'ready';

			} );

			add_action( 'wp_mail_failed', [ $this, 'handle_wp_mail_error' ] );

			foreach ( $to as $email_address ) {

				$contact = new Contact( [ 'email' => $email_address ] );

				$event = enqueue_event( [
					'email_id'   => $email->get_id(),
					'contact_id' => $contact->get_id(),
					'event_type' => Event::TEST_EMAIL,
					'priority'   => 1,
					'status'     => Event::WAITING,
				] );

				if ( ! $event ) {
					return self::ERROR_401( 'error', 'Failed to enqueue test email event.', [
						'email' => $email_address,
					] );
				}

				$result = process_events( $contact );

				if ( $result !== true ) {
					return $result[0];
				}

				if ( $this->has_errors() ) {
					return $this->get_last_error();
				}
			}

			return self::SUCCESS_RESPONSE( [
				'sent' => true
			] );
		}

		// Use the current user as the contact data
		$contact = new Contact( [
			'email' => wp_get_current_user()->user_email
		] );

		if ( $request->has_param( 'data' ) && $request->has_param( 'meta' ) ) {
			// Override with the dump
			$email->set_preview_data( $request->get_param( 'data' ), $request->get_param( 'meta' ) );
		}

		$email->enable_test_mode();

		// CC other emails
		add_filter( 'groundhogg/email/to', function ( $emails ) use ( $to ) {
			return implode( ',', $to );
		} );

		// Prefix subject line with [TEST]
		add_filter( 'groundhogg/email/subject', function ( $subject ) {
			/* translators: %s: the subject line */
			return sprintf( __( '[TEST] %s', 'groundhogg' ), $subject );
		} );

		$sent = $email->send( $contact );

		return self::SUCCESS_RESPONSE( [
			'sent' => $sent
		] );
	}

	/**
	 * Takes a dump of an email and generates a preview of the content without saving it
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	public function generate_preview( \WP_REST_Request $request ) {

		//get email
		$email_id = absint( $request->get_param( $this->get_primary_key() ) );

		if ( $email_id ) {
			$email = new Email( $email_id );

			if ( ! $email->exists() ) {
				return $this->ERROR_RESOURCE_NOT_FOUND();
			}
		} // Temp email
		else {
			$email = new Email();
		}

		$data = $request->get_param( 'data' );
		$meta = $request->get_param( 'meta' );

		// Override with the dump
		$email->set_preview_data( $data, $meta );
		$email->enable_test_mode();

		// a language version is previewed in its language, its posts included, and anything else with the posts of
		// the site's default language, like they're sent
		$locale = $email->is_variation() ? Multilingual::sanitize_locale( $email->get_meta( Email_Variations::LOCALE_KEY ) ) : '';

		if ( $locale ) {
			$switched = switch_lang( $locale );
		} else {
			$switched = Multilingual::is_active() && Multilingual::switch_language( Multilingual::get_default_locale(), false );
		}

		try {
			// the preview is built when it's turned into JSON, so that happens while it's switched
			$item = json_decode( wp_json_encode( $email ), true );
		} finally {
			if ( $switched ) {
				restore_lang();
			}
		}

		return self::SUCCESS_RESPONSE( [ 'item' => $item ] );
	}

	/**
	 * Switch to the language given as ?locale= with a block preview, the language of the email open in the editor, so
	 * its posts are the ones in that language
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return bool whether it switched, then restore_lang() after
	 */
	protected function switch_to_request_locale( WP_REST_Request $request ): bool {

		$locale = Multilingual::sanitize_locale( $request->get_param( 'locale' ) );

		if ( ! $locale || ! Multilingual::is_site_locale( $locale ) ) {
			return false;
		}

		// the original's preview is in the editor's language, with the posts of the site's default language
		if ( $locale === Multilingual::get_default_locale() ) {
			return Multilingual::switch_language( $locale, false );
		}

		return switch_lang( $locale );
	}

	/**
	 * An email's variations, and the site's languages to add one for. For a variation, the email it's a variation of.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_Error|WP_REST_Response
	 */
	public function read_variations( WP_REST_Request $request ) {

		$email = new Email( absint( $request->get_param( $this->get_primary_key() ) ) );

		if ( ! $email->exists() ) {
			return self::ERROR_404();
		}

		return self::SUCCESS_RESPONSE( Email_Variations::editor_data( $email ) );
	}

	/**
	 * Add a variation of an email for a language, starting as a copy of it
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_Error|WP_REST_Response
	 */
	public function create_variation( WP_REST_Request $request ) {

		$email = new Email( absint( $request->get_param( $this->get_primary_key() ) ) );

		if ( ! $email->exists() ) {
			return self::ERROR_404();
		}

		if ( ! current_user_can( 'edit_email', $email ) ) {
			return self::ERROR_403();
		}

		if ( $request->get_param( 'kind' ) === 'test' ) {

			// a test version, sharing the test evenly with the email and its other test versions
			$variation = Email_Variations::create( $email, [
				'kind' => 'test',
				'copy' => true,
			] );

		} else {

			$locale = Multilingual::sanitize_locale( $request->get_param( 'locale' ) );

			if ( ! $locale ) {
				return self::ERROR_400( 'invalid_locale', __( 'Pick a language for the variation.', 'groundhogg' ) );
			}

			$variation = Email_Variations::create( $email, [
				'audience' => [ 'locales' => [ $locale ] ],
				'title'    => sprintf(
					/* translators: 1: the email's title, 2: a language, like Français */
					__( '%1$s (%2$s)', 'groundhogg' ),
					$email->get_title(),
					Multilingual::get_locale_name( $locale )
				),
				'copy'     => true,
			] );
		}

		if ( is_wp_error( $variation ) ) {
			$variation->add_data( [ 'status' => 400 ] );

			return $variation;
		}

		return self::SUCCESS_RESPONSE( array_merge( Email_Variations::editor_data( $email ), [
			'created' => $variation->get_id(),
		] ) );
	}

	/**
	 * End an email's A/B test with a winner, or start it over with winner_id 0
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return WP_Error|WP_REST_Response
	 */
	public function declare_variation_winner( WP_REST_Request $request ) {

		$email = new Email( absint( $request->get_param( $this->get_primary_key() ) ) );

		if ( ! $email->exists() ) {
			return self::ERROR_404();
		}

		if ( ! current_user_can( 'edit_email', $email ) ) {
			return self::ERROR_403();
		}

		$winner = absint( $request->get_param( 'winner_id' ) );

		if ( $winner === 0 ) {
			Email_Variations::restart_test( $email );
		} else {

			$declared = Email_Variations::declare_winner( $email, $winner );

			if ( is_wp_error( $declared ) ) {
				$declared->add_data( [ 'status' => 400 ] );

				return $declared;
			}
		}

		return self::SUCCESS_RESPONSE( Email_Variations::editor_data( new Email( $email->get_id() ) ) );
	}

	/**
	 * On an email or a variation, action "send" sends the email to WPML to translate. On a language variation, action
	 * "pull" copies WPML's translation into it.
	 *
	 * @param WP_REST_Request $request
	 *
	 * @return mixed|WP_Error
	 */
	public function translate_with_wpml( WP_REST_Request $request ) {

		$email = new Email( absint( $request->get_param( $this->get_primary_key() ) ) );

		if ( ! $email->exists() ) {
			return self::ERROR_404();
		}

		if ( ! current_user_can( 'edit_email', $email ) ) {
			return self::ERROR_403();
		}

		if ( $request->get_param( 'action' ) === 'pull' ) {

			$locked_by = \Groundhogg\check_lock( $email );

			if ( $locked_by ) {
				return new WP_Error( 'email_locked', sprintf(
				/* translators: %s: the name of the user editing the email */
					__( '%s is editing this version, so it can\'t be changed until they\'re done.', 'groundhogg' ),
					esc_html( get_userdata( $locked_by )->display_name )
				), [ 'status' => 409 ] );
			}

			$result = WPML_Email_Package::pull( $email );
		} else {
			$result = WPML_Email_Package::register( $email );
			$result = is_wp_error( $result ) ? $result : [ 'strings' => $result ];
		}

		if ( is_wp_error( $result ) ) {
			$result->add_data( [ 'status' => 400 ] );

			return $result;
		}

		// the Variations panel lists the versions of the original email, so it gets the original's data, not the version's
		$original = new Email( $email->is_variation() ? $email->get_parent_id() : $email->get_id() );

		return self::SUCCESS_RESPONSE( [
			'result' => $result,
			'data'   => Email_Variations::editor_data( $original->exists() ? $original : new Email( $email->get_id() ) ),
		] );
	}

	public function read( WP_REST_Request $request ) {
		// The request must not be able to turn this into an update or a delete
		$query = \Groundhogg\read_only_query( $request->get_params() );

		if ( $request->has_param( 'remote_templates' ) ) {
			unset( $query['remote_templates'] );
		}

		$query = wp_parse_args( $query, [
			'select'     => '*',
			'orderby'    => $this->get_primary_key(),
			'order'      => 'DESC',
			'limit'      => 25,
			'found_rows' => true,
		] );

		$items = $this->get_db_table()->query( $query );
		$total = $this->get_db_table()->found_rows();

		$items = array_map( [ $this, 'map_raw_object_to_class' ], $items );

		if ( $request->has_param( 'remote_templates' ) ) {
			$remote_templates = map_to_class( Plugin::instance()->library->get_email_templates(), Library_Email::class );
			$items            = array_merge( $items, $remote_templates );
			$total            = $total + count( $remote_templates );
		}

		return self::SUCCESS_RESPONSE( [
			'total_items' => $total,
			'items'       => $items
		] );
	}

	public function get_db_table_name() {
		return 'emails';
	}

	/**
	 * send_permissions_callback() ('send_emails') gates the send routes; on top of
	 * that a caller must be able to view_contact any recipient that belongs to an
	 * existing contact - otherwise 'send_emails' alone lets a caller email
	 * contacts outside their team. Raw addresses that don't match a contact are
	 * left alone (there is no contact to scope against). The abilities layer
	 * (Groundhogg\Abilities\Emails) makes the same check.
	 *
	 * @param array $recipients contact IDs and/or email addresses
	 *
	 * @return true|\WP_Error
	 */
	protected function check_recipient_view_access( array $recipients ) {

		foreach ( $recipients as $recipient ) {

			if ( empty( $recipient ) ) {
				continue;
			}

			$contact = get_contactdata( is_numeric( $recipient ) ? absint( $recipient ) : sanitize_email( $recipient ) );

			if ( $contact && $contact->exists() && ! current_user_can( 'view_contact', $contact ) ) {
				return self::ERROR_403(
					'cannot_send',
					'You do not have permission to send email to one or more of the specified recipients.'
				);
			}
		}

		return true;
	}

	public function send_permissions_callback() {
		return current_user_can( 'send_emails' );
	}

	public function read_permissions_callback() {
		return is_template_site() || current_user_can( 'view_emails' ) || current_user_can( 'edit_emails' );
	}

	public function update_permissions_callback() {
		return current_user_can( 'edit_emails' );
	}

	public function create_permissions_callback() {
		return current_user_can( 'add_emails' );
	}

	public function delete_permissions_callback() {
		return current_user_can( 'delete_emails' );
	}
}
