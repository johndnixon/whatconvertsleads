<?php

/**
 * Tests for the "temporarily or permanently?" question on the Plugins screen.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use WHATCLEADS\Admin\DeactivationPrompt;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Admin\DeactivationPrompt
 */
final class DeactivationPromptTest extends TestCase
{

    private const BASENAME = 'whatconvertsleads/whatconvertsleads.php';

    private const ASSETS = 'https://example.test/wp-content/plugins/whatconvertsleads/assets/';

    private DeactivationPrompt $prompt;

    /**
     * What the current person may do.
     *
     * @var array<string, bool>
     */
    private array $can = array();

    /**
     * Calls that changed something, in order, as strings.
     *
     * @var array<int, string>
     */
    private array $log = array();

    /**
     * @var array<string, array{0: string, 1: array<int, string>, 2: string}>
     */
    private array $styles = array();

    /**
     * @var array<string, array{0: string, 1: array<int, string>, 2: string, 3: bool}>
     */
    private array $scripts = array();

    /**
     * Script printed before each script, by handle.
     *
     * @var array<string, string>
     */
    private array $inline = array();

    /**
     * @var array<string, mixed>
     */
    private array $transients = array();

    private bool $network_admin = false;

    private bool $plugin_active = true;

    /**
     * What delete_plugins() answers.
     *
     * @var mixed
     */
    private $delete_result = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->can           = array(
            'deactivate_plugin' => true,
            'delete_plugins'    => true,
        );
        $this->log           = array();
        $this->styles        = array();
        $this->scripts       = array();
        $this->inline        = array();
        $this->transients    = array();
        $this->network_admin = false;
        $this->plugin_active = true;
        $this->delete_result = true;

