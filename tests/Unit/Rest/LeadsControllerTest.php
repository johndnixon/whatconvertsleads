<?php

/**
 * Tests for the leads REST controller.
 *
 * Uses the real LeadsService, Client and Settings, with the HTTP layer mocked
 * and transients faked, so nothing touches WordPress or the network.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Rest;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Rest\LeadsController;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class LeadsControllerTest extends TestCase
{

    private const TOKEN  = 'tok123';
    private const SECRET = 's3cr3t-value-1234';

    private int $now;

    private Settings $settings;

    private LeadsController $controller;

    /**
     * @var array<string, mixed>
     */
    private array $transients = array();

    /**
     * URLs the mocked HTTP layer received.
     *
     * @var array<int, string>
     */
    private array $requests = array();

    protected function setUp(): void
    {
        parent::setUp();

        $this->now        = gmmktime(12, 0, 0, 12, 17, 2026);
        $this->transients = array();
        $this->requests   = array();
        $this->settings   = new Settings();

        Functions\when('get_transient')->alias(fn(string $name) => $this->transients[$name] ?? false);
        Functions\when('set_transient')->alias(
            function (string $name, $value): bool {
                $this->transients[$name] = $value;

                return true;
            }
        );
        Functions\when('delete_transient')->justReturn(true);

        $this->assertTrue($this->settings->update(array('api_token' => self::TOKEN, 'api_secret' => self::SECRET)));
        $this->controller = $this->controller();
    }

    // ---------------------------------------------------------------------
    // Registration and permission
    // ---------------------------------------------------------------------

    public function test_register_hooks_the_route_into_rest_api_init(): void
    {
        Actions\expectAdded('rest_api_init')->once()->with(array($this->controller, 'register_routes'));

        $this->controller->register();
    }

    public function test_the_route_is_a_get_in_the_plugins_namespace_with_a_permission_check(): void
    {
        Functions\expect('register_rest_route')
            ->once()
            ->andReturnUsing(
                function (string $namespace, string $route, array $args): bool {
                    $this->assertSame('whatconvertsleads/v1', $namespace);
                    $this->assertSame('/leads', $route);
                    $this->assertSame('GET', $args['methods']);
                    $this->assertSame(array($this->controller, 'check_permission'), $args['permission_callback']);
                    $this->assertIsCallable($args['callback']);
                    $this->assertSame(
                        array('start_date', 'end_date', 'page_number', 'leads_per_page', 'refresh'),
                        array_keys($args['args'])
                    );
                    $this->assertSame('boolean', $args['args']['refresh']['type']);
                    $this->assertFalse($args['args']['refresh']['default']);

                    return true;
                }
            );

        $this->controller->register_routes();
    }

    public function test_administrators_are_allowed(): void
    {
        Functions\expect('current_user_can')->once()->with('manage_options')->andReturn(true);

        $this->assertTrue($this->controller->check_permission());
    }

    public function test_everyone_else_is_refused_with_the_status_wordpress_would_use(): void
    {
        Functions\expect('current_user_can')->once()->with('manage_options')->andReturn(false);
        Functions\when('rest_authorization_required_code')->justReturn(403);

        $result = $this->controller->check_permission();

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('rest_forbidden', $result->get_error_code());
        $this->assertSame(array('status' => 403), $result->get_error_data());
    }

    // ---------------------------------------------------------------------
    // Reading leads
    // ---------------------------------------------------------------------

    public function test_with_no_choices_it_returns_the_default_week(): void
    {
        $this->api_answers($this->api_page(3));

        $result = $this->controller->get_leads($this->request());

        $this->assertSame(array('start_date' => '2026-12-11', 'end_date' => '2026-12-17'), $result['range']);
        $this->assertCount(3, $result['leads']);
        $this->assertSame(3, $result['total_leads']);
        $this->assertFalse($result['cache']['hit']);
    }

    public function test_the_request_values_reach_the_api(): void
    {
        $this->api_answers($this->api_page(0));

        $this->controller->get_leads(
            $this->request(
                array(
                    'start_date'     => '2026-11-01',
                    'end_date'       => '2026-11-30',
                    'page_number'    => '2',
                    'leads_per_page' => '10',
                )
            )
        );

        parse_str((string) parse_url($this->requests[0], PHP_URL_QUERY), $query);
        $this->assertSame(
            array(
                'start_date'     => '2026-11-01T00:00:00Z',
                'end_date'       => '2026-11-30T23:59:59Z',
                'leads_per_page' => '10',
                'page_number'    => '2',
            ),
            $query
        );
    }

    public function test_the_second_identical_request_is_served_from_the_cache(): void
    {
        $this->api_answers($this->api_page(2));

        $this->controller->get_leads($this->request());
        $second = $this->controller->get_leads($this->request());

        $this->assertCount(1, $this->requests);
        $this->assertTrue($second['cache']['hit']);
    }

    /**
     * @dataProvider refresh_provider
     *
     * @param mixed $value  The refresh parameter.
     * @param bool  $bypass Whether the cache should be skipped.
     */
    public function test_refresh_skips_the_cache_only_when_it_is_truly_on($value, bool $bypass): void
    {
        $this->api_answers($this->api_page(2));
        $this->controller->get_leads($this->request());

        $result = $this->controller->get_leads($this->request(array('refresh' => $value)));

        $this->assertSame($bypass ? 2 : 1, count($this->requests));
        $this->assertSame(! $bypass, $result['cache']['hit']);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function refresh_provider(): array
    {
        return array(
            'true'       => array(true, true),
            'text true'  => array('true', true),
            'text 1'     => array('1', true),
            'false'      => array(false, false),
            'text false' => array('false', false),
            'text 0'     => array('0', false),
            'empty'      => array('', false),
            'not sent'   => array(null, false),
            'nonsense'   => array('maybe', false),
        );
    }

    // ---------------------------------------------------------------------
    // Failures
    // ---------------------------------------------------------------------

    public function test_a_bad_request_is_a_400_that_names_the_field(): void
    {
        Functions\expect('wp_remote_request')->never();

        $result = $this->controller->get_leads($this->request(array('start_date' => 'yesterday')));

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('whatcleads_invalid_leads_query', $result->get_error_code());
        $this->assertSame(array('status' => 400, 'field' => 'start_date'), $result->get_error_data());
    }

    /**
     * @dataProvider failure_provider
     *
     * @param string $scenario  Demo scenario that fails.
     * @param string $code      Error code.
     * @param int    $status    HTTP status we answer with.
     * @param bool   $retryable Whether trying again later could help.
     */
    public function test_each_way_whatconverts_can_fail_gets_a_status_of_our_own(string $scenario, string $code, int $status, bool $retryable): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => 'whatcleads_demo_' . $scenario, 'api_secret' => self::SECRET)));

        $result = $this->controller()->get_leads($this->request());

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame($code, $result->get_error_code());
        $this->assertSame(array('status' => $status, 'retryable' => $retryable), $result->get_error_data());
        $this->assertNotSame('', $result->get_error_message());
    }

    /**
     * @return array<string, array{string, string, int, bool}>
     */
    public static function failure_provider(): array
    {
        return array(
            'wrong credentials' => array('401', Client::ERROR_AUTH_FAILED, 502, false),
            'rate limited'      => array('429', Client::ERROR_RATE_LIMITED, 429, true),
            'server error'      => array('500', Client::ERROR_SERVER, 502, true),
            'rejected request'  => array('400', Client::ERROR_REJECTED, 502, false),
            'timeout'           => array('timeout', Client::ERROR_TIMEOUT, 504, true),
        );
    }

    public function test_a_whatconverts_401_is_never_passed_on_as_our_own_401(): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => 'whatcleads_demo_401', 'api_secret' => self::SECRET)));

        $result = $this->controller()->get_leads($this->request());

        $this->assertNotContains($result->get_error_data()['status'], array(401, 403), 'The admin\'s own session is fine; only WhatConverts said no.');
    }

    public function test_no_credentials_is_a_400_that_the_screen_can_turn_into_a_link_to_settings(): void
    {
        $this->settings->clear();
        Functions\expect('wp_remote_request')->never();

        $result = $this->controller()->get_leads($this->request());

        $this->assertSame(Client::ERROR_NOT_CONFIGURED, $result->get_error_code());
        $this->assertSame(400, $result->get_error_data()['status']);
    }

    public function test_the_apis_own_error_text_is_not_passed_on(): void
    {
        $this->api_answers(
            array(
                'response' => array('code' => 500, 'message' => 'Error'),
                'body'     => '{"error_message": "Internal detail: db-host-17 refused"}',
            )
        );

        $result = $this->controller->get_leads($this->request());

        $this->assertSame(array('status', 'retryable'), array_keys($result->get_error_data()));
        $this->assertArrayNotHasKey('api_message', $result->get_error_data());
    }

    public function test_a_failure_leaves_nothing_cached(): void
    {
        $this->api_answers(
            array(
                'response' => array('code' => 500, 'message' => 'Error'),
                'body'     => '{"error_message": "Down"}',
            )
        );

        $this->controller->get_leads($this->request());

        $this->assertSame(array(), $this->transients);
    }

    public function test_the_secret_never_appears_in_a_response_or_an_error(): void
    {
        $this->api_answers($this->api_page(2));
        $ok = $this->controller->get_leads($this->request());

        $this->assertTrue($this->settings->update(array('api_token' => 'whatcleads_demo_401', 'api_secret' => self::SECRET)));
        $failed = $this->controller()->get_leads($this->request());

        foreach (array($ok, array($failed->errors, $failed->error_data)) as $output) {
            $this->assertStringNotContainsString(self::SECRET, (string) json_encode($output));
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function controller(): LeadsController
    {
        $client = new Client($this->settings, new DemoResponder('', $this->now));

        return new LeadsController(new LeadsService($client, $this->settings, $this->now));
    }

    /**
     * A GET /leads request. Null values are left out, like parameters not sent.
     *
     * @param array<string, mixed> $params Query parameters.
     */
    private function request(array $params = array()): \WP_REST_Request
    {
        $request = new \WP_REST_Request('GET', '/whatconvertsleads/v1/leads');

        foreach ($params as $name => $value) {
            if (null !== $value) {
                $request->set_param($name, $value);
            }
        }

        return $request;
    }

    /**
     * Makes wp_remote_request() answer with the given response and record the URL.
     *
     * @param array<string, mixed> $response What WordPress would return.
     */
    private function api_answers(array $response): void
    {
        Functions\when('wp_remote_request')->alias(
            function (string $url) use ($response) {
                $this->requests[] = $url;

                return $response;
            }
        );
    }

    /**
     * A successful page with a number of leads.
     *
     * @param int $count How many leads.
     * @return array<string, mixed>
     */
    private function api_page(int $count): array
    {
        $leads = array();

        for ($i = 1; $i <= $count; $i++) {
            $leads[] = array(
                'lead_id'      => $i,
                'lead_type'    => 'Web Form',
                'lead_status'  => 'Unique',
                'lead_source'  => 'google',
                'date_created' => '2026-12-16T09:30:00Z',
            );
        }

        return array(
            'response' => array('code' => 200, 'message' => 'OK'),
            'body'     => (string) json_encode(
                array(
                    'page_number'    => 1,
                    'leads_per_page' => 25,
                    'total_pages'    => $count ? 1 : 0,
                    'total_leads'    => $count,
                    'leads'          => $leads,
                )
            ),
        );
    }
}
