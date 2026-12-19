<?php

/**
 * Tests for the per-visitor rate limit.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Submissions;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Submissions\RateLimiter
 */
final class RateLimiterTest extends TestCase
{

    private const NOW = 1797000000;

    /**
     * Fake transients: name => array( value, expires at ).
     *
     * @var array<string, array{0: mixed, 1: int}>
     */
    private array $transients = array();

    /**
     * The time the fake transients treat as "now".
     */
    private int $clock = self::NOW;

    protected function setUp(): void
    {
        parent::setUp();

        Functions\when('wp_salt')->justReturn('test-salt');
        Functions\when('get_transient')->alias(
            function (string $name) {
                if (! isset($this->transients[$name]) || $this->transients[$name][1] <= $this->clock) {
                    return false;
                }

                return $this->transients[$name][0];
            }
        );
        Functions\when('set_transient')->alias(
            function (string $name, $value, int $ttl): bool {
                $this->transients[$name] = array($value, $this->clock + $ttl);

                return true;
            }
        );
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter($this->clock);
    }

    /**
     * Moves the clock, for both the limiter and the fake transients.
     */
    private function limiter_at(int $seconds_later): RateLimiter
    {
        $this->clock = self::NOW + $seconds_later;

        return new RateLimiter($this->clock);
    }

    public function test_a_visitor_gets_five_submissions_in_ten_minutes(): void
    {
        $results = array();
        for ($i = 0; $i < 7; $i++) {
            $results[] = $this->limiter()->allow('203.0.113.7');
        }

        $this->assertSame(array(true, true, true, true, true, false, false), $results);
    }

    public function test_visitors_are_counted_separately(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->limiter()->allow('203.0.113.7');
        }

        $this->assertFalse($this->limiter()->allow('203.0.113.7'));
        $this->assertTrue($this->limiter()->allow('203.0.113.8'));
    }

    public function test_the_window_does_not_slide_forward_with_each_submission(): void
    {
        // Five submissions at 0, 100, 200, 300 and 400 seconds.
        foreach (array(0, 100, 200, 300, 400) as $seconds) {
            $this->assertTrue($this->limiter_at($seconds)->allow('visitor'));
        }

        $this->assertFalse($this->limiter_at(500)->allow('visitor'));
        $this->assertFalse($this->limiter_at(599)->allow('visitor'));
        // Ten minutes after the first one, the count starts again.
        $this->assertTrue($this->limiter_at(600)->allow('visitor'));
    }

    public function test_after_the_window_the_visitor_gets_a_fresh_five(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->limiter()->allow('visitor');
        }
        $this->assertFalse($this->limiter()->allow('visitor'));

        $later = $this->limiter_at(601);
        $ok    = 0;
        for ($i = 0; $i < 6; $i++) {
            $ok += $later->allow('visitor') ? 1 : 0;
        }

        $this->assertSame(5, $ok);
    }

    public function test_an_expired_count_is_ignored_even_if_the_transient_is_still_there(): void
    {
        // Some caches do not honour the expiry exactly.
        $name = RateLimiter::KEY_PREFIX . substr(hash_hmac('sha256', 'visitor', 'test-salt'), 0, 32);
        $this->transients[$name] = array(array('count' => 5, 'start' => self::NOW - 700), self::NOW + 9999);

        $this->assertTrue($this->limiter()->allow('visitor'));
    }

    public function test_an_unknown_visitor_is_never_limited_and_nothing_is_stored(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->limiter()->allow(''));
        }

        $this->assertSame(array(), $this->transients);
    }

    public function test_the_address_itself_is_never_stored(): void
    {
        $this->limiter()->allow('203.0.113.7');

        $stored = (string) wp_json_encode($this->transients);
        $this->assertStringNotContainsString('203.0.113.7', $stored);
        $this->assertStringNotContainsString('203', array_key_first($this->transients));
        $this->assertStringStartsWith(RateLimiter::KEY_PREFIX, (string) array_key_first($this->transients));
    }

    public function test_the_stored_name_depends_on_the_sites_salt(): void
    {
        $this->limiter()->allow('visitor');
        $first = array_key_first($this->transients);

        $this->transients = array();
        Functions\when('wp_salt')->justReturn('another-salt');
        $this->limiter()->allow('visitor');

        $this->assertNotSame($first, array_key_first($this->transients));
    }

    public function test_the_transient_expires_when_the_window_ends(): void
    {
        $this->limiter_at(0)->allow('visitor');
        $name = (string) array_key_first($this->transients);
        $this->assertSame(self::NOW + 600, $this->transients[$name][1]);

        $this->limiter_at(250)->allow('visitor');
        $this->assertSame(self::NOW + 600, $this->transients[$name][1], 'The end of the window stays where it was.');
    }

    public function test_the_limit_and_window_can_be_changed_with_a_filter(): void
    {
        Filters\expectApplied('whatcleads_submission_rate_limit')->andReturn(array('limit' => 2, 'window' => 60));

        $this->assertTrue($this->limiter()->allow('visitor'));
        $this->assertTrue($this->limiter()->allow('visitor'));
        $this->assertFalse($this->limiter()->allow('visitor'));
        $this->assertTrue($this->limiter_at(60)->allow('visitor'));
    }

    /**
     * @dataProvider provide_bad_settings
     *
     * @param mixed $returned What the filter returned.
     */
    public function test_unusable_filter_results_fall_back_to_the_defaults($returned): void
    {
        Filters\expectApplied('whatcleads_submission_rate_limit')->andReturn($returned);

        $ok = 0;
        for ($i = 0; $i < 8; $i++) {
            $ok += $this->limiter()->allow('visitor') ? 1 : 0;
        }

        $this->assertSame(RateLimiter::DEFAULT_LIMIT, $ok);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function provide_bad_settings(): array
    {
        return array(
            'not an array' => array('lots'),
            'zero limit'   => array(array('limit' => 0, 'window' => 600)),
            'negative'     => array(array('limit' => -3, 'window' => -1)),
            'missing keys' => array(array()),
            'words'        => array(array('limit' => 'many', 'window' => 'long')),
        );
    }
}