        Functions\stubEscapeFunctions();
        Functions\when('current_user_can')->alias(fn(string $cap, ...$args): bool => $this->can[$cap] ?? false);
        Functions\when('is_network_admin')->alias(fn(): bool => $this->network_admin);
        Functions\when('admin_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'));
        Functions\when('self_admin_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'));
        Functions\when('add_query_arg')->alias(
            static fn(array $args, string $url): string => $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args)
        );
        Functions\when('wp_create_nonce')->alias(static fn(string $action): string => 'nonce-for-' . $action);
        Functions\when('get_current_user_id')->justReturn(7);
        Functions\when('wp_enqueue_style')->alias(
            function (string $handle, string $src, array $deps = array(), $ver = ''): void {
                $this->styles[$handle] = array($src, $deps, (string) $ver);
            }
        );
        Functions\when('wp_enqueue_script')->alias(
            function (string $handle, string $src, array $deps = array(), $ver = '', $in_footer = false): void {
                $this->scripts[$handle] = array($src, $deps, (string) $ver, (bool) $in_footer);
            }
        );
        Functions\when('wp_add_inline_script')->alias(
            function (string $handle, string $code, string $position = 'after'): bool {
                $this->inline[$handle] = $position . ':' . $code;

                return true;
            }
        );
        Functions\when('check_admin_referer')->alias(
            function (string $action): int {
                $this->log[] = 'nonce:' . $action;

                return 1;
            }
        );
        Functions\when('wp_die')->alias(
            function ($message = '', $title = '', $args = array()): void {
                throw new \RuntimeException('wp_die:' . ($args['response'] ?? ''));
            }
        );
        Functions\when('is_plugin_active')->alias(fn(string $plugin): bool => $this->plugin_active);
        Functions\when('deactivate_plugins')->alias(
            function ($plugins): void {
                $this->log[] = 'deactivate:' . implode(',', (array) $plugins);
            }
        );
        Functions\when('delete_plugins')->alias(
            function (array $plugins) {
                $this->log[] = 'delete:' . implode(',', $plugins);

                return $this->delete_result;
            }
        );
        Functions\when('set_transient')->alias(
            function (string $name, $value): bool {
                $this->transients[$name] = $value;

                return true;
            }
        );

        $this->prompt = new DeactivationPrompt(self::BASENAME, self::ASSETS, '9.9.9');
    }

    // ---- hooks -------------------------------------------------------------------------

    public function test_register_hooks_the_screen_and_the_remove_action(): void
    {
        $hooks = array();
        Functions\when('add_action')->alias(
            function (string $hook, $callback) use (&$hooks): bool {
                $hooks[$hook] = $callback;

                return true;
            }
        );

        $this->prompt->register();

        $this->assertSame(array($this->prompt, 'enqueue'), $hooks['admin_enqueue_scripts']);
        $this->assertSame(array($this->prompt, 'handle_remove'), $hooks['admin_post_whatcleads_remove']);
        $this->assertCount(2, $hooks, 'Nothing is hooked for people who are not logged in.');
    }

    // ---- loading the prompt --------------------------------------------------------------

    public function test_it_loads_on_the_plugins_screen(): void
    {
        $this->prompt->enqueue('plugins.php');

        $this->assertSame(array(self::ASSETS . 'deactivate.js', array(), '9.9.9', true), $this->scripts[DeactivationPrompt::SCRIPT_HANDLE]);
        $this->assertSame(array(self::ASSETS . 'deactivate.css', array(), '9.9.9'), $this->styles[DeactivationPrompt::STYLE_HANDLE]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function other_screens(): array
    {
        return array(
            'dashboard'    => array('index.php'),
            'our settings' => array('settings_page_whatconvertsleads-settings'),
            'plugin add'   => array('plugin-install.php'),
            'empty'        => array(''),
        );
    }

    /**
     * @dataProvider other_screens
     */
    public function test_it_loads_nowhere_else(string $screen): void
    {
        $this->prompt->enqueue($screen);

        $this->assertSame(array(), $this->scripts);
        $this->assertSame(array(), $this->styles);
    }

    public function test_it_does_not_load_for_something_that_is_not_a_screen_name(): void
    {
        $this->prompt->enqueue(null);

        $this->assertSame(array(), $this->scripts);
    }

    public function test_it_does_not_load_in_the_network_admin(): void
    {
        $this->network_admin = true;

        $this->prompt->enqueue('plugins.php');

        $this->assertSame(array(), $this->scripts);
    }

    /**
     * @return array<string, array{0: array<string, bool>}>
     */
    public static function missing_permissions(): array
    {
        return array(
            'cannot deactivate' => array(array('deactivate_plugin' => false, 'delete_plugins' => true)),
            'cannot delete'     => array(array('deactivate_plugin' => true, 'delete_plugins' => false)),
            'neither'           => array(array()),
        );
    }

    /**
     * @dataProvider missing_permissions
     * @param array<string, bool> $can What the person may do.
     */
    public function test_it_does_not_load_for_people_who_cannot_do_both(array $can): void
    {
        $this->can = $can;

        $this->prompt->enqueue('plugins.php');

        $this->assertSame(array(), $this->scripts, 'Without both, the normal Deactivate link is left alone.');
    }

    public function test_the_script_is_told_which_row_is_ours_and_where_removal_goes(): void
    {
        $this->prompt->enqueue('plugins.php');

        $config = $this->config();

        $this->assertSame(self::BASENAME, $config['basename']);
        $this->assertSame(
            'https://example.test/wp-admin/admin-post.php?action=whatcleads_remove&_wpnonce=nonce-for-whatcleads_remove',
            $config['removeUrl']
        );
    }

    public function test_the_script_gets_the_words_it_shows(): void
    {
        $this->prompt->enqueue('plugins.php');

        $strings = $this->config()['strings'];

        $this->assertEqualsCanonicalizing(
            array('title', 'keepLabel', 'keepText', 'removeLabel', 'removeText', 'cancelLabel'),
            array_keys($strings),
            'These are exactly the keys assets/deactivate.js reads.'
        );
        foreach ($strings as $key => $text) {
            $this->assertNotSame('', trim($text), $key);
        }
        $this->assertStringContainsString('API token and secret', $strings['removeText']);
        $this->assertStringContainsString('API token and secret', $strings['keepText']);
    }

    public function test_the_settings_are_printed_before_the_script_and_cannot_close_the_script_tag(): void
    {
        $this->prompt->enqueue('plugins.php');

        $this->assertStringStartsWith('before:window.whatcleadsDeactivate = {', $this->inline[DeactivationPrompt::SCRIPT_HANDLE]);
        $this->assertStringNotContainsString('</', $this->inline[DeactivationPrompt::SCRIPT_HANDLE]);
        $this->assertStringNotContainsString('<', $this->inline[DeactivationPrompt::SCRIPT_HANDLE]);
    }

    public function test_a_hostile_plugin_name_cannot_break_out_of_the_script(): void
    {
        $prompt = new DeactivationPrompt('x</script><script>alert(1)</script>&amp;/y.php', self::ASSETS, '9.9.9');

        $prompt->enqueue('plugins.php');

        $code = $this->inline[DeactivationPrompt::SCRIPT_HANDLE];
        $this->assertStringNotContainsString('<', $code);
        $this->assertStringNotContainsString('&', $code);
        $this->assertSame('x</script><script>alert(1)</script>&amp;/y.php', $this->config()['basename'], 'Still the same value once read as JSON.');
    }

    /**
     * The settings object the script is given, read back from the printed code.
     *
     * @return array<string, mixed>
     */
    private function config(): array
    {
        $code = $this->inline[DeactivationPrompt::SCRIPT_HANDLE];
        $json = substr($code, strlen('before:window.whatcleadsDeactivate = '), -1);
        $data = json_decode($json, true);
        $this->assertIsArray($data, 'The printed settings are valid JSON.');

        return $data;
    }

    // ---- permanently ---------------------------------------------------------------------

    public function test_removing_checks_the_nonce_deactivates_then_deletes_and_goes_to_the_plugins_screen(): void
    {
        $url = $this->prompt->remove();

        $this->assertSame(
            array('nonce:whatcleads_remove', 'deactivate:' . self::BASENAME, 'delete:' . self::BASENAME),
            $this->log,
            'In this order: the nonce first, then deactivate, then delete.'
        );
        $this->assertSame('https://example.test/wp-admin/plugins.php?deleted=1', $url);
    }

    public function test_a_successful_deletion_is_recorded_for_the_plugins_screen_to_report(): void
    {
        $this->prompt->remove();

        $this->assertSame(array('plugins_delete_result_7' => true), $this->transients);
    }

    public function test_a_plugin_that_is_already_off_is_not_deactivated_again(): void
    {
        $this->plugin_active = false;

        $this->prompt->remove();

        $this->assertSame(array('nonce:whatcleads_remove', 'delete:' . self::BASENAME), $this->log);
    }

    public function test_when_the_files_cannot_be_deleted_here_wordpress_own_delete_screen_takes_over(): void
    {
        $this->delete_result = new \WP_Error('fs_unavailable', 'Could not access filesystem.');

        $url = $this->prompt->remove();

        $this->assertStringStartsWith('https://example.test/wp-admin/plugins.php?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(
            array(
                'action'   => 'delete-selected',
                'checked'  => array(self::BASENAME),
                '_wpnonce' => 'nonce-for-bulk-plugins',
            ),
            $query
        );
        $this->assertSame(array(), $this->transients, 'Nothing is reported as deleted.');
    }

    public function test_a_plain_false_from_delete_plugins_is_handled_the_same_way(): void
    {
        $this->delete_result = false;

        $this->assertStringContainsString('action=delete-selected', $this->prompt->remove());
    }

    /**
     * @dataProvider missing_permissions
     * @param array<string, bool> $can What the person may do.
     */
    public function test_nothing_is_changed_for_someone_who_may_not_do_both(array $can): void
    {
        $this->can = $can;

        try {
            $this->prompt->remove();
            $this->fail('Expected the request to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertSame('wp_die:403', $e->getMessage());
        }

        $this->assertSame(array('nonce:whatcleads_remove'), $this->log, 'Only the nonce was checked.');
    }

    public function test_a_bad_nonce_stops_everything(): void
    {
        Functions\when('check_admin_referer')->alias(
            static function (): void {
                throw new \RuntimeException('bad nonce');
            }
        );

        try {
            $this->prompt->remove();
            $this->fail('Expected the nonce check to stop the request.');
        } catch (\RuntimeException $e) {
            $this->assertSame('bad nonce', $e->getMessage());
        }

        $this->assertSame(array(), $this->log);
    }

    public function test_the_removal_address_goes_through_a_safe_redirect(): void
    {
        $redirected = null;
        Functions\when('wp_safe_redirect')->alias(
            static function (string $url) use (&$redirected): bool {
                $redirected = $url;
                throw new \RuntimeException('stop before exit');
            }
        );

        try {
            $this->prompt->handle_remove();
        } catch (\RuntimeException $e) {
            $this->assertSame('stop before exit', $e->getMessage());
        }

        $this->assertSame('https://example.test/wp-admin/plugins.php?deleted=1', $redirected);
    }
}
