<?php

/**
 * Tests for the leads service: range handling, caching and what it keeps.
 *
 * The HTTP layer is mocked (wp_remote_request), and transients are faked with
 * an array, so nothing touches WordPress or the network. One test uses demo
 * mode with the real sample data to check paging end to end.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Leads;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WHATCLEADS\Api\Client;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Leads\LeadsService;
use WHATCLEADS\Settings;
use WHATCLEADS\Tests\Unit\TestCase;

final class LeadsServiceTest extends TestCase
{

    private const TOKEN  = 'tok123';
    private const SECRET = 's3cr3t-value-1234';

    private int $now;

    private Settings $settings;

    /**
     * Fake transients: name => value.
     *
     * @var array<string, mixed>
     */
    private array $transients = array();

    /**
     * Lifetimes the transients were saved with: name => seconds.
     *
     * @var array<string, int>
     */
    private array $lifetimes = array();

    /**
     * Requests the mocked HTTP layer received.
     *
     * @var array<int, string>
     */
    private array $requests = array();

    protected function setUp(): void
    {
        parent::setUp();

        $this->now        = gmmktime(12, 0, 0, 12, 17, 2026);
        $this->transients = array();
        $this->lifetimes  = array();
        $this->requests   = array();
        $this->settings   = new Settings();

        $this->fake_transients();
        $this->assertTrue($this->settings->update(array('api_token' => self::TOKEN, 'api_secret' => self::SECRET)));
    }

    // ---------------------------------------------------------------------
    // The request we send
    // ---------------------------------------------------------------------

    public function test_the_default_is_the_last_seven_days_including_today_at_25_a_page(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))));

        $result = $this->service()->get_page();

        $this->assertSame(
            array(
                'start_date'     => '2026-12-11T00:00:00Z',
                'end_date'       => '2026-12-17T23:59:59Z',
                'leads_per_page' => '25',
                'page_number'    => '1',
            ),
            $this->last_query()
        );
        $this->assertSame(array('start_date' => '2026-12-11', 'end_date' => '2026-12-17'), $result['range']);
    }

    public function test_the_whole_first_and_last_day_are_asked_for_whichever_way_the_api_reads_a_bare_date(): void
    {
        // The docs do not say whether end_date=2026-12-17 includes that day. Times leave no doubt.
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page(array('start_date' => '2026-12-17', 'end_date' => '2026-12-17'));

        $this->assertSame('2026-12-17T00:00:00Z', $this->last_query()['start_date']);
        $this->assertSame('2026-12-17T23:59:59Z', $this->last_query()['end_date']);
    }

    public function test_the_longest_allowed_range_is_still_under_the_apis_400_days_once_times_are_added(): void
    {
        // 400 calendar days, first second to last second, is 399 days 23 hours 59 minutes 59 seconds.
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page(array('start_date' => '2025-11-13', 'end_date' => '2026-12-17'));

        $query = $this->last_query();
        $span  = strtotime($query['end_date']) - strtotime($query['start_date']);

        $this->assertLessThan(400 * 86400, $span);
        $this->assertGreaterThan(399 * 86400, $span);
    }

    public function test_a_chosen_range_page_and_size_are_sent(): void
    {
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page(
            array(
                'start_date'     => '2026-11-01',
                'end_date'       => '2026-11-30',
                'page_number'    => '3',
                'leads_per_page' => '50',
            )
        );

        $this->assertSame(
            array(
                'start_date'     => '2026-11-01T00:00:00Z',
                'end_date'       => '2026-11-30T23:59:59Z',
                'leads_per_page' => '50',
                'page_number'    => '3',
            ),
            $this->last_query()
        );
    }

    public function test_blank_values_mean_the_defaults(): void
    {
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page(
            array(
                'start_date'     => '',
                'end_date'       => '',
                'page_number'    => '',
                'leads_per_page' => null,
            )
        );

        $this->assertSame('2026-12-11T00:00:00Z', $this->last_query()['start_date']);
        $this->assertSame('1', $this->last_query()['page_number']);
        $this->assertSame('25', $this->last_query()['leads_per_page']);
    }

    // ---------------------------------------------------------------------
    // What comes back
    // ---------------------------------------------------------------------

    public function test_only_the_table_columns_are_kept_and_personal_details_are_dropped(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(7)), 1, 1, 1));

        $result = $this->service()->get_page();

        $this->assertSame(
            array(
                array(
                    'lead_id'      => 7,
                    'date_created' => '2026-12-16T09:30:00Z',
                    'lead_type'    => 'Web Form',
                    'lead_source'  => 'google',
                    'lead_status'  => 'Unique',
                ),
            ),
            $result['leads']
        );

        // Nothing personal in the response, or in what was cached.
        $everything = (string) json_encode(array($result, $this->transients));
        foreach (array('jane@example.com', 'Jane Visitor', '+12025550143', 'contact_email_address') as $private) {
            $this->assertStringNotContainsString($private, $everything);
        }
    }

    public function test_paging_details_come_from_the_api(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1)), 2, 3, 61));

        $result = $this->service()->get_page(array('page_number' => 2));

        $this->assertSame(2, $result['page_number']);
        $this->assertSame(25, $result['leads_per_page']);
        $this->assertSame(3, $result['total_pages']);
        $this->assertSame(61, $result['total_leads']);
    }

    public function test_an_empty_range_is_a_normal_empty_answer(): void
    {
        $this->api_answers($this->api_page(array(), 1, 0, 0));

        $result = $this->service()->get_page();

        $this->assertSame(array(), $result['leads']);
        $this->assertSame(0, $result['total_pages']);
        $this->assertSame(0, $result['total_leads']);
    }

    /**
     * The API's table says snake case; its example shows words. Both must read well.
     *
     * @dataProvider type_and_status_words
     */
    public function test_lead_type_and_status_read_well_whichever_way_the_api_writes_them(string $sent, string $shown): void
    {
        $this->api_answers(
            $this->api_page(
                array(
                    array(
                        'lead_id'     => 1,
                        'lead_type'   => $sent,
                        'lead_status' => $sent,
                    ),
                )
            )
        );

        $lead = $this->service()->get_page()['leads'][0];

        $this->assertSame($shown, $lead['lead_type']);
        $this->assertSame($shown, $lead['lead_status']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function type_and_status_words(): array
    {
        return array(
            'web_form'     => array('web_form', 'Web form'),
            'phone_call'   => array('phone_call', 'Phone call'),
            'text_message' => array('text_message', 'Text message'),
            'repeat'       => array('repeat', 'Repeat'),
            'unique'       => array('unique', 'Unique'),
            'Web Form'     => array('Web Form', 'Web Form'),
            'Phone Call'   => array('Phone Call', 'Phone Call'),
            'Repeat'       => array('Repeat', 'Repeat'),
            'unknown word' => array('something-new', 'something-new'),
            'empty'        => array('', ''),
        );
    }

    public function test_the_example_response_in_the_api_documentation_is_read_correctly(): void
    {
        // The shape and values of the example on the WhatConverts "Get All Leads" page, including
        // numbers, nested objects and a list where a plain value might have been expected.
        $example = array(
            'page_number'    => 1,
            'leads_per_page' => 25,
            'total_pages'    => 37,
            'total_leads'    => 910,
            'leads'          => array(
                array(
                    'account_id'         => 13744,
                    'profile_id'         => 42167,
                    'profile'            => 'WhatConverts',
                    'lead_id'            => 148099,
                    'user_id'            => '51497-af17340d-62b8-3044-423f-3dc754e621c2',
                    'lead_type'          => 'Phone Call',
                    'lead_status'        => 'Repeat',
                    'date_created'       => '2016-01-25T16:21:22Z',
                    'quote_value'        => 251,
                    'lead_source'        => 'google',
                    'lead_medium'        => 'cpc',
                    'spam'               => false,
                    'salesforce_user_id' => 15228103840,
                    'contact_name'       => 'Jeremy Helms',
                    'email_address'      => 'hello@whatconverts.com',
                    'phone_number'       => '+18883236939',
                    'lead_analysis'      => array('Sentiment Detection' => 'Positive'),
                    'additional_fields'  => array('Contact Person' => 'Jeremy Helms'),
                    'customer_journey'   => array(array('type' => 'lead', 'lead_id' => 148099)),
                ),
            ),
        );

        $this->api_answers(
            array(
                'response' => array('code' => 200, 'message' => 'OK'),
                'body'     => (string) json_encode($example),
            )
        );

        $result = $this->service()->get_page();

        $this->assertSame(
            array(
                array(
                    'lead_id'      => 148099,
                    'date_created' => '2016-01-25T16:21:22Z',
                    'lead_type'    => 'Phone Call',
                    'lead_source'  => 'google',
                    'lead_status'  => 'Repeat',
                ),
            ),
            $result['leads']
        );
        $this->assertSame(37, $result['total_pages']);
        $this->assertSame(910, $result['total_leads']);
        $this->assertStringNotContainsString('Jeremy', (string) json_encode(array($result, $this->transients)));
    }

    public function test_the_source_is_shown_exactly_as_the_api_sends_it(): void
    {
        $this->api_answers($this->api_page(array(array('lead_id' => 1, 'lead_source' => 'google_ads'), array('lead_id' => 2, 'lead_source' => '(direct)'))));

        $leads = $this->service()->get_page()['leads'];

        $this->assertSame('google_ads', $leads[0]['lead_source']);
        $this->assertSame('(direct)', $leads[1]['lead_source']);
    }

    public function test_odd_values_in_a_lead_are_made_safe(): void
    {
        $this->api_answers(
            $this->api_page(
                array(
                    array(
                        'lead_id'      => '55',
                        'date_created' => '2026-12-16T09:30:00Z',
                        'lead_type'    => '<b>Web Form</b>',
                        'lead_source'  => array('not', 'text'),
                    ),
                    'not a lead',
                )
            )
        );

        $leads = $this->service()->get_page()['leads'];

        $this->assertCount(1, $leads);
        $this->assertSame(55, $leads[0]['lead_id']);
        $this->assertSame('Web Form', $leads[0]['lead_type']);
        $this->assertSame('', $leads[0]['lead_source']);
        $this->assertSame('', $leads[0]['lead_status']);
    }

    // ---------------------------------------------------------------------
    // Caching
    // ---------------------------------------------------------------------

    public function test_the_second_request_for_the_same_page_comes_from_the_cache(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))));

        $first  = $this->service()->get_page();
        $second = $this->service($this->now + 120)->get_page();

        $this->assertCount(1, $this->requests, 'The API must be called once.');
        $this->assertFalse($first['cache']['hit']);
        $this->assertTrue($second['cache']['hit']);
        $this->assertSame($first['leads'], $second['leads']);
        $this->assertSame($first['total_leads'], $second['total_leads']);
    }

    public function test_the_cache_says_when_the_data_was_fetched_and_when_it_expires(): void
    {
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page();
        $cached = $this->service($this->now + 120)->get_page()['cache'];

        $this->assertSame('2026-12-17T12:00:00Z', $cached['fetched_at'], 'The time of the fetch, not of the cache read.');
        $this->assertSame('2026-12-17T12:10:00Z', $cached['expires_at']);
        $this->assertSame(600, max($this->lifetimes));
    }

    public function test_each_page_and_each_range_is_cached_separately(): void
    {
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page(array('page_number' => 1));
        $this->service()->get_page(array('page_number' => 2));
        $this->service()->get_page(array('page_number' => 1, 'start_date' => '2026-12-01'));
        $this->service()->get_page(array('page_number' => 1, 'leads_per_page' => 10));
        $this->assertCount(4, $this->requests);

        // Going back to any of them is now free.
        $this->service()->get_page(array('page_number' => 2));
        $this->service()->get_page(array('page_number' => 1, 'start_date' => '2026-12-01'));
        $this->assertCount(4, $this->requests);
    }

    public function test_refresh_fetches_again_and_replaces_the_cached_page(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))), $this->api_page(array($this->api_lead(2))));

        $this->service()->get_page();
        $refreshed = $this->service($this->now + 60)->get_page(array(), true);
        $after     = $this->service($this->now + 120)->get_page();

        $this->assertCount(2, $this->requests);
        $this->assertFalse($refreshed['cache']['hit']);
        $this->assertSame(2, $refreshed['leads'][0]['lead_id']);
        $this->assertTrue($after['cache']['hit']);
        $this->assertSame(2, $after['leads'][0]['lead_id'], 'The refreshed page is what is cached now.');
        $this->assertSame('2026-12-17T12:01:00Z', $after['cache']['fetched_at']);
    }

    public function test_refresh_also_drops_the_other_cached_pages_so_the_pages_stay_in_step(): void
    {
        // Page 1 and page 2 are cached. A lead arrives, so everything shifts by one row.
        $this->api_answers(
            $this->api_page(array($this->api_lead(1))),
            $this->api_page(array($this->api_lead(2))),
            $this->api_page(array($this->api_lead(9))),
            $this->api_page(array($this->api_lead(2)))
        );

        $this->service()->get_page(array('page_number' => 1));
        $this->service()->get_page(array('page_number' => 2));
        $this->service($this->now + 60)->get_page(array('page_number' => 1), true);

        $second = $this->service($this->now + 61)->get_page(array('page_number' => 2));

        $this->assertFalse($second['cache']['hit'], 'The old page 2 does not match the new page 1, so it is fetched again.');
        $this->assertCount(4, $this->requests);
    }

    public function test_a_refresh_leaves_the_page_it_just_fetched_in_the_cache(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))), $this->api_page(array($this->api_lead(2))));

        $this->service()->get_page();
        $this->service($this->now + 60)->get_page(array(), true);

        $this->assertTrue($this->service($this->now + 61)->get_page()['cache']['hit']);
        $this->assertCount(2, $this->requests);
    }

    public function test_a_failed_refresh_leaves_every_cached_page_in_place(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))), $this->api_page(array($this->api_lead(2))), $this->api_error(500));

        $this->service()->get_page(array('page_number' => 1));
        $this->service()->get_page(array('page_number' => 2));
        $this->service()->get_page(array('page_number' => 1), true);

        $this->assertTrue($this->service()->get_page(array('page_number' => 1))['cache']['hit']);
        $this->assertTrue($this->service()->get_page(array('page_number' => 2))['cache']['hit']);
    }

    public function test_errors_are_never_cached(): void
    {
        $this->api_answers($this->api_error(500), $this->api_page(array($this->api_lead(1))));

        $failed = $this->service()->get_page();
        $this->assertInstanceOf(\WP_Error::class, $failed);
        $this->assertSame(Client::ERROR_SERVER, $failed->get_error_code());
        $this->assertSame(array(), $this->transients);

        $retried = $this->service()->get_page();
        $this->assertCount(2, $this->requests, 'The next load must try again.');
        $this->assertCount(1, $retried['leads']);
    }

    public function test_a_failed_refresh_leaves_the_cached_page_in_place(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))), $this->api_error(429));

        $this->service()->get_page();
        $failed = $this->service()->get_page(array(), true);

        $this->assertInstanceOf(\WP_Error::class, $failed);
        $this->assertTrue($this->service()->get_page()['cache']['hit']);
    }

    public function test_another_account_does_not_see_cached_leads(): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))));

        $this->service()->get_page();
        $this->assertTrue($this->settings->update(array('api_token' => 'other-account', 'api_secret' => 'another-secret-99')));
        $other = $this->service()->get_page();

        $this->assertCount(2, $this->requests);
        $this->assertFalse($other['cache']['hit']);
    }

    public function test_the_token_is_not_part_of_any_cache_key(): void
    {
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page();

        foreach (array_keys($this->transients) as $key) {
            $this->assertStringNotContainsString(self::TOKEN, $key);
            $this->assertStringStartsWith('whatcleads_leads_', $key);
            $this->assertLessThanOrEqual(172, strlen($key), 'WordPress limits transient names.');
        }
    }

    public function test_the_lifetime_can_be_changed_with_a_filter(): void
    {
        Filters\expectApplied('whatcleads_leads_cache_ttl')->once()->with(600)->andReturn(60);
        $this->api_answers($this->api_page(array()));

        $this->service()->get_page();

        $this->assertSame(array(60), array_values($this->lifetimes));
    }

    public function test_a_lifetime_of_zero_turns_caching_off(): void
    {
        Filters\expectApplied('whatcleads_leads_cache_ttl')->andReturn(0);
        $this->api_answers($this->api_page(array()));

        $first  = $this->service()->get_page();
        $second = $this->service()->get_page();

        $this->assertCount(2, $this->requests);
        $this->assertSame(array(), $this->transients);
        $this->assertNull($first['cache']['expires_at']);
        $this->assertFalse($second['cache']['hit']);
    }

    /**
     * @dataProvider unusable_cache_value_provider
     *
     * @param mixed $value What is found in the cache.
     */
    public function test_a_damaged_cache_entry_is_ignored_and_replaced($value): void
    {
        $this->api_answers($this->api_page(array($this->api_lead(1))));
        $this->service()->get_page();
        $key                      = (string) array_key_first($this->transients);
        $this->transients[$key] = $value;

        $result = $this->service()->get_page();

        $this->assertCount(2, $this->requests);
        $this->assertFalse($result['cache']['hit']);
        $this->assertIsArray($this->transients[$key]);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusable_cache_value_provider(): array
    {
        return array(
            'text'                  => array('junk'),
            'false'                 => array(false),
            'an empty array'        => array(array()),
            'leads is not a list'   => array(
                array(
                    'fetched_at'     => 1,
                    'page_number'    => 1,
                    'leads_per_page' => 25,
                    'total_pages'    => 1,
                    'total_leads'    => 1,
                    'leads'          => 'x',
                )
            ),
            'missing the paging'    => array(array('fetched_at' => 1, 'leads' => array())),
        );
    }

    // ---------------------------------------------------------------------
    // Clearing the cache
    // ---------------------------------------------------------------------

    public function test_flush_removes_every_cached_page_and_the_list_of_them(): void
    {
        $this->api_answers($this->api_page(array()));
        $service = $this->service();
        $service->get_page(array('page_number' => 1));
        $service->get_page(array('page_number' => 2));
        $this->assertCount(2, $this->transients);

        $service->flush();

        $this->assertSame(array(), $this->transients);
        $this->assertArrayNotHasKey(LeadsService::KEY_INDEX_OPTION, $this->options);
        $this->assertFalse($service->get_page()['cache']['hit']);
    }

    public function test_flush_with_nothing_cached_is_harmless(): void
    {
        $this->service()->flush();

        $this->assertSame(array(), $this->transients);
    }

    public function test_flush_survives_a_damaged_key_list(): void
    {
        $this->options[LeadsService::KEY_INDEX_OPTION] = 'not a list';

        $this->service()->flush();

        $this->assertArrayNotHasKey(LeadsService::KEY_INDEX_OPTION, $this->options);
    }

    public function test_register_clears_the_cache_when_credentials_change_and_on_disconnect(): void
    {
        $service = $this->service();

        Actions\expectAdded('update_option_whatcleads_settings')->once()->with(array($service, 'flush'));
        Actions\expectAdded('whatcleads_disconnected')->once()->with(array($service, 'flush'));

        $service->register();
    }

    public function test_only_the_most_recent_hundred_pages_are_kept(): void
    {
        $this->api_answers($this->api_page(array()));
        $service = $this->service();

        for ($page = 1; $page <= 105; $page++) {
            $service->get_page(array('page_number' => $page));
        }

        $this->assertCount(100, $this->transients);
        $this->assertCount(100, $this->options[LeadsService::KEY_INDEX_OPTION]);
        $this->assertFalse($this->options_autoload(LeadsService::KEY_INDEX_OPTION), 'The list is not autoloaded.');

        // The newest page is still cached; the oldest was dropped.
        $before = count($this->requests);
        $service->get_page(array('page_number' => 105));
        $this->assertCount($before, $this->requests);
        $service->get_page(array('page_number' => 1));
        $this->assertCount($before + 1, $this->requests);
    }

	// ---------------------------------------------------------------------
	// Bad requests
	// ---------------------------------------------------------------------

    /**
     * @dataProvider invalid_query_provider
     *
     * @param array<string, mixed> $params Request values.
     * @param string               $field  Field the error should name.
     */
    public function test_a_bad_request_is_refused_before_anything_is_sent(array $params, string $field): void
    {
        Functions\expect('wp_remote_request')->never();

        $result = $this->service()->get_page($params);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('whatcleads_invalid_leads_query', $result->get_error_code());
        $this->assertSame(array('status' => 400, 'field' => $field), $result->get_error_data());
        $this->assertNotSame('', $result->get_error_message());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid_query_provider(): array
    {
        return array(
            'start is not a date'     => array(array('start_date' => 'yesterday'), 'start_date'),
            'start is not a real day' => array(array('start_date' => '2026-02-31'), 'start_date'),
            'start has a time'        => array(array('start_date' => '2026-12-01T00:00:00Z'), 'start_date'),
            'end is not a date'       => array(array('end_date' => '12/17/2026'), 'end_date'),
            'end before start'        => array(array('start_date' => '2026-12-10', 'end_date' => '2026-12-09'), 'end_date'),
            '401 days'                => array(array('start_date' => '2025-11-12', 'end_date' => '2026-12-17'), 'start_date'),
            'page zero'               => array(array('page_number' => 0), 'page_number'),
            'page negative'           => array(array('page_number' => '-1'), 'page_number'),
            'page is text'            => array(array('page_number' => 'two'), 'page_number'),
            'page is a fraction'      => array(array('page_number' => '1.5'), 'page_number'),
            'size zero'               => array(array('leads_per_page' => 0), 'leads_per_page'),
            'size over 100'           => array(array('leads_per_page' => 101), 'leads_per_page'),
            'size is text'            => array(array('leads_per_page' => 'lots'), 'leads_per_page'),
        );
    }

    public function test_exactly_400_days_is_allowed(): void
    {
        $this->api_answers($this->api_page(array()));

        $result = $this->service()->get_page(array('start_date' => '2025-11-13', 'end_date' => '2026-12-17'));

        $this->assertIsArray($result);
    }

    public function test_a_single_day_is_allowed(): void
    {
        $this->api_answers($this->api_page(array()));

        $this->assertIsArray($this->service()->get_page(array('start_date' => '2026-12-17', 'end_date' => '2026-12-17')));
    }

    public function test_without_credentials_the_clients_error_comes_back_and_nothing_is_cached(): void
    {
        $this->settings->clear();
        Functions\expect('wp_remote_request')->never();

        $result = $this->service()->get_page();

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(Client::ERROR_NOT_CONFIGURED, $result->get_error_code());
        $this->assertSame(array(), $this->transients);
    }

    // ---------------------------------------------------------------------
    // With the sample data
    // ---------------------------------------------------------------------

    public function test_the_default_view_in_demo_mode_has_two_pages_that_do_not_overlap(): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => Settings::DEMO_TOKEN, 'api_secret' => self::SECRET)));
        Functions\expect('wp_remote_request')->never();
        $service = new LeadsService(new Client($this->settings, new DemoResponder('', $this->now)), $this->settings, $this->now);

        $first  = $service->get_page();
        $second = $service->get_page(array('page_number' => 2));

        $this->assertSame(28, $first['total_leads']);
        $this->assertSame(2, $first['total_pages']);
        $this->assertCount(25, $first['leads']);
        $this->assertCount(3, $second['leads']);
        $ids = array_merge(array_column($first['leads'], 'lead_id'), array_column($second['leads'], 'lead_id'));
        $this->assertSame($ids, array_values(array_unique($ids)), 'No lead may appear twice.');
        $this->assertSame(array('lead_id', 'date_created', 'lead_type', 'lead_source', 'lead_status'), array_keys($first['leads'][0]));
    }

    public function test_a_demo_failure_key_comes_back_as_the_error_and_is_not_cached(): void
    {
        $this->assertTrue($this->settings->update(array('api_token' => 'whatcleads_demo_429', 'api_secret' => self::SECRET)));
        $service = new LeadsService(new Client($this->settings, new DemoResponder('', $this->now)), $this->settings, $this->now);

        $result = $service->get_page();

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(Client::ERROR_RATE_LIMITED, $result->get_error_code());
        $this->assertSame(array(), $this->transients);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function service(?int $now = null): LeadsService
    {
        return new LeadsService(new Client($this->settings, new DemoResponder('', $this->now)), $this->settings, $now ?? $this->now);
    }

    /**
     * Backs the transient functions with arrays.
     */
    private function fake_transients(): void
    {
        Functions\when('get_transient')->alias(fn(string $name) => $this->transients[$name] ?? false);

        Functions\when('set_transient')->alias(
            function (string $name, $value, int $expiration = 0): bool {
                $this->transients[$name] = $value;
                $this->lifetimes[$name]  = $expiration;

                return true;
            }
        );

        Functions\when('delete_transient')->alias(
            function (string $name): bool {
                unset($this->transients[$name], $this->lifetimes[$name]);

                return true;
            }
        );
    }

    /**
     * Makes wp_remote_request() answer with each response in turn, repeating the last.
     *
     * @param array<string, mixed> ...$responses What WordPress would return.
     */
    private function api_answers(array ...$responses): void
    {
        Functions\when('wp_remote_request')->alias(
            function (string $url) use ($responses) {
                $this->requests[] = $url;

                return $responses[min(count($this->requests), count($responses)) - 1];
            }
        );
    }

    /**
     * The query string of the most recent request, as an array.
     *
     * @return array<string, string>
     */
    private function last_query(): array
    {
        $this->assertNotEmpty($this->requests, 'No request was sent.');
        parse_str((string) parse_url((string) end($this->requests), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * A page of leads the way the API returns it.
     *
     * @param array<int, mixed> $leads       Leads.
     * @param int               $page        Page number.
     * @param int|null          $total_pages Total pages, or null to work it out.
     * @param int|null          $total_leads Total leads, or null to work it out.
     * @return array<string, mixed>
     */
    private function api_page(array $leads, int $page = 1, ?int $total_pages = null, ?int $total_leads = null): array
    {
        $body = array(
            'page_number'    => $page,
            'leads_per_page' => 25,
            'total_pages'    => $total_pages ?? ($leads ? 1 : 0),
            'total_leads'    => $total_leads ?? count($leads),
            'leads'          => $leads,
        );

        return array(
            'response' => array('code' => 200, 'message' => 'OK'),
            'body'     => (string) json_encode($body),
        );
    }

    /**
     * @param int $status HTTP status.
     * @return array<string, mixed>
     */
    private function api_error(int $status): array
    {
        return array(
            'response' => array('code' => $status, 'message' => 'Error'),
            'body'     => '{"error_message": "Something went wrong."}',
        );
    }

    /**
     * A lead as the API returns it, with far more than the table needs.
     *
     * @param int $id Lead ID.
     * @return array<string, mixed>
     */
    private function api_lead(int $id): array
    {
        return array(
            'account_id'            => 100001,
            'lead_id'               => $id,
            'lead_type'             => 'Web Form',
            'lead_status'           => 'Unique',
            'date_created'          => '2026-12-16T09:30:00Z',
            'lead_source'           => 'google',
            'contact_name'          => 'Jane Visitor',
            'contact_email_address' => 'jane@example.com',
            'contact_phone_number'  => '+12025550143',
            'additional_fields'     => array('Message' => 'Hello'),
        );
    }

    /**
     * Whether an option was last saved with autoload on.
     */
    private function options_autoload(string $name): bool
    {
        return (bool) ($this->autoload[$name] ?? true);
    }
}
