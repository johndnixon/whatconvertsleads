<?php
/**
 * The plugin's admin screens: the menu items and the pages the React app mounts in.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

namespace WHATCLEADS\Admin;

use WHATCLEADS\Rest\SettingsController;
use WHATCLEADS\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds two admin screens and loads the React app on those screens only:
 *
 *   Leads     A top-level "WhatConverts" menu item, with two links under it:
 *             Leads and Settings.
 *   Settings  A "WhatConverts" page under the Settings menu. The Settings link
 *             under the top-level item is a link to this page, not a second
 *             copy of it.
 *
 * PHP's job here is small: check who is allowed in, print an empty container
 * that names the screen, and load the built scripts. Everything the person sees
 * and does inside it is the React app, which talks to the REST routes in
 * SettingsController and LeadsController.
 *
 * The app's files come from `npm run build` (@wordpress/scripts):
 *
 *   build/index.js          The app.
 *   build/index.asset.php   Its WordPress script dependencies and version.
 *   build/style-index.css   Its styles.
 *
 * Until that build exists the pages say so, instead of showing a blank screen.
 */
final class Page {

	public const LEADS_SLUG = 'whatconvertsleads';

	public const SETTINGS_SLUG = 'whatconvertsleads-settings';

	public const SCRIPT_HANDLE = 'whatconvertsleads-admin';

	public const ROOT_ID = 'whatcleads-app';

	/**
	 * Plugin folder path, with a trailing slash.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Plugin folder URL, with a trailing slash.
	 *
	 * @var string
	 */
	private string $url;

	/**
	 * The screens' hook suffixes, which WordPress gives back when a menu item is
	 * added, keyed by view name. A screen the person may not see is left out.
	 *
	 * @var array<string, string>
	 */
	private array $hook_suffixes = array();

	/**
	 * Creates the admin pages.
	 *
	 * @param string $dir Plugin folder, with a trailing slash.
	 * @param string $url Plugin folder URL, with a trailing slash.
	 */
	public function __construct( string $dir = WHATCLEADS_DIR, string $url = WHATCLEADS_URL ) {
		$this->dir = $dir;
		$this->url = $url;
	}

	/**
	 * Hooks into WordPress. Call this only in the admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Adds the top-level Leads item, the page under Settings, and the two links
	 * under the top-level item.
	 */
	public function add_menu(): void {
		$leads = add_menu_page(
			__( 'WhatConverts Leads', 'whatconvertsleads' ),
			__( 'WhatConverts', 'whatconvertsleads' ),
			Settings::CAPABILITY,
			self::LEADS_SLUG,
			array( $this, 'render_leads' ),
			'dashicons-feedback',
			58
		);

		if ( $leads ) {
			// Once a menu item has links under it, WordPress lists the item itself
			// first and names it after the item ("WhatConverts"). Adding a link with
			// the item's own slug gives that first entry its own name.
			add_submenu_page(
				self::LEADS_SLUG,
				__( 'WhatConverts Leads', 'whatconvertsleads' ),
				__( 'Leads', 'whatconvertsleads' ),
				Settings::CAPABILITY,
				self::LEADS_SLUG
			);
		}

		$settings = add_options_page(
			__( 'WhatConverts Lead Connector', 'whatconvertsleads' ),
			__( 'WhatConverts', 'whatconvertsleads' ),
			Settings::CAPABILITY,
			self::SETTINGS_SLUG,
			array( $this, 'render_settings' )
		);

		if ( $leads && $settings ) {
			// A slug that is a file name and query makes WordPress print a plain link
			// to it. The page itself stays where it is, under Settings.
			add_submenu_page(
				self::LEADS_SLUG,
				__( 'WhatConverts Lead Connector', 'whatconvertsleads' ),
				__( 'Settings', 'whatconvertsleads' ),
				Settings::CAPABILITY,
				self::settings_menu_slug()
			);
		}

		// WordPress returns false for a page the current user may not see.
		$this->hook_suffixes = array_filter(
			array(
				'leads'    => (string) $leads,
				'settings' => (string) $settings,
			),
			static fn( string $suffix ): bool => '' !== $suffix
		);
	}

	/**
	 * The menu slug of the Settings link under the top-level item: the page's
	 * address inside wp-admin.
	 */
	public static function settings_menu_slug(): string {
		return 'options-general.php?page=' . self::SETTINGS_SLUG;
	}

	/**
	 * Loads the app, but only on this plugin's own screens.
	 *
	 * @param string $hook_suffix The screen WordPress is loading.
	 */
	public function enqueue_assets( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, $this->hook_suffixes, true ) ) {
			return;
		}

		$asset = $this->read_asset_file();

		if ( null === $asset ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$this->url . 'build/index.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( self::SCRIPT_HANDLE, 'whatconvertsleads', $this->dir . 'languages' );

		// The app's components come from WordPress; this is their stylesheet.
		wp_enqueue_style( 'wp-components' );

		if ( is_readable( $this->dir . 'build/style-index.css' ) ) {
			wp_enqueue_style(
				self::SCRIPT_HANDLE,
				$this->url . 'build/style-index.css',
				array( 'wp-components' ),
				$asset['version']
			);
		}
	}

	/**
	 * Prints the Leads screen.
	 */
	public function render_leads(): void {
		$this->render_view( 'leads' );
	}

	/**
	 * Prints the Settings screen.
	 */
	public function render_settings(): void {
		$this->render_view( 'settings' );
	}

	/**
	 * Prints a screen: the container the app mounts into, or a notice if the app is not built.
	 *
	 * @param string $view Which screen the app should show: "leads" or "settings".
	 */
	private function render_view( string $view ): void {
		if ( ! current_user_can( Settings::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'whatconvertsleads' ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap">';

		if ( null === $this->read_asset_file() ) {
			printf(
				'<h1>%1$s</h1><div class="notice notice-error"><p>%2$s</p></div>',
				esc_html__( 'WhatConverts Lead Connector', 'whatconvertsleads' ),
				esc_html__( 'This screen has not been built yet. Run "npm install" and then "npm run build" in the plugin folder.', 'whatconvertsleads' )
			);
		} else {
			// The settings address lets the Leads screen link to Settings when nothing is connected.
			printf(
				'<div id="%1$s" data-view="%2$s" data-rest-namespace="%3$s" data-settings-url="%4$s"></div>',
				esc_attr( self::ROOT_ID ),
				esc_attr( $view ),
				esc_attr( SettingsController::REST_NAMESPACE ),
				esc_url( admin_url( self::settings_menu_slug() ) )
			);
			echo '<noscript><div class="notice notice-error"><p>' . esc_html__( 'This screen needs JavaScript.', 'whatconvertsleads' ) . '</p></div></noscript>';
		}

		echo '</div>';
	}

	/**
	 * Reads build/index.asset.php, or null if the app has not been built.
	 *
	 * @return array{dependencies: array<int, string>, version: string}|null
	 */
	private function read_asset_file(): ?array {
		$file = $this->dir . 'build/index.asset.php';

		if ( ! is_readable( $file ) || ! is_readable( $this->dir . 'build/index.js' ) ) {
			return null;
		}

		$asset = include $file;

		if ( ! is_array( $asset ) ) {
			return null;
		}

		return array(
			'dependencies' => isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_map( 'strval', $asset['dependencies'] ) ) : array(),
			'version'      => isset( $asset['version'] ) ? (string) $asset['version'] : WHATCLEADS_VERSION,
		);
	}
}
