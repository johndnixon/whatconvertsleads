<?php

/**
 * Checks the main plugin file hooks the right things in.
 *
 * The main file cannot be run in a test (it starts the plugin), so this reads
 * its text. It looks for the few lines that matter, not for exact spacing.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * @coversNothing
 */
final class MainFileTest extends TestCase
{

    private function source(): string
    {
        $file = dirname(__DIR__, 2) . '/whatconvertsleads.php';
        $this->assertFileExists($file);

        return (string) file_get_contents($file);
    }

    public function test_the_plugin_is_started_when_plugins_are_loaded(): void
    {
        $this->assertMatchesRegularExpression(
            '/add_action\(\s*[\'"]plugins_loaded[\'"].*?\(\s*new\s+\\\\?WHATCLEADS\\\\Plugin\(\s*\)\s*\)\s*->\s*register\(\s*\)\s*;/s',
            $this->source()
        );
    }

    public function test_deactivating_removes_the_cron_events(): void
    {
        $this->assertMatchesRegularExpression(
            '/register_deactivation_hook\(\s*__FILE__\s*,\s*[\'"]WHATCLEADS\\\\{1,2}Submissions\\\\{1,2}Queue::unschedule_all[\'"]\s*,?\s*\)\s*;/',
            $this->source(),
            'whatconvertsleads.php should contain: register_deactivation_hook( __FILE__, \'WHATCLEADS\\Submissions\\Queue::unschedule_all\' );'
        );
    }

    public function test_activating_opens_the_settings_screen(): void
    {
        $this->assertMatchesRegularExpression(
            '/register_activation_hook\(\s*__FILE__\s*,\s*[\'"]WHATCLEADS\\\\{1,2}Admin\\\\{1,2}ActivationRedirect::flag[\'"]\s*,?\s*\)\s*;/',
            $this->source(),
            'whatconvertsleads.php should contain: register_activation_hook( __FILE__, \'WHATCLEADS\\Admin\\ActivationRedirect::flag\' );'
        );
    }

    public function test_what_the_activation_hook_names_can_be_called_without_the_rest_of_the_plugin(): void
    {
        $callable = 'WHATCLEADS\Admin\ActivationRedirect::flag';
        $this->assertTrue(is_callable($callable));

        $set = array();
        Functions\when('set_transient')->alias(
            static function (string $name) use (&$set): bool {
                $set[] = $name;

                return true;
            }
        );

        $callable(false);

        $this->assertSame(array('whatcleads_activated'), $set);
    }

    public function test_what_the_deactivation_hook_names_can_be_called_without_the_rest_of_the_plugin(): void
    {
        $callable = 'WHATCLEADS\Submissions\Queue::unschedule_all';
        $this->assertTrue(is_callable($callable));

        $unscheduled = array();
        Functions\when('wp_unschedule_hook')->alias(
            static function (string $hook) use (&$unscheduled): int {
                $unscheduled[] = $hook;

                return 0;
            }
        );

        $callable();

        $this->assertEqualsCanonicalizing(array('whatcleads_send_submission', 'whatcleads_sweep_submissions'), $unscheduled);
    }

    public function test_the_main_file_hooks_nothing_else_in(): void
    {
        // Everything else is set up by Plugin::register(), where it is tested.
        $this->assertSame(1, substr_count($this->source(), 'add_action('));
        $this->assertSame(0, substr_count($this->source(), 'add_filter('));
    }
}
