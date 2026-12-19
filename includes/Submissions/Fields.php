<?php
/**
 * The form's fixed fields: cleaning, validation and the mapping to WhatConverts.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Submissions;

defined( 'ABSPATH' ) || exit;

/**
 * Turns what a visitor typed into a lead the WhatConverts API accepts.
 *
 * The form has four fields and no form builder:
 *
 * - Name (required)
 * - Email (required)
 * - Phone (optional, any country)
 * - Message (optional)
 *
 * Where each one goes in WhatConverts (POST /leads has no name or message
 * field for a web form lead):
 *
 * - email_address and phone_number are fields of their own. The phone number
 *   must be E.164, such as +12025550143.
 * - Name and Message go in additional_fields, which WhatConverts shows with the
 *   lead.
 * - A phone number that cannot be turned into E.164 is not rejected, because
 *   losing a lead over a typing habit is worse than a messy number. It is
 *   kept as typed in additional_fields instead.
 *
 * The visitor's IP address and browser details are never collected.
 */
final class Fields {

	public const FIELD_NAME    = 'name';
	public const FIELD_EMAIL   = 'email';
	public const FIELD_PHONE   = 'phone';
	public const FIELD_MESSAGE = 'message';

	/**
	 * Hidden field that real visitors leave empty. Bots tend to fill in every
	 * field they find. See Handler.
	 */
	public const HONEYPOT_FIELD = 'whatcleads_website';

	/**
	 * Hidden fields the form fills in itself.
	 */
	public const FIELD_FORM_NAME = 'form_name';
	public const FIELD_PAGE_URL  = 'page_url';

	/**
	 * Most characters each field may hold.
	 */
	public const MAX_NAME      = 100;
	public const MAX_EMAIL     = 254;
	public const MAX_PHONE     = 40;
	public const MAX_MESSAGE   = 2000;
	public const MAX_FORM_NAME = 100;
	public const MAX_PAGE_URL  = 2000;

	/**
	 * Name of the form when the page does not give one.
	 */
	public const DEFAULT_FORM_NAME = 'Website form';

	/**
	 * Labels sent to WhatConverts as additional_fields. They are data, not
	 * interface text, so they are never translated: a lead must look the same
	 * whatever language the site uses.
	 */
	public const LABEL_NAME           = 'Name';
	public const LABEL_MESSAGE        = 'Message';
	public const LABEL_PHONE_AS_TYPED = 'Phone (as entered)';

	public const ERROR_INVALID = 'whatcleads_invalid_submission';

	/**
	 * Cleans and checks a submission.
	 *
	 * @param array<string, mixed> $input What the browser sent.
	 * @return array<string, string>|\WP_Error The clean values (see below), or
	 *         a WP_Error with data array( 'status' => 400, 'fields' => array( field => message ) ).
	 *
	 * Clean values: name, email, phone (as typed), phone_e164 (empty when the
	 * phone number is missing or cannot be converted), message, form_name and
	 * page_url.
	 */
	public static function sanitize( array $input ): array|\WP_Error {
		$name    = self::text( $input[ self::FIELD_NAME ] ?? '' );
		$email   = self::text( $input[ self::FIELD_EMAIL ] ?? '' );
		$phone   = self::text( $input[ self::FIELD_PHONE ] ?? '' );
		$message = self::multiline( $input[ self::FIELD_MESSAGE ] ?? '' );
		$errors  = array();

		if ( '' === $name ) {
			$errors[ self::FIELD_NAME ] = __( 'Please enter your name.', 'whatconvertsleads' );
		} elseif ( self::length( $name ) > self::MAX_NAME ) {
			$errors[ self::FIELD_NAME ] = __( 'That name is too long.', 'whatconvertsleads' );
		}

		if ( '' === $email ) {
			$errors[ self::FIELD_EMAIL ] = __( 'Please enter your email address.', 'whatconvertsleads' );
		} elseif ( self::length( $email ) > self::MAX_EMAIL || ! is_email( $email ) ) {
			$errors[ self::FIELD_EMAIL ] = __( 'Please enter a valid email address.', 'whatconvertsleads' );
		}

		if ( self::length( $phone ) > self::MAX_PHONE ) {
			$errors[ self::FIELD_PHONE ] = __( 'That phone number is too long.', 'whatconvertsleads' );
		}

		if ( self::length( $message ) > self::MAX_MESSAGE ) {
			$errors[ self::FIELD_MESSAGE ] = __( 'That message is too long.', 'whatconvertsleads' );
		}

		if ( array() !== $errors ) {
			return new \WP_Error(
				self::ERROR_INVALID,
				__( 'Please check the form and try again.', 'whatconvertsleads' ),
				array(
					'status' => 400,
					'fields' => $errors,
				)
			);
		}

		$form_name = self::limit( self::text( $input[ self::FIELD_FORM_NAME ] ?? '' ), self::MAX_FORM_NAME );

		return array(
			self::FIELD_NAME    => $name,
			self::FIELD_EMAIL   => $email,
			self::FIELD_PHONE   => $phone,
			'phone_e164'        => self::normalize_phone( $phone ),
			self::FIELD_MESSAGE => $message,
			'form_name'         => '' === $form_name ? self::DEFAULT_FORM_NAME : $form_name,
			'page_url'          => self::page_url( $input[ self::FIELD_PAGE_URL ] ?? '' ),
		);
	}

