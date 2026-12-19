<?php

/**
 * Tests for the demo responder: the sample-data stand-in for the WhatConverts API.
 *
 * These use the real files in demo-data/ with a fixed clock (17 December 2026,
 * 12:00 UTC), so "days ago" resolves to the same dates on every run.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Api;

use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Tests\Unit\TestCase;

final class DemoResponderTest extends TestCase
{

    private const DAY = 86400;

    /**
     * Fixed "now": 2026-12-17 12:00:00 UTC.
     */
    private int $now;

    /**
     * Scratch folders made by a test, removed in tearDown().
     *
     * @var string[]
     */
    private array $scratch_dirs = array();

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = gmmktime(12, 0, 0, 12, 17, 2026);
    }

    protected function tearDown(): void
    {
        foreach ($this->scratch_dirs as $dir) {
            foreach ((array) glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Response shape
    // ---------------------------------------------------------------------

    public function test_responses_have_the_shape_wordpress_returns(): void
    {
        $response = $this->responder()->respond('GET', 'leads', $this->last_seven_days());

        $this->assertSame(200, $response['response']['code']);
        $this->assertArrayHasKey('message', $response['response']);
        $this->assertSame('application/json; charset=utf-8', $response['headers']['content-type']);
        $this->assertIsString($response['body']);
        $this->assertIsArray(json_decode($response['body'], true));
    }

    // ---------------------------------------------------------------------
    // Listing leads: dates
    // ---------------------------------------------------------------------

    public function test_with_no_dates_only_today_is_returned_like_the_real_api(): void
    {
        $body = $this->get_ok(array());

        // The sample data has nothing from today.
        $this->assertSame(0, $body['total_leads']);
        $this->assertSame(0, $body['total_pages']);
        $this->assertSame(array(), $body['leads']);
        $this->assertSame(1, $body['page_number']);
        $this->assertSame(25, $body['leads_per_page']);
    }

    public function test_the_last_seven_days_returns_exactly_the_leads_from_those_days(): void
    {
        $expected = $this->fixture_within_days(7);
        $body     = $this->get_ok($this->last_seven_days());

        $this->assertGreaterThan(25, count($expected), 'The sample data should be large enough to need a second page.');
        $this->assertSame(count($expected), $body['total_leads']);
        $this->assertCount(25, $body['leads']);
    }

    public function test_dates_are_worked_out_from_days_ago_and_time_in_utc(): void
    {
        $first    = $this->fixture()[0];
        $expected = gmdate('Y-m-d', $this->now - $first['days_ago'] * self::DAY) . 'T' . $first['time'] . 'Z';

        $lead = $this->get_ok($this->last_seven_days())['leads'][0];

        $this->assertSame($first['lead_id'], $lead['lead_id']);
        $this->assertSame($expected, $lead['date_created']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $lead['date_created']);
    }

    public function test_a_start_date_leaves_out_older_leads(): void
    {
        $body = $this->get_ok(
            array(
                'start_date' => '2026-12-11',
                'end_date'   => '2026-12-17',
            )
        );

        $this->assertSame(count($this->fixture_within_days(6)), $body['total_leads']);
    }

    public function test_a_date_only_end_date_includes_that_whole_day(): void
    {
        $body = $this->get_ok(
            array(
                'start_date' => '2026-12-10',
                'end_date'   => '2026-12-16',
            )
        );

        $this->assertSame(count($this->fixture_within_days(7)), $body['total_leads'], 'Leads late on the 16th must still be included.');
    }

    public function test_a_full_date_and_time_is_accepted_and_exact(): void
    {
        $body = $this->get_ok(
            array(
                'start_date' => '2026-12-16T00:00:00Z',
                'end_date'   => '2026-12-16T00:00:00Z',
            )
        );

        $this->assertSame(0, $body['total_leads']);
    }

    public function test_the_date_range_limit_is_four_hundred_days_counting_both_ends(): void
    {
        $this->assertSame(
            200,
            $this->respond(
                array(
                    'start_date' => '2025-11-13',
                    'end_date'   => '2026-12-17',
                )
            )['response']['code']
        );

        $this->assertSame(
            400,
            $this->respond(
                array(
                    'start_date' => '2025-11-12',
                    'end_date'   => '2026-12-17',
                )
            )['response']['code']
        );
    }

    public function test_a_lead_is_never_placed_in_the_future(): void
    {
        $dir = $this->scratch_data(
            array(
                'leads.json' => array(
                    'profile' => array(),
                    'leads'   => array(
                        array(
                            'lead_id'     => 1,
                            'days_ago'    => 0,
                            'time'        => '23:00:00',
                            'lead_type'   => 'Web Form',
                            'lead_status' => 'Unique',
                        ),
                    ),
                ),
            )
        );

        // "Today at 23:00" is later than the fixed 12:00, so it moves back a day.
        $body = $this->decode(
            (new DemoResponder($dir, $this->now))->respond(
                'GET',
                'leads',
                array(
                    'start_date' => '2026-12-16',
                    'end_date'   => '2026-12-17',
                )
            )
        );

        $this->assertSame('2026-12-16T23:00:00Z', $body['leads'][0]['date_created']);
    }

    // ---------------------------------------------------------------------
    // Listing leads: pagination
    // ---------------------------------------------------------------------

    public function test_walking_every_page_returns_every_lead_once_in_order(): void
    {
        $expected = array_column($this->fixture_within_days(7), 'lead_id');
        $seen     = array();
        $page     = 1;

        do {
            $body = $this->get_ok($this->last_seven_days() + array('page_number' => $page));
            $seen = array_merge($seen, array_column($body['leads'], 'lead_id'));
            ++$page;
        } while ($page <= $body['total_pages']);

        $this->assertGreaterThanOrEqual(2, $body['total_pages']);
        $this->assertSame($expected, $seen, 'No gaps, no repeats, newest first.');
    }

    public function test_the_last_page_holds_the_remainder(): void
    {
        $total = count($this->fixture_within_days(7));
        $pages = (int) ceil($total / 25);

        $body = $this->get_ok($this->last_seven_days() + array('page_number' => $pages));

        $this->assertSame($pages, $body['total_pages']);
        $this->assertCount($total - 25 * ($pages - 1), $body['leads']);
    }

    public function test_a_page_past_the_end_is_empty_but_keeps_the_totals(): void
    {
        $total = count($this->fixture_within_days(7));

        $body = $this->get_ok($this->last_seven_days() + array('page_number' => 99));

        $this->assertSame(array(), $body['leads']);
        $this->assertSame(99, $body['page_number']);
        $this->assertSame($total, $body['total_leads']);
        $this->assertSame((int) ceil($total / 25), $body['total_pages']);
    }

    public function test_the_page_size_can_be_changed_and_numbers_may_arrive_as_strings(): void
    {
        $total = count($this->fixture_within_days(7));

        $body = $this->get_ok(
            $this->last_seven_days() + array(
                'leads_per_page' => '5',
                'page_number'    => '2',
            )
        );

        $this->assertSame(5, $body['leads_per_page']);
        $this->assertSame(2, $body['page_number']);
        $this->assertSame((int) ceil($total / 5), $body['total_pages']);
        $this->assertCount(5, $body['leads']);
        $this->assertSame(
            array_column(array_slice($this->fixture_within_days(7), 5, 5), 'lead_id'),
            array_column($body['leads'], 'lead_id')
        );
    }

    public function test_a_wide_range_spans_several_pages(): void
    {
        $body = $this->get_ok(
            array(
                'start_date' => '2025-11-13',
                'end_date'   => '2026-12-17',
            )
        );

        $this->assertSame(count($this->fixture()), $body['total_leads']);
        $this->assertSame((int) ceil(count($this->fixture()) / 25), $body['total_pages']);
        $this->assertGreaterThanOrEqual(3, $body['total_pages']);
    }

    public function test_the_page_size_can_be_as_large_as_the_documented_maximum(): void
    {
        $body = $this->get_ok(
            array(
                'start_date'     => '2025-11-13',
                'end_date'       => '2026-12-17',
                'leads_per_page' => 2500,
            )
        );

        $this->assertSame(1, $body['total_pages']);
        $this->assertCount(count($this->fixture()), $body['leads']);
    }

    // ---------------------------------------------------------------------
    // Listing leads: order and filters
    // ---------------------------------------------------------------------

    public function test_newest_first_is_the_default_and_asc_reverses_it(): void
    {
        $desc = array_column($this->get_ok($this->last_seven_days())['leads'], 'date_created');
        $asc  = array_column($this->get_ok($this->last_seven_days() + array('order' => 'asc'))['leads'], 'date_created');

        $sorted = $desc;
        rsort($sorted);
        $this->assertSame($sorted, $desc);

        $sorted = $asc;
        sort($sorted);
        $this->assertSame($sorted, $asc);
        $this->assertLessThan(end($desc), $asc[0]);
    }

    public function test_leads_can_be_filtered_by_type(): void
    {
        $expected = array_filter(
            $this->fixture_within_days(7),
            static fn(array $lead): bool => 'Web Form' === $lead['lead_type']
        );

        $body = $this->get_ok($this->last_seven_days() + array('lead_type' => 'web_form'));

        $this->assertSame(count($expected), $body['total_leads']);
        $this->assertSame(array('Web Form'), array_values(array_unique(array_column($body['leads'], 'lead_type'))));
    }

    public function test_leads_can_be_filtered_by_repeat_or_unique(): void
    {
        $expected = array_filter(
            $this->fixture_within_days(7),
            static fn(array $lead): bool => 'Repeat' === $lead['lead_status']
        );

        $body = $this->get_ok($this->last_seven_days() + array('lead_status' => 'repeat'));

        $this->assertGreaterThan(0, count($expected));
        $this->assertSame(count($expected), $body['total_leads']);
        $this->assertSame(array('Repeat'), array_values(array_unique(array_column($body['leads'], 'lead_status'))));
    }

    // ---------------------------------------------------------------------
    // Listing leads: what a lead looks like
    // ---------------------------------------------------------------------

    public function test_a_lead_has_the_documented_fields_in_the_documented_order(): void
    {
        $lead = $this->get_ok($this->last_seven_days())['leads'][0];

        $this->assertSame(
            array('account_id', 'profile_id', 'profile', 'lead_id', 'user_id', 'lead_type', 'lead_status', 'date_created'),
            array_slice(array_keys($lead), 0, 8)
        );
        $this->assertSame(100001, $lead['account_id']);
        $this->assertSame($lead['date_created'], $lead['last_updated']);
    }

    public function test_the_helper_fields_in_the_data_file_never_reach_the_caller(): void
    {
        foreach ($this->get_ok($this->last_seven_days())['leads'] as $lead) {
            $this->assertArrayNotHasKey('days_ago', $lead);
            $this->assertArrayNotHasKey('time', $lead);
        }
    }

	// ---------------------------------------------------------------------
	// Listing leads: bad requests
	// ---------------------------------------------------------------------

    /**
     * @dataProvider invalid_list_params_provider
     *
     * @param array<string, mixed> $params  Query args.
     * @param string               $message Text the error should include.
     */
    public function test_bad_list_parameters_are_rejected_with_a_message(array $params, string $message): void
    {
        $response = $this->respond($params);

        $this->assertSame(400, $response['response']['code']);
        $this->assertStringContainsString($message, $this->decode($response)['error_message']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid_list_params_provider(): array
    {
        return array(
            'range over 400 days'   => array(
                array(
                    'start_date' => '2025-01-01',
                    'end_date'   => '2026-12-17',
                ),
                'up to 400 days',
            ),
            'end before start'      => array(
                array(
                    'start_date' => '2026-12-17',
                    'end_date'   => '2026-12-10',
                ),
                'before the start_date',
            ),
            'a date that is not real' => array(array('start_date' => '2026-02-31'), 'start_date'),
            'words for a date'      => array(array('end_date' => 'tomorrow'), 'end_date'),
            'page size of zero'     => array(array('leads_per_page' => 0), 'leads_per_page'),
            'page size over 2500'   => array(array('leads_per_page' => 2501), 'leads_per_page'),
            'page size not a number' => array(array('leads_per_page' => 'abc'), 'leads_per_page'),
            'negative page size'    => array(array('leads_per_page' => '-5'), 'leads_per_page'),
            'page number of zero'   => array(array('page_number' => 0), 'page_number'),
            'unknown lead type'     => array(array('lead_type' => 'carrier_pigeon'), 'lead_type'),
            'unknown lead status'   => array(array('lead_status' => 'maybe'), 'lead_status'),
            'unknown order'         => array(array('order' => 'sideways'), 'order'),
        );
    }

    // ---------------------------------------------------------------------
    // Creating leads
    // ---------------------------------------------------------------------

    public function test_a_created_lead_comes_back_as_a_full_lead(): void
    {
        $response = $this->create($this->valid_lead());
        $lead     = $this->decode($response);

        $this->assertSame(200, $response['response']['code']);
        $this->assertSame(100001, $lead['account_id']);
        $this->assertSame(200001, $lead['profile_id']);
        $this->assertGreaterThanOrEqual(920000, $lead['lead_id']);
        $this->assertSame('Web Form', $lead['lead_type']);
        $this->assertSame('Unique', $lead['lead_status']);
        $this->assertFalse($lead['spam']);
        $this->assertFalse($lead['duplicate']);
        $this->assertSame('a@example.com', $lead['email_address']);
        $this->assertSame('a@example.com', $lead['contact_email_address']);
        $this->assertSame('+442079460018', $lead['phone_number']);
        $this->assertSame('+442079460018', $lead['contact_phone_number']);
        $this->assertSame(array('Message' => 'Hi'), $lead['additional_fields']);
        $this->assertSame($lead['date_created'], $lead['last_updated']);
    }

    public function test_a_created_lead_keeps_the_date_it_was_given_or_defaults_to_now(): void
    {
        $given = $this->decode($this->create($this->valid_lead()));
        $this->assertSame('2026-12-16T09:30:00Z', $given['date_created']);

        $default = $this->decode($this->create(array_diff_key($this->valid_lead(), array('date_created' => true))));
        $this->assertSame('2026-12-17T12:00:00Z', $default['date_created']);
    }

    public function test_fields_that_only_steer_the_request_are_not_echoed_back(): void
    {
        $lead = $this->decode(
            $this->create(
                $this->valid_lead() + array(
                    'form_name'         => 'Contact',
                    'wc_client_current' => 'cookie-value',
                    'profile_id'        => 999,
                )
            )
        );

        foreach (array('send_notification', 'form_name', 'wc_client_current') as $field) {
            $this->assertArrayNotHasKey($field, $lead);
        }
        $this->assertSame(200001, $lead['profile_id'], 'The profile comes from the account, not the request.');
    }

    public function test_the_same_submission_always_gets_the_same_lead_id(): void
    {
        $first  = $this->decode($this->create($this->valid_lead()))['lead_id'];
        $again  = $this->decode($this->create($this->valid_lead()))['lead_id'];
        $other  = $this->decode($this->create(array('email_address' => 'b@example.com') + $this->valid_lead()))['lead_id'];

        $this->assertSame($first, $again);
        $this->assertNotSame($first, $other);
    }

    public function test_a_created_lead_is_not_stored(): void
    {
        $before = $this->get_ok($this->last_seven_days())['total_leads'];

        $this->create($this->valid_lead());

        $this->assertSame($before, $this->get_ok($this->last_seven_days())['total_leads']);
    }

    /**
     * @dataProvider boolean_notification_provider
     *
     * @param mixed $value Value for send_notification.
     */
    public function test_send_notification_accepts_booleans_and_their_text_forms($value): void
    {
        $this->assertSame(200, $this->create(array_merge($this->valid_lead(), array('send_notification' => $value)))['response']['code']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function boolean_notification_provider(): array
    {
        return array(
            'text false' => array('false'),
            'text true'  => array('true'),
            'boolean'    => array(true),
        );
    }

    /**
     * @dataProvider invalid_create_params_provider
     *
     * @param array<string, mixed> $changes Changes to a valid lead; null removes a field.
     * @param string               $message Text the error should include.
     */
    public function test_bad_lead_fields_are_rejected_with_a_message(array $changes, string $message): void
    {
        $params = $this->valid_lead();

        foreach ($changes as $field => $value) {
            if (null === $value) {
                unset($params[$field]);
            } else {
                $params[$field] = $value;
            }
        }

        $response = $this->create($params);

        $this->assertSame(400, $response['response']['code']);
        $this->assertStringContainsString($message, $this->decode($response)['error_message']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid_create_params_provider(): array
    {
        return array(
            'no lead type'              => array(array('lead_type' => null), 'lead_type parameter is required'),
            'unknown lead type'         => array(array('lead_type' => 'nope'), 'lead_type'),
            'no send_notification'      => array(array('send_notification' => null), 'send_notification'),
            'send_notification is maybe' => array(array('send_notification' => 'maybe'), 'send_notification'),
            'send_notification is 1'    => array(array('send_notification' => '1'), 'send_notification'),
            'bad email'                 => array(array('email_address' => 'nope'), 'email_address'),
            'phone with punctuation'    => array(array('phone_number' => '(202) 555-0143'), 'E.164'),
            'phone without a plus'      => array(array('phone_number' => '12025550143'), 'E.164'),
            'phone starting +0'         => array(array('phone_number' => '+0123456789'), 'E.164'),
            'phone too short'           => array(array('phone_number' => '+1234'), 'E.164'),
            'phone too long'            => array(array('phone_number' => '+1234567890123456'), 'E.164'),
            'date without a time'       => array(array('date_created' => '2026-12-16'), 'date_created'),
            'date with an offset'       => array(array('date_created' => '2026-12-16T09:30:00+01:00'), 'date_created'),
            'additional fields as text' => array(array('additional_fields' => 'x'), 'additional_fields'),
        );
    }

    public function test_email_and_phone_are_optional(): void
    {
        $response = $this->create(
            array(
                'lead_type'         => 'web_form',
                'send_notification' => 'false',
            )
        );

        $this->assertSame(200, $response['response']['code']);
        $this->assertArrayNotHasKey('contact_email_address', $this->decode($response));
    }

	// ---------------------------------------------------------------------
	// Failure scenarios
	// ---------------------------------------------------------------------

    /**
     * @dataProvider scenario_status_provider
     *
     * @param string $scenario Scenario name.
     * @param int    $status   Status it should answer with.
     */
    public function test_each_scenario_fails_every_request_the_same_way(string $scenario, int $status): void
    {
        foreach (array(array('GET', 'leads'), array('POST', 'leads'), array('GET', 'anything/else')) as list($method, $path)) {
            $response = $this->responder()->respond($method, $path, array(), $scenario);

            $this->assertSame($status, $response['response']['code'], "$method $path");
            $this->assertNotSame('', $this->decode($response)['error_message']);
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function scenario_status_provider(): array
    {
        return array(
            '401' => array('401', 401),
            '429' => array('429', 429),
            '500' => array('500', 500),
            '400' => array('400', 400),
        );
    }

    public function test_the_401_scenario_uses_the_wording_of_the_live_api(): void
    {
        $response = $this->responder()->respond('GET', 'leads', array(), '401');

        $this->assertSame(array('error_message' => 'Authentication not provided.'), $this->decode($response));
    }

    public function test_the_timeout_scenario_is_a_wordpress_error_not_a_response(): void
    {
        $error = $this->responder()->respond('GET', 'leads', array(), 'timeout');

        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame('http_request_failed', $error->get_error_code());
        $this->assertStringContainsString('timed out', $error->get_error_message());
    }

    public function test_an_unknown_scenario_is_an_error_that_lists_the_valid_ones(): void
    {
        $response = $this->responder()->respond('GET', 'leads', array(), 'foo');
        $message  = $this->decode($response)['error_message'];

        $this->assertSame(400, $response['response']['code']);
        $this->assertStringContainsString('Unknown demo scenario "foo"', $message);
        $this->assertStringContainsString('401, 429, 500, 400, timeout', $message);
    }

	// ---------------------------------------------------------------------
	// Unsupported requests and broken data files
	// ---------------------------------------------------------------------

    /**
     * @dataProvider unsupported_request_provider
     *
     * @param string $method HTTP method.
     * @param string $path   Endpoint.
     */
    public function test_other_endpoints_and_methods_are_not_available(string $method, string $path): void
    {
        $this->assertSame(404, $this->responder()->respond($method, $path)['response']['code']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unsupported_request_provider(): array
    {
        return array(
            'accounts'       => array('GET', 'accounts'),
            'one lead'       => array('GET', 'leads/123'),
            'edit a lead'    => array('POST', 'leads/123'),
            'delete leads'   => array('DELETE', 'leads'),
        );
    }

    public function test_slashes_around_the_path_and_the_case_of_the_method_do_not_matter(): void
    {
        $response = $this->responder()->respond('get', '/leads/', $this->last_seven_days());

        $this->assertSame(200, $response['response']['code']);
    }

    public function test_missing_data_files_are_a_clear_error(): void
    {
        $error = (new DemoResponder('/nonexistent/folder/', $this->now))->respond('GET', 'leads');

        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame('whatcleads_demo_data_unreadable', $error->get_error_code());
        $this->assertStringContainsString('leads.json', $error->get_error_message());
    }

    public function test_a_data_file_that_is_not_valid_json_is_a_clear_error(): void
    {
        $dir = $this->scratch_data(array('leads.json' => '{ not json'));

        $error = (new DemoResponder($dir, $this->now))->respond('GET', 'leads');

        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame('whatcleads_demo_data_unreadable', $error->get_error_code());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function responder(): DemoResponder
    {
        return new DemoResponder('', $this->now);
    }

    /**
     * A GET /leads request.
     *
     * @param array<string, mixed> $params Query args.
     * @return array<string, mixed>
     */
    private function respond(array $params): array
    {
        $response = $this->responder()->respond('GET', 'leads', $params);

        $this->assertIsArray($response, 'Expected a response, not a WP_Error.');

        return $response;
    }

    /**
     * A GET /leads request that must succeed, returning the decoded body.
     *
     * @param array<string, mixed> $params Query args.
     * @return array<string, mixed>
     */
    private function get_ok(array $params): array
    {
        $response = $this->respond($params);

        $this->assertSame(200, $response['response']['code'], $response['body']);

        return $this->decode($response);
    }

    /**
     * A POST /leads request.
     *
     * @param array<string, mixed> $params Form fields.
     * @return array<string, mixed>
     */
    private function create(array $params): array
    {
        $response = $this->responder()->respond('POST', 'leads', $params);

        $this->assertIsArray($response, 'Expected a response, not a WP_Error.');

        return $response;
    }

    /**
     * @param array<string, mixed> $response A response from the responder.
     * @return array<string, mixed>
     */
    private function decode(array $response): array
    {
        $data = json_decode($response['body'], true);

        $this->assertIsArray($data);

        return $data;
    }

    /**
     * The seven days up to and including "today" (17 December).
     *
     * @return array<string, string>
     */
    private function last_seven_days(): array
    {
        return array(
            'start_date' => '2026-12-10',
            'end_date'   => '2026-12-17',
        );
    }

    /**
     * A complete, valid lead to send.
     *
     * @return array<string, mixed>
     */
    private function valid_lead(): array
    {
        return array(
            'lead_type'         => 'web_form',
            'send_notification' => 'false',
            'email_address'     => 'a@example.com',
            'phone_number'      => '+442079460018',
            'additional_fields' => array('Message' => 'Hi'),
            'date_created'      => '2026-12-16T09:30:00Z',
        );
    }

    /**
     * The sample leads exactly as stored, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fixture(): array
    {
        $data = json_decode((string) file_get_contents(WHATCLEADS_DIR . 'demo-data/leads.json'), true);

        $this->assertIsArray($data);

        return $data['leads'];
    }

    /**
     * Sample leads from the given number of days ago or more recently.
     *
     * @param int $days Highest days_ago to include.
     * @return array<int, array<string, mixed>>
     */
    private function fixture_within_days(int $days): array
    {
        return array_values(
            array_filter(
                $this->fixture(),
                static fn(array $lead): bool => $lead['days_ago'] <= $days
            )
        );
    }

    /**
     * Writes data files to a scratch folder that tearDown() removes.
     *
     * @param array<string, mixed> $files File name => data to encode, or raw text.
     * @return string The folder.
     */
    private function scratch_data(array $files): string
    {
        $dir = sys_get_temp_dir() . '/whatcleads-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $this->scratch_dirs[] = $dir;

        foreach ($files as $name => $contents) {
            file_put_contents($dir . '/' . $name, is_string($contents) ? $contents : json_encode($contents));
        }

        return $dir;
    }
}
