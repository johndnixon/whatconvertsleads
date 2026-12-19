<?php
/**
 * WhatConverts API v1 client.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Api;

use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sends authenticated requests and sorts every outcome into success or a
 * WP_Error whose code says what kind of failure it was.
 *
 * Every error carries data: array( 'status' => int, 'retryable' => bool,
 * 'api_message' => string ). Use Client::is_retryable() rather than reading
 * the data directly. The client never retries by itself; callers that can
 * wait (the lead queue) decide whether and when to try again.
 *
 * In demo mode (see Settings::is_demo_mode()) requests are answered by
 * DemoResponder instead of the network. Everything after that point is
 * identical, so demo mode exercises the same parsing and error handling.
 */
final class Client {

	public const ERROR_NOT_CONFIGURED   = 'whatcleads_not_configured';
	public const ERROR_INVALID_BASE_URL = 'whatcleads_invalid_base_url';
	public const ERROR_AUTH_FAILED      = 'whatcleads_auth_failed';
	public const ERROR_RATE_LIMITED     = 'whatcleads_rate_limited';
	public const ERROR_SERVER           = 'whatcleads_server_error';
	public const ERROR_TIMEOUT          = 'whatcleads_timeout';
	public const ERROR_CONNECTION       = 'whatcleads_connection_failed';
	public const ERROR_REJECTED         = 'whatcleads_request_rejected';
	public const ERROR_INVALID_RESPONSE = 'whatcleads_invalid_response';

	private const TIMEOUT        = 15;
	private const MAX_API_LENGTH = 300;

	/**
	 * Saved credentials and settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Responder for demo mode. Created on first use when not given.
	 *
	 * @var DemoResponder|null
	 */
	private ?DemoResponder $demo;

	/**
	 * Creates the API client.
	 *
	 * @param Settings           $settings Saved credentials.
	 * @param DemoResponder|null $demo     Responder to use in demo mode. Created on first use if omitted.
	 */
	public function __construct( Settings $settings, ?DemoResponder $demo = null ) {
		$this->settings = $settings;
		$this->demo     = $demo;
	}

	/**
	 * Whether an error is temporary, so the same request is worth trying again later.
	 *
	 * True for rate limits, server errors, timeouts and connection failures.
	 * False for anything an admin or a developer has to fix first.
	 *
	 * @param \WP_Error $error Error returned by this client.
	 */
	public static function is_retryable( \WP_Error $error ): bool {
		$data = $error->get_error_data();

		return is_array( $data ) && ! empty( $data['retryable'] );
	}