	/**
	 * Turns clean values into the fields of POST /leads.
	 *
	 * The send_notification field is always false: WhatConverts sends no email
	 * for leads made here.
	 *
	 * @param array<string, string> $values The result of sanitize().
	 * @return array<string, mixed>
	 */
	public static function to_lead_fields( array $values ): array {
		$additional = array( self::LABEL_NAME => $values[ self::FIELD_NAME ] ?? '' );

		if ( '' !== ( $values[ self::FIELD_MESSAGE ] ?? '' ) ) {
			$additional[ self::LABEL_MESSAGE ] = $values[ self::FIELD_MESSAGE ];
		}

		$phone      = $values[ self::FIELD_PHONE ] ?? '';
		$phone_e164 = $values['phone_e164'] ?? '';

		if ( '' !== $phone && '' === $phone_e164 ) {
			$additional[ self::LABEL_PHONE_AS_TYPED ] = $phone;
		}

		return array(
			'lead_type'         => 'web_form',
			'send_notification' => false,
			'email_address'     => $values[ self::FIELD_EMAIL ] ?? '',
			'phone_number'      => $phone_e164,
			'form_name'         => $values['form_name'] ?? self::DEFAULT_FORM_NAME,
			'lead_url'          => $values['page_url'] ?? '',
			'additional_fields' => $additional,
		);
	}

	/**
	 * Converts a phone number to E.164, or returns '' when that is not possible.
	 *
	 * Accepts spaces, dots, dashes and brackets, and 00 in place of the plus
	 * sign. A number without a country code (no leading + or 00) cannot be
	 * converted, because the country is unknown. The phone field on the form
	 * adds the country code itself, so this only happens without JavaScript.
	 *
	 * @param string $phone The number as typed.
	 * @return string For example +12025550143, or ''.
	 */
	public static function normalize_phone( string $phone ): string {
		$phone = trim( $phone );

		if ( '' === $phone ) {
			return '';
		}

		$phone = (string) preg_replace( '/[\s().\-\x{2010}-\x{2015}]/u', '', $phone );

		if ( str_starts_with( $phone, '00' ) ) {
			$phone = '+' . substr( $phone, 2 );
		}

		return 1 === preg_match( '/^\+[1-9]\d{6,14}$/', $phone ) ? $phone : '';
	}

	/**
	 * A single-line text value: no tags, no line breaks, no stray spaces.
	 *
	 * @param mixed $value Raw value. Anything but a string or number counts as empty.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Text that may have line breaks.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function multiline( mixed $value ): string {
		return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
	}

	/**
	 * The page the form was on. Only web addresses are kept.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function page_url( mixed $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$url = esc_url_raw( (string) $value, array( 'http', 'https' ) );

		return self::length( $url ) > self::MAX_PAGE_URL ? '' : $url;
	}

	/**
	 * Length in characters, not bytes.
	 *
	 * @param string $value Text.
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}

	/**
	 * Cuts text to at most $max characters.
	 *
	 * @param string $value Text.
	 * @param int    $max   Most characters to keep.
	 */
	private static function limit( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}
}
