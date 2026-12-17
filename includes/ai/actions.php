<?php

namespace Groundhogg\AI;

use function Groundhogg\base64url_encode;
use function Groundhogg\get_master_license;
use function Groundhogg\get_post_var;
use function Groundhogg\remote_post_json;
use function Groundhogg\verify_admin_ajax_nonce;

function ajax_generate_job_with_prompt() {

	if ( ! verify_admin_ajax_nonce() ) {
		wp_send_json_error();
	}

	$license = get_master_license();

	if ( ! $license ) {
		wp_send_json_error();
	}

	$prompt = get_post_var( 'prompt', [] );

	// the `/ready` endpoint preloads a job_id without actually sending anything to the AI,
	// and links it with a pre-determined email address so that we can poll the result
	$res = remote_post_json( "https://ai.groundhogg.io/", [
		'license_key' => $license,
		'prompt'      => $prompt
	] );

	if ( is_wp_error( $res ) ) {
		wp_send_json_error( $res );
	}

	// what ai.groundhogg.io sends back goes to the browser, so only ever the id, never its own text
	$job_id = is_object( $res ) && is_string( $res->job_id ?? null ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', $res->job_id ) : '';

	if ( ! $job_id || empty( $res->prefix ) ) {
		wp_send_json_error( [ 'error' => __( 'The AI service could not be reached, please try again later.', 'groundhogg' ) ] );
	}

	wp_send_json( [
		'job_id' => $job_id,
	] );

}

/**
 * Generate an email address where the user can forward an email to and Groundhogg will convert that email into blocks for them.
 *
 * @return void
 */
function ajax_generate_ai_converter_email_address() {

	if ( ! verify_admin_ajax_nonce() ) {
		wp_send_json_error();
	}

	$license = get_master_license();

	if ( ! $license ) {
		wp_send_json_error();
	}

	// the `/ready` endpoint preloads a job_id without actually sending anything to the AI,
	// and links it with a pre-determined email address so that we can poll the result
	$res = remote_post_json( "https://ai.groundhogg.io/ready", [
		'license_key' => $license
	] );

	if ( is_wp_error( $res ) ) {
		wp_send_json_error( [ 'error' => $res->get_error_message() ] );
	}

	// what ai.groundhogg.io sends back goes to the browser, so only ever ids, never its own text
	$job_id       = is_object( $res ) && is_string( $res->job_id ?? null ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', $res->job_id ) : '';
	$email_prefix = is_object( $res ) && is_string( $res->prefix ?? null ) ? preg_replace( '/[^A-Za-z0-9._+-]/', '', $res->prefix ) : '';

	if ( ! $job_id || ! $email_prefix ) {
		wp_send_json_error( [ 'error' => __( 'The AI service could not be reached, please try again later.', 'groundhogg' ) ] );
	}

	wp_send_json( [
		'job_id' => $job_id,
		'email'  => $email_prefix. '@ai.groundhogg.io'
	] );
}

add_action( 'wp_ajax_gh_generate_ai_converter_email_address', __NAMESPACE__ . '\ajax_generate_ai_converter_email_address' );
