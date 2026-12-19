<?php

/**
 * Tests that the plugin is put together and hooked up the way it should be.
 *
 * WordPress's hooks are made to run for real inside the test, so what the
 * plugin registers (routes, the shortcode, the clean-up on disconnect) is what
 * gets exercised, through the real parts. Only the database, cron, transients
 * and HTTP are faked.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit;

use Brain\Monkey\Functions;
use WHATCLEADS\Admin\ActivationRedirect;
use WHATCLEADS\Admin\DeactivationPrompt;
use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Frontend\FormBlock;
use WHATCLEADS\Plugin;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Store;

/**
 * @covers \WHATCLEADS\Plugin
 */
final class PluginTest extends TestCase
{

    private const URL = 'https://example.test/wp-content/plugins/whatconvertsleads/';

    private const BASENAME = 'whatconvertsleads/whatconvertsleads.php';

    /**
     * Callbacks added with add_action(), by hook name.
     *
     * @var array<string, array<int, callable>>
     */
    private array $listeners = array();

    /**
     * Routes registered: route => arguments.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $routes = array();

    /**
     * Shortcodes added: tag => callback.
     *
     * @var array<string, callable>
     */
    private array $shortcodes = array();

    /**
     * Scripts and styles registered: handle => array( url, version ).
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private array $registered = array();

    /**
     * @var array<string, mixed>
     */
    private array $transients = array();

    private bool $in_admin = false;

    private int $sweeps_scheduled = 0;

    private int $settings_registered = 0;

    /**
     * @var array<string, mixed>
     */
    private array $server_backup = array();

    /**
     * @var mixed
     */
    private $wpdb_backup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server_backup = $_SERVER;
        $this->wpdb_backup   = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb']     = (object) array('prefix' => 'wp_');

        // The table is already there, so the plugin does not try to build it.
        $this->options[Store::DB_VERSION_OPTION] = Store::DB_VERSION;

