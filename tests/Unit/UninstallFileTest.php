<?php

/**
 * Tests uninstall.php itself, in a separate PHP process.
 *
 * WordPress runs uninstall.php on its own, without the main plugin file and
 * without this test suite's class loader. Running it in a clean process is the
 * only way to know its own class loading works, and that a plain visit to the
 * file does nothing.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class UninstallFileTest extends TestCase
{

    private string $runner = '';

    protected function tearDown(): void
    {
        if ('' !== $this->runner && is_file($this->runner)) {
            unlink($this->runner);
        }

        parent::tearDown();
    }

    /**
     * Runs uninstall.php in a fresh PHP process with a few WordPress functions
     * that write down what they are asked to do.
     *
     * @param bool $as_wordpress Whether WP_UNINSTALL_PLUGIN is defined, as it is when WordPress runs the file.
     * @return array{0: int, 1: string} Exit code and output.
     */
    private function run_uninstall(bool $as_wordpress): array
    {
        $uninstall = dirname(__DIR__, 2) . '/uninstall.php';
        $this->assertFileExists($uninstall);

        $define = $as_wordpress ? "define( 'WP_UNINSTALL_PLUGIN', 'whatconvertsleads/whatconvertsleads.php' );" : '';

        $code = <<<PHP
<?php
define( 'ABSPATH', '/tmp/not-wordpress/' );
$define
\$log = array();
function is_multisite() { return false; }
function wp_unschedule_hook( \$hook ) { \$GLOBALS['log'][] = 'unschedule:' . \$hook; return 0; }
function get_option( \$name, \$default = false ) { return \$default; }
function delete_option( \$name ) { \$GLOBALS['log'][] = 'delete_option:' . \$name; return true; }
function delete_transient( \$name ) { \$GLOBALS['log'][] = 'delete_transient:' . \$name; return true; }
\$GLOBALS['wpdb'] = new class() {
	public \$prefix = 'wp_';
	public \$options = 'wp_options';
	public function query( \$sql ) { \$GLOBALS['log'][] = 'query:' . \$sql; return 0; }
	public function prepare( \$sql, ...\$args ) { return vsprintf( str_replace( '%s', "'%s'", \$sql ), \$args ); }
	public function esc_like( \$text ) { return addcslashes( \$text, '_%\\\\' ); }
};
include '$uninstall';
echo json_encode( \$GLOBALS['log'] );
PHP;

        $this->runner = sys_get_temp_dir() . '/whatcleads-uninstall-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($this->runner, $code);

        $output = array();
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->runner) . ' 2>&1', $output, $status);

        return array($status, implode("\n", $output));
    }

    public function test_a_visit_to_the_file_does_nothing(): void
    {
        list($status, $output) = $this->run_uninstall(false);

        $this->assertSame(0, $status);
        $this->assertSame('', $output, 'Nothing ran and nothing was printed.');
    }

    public function test_when_wordpress_runs_it_everything_is_removed_with_only_its_own_class_loading(): void
    {
        list($status, $output) = $this->run_uninstall(true);

        $this->assertSame(0, $status, $output);

        $log = json_decode($output, true);
        $this->assertIsArray($log, "Expected the log as JSON, got: $output");

        $this->assertContains('delete_option:whatcleads_settings', $log);
        $this->assertContains('delete_option:whatcleads_db_version', $log);
        $this->assertContains('delete_option:whatcleads_demo_leads', $log);
        $this->assertContains('delete_option:whatcleads_demo_failures', $log);
        $this->assertContains('delete_option:whatcleads_cache_keys', $log);
        $this->assertContains('unschedule:whatcleads_send_submission', $log);
        $this->assertContains('unschedule:whatcleads_sweep_submissions', $log);
        $this->assertContains('query:DROP TABLE IF EXISTS wp_whatcleads_submissions', $log);
        $this->assertCount(4, array_filter($log, static fn(string $line): bool => str_starts_with($line, 'query:DELETE FROM wp_options')));
    }
}