<?php

/**
 * The demo walk-through: send the form with the "flaky" key, watch it wait in
 * the retry queue, fail once more on the first retry, and appear in the Leads
 * table after the second retry.
 *
 * Real Handler, Queue, Client, DemoResponder and LeadsService. Only cron,
 * transients, the table and the clock are faked.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Leads;

use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Api\DemoFailures;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Settings;
use WHATCLEADS\Submissions\Handler;
use WHATCLEADS\Submissions\Queue;
use WHATCLEADS\Submissions\RateLimiter;
use WHATCLEADS\Tests\Unit\Submissions\InMemoryStore;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @coversNothing
 */
final class DemoRetryWalkthroughTest extends TestCase
{

    private int $now;

    private Settings $settings;

    private InMemoryStore $rows;

    /**
     * @var array<string, array<int, callable>>
     */
    private array $listeners = array();

    /**
     * @var array<string, mixed>
     */
    private array $transients = array();

    /**
     * Cron events asked for: time, hook and arguments.
     *
     * @var array<int, array{0: int, 1: string, 2: array<int, mixed>}>
     */
    private array $events = array();

    protected function setUp(): void
    {
        parent::setUp();

        $this->now      = gmmktime(12, 0, 0, 12, 17, 2026);
        $this->settings = new Settings();
        $this->rows     = new InMemoryStore();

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
        Functions\when('sanitize_text_field')->alias(
            static fn($value): string => trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $value)))
        );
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
        Functions\when('wp_schedule_single_event')->alias(
            function (int $time, string $hook, array $args = array()): bool {
                $this->events[] = array($time, $hook, $args);

                return true;
            }
        );

        $this->assertTrue($this->settings->update(array('api_token' => 'whatcleads_demo_flaky', 'api_secret' => 'anything')));
    }

    private function client(): Client
    {
        return new Client($this->settings, new DemoResponder('', $this->now, new DemoLeads(), new DemoFailures()));
    }

    private function queue(int $now): Queue
    {
        return new Queue($this->client(), $this->rows, $this->settings, $now);
    }

    public function test_the_form_fails_twice_in_the_background_and_then_the_lead_appears(): void
    {
        $service = new LeadsService($this->client(), $this->settings, $this->now);
        $service->register();
        $this->assertSame(28, $service->get_page()['total_leads']);

        // 1. The visitor sends the form. The first try fails, so it is queued.
        $handler = new Handler($this->client(), $this->queue($this->now), new RateLimiter($this->now));
        $result  = $handler->submit(
            array('name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'phone' => '+44 20 7946 0958', 'message' => 'Hi'),
            '203.0.113.7'
        );
        $this->assertSame(Handler::STATUS_QUEUED, $result['status']);
        $this->assertCount(1, $this->rows->rows);
        $this->assertCount(1, $this->events, 'One retry is booked.');
        $this->assertSame($this->now + Queue::DEMO_DELAY, $this->events[0][0], 'It is booked a few seconds ahead, so it can be watched.');
        $this->assertSame(28, $service->get_page()['total_leads'], 'Nothing in the table yet.');

        // 2. The first retry runs and fails again.
        $id = (int) $this->events[0][2][0];
        $this->assertSame(Queue::RESULT_RETRY, $this->queue($this->now + 5)->process($id));
        $this->assertCount(2, $this->events, 'Another retry is booked.');
        $this->assertSame(28, $service->get_page()['total_leads']);

        // 3. The second retry works. The row leaves the queue and the lead is listed.
        $this->assertSame(Queue::RESULT_SENT, $this->queue($this->now + 10)->process($id));
        $this->assertSame(array(), $this->rows->rows);

        $page = $service->get_page();
        $this->assertSame(29, $page['total_leads']);
        $this->assertSame(920001, $page['leads'][0]['lead_id']);
        $this->assertSame('Web Form', $page['leads'][0]['lead_type']);
    }

    public function test_a_second_submission_goes_through_the_same_three_steps(): void
    {
        $handler = new Handler($this->client(), $this->queue($this->now), new RateLimiter($this->now));
        $input   = array('name' => 'Ada Lovelace', 'email' => 'ada@example.com');

        $handler->submit($input, '203.0.113.7');
        $first = (int) $this->events[0][2][0];
        $this->queue($this->now + 5)->process($first);
        $this->assertSame(Queue::RESULT_SENT, $this->queue($this->now + 10)->process($first));

        $handler->submit($input, '203.0.113.8');
        $second = (int) array_key_last($this->rows->rows);
        $this->assertNotSame($first, $second);
        $this->assertSame(Queue::RESULT_RETRY, $this->queue($this->now + 15)->process($second));
        $this->assertSame(Queue::RESULT_SENT, $this->queue($this->now + 20)->process($second));
    }

    public function test_the_demo_key_is_accepted_as_a_demo_key(): void
    {
        $this->assertTrue($this->settings->is_demo_mode());
        $this->assertSame('flaky', $this->settings->get_demo_scenario());
    }

    public function test_the_client_calls_it_a_temporary_failure_worth_retrying(): void
    {
        $error = $this->client()->create_lead(array('email_address' => 'ada@example.com'));

        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame(Client::ERROR_SERVER, $error->get_error_code());
        $this->assertTrue(Client::is_retryable($error));
    }

    public function test_a_client_built_the_way_the_plugin_builds_it_has_the_counter(): void
    {
        // No responder given: the client makes its own, as it does in the plugin.
        $client = new Client($this->settings);
        $lead   = array('email_address' => 'ada@example.com');

        $this->assertInstanceOf(\WP_Error::class, $client->create_lead($lead));
        $this->assertInstanceOf(\WP_Error::class, $client->create_lead($lead));
        $this->assertIsArray($client->create_lead($lead));
    }

    public function test_disconnecting_starts_the_count_again(): void
    {
        (new DemoFailures())->register();
        $this->client()->create_lead(array('email_address' => 'ada@example.com'));
        $this->assertArrayHasKey(DemoFailures::OPTION, $this->options);

        do_action('whatcleads_disconnected');

        $this->assertArrayNotHasKey(DemoFailures::OPTION, $this->options);
    }
}
