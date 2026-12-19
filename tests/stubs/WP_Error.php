<?php
/**
 * A minimal stand-in for WordPress's WP_Error, with the same behaviour for the
 * methods this plugin uses, so unit tests need no WordPress.
 *
 * @package WHATCLEADS
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.Files.FileName

class WP_Error {

	/**
	 * @var array<string, array<int, string>>
	 */
	public $errors = array();

	/**
	 * @var array<string, mixed>
	 */
	public $error_data = array();

	public function __construct( $code = '', $message = '', $data = '' ) {
		if ( empty( $code ) ) {
			return;
		}

		$this->add( $code, $message, $data );
	}

	public function get_error_codes() {
		return array_keys( $this->errors );
	}

	public function get_error_code() {
		$codes = $this->get_error_codes();

		return $codes ? $codes[0] : '';
	}

	public function get_error_message( $code = '' ) {
		if ( empty( $code ) ) {
			$code = $this->get_error_code();
		}

		return $this->errors[ $code ][0] ?? '';
	}

	public function get_error_data( $code = '' ) {
		if ( empty( $code ) ) {
			$code = $this->get_error_code();
		}

		return $this->error_data[ $code ] ?? null;
	}

	public function has_errors() {
		return ! empty( $this->errors );
	}

	public function add( $code, $message, $data = '' ) {
		$this->errors[ $code ][] = $message;

		if ( ! empty( $data ) ) {
			$this->error_data[ $code ] = $data;
		}
	}
}
