<?php
/**
 * Builds the HTML of the contact form.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Frontend;

use WHATCLEADS\Admin\Page;
use WHATCLEADS\Rest\SettingsController;
use WHATCLEADS\Rest\SubmissionController;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Fields;

defined( 'ABSPATH' ) || exit;

/**
 * The one place the form's markup is made. The shortcode and the block both
 * call render(), so they always look and behave the same.
 *
 * The form is plain HTML. A script (assets/form.js, loaded only on pages that
 * have a form) sends it to the REST route and shows the answer. Without
 * JavaScript the form cannot be sent, and a message says so.
 *
 * Fixed fields: name and email (required), phone and message (optional). There
 * is also a hidden "honeypot" field that people never see and bots tend to
 * fill in (see Handler).
 *
 * Nothing from WhatConverts, and no secret, is ever put in the page. The page
 * holds the address of the REST route and some wording, nothing else.
 *
 * Until credentials are saved the form cannot work, so visitors see nothing at
 * all, and people who can manage the plugin see a short notice instead.
 */
final class FormRenderer {

	public const STYLE_HANDLE  = 'whatcleads-form';
	public const SCRIPT_HANDLE = 'whatcleads-form';

	private const MAX_BUTTON_TEXT = 40;

	/**
	 * Saved credentials and settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Folder (with a trailing slash) the front-end files are served from, as a URL.
	 *
	 * @var string
	 */
	private string $assets_url;

	/**
	 * How many forms were made so far on this page, so each gets its own ids.
	 *
	 * @var int
	 */
	private int $count = 0;

	/**
	 * Creates the form renderer.
	 *
	 * @param Settings $settings   Saved credentials and settings.
	 * @param string   $assets_url Folder URL of the front-end files.
	 */
	public function __construct( Settings $settings, string $assets_url ) {
		$this->settings   = $settings;
		$this->assets_url = trailingslashit( $assets_url );
	}

	/**
	 * Makes the form.
	 *
	 * @param array<string, mixed>|string $atts form_name: what WhatConverts shows as the form's name.
	 *                                          button_text: the submit button's label.
	 * @return string HTML, already escaped. Empty when the visitor should see nothing.
	 */
	public function render( $atts = array() ): string {
		if ( ! $this->settings->has_credentials() ) {
			return $this->setup_notice();
		}

		$atts = $this->clean_atts( $atts );

		wp_enqueue_style( self::STYLE_HANDLE );
		wp_enqueue_script( self::SCRIPT_HANDLE );

		++$this->count;
		$id = 'whatcleads-form-' . $this->count;

		$html  = '<div class="whatcleads-form-wrap" data-whatcleads-config="' . esc_attr( $this->config() ) . '">';
		$html .= '<form class="whatcleads-form" method="post" id="' . esc_attr( $id ) . '">';
		$html .= '<p class="whatcleads-note">' . esc_html__( 'Fields marked * are required.', 'whatconvertsleads' ) . '</p>';
		$html .= $this->field( $id, Fields::FIELD_NAME, 'text', __( 'Name', 'whatconvertsleads' ), Fields::MAX_NAME, true, 'name' );
		$html .= $this->field( $id, Fields::FIELD_EMAIL, 'email', __( 'Email', 'whatconvertsleads' ), Fields::MAX_EMAIL, true, 'email' );
		$html .= $this->field( $id, Fields::FIELD_PHONE, 'tel', __( 'Phone', 'whatconvertsleads' ), Fields::MAX_PHONE, false, 'tel' );
		$html .= $this->field( $id, Fields::FIELD_MESSAGE, 'textarea', __( 'Message', 'whatconvertsleads' ), Fields::MAX_MESSAGE, false, 'off' );
		$html .= $this->honeypot( $id );
		$html .= '<input type="hidden" name="' . esc_attr( Fields::FIELD_FORM_NAME ) . '" value="' . esc_attr( $atts['form_name'] ) . '">';
		$html .= '<div class="whatcleads-status" role="status" aria-live="polite" tabindex="-1"></div>';
		$html .= '<button type="submit" class="whatcleads-submit wp-element-button">' . esc_html( $atts['button_text'] ) . '</button>';
		$html .= '<noscript><p class="whatcleads-noscript">' . esc_html__( 'Please turn on JavaScript to send this form.', 'whatconvertsleads' ) . '</p></noscript>';
		$html .= '</form></div>';

		return $html;
	}

