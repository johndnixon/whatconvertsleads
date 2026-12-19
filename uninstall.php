<?php
/**
 * Runs when the plugin is deleted from WordPress.
 *
 * Removes everything the plugin stored (see includes/Uninstaller.php).
 * WordPress loads this file on its own, without the main plugin file, so it
 * sets up class loading itself.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

// Only WordPress, deleting the plugin, may run this. A visit to the file's
// address does nothing.
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The same mapping as the main plugin file: WHATCLEADS\Foo\Bar is includes/Foo/Bar.php.
spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'WHATCLEADS\\';

		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}

		$path = __DIR__ . '/includes/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

WHATCLEADS\Uninstaller::run();
