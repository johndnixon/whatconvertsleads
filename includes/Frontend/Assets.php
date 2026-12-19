<?php
/**
 * Registers the form's script and stylesheet.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Only registers the files. FormRenderer asks for them (wp_enqueue_*) when it
 * actually shows a form, so a page without a form loads nothing extra.
 *
 * The script is deferred and goes in the footer. The phone number library in
 * assets/vendor/ is not registered here at all: form.js loads it, and only
 * when a visitor touches the phone field.
 */
final class Assets {

	/**
	 * Folder holding the front-end files, as a URL with a trailing slash.
	 *
	 * @var string
	 */
	private string $assets_url;

	/**
	 * Used to refresh browser caches when the plugin is updated.
	 *
	 * @var string
	 */
	private string $version;

	/**
	 * Creates the asset loader.
	 *
	 * @param string $assets_url Folder URL of the front-end files.
	 * @param string $version    Plugin version.
	 */
	public function __construct( string $assets_url, string $version ) {
		$this->assets_url = trailingslashit( $assets_url );
		$this->version    = $version;
	}

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_assets' ) );
	}

	/**
	 * Registers (does not load) the stylesheet and the script.
	 */
	public function register_assets(): void {
		wp_register_style(
			FormRenderer::STYLE_HANDLE,
			$this->assets_url . 'form.css',
			array(),
			$this->version
		);

		wp_register_script(
			FormRenderer::SCRIPT_HANDLE,
			$this->assets_url . 'form.js',
			array(),
			$this->version,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}
}
