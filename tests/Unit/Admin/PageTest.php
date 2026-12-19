<?php

/**
 * Tests for the admin page: the Settings page, the asset loading and the output.
 *
 * Uses a temporary folder as a stand-in for the plugin folder, so the tests do
 * not depend on the React app having been built.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Admin;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Admin\Page;
use WHATCLEADS\Tests\Unit\TestCase;

final class PageTest extends TestCase
{

    private const URL         = 'https://example.test/wp-content/plugins/whatconvertsleads/';
    private const HOOK_SUFFIX = 'settings_page_whatconvertsleads-settings';
    private const LEADS_HOOK  = 'toplevel_page_whatconvertsleads';

    /**
     * Scratch folders made by a test, removed in tearDown().
     *
     * @var string[]
     */
    private array $scratch = array();

    /**
     * Every add_submenu_page() call: parent, page title, menu title, capability, slug, callback.
     *
     * @var array<int, array<int, mixed>>
     */
    private array $submenus = array();

    protected function setUp(): void
    {
        parent::setUp();

        Functions\stubEscapeFunctions();
        Functions\when('add_submenu_page')->alias(
            function (...$args) {
                $this->submenus[] = $args;

                return 'submenu_hook';
            }
        );
        Functions\when('admin_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-admin/' . $path);
    }

    protected function tearDown(): void
    {
        foreach ($this->scratch as $dir) {
            foreach ((array) glob($dir . '/build/*') as $file) {
                unlink($file);
            }
            if (is_dir($dir . '/build')) {
                rmdir($dir . '/build');
            }
            rmdir($dir);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Hooks and menu
    // ---------------------------------------------------------------------

    public function test_register_hooks_the_menu_and_the_assets(): void
    {
        $page = $this->page(true);

        Actions\expectAdded('admin_menu')->once()->with(array($page, 'add_menu'));
        Actions\expectAdded('admin_enqueue_scripts')->once()->with(array($page, 'enqueue_assets'));

        $page->register();
    }

    public function test_leads_is_a_top_level_item_for_administrators_only(): void
    {
        Functions\expect('add_menu_page')
            ->once()
            ->with(
                'WhatConverts Leads',
                'WhatConverts',
                'manage_options',
                'whatconvertsleads',
                \Mockery::type('array'),
                'dashicons-feedback',
                58
            )
            ->andReturn(self::LEADS_HOOK);
        Functions\when('add_options_page')->justReturn(self::HOOK_SUFFIX);

        $this->page(true)->add_menu();
    }

    public function test_settings_is_added_under_the_settings_menu_for_administrators_only(): void
    {
        Functions\when('add_menu_page')->justReturn(self::LEADS_HOOK);
        Functions\expect('add_options_page')
            ->once()
            ->with(
                'WhatConverts Lead Connector',
                'WhatConverts',
                'manage_options',
                'whatconvertsleads-settings',
                \Mockery::type('array')
            )
            ->andReturn(self::HOOK_SUFFIX);

        $this->page(true)->add_menu();
    }

    public function test_the_top_level_item_has_a_leads_link_and_a_settings_link_under_it(): void
    {
        Functions\when('add_menu_page')->justReturn(self::LEADS_HOOK);
        Functions\when('add_options_page')->justReturn(self::HOOK_SUFFIX);

        $this->page(true)->add_menu();

        $this->assertSame(
            array(
                array('whatconvertsleads', 'WhatConverts Leads', 'Leads', 'manage_options', 'whatconvertsleads'),
                array('whatconvertsleads', 'WhatConverts Lead Connector', 'Settings', 'manage_options', 'options-general.php?page=whatconvertsleads-settings'),
            ),
            $this->submenus,
            'Leads first (the top-level slug itself), then the link to the Settings page.'
        );
    }

    public function test_the_leads_link_has_no_callback_of_its_own_so_the_screen_is_printed_once(): void
    {
        Functions\when('add_menu_page')->justReturn(self::LEADS_HOOK);
        Functions\when('add_options_page')->justReturn(self::HOOK_SUFFIX);

        $this->page(true)->add_menu();

        foreach ($this->submenus as $call) {
            $this->assertCount(5, $call, 'Only five arguments: no callback.');
        }
    }

    public function test_the_settings_link_points_at_the_page_that_lives_under_the_settings_menu(): void
    {
        $this->assertSame('options-general.php?page=whatconvertsleads-settings', Page::settings_menu_slug());
        $this->assertSame('whatconvertsleads-settings', Page::SETTINGS_SLUG);
    }

    public function test_no_links_are_added_when_the_user_may_not_see_the_menu(): void
    {
        Functions\when('add_menu_page')->justReturn(false);
        Functions\when('add_options_page')->justReturn(false);

        $this->page(true)->add_menu();

        $this->assertSame(array(), $this->submenus);
    }

    public function test_the_settings_link_is_left_out_when_the_settings_page_was_not_added(): void
    {
        Functions\when('add_menu_page')->justReturn(self::LEADS_HOOK);
        Functions\when('add_options_page')->justReturn(false);

        $this->page(true)->add_menu();

        $this->assertCount(1, $this->submenus);
        $this->assertSame('Leads', $this->submenus[0][2]);
    }

    public function test_the_links_do_not_change_which_screens_load_the_app(): void
    {
        $page = $this->page(true);
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->never();
        Functions\when('wp_set_script_translations')->justReturn();
        Functions\when('wp_enqueue_style')->justReturn();

        $page->enqueue_assets('submenu_hook');
    }

    public function test_each_screen_prints_its_own_view(): void
    {
        $page      = $this->page(true);
        $callbacks = array();
        Functions\when('add_menu_page')->alias(
            static function ($title, $menu, $cap, $slug, $callback) use (&$callbacks) {
                $callbacks['leads'] = $callback;

                return self::LEADS_HOOK;
            }
        );
        Functions\when('add_options_page')->alias(
            static function ($title, $menu, $cap, $slug, $callback) use (&$callbacks) {
                $callbacks['settings'] = $callback;

                return self::HOOK_SUFFIX;
            }
        );

        $page->add_menu();

        $this->assertSame(array($page, 'render_leads'), $callbacks['leads']);
        $this->assertSame(array($page, 'render_settings'), $callbacks['settings']);
    }

    public function test_nothing_loads_when_wordpress_does_not_add_the_page(): void
    {
        // WordPress returns false when the current user may not see the page.
        Functions\when('add_menu_page')->justReturn(false);
        Functions\when('add_options_page')->justReturn(false);
        Functions\expect('wp_enqueue_script')->never();

        $page = $this->page(true);
        $page->add_menu();
        $page->enqueue_assets('');
        $page->enqueue_assets('settings_page_whatconvertsleads-settings');
        $page->enqueue_assets('toplevel_page_whatconvertsleads');
    }

    public function test_a_screen_that_was_not_added_does_not_load_the_app(): void
    {
        // Only Settings was added; the Leads hook name must not trigger loading.
        Functions\when('add_menu_page')->justReturn(false);
        Functions\when('add_options_page')->justReturn(self::HOOK_SUFFIX);
        Functions\expect('wp_enqueue_script')->never();

        $page = $this->page(true);
        $page->add_menu();
        $page->enqueue_assets(self::LEADS_HOOK);
    }

    public function test_the_app_loads_on_the_leads_screen_too(): void
    {
        $page = $this->page(true);
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->once()->with('whatconvertsleads-admin', self::URL . 'build/index.js', \Mockery::type('array'), 'abc123', true);
        Functions\when('wp_set_script_translations')->justReturn();
        Functions\when('wp_enqueue_style')->justReturn();

        $page->enqueue_assets(self::LEADS_HOOK);
    }

    // ---------------------------------------------------------------------
    // Loading the app
    // ---------------------------------------------------------------------

    public function test_the_app_loads_on_its_own_screen_with_the_dependencies_the_build_lists(): void
    {
        $page = $this->page(true);
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')
            ->once()
            ->with('whatconvertsleads-admin', self::URL . 'build/index.js', array('wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n'), 'abc123', true);
        Functions\expect('wp_set_script_translations')->once()->with('whatconvertsleads-admin', 'whatconvertsleads', \Mockery::type('string'));
        Functions\expect('wp_enqueue_style')->once()->with('wp-components');

        $page->enqueue_assets(self::HOOK_SUFFIX);
    }

    public function test_the_plugin_stylesheet_loads_after_the_wordpress_components_one_when_built(): void
    {
        $page = $this->page(true, true);
        $this->open_menu($page);

        Functions\when('wp_enqueue_script')->justReturn();
        Functions\when('wp_set_script_translations')->justReturn();
        Functions\expect('wp_enqueue_style')->once()->with('wp-components');
        Functions\expect('wp_enqueue_style')->once()->with('whatconvertsleads-admin', self::URL . 'build/style-index.css', array('wp-components'), 'abc123');

        $page->enqueue_assets(self::HOOK_SUFFIX);
    }

    /**
     * @dataProvider other_screens_provider
     *
     * @param string $hook The screen WordPress is loading.
     */
    public function test_nothing_loads_on_any_other_admin_screen(string $hook): void
    {
        $page = $this->page(true);
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->never();
        Functions\expect('wp_enqueue_style')->never();

        $page->enqueue_assets($hook);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function other_screens_provider(): array
    {
        return array(
            'dashboard'      => array('index.php'),
            'plugins'        => array('plugins.php'),
            'general'        => array('options-general.php'),
            'another plugin' => array('settings_page_something-else'),
            'another top-level plugin' => array('toplevel_page_something-else'),
            'empty'          => array(''),
        );
    }

    public function test_nothing_loads_before_the_menu_has_been_added(): void
    {
        Functions\expect('wp_enqueue_script')->never();

        $this->page(true)->enqueue_assets('');
    }

    public function test_nothing_loads_when_the_app_has_not_been_built(): void
    {
        $page = $this->page(false);
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->never();
        Functions\expect('wp_enqueue_style')->never();

        $page->enqueue_assets(self::HOOK_SUFFIX);
    }

    public function test_a_build_with_no_script_file_counts_as_not_built(): void
    {
        $dir = $this->scratch_dir();
        mkdir($dir . '/build');
        file_put_contents($dir . '/build/index.asset.php', "<?php return array( 'dependencies' => array(), 'version' => 'x' );");
        $page = new Page($dir . '/', self::URL);
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->never();

        $page->enqueue_assets(self::HOOK_SUFFIX);
    }

    public function test_a_broken_asset_file_falls_back_to_no_dependencies_and_the_plugin_version(): void
    {
        $page = $this->page(true, false, "<?php return array( 'dependencies' => 'nope' );");
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->once()->with('whatconvertsleads-admin', self::URL . 'build/index.js', array(), WHATCLEADS_VERSION, true);
        Functions\when('wp_set_script_translations')->justReturn();
        Functions\when('wp_enqueue_style')->justReturn();

        $page->enqueue_assets(self::HOOK_SUFFIX);
    }

    public function test_an_asset_file_that_does_not_return_an_array_counts_as_not_built(): void
    {
        $page = $this->page(true, false, '<?php return 5;');
        $this->open_menu($page);

        Functions\expect('wp_enqueue_script')->never();

        $page->enqueue_assets(self::HOOK_SUFFIX);
    }

    // ---------------------------------------------------------------------
    // The page itself
    // ---------------------------------------------------------------------

    public function test_the_page_prints_the_container_the_app_mounts_into(): void
    {
        Functions\when('current_user_can')->justReturn(true);

        $html = $this->render($this->page(true));

        $this->assertStringContainsString('id="whatcleads-app" data-view="settings" data-rest-namespace="whatconvertsleads/v1"', $html);
        $this->assertStringContainsString('This screen needs JavaScript.', $html);
        $this->assertStringNotContainsString('has not been built', $html);
    }

    public function test_the_page_says_so_when_the_app_has_not_been_built(): void
    {
        Functions\when('current_user_can')->justReturn(true);

        $html = $this->render($this->page(false));

        $this->assertStringContainsString('This screen has not been built yet', $html);
        $this->assertStringContainsString('npm run build', $html);
        $this->assertStringNotContainsString('id="whatcleads-app"', $html);
    }

    public function test_the_page_refuses_people_without_access(): void
    {
        Functions\expect('current_user_can')->once()->with('manage_options')->andReturn(false);
        Functions\expect('wp_die')->once()->with(\Mockery::type('string'), '', array('response' => 403))->andThrow(new \RuntimeException('wp_die'));

        $this->expectException(\RuntimeException::class);

        // Not through render(): the exception would leave its output buffer open.
        $this->page(true)->render_settings();
    }

    public function test_a_refused_visitor_gets_no_page_content(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('wp_die')->alias(
            static function (): void {
                throw new \RuntimeException('wp_die');
            }
        );

        ob_start();
        try {
            $this->page(true)->render_settings();
            $this->fail('wp_die() should have stopped the page.');
        } catch (\RuntimeException $e) {
            $printed = (string) ob_get_clean();
        }

        $this->assertSame('', $printed);
    }

    public function test_the_leads_screen_names_its_view_and_links_to_settings(): void
    {
        Functions\when('current_user_can')->justReturn(true);

        ob_start();
        $this->page(true)->render_leads();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('id="whatcleads-app" data-view="leads"', $html);
        $this->assertStringContainsString('data-settings-url="https://example.test/wp-admin/options-general.php?page=whatconvertsleads-settings"', $html);
    }

    public function test_the_leads_screen_refuses_people_without_access(): void
    {
        Functions\when('current_user_can')->justReturn(false);
        Functions\expect('wp_die')->once()->andThrow(new \RuntimeException('wp_die'));

        $this->expectException(\RuntimeException::class);

        $this->page(true)->render_leads();
    }

    public function test_the_leads_screen_says_so_when_the_app_has_not_been_built(): void
    {
        Functions\when('current_user_can')->justReturn(true);

        ob_start();
        $this->page(false)->render_leads();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('has not been built yet', $html);
        $this->assertStringNotContainsString('id="whatcleads-app"', $html);
    }

    public function test_the_page_prints_no_secret_or_saved_value(): void
    {
        Functions\when('current_user_can')->justReturn(true);
        $this->options['whatcleads_settings'] = array(
            'api_token'  => 'unique-token-77',
            'api_secret' => 'my-private-secret',
        );

        $html = $this->render($this->page(true));

        $this->assertStringNotContainsString('my-private-secret', $html);
        $this->assertStringNotContainsString('unique-token-77', $html, 'The app fetches settings over REST; the page does not print them.');
    }

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

    /**
     * A page pointed at a scratch folder.
     *
     * @param bool        $built     Whether the folder holds a React build.
     * @param bool        $with_css  Whether the build includes a stylesheet.
     * @param string|null $asset_php Contents for index.asset.php, or null for a normal one.
     */
    private function page(bool $built, bool $with_css = false, ?string $asset_php = null): Page
    {
        $dir = $this->scratch_dir();

        if ($built) {
            mkdir($dir . '/build');
            file_put_contents($dir . '/build/index.js', '/* app */');
            file_put_contents(
                $dir . '/build/index.asset.php',
                $asset_php ?? "<?php return array( 'dependencies' => array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ), 'version' => 'abc123' );"
            );

            if ($with_css) {
                file_put_contents($dir . '/build/style-index.css', '/* styles */');
            }
        }

        return new Page($dir . '/', self::URL);
    }

    private function scratch_dir(): string
    {
        $dir = sys_get_temp_dir() . '/whatcleads-page-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->scratch[] = $dir;

        return $dir;
    }

    /**
     * Adds the menu so the page knows which screen is its own.
     */
    private function open_menu(Page $page): void
    {
        Functions\when('add_menu_page')->justReturn(self::LEADS_HOOK);
        Functions\when('add_options_page')->justReturn(self::HOOK_SUFFIX);

        $page->add_menu();
    }

    private function render(Page $page): string
    {
        ob_start();
        $page->render_settings();

        return (string) ob_get_clean();
    }
}
