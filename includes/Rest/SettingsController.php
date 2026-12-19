<?php
/**
 * REST routes behind the settings screen.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Rest;

use WHATCLEADS\Api\Client;
use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the React settings screen read, save and test the API credentials.
 *
 * Routes (all admin-only, all behind the REST nonce that wp.apiFetch sends):
 *
 *   GET    /whatconvertsleads/v1/settings         What the screen may see (the secret is masked).
 *   POST   /whatconvertsleads/v1/settings         Save the token and secret.
 *   DELETE /whatconvertsleads/v1/settings         Disconnect: remove the credentials and all other plugin data.
 *   POST   /whatconvertsleads/v1/connection-test  Try the *saved* credentials against the API.
 *
 * The connection test deliberately takes no input. It only ever uses what is
 * already saved, so this route cannot be pointed at another host or used to
 * try credentials the site has not stored.
 */
final class SettingsController {

	public const REST_NAMESPACE = 'whatconvertsleads/v1';

	/**
	 * Saved credentials and settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The WhatConverts API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Creates the controller.
	 *
	 * @param Settings $settings Saved credentials and settings.
	 * @param Client   $client   The WhatConverts API client.
	 */
	public function __construct( Settings $settings, Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
	}

	/**
	 * Hooks the routes into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the routes. Runs on rest_api_init.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						// Cleaned and validated by Settings::update(), which knows the rules.
						'api_token'  => array(
							'type'     => 'string',
							'required' => false,
						),
						'api_secret' => array(
							'type'     => 'string',
							'required' => false,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_settings' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/connection-test',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test_connection' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Only people who can manage options (administrators) may use these routes.
	 *
	 * @return true|\WP_Error
	 */
	public function check_permission() {
		if ( current_user_can( Settings::CAPABILITY ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to manage these settings.', 'whatconvertsleads' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * GET /settings.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings(): array {
		return $this->settings->get_public_view();
	}

	/**
	 * POST /settings.
	 *
	 * A blank secret keeps the saved one (see Settings::sanitize()), which is
	 * how the screen saves a token change without ever holding the secret.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>|\WP_Error The new public view, or the first validation error.
	 */
	public function save_settings( \WP_REST_Request $request ) {
		$result = $this->settings->update(
			array(
				'api_token'  => $request->get_param( 'api_token' ),
				'api_secret' => $request->get_param( 'api_secret' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $this->to_rest_error( $result );
		}

		return $this->settings->get_public_view();
	}

	/**
	 * DELETE /settings: disconnect, removing everything the plugin has stored.
	 *
	 * The credentials go first. Then the action below tells every other part of
	 * the plugin to remove its own data (cached leads, queued submissions and
	 * their scheduled retries), so each of those parts owns its own cleanup and
	 * this controller never needs to know what exists. The plugin stays active
	 * and ready to be connected again.
	 *
	 * @return array<string, mixed> The now-empty public view.
	 */
	public function delete_settings(): array {
		$this->settings->clear();

		/**
		 * Fires after the credentials are removed on Disconnect.
		 *
		 * Anything the plugin stores must hook in here and delete it. Do not
		 * touch data that belongs to other plugins, such as Action Scheduler's
		 * shared tables.
		 */
		do_action( 'whatcleads_disconnected' );

		return $this->settings->get_public_view();
	}

	/**
	 * POST /connection-test.
	 *
	 * A failed test is a normal, expected answer, so it comes back as a 200
	 * with success false and the reason. Only a problem with the request itself
	 * (no permission, bad nonce) is an HTTP error.
	 *
	 * @return array{success: bool, code: string, message: string, is_demo_mode: bool}
	 */
	public function test_connection(): array {
		$result = $this->client->test_connection();

		if ( is_wp_error( $result ) ) {
			return array(
				'success'      => false,
				'code'         => (string) $result->get_error_code(),
				// Already cleaned and shortened by the client.
				'message'      => $result->get_error_message(),
				'is_demo_mode' => $this->settings->is_demo_mode(),
			);
		}

		return array(
			'success'      => true,
			'code'         => '',
			'message'      => __( 'Connected.', 'whatconvertsleads' ),
			'is_demo_mode' => $this->settings->is_demo_mode(),
		);
	}

	/**
	 * Turns Settings' errors into one REST error.
	 *
	 * Bad input is a 400. A failed database write is the server's problem, so
	 * it is a 500. Only the first problem is reported, with the name of the
	 * field it belongs to so the screen can mark the right input.
	 *
	 * @param \WP_Error $errors Errors from Settings::update().
	 */
	private function to_rest_error( \WP_Error $errors ): \WP_Error {
		$code = (string) $errors->get_error_code();
		$data = $errors->get_error_data( $code );

		return new \WP_Error(
			$code,
			$errors->get_error_message( $code ),
			array(
				'status' => 'whatcleads_save_failed' === $code ? 500 : 400,
				'field'  => is_array( $data ) && isset( $data['field'] ) ? (string) $data['field'] : '',
			)
		);
	}
}