	/**
	 * Cleans what the shortcode or block gave us. Anything missing or unusable
	 * gets the default.
	 *
	 * @param mixed $atts As received. A shortcode with no attributes gives an empty string.
	 * @return array{form_name: string, button_text: string}
	 */
	private function clean_atts( $atts ): array {
		$atts = is_array( $atts ) ? $atts : array();

		$form_name   = $this->short_text( $atts['form_name'] ?? '', Fields::MAX_FORM_NAME );
		$button_text = $this->short_text( $atts['button_text'] ?? '', self::MAX_BUTTON_TEXT );

		return array(
			'form_name'   => '' !== $form_name ? $form_name : Fields::DEFAULT_FORM_NAME,
			'button_text' => '' !== $button_text ? $button_text : __( 'Send', 'whatconvertsleads' ),
		);
	}

	/**
	 * Plain text cut to a length.
	 *
	 * @param mixed $value As received.
	 * @param int   $max   Most characters to keep.
	 */
	private function short_text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$text = trim( sanitize_text_field( (string) $value ) );

		return mb_substr( $text, 0, $max );
	}

	/**
	 * What the front-end script needs, as JSON for a data attribute.
	 */
	private function config(): string {
		return (string) wp_json_encode(
			array(
				'endpoint'  => rest_url( SettingsController::REST_NAMESPACE . SubmissionController::ROUTE ),
				'assetsUrl' => $this->assets_url,
				'strings'   => array(
					'sending'      => __( 'Sending…', 'whatconvertsleads' ),
					'networkError' => __( 'Sorry, your message could not be sent. Please check your connection and try again.', 'whatconvertsleads' ),
					'fixFields'    => __( 'Please correct the marked fields.', 'whatconvertsleads' ),
					'invalidPhone' => __( 'Please enter a valid phone number.', 'whatconvertsleads' ),
				),
			)
		);
	}

	/**
	 * One labelled field with a place for its error message.
	 *
	 * @param string $id           Id of the form, used to make unique ids.
	 * @param string $name         Field name.
	 * @param string $type         Input type, or "textarea".
	 * @param string $label        Visible label.
	 * @param int    $max          Longest value.
	 * @param bool   $required     Whether the visitor must fill it in.
	 * @param string $autocomplete Autocomplete hint for browsers.
	 */
	private function field( string $id, string $name, string $type, string $label, int $max, bool $required, string $autocomplete ): string {
		$field_id = $id . '-' . $name;
		$error_id = $field_id . '-error';

		$common = ' id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" maxlength="' . (int) $max . '"'
			. ' autocomplete="' . esc_attr( $autocomplete ) . '" aria-describedby="' . esc_attr( $error_id ) . '"'
			. ( $required ? ' required aria-required="true"' : '' );

		$control = 'textarea' === $type
			? '<textarea' . $common . ' rows="5"></textarea>'
			: '<input type="' . esc_attr( $type ) . '"' . $common . '>';

		return '<div class="whatcleads-field whatcleads-field-' . esc_attr( $name ) . '">'
			. '<label for="' . esc_attr( $field_id ) . '">' . esc_html( $label )
			. ( $required ? ' <span class="whatcleads-required" aria-hidden="true">*</span>' : '' )
			. '</label>'
			. $control
			. '<span class="whatcleads-error" id="' . esc_attr( $error_id ) . '" hidden></span>'
			. '</div>';
	}

	/**
	 * The trap for bots. Hidden from sight and from screen readers, kept out of
	 * the tab order, and asked not to be auto-filled. The hiding is done inline
	 * so it still works if the stylesheet fails to load.
	 *
	 * @param string $id Id of the form.
	 */
	private function honeypot( string $id ): string {
		$field_id = $id . '-' . Fields::HONEYPOT_FIELD;

		return '<div class="whatcleads-extra" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">'
			. '<label for="' . esc_attr( $field_id ) . '">' . esc_html__( 'Leave this field empty', 'whatconvertsleads' ) . '</label>'
			. '<input type="text" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( Fields::HONEYPOT_FIELD ) . '" value="" tabindex="-1" autocomplete="off">'
			. '</div>';
	}

	/**
	 * What to show while the plugin has no credentials. Visitors get nothing.
	 * People who can manage the plugin get a note that links to the settings.
	 */
	private function setup_notice(): string {
		if ( ! current_user_can( Settings::CAPABILITY ) ) {
			return '';
		}

		$url = admin_url( 'options-general.php?page=' . Page::SETTINGS_SLUG );

		return '<p class="whatcleads-notice">'
			. esc_html__( 'The WhatConverts form is not shown to visitors yet, because no API credentials are saved.', 'whatconvertsleads' )
			. ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Add them in the plugin settings.', 'whatconvertsleads' ) . '</a>'
			. '</p>';
	}
}
