<?php

/**
 * Tests for the [whatconverts_form] shortcode.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Frontend\Shortcode;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class ShortcodeTest extends TestCase
{

    private Shortcode $shortcode;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\stubEscapeFunctions();
        Functions\when('rest_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-json/' . $path);
        Functions\when('wp_enqueue_style')->justReturn(null);
        Functions\when('wp_enqueue_script')->justReturn(null);
        // Like WordPress: known keys only, defaults for the rest.
        Functions\when('shortcode_atts')->alias(
            static fn(array $pairs, array $atts, string $shortcode = ''): array => array_merge($pairs, array_intersect_key($atts, $pairs))
        );

        $settings = new Settings();
        $this->assertTrue($settings->update(array('api_token' => 'tok123', 'api_secret' => 'sec-value-7777')));

        $this->shortcode = new Shortcode(new FormRenderer($settings, 'https://example.test/assets/'));
    }

    public function test_register_adds_the_shortcode(): void
    {
        Functions\expect('add_shortcode')->once()->with('whatconverts_form', array($this->shortcode, 'render'));

        $this->shortcode->register();
    }

    public function test_the_tag_is_whatconverts_form(): void
    {
        $this->assertSame('whatconverts_form', Shortcode::TAG);
    }

    public function test_it_renders_the_form(): void
    {
        $html = $this->shortcode->render(array());

        $this->assertStringContainsString('<form class="whatcleads-form"', $html);
        $this->assertStringContainsString('value="Website form"', $html);
    }

    public function test_attributes_reach_the_form(): void
    {
        $html = $this->shortcode->render(array('form_name' => 'Contact page', 'button_text' => 'Get in touch'));

        $this->assertStringContainsString('value="Contact page"', $html);
        $this->assertStringContainsString('>Get in touch</button>', $html);
    }

    public function test_a_shortcode_without_attributes_gives_an_empty_string_and_still_works(): void
    {
        $this->assertStringContainsString('<form', $this->shortcode->render(''));
    }

    public function test_attributes_that_do_not_exist_are_ignored(): void
    {
        $html = $this->shortcode->render(array('form_name' => 'A', 'lead_type' => 'phone_call', 'onclick' => 'alert(1)'));

        $this->assertStringContainsString('value="A"', $html);
        $this->assertStringNotContainsString('phone_call', $html);
        $this->assertStringNotContainsString('onclick', $html);
    }
}
