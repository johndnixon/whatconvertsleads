<?php

/**
 * A form submission in demo mode ends up in the Leads list.
 *
 * Real Handler, Queue, Client, DemoResponder and LeadsService. WordPress's
 * hooks are made to run for real inside the test, so what the plugin registers
 * (the cache flush, the demo cleanup) is what gets exercised. Only HTTP, cron
 * and transients are faked.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Leads;

use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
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
final class DemoSubmissionsAppearTest extends TestCase
{

    private int $now;

    private Settings $settings;

    private InMemoryStore $queue_rows;

    /**
     * Callbacks added with add_action(), by hook name.
     *
     * @var array<string, array<int, callable>>
     */
    private array $listeners = array();

    /**
     * @var array<string, mixed>
     */
    private array $transients = array();

    /**
     * @var array<int, array{0: int, 1: string, 2: array<int, mixed>}>
     */
    private array $events = array();

    protected function setUp(): void
    {
        parent::setUp();

        $this->now        = gmmktime(12, 0, 0, 12, 17, 2026);
        $this->settings   = new Settings();
        $this->queue_rows = new InMemoryStore();

        // Hooks run for real.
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

        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything')));
    }

    private function client(): Client
    {
        return new Client($this->settings, new DemoResponder('', $this->now, new DemoLeads()));
    }

    /**
     * A leads service with its hooks registered, as the plugin does at start-up.
     */
    private function service(): LeadsService
    {
        $service = new LeadsService($this->client(), $this->settings, $this->now);
        $service->register();

        return $service;
    }

    private function handler(): Handler
    {
        return new Handler(
            $this->client(),
            new Queue($this->client(), $this->queue_rows, $this->settings, $this->now),
            new RateLimiter($this->now)
        );
    }

    /**
     * @param array<string, mixed> $over Values to change.
     * @return array<string, mixed>
     */
    private function form(array $over = array()): array
    {
        return array_merge(
            array(
                'name'    => 'Ada Lovelace',
                'email'   => 'ada@example.com',
                'phone'   => '+44 20 7946 0958',
                'message' => 'Hello there',
            ),
            $over
        );
    }

    // ---- the point of it all --------------------------------------------------------

    public function test_a_form_submission_shows_up_at_the_top_of_the_leads_table(): void
    {
        $service = $this->service();
        $this->assertSame(28, $service->get_page()['total_leads']);

        $result = $this->handler()->submit($this->form(), '203.0.113.7');
        $this->assertSame(Handler::STATUS_SENT, $result['status']);

        $page = $service->get_page();
        $this->assertSame(29, $page['total_leads']);
        $this->assertSame(
            array(
                'lead_id'      => 920001,
                'date_created' => '2026-12-17T12:00:00Z',
                'lead_type'    => 'Web Form',
                'lead_source'  => '(direct)',
                'lead_status'  => 'Unique',
            ),
            $page['leads'][0]
        );
        $this->assertFalse($page['cache']['hit'], 'The cache was cleared, so this is a fresh read.');
    }

    public function test_the_cache_is_cleared_by_the_hook_and_not_by_luck(): void
    {
        // A service that never registered its hooks, like one that was not wired up.
        $service = new LeadsService($this->client(), $this->settings, $this->now);
        $service->get_page();

        $this->handler()->submit($this->form(), '203.0.113.7');

        $stale = $service->get_page();
        $this->assertSame(28, $stale['total_leads'], 'Without the hook the old page stays cached.');
        $this->assertTrue($stale['cache']['hit']);
    }

    public function test_several_submissions_all_show_up_with_their_own_ids(): void
    {
        $service = $this->service();

        foreach (array('203.0.113.7', '203.0.113.8', '203.0.113.9') as $visitor) {
            $this->handler()->submit($this->form(), $visitor);
        }

        $page = $service->get_page();
        $this->assertSame(31, $page['total_leads']);
        $this->assertSame(array(920003, 920002, 920001), array_slice(array_column($page['leads'], 'lead_id'), 0, 3));
    }

    public function test_the_second_page_of_the_table_still_works_with_new_leads(): void
    {
        $service = $this->service();
        $this->handler()->submit($this->form(), '203.0.113.7');

        $first  = $service->get_page();
        $second = $service->get_page(array('page_number' => 2));

        $this->assertSame(29, $first['total_leads']);
        $this->assertCount(25, $first['leads']);
        $this->assertCount(4, $second['leads']);
        $ids = array_merge(array_column($first['leads'], 'lead_id'), array_column($second['leads'], 'lead_id'));
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_nothing_the_visitor_typed_reaches_the_table_or_the_database(): void
    {
        $service = $this->service();
        $this->handler()->submit($this->form(), '203.0.113.7');

        $shown  = (string) json_encode($service->get_page());
        $stored = (string) json_encode($this->options);

        foreach (array('ada@example.com', 'Ada Lovelace', 'Hello there', '+442079460958') as $secret) {
            $this->assertStringNotContainsString($secret, $shown);
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    // ---- retries --------------------------------------------------------------------

    public function test_a_submission_that_fails_for_now_appears_only_once_the_retry_goes_through(): void
    {
        $service = $this->service();
        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN . '_500', 'api_secret' => 'anything')));

        $result = $this->handler()->submit($this->form(), '203.0.113.7');

        $this->assertSame(Handler::STATUS_QUEUED, $result['status']);

        // The demo service recovers (the failing key would fail the table too).
        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything')));
        $this->assertSame(28, $service->get_page()['total_leads'], 'Not in the table while it is waiting.');

        $id      = (int) array_key_first($this->queue_rows->rows);
        $outcome = (new Queue($this->client(), $this->queue_rows, $this->settings, $this->now))->process($id);

        $this->assertSame(Queue::RESULT_SENT, $outcome);
        $page = $service->get_page();
        $this->assertSame(29, $page['total_leads']);
        $this->assertSame(920001, $page['leads'][0]['lead_id']);
        $this->assertSame(array(), $this->queue_rows->rows);
    }

    public function test_a_submission_the_demo_api_refuses_never_appears(): void
    {
        $service = $this->service();
        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN . '_400', 'api_secret' => 'anything')));

        $this->handler()->submit($this->form(), '203.0.113.7');

        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything')));
        $this->assertSame(28, $service->get_page()['total_leads']);
    }

    public function test_the_created_announcement_is_made_for_a_success_and_never_for_a_failure(): void
    {
        $announced = 0;
        $this->listeners['whatcleads_lead_created'][] = static function () use (&$announced): void {
            ++$announced;
        };

        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN . '_500', 'api_secret' => 'anything')));
        $this->assertInstanceOf(\WP_Error::class, $this->client()->create_lead(array('email_address' => 'ada@example.com')));
        $this->assertSame(0, $announced);

        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => 'anything')));
        $this->assertIsArray($this->client()->create_lead(array('email_address' => 'ada@example.com')));
        $this->assertSame(1, $announced);
    }

    public function test_a_bot_never_appears(): void
    {
        $service = $this->service();

        $this->handler()->submit($this->form(array('whatcleads_website' => 'http://spam.example')), '203.0.113.7');

        $this->assertSame(28, $service->get_page()['total_leads']);
    }

    // ---- disconnecting ---------------------------------------------------------------

    public function test_disconnecting_removes_the_demo_leads_from_the_table_and_the_database(): void
    {
        $service = $this->service();
        (new DemoLeads())->register();
        $this->handler()->submit($this->form(), '203.0.113.7');
        $this->assertSame(29, $service->get_page()['total_leads']);

        do_action('whatcleads_disconnected');

        $this->assertArrayNotHasKey(DemoLeads::OPTION, $this->options);
        $this->assertSame(28, $service->get_page()['total_leads']);
    }

    // ---- not in demo mode ---------------------------------------------------------------

    public function test_outside_demo_mode_nothing_is_kept_here(): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => 'token123', 'api_secret' => 'secret456')));
        Functions\when('wp_remote_request')->justReturn(
            array(
                'response' => array('code' => 200, 'message' => ''),
                'body'     => '{"lead_id": 5001}',
                'headers'  => array(),
            )
        );

        $result = $this->handler()->submit($this->form(), '203.0.113.7');

        $this->assertSame(Handler::STATUS_SENT, $result['status']);
        $this->assertArrayNotHasKey(DemoLeads::OPTION, $this->options);
    }

    public function test_the_client_keeps_demo_leads_without_being_given_a_store(): void
    {
        // The plugin builds Client with only the settings. This is that wiring.
        $client = new Client($this->settings);

        $this->assertIsArray($client->create_lead(array('email_address' => 'ada@example.com')));

        $week = $client->get_leads(
            array(
                'start_date' => gmdate('Y-m-d', time() - 86400),
                'end_date'   => gmdate('Y-m-d', time() + 86400),
            )
        );
        $this->assertIsArray($week);
        $this->assertContains(920001, array_column($week['leads'], 'lead_id'));
    }
}
