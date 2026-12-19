<?php
/**
 * PHPUnit bootstrap.
 *
 * These are unit tests: they run without WordPress. The WordPress functions the
 * plugin calls are stubbed per test with Brain Monkey, and no test makes a real
 * HTTP request.
 *
 * @package WHATCLEADS
 */

declare( strict_types=1 );

$whatcleads_root = dirname( __DIR__ );

require_once $whatcleads_root . '/vendor/autoload.php';
require_once __DIR__ . '/stubs/WP_Error.php';
require_once __DIR__ . '/stubs/WP_REST.php';

// The plugin's files exit without ABSPATH, and read these constants.
define( 'ABSPATH', $whatcleads_root . '/' );
define( 'WHATCLEADS_VERSION', '0.0.0-test' );
define( 'WHATCLEADS_DIR', $whatcleads_root . '/' );
define( 'WHATCLEADS_API_BASE_URL', 'https://api.example.test/v1/' );
