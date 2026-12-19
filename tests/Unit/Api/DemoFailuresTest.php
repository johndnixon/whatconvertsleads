<?php

/**
 * Tests for the failure counter behind the "flaky" demo scenario.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Api;

use Brain\Monkey\Actions;
use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Api\DemoFailures
 */
final class DemoFailuresTest extends TestCase
{

    /**
     * @return array<int, bool> What should_fail( $times ) answered on each of $calls attempts.
     */
    private function run_attempts(DemoFailures $counter, int $times, int $calls): array
    {
        $answers = array();
        for ($i = 0; $i < $calls; $i++) {
            $answers[] = $counter->should_fail($times);
        }

        return $answers;
    }

    public function test_the_first_attempts_fail_and_then_one_works(): void
    {
        $answers = $this->run_attempts(new DemoFailures(), 2, 3);

        $this->assertSame(array(true, true, false), $answers);
    }

    public function test_after_it_works_the_count_starts_again(): void
    {
        $answers = $this->run_attempts(new DemoFailures(), 2, 7);

        $this->assertSame(array(true, true, false, true, true, false, true), $answers);
    }

    public function test_a_different_number_of_failures_is_followed(): void
    {
        $this->assertSame(array(true, true, true, false, true), $this->run_attempts(new DemoFailures(), 3, 5));
        (new DemoFailures())->clear();
        $this->assertSame(array(true, false, true), $this->run_attempts(new DemoFailures(), 1, 3));
    }

    /**
     * @dataProvider provide_counts_that_never_fail
     */
    public function test_zero_or_fewer_never_fails(int $times): void
    {
        $this->assertSame(array(false, false, false), $this->run_attempts(new DemoFailures(), $times, 3));
        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options);
    }

    /**
     * @return array<string, array<int, int>>
     */
    public static function provide_counts_that_never_fail(): array
    {
        return array(
            'zero'     => array(0),
            'negative' => array(-3),
        );
    }

    public function test_the_count_is_one_small_option_that_is_not_loaded_on_every_request(): void
    {
        (new DemoFailures())->should_fail(2);

        $this->assertSame(1, $this->options[DemoFailures::OPTION]);
        $this->assertFalse($this->autoload[DemoFailures::OPTION]);
    }

    public function test_the_option_is_gone_once_an_attempt_works(): void
    {
        $counter = new DemoFailures();
        $this->run_attempts($counter, 2, 3);

        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options);
    }

    public function test_a_count_that_wordpress_returns_as_text_is_understood(): void
    {
        // The database stores numbers as text, and get_option() hands that text back.
        $this->options[DemoFailures::OPTION] = '1';

        $this->assertSame(array(true, false), $this->run_attempts(new DemoFailures(), 2, 2));
    }

    /**
     * @dataProvider provide_damaged_values
     *
     * @param mixed $stored What the option holds.
     */
    public function test_a_damaged_option_counts_as_nothing_so_far($stored): void
    {
        $this->options[DemoFailures::OPTION] = $stored;

        $this->assertSame(array(true, true, false), $this->run_attempts(new DemoFailures(), 2, 3));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function provide_damaged_values(): array
    {
        return array(
            'words'           => array('abc'),
            'a list'          => array(array(5)),
            'a negative'      => array(-5),
            'a negative text' => array('-5'),
            'null'            => array(null),
            'true'            => array(true),
        );
    }

    public function test_a_count_far_above_the_limit_still_ends_with_an_attempt_that_works(): void
    {
        $this->options[DemoFailures::OPTION] = 99;

        $this->assertSame(array(false, true, true, false), $this->run_attempts(new DemoFailures(), 2, 4));
    }

    public function test_clear_starts_the_count_again(): void
    {
        $counter = new DemoFailures();
        $counter->should_fail(2);

        $counter->clear();

        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options);
        $this->assertSame(array(true, true, false), $this->run_attempts($counter, 2, 3));
    }

    public function test_register_clears_the_count_when_the_admin_disconnects(): void
    {
        $counter = new DemoFailures();
        Actions\expectAdded('whatcleads_disconnected')->once()->with(array($counter, 'clear'));

        $counter->register();
    }
}
