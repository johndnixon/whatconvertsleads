<?php

/**
 * Tests for the demo responder when it keeps the leads it creates.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Api;

use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Api\DemoResponder;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Api\DemoResponder
 * @covers \WHATCLEADS\Api\DemoLeads
 */
final class DemoResponderCreatedLeadsTest extends TestCase
{

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = gmmktime(12, 0, 0, 12, 17, 2026);
    }

    private function responder(bool $keeps = true): DemoResponder
    {
        return new DemoResponder('', $this->now, $keeps ? new DemoLeads() : null);
    }

    /**
     * @param array<string, mixed> $over Fields to change.
     * @return array<string, mixed>
     */
    private function form(array $over = array()): array
    {
        return array_merge(
            array(
                'lead_type'         => 'web_form',
                'send_notification' => 'false',
                'email_address'     => 'ada@example.com',
                'phone_number'      => '+442079460958',
                'additional_fields' => array('Name' => 'Ada Lovelace', 'Message' => 'Hello'),
            ),
            $over
        );
    }

    /**
     * @param array<string, mixed> $over Query args to change.
     * @return array<string, mixed>
     */
    private function week(DemoResponder $responder, array $over = array()): array
    {
        $response = $responder->respond('GET', 'leads', array_merge(array('start_date' => '2026-12-11', 'end_date' => '2026-12-17'), $over));
        $this->assertIsArray($response);
        $body = json_decode($response['body'], true);
        $this->assertIsArray($body, $response['body']);

        return $body;
    }

    /**
     * @param array<string, mixed> $form Form fields.
     * @return array<string, mixed>
     */
    private function create(DemoResponder $responder, array $form = null): array
    {
        $response = $responder->respond('POST', 'leads', $form ?? $this->form());
        $this->assertIsArray($response);
        $this->assertSame(200, $response['response']['code'], $response['body']);

        return json_decode($response['body'], true);
    }

    // ---- listing ----------------------------------------------------------------

    public function test_a_created_lead_shows_up_in_the_list_at_the_top(): void
    {
        $responder = $this->responder();
        $before    = $this->week($responder);

        $created = $this->create($responder);
        $after   = $this->week($responder);

        $this->assertSame($before['total_leads'] + 1, $after['total_leads']);
        $first = $after['leads'][0];
        $this->assertSame($created['lead_id'], $first['lead_id']);
        $this->assertSame(920001, $first['lead_id']);
        $this->assertSame('2026-12-17T12:00:00Z', $first['date_created']);
        $this->assertSame('Web Form', $first['lead_type']);
        $this->assertSame('Unique', $first['lead_status']);
        $this->assertSame('(direct)', $first['lead_source']);
    }

    public function test_a_created_lead_looks_like_the_other_leads(): void
    {
        $responder = $this->responder();
        $this->create($responder);

        $leads = $this->week($responder)['leads'];

        // Everything a list entry needs, from the account details to the dates.
        foreach (array('account_id', 'profile_id', 'profile', 'lead_id', 'lead_type', 'lead_status', 'lead_source', 'lead_medium', 'spam', 'duplicate', 'date_created', 'last_updated') as $key) {
            $this->assertArrayHasKey($key, $leads[0], "Missing $key.");
        }
        $this->assertArrayNotHasKey('created_ts', $leads[0]);
        $this->assertArrayNotHasKey('days_ago', $leads[0]);
        $this->assertSame('Demo Company', $leads[0]['profile']);
        $this->assertSame($leads[1]['profile'], $leads[0]['profile']);
        $this->assertSame('2026-12-17T12:00:00Z', $leads[0]['last_updated']);
    }

    public function test_without_a_store_a_created_lead_is_not_listed(): void
    {
        $responder = $this->responder(false);
        $before    = $this->week($responder)['total_leads'];

        $this->create($responder);

        $this->assertSame($before, $this->week($responder)['total_leads']);
    }

    public function test_nothing_the_visitor_typed_is_kept(): void
    {
        $this->create($this->responder());

        $stored = (string) json_encode($this->options[DemoLeads::OPTION]);

        foreach (array('ada@example.com', '+442079460958', 'Ada Lovelace', 'Hello') as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_the_lead_in_the_list_carries_no_contact_details_of_the_visitor(): void
    {
        $responder = $this->responder();
        $this->create($responder);

        $first = $this->week($responder)['leads'][0];

        $this->assertStringNotContainsString('ada@example.com', (string) json_encode($first));
        $this->assertStringNotContainsString('Lovelace', (string) json_encode($first));
    }

    public function test_each_submission_gets_its_own_id_even_when_they_are_identical(): void
    {
        $responder = $this->responder();

        $a = $this->create($responder);
        $b = $this->create($responder);

        $this->assertSame(array(920001, 920002), array($a['lead_id'], $b['lead_id']));
        $ids = array_column($this->week($responder)['leads'], 'lead_id');
        $this->assertSame($ids, array_values(array_unique($ids)), 'No ID may appear twice, or the table would repeat a row.');
    }

    public function test_the_newest_lead_is_first_and_the_order_can_be_reversed(): void
    {
        $responder = $this->responder();
        $this->create($responder, $this->form(array('date_created' => '2026-12-16T08:00:00Z')));
        $this->create($responder);

        // One page that holds everything, so the two orders can be compared whole.
        $desc = array_column($this->week($responder, array('leads_per_page' => 100))['leads'], 'lead_id');
        $asc  = array_column($this->week($responder, array('leads_per_page' => 100, 'order' => 'asc'))['leads'], 'lead_id');

        $this->assertSame(920002, $desc[0]);
        $this->assertSame(array_reverse($desc), $asc);
    }

    public function test_leads_from_the_same_second_keep_a_steady_order_with_the_newest_id_first(): void
    {
        $responder = $this->responder();
        $this->create($responder);
        $this->create($responder);
        $this->create($responder);

        $desc = array_slice(array_column($this->week($responder, array('leads_per_page' => 100))['leads'], 'lead_id'), 0, 3);
        $asc  = array_slice(array_column($this->week($responder, array('leads_per_page' => 100, 'order' => 'asc'))['leads'], 'lead_id'), -3);

        $this->assertSame(array(920003, 920002, 920001), $desc);
        $this->assertSame(array(920001, 920002, 920003), $asc);
    }

    // ---- dates ------------------------------------------------------------------

    public function test_a_lead_created_with_a_date_appears_only_in_ranges_that_include_it(): void
    {
        $responder = $this->responder();
        $this->create($responder, $this->form(array('date_created' => '2026-12-05T09:30:00Z')));

        $inside  = $this->week($responder, array('start_date' => '2026-12-05', 'end_date' => '2026-12-05'));
        $outside = $this->week($responder);

        $this->assertContains(920001, array_column($inside['leads'], 'lead_id'));
        $this->assertNotContains(920001, array_column($outside['leads'], 'lead_id'));
    }

    // ---- filters and paging -------------------------------------------------------

    public function test_the_type_and_status_filters_apply_to_created_leads(): void
    {
        $responder = $this->responder();
        $this->create($responder);

        $web     = array_column($this->week($responder, array('lead_type' => 'web_form'))['leads'], 'lead_id');
        $phone   = array_column($this->week($responder, array('lead_type' => 'phone_call'))['leads'], 'lead_id');
        $unique  = array_column($this->week($responder, array('lead_status' => 'unique'))['leads'], 'lead_id');
        $repeat  = array_column($this->week($responder, array('lead_status' => 'repeat'))['leads'], 'lead_id');

        $this->assertContains(920001, $web);
        $this->assertNotContains(920001, $phone);
        $this->assertContains(920001, $unique);
        $this->assertNotContains(920001, $repeat);
    }

    public function test_created_leads_count_towards_the_pages(): void
    {
        $responder = $this->responder();
        $before    = $this->week($responder);
        $this->assertSame(2, $before['total_pages']);

        for ($i = 0; $i < 23; $i++) {
            $this->create($responder);
        }

        $after = $this->week($responder);
        $this->assertSame($before['total_leads'] + 23, $after['total_leads']);
        $this->assertSame(3, $after['total_pages']);
        $this->assertCount(25, $after['leads']);
    }

    // ---- attribution -----------------------------------------------------------------

    public function test_a_source_and_medium_from_the_form_are_kept(): void
    {
        $responder = $this->responder();
        $this->create($responder, $this->form(array('lead_source' => 'newsletter', 'lead_medium' => 'email')));

        $first = $this->week($responder)['leads'][0];

        $this->assertSame('newsletter', $first['lead_source']);
        $this->assertSame('email', $first['lead_medium']);
    }

    public function test_a_very_long_source_is_cut(): void
    {
        $responder = $this->responder();
        $this->create($responder, $this->form(array('lead_source' => str_repeat('x', 500))));

        $this->assertSame(100, strlen($this->week($responder)['leads'][0]['lead_source']));
    }

    public function test_a_blank_source_gets_the_default(): void
    {
        $responder = $this->responder();
        $this->create($responder, $this->form(array('lead_source' => '   ')));

        $this->assertSame('(direct)', $this->week($responder)['leads'][0]['lead_source']);
    }

    // ---- rejected requests ------------------------------------------------------------

    public function test_a_rejected_submission_is_not_kept(): void
    {
        $responder = $this->responder();
        $before    = $this->week($responder)['total_leads'];

        $bad = $responder->respond('POST', 'leads', $this->form(array('email_address' => 'nope')));

        $this->assertSame(400, $bad['response']['code']);
        $this->assertSame($before, $this->week($responder)['total_leads']);
        $this->assertArrayNotHasKey(DemoLeads::OPTION, $this->options);
    }

    public function test_a_demo_failure_scenario_keeps_nothing(): void
    {
        $response = $this->responder()->respond('POST', 'leads', $this->form(), '500');

        $this->assertSame(500, $response['response']['code']);
        $this->assertArrayNotHasKey(DemoLeads::OPTION, $this->options);
    }

    // ---- clearing ---------------------------------------------------------------------

    public function test_clearing_removes_them_from_the_list(): void
    {
        $responder = $this->responder();
        $before    = $this->week($responder)['total_leads'];
        $this->create($responder);

        (new DemoLeads())->clear();

        $this->assertSame($before, $this->week($responder)['total_leads']);
    }
}
