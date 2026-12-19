<?php

/**
 * Tests for the "flaky" demo scenario in the demo responder.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Api;

use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Api\DemoResponder
 */
final class DemoResponderFlakyScenarioTest extends TestCase
{

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = gmmktime(12, 0, 0, 12, 17, 2026);
    }

    private function responder(bool $counts = true): DemoResponder
    {
        return new DemoResponder('', $this->now, new DemoLeads(), $counts ? new DemoFailures() : null);
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private function post(DemoResponder $responder, string $scenario = 'flaky')
    {
        return $responder->respond(
            'POST',
            'leads',
            array(
                'lead_type'         => 'web_form',
                'send_notification' => 'false',
                'email_address'     => 'ada@example.com',
            ),
            $scenario
        );
    }

    /**
     * @return array<string, mixed>|\WP_Error
     */
    private function get(DemoResponder $responder, string $scenario = 'flaky')
    {
        return $responder->respond('GET', 'leads', array('start_date' => '2026-12-11', 'end_date' => '2026-12-17'), $scenario);
    }

    private function code($response): int
    {
        $this->assertIsArray($response);

        return (int) $response['response']['code'];
    }

    public function test_creating_a_lead_fails_twice_with_a_temporary_error_then_works(): void
    {
        $responder = $this->responder();

        $first  = $this->post($responder);
        $second = $this->post($responder);
        $third  = $this->post($responder);

        $this->assertSame(503, $this->code($first));
        $this->assertSame(503, $this->code($second));
        $this->assertSame(200, $this->code($third));
        $this->assertSame(array('error_message' => 'The service is temporarily unavailable. Please try again shortly.'), json_decode($first['body'], true));
        $this->assertSame(920001, json_decode($third['body'], true)['lead_id']);
    }

    public function test_it_then_starts_over(): void
    {
        $responder = $this->responder();
        foreach (range(1, 3) as $ignored) {
            $this->post($responder);
        }

        $this->assertSame(503, $this->code($this->post($responder)));
        $this->assertSame(503, $this->code($this->post($responder)));
        $this->assertSame(200, $this->code($this->post($responder)));
    }

    public function test_a_failed_attempt_creates_nothing(): void
    {
        $responder = $this->responder();
        $this->post($responder);
        $this->post($responder);

        $this->assertSame(array(), (new DemoLeads())->all());

        $this->post($responder);
        $this->assertCount(1, (new DemoLeads())->all());
    }

    public function test_listing_leads_always_works_even_in_the_middle_of_a_run_of_failures(): void
    {
        $responder = $this->responder();

        $this->post($responder);
        $this->assertSame(200, $this->code($this->get($responder)), 'After one failure.');
        $this->post($responder);
        $this->assertSame(200, $this->code($this->get($responder)), 'After two failures.');

        $list = json_decode($this->get($responder)['body'], true);
        $this->assertSame(28, $list['total_leads'], 'The sample leads, and no created ones yet.');
    }

    public function test_listing_leads_does_not_use_up_a_failure(): void
    {
        $responder = $this->responder();
        $this->get($responder);
        $this->get($responder);
        $this->get($responder);

        $this->assertSame(503, $this->code($this->post($responder)));
        $this->assertSame(503, $this->code($this->post($responder)));
        $this->assertSame(200, $this->code($this->post($responder)));
    }

    public function test_other_endpoints_are_answered_normally(): void
    {
        $response = $this->responder()->respond('GET', 'nothing', array(), 'flaky');

        $this->assertSame(404, $this->code($response));
    }

    public function test_without_a_counter_creating_a_lead_always_fails(): void
    {
        $responder = $this->responder(false);

        foreach (range(1, 4) as $ignored) {
            $this->assertSame(503, $this->code($this->post($responder)));
        }
        $this->assertSame(200, $this->code($this->get($responder)));
    }

    public function test_the_method_and_path_are_matched_exactly(): void
    {
        $responder = $this->responder();

        // A request that only looks similar is not the one that is made to fail.
        $this->assertSame(404, $this->code($responder->respond('POST', 'leads/1', array(), 'flaky')));
        $this->assertSame(200, $this->code($responder->respond('GET', 'leads', array(), 'flaky')));
        $this->assertSame(503, $this->code($responder->respond('post', '/leads/', array(), 'flaky')), 'Case and slashes do not matter, as before.');
    }

    public function test_the_other_scenarios_still_fail_every_request_the_same_way(): void
    {
        $responder = $this->responder();

        foreach (array('GET', 'POST') as $method) {
            foreach (array(1, 2, 3, 4) as $ignored) {
                $this->assertSame(500, $this->code($responder->respond($method, 'leads', array(), '500')));
            }
        }
        $this->assertInstanceOf(\WP_Error::class, $responder->respond('POST', 'leads', array(), 'timeout'));
        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options, 'They do not touch the counter.');
    }

    public function test_an_unknown_scenario_lists_flaky_among_the_valid_ones(): void
    {
        $response = $this->responder()->respond('GET', 'leads', array(), 'nope');

        $this->assertSame(400, $this->code($response));
        $this->assertStringContainsString('flaky', $response['body']);
    }

    public function test_normal_mode_does_not_count_anything(): void
    {
        $responder = $this->responder();

        $this->assertSame(200, $this->code($this->post($responder, '')));
        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options);
    }
}