        Functions\stubEscapeFunctions();
        Functions\when('add_action')->alias(
            function (string $hook, $callback): bool {
                $this->listeners[$hook][] = $callback;

                return true;
            }
        );
        Functions\when('do_action')->alias(
            function (string $hook, ...$args): void {
                foreach ($this->listeners[$hook] ?? array() as $callback) {
                    $callback(...$args);
                }
            }
        );
        Functions\when('is_admin')->alias(fn(): bool => $this->in_admin);
        Functions\when('register_setting')->alias(
            function (): void {
                ++$this->settings_registered;
            }
        );
        Functions\when('register_rest_route')->alias(
            function (string $namespace, string $route, array $args): bool {
                $this->routes[$namespace . $route] = $args;

                return true;
            }
        );
        Functions\when('add_shortcode')->alias(
            function (string $tag, callable $callback): void {
                $this->shortcodes[$tag] = $callback;
            }
        );
        Functions\when('shortcode_atts')->alias(
            static fn(array $pairs, array $atts, string $shortcode = ''): array => array_merge($pairs, array_intersect_key($atts, $pairs))
        );
        Functions\when('wp_register_style')->alias(
            function (string $handle, string $url, array $deps = array(), $version = ''): bool {
                $this->registered['style:' . $handle] = array($url, (string) $version);

                return true;
            }
        );
        Functions\when('wp_register_script')->alias(
            function (string $handle, string $url, array $deps = array(), $version = ''): bool {
                $this->registered['script:' . $handle] = array($url, (string) $version);

                return true;
            }
        );
        Functions\when('wp_enqueue_style')->justReturn(null);
        Functions\when('wp_enqueue_script')->justReturn(null);
        Functions\when('rest_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-json/' . ltrim($path, '/'));
        Functions\when('admin_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'));
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('wp_next_scheduled')->justReturn(false);
        Functions\when('wp_schedule_event')->alias(
            function (): bool {
                ++$this->sweeps_scheduled;

                return true;
            }
        );
        Functions\when('wp_schedule_single_event')->justReturn(true);
        Functions\when('wp_unslash')->alias(static fn($value) => $value);
        Functions\when('sanitize_textarea_field')->alias(static fn($value): string => trim(strip_tags((string) $value)));
        Functions\when('esc_url_raw')->alias(
            static fn($url, $protocols = null): string => in_array(strtolower((string) parse_url((string) $url, PHP_URL_SCHEME)), (array) $protocols, true) ? (string) $url : ''
        );
        Functions\when('wp_salt')->justReturn('test-salt');
        Functions\when('get_transient')->alias(fn(string $name) => $this->transients[$name] ?? false);
        Functions\when('set_transient')->alias(
            function (string $name, $value): bool {
                $this->transients[$name] = $value;

                return true;
            }
        );
        Functions\when('delete_transient')->alias(
            function (string $name): bool {
                unset($this->transients[$name]);

                return true;
            }
        );
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server_backup;
        if (null === $this->wpdb_backup) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->wpdb_backup;
        }

        parent::tearDown();
    }

    private function start(bool $admin = false): void
    {
        $this->in_admin = $admin;

        (new Plugin('/path/to/plugin/', self::URL, '9.9.9', self::BASENAME))->register();
    }

    private function fire(string $hook): void
    {
        do_action($hook);
    }

    private function count_listeners(string $hook): int
    {
        return count($this->listeners[$hook] ?? array());
    }

    private function connect_in_demo_mode(): void
    {
        $this->assertTrue((new Settings())->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything')));
    }

    // ---- hooks ---------------------------------------------------------------------

    public function test_it_hooks_each_part_in(): void
    {
        $this->start();

        $this->assertSame(4, $this->count_listeners('init'), 'Settings, the retry queue, the form files and the form block.');
        $this->assertSame(3, $this->count_listeners('rest_api_init'), 'Settings, leads and the form route.');
        $this->assertSame(1, $this->count_listeners('whatcleads_send_submission'));
        $this->assertSame(1, $this->count_listeners('whatcleads_sweep_submissions'));
        $this->assertSame(1, $this->count_listeners('whatcleads_lead_created'), 'The leads cache is cleared when a lead is created.');
    }

    public function test_every_part_that_keeps_data_cleans_up_when_the_admin_disconnects(): void
    {
        $this->start();

        // The leads cache, the retry queue, the demo leads and the demo failure count.
        $this->assertSame(4, $this->count_listeners('whatcleads_disconnected'));
    }

    public function test_disconnecting_removes_the_demo_data(): void
    {
        $this->deleting_the_queue_is_allowed();
        $this->start();
        (new DemoLeads())->add(array('created_ts' => 1000, 'lead_type' => 'Web Form'));
        (new DemoFailures())->should_fail(2);
        $this->assertArrayHasKey(DemoLeads::OPTION, $this->options);
        $this->assertArrayHasKey(DemoFailures::OPTION, $this->options);

        $this->fire('whatcleads_disconnected');

        $this->assertArrayNotHasKey(DemoLeads::OPTION, $this->options);
        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options);
    }

    /**
     * Disconnecting also empties the retry queue, which needs the database and
     * cron. Those are faked here; the queue's own tests cover what it does.
     */
    private function deleting_the_queue_is_allowed(): void
    {
        $GLOBALS['wpdb'] = new class() {
            public string $prefix = 'wp_';

            public function query($sql)
            {
                return 0;
            }
        };
        Functions\when('wp_unschedule_hook')->justReturn(0);
        Functions\when('wp_clear_scheduled_hook')->justReturn(0);
    }

    public function test_the_menus_are_only_added_in_the_admin(): void
    {
        $this->start(false);
        $this->assertSame(0, $this->count_listeners('admin_menu'));
        $this->assertSame(0, $this->count_listeners('admin_enqueue_scripts'));
        $this->assertSame(0, $this->count_listeners('admin_post_whatcleads_remove'));

        $this->listeners = array();
        $this->start(true);
        $this->assertSame(1, $this->count_listeners('admin_menu'));
        $this->assertSame(2, $this->count_listeners('admin_enqueue_scripts'), 'The app, and the question on the Plugins screen.');
        $this->assertSame(1, $this->count_listeners('admin_post_whatcleads_remove'));
    }

    public function test_the_admin_page_is_given_the_plugin_folder_and_url(): void
    {
        $this->start(true);

        $page = $this->listeners['admin_menu'][0][0];
        foreach (array('dir' => '/path/to/plugin/', 'url' => self::URL) as $property => $expected) {
            $reader = new \ReflectionProperty($page, $property);
            $reader->setAccessible(true);
            $this->assertSame($expected, $reader->getValue($page), $property);
        }
    }

    public function test_the_block_is_given_the_built_block_folder(): void
    {
        $this->start();

        $block = $this->listener_of(FormBlock::class);
        $this->assertSame('/path/to/plugin/build/form-block', $this->read_property($block, 'block_dir'));
    }

    public function test_the_shortcode_and_the_block_share_one_renderer_so_their_ids_never_clash(): void
    {
        $this->start();
        $this->connect_in_demo_mode();

        $first  = ($this->shortcodes['whatconverts_form'])(array());
        $second = $this->listener_of(FormBlock::class)->render(array());
        $third  = ($this->shortcodes['whatconverts_form'])(array());

        $this->assertStringContainsString('id="whatcleads-form-1"', $first);
        $this->assertStringContainsString('id="whatcleads-form-2"', $second);
        $this->assertStringContainsString('id="whatcleads-form-3"', $third);
    }

    /**
     * The object of a class that hooked itself to "init" (the first argument of its callback).
     */
    private function listener_of(string $class): object
    {
        foreach ($this->listeners['init'] ?? array() as $callback) {
            if (is_array($callback) && $callback[0] instanceof $class) {
                return $callback[0];
            }
        }

        $this->fail("$class is not hooked to init.");
    }

    private function read_property(object $object, string $property)
    {
        $reader = new \ReflectionProperty($object, $property);
        $reader->setAccessible(true);

        return $reader->getValue($object);
    }

    public function test_the_deactivation_prompt_is_given_the_plugin_name_the_assets_and_the_version(): void
    {
        $this->start(true);

        $prompt = $this->listener_of_class(DeactivationPrompt::class, 'admin_enqueue_scripts');
        $this->assertSame(self::BASENAME, $this->read_property($prompt, 'basename'));
        $this->assertSame(self::URL . 'assets/', $this->read_property($prompt, 'assets_url'));
        $this->assertSame('9.9.9', $this->read_property($prompt, 'version'));
    }

    public function test_the_redirect_after_activation_is_only_set_up_in_the_admin(): void
    {
        $this->start(false);
        $this->assertSame(array(), $this->listeners['admin_init'] ?? array());

        $this->listeners = array();
        $this->start(true);
        $redirect = $this->listener_of_class(ActivationRedirect::class, 'admin_init');
        $this->assertInstanceOf(\WHATCLEADS\Settings::class, $this->read_property($redirect, 'settings'));
    }

    /**
     * The object of a class that hooked itself to a hook (the first part of its callback).
     */
    private function listener_of_class(string $class, string $hook): object
    {
        foreach ($this->listeners[$hook] ?? array() as $callback) {
            if (is_array($callback) && $callback[0] instanceof $class) {
                return $callback[0];
            }
        }

        $this->fail("$class is not hooked to $hook.");
    }

    // ---- what the hooks do ------------------------------------------------------------

    public function test_the_rest_routes_are_all_there_and_only_the_form_route_is_public(): void
    {
        $this->start();
        $this->fire('rest_api_init');

        $this->assertEqualsCanonicalizing(
            array(
                'whatconvertsleads/v1/settings',
                'whatconvertsleads/v1/connection-test',
                'whatconvertsleads/v1/leads',
                'whatconvertsleads/v1/submissions',
            ),
            array_keys($this->routes)
        );

        foreach ($this->routes as $route => $args) {
            // A route is one set of arguments, or a list of them (one per method).
            $endpoints = isset($args['permission_callback']) ? array($args) : array_filter($args, 'is_array');
            $this->assertNotEmpty($endpoints, $route);

            foreach ($endpoints as $endpoint) {
                $is_public = '__return_true' === ($endpoint['permission_callback'] ?? null);
                $this->assertSame('whatconvertsleads/v1/submissions' === $route, $is_public, $route);
            }
        }
    }

    public function test_the_form_files_are_registered_with_the_plugin_version(): void
    {
        $this->start();
        $this->fire('init');

        $this->assertSame(array(self::URL . 'assets/form.css', '9.9.9'), $this->registered['style:whatcleads-form']);
        $this->assertSame(array(self::URL . 'assets/form.js', '9.9.9'), $this->registered['script:whatcleads-form']);
    }

    public function test_the_setting_is_registered_and_the_daily_sweep_scheduled(): void
    {
        $this->start();
        $this->fire('init');

        $this->assertSame(1, $this->settings_registered);
        $this->assertSame(1, $this->sweeps_scheduled);
    }

    public function test_the_shortcode_is_added_and_shows_the_form_once_connected(): void
    {
        $this->start();
        $this->assertArrayHasKey('whatconverts_form', $this->shortcodes);

        $this->assertSame('', ($this->shortcodes['whatconverts_form'])(array()), 'Nothing is shown before credentials are saved.');

        $this->connect_in_demo_mode();
        $html = ($this->shortcodes['whatconverts_form'])(array('form_name' => 'Contact page'));

        $this->assertStringContainsString('<form class="whatcleads-form"', $html);
        $this->assertStringContainsString('value="Contact page"', $html);
        $this->assertStringContainsString(self::URL . 'assets/', str_replace('\\/', '/', $html), 'The script is told where its files are.');
    }

    // ---- the whole path ----------------------------------------------------------------

    public function test_a_form_submission_through_the_route_shows_up_in_the_leads_route(): void
    {
        $this->start();
        $this->fire('rest_api_init');
        $this->connect_in_demo_mode();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        $leads  = $this->routes['whatconvertsleads/v1/leads']['callback'];
        $submit = $this->routes['whatconvertsleads/v1/submissions']['callback'];

        $before = $leads(new \WP_REST_Request('GET', '/whatconvertsleads/v1/leads'));
        $this->assertIsArray($before);

        $request = new \WP_REST_Request('POST', '/whatconvertsleads/v1/submissions');
        $request->set_param('name', 'Ada Lovelace');
        $request->set_param('email', 'ada@example.com');
        $result = $submit($request);
        $this->assertTrue($result['success']);

        $after = $leads(new \WP_REST_Request('GET', '/whatconvertsleads/v1/leads'));
        $this->assertSame($before['total_leads'] + 1, $after['total_leads']);
        $this->assertSame(DemoLeads::FIRST_ID, $after['leads'][0]['lead_id']);
    }
}
