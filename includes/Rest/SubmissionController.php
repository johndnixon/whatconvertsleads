<?php
/**
 * Public REST route that receives the contact form.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Rest;

use WHATCLEADS\Submissions\Fields;
use WHATCLEADS\Submissions\Handler;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the form on the front end hand a submission to the plugin.
 *
 *   POST /whatconvertsleads/v1/submissions
 *       name, email, phone, message      What the visitor typed.
 *       form_name, page_url              Where it came from (optional).
 *       whatcleads_website               The honeypot; people leave it empty.
 *
 * Success:  200 { "success": true, "message": "..." }
 * Failure:  { "code", "message", "data": { "status", "fields"? } }
 *
 * The route is public on purpose: visitors are not logged in. It has no nonce
 * either, because pages that hold the form are often cached, and a cached nonce
 * would be out of date. Abuse is held back by the honeypot and a per-visitor
 * rate limit, both in Handler. Only the form's own fields are passed on; any
 * other parameter in the request is ignored.
 *
 * The answer never says whether the lead went straight to WhatConverts or was
 * put in the retry queue. To the visitor both are "received", and telling them
 * apart would reveal when the API is having trouble.
 */
final class SubmissionController {

	public const ROUTE = '/submissions';

	/**
	 * The only request parameters that reach the handler.
	 */
	private const ACCEPTED_PARAMS = array(
		Fields::FIELD_NAME,
		Fields::FIELD_EMAIL,
		Fields::FIELD_PHONE,
		Fields::FIELD_MESSAGE,
		Fields::FIELD_FORM_NAME,
		Fields::FIELD_PAGE_URL,
		Fields::HONEYPOT_FIELD,
	);

	/**
	 * Deals with each form submission.
	 *
	 * @var Handler
	 */
	private Handler $handler;

	/**
	 * Creates the controller.
	 *
	 * @param Handler $handler Deals with each form submission.
	 */
	public function __construct( Handler $handler ) {
		$this->handler = $handler;
	}

	/**
	 * Hooks the route into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route. Runs on rest_api_init.
	 */
	public function register_routes(): void {
		register_rest_route(
			SettingsController::REST_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit' ),
				// Public by design (see the class comment). Anyone may send the form.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * POST /submissions.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array{success: bool, message: string}|\WP_Error
	 */
	public function submit( \WP_REST_Request $request ) {
		$input = array();
		foreach ( self::ACCEPTED_PARAMS as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$input[ $key ] = $value;
			}
		}

		$result = $this->handler->submit( $input, $this->visitor() );

		if ( is_wp_error( $result ) ) {
			return $this->to_rest_error( $result );
		}

		return array(
			'success' => true,
			'message' => $result['message'],
		);
	}

	/**
	 * Who is asking, for the rate limit.
	 *
	 * Uses the address the web server saw (REMOTE_ADDR). Headers such as
	 * X-Forwarded-For are NOT used, because any visitor can write those and
	 * would pick a new "address" for every attempt.
	 *
	 * Behind a proxy or load balancer REMOTE_ADDR is the proxy's address, so
	 * everyone would share one limit. A site in that position can supply the
	 * real address with the whatcleads_client_ip filter. The address is only
	 * ever used to make a salted hash (see RateLimiter); it is never stored or
	 * sent to WhatConverts.
	 *
	 * An empty result means "unknown", and an unknown visitor is not limited.
	 */
	private function visitor(): string {
		$ip = '';

		if ( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate = trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
			$ip        = false !== filter_var( $candidate, FILTER_VALIDATE_IP ) ? $candidate : '';
		}

		/**
		 * Filters the visitor address used for the rate limit.
		 *
		 * @param string $ip The address (REMOTE_ADDR), or an empty string.
		 */
		$filtered = apply_filters( 'whatcleads_client_ip', $ip );

		return is_string( $filtered ) ? trim( $filtered ) : $ip;
	}

	/**
	 * Keeps only what the visitor may see: the code, the plain message, the
	 * HTTP status and, for validation problems, which field to mark.
	 *
	 * @param \WP_Error $error Error from Handler.
	 */
	private function to_rest_error( \WP_Error $error ): \WP_Error {
		$code = (string) $error->get_error_code();
		$data = $error->get_error_data( $code );
		$data = is_array( $data ) ? $data : array();

		$out = array( 'status' => isset( $data['status'] ) ? (int) $data['status'] : 500 );
		if ( isset( $data['fields'] ) && is_array( $data['fields'] ) ) {
			$out['fields'] = $data['fields'];
		}

		return new \WP_Error( $code, $error->get_error_message( $code ), $out );
	}
}
