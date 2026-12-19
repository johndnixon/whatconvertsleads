<?php
/**
 * The [whatconverts_form] shortcode.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the contact form into a post or page.
 *
 *   [whatconverts_form]
 *   [whatconverts_form form_name="Contact page" button_text="Get in touch"]
 *
 * form_name is what WhatConverts shows as the form's name, so leads from
 * different pages can be told apart. FormRenderer does the real work.
 */
final class Shortcode {

	public const TAG = 'whatconverts_form';

	/**
	 * Makes the form's HTML.
	 *
	 * @var FormRenderer
	 */
	private FormRenderer $renderer;

	/**
	 * Creates the shortcode.
	 *
	 * @param FormRenderer $renderer Makes the form's HTML.
	 */
	public function __construct( FormRenderer $renderer ) {
		$this->renderer = $renderer;
	}

	/**
	 * Hooks the shortcode into WordPress.
	 */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * Shortcode callback.
	 *
	 * @param array<string, string>|string $atts Attributes. An empty string when there are none.
	 * @return string HTML.
	 */
	public function render( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'form_name'   => '',
				'button_text' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		return $this->renderer->render( $atts );
	}
}
