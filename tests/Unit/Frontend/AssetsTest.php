<?php

/**
 * Tests for registering the form's files.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Frontend;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Frontend\Assets;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Tests\Unit\TestCase;

final class AssetsTest extends TestCase
{

    private Assets $assets;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assets = new Assets('https://example.test/wp-content/plugins/whatconvertsleads/assets', '1.2.3');
    }

    public function test_register_hooks_into_init(): void
    {
        Actions\expectAdded('init')->once()->with(array($this->assets, 'register_assets'));

        $this->assets->register();
    }

    public function test_the_stylesheet_is_registered_with_the_plugin_version(): void
    {
        Functions\when('wp_register_script')->justReturn(true);
        Functions\expect('wp_register_style')
            ->once()
            ->with('whatcleads-form', 'https://example.test/wp-content/plugins/whatconvertsleads/assets/form.css', array(), '1.2.3');

        $this->assets->register_assets();
    }

    public function test_the_script_is_registered_deferred_in_the_footer_with_no_dependencies(): void
    {
        Functions\when('wp_register_style')->justReturn(true);
        Functions\expect('wp_register_script')
            ->once()
            ->with(
                'whatcleads-form',
                'https://example.test/wp-content/plugins/whatconvertsleads/assets/form.js',
                array(),
                '1.2.3',
                array(
                    'in_footer' => true,
                    'strategy'  => 'defer',
                )
            );

        $this->assets->register_assets();
    }

    public function test_the_handles_are_the_ones_the_renderer_asks_for(): void
    {
        $registered = array();
        Functions\when('wp_register_style')->alias(
            function (string $handle) use (&$registered): bool {
                $registered['style'] = $handle;

                return true;
            }
        );
        Functions\when('wp_register_script')->alias(
            function (string $handle) use (&$registered): bool {
                $registered['script'] = $handle;

                return true;
            }
        );

        $this->assets->register_assets();

        $this->assertSame(FormRenderer::STYLE_HANDLE, $registered['style']);
        $this->assertSame(FormRenderer::SCRIPT_HANDLE, $registered['script']);
    }

    public function test_a_folder_given_with_a_slash_is_not_doubled(): void
    {
        Functions\when('wp_register_script')->justReturn(true);
        Functions\expect('wp_register_style')
            ->once()
            ->with('whatcleads-form', 'https://example.test/assets/form.css', array(), 'v');

        (new Assets('https://example.test/assets/', 'v'))->register_assets();
    }

    public function test_the_form_files_really_exist_where_the_urls_point(): void
    {
        $this->assertFileExists(WHATCLEADS_DIR . 'assets/form.js');
        $this->assertFileExists(WHATCLEADS_DIR . 'assets/form.css');
    }
}
