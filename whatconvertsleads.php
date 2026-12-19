<?php
/**
 * Plugin Name:       WhatConverts Lead Connector
 * Description:       Connect your site to WhatConverts: view recent leads and send form submissions as new leads.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       whatconvertsleads
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'WHATCLEADS_VERSION', '0.1.0' );
define( 'WHATCLEADS_FILE', __FILE__ );
define( 'WHATCLEADS_DIR', plugin_dir_path( __FILE__ ) );
define( 'WHATCLEADS_URL', plugin_dir_url( __FILE__ ) );

// Base URL of the WhatConverts API v1. Can be overridden in wp-config.php.
// Demo mode (see WHATCLEADS\Settings::DEMO_TOKEN) never uses it.
if ( ! defined( 'WHATCLEADS_API_BASE_URL' ) ) {
	define( 'WHATCLEADS_API_BASE_URL', 'https://app.whatconverts.com/api/v1/' );
}

// Maps WHATCLEADS\Admin\Settings to includes/Admin/Settings.php.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WHATCLEADS\\';

		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $prefix ) );
		$path     = WHATCLEADS_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

// Deactivating removes the plugin's scheduled tasks. Settings and queued
// submissions are kept; uninstall.php removes everything.
register_deactivation_hook( __FILE__, 'WHATCLEADS\Submissions\Queue::unschedule_all' );

// Activating opens the Settings screen, unless the API token is already saved.
register_activation_hook( __FILE__, 'WHATCLEADS\Admin\ActivationRedirect::flag' );

add_action(
	'plugins_loaded',
	static function (): void {
		( new WHATCLEADS\Plugin() )->register();
	}
);
