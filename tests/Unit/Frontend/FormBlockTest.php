<?php

/**
 * Tests for the "WhatConverts Form" block's server side.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use WHATCLEADS\Frontend\FormBlock;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Fields;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Frontend\FormBlock
 */
final class FormBlockTest extends TestCase
{

    private Settings $settings;

    private FormBlock $block;

    /**
     * A folder holding a block.json, made for each test and removed after.
     */
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        Functions\stubEscapeFunctions();
        Functions\when('rest_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-json/' . ltrim($path, '/'));
        Functions\when('admin_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'));
        Functions\when('current_user_can')->justReturn(false);
        Functions\when('wp_enqueue_style')->justReturn(null);
        Functions\when('wp_enqueue_script')->justReturn(null);

        $this->dir = sys_get_temp_dir() . '/whatcleads-block-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);

        $this->settings = new Settings();
        $this->assertTrue($this->settings->update(array('api_token' => 'tok123', 'api_secret' => 'sec-value-7777')));
        $this->block = $this->make_block($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: array() as $file) {
            unlink($file);
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function make_block(string $dir): FormBlock
    {
        return new FormBlock(new FormRenderer($this->settings, 'https://example.test/assets/'), $dir);
    }

    private function put_block_json(): void
    {
        file_put_contents($this->dir . '/block.json', '{}');
    }

    // ---- registering ---------------------------------------------------------------------

    public function test_it_registers_on_init(): void
    {
        Functions\expect('add_action')->once()->with('init', array($this->block, 'register_block'));

        $this->block->register();
    }

    public function test_the_block_is_registered_from_the_built_folder_and_rendered_by_this_class(): void
    {
        $this->put_block_json();
        Functions\expect('register_block_type')
            ->once()
            ->with($this->dir, array('render_callback' => array($this->block, 'render')));

        $this->block->register_block();
    }

    public function test_a_trailing_slash_on_the_folder_is_not_passed_on(): void
    {
        $this->put_block_json();
        Functions\expect('register_block_type')->once()->with($this->dir, \Mockery::type('array'));

        $this->make_block($this->dir . '/')->register_block();
    }

    public function test_nothing_is_registered_before_the_build_has_been_run(): void
    {
        Functions\expect('register_block_type')->never();

        $this->block->register_block();
    }

    public function test_a_folder_that_does_not_exist_is_not_an_error(): void
    {
        Functions\expect('register_block_type')->never();

        $this->make_block($this->dir . '/nowhere')->register_block();
    }

    // ---- the form it makes -----------------------------------------------------------------

    public function test_the_form_name_and_button_text_reach_the_form(): void
    {
        $html = $this->block->render(array('formName' => 'Contact page', 'buttonText' => 'Get in touch'));

        $this->assertStringContainsString('<form class="whatcleads-form"', $html);
        $this->assertStringContainsString('name="' . Fields::FIELD_FORM_NAME . '" value="Contact page"', $html);
        $this->assertStringContainsString('>Get in touch</button>', $html);
    }

    public function test_empty_settings_give_the_default_name_and_label(): void
    {
        $html = $this->block->render(array('formName' => '', 'buttonText' => ''));

        $this->assertStringContainsString('value="' . Fields::DEFAULT_FORM_NAME . '"', $html);
        $this->assertStringContainsString('>Send</button>', $html);
    }

    public function test_missing_or_unusable_settings_give_the_same_form(): void
    {
        $expected = $this->block->render(array());

        $this->assertStringContainsString('<form', $expected);
        $this->assertSame($this->normalise($expected), $this->normalise($this->block->render('')));
        $this->assertSame($this->normalise($expected), $this->normalise($this->block->render(null)));
        $this->assertSame(
            $this->normalise($expected),
            $this->normalise($this->block->render(array('formName' => array('x'), 'buttonText' => new \stdClass())))
        );
        $this->assertSame($this->normalise($expected), $this->normalise($this->block->render(new \stdClass())));
    }

    /**
     * Each form has its own ids, so two forms on a page differ only there.
     */
    private function normalise(string $html): string
    {
        return (string) preg_replace('/whatcleads-form-\d+/', 'whatcleads-form-N', $html);
    }

    public function test_settings_are_shown_as_text_never_as_markup(): void
    {
        $html = $this->block->render(array('formName' => '"><script>alert(1)</script>', 'buttonText' => '<b onmouseover=x>Go'));

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b ', $html);
    }

    public function test_other_settings_are_ignored(): void
    {
        $html = $this->block->render(array('formName' => 'A', 'lead_type' => 'phone_call', 'form_name' => 'sneaky'));

        $this->assertStringContainsString('value="A"', $html);
        $this->assertStringNotContainsString('phone_call', $html);
        $this->assertStringNotContainsString('sneaky', $html);
    }

    public function test_the_form_files_are_asked_for(): void
    {
        $enqueued = array();
        Functions\when('wp_enqueue_script')->alias(
            static function (string $handle) use (&$enqueued): void {
                $enqueued[] = $handle;
            }
        );

        $this->block->render(array());

        $this->assertSame(array(FormRenderer::SCRIPT_HANDLE), $enqueued);
    }

    public function test_visitors_see_nothing_until_credentials_are_saved(): void
    {
        unset($this->options[Settings::OPTION]);

        $this->assertSame('', $this->block->render(array('formName' => 'Contact page')));
    }

	// ---- the block's description (src/form-block/block.json) -------------------------------

    /**
     * @return array<string, mixed>
     */
    private function description(): array
    {
        $file = dirname(__DIR__, 3) . '/src/form-block/block.json';
        $this->assertFileExists($file);

        $data = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($data);

        return $data;
    }

    public function test_the_name_in_block_json_is_the_one_the_class_declares(): void
    {
        $this->assertSame(FormBlock::NAME, $this->description()['name']);
    }

    public function test_every_setting_in_block_json_reaches_the_form(): void
    {
        $attributes = $this->description()['attributes'];
        $this->assertEqualsCanonicalizing(array('formName', 'buttonText'), array_keys($attributes));

        foreach ($attributes as $name => $definition) {
            $this->assertSame('string', $definition['type'], $name);
            $this->assertSame('', $definition['default'], $name);

            $html = $this->block->render(array($name => 'Unique-' . $name));
            $this->assertStringContainsString('Unique-' . $name, $html, "$name is read by render()");
        }
    }

    public function test_block_json_points_at_the_editor_script_and_nothing_for_the_front_end(): void
    {
        $data = $this->description();

        $this->assertSame('file:./index.js', $data['editorScript']);
        $this->assertFileExists(dirname(__DIR__, 3) . '/src/form-block/index.js');
        foreach (array('script', 'viewScript', 'style', 'viewStyle', 'render') as $key) {
            $this->assertArrayNotHasKey($key, $data, 'The form loads its own files, and the class makes the HTML.');
        }
    }

    public function test_block_json_matches_what_wordpress_org_and_the_plugin_need(): void
    {
        $data = $this->description();

        $this->assertGreaterThanOrEqual(3, $data['apiVersion']);
        $this->assertSame('whatconvertsleads', $data['textdomain']);
        $this->assertStringStartsWith('whatconvertsleads/', $data['name']);
    }
}
