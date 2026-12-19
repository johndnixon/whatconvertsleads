<?php

/**
 * Keeps the form's HTML and the front-end script's test page in step.
 *
 * tests/js/fixtures/form.html is what the JavaScript tests run against. This
 * test renders the real form and checks the fixture is the same, so the script
 * can never be tested against markup the plugin no longer makes.
 *
 * White space is ignored in the comparison, so a formatter re-indenting the
 * fixture is fine.
 *
 * If the form's markup changes on purpose, rewrite the fixture with:
 *
 *   WHATCLEADS_UPDATE_FIXTURE=1 composer test -- --filter FormMarkupFixtureTest
 *
 * and run `npm run test:js` to see whether the script needs changes too.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use WHATCLEADS\Frontend\FormRenderer;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class FormMarkupFixtureTest extends TestCase
{

    private const FIXTURE = __DIR__ . '/../../js/fixtures/form.html';

    public function test_the_javascript_test_page_matches_the_real_form(): void
    {
        Functions\stubEscapeFunctions();
        Functions\when('rest_url')->alias(static fn(string $path = ''): string => 'https://example.test/wp-json/' . ltrim($path, '/'));
        Functions\when('wp_enqueue_style')->justReturn(null);
        Functions\when('wp_enqueue_script')->justReturn(null);

        $settings = new Settings();
        $this->assertTrue($settings->update(array('api_token' => 'tok123', 'api_secret' => 'sec-value-7777')));

        $html = (new FormRenderer($settings, 'https://example.test/wp-content/plugins/whatconvertsleads/assets/'))->render(
            array(
                'form_name'   => 'Contact page',
                'button_text' => 'Send',
            )
        ) . "\n";

        if ('1' === getenv('WHATCLEADS_UPDATE_FIXTURE')) {
            file_put_contents(self::FIXTURE, $html);
        }

        $this->assertFileExists(self::FIXTURE);
        $this->assertSame(
            $this->normalise($html),
            $this->normalise((string) file_get_contents(self::FIXTURE)),
            'The form markup changed. See the comment at the top of this test for how to update the fixture.'
        );
    }

    /**
     * Lays whitespace out the same way everywhere, so an editor or formatter
     * that re-indents the fixture, or wraps its long lines, does not count as a
     * change. Only whitespace between tags and inside tags is touched: every
     * attribute, tag and word still has to match.
     *
     * @param string $html Markup.
     */
    private function normalise(string $html): string
    {
        $html = (string) preg_replace('/\s+/', ' ', $html);
        $html = (string) preg_replace('/>\s+</', '><', $html);

        return trim($html);
    }
}
