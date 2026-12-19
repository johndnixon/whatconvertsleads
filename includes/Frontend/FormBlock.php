<?php
/**
 * The "WhatConverts Form" block.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * The same form as the shortcode, for the block editor.
 *
 * It is a "dynamic" block: the editor stores only the two settings (form name
 * and button text) and the page is made on the server every time it is viewed,
 * by the same FormRenderer the shortcode uses. So the block and the shortcode
 * always look and behave the same, and a change to the form's markup needs no
 * change to saved posts.
 *
 * The block's description (name, settings, editor script) lives in
 * src/form-block/block.json, which the build copies to build/form-block/.
 * Until the build has been run there is no block, and nothing breaks.
 */
final class FormBlock {

	public const NAME = 'whatconvertsleads/form';

	/**
	 * Makes the form's HTML.
	 *
	 * @var FormRenderer
	 */
	private FormRenderer $renderer;

	/**
	 * Folder that holds the built block.json, without a trailing slash.
	 *
	 * @var string
	 */
	private string $block_dir;

	/**
	 * Creates the form block.
	 *
	 * @param FormRenderer $renderer  Makes the form's HTML.
	 * @param string       $block_dir Folder with the built block.json.
	 */
	public function __construct( FormRenderer $renderer, string $block_dir ) {
		$this->renderer  = $renderer;
		$this->block_dir = rtrim( $block_dir, '/\\' );
	}

	/**
	 * Hooks the block into WordPress.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Registers the block, if its built description exists.
	 */
	public function register_block(): void {
		if ( ! is_readable( $this->block_dir . '/block.json' ) ) {
			return;
		}

		register_block_type(
			$this->block_dir,
			array( 'render_callback' => array( $this, 'render' ) )
		);
	}

	/**
	 * Makes the form for the block.
	 *
	 * @param mixed $attributes The block's settings as saved by the editor.
	 * @return string HTML.
	 */
	public function render( $attributes = array() ): string {
		$attributes = is_array( $attributes ) ? $attributes : array();

		return $this->renderer->render(
			array(
				'form_name'   => $attributes['formName'] ?? '',
				'button_text' => $attributes['buttonText'] ?? '',
			)
		);
	}
}
