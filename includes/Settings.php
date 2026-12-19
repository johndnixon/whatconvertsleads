<?php
/**
 * Stores, validates and exposes the WhatConverts API credentials.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS;

defined( 'ABSPATH' ) || exit;

/**
 * Credentials live in a single option: array( 'api_token' => '', 'api_secret' => '' ).
 *
 * The secret is never returned in full. Callers that need it for an API request
 * use get_secret(); anything sent to the browser uses get_public_view().
 */
final class Settings {

	public const OPTION     = 'whatcleads_settings';
	public const GROUP      = 'whatcleads_settings_group';
	public const CAPABILITY = 'manage_options';

	/**
	 * Saving this API token switches the plugin to demo mode: requests are
	 * answered from sample data bundled with the plugin and nothing is sent to
	 * WhatConverts. The secret can be any value, but is still required.
	 *
	 * Adding an underscore and a scenario name (for example "whatcleads_demo_401")
	 * makes every request fail in that way instead. See demo-data/scenarios.json.
	 */
	public const DEMO_TOKEN = 'whatcleads_demo';

	private const MAX_LENGTH = 255;

	/**
	 * Hooks registration of the setting.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_setting' ) );
	}

	/**
	 * Registers the option with the Settings API.
	 *
	 * Deliberately not exposed in the REST API, so core's /wp/v2/settings
	 * endpoint can never return the secret.
	 */
	public function register_setting(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( $this, 'sanitize_option' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * The API token (used as the Basic auth username).
	 */
	public function get_token(): string {
		return (string) ( $this->stored()['api_token'] ?? '' );
	}

	/**
	 * The API secret (used as the Basic auth password). Never print this.
	 */
	public function get_secret(): string {
		return (string) ( $this->stored()['api_secret'] ?? '' );
	}

	/**
	 * Whether both credentials have been saved.
	 */
	public function has_credentials(): bool {
		return '' !== $this->get_token() && '' !== $this->get_secret();
	}

	/**
	 * Whether the saved credentials are the demo key, meaning sample data
	 * should be used instead of the real API.
	 */
	public function is_demo_mode(): bool {
		$token = $this->get_token();

		return self::DEMO_TOKEN === $token || str_starts_with( $token, self::DEMO_TOKEN . '_' );
	}

	/**
	 * Which demo scenario the saved token selects: an empty string for the
	 * normal sample data, otherwise the name after "whatcleads_demo_" (for example
	 * "401" or "timeout"). Always empty outside demo mode.
	 */
	public function get_demo_scenario(): string {
		if ( ! $this->is_demo_mode() ) {
			return '';
		}

		return substr( $this->get_token(), strlen( self::DEMO_TOKEN . '_' ) );
	}

	/**
	 * A masked version of the secret that is safe to show to an admin.
	 */
	public function get_masked_secret(): string {
		$secret = $this->get_secret();

		if ( '' === $secret ) {
			return '';
		}

		// Only reveal the last four characters when that leaves most of it hidden.
		$tail = strlen( $secret ) >= 12 ? substr( $secret, -4 ) : '';

		return str_repeat( '•', 8 ) . $tail;
	}

	/**
	 * What the settings screen is allowed to see.
	 *
	 * @return array{api_token: string, has_secret: bool, masked_secret: string, is_demo_mode: bool, demo_scenario: string}
	 */
	public function get_public_view(): array {
		return array(
			'api_token'     => $this->get_token(),
			'has_secret'    => '' !== $this->get_secret(),
			'masked_secret' => $this->get_masked_secret(),
			'is_demo_mode'  => $this->is_demo_mode(),
			'demo_scenario' => $this->get_demo_scenario(),
		);
	}

	/**
	 * Cleans raw input into the shape we store. Does not validate.
	 *
	 * A blank secret means "keep the saved one", because the saved secret is
	 * never sent back to the browser. That only applies while the token is
	 * unchanged; a new token must come with its secret.
	 *
	 * @param mixed $input Raw input, normally array( 'api_token' => '', 'api_secret' => '' ).
	 * @return array{api_token: string, api_secret: string}
	 */
	public function sanitize( $input ): array {
		$input  = is_array( $input ) ? $input : array();
		$stored = $this->stored();

		$token  = isset( $input['api_token'] ) && is_string( $input['api_token'] ) ? trim( $input['api_token'] ) : '';
		$secret = isset( $input['api_secret'] ) && is_string( $input['api_secret'] ) ? trim( $input['api_secret'] ) : '';

		$stored_token = (string) ( $stored['api_token'] ?? '' );

		if ( '' === $secret && $token === $stored_token ) {
			$secret = (string) ( $stored['api_secret'] ?? '' );
		}

		return array(
			'api_token'  => $token,
			'api_secret' => $secret,
		);
	}

	/**
	 * Validates sanitized values.
	 *
	 * Each error carries the field name in its data, so a UI can mark the field.
	 *
	 * @param array{api_token: string, api_secret: string} $values Sanitized values.
	 */
	public function validate( array $values ): \WP_Error {
		$errors = new \WP_Error();

		$token = $values['api_token'] ?? '';
		if ( '' === $token ) {
			$errors->add( 'whatcleads_token_required', __( 'Enter your API token.', 'whatconvertsleads' ), array( 'field' => 'api_token' ) );
		} elseif ( ! $this->is_credential_shaped( $token ) || str_contains( $token, ':' ) ) {
			// A colon would break the "token:secret" Basic auth pair.
			$errors->add( 'whatcleads_token_invalid', __( 'The API token contains characters that are not allowed.', 'whatconvertsleads' ), array( 'field' => 'api_token' ) );
		}

		$secret = $values['api_secret'] ?? '';
		if ( '' === $secret ) {
			$errors->add( 'whatcleads_secret_required', __( 'Enter your API secret.', 'whatconvertsleads' ), array( 'field' => 'api_secret' ) );
		} elseif ( ! $this->is_credential_shaped( $secret ) ) {
			$errors->add( 'whatcleads_secret_invalid', __( 'The API secret contains characters that are not allowed.', 'whatconvertsleads' ), array( 'field' => 'api_secret' ) );
		}

		return $errors;
	}

	/**
	 * Sanitizes, validates and saves credentials.
	 *
	 * This is the method the settings screen's REST route will call.
	 *
	 * @param mixed $input Raw input.
	 * @return true|\WP_Error True on success (including "nothing changed").
	 */
	public function update( $input ) {
		$values = $this->sanitize( $input );
		$errors = $this->validate( $values );

		if ( $errors->has_errors() ) {
			return $errors;
		}

		if ( $values == $this->stored() ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Array equality, order-independent.
			return true;
		}

		// Not autoloaded: credentials are only needed in admin and cron requests.
		if ( ! update_option( self::OPTION, $values, false ) ) {
			return new \WP_Error( 'whatcleads_save_failed', __( 'The settings could not be saved.', 'whatconvertsleads' ) );
		}

		return true;
	}

	/**
	 * Settings API sanitize callback, used if the option is saved through
	 * update_option() or options.php rather than update().
	 *
	 * On invalid input it keeps the previous value and reports the errors.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, string>
	 */
	public function sanitize_option( $input ): array {
		$values = $this->sanitize( $input );
		$errors = $this->validate( $values );

		if ( $errors->has_errors() ) {
			foreach ( $errors->get_error_codes() as $code ) {
				add_settings_error( self::OPTION, $code, $errors->get_error_message( $code ) );
			}

			return $this->stored();
		}

		return $values;
	}

	/**
	 * Removes the saved credentials ("disconnect").
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Whether a value is printable ASCII with no spaces, within the length limit.
	 *
	 * Credentials are sent in an HTTP header, so anything else is a typo or a
	 * pasted artifact. The secret is not passed through sanitize_text_field(),
	 * which could silently alter it.
	 *
	 * @param string $value Value to check.
	 */
	private function is_credential_shaped( string $value ): bool {
		return strlen( $value ) <= self::MAX_LENGTH && 1 === preg_match( '/^[\x21-\x7E]+$/', $value );
	}

	/**
	 * The saved option as an array.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$value = get_option( self::OPTION, array() );

		return is_array( $value ) ? $value : array();
	}
}
