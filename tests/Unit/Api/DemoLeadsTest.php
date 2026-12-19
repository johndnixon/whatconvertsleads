<?php

/**
 * Tests for the store of leads created in demo mode.
 *
 * @package WHATCLEADS
 */

declare(strict_types=1);

namespace WHATCLEADS\Tests\Unit\Api;

use Brain\Monkey\Actions;
use WHATCLEADS\Api\DemoLeads;
use WHATCLEADS\Tests\Unit\TestCase;

/**
 * @covers \WHATCLEADS\Api\DemoLeads
 */
final class DemoLeadsTest extends TestCase
{

    /**
     * @return array<string, mixed>
     */
    private function row(int $timestamp = 1797000000, array $over = array()): array
    {
        return array_merge(array('created_ts' => $timestamp, 'lead_type' => 'Web Form'), $over);
    }

    public function test_it_starts_empty(): void
    {
        $this->assertSame(array(), (new DemoLeads())->all());
    }

    public function test_leads_get_ids_one_after_the_other_starting_at_920001(): void
    {
        $store = new DemoLeads();

        $this->assertSame(920001, $store->add($this->row()));
        $this->assertSame(920002, $store->add($this->row()));
        $this->assertSame(920003, $store->add($this->row()));
    }

    public function test_the_id_is_stored_with_the_lead_and_leads_stay_in_the_order_added(): void
    {
        $store = new DemoLeads();
        $store->add($this->row(100, array('lead_source' => 'a')));
        $store->add($this->row(200, array('lead_source' => 'b')));

        $this->assertSame(
            array(
                array('created_ts' => 100, 'lead_type' => 'Web Form', 'lead_source' => 'a', 'lead_id' => 920001),
                array('created_ts' => 200, 'lead_type' => 'Web Form', 'lead_source' => 'b', 'lead_id' => 920002),
            ),
            $store->all()
        );
    }

    public function test_a_second_object_sees_what_the_first_stored(): void
    {
        (new DemoLeads())->add($this->row());

        $this->assertCount(1, (new DemoLeads())->all());
        $this->assertSame(920002, (new DemoLeads())->add($this->row()));
    }

    public function test_it_is_saved_so_that_it_does_not_load_on_every_request(): void
    {
        (new DemoLeads())->add($this->row());

        $this->assertFalse($this->autoload[DemoLeads::OPTION], 'The option must not be autoloaded.');
    }

    public function test_only_the_newest_hundred_are_kept_and_ids_are_never_reused(): void
    {
        $store = new DemoLeads();
        for ($i = 0; $i < 105; $i++) {
            $store->add($this->row(1000 + $i));
        }

        $all = $store->all();

        $this->assertCount(100, $all);
        $this->assertSame(920006, $all[0]['lead_id'], 'The five oldest are gone.');
        $this->assertSame(920105, $all[99]['lead_id']);
        $this->assertSame(920106, $store->add($this->row()));
    }

    public function test_clear_removes_everything_and_numbering_starts_again(): void
    {
        $store = new DemoLeads();
        $store->add($this->row());
        $store->add($this->row());

        $store->clear();

        $this->assertSame(array(), $store->all());
        $this->assertArrayNotHasKey(DemoLeads::OPTION, $this->options);
        $this->assertSame(920001, $store->add($this->row()));
    }

    /**
     * @dataProvider provide_damaged_options
     *
     * @param mixed $stored What the option holds.
     */
    public function test_a_damaged_option_is_ignored($stored): void
    {
        $this->options[DemoLeads::OPTION] = $stored;
        $store                              = new DemoLeads();

        $this->assertSame(array(), $store->all());
        $this->assertSame(920001, $store->add($this->row()));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function provide_damaged_options(): array
    {
        return array(
            'a string'      => array('oops'),
            'a number'      => array(5),
            'empty'         => array(array()),
            'rows not list' => array(array('rows' => 'x')),
        );
    }

    public function test_rows_without_an_id_or_time_are_ignored(): void
    {
        $this->options[DemoLeads::OPTION] = array(
            'next_id' => 920010,
            'rows'    => array(
                'not a row',
                array('lead_id' => 920001),
                array('created_ts' => 5),
                array('lead_id' => 920002, 'created_ts' => 5),
            ),
        );

        $this->assertSame(array(array('lead_id' => 920002, 'created_ts' => 5)), (new DemoLeads())->all());
    }

    public function test_a_stored_counter_below_the_first_id_is_raised(): void
    {
        $this->options[DemoLeads::OPTION] = array('next_id' => 3, 'rows' => array());

        $this->assertSame(920001, (new DemoLeads())->add($this->row()));
    }

    public function test_a_stored_counter_above_the_first_id_is_kept(): void
    {
        $this->options[DemoLeads::OPTION] = array('next_id' => 920500, 'rows' => array());

        $this->assertSame(920500, (new DemoLeads())->add($this->row()));
    }

    public function test_register_clears_the_leads_when_the_admin_disconnects(): void
    {
        $store = new DemoLeads();

        Actions\expectAdded('whatcleads_disconnected')->once()->with(array($store, 'clear'));

        $store->register();
    }
}
