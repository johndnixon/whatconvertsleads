<?php

/**
 * Tests for the form's HTML.
 *
 * The output is read back with a real HTML parser, so the tests check what a
 * browser would see (elements, attributes, ids) rather than matching strings.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class FormRendererTest extends TestCase
{

    private const ASSETS = 'https://example.test/wp-content/plugins/whatconvertsleads/assets';

    private Settings $settings;

    private FormRenderer $renderer;

    /**
     * Handles passed to wp_enqueue_style / wp_enqueue_script.
     *
     * @var array<string, array<int, string>>
     */
    private array $enqueued = array('style' => array(), 'script' => array());

    private bool $is_admin = false;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\stubEscapeFunctions();
        Functions\when('rest_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-json/' . ltrim($path, '/'));
        Functions\when('admin_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-admin/' . ltrim($path, '/'));
        Functions\when('current_user_can')->alias(fn(string $cap): bool => $this->is_admin && 'manage_options' === $cap);
        Functions\when('wp_enqueue_style')->alias(
            function (string $handle): void {
                $this->enqueued['style'][] = $handle;
            }
        );
        Functions\when('wp_enqueue_script')->alias(
            function (string $handle): void {
                $this->enqueued['script'][] = $handle;
            }
        );

        $this->enqueued = array('style' => array(), 'script' => array());
        $this->is_admin = false;
        $this->settings = new Settings();
        $this->save_credentials('tok123', 'sec-value-7777');
        $this->renderer = new FormRenderer($this->settings, self::ASSETS);
    }

    private function save_credentials(string $token, string $secret): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => $token, 'api_secret' => $secret)));
    }

    /**
     * @param array<string, mixed>|string $atts Attributes for render().
     */
    private function dom($atts = array()): \DOMXPath
    {
        return $this->dom_of($this->renderer->render($atts));
    }

    private function dom_of(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        return new \DOMXPath($doc);
    }

    private function one(\DOMXPath $xp, string $query): \DOMElement
    {
        $nodes = $xp->query($query);
        $this->assertNotFalse($nodes);
        $this->assertSame(1, $nodes->length, "Expected exactly one node for $query");

        /** @var \DOMElement $node */
        $node = $nodes->item(0);

        return $node;
    }

    private function field(\DOMXPath $xp, string $name): \DOMElement
    {
        return $this->one($xp, "//form//*[(self::input or self::textarea) and @name='$name']");
    }

    // ---- when it shows ---------------------------------------------------------------

    public function test_visitors_see_nothing_until_credentials_are_saved(): void
    {
        $this->settings->clear();

        $this->assertSame('', $this->renderer->render());
        $this->assertSame(array(), $this->enqueued['script'], 'No script is loaded for a form that is not shown.');
        $this->assertSame(array(), $this->enqueued['style']);
    }

    public function test_a_token_without_a_secret_is_not_enough(): void
    {
        $this->settings->clear();
        Functions\when('get_option')->justReturn(array('api_token' => 'tok123'));

        $this->assertSame('', $this->renderer->render());
    }

    public function test_an_admin_sees_a_notice_that_links_to_the_settings_instead(): void
    {
        $this->settings->clear();
        $this->is_admin = true;

        $html = $this->renderer->render();
        $xp   = $this->dom_of($html);

        $this->assertSame(0, $xp->query('//form')->length);
        $link = $this->one($xp, "//p[contains(@class,'whatcleads-notice')]/a");
        $this->assertSame('https://example.test/wp-admin/options-general.php?page=whatconvertsleads-settings', $link->getAttribute('href'));
        $this->assertSame(array(), $this->enqueued['script']);
    }

    public function test_demo_mode_counts_as_connected(): void
    {
        $this->save_credentials(Settings::DEMO_TOKEN, 'anything');

        $this->assertSame(1, $this->dom()->query('//form')->length);
    }

    // ---- the fields --------------------------------------------------------------------

    public function test_the_form_has_exactly_the_fixed_fields(): void
    {
        $xp = $this->dom();

        $names = array();
        foreach ($xp->query('//form//input[not(@type="hidden")] | //form//textarea') as $node) {
            $names[] = $node->getAttribute('name');
        }

        $this->assertSame(array('name', 'email', 'phone', 'message', 'whatcleads_website'), $names);
    }

    public function test_each_field_has_the_right_type_limit_and_autocomplete(): void
    {
        $xp = $this->dom();

        $expected = array(
            'name'    => array('input', 'text', '100', 'name'),
            'email'   => array('input', 'email', '254', 'email'),
            'phone'   => array('input', 'tel', '40', 'tel'),
            'message' => array('textarea', '', '2000', 'off'),
        );
        foreach ($expected as $name => list($tag, $type, $max, $auto)) {
            $node = $this->field($xp, $name);
            $this->assertSame($tag, $node->nodeName, $name);
            $this->assertSame($type, $node->getAttribute('type'), $name);
            $this->assertSame($max, $node->getAttribute('maxlength'), $name);
            $this->assertSame($auto, $node->getAttribute('autocomplete'), $name);
        }
    }

    public function test_name_and_email_are_required_and_phone_and_message_are_not(): void
    {
        $xp = $this->dom();

        foreach (array('name', 'email') as $name) {
            $this->assertTrue($this->field($xp, $name)->hasAttribute('required'), $name);
            $this->assertSame('true', $this->field($xp, $name)->getAttribute('aria-required'), $name);
        }
        foreach (array('phone', 'message') as $name) {
            $this->assertFalse($this->field($xp, $name)->hasAttribute('required'), $name);
            $this->assertFalse($this->field($xp, $name)->hasAttribute('aria-required'), $name);
        }
    }

    public function test_every_visible_field_has_a_label_and_an_error_place_that_exist(): void
    {
        $xp = $this->dom();

        foreach (array('name', 'email', 'phone', 'message') as $name) {
            $field = $this->field($xp, $name);
            $id    = $field->getAttribute('id');

            $this->assertNotSame('', $id, $name);
            $this->assertSame(1, $xp->query("//label[@for='$id']")->length, "$name has a label");

            $error_id = $field->getAttribute('aria-describedby');
            $error    = $this->one($xp, "//span[@id='$error_id']");
            $this->assertTrue($error->hasAttribute('hidden'), 'Empty error places start hidden.');
            $this->assertSame('', trim($error->textContent));
        }
    }

    public function test_the_required_star_is_hidden_from_screen_readers_and_only_on_required_fields(): void
    {
        $xp = $this->dom();

        $stars = $xp->query("//label/span[contains(@class,'whatcleads-required')]");
        $this->assertSame(2, $stars->length);
        foreach ($stars as $star) {
            $this->assertSame('true', $star->getAttribute('aria-hidden'));
            $this->assertSame('*', $star->textContent);
        }
    }

    public function test_two_forms_on_one_page_never_share_an_id(): void
    {
        $html = $this->renderer->render() . $this->renderer->render();
        $xp   = $this->dom_of($html);

        $ids = array();
        foreach ($xp->query('//*[@id]') as $node) {
            $ids[] = $node->getAttribute('id');
        }

        $this->assertSame($ids, array_values(array_unique($ids)));
        $this->assertSame(2, $xp->query('//form')->length);
    }

    // ---- honeypot ----------------------------------------------------------------------

    public function test_the_honeypot_is_hidden_unreachable_and_empty(): void
    {
        $xp   = $this->dom();
        $trap = $this->field($xp, 'whatcleads_website');

        $this->assertSame('', $trap->getAttribute('value'));
        $this->assertSame('-1', $trap->getAttribute('tabindex'));
        $this->assertSame('off', $trap->getAttribute('autocomplete'));
        $this->assertFalse($trap->hasAttribute('required'));

        $wrapper = $trap->parentNode;
        $this->assertSame('true', $wrapper->getAttribute('aria-hidden'));
        $this->assertStringContainsString('left:-10000px', $wrapper->getAttribute('style'), 'Hidden even if the stylesheet fails to load.');
        $this->assertStringNotContainsString('display:none', $wrapper->getAttribute('style'), 'Some bots skip fields that are display:none.');
    }

    // ---- hidden values and the button ----------------------------------------------------

    public function test_the_form_name_defaults_to_website_form(): void
    {
        $this->assertSame('Website form', $this->field($this->dom(), 'form_name')->getAttribute('value'));
        $this->assertSame('hidden', $this->field($this->dom(), 'form_name')->getAttribute('type'));
    }

    /**
     * @dataProvider form_names
     */
    public function test_the_form_name_is_cleaned($given, string $expected): void
    {
        $value = $this->field($this->dom(array('form_name' => $given)), 'form_name')->getAttribute('value');

        $this->assertSame($expected, $value);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function form_names(): array
    {
        return array(
            'plain'             => array('Contact page', 'Contact page'),
            'spaces trimmed'    => array("  Contact page \n", 'Contact page'),
            'tags removed'      => array('Contact <b>page</b>', 'Contact page'),
            'empty'             => array('', 'Website form'),
            'only spaces'       => array('   ', 'Website form'),
            'a list'            => array(array('x'), 'Website form'),
            'cut to 100'        => array(str_repeat('a', 150), str_repeat('a', 100)),
            'cut by characters' => array(str_repeat('é', 150), str_repeat('é', 100)),
        );
    }

    public function test_the_button_says_send_unless_told_otherwise(): void
    {
        $this->assertSame('Send', trim($this->one($this->dom(), '//form//button[@type="submit"]')->textContent));
        $this->assertSame('Get in touch', trim($this->one($this->dom(array('button_text' => ' Get in touch ')), '//form//button')->textContent));
        $this->assertSame('Send', trim($this->one($this->dom(array('button_text' => '')), '//form//button')->textContent));
    }

    public function test_a_very_long_button_text_is_cut(): void
    {
        $text = trim($this->one($this->dom(array('button_text' => str_repeat('x', 90))), '//form//button')->textContent);

        $this->assertSame(40, strlen($text));
    }

    public function test_attributes_given_as_an_empty_string_still_work(): void
    {
        // A shortcode with no attributes passes an empty string, not an array.
        $this->assertSame('Website form', $this->field($this->dom(''), 'form_name')->getAttribute('value'));
    }

    public function test_markup_in_attributes_cannot_break_out_of_the_page(): void
    {
        $evil = '"><script>alert(1)</script><img src=x onerror=alert(2)>';
        $html = $this->renderer->render(array('form_name' => $evil, 'button_text' => $evil));

        $xp = $this->dom_of($html);
        $this->assertSame(0, $xp->query('//script')->length);
        $this->assertSame(0, $xp->query('//img')->length);
        $this->assertSame(0, $xp->query('//*[@onerror]')->length);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_quotes_in_the_form_name_cannot_add_attributes_to_the_field(): void
    {
        // No tags in this one, so only escaping can stop it.
        $evil = '" onfocus="alert(1)" x="';
        $xp   = $this->dom(array('form_name' => $evil));

        $field = $this->field($xp, 'form_name');
        $this->assertFalse($field->hasAttribute('onfocus'));
        $this->assertSame($evil, $field->getAttribute('value'), 'The text is kept as it was typed.');
        $this->assertSame(0, $xp->query('//*[@onfocus]')->length);
    }

    public function test_text_that_looks_like_markup_is_shown_as_text_in_the_button(): void
    {
        $xp = $this->dom(array('button_text' => 'Tom &lt;b&gt; & Jerry'));

        $this->assertSame('Tom &lt;b&gt; & Jerry', trim($this->one($xp, '//form//button')->textContent));
        $this->assertSame(0, $xp->query('//form//button/b')->length);
    }

    public function test_there_is_a_status_area_for_screen_readers_and_a_noscript_message(): void
    {
        $xp = $this->dom();

        $status = $this->one($xp, "//form//div[contains(@class,'whatcleads-status')]");
        $this->assertSame('status', $status->getAttribute('role'));
        $this->assertSame('polite', $status->getAttribute('aria-live'));
        $this->assertStringContainsString('<noscript>', $this->renderer->render());
        $this->assertStringContainsString('JavaScript', $this->renderer->render());
    }

    public function test_the_form_does_not_post_anywhere_by_itself(): void
    {
        $form = $this->one($this->dom(), '//form');

        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertFalse($form->hasAttribute('action'), 'Without the script there is nothing to send to.');
    }

    // ---- what reaches the page -----------------------------------------------------------

    public function test_the_script_gets_the_route_the_assets_folder_and_some_wording(): void
    {
        $wrap   = $this->one($this->dom(), "//div[contains(@class,'whatcleads-form-wrap')]");
        $config = json_decode($wrap->getAttribute('data-whatcleads-config'), true);

        $this->assertIsArray($config);
        $this->assertSame('https://example.test/wp-json/whatconvertsleads/v1/submissions', $config['endpoint']);
        $this->assertSame(self::ASSETS . '/', $config['assetsUrl']);
        $this->assertEqualsCanonicalizing(array('sending', 'networkError', 'fixFields', 'invalidPhone'), array_keys($config['strings']));
        foreach ($config['strings'] as $key => $text) {
            $this->assertNotSame('', $text, $key);
        }
    }

    public function test_nothing_secret_is_put_in_the_page(): void
    {
        $html = $this->renderer->render();

        foreach (array('tok123', 'sec-value-7777', 'api_token', 'api_secret') as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
    }

    public function test_the_script_and_style_are_loaded_only_when_a_form_is_shown(): void
    {
        $this->renderer->render();

        $this->assertSame(array('whatcleads-form'), $this->enqueued['script']);
        $this->assertSame(array('whatcleads-form'), $this->enqueued['style']);
    }
}
