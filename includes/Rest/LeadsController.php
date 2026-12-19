<?php
/**
 * REST route behind the Leads screen.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Rest;

use WHATCLEADS\Api\Client;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the React Leads screen read a page of leads.
 *
 *   GET /whatconvertsleads/v1/leads
 *       ?start_date=YYYY-MM-DD&end_date=YYYY-MM-DD   UTC days; the last 7 days by default.
 *       &page_number=1&leads_per_page=25
 *       &refresh=true                                 Skip the cache and fetch again.
 *
 * Admin-only, behind the REST nonce that wp.apiFetch sends. LeadsService does the
 * validating, fetching and caching; this class only checks who is asking and
 * turns failures into HTTP errors the screen can show.
 */
final class LeadsController {

	/**
	 * What to answer with for each way WhatConverts can fail.
	 *
	 * The client's own error data carries the HTTP status WhatConverts sent, which
	 * must never be passed on as ours: a 401 from WhatConverts would look like the
	 * admin's own login had expired. So each failure gets a status of our own.
	 */
	private const STATUS_FOR_CODE = array(
		Client::ERROR_NOT_CONFIGURED   => 400,
		Client::ERROR_INVALID_BASE_URL => 500,
		Client::ERROR_AUTH_FAILED      => 502,
		Client::ERROR_RATE_LIMITED     => 429,
		Client::ERROR_SERVER           => 502,
		Client::ERROR_TIMEOUT          => 504,
		Client::ERROR_CONNECTION       => 502,
		Client::ERROR_REJECTED         => 502,
		Client::ERROR_INVALID_RESPONSE => 502,
	);

	/**
	 * Fetches and caches leads.
	 *
	 * @var LeadsService
	 */
	private LeadsService $leads;

	/**
	 * Creates the controller.
	 *
	 * @param LeadsService $leads Fetches and caches leads.
	 */
	public function __construct( LeadsService $leads ) {
		$this->leads = $leads;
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
			'/leads',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_leads' ),
				'permission_callback' => array( $this, 'check_permission' ),
				// The values are checked in LeadsService, which knows the rules and
				// names the field at fault; here they only need to arrive as text.
				'args'                => array(
					'start_date'     => array( 'type' => 'string' ),
					'end_date'       => array( 'type' => 'string' ),
					'page_number'    => array( 'type' => 'string' ),
					'leads_per_page' => array( 'type' => 'string' ),
					'refresh'        => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Only people who can manage options (administrators) may read leads.
	 *
	 * @return true|\WP_Error
	 */
	public function check_permission() {
		if ( current_user_can( Settings::CAPABILITY ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view these leads.', 'whatconvertsleads' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /leads.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_leads( \WP_REST_Request $request ) {
		$result = $this->leads->get_page(
			array(
				'start_date'     => $request->get_param( 'start_date' ),
				'end_date'       => $request->get_param( 'end_date' ),
				'page_number'    => $request->get_param( 'page_number' ),
				'leads_per_page' => $request->get_param( 'leads_per_page' ),
			),
			filter_var( $request->get_param( 'refresh' ), FILTER_VALIDATE_BOOLEAN )
		);

		return is_wp_error( $result ) ? $this->to_rest_error( $result ) : $result;
	}

	/**
	 * Turns a failure into a REST error with a status of our own.
	 *
	 * A bad request (from LeadsService) keeps its 400 and the name of the field at
	 * fault. A failure talking to WhatConverts gets the status in STATUS_FOR_CODE
	 * and says whether trying again later could help. The API's own wording is
	 * left out; the message is the client's already-cleaned one.
	 *
	 * @param \WP_Error $error Error from LeadsService.
	 */
	private function to_rest_error( \WP_Error $error ): \WP_Error {
		$code = (string) $error->get_error_code();
		$data = $error->get_error_data( $code );

		if ( 'whatcleads_invalid_leads_query' === $code ) {
			return new \WP_Error(
				$code,
				$error->get_error_message( $code ),
				array(
					'status' => 400,
					'field'  => is_array( $data ) && isset( $data['field'] ) ? (string) $data['field'] : '',
				)
			);
		}

		return new \WP_Error(
			$code,
			$error->get_error_message( $code ),
			array(
				'status'    => self::STATUS_FOR_CODE[ $code ] ?? 500,
				'retryable' => Client::is_retryable( $error ),
			)
		);
	}
}