	/**
	 * Checks the credentials with the lightest useful request: one lead.
	 *
	 * @return true|\WP_Error
	 */
	public function test_connection() {
		$result = $this->get_leads( array( 'leads_per_page' => 1 ) );

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * GET /leads.
	 *
	 * @param array<string, mixed> $args Query args such as start_date, end_date, leads_per_page, page_number.
	 * @return array<string, mixed>|\WP_Error The decoded response: page_number, leads_per_page, total_pages, total_leads and leads.
	 */
	public function get_leads( array $args = array() ): array|\WP_Error {
		$data = $this->request( 'GET', 'leads', $args );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		if ( ! isset( $data['leads'] ) || ! is_array( $data['leads'] ) ) {
			return $this->failure(
				self::ERROR_INVALID_RESPONSE,
				__( 'WhatConverts returned a response this plugin could not read.', 'whatconvertsleads' ),
				200,
				false
			);
		}

		return $data;
	}

	/**
	 * POST /leads.
	 *
	 * The lead_type defaults to web_form and send_notification to false, because the
	 * API requires both. Booleans are sent as "true" and "false", and empty
	 * values are left out.
	 *
	 * @param array<string, mixed> $fields Lead fields, for example email_address or additional_fields.
	 * @return array<string, mixed>|\WP_Error The decoded response, which includes lead_id.
	 */
	public function create_lead( array $fields ): array|\WP_Error {
		$fields = array_merge(
			array(
				'lead_type'         => 'web_form',
				'send_notification' => false,
			),
			$fields
		);

		$fields = $this->filtered_payload( $fields );

		$data = $this->request( 'POST', 'leads', $fields );

		if ( is_wp_error( $data ) ) {
			return $data;
		}

		// Not retryable: the lead may well have been created, and a retry could duplicate it.
		if ( ! isset( $data['lead_id'] ) ) {
			return $this->failure(
				self::ERROR_INVALID_RESPONSE,
				__( 'WhatConverts accepted the request but did not return a lead ID.', 'whatconvertsleads' ),
				200,
				false
			);
		}

		$this->announce_lead( (int) $data['lead_id'], $fields );

		return $data;
	}

	/**
	 * Lets other code change the lead before it is sent.
	 *
	 * Runs for the first try and again for every retry, on the stored payload,
	 * so a change made by a filter is never stored. A filter that does not
	 * return an array, or that throws, is ignored and the lead goes out as it was.
	 *
	 * @param array<string, mixed> $fields The payload, defaults included.
	 * @return array<string, mixed>
	 */
	private function filtered_payload( array $fields ): array {
		try {
			/**
			 * Filters the lead payload sent to WhatConverts (POST /leads).
			 *
			 * The payload holds what the visitor typed, so treat it as personal
			 * data: do not log it or send it anywhere without a reason. Anything
			 * you add is sent to WhatConverts too. Keys are the API's own field
			 * names (lead_type, send_notification, email_address, phone_number,
			 * form_name, lead_url, additional_fields), and additional_fields is an
			 * array of label => value. Runs in demo mode as well.
			 *
			 * @param array<string, mixed> $fields The payload.
			 */
			$filtered = apply_filters( 'whatcleads_lead_payload', $fields );
		} catch ( \Throwable $e ) {
			return $fields;
		}

		return is_array( $filtered ) ? $filtered : $fields;
	}

	/**
	 * Tells other code that a lead was accepted.
	 *
	 * An error thrown by a listener is caught and ignored. The lead already
	 * exists, and an exception here would make a retry send it a second time.
	 *
	 * @param int                  $lead_id The lead's ID from WhatConverts (or demo mode).
	 * @param array<string, mixed> $fields  The payload that was sent.
	 */
	private function announce_lead( int $lead_id, array $fields ): void {
		try {
			/**
			 * Fires after WhatConverts (or demo mode) accepted a new lead. This
			 * plugin's own Leads screen cache listens, so the lead shows up at once.
			 *
			 * Fires for the first try and for each retry that works, once per
			 * lead. It fires after the lead exists, so nothing here can stop it.
			 * Errors your code throws are caught and ignored.
			 *
			 * The payload holds what the visitor typed: personal data.
			 *
			 * @param int                  $lead_id      The lead's ID.
			 * @param array<string, mixed> $fields       The payload that was sent.
			 * @param bool                 $is_demo_mode True when nothing really left the site.
			 */
			do_action( 'whatcleads_lead_created', $lead_id, $fields, $this->settings->is_demo_mode() );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Sends one request and returns the decoded body of a successful response.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Endpoint relative to the base URL.
	 * @param array<string, mixed> $params Query args for GET, form fields for POST.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( string $method, string $path, array $params ): array|\WP_Error {
		if ( ! $this->settings->has_credentials() ) {
			return $this->failure(
				self::ERROR_NOT_CONFIGURED,
				__( 'Enter your WhatConverts API token and secret first.', 'whatconvertsleads' ),
				0,
				false
			);
		}

		$params = $this->normalize( $params );

		if ( $this->settings->is_demo_mode() ) {
			$this->demo ??= new DemoResponder( '', null, new DemoLeads(), new DemoFailures() );
			$response     = $this->demo->respond( $method, $path, $params, $this->settings->get_demo_scenario() );
		} else {
			$response = $this->send( $method, $path, $params );
		}

		return $this->handle_response( $response );
	}

	/**
	 * Makes the real HTTP request.
	 *
	 * @param string                             $method HTTP method.
	 * @param string                             $path   Endpoint relative to the base URL.
	 * @param array<string, string|array<mixed>> $params Normalized params.
	 * @return array<string, mixed>|\WP_Error Raw wp_remote_request() result, or a WP_Error for a bad base URL.
	 */
	private function send( string $method, string $path, array $params ): array|\WP_Error {
		$base = $this->base_url();

		if ( is_wp_error( $base ) ) {
			return $base;
		}

		$url  = $base . ltrim( $path, '/' );
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			// Never follow redirects: the credentials must only go to the configured host.
			'redirection' => 0,
			'user-agent'  => 'WhatConvertsLeadConnector/' . WHATCLEADS_VERSION,
			'headers'     => array(
				'Accept'        => 'application/json',
				'Authorization' => 'Basic ' . base64_encode( $this->settings->get_token() . ':' . $this->settings->get_secret() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for HTTP Basic auth.
			),
		);

		$query = http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );

		if ( 'GET' === $method ) {
			if ( '' !== $query ) {
				$url .= '?' . $query;
			}
		} else {
			// The API wants form encoding, not JSON.
			$args['headers']['Content-Type'] = 'application/x-www-form-urlencoded; charset=utf-8';
			$args['body']                    = $query;
		}

		return wp_remote_request( $url, $args );
	}

	/**
	 * The API base URL, which can be overridden by constant or the whatcleads_api_base_url filter.
	 *
	 * Must be https, because credentials are sent with every request.
	 *
	 * @return string|\WP_Error Base URL with a trailing slash.
	 */
	private function base_url(): string|\WP_Error {
		$url = apply_filters( 'whatcleads_api_base_url', WHATCLEADS_API_BASE_URL );
		$url = is_string( $url ) ? trailingslashit( trim( $url ) ) : '';

		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			return $this->failure(
				self::ERROR_INVALID_BASE_URL,
				__( 'The WhatConverts API base URL must be a valid https URL.', 'whatconvertsleads' ),
				0,
				false
			);
		}

		return $url;
	}

	/**
	 * Turns a wp_remote_request()-shaped result into decoded data or a classified error.
	 *
	 * @param array<string, mixed>|\WP_Error $response Raw result.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function handle_response( $response ): array|\WP_Error {
		if ( is_wp_error( $response ) ) {
			return $this->is_client_error( $response ) ? $response : $this->transport_failure( $response );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 ) {
			if ( is_array( $data ) ) {
				return $data;
			}

			return $this->failure(
				self::ERROR_INVALID_RESPONSE,
				__( 'WhatConverts returned a response this plugin could not read.', 'whatconvertsleads' ),
				$status,
				false
			);
		}

		$api_message = '';
		if ( is_array( $data ) && isset( $data['error_message'] ) && is_string( $data['error_message'] ) ) {
			$api_message = wp_html_excerpt( sanitize_text_field( $data['error_message'] ), self::MAX_API_LENGTH, '…' );
		}

		if ( 401 === $status ) {
			return $this->failure(
				self::ERROR_AUTH_FAILED,
				$this->with_detail( __( 'WhatConverts rejected your API credentials. Check your API token and secret.', 'whatconvertsleads' ), $api_message ),
				$status,
				false,
				$api_message
			);
		}

		if ( 429 === $status ) {
			return $this->failure(
				self::ERROR_RATE_LIMITED,
				$this->with_detail( __( 'WhatConverts is limiting requests right now. Try again in a few minutes.', 'whatconvertsleads' ), $api_message ),
				$status,
				true,
				$api_message
			);
		}

		if ( $status >= 500 ) {
			return $this->failure(
				self::ERROR_SERVER,
				$this->with_detail(
					/* translators: %d: HTTP status code. */
					sprintf( __( 'WhatConverts had a server error (HTTP %d). Try again shortly.', 'whatconvertsleads' ), $status ),
					$api_message
				),
				$status,
				true,
				$api_message
			);
		}

		$detail = '' !== $api_message
			? $api_message
			/* translators: %d: HTTP status code. */
			: sprintf( __( 'HTTP %d', 'whatconvertsleads' ), $status );

		return $this->failure(
			self::ERROR_REJECTED,
			/* translators: %s: reason given by WhatConverts, or an HTTP status. */
			sprintf( __( 'WhatConverts rejected the request: %s', 'whatconvertsleads' ), $detail ),
			$status,
			false,
			$api_message
		);
	}

	/**
	 * Classifies a failure that happened before any HTTP response arrived.
	 *
	 * @param \WP_Error $error Error from the HTTP API.
	 */
	private function transport_failure( \WP_Error $error ): \WP_Error {
		$message = $error->get_error_message();

		if ( false !== stripos( $message, 'timed out' ) || false !== stripos( $message, 'cURL error 28' ) ) {
			return $this->failure(
				self::ERROR_TIMEOUT,
				__( 'The request to WhatConverts timed out. Try again shortly.', 'whatconvertsleads' ),
				0,
				true
			);
		}

		return $this->failure(
			self::ERROR_CONNECTION,
			/* translators: %s: technical reason from WordPress. */
			sprintf( __( 'Could not reach WhatConverts: %s', 'whatconvertsleads' ), $message ),
			0,
			true
		);
	}

	/**
	 * Whether a WP_Error is one this client already built (for example a bad base URL).
	 *
	 * @param \WP_Error $error Error to inspect.
	 */
	private function is_client_error( \WP_Error $error ): bool {
		return 0 === strpos( (string) $error->get_error_code(), 'whatcleads_' ) && is_array( $error->get_error_data() );
	}

	/**
	 * Appends the API's own message, when it gave one.
	 *
	 * @param string $message     Our message.
	 * @param string $api_message Message from the API, possibly empty.
	 */
	private function with_detail( string $message, string $api_message ): string {
		return '' === $api_message ? $message : $message . ' (' . $api_message . ')';
	}

	/**
	 * Builds a classified error.
	 *
	 * @param string $code        One of the ERROR_ constants.
	 * @param string $message     Text safe to show an admin.
	 * @param int    $status      HTTP status, or 0 if there was no response.
	 * @param bool   $retryable   Whether trying the same request again later could succeed.
	 * @param string $api_message The API's own error_message, if any.
	 */
	private function failure( string $code, string $message, int $status, bool $retryable, string $api_message = '' ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			array(
				'status'      => $status,
				'retryable'   => $retryable,
				'api_message' => $api_message,
			)
		);
	}

	/**
	 * Prepares params for the wire: booleans become "true"/"false" (PHP would
	 * otherwise send 1 and 0), everything else becomes a string, and null,
	 * empty and non-scalar values are dropped.
	 *
	 * @param array<string, mixed> $params Raw params.
	 * @return array<string, string|array<mixed>>
	 */
	private function normalize( array $params ): array {
		$clean = array();

		foreach ( $params as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = $this->normalize( $value );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			} elseif ( is_scalar( $value ) ) {
				$value = (string) $value;
			} else {
				continue;
			}

			if ( '' === $value || array() === $value ) {
				continue;
			}

			$clean[ $key ] = $value;
		}

		return $clean;
	}
}
